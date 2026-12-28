<?php
// ============================================================
// PM Feedback & Ratings — pieces shared by the two pages under the sidebar's
// "Feedback & Ratings" group: project_manager/gym_sentiment.php and
// project_manager/trainer_sentiment.php. Page data comes from
// includes/feedback_view.php (source mode); everything here talks to
// project_manager/rating_admin_api.php, unchanged.
//   pmsPeriod($page)                       — period pills + branch select (GET range/from/to/branch_id)
//   pmsHead($title, $filterLine, $source)  — page head: title, filter line, Export (gym) + More actions
//   pmsSummaryCard($source, $trainers, $branchFiltered) — AI monthly summary (gym-wide, or one trainer)
//   pmsFlaggedCard($source)                — suspicious-feedback review queue for that source
//   pmsCfgPart($cfg) / pmsScript($cfg)     — the page's filters as a live part + the JS behind the above
//                                            (+ the gym Excel export)
// Both pages are live (data-jc-live, assets/js/jc-ui.js): the period pills, branch select, KPI
// tiles, ranking and the feedback table's search / filters / sort / pages swap in place.
// ============================================================

require_once __DIR__ . '/analytics_functions.php';
require_once __DIR__ . '/ui.php';

/** Period + branch from GET, and the filter bar that changes them (same range keys as Analytics). */
function pmsPeriod(string $page): array {
    $range  = anResolveRange($_GET['range'] ?? 'last_6', $_GET['from'] ?? null, $_GET['to'] ?? null);
    $branch = rptResolveBranch($_GET['branch_id'] ?? 0);
    $qs = function (array $over = []) use ($range, $branch, $page) {
        $q = ['range' => $range['key'], 'branch_id' => $branch ?: null];
        if ($range['key'] === 'custom') { $q['from'] = $range['from']; $q['to'] = $range['to']; }
        return $page . '?' . http_build_query(array_merge($q, $over));
    };
    $select = '<label class="jc-sr-only" for="pmsBranchFilter">Branch</label><select id="pmsBranchFilter" class="jc-select" data-jc-nav-select>'
            . '<option value="' . jcE($qs(['branch_id' => null])) . '">All branches</option>';
    foreach (getBranches(true) as $b) {
        $select .= '<option value="' . jcE($qs(['branch_id' => (int)$b['branch_id']])) . '"' . ((int)$b['branch_id'] === $branch ? ' selected' : '') . '>' . jcE($b['branch_name']) . '</option>';
    }
    $select .= '</select>';
    $bar = '<div class="jc-toolbar-row" data-jc-part="filters">'
         . jcPeriodPills(anRangeOptions(), $range['key'], function ($k) use ($qs) { return $qs(['range' => $k, 'from' => null, 'to' => null]); },
             ['from' => $range['from'], 'to' => $range['to'], 'action' => $page, 'hidden' => array_filter(['range' => 'custom', 'branch_id' => $branch ?: null])])
         . $select . '</div>';
    return ['range' => $range, 'branch' => $branch, 'bid' => $branch ?: null, 'bar' => $bar,
            'branchLabel' => rptBranchName($branch ?: null)];
}

function pmsHead(string $title, string $filterLine, string $source): string {
    $export = $source === 'gym'
        ? '<button type="button" class="jc-btn jc-btn--secondary" onclick="pmsOpenExport()"><i class="fa-solid fa-file-export" aria-hidden="true"></i>Export</button>'
        : '';
    $menu = jcRowMenu([
        ['label' => 'Run intelligence batch', 'attrs' => 'onclick="pmsRunBatch()"'],
        ['label' => 'Generate summaries', 'attrs' => 'onclick="pmsRunSummaries()"'],
    ]);
    return '<div class="jc-page-head"><div><h2 class="jc-page-title">' . jcE($title) . '</h2><p class="jc-page-sub" data-jc-part="sub">' . jcE($filterLine) . '</p></div>'
         . '<div class="jc-page-actions">' . $export . $menu . '</div></div>';
}

