<?php
// ============================================================
// PROJECT MANAGER — Feedback & Ratings (moderation)
// Fragment loaded into the PM shell via loadContent(). Counterpart of
// feedback_analytics.php (analytics). Single home for:
//   - Trainer overview (trainer_ratings cache: composite, avg, sentiment)
//   - Per-trainer feedback moderation (hide/unhide, promote testimonial)
//   - Testimonial publish workflow (pending → published/rejected → featured).
//     "Published" is a draft->live gate; the DB enum stays 'approved'
//     (display label only, see tfStatusLabel()).
//   - Gym sentiment (separate system from trainer ratings) + Excel export
// All data flows through rating_admin_api.php (unchanged).
// ============================================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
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
$tfInitialTab = in_array($_GET['tab'] ?? '', ['gym', 'testimonials'], true) ? $_GET['tab'] : 'overview';
?>
<div class="jc-page tf-page">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Feedback &amp; Ratings</h2>
            <p class="jc-page-sub">Ratings, sentiment, moderation and homepage testimonials</p>
        </div>
    </div>

    <nav class="jc-tabbar" aria-label="Feedback section">
        <span class="jc-tabbar-item is-active" aria-current="page">Moderation</span>
        <a href="#" class="jc-tabbar-item" onclick="loadContent('feedback_analytics.php','Feedback Intelligence'); return false;">Analytics</a>
    </nav>

    <div class="jc-pills" role="tablist" id="tfTabs" aria-label="Moderation views">
        <button type="button" class="jc-pill" role="tab" data-tf-tab="overview" aria-selected="true" onclick="tfShowTab('overview')">Trainer overview</button>
        <button type="button" class="jc-pill" role="tab" data-tf-tab="testimonials" aria-selected="false" onclick="tfShowTab('testimonials')">Testimonials <span class="jc-tabbar-count" id="tfPendingCount" hidden>0</span></button>
        <button type="button" class="jc-pill" role="tab" data-tf-tab="gym" aria-selected="false" onclick="tfShowTab('gym')">Gym sentiment</button>
    </div>

    <!-- ══ Trainer overview ══ -->
    <section id="tfTab-overview" role="tabpanel" class="jc-page">
        <div class="jc-card jc-table-card">
            <?= jcTableToolbar(['title' => 'Trainers', 'count' => 0, 'noun' => 'trainer', 'placeholder' => 'Search trainers or branches…']) ?>
            <div class="jc-table-wrap">
                <table class="jc-table" data-jc-table id="tfOverviewTable" data-empty-title="No active trainers" data-empty-icon="fa-dumbbell">
                    <thead><tr>
                        <th class="jc-num">#</th><th>Trainer</th><th data-priority="low">Branch</th><th>Average rating</th>
                        <th class="jc-num">Reviews</th><th data-priority="low">Sentiment</th><th class="jc-num" data-priority="low">Completion</th>
                        <th class="jc-num">Composite</th><th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th>
                    </tr></thead>
                    <tbody id="tfOverviewBody"><tr class="jc-table-skel"><td colspan="9"><span class="jc-skeleton jc-skeleton--line"></span></td></tr></tbody>
                </table>
            </div>
        </div>
        <p class="jc-page-sub">Composite = weighted model (rating, sentiment, completion, punctuality, retention) with low-sample smoothing. Scores refresh on new ratings and nightly.</p>
    </section>

    <!-- ══ Testimonials ══ -->
    <section id="tfTab-testimonials" role="tabpanel" class="jc-page" hidden>
        <div class="jc-card jc-table-card">
            <div class="jc-table-toolbar">
                <div class="jc-table-heading"><h3 class="jc-table-title">Testimonials</h3><span class="jc-table-count" data-jc-count data-noun="testimonial">—</span></div>
                <div class="jc-table-tools">
                    <label class="jc-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" data-jc-search placeholder="Search…" aria-label="Search testimonials" autocomplete="off"><button type="button" class="jc-search-clear" aria-label="Clear search" hidden><i class="fa-solid fa-xmark"></i></button></label>
                    <div class="jc-pills" role="group" aria-label="Status">
                        <button type="button" class="jc-pill" id="tfTStatusBtn-pending" aria-pressed="true" onclick="tfLoadTestimonials('pending')">Pending</button>
                        <button type="button" class="jc-pill" id="tfTStatusBtn-approved" aria-pressed="false" onclick="tfLoadTestimonials('approved')">Published</button>
                        <button type="button" class="jc-pill" id="tfTStatusBtn-rejected" aria-pressed="false" onclick="tfLoadTestimonials('rejected')">Rejected</button>
                    </div>
                </div>
            </div>
            <div class="jc-table-wrap">
                <table class="jc-table" data-jc-table id="tfTestimonialTable" data-empty-title="No testimonials here" data-empty-icon="fa-comment-dots">
                    <thead><tr><th>Rating</th><th>Source</th><th>Quote</th><th data-priority="low">Promoted</th><th>Status</th><th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th></tr></thead>
                    <tbody id="tfTestimonialBody"><tr class="jc-table-skel"><td colspan="6"><span class="jc-skeleton jc-skeleton--line"></span></td></tr></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- ══ Gym sentiment (separate system from trainer ratings) ══ -->
    <section id="tfTab-gym" role="tabpanel" class="jc-page" hidden>
        <div class="jc-toolbar-row">
            <div class="jc-period">
                <label class="jc-sr-only" for="tfGymBranch">Branch</label>
                <select id="tfGymBranch" class="jc-select" onchange="tfLoadGym()"><option value="">All branches</option></select>
            </div>
            <button type="button" class="jc-btn jc-btn--secondary" onclick="tfOpenExport()"><i class="fa-solid fa-file-export" aria-hidden="true"></i>Export</button>
        </div>
        <div class="jc-stat-grid tf-gym-stats">
            <?= jcStat(['icon' => 'fa-comment-dots', 'label' => 'Responses this week', 'value' => '<span id="tfGymThisWeek">—</span>', 'variant' => 'info']) ?>
            <?= jcStat(['icon' => 'fa-users', 'label' => 'Response rate', 'value' => '<span id="tfGymRate">—</span>', 'variant' => 'neutral']) ?>
            <?= jcStat(['icon' => 'fa-star', 'label' => 'Average rating this week', 'value' => '<span id="tfGymAvg">—</span>', 'variant' => 'warning']) ?>
            <?= jcStat(['icon' => 'fa-face-smile', 'label' => 'Positive this week', 'value' => '<span id="tfGymPos">—</span>', 'variant' => 'success']) ?>
            <?= jcStat(['icon' => 'fa-face-frown', 'label' => 'Negative this week', 'value' => '<span id="tfGymNeg">—</span>', 'variant' => 'brand']) ?>
        </div>

        <div class="jc-card jc-table-card">
            <div class="jc-table-toolbar">
                <div class="jc-table-heading"><h3 class="jc-table-title" id="tfGymTrendTitle">Weekly trend</h3><span class="jc-table-count" id="tfGymTrendSub">Last 8 weeks</span></div>
                <div class="jc-table-tools">
                    <div class="jc-pills" role="group" aria-label="Trend range">
                        <button type="button" class="jc-pill" id="tfGymTrendWeeklyBtn" aria-pressed="true" onclick="tfSetGymTrendRange('weekly')">Weekly</button>
                        <button type="button" class="jc-pill" id="tfGymTrendMonthlyBtn" aria-pressed="false" onclick="tfSetGymTrendRange('monthly')">Monthly</button>
                    </div>
                </div>
            </div>
            <div class="jc-table-wrap">
                <table class="jc-table" id="tfGymTrendTable">
                    <thead><tr><th id="tfGymTrendCol0">Week of</th><th class="jc-num">Responses</th><th>Average rating</th><th class="jc-num">Positive</th><th class="jc-num">Neutral</th><th class="jc-num">Negative</th><th class="jc-num" data-priority="low">Pending sentiment</th></tr></thead>
                    <tbody id="tfGymWeeks"><tr class="jc-table-skel"><td colspan="7"><span class="jc-skeleton jc-skeleton--line"></span></td></tr></tbody>
                </table>
            </div>
            <div class="jc-table-footer" id="tfGymTrendFooter"></div>
        </div>

        <div class="jc-card jc-table-card">
            <?= jcTableToolbar(['title' => 'Recent written feedback', 'count' => 0, 'noun' => 'response', 'placeholder' => 'Search feedback…',
                'filters' => '<select class="jc-select" data-jc-filter="sentiment" aria-label="Sentiment"><option value="">All sentiment</option><option value="positive">Positive</option><option value="neutral">Neutral</option><option value="negative">Negative</option><option value="pending">Pending</option></select>']) ?>
            <div class="jc-table-wrap">
                <table class="jc-table" data-jc-table id="tfGymRecentTable" data-empty-title="No written feedback yet" data-empty-icon="fa-comment-dots">
                    <thead><tr><th>Date</th><th>Rating</th><th>Sentiment</th><th data-priority="low">Branch</th><th>Comment</th><th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th></tr></thead>
                    <tbody id="tfGymRecent"><tr class="jc-table-skel"><td colspan="6"><span class="jc-skeleton jc-skeleton--line"></span></td></tr></tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<!-- Per-trainer feedback -->
