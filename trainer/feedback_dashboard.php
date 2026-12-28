<?php
// ============================================================
// TRAINER — Feedback Intelligence Dashboard
// Place in: /JC/trainer/feedback_dashboard.php
//
// Fragment (SPA-loaded via loadContent()) AND directly browsable, same
// convention as the rest of trainer/*.php. Renders a lightweight HTML
// skeleton; all data comes from trainer/feedback_api.php (AJAX), same
// client-rendered pattern as project_manager/trainer_feedback.php.
//
// UI reuses the shell's existing design system verbatim — .page-title,
// .stats-grid/.stat-card, .card/.card-header/.card-header-title/.card-body,
// .empty-state, .badge-*, .table — all defined in trainer/dashboard.php's
// shell CSS (see :root custom properties there). No new visual language
// is introduced here.
//
// Anonymity: this page never receives member identity from the API —
// that's enforced server-side in feedback_api.php's queries, not here.
// ============================================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

$auth->requireRole(['trainer']);

$user_id = $_SESSION['user_id'];
$db      = Database::getInstance();

$trainer = $db->query("SELECT t.trainer_id FROM trainers t WHERE t.user_id = :uid")
              ->bind(':uid', $user_id)->single();

if (!$trainer) {
    echo '<div class="alert alert-danger">Trainer not found</div>';
    exit();
}
?>

<div class="page-title">
    <h2><i class="fas fa-star-half-alt"></i> My Feedback Dashboard</h2>
    <p>What your members say about your sessions — anonymous by design.</p>
</div>

<!-- Skeleton loading state -->
<div id="fdSkeleton" aria-hidden="true">
    <div class="stats-grid mb-4">
        <div class="fd-skel fd-skel--stat"></div>
        <div class="fd-skel fd-skel--stat"></div>
        <div class="fd-skel fd-skel--stat"></div>
        <div class="fd-skel fd-skel--stat"></div>
    </div>
    <div class="fd-skel fd-skel--card mb-4"></div>
    <div class="row g-4 mb-4">
        <div class="col-lg-7"><div class="fd-skel fd-skel--chart"></div></div>
        <div class="col-lg-5"><div class="fd-skel fd-skel--chart"></div></div>
    </div>
</div>

