<?php
// ============================================================
// PROJECT MANAGER — Trainer Sentiment (formerly "Trainer overview")
// Sidebar: Feedback & Ratings → Trainer Sentiment (sibling: gym_sentiment.php).
// Fragment loaded into the PM shell via loadContent(); the period pills and the
// branch select drive the whole page (GET range/from/to/branch_id, server-side).
// Live page: every filter change swaps the data-jc-part sections in place (the
// ranking card is one part, so its search / sort / page survive a refresh).
//   includes/feedback_view.php, source 'trainer' — average rating + Positive /
//     Neutral / Negative tiles, sentiment over time, category breakdown (radar),
//     rating trend, themes, the trainer feedback table
//   Trainer ranking (this page) — per trainer: this period's rating, trend and
//     sentiment split + the composite score (trainer_ratings cache) and its
//     30-day change; the eye opens that trainer's category breakdown and every
//     rating, where a PM can hide / unhide one (rating_admin_api.php)
//   includes/pm_sentiment_tools.php — AI monthly summary per trainer, flagged
//     trainer feedback, intelligence batch / summaries
// Deep links: ?focus=flagged scrolls to the flagged queue; the feedback-table
// filters (fs, ft, fr, q, theme) work as on any feedback_view page.
// ============================================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/pm_sentiment_tools.php';
require_once '../includes/trainer_performance_functions.php';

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

$P = pmsPeriod('trainer_sentiment.php');
$df = $P['range']['from']; $dt = $P['range']['to']; $bid = $P['bid'];
$periodLabel = rptDateRangeLabel($df, $dt);