<div class="modal fade" id="tfRatingsModal" tabindex="-1" aria-hidden="true" aria-labelledby="tfRatingsTitle">
  <div class="modal-dialog modal-dialog-centered modal-xl">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="tfRatingsTitle">Feedback</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body tf-ratings-body">
        <div class="jc-card jc-table-card">
            <?= jcTableToolbar(['title' => 'Ratings', 'count' => 0, 'noun' => 'rating', 'placeholder' => 'Search member or comment…']) ?>
            <div class="jc-table-wrap">
                <table class="jc-table" data-jc-table id="tfRatingsTable" data-empty-title="No ratings yet for this trainer" data-empty-icon="fa-star">
                    <thead><tr><th>Rated</th><th>Member</th><th>Rating</th><th>Sentiment</th><th>Comment</th><th data-priority="low">Status</th><th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th></tr></thead>
                    <tbody id="tfRatingsBody"></tbody>
                </table>
            </div>
        </div>
      </div>
      <div class="jc-modal-footer"><button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button></div>
    </div>
  </div>
</div>

<!-- Export gym sentiment report -->
<div class="modal fade" id="tfExportModal" tabindex="-1" aria-hidden="true" aria-labelledby="tfExportTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="tfExportTitle">Export gym sentiment report</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body">
        <div class="jc-form-grid jc-form-grid--1">
            <p class="jc-help jc-full-width">Downloads an Excel workbook: this week / this month / selected-period summary, an 8-week and a 12-month sentiment trend, and the full negative and positive written feedback.</p>
            <div class="jc-form-group"><span class="jc-label">Branch</span><div class="jc-detail-value" id="tfExportBranchLabel">All branches</div></div>
            <div class="jc-form-group">
                <label class="jc-label" for="tfExportPeriod">Feedback detail period</label>
                <select id="tfExportPeriod" class="jc-input" onchange="tfExportPeriodChanged()">
                    <option value="this_week">This week</option>
                    <option value="this_month">This month</option>
                    <option value="last_3_months" selected>Last 3 months</option>
                    <option value="last_6_months">Last 6 months</option>
                    <option value="last_12_months">Last 12 months</option>
                    <option value="this_year">This year</option>
                    <option value="all_time">All time</option>
                    <option value="custom">Custom range…</option>
                </select>
                <p class="jc-help">Scopes the summary and the negative/positive feedback sheets. The trend sheets always show the last 8 weeks and 12 months.</p>
            </div>
            <div class="jc-form-grid" id="tfExportCustomRange" hidden>
                <div class="jc-form-group"><label class="jc-label" for="tfExportFrom">From</label><input type="date" id="tfExportFrom" class="jc-input"></div>
                <div class="jc-form-group"><label class="jc-label" for="tfExportTo">To</label><input type="date" id="tfExportTo" class="jc-input"></div>
            </div>
        </div>
      </div>
      <div class="jc-modal-footer">
        <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="jc-btn jc-btn--primary" onclick="tfDownloadGymExport()"><i class="fa-solid fa-download" aria-hidden="true"></i>Download</button>
      </div>
    </div>
  </div>