/** $trainers: [['trainer_id','trainer_name'], …] for the trainer page's scope select. */
function pmsSummaryCard(string $source, array $trainers = [], bool $branchFiltered = false): string {
    $scope = '';
    if ($source === 'trainer') {
        $opts = '';
        foreach ($trainers as $t) $opts .= '<option value="' . (int)$t['trainer_id'] . '">' . jcE($t['trainer_name']) . '</option>';
        $scope = '<label class="jc-sr-only" for="pmsSummaryScope">Trainer</label><select id="pmsSummaryScope" class="jc-select">'
               . ($opts !== '' ? $opts : '<option value="">No active trainers</option>') . '</select>';
    }
    return '<section class="jc-card" id="pmsSummary">'
         . '<div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Monthly summary</h3>'
         . '<p class="jc-card-sub" id="pmsSummaryPeriod">Most recent month</p></div>'
         . '<div class="jc-card-actions">' . $scope
         . '<label class="jc-sr-only" for="pmsSummaryMonth">Month</label><select id="pmsSummaryMonth" class="jc-select"><option value="">Most recent</option></select></div></div>'
         . '<div class="jc-card-body jc-stack">'
         . '<div id="pmsSummaryVerdict" hidden></div>'
         . '<div id="pmsSummaryHighlight" class="jc-chips" hidden></div>'
         . '<p id="pmsSummaryText" class="pms-summary-text">Loading…</p>'
         . '<ul id="pmsSummaryRecs" class="pms-recs" hidden></ul>'
         . ($source === 'gym' ? '<p class="fv-note" id="pmsSummaryNote"' . ($branchFiltered ? '' : ' hidden') . '>Summaries are written gym-wide, so this card isn’t filtered by branch.</p>' : '')
         . '</div></section>';
}

/**
 * The page's current filters for pmsScript, as a live part: after each in-place swap the script
 * re-reads it (Export uses the period and branch on screen; a branch change refreshes the AI
 * summary's trainer list). Put it inside the page's [data-jc-live] root.
 */
function pmsCfgPart(array $cfg): string {
    return '<div hidden data-jc-part="pms-cfg" data-json="' . jcE(json_encode($cfg)) . '"></div>';
}

function pmsFlaggedCard(string $source): string {
    $cols = $source === 'trainer' ? 7 : 6;
    return '<section class="jc-card jc-table-card" id="pmsFlagged">'
         . jcTableToolbar(['title' => 'Flagged feedback', 'count' => 0, 'noun' => 'item', 'placeholder' => 'Search flagged feedback…',
             'filters' => '<select class="jc-select" data-jc-filter="status" aria-label="Status"><option value="">All statuses</option><option value="pending">Needs review</option><option value="reviewed">Reviewed</option></select>'])
         . '<p class="pms-table-note">Caught by the suspicious-feedback check. Covers every branch and date, so the filters above don’t apply.</p>'
         . '<div class="jc-table-wrap"><table class="jc-table" data-jc-table id="pmsFlaggedTable" data-empty-title="No flagged feedback" data-empty-icon="fa-circle-check">'
         . '<thead><tr><th>' . ($source === 'gym' ? 'Ref' : 'Member') . '</th>' . ($source === 'trainer' ? '<th data-priority="low">Trainer</th>' : '')
         . '<th data-priority="low">Branch</th><th>Rating</th><th>Reason</th><th>Status</th><th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th></tr></thead>'
         . '<tbody id="pmsFlaggedBody"><tr class="jc-table-skel"><td colspan="' . $cols . '"><span class="jc-skeleton jc-skeleton--line"></span></td></tr></tbody>'
         . '</table></div></section>';
}

/**
 * $cfg: source ('gym'|'trainer'), live (the page's data-jc-live name), branch (int, 0 = all), branchLabel,
 * from, to, periodLabel, self (this page's URL), trainers (trainer page: the AI summary's scope list),
 * focus ('flagged'|''). The same array goes into pmsCfgPart() inside the live root.
 */