<div id="fdContent" style="display:none;" role="region" aria-label="Feedback dashboard content" aria-live="polite">

    <!-- KPI Summary -->
    <div class="stats-grid mb-4">
        <div class="stat-card">
            <div class="d-flex justify-content-between align-items-start">
                <div><div class="stat-label">Performance Score</div><div class="stat-value" id="fdComposite">—</div></div>
                <div class="stat-icon"><i class="fas fa-gauge-high" aria-hidden="true"></i></div>
            </div>
            <div class="stat-footer">Weighted: rating, sentiment, completion, punctuality, retention</div>
            <div class="stat-footer" id="fdCachedAsOf" style="font-size:11px;color:#8a8f98;"></div>
        </div>
        <div class="stat-card">
            <div class="d-flex justify-content-between align-items-start">
                <div><div class="stat-label">Average Rating</div><div class="stat-value" id="fdAvgRating">—</div></div>
                <div class="stat-icon"><i class="fas fa-star" aria-hidden="true"></i></div>
            </div>
            <div class="stat-footer" id="fdReviewCount">—</div>
        </div>
        <div class="stat-card">
            <div class="d-flex justify-content-between align-items-start">
                <div><div class="stat-label">Session Completion</div><div class="stat-value" id="fdCompletion">—</div></div>
                <div class="stat-icon"><i class="fas fa-calendar-check" aria-hidden="true"></i></div>
            </div>
            <div class="stat-footer" id="fdSessionVolume">—</div>
        </div>
        <div class="stat-card">
            <div class="d-flex justify-content-between align-items-start">
                <div><div class="stat-label">Would Recommend</div><div class="stat-value" id="fdRecommend">—</div></div>
                <div class="stat-icon"><i class="fas fa-thumbs-up" aria-hidden="true"></i></div>
            </div>
            <div class="stat-footer" id="fdThisMonthVolume">—</div>
        </div>
    </div>

    <!-- Charts -->
    <div class="row g-4 mb-4">
        <div class="col-lg-7">
            <div class="card h-100" data-jc-chart-card>
                <div class="card-header">
                    <h3 class="card-header-title"><i class="fas fa-chart-line" aria-hidden="true"></i> Rating &amp; Sentiment Trend</h3>
                    <div class="jc-card-actions">
                        <label class="visually-hidden" for="fdGranularity">Trend time period</label>
                        <select id="fdGranularity" class="form-select form-select-sm" style="width:auto;" onchange="fdLoadTrend()">
                            <option value="week">Weekly</option>
                            <option value="month" selected>Monthly</option>
                            <option value="quarter">Quarterly</option>
                            <option value="year">Yearly</option>
                        </select>
                    </div>
                </div>
                <div class="jc-chart-body"><div class="jc-chart-box fd-chart-canvas-wrap"><canvas id="fdTrendChart" role="img" aria-label="Line chart of average rating and positive sentiment percentage over time"></canvas></div></div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card h-100" data-jc-chart-card>
                <div class="card-header"><h3 class="card-header-title"><i class="fas fa-chart-pie" aria-hidden="true"></i> Category Breakdown</h3></div>
                <div class="jc-chart-body"><div class="jc-chart-box fd-chart-canvas-wrap"><canvas id="fdRadarChart" role="img" aria-label="Radar chart of average rating per feedback category"></canvas></div></div>
            </div>
        </div>
    </div>

    <div class="row g-4 mb-4">
        <div class="col-lg-6">
            <div class="card h-100" data-jc-chart-card>
                <div class="card-header"><h3 class="card-header-title"><i class="fas fa-face-smile" aria-hidden="true"></i> Emotion Distribution</h3></div>
                <div class="jc-chart-body"><div class="jc-chart-box fd-chart-canvas-wrap fd-chart-canvas-wrap--sm"><canvas id="fdEmotionChart" role="img" aria-label="Bar chart of detected emotions across all feedback"></canvas></div></div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100" data-jc-chart-card>
                <div class="card-header"><h3 class="card-header-title"><i class="fas fa-chart-bar" aria-hidden="true"></i> Rating Distribution</h3></div>
                <div class="jc-chart-body"><div class="jc-chart-box fd-chart-canvas-wrap fd-chart-canvas-wrap--sm"><canvas id="fdRatingChart" role="img" aria-label="Bar chart of how many 1 to 5 star ratings were received"></canvas></div></div>
            </div>
        </div>
    </div>

    <!-- Monthly summary -->
    <div class="card mb-4">
        <div class="card-header">
            <h3 class="card-header-title"><i class="fas fa-file-lines" aria-hidden="true"></i> Monthly Summary</h3>
            <span id="fdSummaryAsOf" style="font-size:11px;color:#8a8f98;margin-left:8px;"></span>
        </div>
        <div class="card-body">
            <div id="fdSummaryVerdict" style="display:none;"></div>
            <div id="fdSummaryHighlight" class="fd-ai-highlight"></div>
            <p id="fdSummaryText" class="mb-3">—</p>

            <div class="row g-3 mb-1">
                <div class="col-sm-6">
                    <div class="fd-sub-label"><i class="fas fa-circle-check" aria-hidden="true"></i> Top Performing Categories</div>
                    <div id="fdStrengths" class="fd-chip-list"></div>
                </div>
                <div class="col-sm-6">
                    <div class="fd-sub-label"><i class="fas fa-arrow-trend-down" aria-hidden="true"></i> Improvement Areas</div>
                    <div id="fdWeaknesses" class="fd-chip-list"></div>
                </div>
            </div>

            <div id="fdRecommendations" class="mt-3"></div>
        </div>
    </div>

    <!-- Detailed: recurring themes -->
    <div class="card mb-4">
        <div class="card-header"><h3 class="card-header-title"><i class="fas fa-comments" aria-hidden="true"></i> Recurring Feedback Themes</h3></div>
        <div class="card-body p-0">
            <table class="table table-hover mb-0">
                <caption class="visually-hidden">Themes mentioned repeatedly across your feedback, with mention counts</caption>
                <thead>
                    <tr><th scope="col">Theme</th><th scope="col">Type</th><th scope="col">Mentions</th></tr>
                </thead>
                <tbody id="fdThemesBody"></tbody>
            </table>
            <div id="fdThemesEmpty" style="display:none;"></div>
        </div>
    </div>

    <!-- Recent feedback -->
    <div class="card mb-4">
        <div class="card-header"><h3 class="card-header-title"><i class="fas fa-user-secret" aria-hidden="true"></i> Recent Feedback <span class="text-muted fw-normal small">(always anonymous)</span></h3></div>
        <div class="card-body"><div id="fdRecentFeedback"></div></div>
    </div>