</div>

<script>
// ══════════════════════════════════════════════════════════════
// Feedback & Ratings (all data via rating_admin_api.php)
// ══════════════════════════════════════════════════════════════
var TF_API = 'rating_admin_api.php';
var tfEsc = window.jcEsc;

function tfFetch(url, opts) {
    return fetch(url, opts).then(function(r){
        if (r.redirected) { if (window.jcSessionExpired) jcSessionExpired(r.url); else window.location.href = r.url; throw new Error('session expired'); }
        return r.json();
    });
}
function tfInitials(name) { var p = String(name || '').trim().split(/\s+/); return ((p[0] || '').charAt(0) + (p.length > 1 ? p[p.length - 1].charAt(0) : '')).toUpperCase(); }
function tfTimeAgo(dtStr) {
    if (!dtStr) return '';
    var t = new Date(String(dtStr).replace(' ', 'T')).getTime(); if (isNaN(t)) return '';
    var diff = Math.floor((Date.now() - t) / 1000);
    if (diff < 60) return diff + ' seconds ago';
    if (diff < 3600) return Math.floor(diff / 60) + ' minutes ago';
    if (diff < 86400) return Math.floor(diff / 3600) + ' hours ago';
    if (diff < 2592000) return Math.floor(diff / 86400) + ' days ago';
    return jcFormat.date(t);
}
function tfSentBadge(label, score) {
    if (!label) return jcStatusBadge('Pending', 'Pending');
    return jcStatusBadge(label, label + (score != null ? ' ' + Math.round(parseFloat(score) * 100) + '%' : ''));
}
// Display label only — DB/API values stay 'pending'/'approved'/'rejected'
function tfStatusLabel(status) { return status === 'approved' ? 'Published' : (status === 'rejected' ? 'Rejected' : 'Pending'); }
function tfTestimonialBadge(st, featured) {
    var v = st === 'approved' ? 'Published' : (st === 'rejected' ? 'Inactive' : 'Pending');
    return jcStatusBadge(v, 'Testimonial: ' + tfStatusLabel(st) + (featured ? ' · featured' : ''));
}
function tfCommentCell(text) {
    return text && String(text).trim() !== ''
        ? '<span class="jc-clamp-2 fv-comment" title="' + tfEsc(text) + '">' + tfEsc(text) + '</span>'
        : '<span class="jc-text-muted">No written comment</span>';
}