function pmsScript(array $cfg): string {
    ob_start(); ?>
<script>
(function () {
    var API = 'rating_admin_api.php';
    var CFG = <?= json_encode($cfg) ?>;
    var liveRoot = CFG.live ? document.querySelector('[data-jc-live="' + CFG.live + '"]') : null;
    var esc = window.jcEsc;
    function expired(r) { if (r.redirected) { if (window.jcSessionExpired) jcSessionExpired(r.url); else window.location.href = r.url; throw new Error('session expired'); } return r.json(); }
    function getJson(url) { return fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(expired); }
    window.pmsPost = function (fields) {
        var body = new URLSearchParams(); Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
        return fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' }, body: body.toString() }).then(expired);
    };
    var MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    function monthLabel(ps) { var p = String(ps || '').split('-'); return p.length < 2 ? '' : (MONTHS[parseInt(p[1], 10) - 1] || '') + ' ' + p[0]; }
    function cap(s) { return s.charAt(0).toUpperCase() + s.slice(1); }

    // ── AI summary: gym-wide, or the trainer picked in #pmsSummaryScope ──
    var VERDICT = { action: ['danger', 'fa-triangle-exclamation', 'Action recommended'], monitor: ['warning', 'fa-triangle-exclamation', 'Monitor'], ok: ['success', 'fa-circle-check', 'No action needed'] };
    var scopeSel = document.getElementById('pmsSummaryScope'), monthSel = document.getElementById('pmsSummaryMonth');
    function scopeQS() { return CFG.source === 'gym' ? 'scope=gym' : 'scope=trainer&trainer_id=' + encodeURIComponent(scopeSel ? scopeSel.value : ''); }
    function hasScope() { return CFG.source === 'gym' || !!(scopeSel && scopeSel.value); }
    function renderSummary(s, month) {
        var text = document.getElementById('pmsSummaryText'); if (!text) return;
        text.textContent = s ? s.summary_text
            : !hasScope() ? 'No active trainers in this branch.'
            : month ? 'No summary was written for this month.'
            : 'No summary yet. Use More actions → Generate summaries.';
        document.getElementById('pmsSummaryPeriod').textContent = s && s.period_start
            ? monthLabel(s.period_start) + (s.is_current_period || month ? '' : ' · latest month with feedback')
            : 'Most recent month';
        var ve = document.getElementById('pmsSummaryVerdict'), m = s && s.verdict ? (VERDICT[s.verdict] || VERDICT.ok) : null;
        ve.innerHTML = m ? '<div class="jc-alert jc-alert--' + m[0] + '"><i class="fa-solid ' + m[1] + '" aria-hidden="true"></i><div><strong>' + esc(m[2]) + '</strong>' + (s.verdict_note ? ' — ' + esc(s.verdict_note) : '') + '</div></div>' : '';
        ve.hidden = !m;
        var chips = [], tc = s && s.top_compliments && s.top_compliments[0], tp = s && s.top_complaints && s.top_complaints[0];
        if (tc) chips.push('<span class="jc-badge jc-badge--positive">Most praised: ' + esc(tc.label) + ' (' + tc.count + ')</span>');
        if (tp) chips.push('<span class="jc-badge jc-badge--negative">Top concern: ' + esc(tp.label) + ' (' + tp.count + ')</span>');
        var hl = document.getElementById('pmsSummaryHighlight'); hl.innerHTML = chips.join(''); hl.hidden = !chips.length;
        var recs = (s && s.recommendations) || [], ul = document.getElementById('pmsSummaryRecs');
        ul.innerHTML = recs.map(function (r) { return '<li>' + esc(r) + '</li>'; }).join(''); ul.hidden = !recs.length;
    }
    function loadSummary() {
        if (!hasScope()) { renderSummary(null, ''); return; }
        var month = monthSel.value;
        getJson(API + '?action=monthly_summary&' + scopeQS() + (month ? '&period_start=' + encodeURIComponent(month + '-01') : ''))
            .then(function (res) { renderSummary(res.success ? res.summary : null, month); })
            .catch(function () { var t = document.getElementById('pmsSummaryText'); if (t) t.textContent = 'Could not load the summary.'; });
    }
    function loadSummaryMonths() {
        if (!monthSel) return;
        while (monthSel.options.length > 1) monthSel.remove(1);
        monthSel.value = '';
        if (!hasScope()) { renderSummary(null, ''); return; }
        getJson(API + '?action=monthly_summary_periods&' + scopeQS()).then(function (res) {
            ((res.success && res.periods) || []).forEach(function (p) {
                var o = document.createElement('option'); o.value = p.value; o.textContent = p.label + (p.has_feedback ? '' : ' (no submissions)'); monthSel.appendChild(o);
            });
            loadSummary();
        }).catch(function () { loadSummary(); });
    }
    if (monthSel) monthSel.addEventListener('change', loadSummary);
    if (scopeSel) scopeSel.addEventListener('change', loadSummaryMonths);

    // ── Flagged feedback (suspicious queue, this page's source only) ──
    function loadFlagged() {
        var body = document.getElementById('pmsFlaggedBody'); if (!body) return;
        getJson(API + '?action=suspicious_queue').then(function (res) {
            if (!res.success) { body.innerHTML = ''; jcTableRefresh('pmsFlaggedTable'); jcToast(res.message || 'Could not load flagged feedback.', 'error'); return; }
            body.innerHTML = res.items.filter(function (it) { return it.source === CFG.source; }).map(function (it) {
                var reasons = (it.suspicious_reasons || '').split(',').filter(Boolean).map(function (r) { return '<span class="jc-badge jc-badge--danger jc-badge--nodot">' + esc(cap(r.replace(/_/g, ' '))) + '</span>'; }).join(' ');
                var reviewed = !!it.suspicious_reviewed_at;
                // gym check-ins are anonymous to staff (includes/gym_feedback.php): their reference, never a name
                var who = it.source === 'gym'
                    ? '<span class="fvt-ref" title="Anonymous member"><i class="fa-solid fa-user-secret" aria-hidden="true"></i>FB-' + String(parseInt(it.id, 10)).padStart(5, '0') + '</span>'
                    : esc(it.member_name);
                return '<tr data-status="' + (reviewed ? 'reviewed' : 'pending') + '">' +
                    '<td><div class="jc-cell-name">' + who + '</div>' + (it.feedback ? '<div class="jc-cell-sub jc-clamp-2" title="' + esc(it.feedback) + '">' + esc(it.feedback) + '</div>' : '') + '</td>' +
                    (CFG.source === 'trainer' ? '<td data-priority="low">' + esc(it.trainer_name || '—') + '</td>' : '') +
                    '<td data-priority="low">' + esc(it.branch_name || '—') + '</td>' +
                    '<td class="jc-nowrap" data-sort="' + (parseInt(it.rating, 10) || 0) + '">' + jcStarsHtml(it.rating) + '<div class="jc-cell-sub">' + esc(jcFormat.date(it.submitted_at)) + '</div></td>' +
                    '<td><span class="pms-reasons">' + reasons + '</span></td>' +
                    '<td>' + (reviewed ? jcStatusBadge('Reviewed', 'Reviewed') : jcStatusBadge('Pending', 'Needs review')) + '</td>' +
                    '<td class="jc-col-actions">' + (reviewed ? '' : '<button type="button" class="jc-btn jc-btn--icon" data-jc-tip="Mark reviewed" aria-label="Mark reviewed" onclick="pmsDismissFlag(\'' + esc(it.source) + '\',' + parseInt(it.id, 10) + ',this)"><i class="fa-solid fa-check" aria-hidden="true"></i></button>') + '</td></tr>';
            }).join('');
            jcTableRefresh('pmsFlaggedTable');
        }).catch(function () { body.innerHTML = ''; jcTableRefresh('pmsFlaggedTable'); });
    }
    window.pmsDismissFlag = function (source, id, btn) {
        jcBtnLoading(btn, true);
        pmsPost({ action: 'dismiss_suspicious', source: source, id: id })
            .then(function (res) {
                if (res.success) { jcToast('Marked as reviewed', 'success'); loadFlagged(); }
                else { jcBtnLoading(btn, false); jcToast(res.message || 'Could not update this item.', 'error'); }
            })
            .catch(function () { jcBtnLoading(btn, false); jcToast('Network error. Please try again.', 'error'); });
    };

    // ── More actions ──
    window.pmsRunBatch = function () {
        jcToast('Running the intelligence batch…', 'info');
        pmsPost({ action: 'run_intelligence_batch' }).then(function (res) {
            if (!res.success) { jcToast(res.message || 'The batch failed.', 'error'); return; }
            jcToast('Batch complete: processed ' + res.processed + ', flagged ' + res.suspicious_flagged + ' as suspicious.', 'success');
            // newly scored sentiment changes every number here: refresh the same view in place
            if (!(window.jcLiveRefresh && liveRoot && liveRoot.isConnected && jcLiveRefresh(liveRoot)) && typeof window.loadContent === 'function') window.loadContent(CFG.self);
            loadFlagged();
        }).catch(function () { jcToast('Network error. Please try again.', 'error'); });
    };
    window.pmsRunSummaries = function () {
        jcToast('Generating summaries…', 'info');
        pmsPost({ action: 'run_generate_summaries' }).then(function (res) {
            jcToast(res.success ? res.generated + ' summaries refreshed.' : (res.message || 'Summaries could not be generated.'), res.success ? 'success' : 'error');
            if (res.success) loadSummaryMonths();
        }).catch(function () { jcToast('Network error. Please try again.', 'error'); });
    };

<?php if ($cfg['source'] === 'gym'): ?>
    // ── Excel export: modal markup lives in the PM shell (#fiExportModal, its buttons call the fi* names) ──
    window.fiExportPeriodChanged = function () {
        document.getElementById('fiExportCustomRange').style.display = document.getElementById('fiExportPeriod').value === 'custom' ? '' : 'none';
    };
    window.pmsOpenExport = function () {
        if (!document.getElementById('fiExportModal')) return;
        document.getElementById('fiExportBranchLabel').textContent = CFG.branchLabel;
        // start from the period on screen; any preset can still be picked
        document.getElementById('fiExportPeriod').value = 'custom';
        document.getElementById('fiExportFrom').value = CFG.from;
        document.getElementById('fiExportTo').value = CFG.to;
        window.fiExportPeriodChanged();
        showModal('fiExportModal');
    };
    window.fiDownloadGymExport = function () {
        var period = document.getElementById('fiExportPeriod').value, params = new URLSearchParams({ period: period });
        if (CFG.branch) params.set('branch_id', CFG.branch);
        if (period === 'custom') {
            var from = document.getElementById('fiExportFrom').value, to = document.getElementById('fiExportTo').value;
            if (!from || !to) { jcAlert({ title: 'Choose both dates', text: 'Pick a From and a To date for a custom range.', variant: 'warning' }); return; }
            params.set('date_from', from); params.set('date_to', to);
        }
        window.open('gym_sentiment_export.php?' + params, '_blank');
        hideModal('fiExportModal');
    };
<?php endif; ?>

    // ── Live page: each in-place swap brings the filters on screen (pms-cfg part) ──
    if (liveRoot) liveRoot.addEventListener('jc:live', function () {
        var el = liveRoot.querySelector('[data-jc-part="pms-cfg"]'), next;
        try { next = JSON.parse(el.getAttribute('data-json')); } catch (e) { return; }
        var branchChanged = next.branch !== CFG.branch;
        CFG = next;
        if (!branchChanged) return;
        var note = document.getElementById('pmsSummaryNote'); if (note) note.hidden = !CFG.branch;
        if (scopeSel && CFG.trainers) {
            // the AI summary can be read for the branch's active trainers: keep the pick if it's still there
            var keep = scopeSel.value;
            scopeSel.innerHTML = CFG.trainers.length
                ? CFG.trainers.map(function (t) { return '<option value="' + parseInt(t.trainer_id, 10) + '">' + esc(t.trainer_name) + '</option>'; }).join('')
                : '<option value="">No active trainers</option>';
            if ([].some.call(scopeSel.options, function (o) { return o.value === keep; })) scopeSel.value = keep;
            loadSummaryMonths();
        }
    });

    loadSummaryMonths();
    loadFlagged();
    if (CFG.focus === 'flagged') setTimeout(function () { var el = document.getElementById('pmsFlagged'); if (el) el.scrollIntoView({ block: 'start' }); }, 60);
})();
</script>
<?php
    return ob_get_clean();
}
