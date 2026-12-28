<?php
// ============================================================
// PROJECT MANAGER — Feedback Intelligence
// Fragment loaded into the PM shell via loadContent(). Analytics counterpart
// of trainer_feedback.php (moderation).
//
// Top: the shared feedback & sentiment layout (includes/feedback_view.php —
// the same layout BA sees under Analytics → Satisfaction), driven by the
// period pills + branch filter (GET range/from/to/branch_id, read server-side).
// Below: the PM-only intelligence tools, unchanged in data — every one of
// them still calls rating_admin_api.php (AI monthly summary, gym sentiment
// trend, participation, weekly feedback volume, trainer roster, flagged queue).
// ============================================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/analytics_functions.php';
require_once '../includes/ui.php';

if (!isset($auth)) {
    if (class_exists('Auth') && method_exists('Auth', 'getInstance')) {
        $auth = Auth::getInstance();
    } elseif (class_exists('Auth')) {
        $auth = new Auth();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Authentication service unavailable.');
    }
}
$auth->requireRole(['project_manager']);

// Deep links from the PM dashboard's Needs Attention tiles:
//   ?tab=alerts     → feedback table filtered to negative
//   ?tab=suspicious → flagged feedback table
$fiDeep = in_array($_GET['tab'] ?? '', ['alerts', 'suspicious'], true) ? $_GET['tab'] : '';
if ($fiDeep === 'alerts' && !isset($_GET['fs'])) $_GET['fs'] = 'negative';