// ── tabs ──
window.tfShowTab = function(tab) {
    document.querySelectorAll('#tfTabs .jc-pill').forEach(function(b){ b.setAttribute('aria-selected', b.getAttribute('data-tf-tab') === tab ? 'true' : 'false'); });
    ['overview', 'testimonials', 'gym'].forEach(function(t){ document.getElementById('tfTab-' + t).hidden = t !== tab; });
    if (tab === 'testimonials') tfLoadTestimonials('pending');
    if (tab === 'gym') tfLoadGym();
};

// ── trainer overview ──
function tfLoadOverview() {
    tfFetch(TF_API + '?action=list_overview').then(function(res){
        var tb = document.getElementById('tfOverviewBody');
        if (!res.success) { tb.innerHTML = ''; jcToast(res.message || 'Could not load trainers.', 'error'); jcTableRefresh('tfOverviewTable'); return; }
        tb.innerHTML = res.trainers.map(function(t, i){
            var sent = t.positive_pct != null
                ? '<span class="tf-sent-split"><span class="is-pos">' + Math.round(t.positive_pct) + '%</span> / <span class="is-neg">' + Math.round(t.negative_pct) + '%</span></span>'
                : '<span class="jc-text-muted">—</span>';
            var comp = t.composite_score == null ? '—' : parseFloat(t.composite_score).toFixed(1);
            return '<tr>' +
                '<td class="jc-num">' + (i + 1) + '</td>' +
                '<td><div class="jc-cell-primary"><span class="jc-avatar">' + tfEsc(tfInitials(t.trainer_name)) + '</span><div class="jc-cell-text"><div class="jc-cell-name">' + tfEsc(t.trainer_name) + '</div><div class="jc-cell-sub">' + tfEsc(t.trainer_code) + '</div></div></div></td>' +
                '<td data-priority="low">' + tfEsc(t.branch_name || '—') + '</td>' +
                '<td data-sort="' + (t.avg_star_rating != null ? t.avg_star_rating : -1) + '">' + jcStarsHtml(t.avg_star_rating != null ? parseFloat(t.avg_star_rating) : null) + '</td>' +
                '<td class="jc-num">' + (t.total_reviews || 0) + '</td>' +
                '<td data-priority="low" data-sort="' + (t.positive_pct != null ? t.positive_pct : -1) + '" title="Positive % / negative %">' + sent + '</td>' +
                '<td class="jc-num" data-priority="low">' + (t.completion_rate != null ? Math.round(t.completion_rate) + '%' : '—') + '</td>' +
                '<td class="jc-num" data-sort="' + (t.composite_score != null ? t.composite_score : -1) + '"><span class="tf-composite">' + comp + '</span>' +
                    (t.last_calculated ? '<div class="jc-cell-sub">' + tfEsc(tfTimeAgo(t.last_calculated)) + '</div>' : '') + '</td>' +
                '<td class="jc-col-actions"><button type="button" class="jc-btn jc-btn--icon" data-jc-tip="View feedback" aria-label="View feedback" onclick="tfOpenRatings(' + parseInt(t.trainer_id, 10) + ', this)" data-name="' + tfEsc(t.trainer_name) + '"><i class="fa-solid fa-eye" aria-hidden="true"></i></button></td>' +
            '</tr>';
        }).join('');
        jcTableRefresh('tfOverviewTable');
    }).catch(function(){ jcToast('Network error while loading trainers.', 'error'); });
}