// ── Trainer ranking ──
// This period, hidden ratings excluded (the same rows feedback_view uses for its trainer filter)
$trRows = rptTrainerFeedbackTable($df, $dt, $bid);
[$pf, $pt] = rptPreviousPeriod($df, $dt);
$trPrevAvg = array_column(rptTrainerFeedbackTable($pf, $pt, $bid), 'avg_rating', 'trainer_id');
$trCats = [];
foreach (rptRun("SELECT sr.trainer_id,
                        AVG(sr.rating_communication) AS communication, AVG(sr.rating_professionalism) AS professionalism,
                        AVG(sr.rating_knowledge) AS knowledge, AVG(sr.rating_motivation) AS motivation,
                        AVG(sr.rating_effectiveness) AS effectiveness, AVG(sr.rating_punctuality) AS punctuality,
                        AVG(sr.rating_safety) AS safety, AVG(sr.would_recommend) AS recommend
                 FROM session_ratings sr
                 JOIN trainers t ON sr.trainer_id = t.trainer_id
                 WHERE sr.is_hidden = 0 AND sr.rated_at >= :df AND sr.rated_at < :dtx" . rptBranchSql($bid, 't.branch_id') . "
                 GROUP BY sr.trainer_id", $df, $dt, $bid) as $r) {
    $trCats[(int)$r['trainer_id']] = $r;
}
// Composite score (trainer_ratings cache, all-time) + the snapshot from 30 days ago
$trMetrics = [];
foreach (getActiveTrainerMetrics($bid) as $m) $trMetrics[(int)$m['trainer_id']] = $m;
$tr30 = [];
try {
    foreach (rptRun("SELECT t.trainer_id,
                            (SELECT tps.composite_score FROM trainer_performance_snapshots tps
                             WHERE tps.trainer_id = t.trainer_id AND tps.snapshot_date <= CURDATE() - INTERVAL 30 DAY
                             ORDER BY tps.snapshot_date DESC LIMIT 1) AS c30
                     FROM trainers t WHERE t.is_active = 1" . rptBranchSql($bid, 't.branch_id'), $df, $dt, $bid) as $r) {
        $tr30[(int)$r['trainer_id']] = $r['c30'] !== null ? (float)$r['c30'] : null;
    }
} catch (Exception $e) { /* no snapshot history yet: the composite shows without a change */ }

$ranking = [];
foreach ($trRows as $t) {
    $id = (int)$t['trainer_id']; $m = $trMetrics[$id] ?? null; $c = $trCats[$id] ?? null;
    $comp = $m && $m['composite_score'] !== null ? (float)$m['composite_score'] : null;
    $cats = [];
    foreach (FI_TRAINER_THEMES as $k) { if ($c && $c[$k] !== null) $cats[ucfirst(fiThemeLabel($k))] = round((float)$c[$k], 2); }
    $ranking[] = [
        'id' => $id, 'name' => trim((string)$t['trainer_name']), 'active' => (int)$t['is_active'] === 1,
        'code' => (string)($m['trainer_code'] ?? ''), 'branch' => (string)($m['branch_name'] ?? ''),
        'ratings' => (int)$t['ratings'], 'avg' => $t['avg_rating'] !== null ? round((float)$t['avg_rating'], 2) : null,
        'prevAvg' => isset($trPrevAvg[$id]) ? (float)$trPrevAvg[$id] : null,
        'scored' => (int)$t['scored'], 'pos' => (int)$t['pos'], 'neu' => (int)$t['neu'], 'neg' => (int)$t['neg'],
        'recommend' => $c && $c['recommend'] !== null ? (int)round(100 * (float)$c['recommend']) : null,
        'composite' => $comp, 'delta' => $comp !== null && ($tr30[$id] ?? null) !== null ? round($comp - $tr30[$id], 1) : null,
        'cats' => $cats,
    ];
}
usort($ranking, fn($a, $b) => (($b['avg'] ?? -1) <=> ($a['avg'] ?? -1)) ?: ($b['ratings'] <=> $a['ratings']));

// AI summary scope: active trainers in the branch, by name
$summaryTrainers = array_map(fn($m) => ['trainer_id' => $m['trainer_id'], 'trainer_name' => $m['trainer_name']], array_values($trMetrics));
usort($summaryTrainers, fn($a, $b) => strcasecmp($a['trainer_name'], $b['trainer_name']));

ob_start(); ?>
    <!-- Trainer ranking -->
    <section class="jc-card jc-table-card" id="pmsRanking" data-jc-part="pms-ranking">
        <?= jcTableToolbar(['title' => 'Trainer ranking', 'count' => count($ranking), 'noun' => 'trainer', 'placeholder' => 'Search trainers…']) ?>
        <p class="pms-table-note">Rating and sentiment cover <?= jcE($periodLabel) ?>; arrows compare with the previous period. Composite is the overall performance score (rating, sentiment, completion, punctuality, retention) and its change over the last 30 days.</p>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="pmsRankingTable" data-empty-title="No trainers found" data-empty-icon="fa-dumbbell">
                <thead><tr>
                    <th>Trainer</th><th class="jc-num">Rated</th><th>Average rating</th><th data-priority="low">Sentiment</th>
                    <th class="jc-num">Composite</th><th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody>
                <?php if (!$ranking): echo jcEmptyRow(6, 'No trainers', 'No active trainers or trainer feedback for this branch.', 'fa-dumbbell');
                else: foreach ($ranking as $r):
                    $parts = preg_split('/\s+/', $r['name']);
                    $dir = $r['avg'] === null || $r['prevAvg'] === null ? '' : (abs($r['avg'] - $r['prevAvg']) < 0.05 ? '' : ($r['avg'] > $r['prevAvg'] ? 'up' : 'down'));
                    $pct = fn($n) => $r['scored'] > 0 ? round(100 * $n / $r['scored']) : 0;
                    $sub = implode(' · ', array_filter([$r['code'], $r['branch'], $r['active'] ? '' : 'Inactive'])); ?>
                    <tr>
                        <td><div class="jc-cell-primary"><span class="jc-avatar"><?= jcE(jcInitials($parts[0] ?? '', end($parts) ?: '')) ?></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($r['name']) ?></div><?php if ($sub !== ''): ?><div class="jc-cell-sub"><?= jcE($sub) ?></div><?php endif; ?></div></div></td>
                        <td class="jc-num"><?= number_format($r['ratings']) ?></td>
                        <td data-sort="<?= $r['avg'] ?? -1 ?>"><span class="pms-rating"><?= jcStars($r['avg']) ?><?php if ($dir): ?><i class="fa-solid fa-arrow-<?= $dir ?> fv-trend is-<?= $dir ?>" title="<?= $dir === 'up' ? 'Up' : 'Down' ?> from <?= number_format($r['prevAvg'], 1) ?> in the previous period"></i><?php endif; ?></span></td>
                        <td data-priority="low" data-sort="<?= $r['scored'] > 0 ? $pct($r['pos']) : -1 ?>">
                            <?php if ($r['scored'] > 0): ?>
                            <div class="pms-sent" title="<?= jcE('Positive ' . $pct($r['pos']) . '% · Neutral ' . $pct($r['neu']) . '% · Negative ' . $pct($r['neg']) . '% of ' . $r['scored'] . ' scored') ?>">
                                <div class="jc-hbar" aria-hidden="true">
                                    <?php foreach (['pos' => 'is-success', 'neu' => 'is-neutral', 'neg' => 'is-brand'] as $k => $cls): if ($r[$k] > 0): ?><span class="<?= $cls ?>" style="width:<?= $pct($r[$k]) ?>%"></span><?php endif; endforeach; ?>
                                </div>
                                <span class="pms-sent-cap"><?= $pct($r['pos']) ?>% positive · <?= $pct($r['neg']) ?>% negative</span>
                            </div>
                            <?php else: ?><span class="jc-text-muted"><?= $r['ratings'] > 0 ? 'Scoring pending' : '—' ?></span><?php endif; ?>
                        </td>
                        <td class="jc-num" data-sort="<?= $r['composite'] ?? -1 ?>">
                            <?php if ($r['composite'] === null): ?><span class="jc-text-muted">—</span>
                            <?php else: $dd = $r['delta'] === null ? null : ($r['delta'] > 0 ? 'up' : ($r['delta'] < 0 ? 'down' : 'flat')); ?>
                            <span class="pms-composite"><b><?= number_format($r['composite'], 1) ?></b><?php if ($dd): ?><span class="jc-delta jc-delta--<?= $dd ?>" title="Change over the last 30 days"><?= ($r['delta'] > 0 ? '+' : ($r['delta'] < 0 ? '−' : '')) . number_format(abs($r['delta']), 1) ?></span><?php endif; ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="jc-col-actions"><?= jcIconBtn('fa-eye', 'View trainer', "data-pms-trainer='" . htmlspecialchars(json_encode($r), ENT_QUOTES, 'UTF-8') . "'") ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php $rankingHtml = ob_get_clean();
$pmsCfg = ['source' => 'trainer', 'live' => 'pm-trainer-sentiment', 'branch' => $P['branch'], 'branchLabel' => $P['branchLabel'],
           'from' => $df, 'to' => $dt, 'periodLabel' => $periodLabel, 'self' => jcUrl(), 'trainers' => $summaryTrainers,
           'focus' => ($_GET['focus'] ?? '') === 'flagged' ? 'flagged' : ''];
?>
<div class="jc-page" data-jc-live="pm-trainer-sentiment" data-jc-url="<?= jcE(jcUrl(['focus' => null])) ?>">

    <?= pmsHead('Trainer Sentiment', rptFilterLine($bid, $df, $dt), 'trainer') ?>

    <?php
    $FV = ['df' => $df, 'dt' => $dt, 'bid' => $bid, 'source' => 'trainer',
           'periodLabel' => $periodLabel, 'periodBar' => $P['bar'],
           'trainers' => $trRows, 'trainerRanking' => false,
           'beforeFeedback' => $rankingHtml . pmsSummaryCard('trainer', $summaryTrainers),
           'flagged' => pmsFlaggedCard('trainer')];
    include '../includes/feedback_view.php';
    ?>

    <?= pmsCfgPart($pmsCfg) ?>
</div>

<!-- One trainer: this period's numbers, category breakdown, every rating (hide / unhide) -->
<div class="modal fade" id="pmsTrainerModal" tabindex="-1" aria-hidden="true" aria-labelledby="pmsTrainerTitle">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="pmsTrainerTitle">Trainer feedback</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body">
        <div id="pmsTrHead"></div>
        <div class="jc-grid-2 pms-tr-top">
            <section class="jc-detail-section">
                <h3 class="jc-detail-title"><i class="fa-solid fa-chart-simple" aria-hidden="true"></i><span id="pmsTrPeriod"><?= jcE($periodLabel) ?></span></h3>
                <div id="pmsTrMetrics"></div>
            </section>
            <section class="jc-detail-section">
                <h3 class="jc-detail-title"><i class="fa-solid fa-chart-pie" aria-hidden="true"></i>Category breakdown</h3>
                <div class="jc-chart-box"><canvas id="pmsTrRadar" role="img" aria-label="Average rating per category, 1 to 5"></canvas></div>
            </section>
        </div>
        <section class="jc-detail-section">
            <h3 class="jc-detail-title"><i class="fa-solid fa-star" aria-hidden="true"></i>All ratings</h3>
            <div class="jc-card jc-table-card">
                <?= jcTableToolbar(['count' => 0, 'noun' => 'rating', 'placeholder' => 'Search member or comment…']) ?>
                <div class="jc-table-wrap">
                    <table class="jc-table" data-jc-table id="pmsTrRatingsTable" data-empty-title="No ratings yet for this trainer" data-empty-icon="fa-star">
                        <thead><tr><th>Rated</th><th>Member</th><th>Rating</th><th>Sentiment</th><th data-priority="low">Comment</th><th data-priority="low">Status</th><th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th></tr></thead>
                        <tbody id="pmsTrRatingsBody"></tbody>
                    </table>
                </div>
            </div>
            <p class="jc-detail-note">Hiding keeps the original rating but removes it from this page’s lists and scores. It still counts toward the composite score.</p>
        </section>
      </div>
      <div class="jc-modal-footer"><button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button></div>
    </div>
  </div>
</div>

<?= pmsScript($pmsCfg) ?>
<script>
(function () {
    var SELF = <?= json_encode(jcUrl()) ?>;
    var esc = window.jcEsc, D = window.jcDetail;
    var modal = document.getElementById('pmsTrainerModal');
    var root = document.querySelector('[data-jc-live="pm-trainer-sentiment"]');
    var current = null, changed = false;

    function pct(n, d) { return d > 0 ? Math.round(100 * n / d) + '%' : '—'; }
    function drawRadar() {
        if (!current || typeof window.jcChart !== 'function' || typeof Chart === 'undefined') return;
        var labels = Object.keys(current.cats || {});
        jcChart('pmsTrRadar', { type: 'radar', labels: labels, series: [{ label: 'Average', data: labels.map(function (k) { return current.cats[k]; }) }],
            format: 'rating', emptyText: 'No category ratings in this period',
            options: { scales: { r: { min: 0, max: 5, ticks: { stepSize: 1 } } } } });
    }
    function loadRatings() {
        var body = document.getElementById('pmsTrRatingsBody');
        body.innerHTML = '<tr class="jc-table-skel"><td colspan="7"><span class="jc-skeleton jc-skeleton--line"></span></td></tr>';
        jcTableRefresh('pmsTrRatingsTable');
        fetch('rating_admin_api.php?action=list_ratings&trainer_id=' + encodeURIComponent(current.id), { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { if (r.redirected) { if (window.jcSessionExpired) jcSessionExpired(r.url); throw new Error('session expired'); } return r.json(); })
            .then(function (res) {
                if (!res.success) { body.innerHTML = ''; jcTableRefresh('pmsTrRatingsTable'); jcToast(res.message || 'Could not load ratings.', 'error'); return; }
                body.innerHTML = res.ratings.map(function (r) {
                    var id = parseInt(r.rating_id, 10), hidden = parseInt(r.is_hidden, 10) === 1;
                    var comment = r.feedback && String(r.feedback).trim() !== ''
                        ? '<span class="jc-clamp-2 fv-comment" title="' + esc(r.feedback) + '">' + esc(r.feedback) + '</span>'
                        : '<span class="jc-text-muted">No written comment</span>';
                    return '<tr' + (hidden ? ' class="pms-row-hidden"' : '') + '>' +
                        '<td class="jc-nowrap">' + esc(jcFormat.date(r.rated_at)) + '<div class="jc-cell-sub">Session ' + esc(jcFormat.date(r.session_date)) + '</div></td>' +
                        '<td>' + esc(r.member_name) + '</td>' +
                        '<td data-sort="' + (parseInt(r.rating, 10) || 0) + '">' + jcStarsHtml(r.rating) + '</td>' +
                        '<td>' + (r.sentiment_label ? jcStatusBadge(r.sentiment_label) : jcStatusBadge('Pending', 'Pending')) + '</td>' +
                        '<td data-priority="low">' + comment + '</td>' +
                        '<td data-priority="low">' + (hidden ? jcStatusBadge('Hidden', 'Hidden') : '<span class="jc-text-muted">Visible</span>') + '</td>' +
                        '<td class="jc-col-actions">' + (hidden
                            ? '<button type="button" class="jc-btn jc-btn--icon" data-jc-tip="Unhide" aria-label="Unhide" onclick="pmsHideRating(' + id + ', 0)"><i class="fa-solid fa-eye" aria-hidden="true"></i></button>'
                            : '<button type="button" class="jc-btn jc-btn--icon" data-jc-tip="Hide" aria-label="Hide" onclick="pmsHideRating(' + id + ', 1)"><i class="fa-solid fa-eye-slash" aria-hidden="true"></i></button>') + '</td>' +
                    '</tr>';
                }).join('');
                jcTableRefresh('pmsTrRatingsTable');
            })
            .catch(function () { body.innerHTML = ''; jcTableRefresh('pmsTrRatingsTable'); jcToast('Network error while loading ratings.', 'error'); });
    }
    function open(t) {
        current = t; changed = false;
        // the period on screen (a live swap may have changed it since this script ran)
        var cfg = root && root.querySelector('[data-jc-part="pms-cfg"]');
        try { if (cfg) document.getElementById('pmsTrPeriod').textContent = JSON.parse(cfg.getAttribute('data-json')).periodLabel; } catch (e) {}
        var parts = String(t.name || '').trim().split(/\s+/);
        document.getElementById('pmsTrHead').innerHTML = D.head({
            initials: ((parts[0] || '').charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '')).toUpperCase(),
            name: t.name, code: [t.code, t.branch].filter(Boolean).join(' · '), badges: t.active ? '' : jcStatusBadge('Inactive') });
        document.getElementById('pmsTrMetrics').innerHTML = D.metrics([
            { value: t.avg === null ? '—' : Number(t.avg).toFixed(1), label: 'Average rating' },
            { value: String(t.ratings), label: 'Rated sessions' },
            { value: t.recommend === null ? '—' : t.recommend + '%', label: 'Would recommend' },
            { value: pct(t.pos, t.scored), label: 'Positive' },
            { value: pct(t.neu, t.scored), label: 'Neutral' },
            { value: pct(t.neg, t.scored), label: 'Negative' }
        ]);
        modal.addEventListener('shown.bs.modal', drawRadar, { once: true }); // the canvas needs its real size
        bootstrap.Modal.getOrCreateInstance(modal).show();
        loadRatings();
    }
    // delegated on the live root: the ranking card is swapped in place on every filter change
    if (root) root.addEventListener('click', function (e) {
        var b = e.target.closest('[data-pms-trainer]'); if (b) open(JSON.parse(b.getAttribute('data-pms-trainer')));
    });
    window.pmsHideRating = function (ratingId, hide) {
        (hide ? jcConfirm({ title: 'Hide this rating?', text: 'It leaves this page’s lists and scores but stays in the database, and you can unhide it any time.', confirmText: 'Hide rating', variant: 'warning' }) : Promise.resolve(true))
            .then(function (ok) {
                if (!ok) return;
                pmsPost({ action: hide ? 'hide_rating' : 'unhide_rating', rating_id: ratingId })
                    .then(function (res) {
                        if (!res.success) { jcToast(res.message || 'Could not update the rating.', 'error'); return; }
                        changed = true;
                        jcToast(hide ? 'Rating hidden' : 'Rating visible again', 'success');
                        loadRatings();
                    })
                    .catch(function () { jcToast('Network error. Please try again.', 'error'); });
            });
    };
    // a hidden / unhidden rating changes this page's numbers: refresh the same view once the window closes
    if (modal) modal.addEventListener('hidden.bs.modal', function () {
        if (changed && !(window.jcLiveRefresh && root && root.isConnected && jcLiveRefresh(root)) && typeof window.loadContent === 'function') window.loadContent(SELF);
        changed = false;
    });
})();
</script>