</div>

<style>
/* ── Trainer Feedback Dashboard — layout/utility additions only.
   Colors, radius, shadows, spacing all pull from the shell's existing
   CSS custom properties (--surface, --border, --text, --radius, etc.)
   defined in trainer/dashboard.php — nothing new is introduced here. ── */
.fd-sub-label { font-size: var(--jc-fs-meta); font-weight: 600; color: var(--text-muted); text-transform: uppercase; letter-spacing: .05em; margin-bottom: var(--jc-space-2); }

/* Fixed-height chart boxes (jcChart draws with maintainAspectRatio:false, so
   the box sets the height; these override .jc-chart-box's 280px default).
   The charts themselves — red palette, numbers on the chart, the header's
   "Values" switch — come from jcChart in assets/js/jc-ui.js. */
.jc-chart-box.fd-chart-canvas-wrap { height: 260px; }
.jc-chart-box.fd-chart-canvas-wrap--sm { height: 240px; }
@media (max-width: 480px) {
    .jc-chart-box.fd-chart-canvas-wrap { height: 240px; }
    .jc-chart-box.fd-chart-canvas-wrap--sm { height: 220px; }
}
/* AI Insights emphasis — thin accent border + label, same treatment used on the admin analytics page for consistency between the two dashboards. No new color: reuses the existing --red accent. */
.fd-ai-highlight { display: flex; flex-wrap: wrap; gap: var(--jc-space-2); margin-bottom: var(--jc-space-3); }

/* Verdict banner — same visual language as the
   PM Feedback Intelligence page's .fi-verdict/.fi-badge (project_manager/
   feedback_analytics.php), re-scoped here so this reads as one system
   rather than a second, differently-designed summary card. */