// ── per-trainer feedback ──
var tfCurrentTrainer = 0;
window.tfOpenRatings = function(trainerId, btn) {
    tfCurrentTrainer = trainerId;
    document.getElementById('tfRatingsTitle').textContent = 'Feedback — ' + (btn && btn.getAttribute('data-name') ? jcDecode(btn.getAttribute('data-name')) : '');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('tfRatingsModal')).show();
    tfLoadRatings();
};
function tfLoadRatings() {
    var body = document.getElementById('tfRatingsBody');
    body.innerHTML = '<tr class="jc-table-skel"><td colspan="7"><span class="jc-skeleton jc-skeleton--line"></span></td></tr>';
    jcTableRefresh('tfRatingsTable');
    tfFetch(TF_API + '?action=list_ratings&trainer_id=' + tfCurrentTrainer).then(function(res){
        if (!res.success) { body.innerHTML = ''; jcTableRefresh('tfRatingsTable'); jcToast(res.message || 'Could not load ratings.', 'error'); return; }
        body.innerHTML = res.ratings.map(function(r){
            var hidden = parseInt(r.is_hidden, 10) === 1;
            var actions = '';
            if (!r.testimonial_id && !hidden && r.feedback && r.feedback.trim() !== '') {
                actions += '<button type="button" class="jc-btn jc-btn--icon" data-jc-tip="Make testimonial" aria-label="Make testimonial" onclick="tfPromote(' + parseInt(r.rating_id, 10) + ')"><i class="fa-solid fa-plus" aria-hidden="true"></i></button>';
            }
            actions += hidden
                ? '<button type="button" class="jc-btn jc-btn--icon" data-jc-tip="Unhide" aria-label="Unhide" onclick="tfHide(' + parseInt(r.rating_id, 10) + ', 0)"><i class="fa-solid fa-eye" aria-hidden="true"></i></button>'
                : '<button type="button" class="jc-btn jc-btn--icon" data-jc-tip="Hide" aria-label="Hide" onclick="tfHide(' + parseInt(r.rating_id, 10) + ', 1)"><i class="fa-solid fa-eye-slash" aria-hidden="true"></i></button>';
            var status = (hidden ? jcStatusBadge('Hidden', 'Hidden') + ' ' : '') + (r.testimonial_id ? tfTestimonialBadge(r.testimonial_status, parseInt(r.is_featured, 10) === 1) : '');
            return '<tr' + (hidden ? ' class="tf-row-hidden"' : '') + '>' +
                '<td class="jc-nowrap" data-sort="' + tfEsc(r.rated_at) + '">' + tfEsc(jcFormat.date(r.rated_at)) + '<div class="jc-cell-sub">Session ' + tfEsc(jcFormat.date(r.session_date)) + '</div></td>' +
                '<td>' + tfEsc(r.member_name) + '</td>' +
                '<td data-sort="' + (r.rating || 0) + '">' + jcStarsHtml(r.rating) + '</td>' +
                '<td>' + tfSentBadge(r.sentiment_label, r.sentiment_score) + '</td>' +
                '<td>' + tfCommentCell(r.feedback) + '</td>' +
                '<td data-priority="low">' + (status || '<span class="jc-text-muted">—</span>') + '</td>' +
                '<td class="jc-col-actions"><div class="jc-row-actions">' + actions + '</div></td>' +
            '</tr>';
        }).join('');
        jcTableRefresh('tfRatingsTable');
    }).catch(function(){ body.innerHTML = ''; jcTableRefresh('tfRatingsTable'); jcToast('Network error while loading ratings.', 'error'); });
}
function tfPost(fields) {
    var fd = new FormData(); Object.keys(fields).forEach(function(k){ fd.append(k, fields[k]); });
    return tfFetch(TF_API, { method: 'POST', body: fd });
}
window.tfHide = function(ratingId, hide) {
    (hide ? jcConfirm({ title: 'Hide this feedback?', text: 'The rating stays in the database and still counts in analytics.', confirmText: 'Hide feedback', variant: 'warning' }) : Promise.resolve(true))
    .then(function(ok){
        if (!ok) return;
        tfPost({ action: hide ? 'hide_rating' : 'unhide_rating', rating_id: ratingId })
            .then(function(res){ if (res.success) { jcToast(hide ? 'Feedback hidden' : 'Feedback visible again', 'success'); tfLoadRatings(); } else jcToast(res.message || 'Failed.', 'error'); })
            .catch(function(){ jcToast('Network error.', 'error'); });
    });
};
window.tfPromote = function(ratingId) {
    jcConfirm({ title: 'Promote to testimonial?', text: 'It stays pending until you publish it in Testimonials.', confirmText: 'Promote', variant: 'info', icon: 'fa-plus' }).then(function(ok){
        if (!ok) return;
        tfPost({ action: 'promote_testimonial', rating_id: ratingId })
            .then(function(res){ if (res.success) { jcToast('Added to pending testimonials', 'success'); tfLoadRatings(); tfCountPending(); } else jcToast(res.message || 'Failed.', 'error'); })
            .catch(function(){ jcToast('Network error.', 'error'); });
    });
};
// Gym feedback → "Member Voices" testimonial; flagged content gets a louder warning
window.tfPromoteGym = function(gymSentimentId, isSuspicious, reasons) {
    var ask = isSuspicious
        ? jcConfirm({ title: 'This feedback was flagged as suspicious', text: 'Reason: ' + (reasons || 'unspecified') + '. Promote it to a public testimonial anyway?', confirmText: 'Promote anyway', variant: 'warning' })
        : jcConfirm({ title: 'Promote to testimonial?', text: 'It appears in "Member Voices" after you publish and feature it.', confirmText: 'Promote', variant: 'info', icon: 'fa-plus' });
    ask.then(function(ok){
        if (!ok) return;
        tfPost({ action: 'promote_gym_testimonial', gym_sentiment_id: gymSentimentId })
            .then(function(res){ if (res.success) { jcToast('Added to pending testimonials', 'success'); tfLoadGym(); tfCountPending(); } else jcToast(res.message || 'Failed.', 'error'); })
            .catch(function(){ jcToast('Network error.', 'error'); });
    });
};