$db = Database::getInstance();
$trainerOptions = $db->query("
    SELECT t.trainer_id, t.branch_id, CONCAT(u.first_name,' ',u.last_name) AS name
    FROM trainers t JOIN users u ON t.user_id = u.user_id
    WHERE t.is_active = 1 ORDER BY name ASC
")->resultSet();
$branchOptions = getBranches(true);

// Period + branch (same range keys as Analytics)
$fiRange  = anResolveRange($_GET['range'] ?? 'last_6', $_GET['from'] ?? null, $_GET['to'] ?? null);
$fiBranch = rptResolveBranch($_GET['branch_id'] ?? 0);
$fiBid    = $fiBranch ?: null;
$fiPeriodQs = function (array $over = []) use ($fiRange, $fiBranch) {
    $q = ['range' => $fiRange['key'], 'branch_id' => $fiBranch ?: null];
    if ($fiRange['key'] === 'custom') { $q['from'] = $fiRange['from']; $q['to'] = $fiRange['to']; }
    return 'feedback_analytics.php?' . http_build_query(array_merge($q, $over));
};
$fiBranchSelect = '<label class="jc-sr-only" for="fiBranchFilter">Branch</label><select id="fiBranchFilter" class="jc-select" data-jc-nav-select>'
    . '<option value="' . jcE($fiPeriodQs(['branch_id' => null])) . '">All branches</option>';
foreach ($branchOptions as $b) {
    $fiBranchSelect .= '<option value="' . jcE($fiPeriodQs(['branch_id' => (int)$b['branch_id']])) . '"' . ((int)$b['branch_id'] === $fiBranch ? ' selected' : '') . '>' . jcE($b['branch_name']) . '</option>';
}
$fiBranchSelect .= '</select>';
$fiPeriodBar = '<div class="jc-toolbar-row">'
    . jcPeriodPills(anRangeOptions(), $fiRange['key'], function ($k) use ($fiPeriodQs) { return $fiPeriodQs(['range' => $k, 'from' => null, 'to' => null]); },
        ['from' => $fiRange['from'], 'to' => $fiRange['to'], 'action' => 'feedback_analytics.php', 'hidden' => array_filter(['range' => 'custom', 'branch_id' => $fiBranch ?: null])])
    . $fiBranchSelect . '</div>';

ob_start(); ?>
    <!-- Flagged feedback (suspicious queue — every branch, never hidden by the branch filter) -->
    <section class="jc-card jc-table-card" id="fiFlagged">
        <?= jcTableToolbar(['title' => 'Flagged feedback', 'count' => 0, 'noun' => 'item', 'placeholder' => 'Search flagged feedback…',
            'filters' => '<select class="jc-select" data-jc-filter="status" aria-label="Status"><option value="">All statuses</option><option value="pending">Needs review</option><option value="reviewed">Reviewed</option></select>']) ?>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="fiSuspiciousTable" data-empty-title="No flagged feedback" data-empty-icon="fa-circle-check">
                <thead><tr><th>Member</th><th>Branch</th><th data-priority="low">Context</th><th>Reason</th><th>Status</th><th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th></tr></thead>
                <tbody id="fiSuspiciousBody">
                    <tr class="jc-table-skel"><td colspan="6"><span class="jc-skeleton jc-skeleton--line"></span></td></tr>
                </tbody>
            </table>
        </div>
    </section>
<?php $fiFlaggedHtml = ob_get_clean();
?>

<div class="jc-page fi-page">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Feedback Intelligence</h2>
            <p class="jc-page-sub"><?= jcE(rptFilterLine($fiBid, $fiRange['from'], $fiRange['to'])) ?></p>
        </div>
        <div class="jc-page-actions">
            <button type="button" class="jc-btn jc-btn--secondary" onclick="fiRunIntelligenceBatch()" id="fiBatchBtn">Run intelligence batch</button>
            <button type="button" class="jc-btn jc-btn--secondary" onclick="fiRunGenerateSummaries()" id="fiSummaryBtn">Generate summaries</button>
            <button type="button" class="jc-btn jc-btn--primary" onclick="fiOpenExport()" id="fiExportBtn"><i class="fa-solid fa-file-export" aria-hidden="true"></i>Export</button>
        </div>
    </div>

    <nav class="jc-tabbar" aria-label="Feedback section">
        <a href="#" class="jc-tabbar-item" onclick="loadContent('trainer_feedback.php','Feedback &amp; Ratings'); return false;">Moderation</a>
        <span class="jc-tabbar-item is-active" aria-current="page">Analytics</span>
    </nav>

    <?php
    $FV = ['df' => $fiRange['from'], 'dt' => $fiRange['to'], 'bid' => $fiBid,
           'periodLabel' => rptDateRangeLabel($fiRange['from'], $fiRange['to']),
           'periodBar' => $fiPeriodBar, 'flagged' => $fiFlaggedHtml, 'scrollToFeedback' => $fiDeep === 'alerts'];
    include '../includes/feedback_view.php';
    ?>

    <!-- ══ PM intelligence tools (rating_admin_api.php) ══ -->
    <h3 class="jc-section-label fi-tools-label">Intelligence tools</h3>

    <div class="jc-stat-grid jc-stat-grid--3">
        <div class="jc-stat jc-stat--warning">
            <div class="jc-stat-top"><span class="jc-stat-icon"><i class="fa-solid fa-star" aria-hidden="true"></i></span><span class="jc-stat-label">Gym satisfaction, latest week</span></div>
            <div class="jc-stat-value" id="fiGymSat">—</div>
            <div class="jc-stat-foot" id="fiGymSatSub">Loading…</div>
        </div>
        <div class="jc-stat jc-stat--info">
            <div class="jc-stat-top"><span class="jc-stat-icon"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i></span><span class="jc-stat-label">Trainer feedback participation</span></div>
            <div class="jc-stat-value" id="fiTrainerParticipation">—</div>
            <div class="jc-stat-foot" id="fiTrainerParticipationSub">Loading…</div>
        </div>
        <div class="jc-stat jc-stat--info">
            <div class="jc-stat-top"><span class="jc-stat-icon"><i class="fa-solid fa-building" aria-hidden="true"></i></span><span class="jc-stat-label">Gym feedback participation</span></div>
            <div class="jc-stat-value" id="fiGymParticipation">—</div>
            <div class="jc-stat-foot" id="fiGymParticipationSub">Loading…</div>
        </div>
    </div>

    <!-- AI monthly summary -->
    <section class="jc-card">
        <div class="jc-card-header">
            <div class="jc-card-heading"><h3 class="jc-card-title">Monthly summary</h3><p class="jc-card-sub" id="fiSummaryPeriod">Most recent period</p></div>
            <div class="jc-card-actions">
                <div class="jc-pills" id="fiFreshnessToggle" role="group" aria-label="Chart data freshness">
                    <button type="button" class="jc-pill" data-mode="snapshot" aria-pressed="true" onclick="fiSetFreshness('snapshot')">Snapshot</button>
                    <button type="button" class="jc-pill" data-mode="live" aria-pressed="false" onclick="fiSetFreshness('live')">Live</button>
                </div>
                <label class="jc-sr-only" for="fiSummaryScope">Summary scope</label>
                <select id="fiSummaryScope" class="jc-select" onchange="fiSummaryScopeChanged()">
                    <option value="gym">Gym-wide</option>
                    <?php foreach ($trainerOptions as $t): if ($fiBranch && (int)$t['branch_id'] !== $fiBranch) continue; ?>
                        <option value="<?= (int)$t['trainer_id'] ?>"><?= jcE($t['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="jc-sr-only" for="fiSummaryMonthPicker">Summary period</label>
                <select id="fiSummaryMonthPicker" class="jc-select" onchange="fiLoadSummary()"><option value="">Most recent</option></select>
            </div>
        </div>
        <div class="jc-card-body jc-page fi-summary">
            <?php if ($fiBranch): ?>
            <div class="jc-alert jc-alert--info"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>Summaries are generated gym-wide or per trainer, so this card isn't filtered by branch.</div></div>
            <?php endif; ?>
            <div id="fiSummaryVerdict" hidden></div>
            <div id="fiSummaryLiveNote" class="jc-alert jc-alert--info" hidden></div>
            <div class="jc-grid-2" id="fiSummaryChartsRow" hidden>
                <div>
                    <h4 class="fv-theme-title">Category breakdown</h4>
                    <div class="jc-chart-box jc-chart-box--compact" data-jc-chart-card><canvas id="fiSummaryCatChart" role="img" aria-label="Average rating per feedback category, 1 to 5"></canvas></div>
                </div>
                <div>
                    <h4 class="fv-theme-title">Sentiment</h4>
                    <div id="fiSummarySentiment"></div>
                    <div class="fi-recommend" id="fiSummaryRecommendStat" hidden></div>
                </div>
            </div>
            <div id="fiSummaryHighlight" class="jc-chips"></div>
            <p id="fiSummaryText" class="fi-summary-text">Loading…</p>
            <ul id="fiSummaryRecs" class="fi-recs"></ul>
        </div>
    </section>

    <!-- Gym sentiment trend -->
    <section class="jc-card">
        <div class="jc-card-header">
            <div class="jc-card-heading"><h3 class="jc-card-title">Gym sentiment trend</h3><p class="jc-card-sub">Average rating and positive / negative share</p></div>
            <div class="jc-card-actions">
                <label class="jc-sr-only" for="fiGymMonthPicker">Jump to a specific month</label>
                <select id="fiGymMonthPicker" class="jc-select" onchange="fiGymMonthPickerChanged()"><option value="">Trailing periods</option></select>
                <label class="jc-sr-only" for="fiGymGranularity">Trend time period</label>
                <select id="fiGymGranularity" class="jc-select" onchange="fiLoadGymTrend()">
                    <option value="day" disabled>Daily</option>
                    <option value="week">Weekly</option>
                    <option value="month" selected>Monthly</option>
                    <option value="quarter">Quarterly</option>
                    <option value="year">Yearly</option>
                </select>
            </div>
        </div>
        <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="fiGymTrendChart" role="img" aria-label="Gym average rating and positive / negative sentiment percentage over time"></canvas></div></div>
    </section>

    <!-- Weekly feedback volume -->
    <section class="jc-card">
        <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Feedback volume</h3><p class="jc-card-sub">Positive above the line, negative below · last 12 weeks</p></div></div>
        <div class="jc-chart-body">
            <div id="fiAlertVerdict" hidden></div>
            <div class="jc-chart-box"><canvas id="fiAlertTrendChart" role="img" aria-label="Weekly positive and negative feedback counts, last 12 weeks"></canvas></div>
        </div>
    </section>

    <!-- Trainer roster (composite score + 30-day change) -->
    <section class="jc-card jc-table-card">
        <?= jcTableToolbar(['title' => 'Trainer roster', 'count' => 0, 'noun' => 'trainer', 'placeholder' => 'Search trainers…']) ?>
        <div class="fi-roster-note">
            <span id="fiPerfImprovingCount">—</span> improving · <span id="fiPerfDecliningCount">—</span> declining · <span id="fiPerfPendingCount">—</span> awaiting a 30-day baseline
        </div>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="fiRosterTable" data-empty-title="No active trainers" data-empty-icon="fa-dumbbell">
                <thead><tr><th>Trainer</th><th class="jc-num">Composite</th><th>Average rating</th><th class="jc-num">Reviews</th><th>30-day change</th></tr></thead>
                <tbody id="fiRosterBody">
                    <tr class="jc-table-skel"><td colspan="5"><span class="jc-skeleton jc-skeleton--line"></span></td></tr>
                </tbody>
            </table>
        </div>
    </section>

</div>

<script>
(function(){
    var API = 'rating_admin_api.php';
    var fiCurrentBranch = <?= json_encode($fiBranch ? (string)$fiBranch : '') ?>;
    var FI_DEEP = <?= json_encode($fiDeep) ?>;
    var fiCurrentSummary = null; // last-loaded monthly_summary row (the Live toggle re-queries its scope/period)
    var fiGymSelectedMonth = ''; // '' = trailing periods; 'YYYY-MM' = one month from #fiGymMonthPicker
    var H = { headers: { 'X-Requested-With': 'XMLHttpRequest' } };
    var esc = window.jcEsc;

    function fiBranchQS() { return fiCurrentBranch ? ('&branch_id=' + encodeURIComponent(fiCurrentBranch)) : ''; }
    function cap(s) { return s.charAt(0).toUpperCase() + s.slice(1); }
    var MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    function fiMonthLabel(ps) { var p = (ps || '').split('-'); return p.length < 2 ? '' : (MONTHS[parseInt(p[1], 10) - 1] || '') + ' ' + p[0]; }
    function fiTimeAgo(dt) {
        if (!dt) return '';
        var t = new Date(String(dt).replace(' ', 'T')).getTime(); if (isNaN(t)) return '';
        var d = Math.floor((Date.now() - t) / 1000);
        if (d < 60) return d + ' seconds ago';
        if (d < 3600) return Math.floor(d / 60) + ' minutes ago';
        if (d < 86400) return Math.floor(d / 3600) + ' hours ago';
        if (d < 2592000) return Math.floor(d / 86400) + ' days ago';
        return jcFormat.date(t);
    }
    var VERDICT = { action: ['danger', 'fa-triangle-exclamation', 'Action recommended'], monitor: ['warning', 'fa-triangle-exclamation', 'Monitor'], ok: ['success', 'fa-circle-check', 'No action needed'] };
    function verdictHtml(v, note, prefix) {
        var m = VERDICT[v] || VERDICT.ok;
        return '<div class="jc-alert jc-alert--' + m[0] + '"><i class="fa-solid ' + m[1] + '" aria-hidden="true"></i><div><strong>' + esc((prefix || '') + m[2]) + '</strong>' + (note ? ' — ' + esc(note) : '') + '</div></div>';
    }

    // ── Participation + latest-week satisfaction ──
    function fiLoadStats() {
        fetch(API + '?action=feedback_participation' + fiBranchQS(), H).then(function(r){ return r.json(); }).then(function(res){
            if (!res.success) return;
            document.getElementById('fiTrainerParticipation').textContent = res.trainer_participation_pct !== null ? res.trainer_participation_pct + '%' : '—';
            document.getElementById('fiTrainerParticipationSub').textContent = res.trainer_feedback_participants + ' of ' + res.active_members + ' members this month';
            document.getElementById('fiGymParticipation').textContent = res.gym_participation_pct !== null ? res.gym_participation_pct + '%' : '—';
            document.getElementById('fiGymParticipationSub').textContent = res.gym_feedback_participants + ' of ' + res.active_members + ' members this month';
        });
        fetch(API + '?action=gym_trend&granularity=week&periods=4' + fiBranchQS(), H).then(function(r){ return r.json(); }).then(function(res){
            var el = document.getElementById('fiGymSat'), sub = document.getElementById('fiGymSatSub');
            if (!res.success || !res.series.length) { el.textContent = '—'; sub.textContent = 'No data yet'; return; }
            var last = res.series[res.series.length - 1], dir = (res.direction || {}).direction;
            el.innerHTML = last.avg_rating !== null ? Number(last.avg_rating).toFixed(1) + ' <small>/ 5</small>' : '—';
            var arrow = dir === 'up' ? '<span class="jc-delta jc-delta--up"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i>Trending up</span>'
                      : dir === 'down' ? '<span class="jc-delta jc-delta--down"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i>Trending down</span>' : '';
            sub.innerHTML = arrow + '<span>' + last.volume + ' responses in the latest week</span>';
        });
    }

    // ── Monthly summary: category bars + 100% sentiment bar (were radar + donut) ──
    function fiRenderSummaryCharts(cat, sent, rec) {
        var row = document.getElementById('fiSummaryChartsRow');
        var catKeys = Object.keys(cat || {}).filter(function(k){ return cat[k] !== null; });
        var sentKeys = ['Positive', 'Neutral', 'Negative'].filter(function(k){ return sent && sent[k] !== null && sent[k] !== undefined; });
        if (!catKeys.length && !sentKeys.length) { row.hidden = true; return; }
        row.hidden = false;
        jcChart('fiSummaryCatChart', { type: 'hbar', labels: catKeys.map(cap), series: [{ label: 'Average', data: catKeys.map(function(k){ return cat[k]; }) }],
            format: 'rating', emptyText: 'No category ratings', options: { scales: { x: { min: 0, max: 5, ticks: { stepSize: 1, maxTicksLimit: 6, callback: function (v) { return v; } } } } } });
        var cls = { Positive: 'is-success', Neutral: 'is-neutral', Negative: 'is-brand' };
        document.getElementById('fiSummarySentiment').innerHTML = sentKeys.length
            ? '<div class="jc-hbar">' + sentKeys.map(function(k){ return Number(sent[k]) > 0 ? '<span class="' + cls[k] + '" style="width:' + Number(sent[k]) + '%" title="' + k + ': ' + Number(sent[k]).toFixed(0) + '%"></span>' : ''; }).join('') + '</div>' +
              '<div class="jc-legend jc-legend--static fv-legend">' + sentKeys.map(function(k){ return '<span class="jc-legend-item"><i class="jc-dot ' + cls[k] + '"></i>' + k + ' <b>' + Number(sent[k]).toFixed(0) + '%</b></span>'; }).join('') + '</div>'
            : '<p class="fv-note">No sentiment data for this period.</p>';
        var recEl = document.getElementById('fiSummaryRecommendStat');
        if (rec !== null && rec !== undefined) { recEl.innerHTML = '<span class="jc-stat-value">' + Number(rec).toFixed(0) + '%</span><span class="fv-note">would recommend</span>'; recEl.hidden = false; }
        else recEl.hidden = true;
    }
    function setFreshButtons(mode) {
        document.querySelectorAll('#fiFreshnessToggle .jc-pill').forEach(function(b){ b.setAttribute('aria-pressed', b.dataset.mode === mode ? 'true' : 'false'); });
    }
    window.fiSetFreshness = function(mode) {
        setFreshButtons(mode);
        var note = document.getElementById('fiSummaryLiveNote'), s = fiCurrentSummary;
        if (mode === 'snapshot' || !s) { note.hidden = true; if (s) fiRenderSummaryCharts(s.category_averages, s.sentiment_pct, s.would_recommend_pct); return; }
        var scope = document.getElementById('fiSummaryScope').value;
        var url = API + '?action=monthly_summary_live&scope=' + (scope === 'gym' ? 'gym' : 'trainer') + (scope !== 'gym' ? '&trainer_id=' + encodeURIComponent(scope) : '') +
                  '&period_start=' + encodeURIComponent(s.period_start) + '&period_end=' + encodeURIComponent(s.period_end);
        fetch(url, H).then(function(r){ return r.json(); }).then(function(res){
            if (!res.success) return;
            fiRenderSummaryCharts(res.category_averages, res.sentiment_pct, res.would_recommend_pct);
            note.innerHTML = '<i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>Live as of ' + jcFormat.time(new Date()) + ' (' + res.volume + ' responses this period). The text below is from the ' + esc(fiMonthLabel(s.period_start)) + ' snapshot.</div>';
            note.hidden = false;
        });
    };
    window.fiSummaryScopeChanged = function() { fiLoadSummaryPeriods(); };
    function fiLoadSummaryPeriods() {
        var v = document.getElementById('fiSummaryScope').value;
        var url = API + '?action=monthly_summary_periods&scope=' + (v === 'gym' ? 'gym' : 'trainer&trainer_id=' + encodeURIComponent(v));
        fetch(url, H).then(function(r){ return r.json(); }).then(function(res){
            var sel = document.getElementById('fiSummaryMonthPicker');
            while (sel.options.length > 1) sel.remove(1);
            ((res.success && res.periods) || []).forEach(function(p){
                var o = document.createElement('option'); o.value = p.value; o.textContent = p.label + (p.has_feedback ? '' : ' (no submissions)'); sel.appendChild(o);
            });
            sel.value = '';
            fiLoadSummary();
        });
    }
    window.fiLoadSummary = function() {
        var v = document.getElementById('fiSummaryScope').value, period = document.getElementById('fiSummaryMonthPicker').value;
        var url = API + '?action=monthly_summary&scope=' + (v === 'gym' ? 'gym' : 'trainer&trainer_id=' + encodeURIComponent(v));
        if (period) url += '&period_start=' + encodeURIComponent(period + '-01');
        fetch(url, H).then(function(r){ return r.json(); }).then(function(res){
            var s = res.success ? res.summary : null;
            fiCurrentSummary = s;
            document.getElementById('fiSummaryLiveNote').hidden = true;
            setFreshButtons('snapshot');
            fiRenderSummaryCharts(s ? s.category_averages : {}, s ? s.sentiment_pct : {}, s ? s.would_recommend_pct : null);
            document.getElementById('fiSummaryText').textContent = s ? s.summary_text : (period ? 'No summary was generated for this period.' : 'No summary generated yet for this scope. Use "Generate summaries".');
            var pe = document.getElementById('fiSummaryPeriod');
            pe.textContent = s && s.period_start
                ? fiMonthLabel(s.period_start) + (s.is_current_period || period ? '' : ' · most recent period with feedback') + (s.summary_source ? (s.summary_source === 'ai' ? ' · AI-written' : ' · Auto-generated') : '')
                : 'Most recent period';
            var ve = document.getElementById('fiSummaryVerdict');
            if (s && s.verdict) { ve.innerHTML = verdictHtml(s.verdict, s.verdict_note); ve.hidden = false; } else ve.hidden = true;
            document.getElementById('fiSummaryRecs').innerHTML = ((s && s.recommendations) || []).map(function(r){ return '<li>' + esc(r) + '</li>'; }).join('');
            var chips = [], tc = s && s.top_compliments && s.top_compliments[0], tp = s && s.top_complaints && s.top_complaints[0];
            if (tc) chips.push('<span class="jc-badge jc-badge--positive">Most praised: ' + esc(tc.label) + ' (' + tc.count + ')</span>');
            if (tp) chips.push('<span class="jc-badge jc-badge--negative">Top concern: ' + esc(tp.label) + ' (' + tp.count + ')</span>');
            document.getElementById('fiSummaryHighlight').innerHTML = chips.join('');
        });
    };

    // ── Gym sentiment trend (trailing periods or one month) ──
    function fiUpdateGymGranularityOptions() {
        var sel = document.getElementById('fiGymGranularity'), m = !!fiGymSelectedMonth;
        Array.prototype.forEach.call(sel.options, function(o){
            if (o.value === 'day') o.disabled = !m;
            else if (o.value === 'month' || o.value === 'quarter' || o.value === 'year') o.disabled = m;
        });
        if (m && ['month', 'quarter', 'year'].indexOf(sel.value) > -1) sel.value = 'week';
        else if (!m && sel.value === 'day') sel.value = 'month';
    }
    window.fiGymMonthPickerChanged = function() {
        fiGymSelectedMonth = document.getElementById('fiGymMonthPicker').value;
        fiUpdateGymGranularityOptions();
        fiLoadGymTrend();
    };
    function fiLoadGymMonthOptions() {
        fetch(API + '?action=gym_trend_months' + fiBranchQS(), H).then(function(r){ return r.json(); }).then(function(res){
            var sel = document.getElementById('fiGymMonthPicker'), prev = sel.value, months = (res.success && res.months) || [];
            while (sel.options.length > 1) sel.remove(1);
            months.forEach(function(m){ var o = document.createElement('option'); o.value = m.value; o.textContent = m.label; sel.appendChild(o); });
            sel.value = (prev === '' || months.some(function(m){ return m.value === prev; })) ? prev : '';
            fiGymSelectedMonth = sel.value;
            fiUpdateGymGranularityOptions();
            fiLoadGymTrend();
        });
    }
    function fiRenderGymTrendChart(series) {
        jcChart('fiGymTrendChart', {
            type: 'line', labels: series.map(function(p){ return p.period; }), id: 'fiGymTrendChart',
            data: { labels: series.map(function(p){ return p.period; }), datasets: [
                { label: 'Average rating', data: series.map(function(p){ return p.avg_rating; }), jcColor: 'warning', yAxisID: 'y', jcArea: false },
                { label: 'Positive %', data: series.map(function(p){ return p.positive_pct; }), jcColor: 'success', yAxisID: 'y1' },
                { label: 'Negative %', data: series.map(function(p){ return p.negative_pct; }), jcColor: 'brand', yAxisID: 'y1' }
            ] },
            options: {
                spanGaps: true,
                scales: { y: { min: 0, max: 5, position: 'left', ticks: { stepSize: 1, maxTicksLimit: 6 } },
                          y1: { min: 0, max: 100, position: 'right', border: { display: false }, grid: { drawOnChartArea: false }, ticks: { maxTicksLimit: 5, callback: function (v) { return v + '%'; } } } },
                plugins: { tooltip: { callbacks: { label: function (c) { return c.dataset.label + ': ' + (c.parsed.y === null ? '—' : (c.datasetIndex === 0 ? Number(c.parsed.y).toFixed(2) : Number(c.parsed.y).toFixed(0) + '%')); } } } }
            }
        });
    }
    window.fiLoadGymTrend = function() {
        var g = document.getElementById('fiGymGranularity').value;
        if (fiGymSelectedMonth) {
            fetch(API + '?action=gym_trend_month&month=' + encodeURIComponent(fiGymSelectedMonth) + '&granularity=' + (g === 'day' ? 'day' : 'week') + fiBranchQS(), H)
                .then(function(r){ return r.json(); }).then(function(res){ if (res.success) fiRenderGymTrendChart(res.series); });
            return;
        }
        fetch(API + '?action=gym_trend&granularity=' + encodeURIComponent(g) + '&periods=12' + fiBranchQS(), H)
            .then(function(r){ return r.json(); }).then(function(res){ if (res.success) fiRenderGymTrendChart(res.series); });
    };

    // ── Weekly positive / negative volume (diverging bars) ──
    function fiLoadAlertTrend() {
        fetch(API + '?action=alert_trend&weeks=12' + fiBranchQS(), H).then(function(r){ return r.json(); }).then(function(res){
            if (!res.success) return;
            var labels = res.series.map(function(p){ return p.period; });
            jcChart('fiAlertTrendChart', {
                type: 'bar', id: 'fiAlertTrendChart',
                data: { labels: labels, datasets: [
                    { label: 'Positive', data: res.series.map(function(p){ return p.positive_count; }), jcColor: 'success', stack: 'v' },
                    // negated so it sits below the shared zero line; tooltip/axis show plain counts
                    { label: 'Negative', data: res.series.map(function(p){ return -p.negative_count; }), jcColor: 'brand', stack: 'v', borderRadius: { bottomLeft: 6, bottomRight: 6 } }
                ] },
                format: function (v) { return Math.abs(v); },
                options: { scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0, callback: function (v) { return Math.abs(v); } } } },
                           plugins: { tooltip: { callbacks: { label: function (c) { return c.dataset.label + ': ' + Math.abs(c.parsed.y); } } } } }
            });
        });
        fetch(API + '?action=monthly_summary&scope=gym', H).then(function(r){ return r.json(); }).then(function(res){
            var s = res.success ? res.summary : null, el = document.getElementById('fiAlertVerdict');
            if (s && s.verdict && s.verdict !== 'ok') { el.innerHTML = verdictHtml(s.verdict, s.verdict_note, 'Gym-wide: '); el.hidden = false; } else el.hidden = true;
        });
    }

    // ── Trainer roster (composite + 30-day change) ──
    function fiSpark(values, dir) {
        var v = values.filter(function(x){ return x !== null && x !== undefined; });
        if (v.length < 2) return '<span class="jc-text-muted">Not enough history</span>';
        var w = 60, h = 22, pad = 3, min = Math.min.apply(null, v), max = Math.max.apply(null, v), range = (max - min) || 1, step = (w - pad * 2) / (v.length - 1);
        var pts = v.map(function(x, i){ return [pad + i * step, pad + (h - pad * 2) * (1 - (x - min) / range)]; });
        var d = pts.map(function(p, i){ return (i ? 'L' : 'M') + p[0].toFixed(1) + ',' + p[1].toFixed(1); }).join(' '), last = pts[pts.length - 1];
        return '<svg class="fi-spark is-' + (dir || 'flat') + '" width="' + w + '" height="' + h + '" viewBox="0 0 ' + w + ' ' + h + '" aria-hidden="true"><path d="' + d + '"/><circle cx="' + last[0].toFixed(1) + '" cy="' + last[1].toFixed(1) + '" r="3"/></svg>';
    }
    function fiLoadRankings() {
        Promise.all([
            fetch(API + '?action=trainer_rankings' + fiBranchQS(), H).then(function(r){ return r.json(); }),
            fetch(API + '?action=trainer_snapshot_history&days=90' + fiBranchQS(), H).then(function(r){ return r.json(); })
        ]).then(function(results){
            var rk = results[0], hist = (results[1].success && results[1].history) || {};
            if (!rk.success) return;
            var data = (rk.rankings || []).slice().sort(function(a, b){ // biggest decline first — this card is about change
                if (a.delta_30d === null && b.delta_30d === null) return 0;
                if (a.delta_30d === null) return 1; if (b.delta_30d === null) return -1;
                return a.delta_30d - b.delta_30d;
            });
            document.getElementById('fiPerfImprovingCount').textContent = data.filter(function(r){ return r.delta_30d > 0; }).length;
            document.getElementById('fiPerfDecliningCount').textContent = data.filter(function(r){ return r.delta_30d < 0; }).length;
            document.getElementById('fiPerfPendingCount').textContent = data.filter(function(r){ return r.delta_30d === null; }).length;
            document.getElementById('fiRosterBody').innerHTML = data.map(function(r){
                var dir = r.delta_30d === null ? null : (r.delta_30d > 0 ? 'up' : (r.delta_30d < 0 ? 'down' : 'flat'));
                var delta = r.delta_30d === null ? '<span class="jc-text-muted">Awaiting baseline</span>'
                    : '<span class="jc-delta jc-delta--' + dir + '">' + (r.delta_30d > 0 ? '+' : '') + Number(r.delta_30d).toFixed(1) + '</span>';
                var parts = String(r.trainer_name || '').trim().split(/\s+/);
                return '<tr><td><div class="jc-cell-primary"><span class="jc-avatar">' + esc(((parts[0] || '').charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '')).toUpperCase()) + '</span>' +
                        '<div class="jc-cell-text"><div class="jc-cell-name">' + esc(r.trainer_name) + '</div>' + (r.last_calculated ? '<div class="jc-cell-sub">Updated ' + esc(fiTimeAgo(r.last_calculated)) + '</div>' : '') + '</div></div></td>' +
                    '<td class="jc-num">' + (r.composite_score !== null ? Number(r.composite_score).toFixed(1) : '—') + '</td>' +
                    '<td data-sort="' + (r.avg_star_rating !== null ? r.avg_star_rating : -1) + '">' + jcStarsHtml(r.avg_star_rating) + '</td>' +
                    '<td class="jc-num">' + (r.total_reviews || 0) + '</td>' +
                    '<td data-sort="' + (r.delta_30d === null ? -999 : r.delta_30d) + '"><div class="fi-change">' + fiSpark((hist[r.trainer_id] || []).map(function(p){ return p.composite_score; }), dir) + delta + '</div></td></tr>';
            }).join('');
            jcTableRefresh('fiRosterTable');
        });
    }

    // ── Flagged feedback (suspicious queue) ──
    function fiLoadSuspicious() {
        fetch(API + '?action=suspicious_queue', H).then(function(r){ return r.json(); }).then(function(res){
            if (!res.success) return;
            document.getElementById('fiSuspiciousBody').innerHTML = res.items.map(function(it){
                var reasons = (it.suspicious_reasons || '').split(',').filter(Boolean).map(function(r){ return '<span class="jc-badge jc-badge--danger jc-badge--nodot">' + esc(cap(r.replace(/_/g, ' '))) + '</span>'; }).join(' ');
                var context = (it.source === 'trainer' ? 'Trainer: ' + esc(it.trainer_name) : 'Gym feedback') + ' · ' + esc(it.rating) + ' <i class="fa-solid fa-star" aria-hidden="true"></i> · ' + esc(jcFormat.date(it.submitted_at));
                var reviewed = !!it.suspicious_reviewed_at;
                return '<tr data-status="' + (reviewed ? 'reviewed' : 'pending') + '">' +
                    '<td><div class="jc-cell-name">' + esc(it.member_name) + '</div>' + (it.feedback ? '<div class="jc-cell-sub jc-clamp-2" title="' + esc(it.feedback) + '">' + esc(it.feedback) + '</div>' : '') + '</td>' +
                    '<td>' + esc(it.branch_name || '—') + '</td>' +
                    '<td data-priority="low" class="jc-muted">' + context + '</td>' +
                    '<td><span class="fi-reasons">' + reasons + '</span></td>' +
                    '<td>' + (reviewed ? jcStatusBadge('Reviewed', 'Reviewed') : jcStatusBadge('Pending', 'Needs review')) + '</td>' +
                    '<td class="jc-col-actions">' + (reviewed ? '' : '<button type="button" class="jc-btn jc-btn--icon" data-jc-tip="Mark reviewed" aria-label="Mark reviewed" onclick="fiDismissSuspicious(\'' + esc(it.source) + '\',' + parseInt(it.id, 10) + ',this)"><i class="fa-solid fa-check" aria-hidden="true"></i></button>') + '</td></tr>';
            }).join('');
            jcTableRefresh('fiSuspiciousTable');
        });
    }
    window.fiDismissSuspicious = function(source, id, btn) {
        jcBtnLoading(btn, true);
        var fd = new URLSearchParams(); fd.append('action', 'dismiss_suspicious'); fd.append('source', source); fd.append('id', id);
        fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' }, body: fd.toString() })
            .then(function(r){ return r.json(); })
            .then(function(){ jcToast('Marked as reviewed', 'success'); fiLoadSuspicious(); })
            .catch(function(){ jcBtnLoading(btn, false); jcToast('Network error. Please try again.', 'error'); });
    };

    // ── Page actions ──
    window.fiRunIntelligenceBatch = function() {
        var btn = document.getElementById('fiBatchBtn'); jcBtnLoading(btn, true);
        fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' }, body: 'action=run_intelligence_batch' })
            .then(function(r){ return r.json(); })
            .then(function(res){
                jcBtnLoading(btn, false);
                jcToast(res.success ? 'Batch complete: processed ' + res.processed + ', flagged ' + res.suspicious_flagged + ' suspicious.' : (res.message || 'The batch failed.'), res.success ? 'success' : 'error');
                fiLoadSuspicious();
            })
            .catch(function(){ jcBtnLoading(btn, false); jcToast('Network error. Please try again.', 'error'); });
    };
    window.fiRunGenerateSummaries = function() {
        var btn = document.getElementById('fiSummaryBtn'); jcBtnLoading(btn, true);
        fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' }, body: 'action=run_generate_summaries' })
            .then(function(r){ return r.json(); })
            .then(function(res){
                jcBtnLoading(btn, false);
                jcToast(res.success ? res.generated + ' summaries refreshed.' : (res.message || 'Summaries could not be generated.'), res.success ? 'success' : 'error');
                fiLoadSummaryPeriods(); // a fresh run can add this month's first summary
            })
            .catch(function(){ jcBtnLoading(btn, false); jcToast('Network error. Please try again.', 'error'); });
    };

    // Excel export modal: markup lives in the PM shell (#fiExportModal), scoped to this page's branch filter
    window.fiOpenExport = function() {
        var sel = document.getElementById('fiBranchFilter');
        document.getElementById('fiExportBranchLabel').textContent = sel && sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex].textContent : 'All branches';
        showModal('fiExportModal');
    };
    window.fiExportPeriodChanged = function() {
        document.getElementById('fiExportCustomRange').style.display = document.getElementById('fiExportPeriod').value === 'custom' ? '' : 'none';
    };
    window.fiDownloadGymExport = function() {
        var period = document.getElementById('fiExportPeriod').value, params = new URLSearchParams({ period: period });
        if (fiCurrentBranch) params.set('branch_id', fiCurrentBranch);
        if (period === 'custom') {
            var from = document.getElementById('fiExportFrom').value, to = document.getElementById('fiExportTo').value;
            if (!from || !to) { jcAlert({ title: 'Choose both dates', text: 'Pick a From and a To date for a custom range.', variant: 'warning' }); return; }
            params.set('date_from', from); params.set('date_to', to);
        }
        window.open('gym_sentiment_export.php?' + params, '_blank');
        hideModal('fiExportModal');
    };

    function fiRunAll() {
        fiLoadStats();
        fiLoadSummaryPeriods();
        fiLoadGymMonthOptions();
        fiLoadAlertTrend();
        fiLoadRankings();
        fiLoadSuspicious();
        if (FI_DEEP === 'suspicious') setTimeout(function(){ var el = document.getElementById('fiFlagged'); if (el) el.scrollIntoView({ block: 'start' }); }, 60);
    }
    if (typeof Chart === 'undefined') {
        var s = document.createElement('script');
        s.src = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js';
        s.onload = fiRunAll; document.head.appendChild(s);
    } else fiRunAll();
})();
</script>