.fd-verdict { display: flex; align-items: flex-start; gap: var(--jc-space-2); padding: var(--jc-space-3) var(--jc-space-4); border-radius: var(--radius-sm); font-size: 13px; line-height: 1.4; margin-bottom: var(--jc-space-3); border: 1px solid; }
.fd-verdict i { margin-top: 2px; flex-shrink: 0; }
.fd-verdict strong { font-weight: 700; }
.fd-verdict--action { background: rgba(220,53,69,.08); border-color: rgba(220,53,69,.25); color: #dc3545; }
.fd-verdict--monitor { background: rgba(245,158,11,.1); border-color: rgba(245,158,11,.3); color: #b45309; }
[data-theme="dark"] .fd-verdict--monitor { color: #f59e0b; }
.fd-verdict--ok { background: rgba(22,163,74,.08); border-color: rgba(22,163,74,.25); color: #16a34a; }
.fd-verdict span.fd-verdict-text { color: var(--text); font-weight: 400; }
.fd-chip-list { display: flex; flex-wrap: wrap; gap: var(--jc-space-2); }
.fd-rec-item { display: flex; gap: var(--jc-space-3); padding: 6px 0; font-size: 13px; color: var(--text); }
.fd-rec-item i { color: var(--warning); margin-top: 3px; flex-shrink: 0; }

.fd-fb-card { border: 1px solid var(--border); border-radius: var(--radius-sm); padding: var(--jc-space-4); margin-bottom: var(--jc-space-3); }
.fd-fb-card:last-child { margin-bottom: 0; }
.fd-fb-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: var(--jc-space-2); flex-wrap: wrap; gap: var(--jc-space-2); }
.fd-fb-stars { color: var(--warning); font-size: 13px; letter-spacing: 1px; }
.fd-fb-emotion { font-size: var(--jc-fs-meta); color: var(--text-muted); }
.fd-fb-text { font-size: 13.5px; color: var(--text); margin: 6px 0; line-height: 1.5; }
.fd-fb-factors { display: flex; flex-wrap: wrap; gap: var(--jc-space-2); margin-top: var(--jc-space-2); }
.fd-fb-date { font-size: var(--jc-fs-meta); color: var(--text-light); font-variant-numeric: tabular-nums; }

/* Skeleton loading (token-based, no new palette) */
.fd-skel { position: relative; overflow: hidden; background: var(--surface-2); border: 1px solid var(--border); border-radius: var(--radius); }
.fd-skel::after {
    content: ''; position: absolute; inset: 0;
    background: linear-gradient(90deg, transparent, rgba(255,255,255,.35), transparent);
    animation: fd-shimmer 1.4s infinite;
}
[data-theme="dark"] .fd-skel::after { background: linear-gradient(90deg, transparent, rgba(255,255,255,.06), transparent); }
@keyframes fd-shimmer { from { transform: translateX(-100%); } to { transform: translateX(100%); } }
.fd-skel--stat { height: 104px; }
.fd-skel--card { height: 120px; }
.fd-skel--chart { height: 320px; }

#fdContent { animation: fd-fade-in .25s ease-in; }
@keyframes fd-fade-in { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: translateY(0); } }

/* Visible focus indicator (matches the red-accent focus ring already used on .jc-input) */
.fd-fb-card:focus-visible, #fdContent a:focus-visible, #fdContent button:focus-visible, #fdContent select:focus-visible {
    outline: none; box-shadow: 0 0 0 3px rgba(220,53,69,.25); border-radius: var(--radius-xs);
}
</style>

<script>
(function(){
    var FD_CATEGORY_LABELS = {
        communication: 'Communication', professionalism: 'Professionalism', knowledge: 'Knowledge',
        motivation: 'Motivation', effectiveness: 'Workout Effectiveness', punctuality: 'Punctuality', safety: 'Safety'
    };
    var FD_EMOTION_LABELS = {
        joy: 'Joy', anger: 'Anger', sadness: 'Sadness', fear: 'Fear', surprise: 'Surprise', disgust: 'Disgust', neutral: 'Neutral'
    };
    var FD_VERDICT_META = {
        action:  { icon: 'fa-triangle-exclamation', label: 'Action recommended' },
        monitor: { icon: 'fa-eye',                  label: 'Monitor' },
        ok:      { icon: 'fa-circle-check',         label: 'No action needed' }
    };
    var fdTrendChart, fdRadarChart, fdEmotionChart, fdRatingChart;

    function fdEsc(s) {
        var el = document.createElement('div');
        el.textContent = (s == null ? '' : String(s));
        return el.innerHTML;
    }

    // Mirrors includes/functions.php's timeAgo() exactly (same thresholds,
    // same "Mon D, YYYY" fallback past 30 days) so a cached value reads the
    // same way whether it's rendered server-side or, like here, client-side
    // from an AJAX payload.
    function fdTimeAgo(dtStr) {
        if (!dtStr) return '';
        var t = new Date(String(dtStr).replace(' ', 'T')).getTime();
        if (isNaN(t)) return '';
        var diff = Math.floor((Date.now() - t) / 1000);
        if (diff < 60) return diff + ' seconds ago';
        if (diff < 3600) return Math.floor(diff / 60) + ' minutes ago';
        if (diff < 86400) return Math.floor(diff / 3600) + ' hours ago';
        if (diff < 2592000) return Math.floor(diff / 86400) + ' days ago';
        return new Date(t).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function fdLoadChartJs(cb) {
        if (typeof Chart !== 'undefined') { cb(); return; }
        var s = document.createElement('script');
        s.src = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js';
        s.onload = cb;
        document.head.appendChild(s);
    }

    function fdShowContent() {
        var skel = document.getElementById('fdSkeleton');
        var content = document.getElementById('fdContent');
        if (skel) skel.style.display = 'none';
        if (content) content.style.display = '';
    }

    function fdInit() {
        fetch('feedback_api.php?action=dashboard', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function(r){ return r.json(); })
            .then(function(res){
                if (!res.success) {
                    document.getElementById('fdSkeleton').innerHTML = '<div class="empty-state"><i class="fas fa-triangle-exclamation"></i><p>Could not load your feedback data. Please try again.</p></div>';
                    return;
                }
                fdRenderStats(res);
                fdRenderSummary(res);
                fdRenderChips(res);
                fdRenderThemes(res);
                fdRenderRecent(res);
                fdShowContent();
                fdLoadChartJs(function(){
                    if (typeof jcChart !== 'function') return; // jcChart comes with the trainer shell (assets/js/jc-ui.js)
                    fdRenderEmotionChart(res.all_time.emotion_distribution);
                    fdRenderRatingChart(res.all_time.rating_distribution);
                    fdRenderRadarChart(res.cached);
                    fdLoadTrend();
                });
            })
            .catch(function(){
                document.getElementById('fdSkeleton').innerHTML = '<div class="empty-state"><i class="fas fa-wifi"></i><p>Network error loading feedback data.</p></div>';
            });
    }

    function fdRenderStats(res) {
        var c = res.cached || {};
        document.getElementById('fdComposite').textContent = c.composite_score !== null && c.composite_score !== undefined ? Number(c.composite_score).toFixed(1) : '—';
        document.getElementById('fdAvgRating').textContent = c.avg_star_rating !== null && c.avg_star_rating !== undefined ? Number(c.avg_star_rating).toFixed(1) + ' ★' : '—';
        document.getElementById('fdReviewCount').textContent = (c.total_reviews || 0) + ' total review' + (c.total_reviews === 1 ? '' : 's');
        // Composite score, average rating, and the category radar chart all
        // come from the trainer_ratings cache (refreshed nightly, on demand,
        // or right after a new rating comes in) — this note is the only
        // thing on the page telling you how fresh that is.
        var asOfEl = document.getElementById('fdCachedAsOf');
        asOfEl.textContent = c.last_calculated ? ('Score & rating as of ' + fdTimeAgo(c.last_calculated)) : '';
        // Session Completion and Would Recommend are both computed live
        // (not from the cache above) specifically so this tile's main
        // number and its footer count can never disagree.
        var comp = res.sessions ? res.sessions.completion_rate : null;
        document.getElementById('fdCompletion').textContent = comp !== null && comp !== undefined ? Number(comp).toFixed(0) + '%' : '—';
        document.getElementById('fdSessionVolume').textContent = res.sessions ? (res.sessions.completed + ' of ' + res.sessions.resolved + ' resolved sessions') : '—';
        var rec = res.live_recommend_pct;
        document.getElementById('fdRecommend').textContent = rec !== null && rec !== undefined ? Number(rec).toFixed(0) + '%' : '—';
        document.getElementById('fdThisMonthVolume').textContent = (res.this_month ? res.this_month.volume : 0) + ' feedback entries this month';
    }

    function fdRenderSummary(res) {
        var s = res.summary;
        document.getElementById('fdSummaryText').textContent = s && s.summary_text ? s.summary_text : 'No summary for this month yet — check back after you receive some feedback.';
        // ai_feedback_summaries is its own separate cache (monthly cadence,
        // via cron/generate_ai_summaries.php or the PM's "Generate Summaries
        // Now" button) — different refresh schedule than trainer_ratings
        // above, so it gets its own "as of" note rather than sharing one.
        document.getElementById('fdSummaryAsOf').textContent = (s && s.generated_at) ? ('as of ' + fdTimeAgo(s.generated_at)) : '';
        var recWrap = document.getElementById('fdRecommendations');
        var recs = (s && s.recommendations) || [];
        recWrap.innerHTML = recs.length
            ? recs.map(function(r){ return '<div class="fd-rec-item"><i class="fas fa-lightbulb" aria-hidden="true"></i><span>' + fdEsc(r) + '</span></div>'; }).join('')
            : '';

        // "Does this need my attention?" signal, same fiComputeVerdict() output
        // the PM analytics page shows — trainers previously had no way to see
        // this at all, even though it was already being computed and saved.
        var verdictEl = document.getElementById('fdSummaryVerdict');
        if (s && s.verdict) {
            var vMeta = FD_VERDICT_META[s.verdict] || FD_VERDICT_META.ok;
            verdictEl.className = 'fd-verdict fd-verdict--' + s.verdict;
            verdictEl.innerHTML = '<i class="fas ' + vMeta.icon + '" aria-hidden="true"></i> <span><strong>' + fdEsc(vMeta.label) + '</strong>' +
                (s.verdict_note ? ' <span class="fd-verdict-text">— ' + fdEsc(s.verdict_note) + '</span>' : '') + '</span>';
            verdictEl.style.display = '';
        } else {
            verdictEl.style.display = 'none';
        }

        // Inline top-theme highlight — same data the Recurring Feedback Themes
        // table below uses, surfaced here too so the single most useful fact
        // is visible without scrolling.
        var highlight = document.getElementById('fdSummaryHighlight');
        var chips = [];
        var topCompliment = s && s.top_compliments && s.top_compliments[0];
        var topComplaint = s && s.top_complaints && s.top_complaints[0];
        if (topCompliment) chips.push('<span class="badge badge-success"><i class="fas fa-thumbs-up" aria-hidden="true"></i> Most praised: ' + fdEsc(topCompliment.label) + ' (' + topCompliment.count + ')</span>');
        if (topComplaint) chips.push('<span class="badge badge-danger"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> Top concern: ' + fdEsc(topComplaint.label) + ' (' + topComplaint.count + ')</span>');
        highlight.innerHTML = chips.join('');
    }

    function fdRenderChips(res) {
        var at = res.all_time || {};
        var sEl = document.getElementById('fdStrengths');
        var wEl = document.getElementById('fdWeaknesses');
        var strengths = Object.keys(at.strengths || {});
        var weaknesses = Object.keys(at.weaknesses || {});
        sEl.innerHTML = strengths.length
            ? strengths.map(function(k){ return '<span class="badge badge-success"><i class="fas fa-check" aria-hidden="true"></i> ' + fdEsc(FD_CATEGORY_LABELS[k] || k) + ' (' + Number(at.strengths[k]).toFixed(1) + ')</span>'; }).join('')
            : '<span class="text-muted small">Not enough data yet to identify standout categories.</span>';
        wEl.innerHTML = weaknesses.length
            ? weaknesses.map(function(k){ return '<span class="badge badge-danger"><i class="fas fa-arrow-down" aria-hidden="true"></i> ' + fdEsc(FD_CATEGORY_LABELS[k] || k) + ' (' + Number(at.weaknesses[k]).toFixed(1) + ')</span>'; }).join('')
            : '<span class="text-muted small">No recurring improvement areas — keep it up!</span>';
    }

    function fdRenderThemes(res) {
        var at = res.all_time || {};
        var compliments = (at.recurring_compliments || []).map(function(i){ return { label: i.label, count: i.count, type: 'Compliment' }; });
        var complaints = (at.recurring_complaints || []).map(function(i){ return { label: i.label, count: i.count, type: 'Complaint' }; });
        var all = compliments.concat(complaints).sort(function(a,b){ return b.count - a.count; });
        var body = document.getElementById('fdThemesBody');
        var empty = document.getElementById('fdThemesEmpty');
        var table = body.closest('table');
        if (!all.length) {
            table.style.display = 'none';
            empty.style.display = '';
            empty.innerHTML = '<div class="empty-state"><i class="fas fa-comment-slash"></i><p>Nothing recurring yet — themes appear once patterns emerge across several feedback entries.</p></div>';
            return;
        }
        table.style.display = '';
        empty.style.display = 'none';
        body.innerHTML = all.map(function(i){
            var badgeClass = i.type === 'Compliment' ? 'badge-success' : 'badge-danger';
            return '<tr><td>' + fdEsc(i.label) + '</td><td><span class="badge ' + badgeClass + '">' + i.type + '</span></td><td>' + i.count + ' mention' + (i.count === 1 ? '' : 's') + '</td></tr>';
        }).join('');
    }

    function fdRenderRecent(res) {
        var wrap = document.getElementById('fdRecentFeedback');
        var items = res.recent_feedback || [];
        if (!items.length) {
            wrap.innerHTML = '<div class="empty-state"><i class="fas fa-inbox"></i><p>No feedback yet. Analytics will appear once members submit reviews.</p></div>';
            return;
        }
        wrap.innerHTML = items.map(function(f){
            var stars = '';
            for (var i = 1; i <= 5; i++) stars += (i <= f.rating ? '★' : '☆');
            var sentBadgeClass = f.sentiment_label === 'Positive' ? 'badge-success' : (f.sentiment_label === 'Negative' ? 'badge-danger' : 'badge-secondary');
            var sentBadge = f.sentiment_label ? '<span class="badge ' + sentBadgeClass + '">' + f.sentiment_label +
                (f.sentiment_score != null ? ' · ' + Math.round(f.sentiment_score * 100) + '%' : '') + '</span>' : '';
            var emo = f.emotion_friendly ? '<span class="fd-fb-emotion"><i class="fas fa-face-smile" aria-hidden="true"></i> ' + fdEsc(f.emotion_friendly) + '</span>' : '';
            var factors = '';
            (f.strengths || []).forEach(function(s){ factors += '<span class="badge badge-success">' + fdEsc(s.label) + '</span>'; });
            (f.weaknesses || []).forEach(function(w){ factors += '<span class="badge badge-danger">' + fdEsc(w.label) + '</span>'; });
            var rec = f.would_recommend === 1 ? '<span class="badge badge-success"><i class="fas fa-thumbs-up" aria-hidden="true"></i> Would recommend</span>' : (f.would_recommend === 0 ? '<span class="badge badge-secondary"><i class="fas fa-thumbs-down" aria-hidden="true"></i> Would not recommend</span>' : '');
            return '<div class="fd-fb-card">' +
                '<div class="fd-fb-head"><span class="fd-fb-stars" aria-label="' + f.rating + ' out of 5 stars">' + stars + '</span>' + sentBadge + emo + rec + '<span class="fd-fb-date ms-auto">' + fdEsc(f.rated_at) + '</span></div>' +
                (f.feedback ? '<div class="fd-fb-text">&ldquo;' + fdEsc(f.feedback) + '&rdquo;</div>' : '<div class="fd-fb-text text-muted fst-italic">No written comment.</div>') +
                (factors ? '<div class="fd-fb-factors">' + factors + '</div>' : '') +
                '</div>';
        }).join('');
    }

    // All four charts go through jcChart (assets/js/jc-ui.js): the trainer
    // shell's red palette, the numbers on the chart, and the card header's
    // "Values" switch to hide them (remembered per chart in this browser).
    function fdRenderEmotionChart(dist) {
        if (!document.getElementById('fdEmotionChart') || !dist) return;
        var labels = Object.keys(dist).map(function(k){ return FD_EMOTION_LABELS[k] || k; });
        var data = Object.keys(dist).map(function(k){ return Number(dist[k]) || 0; });
        fdEmotionChart = jcChart('fdEmotionChart', {
            type: 'hbar',
            labels: labels,
            series: [{ label: 'Mentions', data: data }],
            emptyText: 'No emotions detected yet',
            options: { scales: { x: { ticks: { precision: 0 } } } }
        });
    }

    function fdRenderRatingChart(dist) {
        if (!document.getElementById('fdRatingChart') || !dist) return;
        var labels = ['1 ★', '2 ★', '3 ★', '4 ★', '5 ★'];
        var data = [dist['1']||0, dist['2']||0, dist['3']||0, dist['4']||0, dist['5']||0];
        fdRatingChart = jcChart('fdRatingChart', {
            type: 'bar',
            labels: labels,
            series: [{ label: 'Ratings', data: data }],
            emptyText: 'No ratings yet',
            options: { scales: { y: { ticks: { precision: 0 } } } }
        });
    }

    function fdRenderRadarChart(cached) {
        if (!document.getElementById('fdRadarChart') || !cached) return;
        var keys = ['communication','professionalism','knowledge','motivation','effectiveness','punctuality','safety'];
        var labels = keys.map(function(k){ return FD_CATEGORY_LABELS[k]; });
        // a category nobody has rated yet stays off the chart (no misleading "0.0")
        var data = keys.map(function(k){ var v = cached['avg_' + k]; return v !== null && v !== undefined ? Number(v) : null; });
        fdRadarChart = jcChart('fdRadarChart', {
            type: 'radar',
            labels: labels,
            series: [{ label: 'Category Average', data: data }],
            format: 'rating',
            emptyText: 'No category ratings yet',
            options: { spanGaps: true, scales: { r: { min: 0, max: 5, ticks: { stepSize: 1 } } } }
        });
    }

    window.fdLoadTrend = function() {
        var granularity = document.getElementById('fdGranularity').value;
        fetch('feedback_api.php?action=trend&granularity=' + encodeURIComponent(granularity) + '&periods=12', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function(r){ return r.json(); })
            .then(function(res){
                if (!res.success || !document.getElementById('fdTrendChart') || typeof jcChart !== 'function') return;
                var labels = res.series.map(function(p){ return p.period; });
                var ratings = res.series.map(function(p){ return p.avg_rating; });
                var positivePct = res.series.map(function(p){ return p.positive_pct; });
                fdTrendChart = jcChart('fdTrendChart', {
                    type: 'line',
                    format: 'rating',
                    emptyText: 'No feedback in this period yet',
                    data: {
                        labels: labels,
                        datasets: [
                            { label: 'Avg Rating (1-5)', data: ratings, yAxisID: 'y', jcFormat: 'rating' },
                            { label: 'Positive Sentiment %', data: positivePct, yAxisID: 'y1', jcFormat: 'percent' }
                        ]
                    },
                    options: {
                        scales: {
                            y:  { min: 0, max: 5, ticks: { stepSize: 1, maxTicksLimit: 6 }, title: { display: true, text: 'Avg Rating' } },
                            y1: { type: 'linear', position: 'right', min: 0, max: 100, border: { display: false },
                                  grid: { drawOnChartArea: false, drawTicks: false },
                                  ticks: { maxTicksLimit: 5, padding: 8, callback: function(v){ return v + '%'; } },
                                  title: { display: true, text: 'Positive %' } }
                        },
                        plugins: { tooltip: { callbacks: { label: function(c) {
                            var v = c.parsed.y;
                            if (v === null || v === undefined) return c.dataset.label + ': —';
                            return c.dataset.label + ': ' + (c.dataset.yAxisID === 'y1' ? Math.round(v) + '%' : Number(v).toFixed(1));
                        } } } }
                    }
                });
            });
    };

    fdInit();
})();
</script>