// ── testimonials ──
var tfTStatus = 'pending';
window.tfLoadTestimonials = function(status) {
    tfTStatus = status;
    ['pending', 'approved', 'rejected'].forEach(function(s){ var b = document.getElementById('tfTStatusBtn-' + s); if (b) b.setAttribute('aria-pressed', s === status ? 'true' : 'false'); });
    var body = document.getElementById('tfTestimonialBody');
    body.innerHTML = '<tr class="jc-table-skel"><td colspan="6"><span class="jc-skeleton jc-skeleton--line"></span></td></tr>';
    jcTableRefresh('tfTestimonialTable');
    tfFetch(TF_API + '?action=list_testimonials&status=' + status).then(function(res){
        if (!res.success) { body.innerHTML = ''; jcTableRefresh('tfTestimonialTable'); jcToast(res.message || 'Could not load testimonials.', 'error'); return; }
        body.innerHTML = res.testimonials.map(function(t){
            var id = parseInt(t.testimonial_id, 10), featured = parseInt(t.is_featured, 10) === 1, actions;
            if (status === 'pending') {
                actions = '<button type="button" class="jc-btn jc-btn--icon" data-jc-tip="Publish" aria-label="Publish" onclick="tfReview(' + id + ', \'approved\')"><i class="fa-solid fa-check" aria-hidden="true"></i></button>' +
                          '<button type="button" class="jc-btn jc-btn--icon" data-jc-tip="Reject" aria-label="Reject" onclick="tfReview(' + id + ', \'rejected\')"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i></button>';
            } else if (status === 'approved') {
                actions = '<div class="jc-menu"><button type="button" class="jc-btn jc-btn--icon" data-jc-menu aria-haspopup="menu" aria-expanded="false" aria-label="More actions" data-jc-tip="More actions"><i class="fa-solid fa-ellipsis-vertical" aria-hidden="true"></i></button>' +
                          '<div class="jc-menu-list" role="menu">' +
                          '<button type="button" role="menuitem" class="jc-menu-item" onclick="tfFeature(' + id + ', ' + (featured ? 0 : 1) + ')">' + (featured ? 'Remove from homepage' : 'Feature on homepage') + '</button>' +
                          '<div class="jc-menu-divider"></div>' +
                          '<button type="button" role="menuitem" class="jc-menu-item jc-menu-item--danger" onclick="tfReview(' + id + ', \'rejected\')"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i>Reject</button></div></div>';
            } else {
                actions = '<button type="button" class="jc-btn jc-btn--icon" data-jc-tip="Publish" aria-label="Publish" onclick="tfReview(' + id + ', \'approved\')"><i class="fa-solid fa-check" aria-hidden="true"></i></button>';
            }
            var src = t.source === 'gym' ? 'Gym · Member Voices' : 'Trainer: ' + tfEsc(t.trainer_name || '');
            return '<tr>' +
                '<td data-sort="' + (t.rating || 0) + '">' + jcStarsHtml(t.rating) + '</td>' +
                '<td>' + src + '</td>' +
                '<td>' + tfCommentCell(t.display_text) + '</td>' +
                '<td data-priority="low" class="jc-nowrap" data-sort="' + tfEsc(t.created_at) + '">' + tfEsc(jcFormat.date(t.created_at)) + (t.reviewed_at ? '<div class="jc-cell-sub">Reviewed ' + tfEsc(jcFormat.date(t.reviewed_at)) + '</div>' : '') + '</td>' +
                '<td>' + jcStatusBadge(status === 'approved' ? 'Published' : (status === 'rejected' ? 'Inactive' : 'Pending'), tfStatusLabel(status)) + (featured ? ' ' + jcStatusBadge('Info', 'Featured') : '') + '</td>' +
                '<td class="jc-col-actions"><div class="jc-row-actions">' + actions + '</div></td>' +
            '</tr>';
        }).join('');
        jcTableRefresh('tfTestimonialTable');
    }).catch(function(){ body.innerHTML = ''; jcTableRefresh('tfTestimonialTable'); jcToast('Network error while loading testimonials.', 'error'); });
};
window.tfReview = function(id, decision) {
    tfPost({ action: 'review_testimonial', testimonial_id: id, decision: decision })
        .then(function(res){ if (res.success) { jcToast(decision === 'approved' ? 'Testimonial published' : 'Testimonial rejected', 'success'); tfLoadTestimonials(tfTStatus); tfCountPending(); } else jcToast(res.message || 'Failed.', 'error'); })
        .catch(function(){ jcToast('Network error.', 'error'); });
};
window.tfFeature = function(id, featured) {
    tfPost({ action: 'feature_testimonial', testimonial_id: id, featured: featured })
        .then(function(res){ if (res.success) { jcToast(featured ? 'Featured on the homepage' : 'Removed from the homepage', 'success'); tfLoadTestimonials(tfTStatus); } else jcToast(res.message || 'Failed.', 'error'); })
        .catch(function(){ jcToast('Network error.', 'error'); });
};
function tfCountPending() {
    tfFetch(TF_API + '?action=list_testimonials&status=pending').then(function(res){
        var b = document.getElementById('tfPendingCount'); if (!b) return;
        var n = res.success ? res.testimonials.length : 0;
        b.textContent = n; b.hidden = n === 0;
    }).catch(function(){});
}

// ── gym sentiment ──
var tfGymBranchesLoaded = false, tfGymTrendRange = 'weekly', tfGymWeeksData = [], tfGymMonthsData = [];
function tfFormatMonthLabel(ymd) { var p = ymd.split('-'); return ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][parseInt(p[1], 10) - 1] + ' ' + p[0]; }
window.tfSetGymTrendRange = function(range) {
    tfGymTrendRange = range;
    document.getElementById('tfGymTrendWeeklyBtn').setAttribute('aria-pressed', range === 'weekly' ? 'true' : 'false');
    document.getElementById('tfGymTrendMonthlyBtn').setAttribute('aria-pressed', range === 'monthly' ? 'true' : 'false');
    document.getElementById('tfGymTrendTitle').textContent = range === 'weekly' ? 'Weekly trend' : 'Monthly trend';
    document.getElementById('tfGymTrendSub').textContent = range === 'weekly' ? 'Last 8 weeks' : 'Last 12 months';
    document.getElementById('tfGymTrendCol0').textContent = range === 'weekly' ? 'Week of' : 'Month';
    tfRenderGymTrend();
};
function tfRenderGymTrend() {
    var rows = tfGymTrendRange === 'weekly' ? tfGymWeeksData : tfGymMonthsData, wk = document.getElementById('tfGymWeeks');
    wk.innerHTML = rows.length ? rows.map(function(w){
        return '<tr><td class="jc-nowrap">' + tfEsc(tfGymTrendRange === 'weekly' ? jcFormat.date(w.week_start) : tfFormatMonthLabel(w.month_start)) + '</td>' +
            '<td class="jc-num">' + w.submissions + '</td>' +
            '<td>' + (w.avg_rating != null ? jcStarsHtml(w.avg_rating) : '<span class="jc-text-muted">—</span>') + '</td>' +
            '<td class="jc-num">' + (w.pos || 0) + '</td><td class="jc-num">' + (w.neu || 0) + '</td><td class="jc-num">' + (w.neg || 0) + '</td>' +
            '<td class="jc-num" data-priority="low">' + (parseInt(w.pending_ml, 10) > 0 ? jcStatusBadge('Pending', w.pending_ml) : '0') + '</td></tr>';
    }).join('') : '<tr class="jc-table-empty"><td colspan="7">' + '<div class="jc-empty"><i class="fa-solid fa-comment-dots" aria-hidden="true"></i><p class="jc-empty-title">No gym feedback</p><p class="jc-empty-text">' + (tfGymTrendRange === 'weekly' ? 'Nothing in the last 8 weeks.' : 'Nothing in the last 12 months.') + '</p></div></td></tr>';
    document.getElementById('tfGymTrendFooter').innerHTML = '<div class="jc-table-info">Showing ' + rows.length + ' ' + (tfGymTrendRange === 'weekly' ? 'weeks' : 'months') + '</div>';
}
function tfLoadGym() {
    var sel = document.getElementById('tfGymBranch'), branchId = sel ? sel.value : '';
    tfFetch(TF_API + '?action=gym_overview' + (branchId ? '&branch_id=' + encodeURIComponent(branchId) : '')).then(function(res){
        if (!res.success) { jcToast(res.message || 'Could not load gym sentiment.', 'error'); return; }
        if (!tfGymBranchesLoaded && res.branches && sel) {
            res.branches.forEach(function(b){ var o = document.createElement('option'); o.value = b.branch_id; o.textContent = b.branch_name; sel.appendChild(o); });
            tfGymBranchesLoaded = true;
        }
        var tw = null; res.weeks.forEach(function(w){ if (w.week_start === res.this_week) tw = w; });
        document.getElementById('tfGymThisWeek').textContent = res.this_week_count;
        document.getElementById('tfGymRate').textContent = res.active_members > 0 ? Math.round(100 * res.this_week_count / res.active_members) + '%' : '—';
        document.getElementById('tfGymAvg').innerHTML = tw && tw.avg_rating != null ? Number(tw.avg_rating).toFixed(1) + ' <small>/ 5</small>' : '—';
        document.getElementById('tfGymPos').textContent = tw && tw.submissions > 0 ? Math.round(100 * tw.pos / tw.submissions) + '%' : '—';
        document.getElementById('tfGymNeg').textContent = tw && tw.submissions > 0 ? Math.round(100 * tw.neg / tw.submissions) + '%' : '—';
        tfGymWeeksData = res.weeks || []; tfGymMonthsData = res.months || [];
        tfRenderGymTrend();
        document.getElementById('tfGymRecent').innerHTML = (res.recent || []).map(function(f){
            var action = '';
            if (f.testimonial_id) action = tfTestimonialBadge(f.testimonial_status, parseInt(f.is_featured, 10) === 1);
            else if (f.feedback && f.feedback.trim() !== '') {
                var reasons = tfEsc((f.suspicious_reasons || '').replace(/_/g, ' ').replace(/,/g, ', '));
                action = '<button type="button" class="jc-btn jc-btn--icon" data-jc-tip="Make testimonial" aria-label="Make testimonial" onclick="tfPromoteGym(' + parseInt(f.gym_sentiment_id, 10) + ',' + (parseInt(f.is_suspicious, 10) === 1 ? 'true' : 'false') + ',\'' + reasons + '\')"><i class="fa-solid fa-plus" aria-hidden="true"></i></button>';
            }
            // the suspicious flag is always shown here too — a PM must see it before promoting to a public testimonial
            var flag = parseInt(f.is_suspicious, 10) === 1 ? ' <span class="jc-badge jc-badge--danger" title="' + tfEsc((f.suspicious_reasons || '').replace(/_/g, ' ').replace(/,/g, ', ')) + '">Flagged</span>' : '';
            var sentKey = f.sentiment_label ? f.sentiment_label.toLowerCase() : 'pending';
            return '<tr data-sentiment="' + sentKey + '">' +
                '<td class="jc-nowrap" data-sort="' + tfEsc(f.created_at) + '">' + tfEsc(jcFormat.date(f.created_at)) + '</td>' +
                '<td data-sort="' + (f.rating || 0) + '">' + jcStarsHtml(f.rating) + '</td>' +
                '<td>' + tfSentBadge(f.sentiment_label, f.sentiment_score) + flag + '</td>' +
                '<td data-priority="low">' + tfEsc(f.branch_name || '—') + '</td>' +
                '<td>' + tfCommentCell(f.feedback) + '</td>' +
                '<td class="jc-col-actions">' + action + '</td></tr>';
        }).join('');
        jcTableRefresh('tfGymRecentTable');
    }).catch(function(){ jcToast('Network error while loading gym sentiment.', 'error'); });
}

// ── gym sentiment export ──
window.tfOpenExport = function() {
    var sel = document.getElementById('tfGymBranch');
    document.getElementById('tfExportBranchLabel').textContent = sel && sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex].textContent : 'All branches';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('tfExportModal')).show();
};
window.tfExportPeriodChanged = function() { document.getElementById('tfExportCustomRange').hidden = document.getElementById('tfExportPeriod').value !== 'custom'; };
window.tfDownloadGymExport = function() {
    var sel = document.getElementById('tfGymBranch'), branchId = sel ? sel.value : '', period = document.getElementById('tfExportPeriod').value;
    var params = new URLSearchParams({ period: period });
    if (branchId) params.set('branch_id', branchId);
    if (period === 'custom') {
        var from = document.getElementById('tfExportFrom').value, to = document.getElementById('tfExportTo').value;
        if (!from || !to) { jcAlert({ title: 'Choose both dates', text: 'Pick a From and a To date for a custom range.', variant: 'warning' }); return; }
        params.set('date_from', from); params.set('date_to', to);
    }
    window.open('gym_sentiment_export.php?' + params, '_blank');
    var m = bootstrap.Modal.getInstance(document.getElementById('tfExportModal')); if (m) m.hide();
};

// ── init ──
tfLoadOverview();
tfCountPending();
(function(){ var t = <?= json_encode($tfInitialTab) ?>; if (t !== 'overview') tfShowTab(t); })();
</script>
