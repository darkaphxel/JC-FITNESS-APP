<?php
// ============================================================
// BRAND AMBASSADOR — Trainer Sentiment
// Sidebar: Feedback & Ratings → Trainer Sentiment (sibling: gym_sentiment.php).
// The PM page (project_manager/trainer_sentiment.php) for the BA's OWN branch:
//   includes/feedback_view.php, source 'trainer', bid = the session branch —
//     average rating + Positive / Neutral / Negative, sentiment over time,
//     category breakdown (radar), rating trend, themes, the feedback table
//   Trainer ranking (this page) — per trainer of the branch: this period's rating,
//     trend vs the previous period, sentiment split and the composite score; the
//     eye opens that trainer's numbers + category radar ("Show their feedback"
//     filters the table below). Hiding a rating stays a PM action.
// Live page (data-jc-live): period pills, tiles, chips and the table swap in place.
// GET: range (+ from, to); table: q, fs, ft, fr, theme, sort, dir, page, per_page.
// ============================================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ba_sentiment_tools.php';
require_once '../includes/trainer_performance_functions.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);
$bid = basBranch($session);

$P = basPeriod('trainer_sentiment.php');
$df = $P['from']; $dt = $P['to'];
$periodLabel = rptDateRangeLabel($df, $dt);

// ── Trainer ranking (same numbers as the PM page, this branch only) ──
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
        'id' => $id, 'name' => trim(html_entity_decode((string)$t['trainer_name'], ENT_QUOTES, 'UTF-8')), 'active' => (int)$t['is_active'] === 1,
        'fname' => trim((string)$t['trainer_name']),   // as stored: the feedback table's trainer filter (ft) matches it exactly
        'code' => (string)($m['trainer_code'] ?? ''),
        'ratings' => (int)$t['ratings'], 'avg' => $t['avg_rating'] !== null ? round((float)$t['avg_rating'], 2) : null,
        'prevAvg' => isset($trPrevAvg[$id]) ? (float)$trPrevAvg[$id] : null,
        'scored' => (int)$t['scored'], 'pos' => (int)$t['pos'], 'neu' => (int)$t['neu'], 'neg' => (int)$t['neg'],
        'recommend' => $c && $c['recommend'] !== null ? (int)round(100 * (float)$c['recommend']) : null,
        'composite' => $comp, 'delta' => $comp !== null && ($tr30[$id] ?? null) !== null ? round($comp - $tr30[$id], 1) : null,
        'cats' => $cats,
    ];
}
usort($ranking, fn($a, $b) => (($b['avg'] ?? -1) <=> ($a['avg'] ?? -1)) ?: ($b['ratings'] <=> $a['ratings']));

ob_start(); ?>
    <!-- Trainer ranking -->
    <section class="jc-card jc-table-card" id="basRanking" data-jc-part="ranking">
        <?= jcTableToolbar(['title' => 'Trainer ranking', 'count' => count($ranking), 'noun' => 'trainer', 'placeholder' => 'Search trainers…']) ?>
        <p class="pms-table-note">Rating and sentiment cover <?= jcE($periodLabel) ?>; arrows compare with the previous period. Composite is the overall performance score and its change over the last 30 days.</p>
        <div class="jc-table-wrap">
            <table class="jc-table jc-table--fixed" data-jc-table id="basRankingTable" data-empty-title="No trainers found" data-empty-icon="fa-dumbbell" style="--jc-table-min: 760px">
                <thead><tr>
                    <th style="width:100%">Trainer</th><th class="jc-num" style="width:96px">Rated</th><th style="width:176px">Average rating</th>
                    <th data-priority="low" style="width:90%">Sentiment</th><th class="jc-num" style="width:128px">Composite</th>
                    <th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody>
                <?php if (!$ranking): echo jcEmptyRow(6, 'No trainers', 'No active trainers or trainer feedback for this branch.', 'fa-dumbbell');
                else: foreach ($ranking as $r):
                    $parts = preg_split('/\s+/', $r['name']);
                    $dir = $r['avg'] === null || $r['prevAvg'] === null ? '' : (abs($r['avg'] - $r['prevAvg']) < 0.05 ? '' : ($r['avg'] > $r['prevAvg'] ? 'up' : 'down'));
                    $pct = fn($n) => $r['scored'] > 0 ? round(100 * $n / $r['scored']) : 0;
                    $sub = implode(' · ', array_filter([$r['code'], $r['active'] ? '' : 'Inactive'])); ?>
                    <tr>
                        <td><div class="jc-cell-primary"><span class="jc-avatar"><?= jcE(jcInitials($parts[0] ?? '', end($parts) ?: '')) ?></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($r['name']) ?></div><div class="jc-cell-sub"><?= jcE($sub !== '' ? $sub : 'Trainer') ?></div></div></div></td>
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
                        <td class="jc-col-actions"><?= jcIconBtn('fa-eye', 'View trainer', "data-bas-trainer='" . htmlspecialchars(json_encode($r), ENT_QUOTES, 'UTF-8') . "'") ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php $rankingHtml = ob_get_clean();
?>
<div class="jc-page" id="basTrainerPage" data-jc-live="ba-trainer-sentiment" data-jc-url="<?= jcE(jcUrl()) ?>">

    <?= basHead('Trainer Sentiment', rptBranchName($bid) . ' · ' . $periodLabel, ['gym_sentiment.php', 'Gym Sentiment']) ?>

    <?php
    $FV = ['df' => $df, 'dt' => $dt, 'bid' => $bid, 'source' => 'trainer',
           'periodLabel' => $periodLabel, 'periodBar' => $P['bar'],
           'trainers' => $trRows, 'trainerRanking' => false,
           'beforeFeedback' => $rankingHtml];
    include '../includes/feedback_view.php';
    ?>

</div>

<!-- One trainer: this period's numbers + category breakdown -->
<div class="modal fade" id="basTrainerModal" tabindex="-1" aria-hidden="true" aria-labelledby="basTrainerTitle">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="basTrainerTitle">Trainer feedback</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body">
        <div id="basTrHead"></div>
        <section class="jc-detail-section">
            <h3 class="jc-detail-title"><i class="fa-solid fa-chart-simple" aria-hidden="true"></i><span id="basTrPeriod"><?= jcE($periodLabel) ?></span></h3>
            <div id="basTrMetrics"></div>
        </section>
        <section class="jc-detail-section">
            <h3 class="jc-detail-title"><i class="fa-solid fa-chart-pie" aria-hidden="true"></i>Category breakdown</h3>
            <div class="jc-chart-box"><canvas id="basTrRadar" role="img" aria-label="Average rating per category, 1 to 5"></canvas></div>
        </section>
      </div>
      <div class="jc-modal-footer">
        <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>
        <button type="button" class="jc-btn jc-btn--primary" id="basTrFeedbackBtn"><i class="fa-solid fa-comments" aria-hidden="true"></i>Show their feedback</button>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
    var root = document.getElementById('basTrainerPage');
    var modal = document.getElementById('basTrainerModal');
    if (!root || !modal) return;
    var D = window.jcDetail, current = null;
    function pct(n, d) { return d > 0 ? Math.round(100 * n / d) + '%' : '—'; }
    function drawRadar() {
        if (!current || typeof window.jcChart !== 'function') return;
        var labels = Object.keys(current.cats || {});
        jcChart('basTrRadar', { type: 'radar', labels: labels, series: [{ label: 'Average', data: labels.map(function (k) { return current.cats[k]; }) }],
            format: 'rating', emptyText: 'No category ratings in this period',
            options: { scales: { r: { min: 0, max: 5, ticks: { stepSize: 1 } } } } });
    }
    function open(t) {
        current = t;
        var parts = String(t.name || '').trim().split(/\s+/);
        document.getElementById('basTrHead').innerHTML = D.head({
            initials: ((parts[0] || '').charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '')).toUpperCase(),
            name: t.name, code: t.code, badges: t.active ? '' : jcStatusBadge('Inactive') });
        document.getElementById('basTrMetrics').innerHTML = D.metrics([
            { value: t.avg === null ? '—' : Number(t.avg).toFixed(1), label: 'Average rating' },
            { value: String(t.ratings), label: 'Rated sessions' },
            { value: t.recommend === null ? '—' : t.recommend + '%', label: 'Would recommend' },
            { value: pct(t.pos, t.scored), label: 'Positive' },
            { value: pct(t.neu, t.scored), label: 'Neutral' },
            { value: pct(t.neg, t.scored), label: 'Negative' }
        ]);
        var p = root.querySelector('[data-jc-part="sub"]');
        document.getElementById('basTrPeriod').textContent = p ? p.textContent.split(' · ').slice(1).join(' · ') : '';
        document.getElementById('basTrFeedbackBtn').disabled = !t.ratings;
        modal.addEventListener('shown.bs.modal', drawRadar, { once: true }); // the canvas needs its real size
        bootstrap.Modal.getOrCreateInstance(modal).show();
    }
    // delegated: the ranking card is swapped by every period change
    root.addEventListener('click', function (e) {
        var b = e.target.closest('[data-bas-trainer]'); if (b) open(JSON.parse(b.getAttribute('data-bas-trainer')));
    });
    // "Show their feedback": the table below, filtered to this trainer (live, same period)
    document.getElementById('basTrFeedbackBtn').addEventListener('click', function () {
        if (!current) return;
        var u = new URL(root.getAttribute('data-jc-url') || 'trainer_sentiment.php', location.href);
        ['page', 'q', 'fs', 'fr', 'theme'].forEach(function (k) { u.searchParams.delete(k); });
        u.searchParams.set('ft', current.fname || current.name);
        bootstrap.Modal.getOrCreateInstance(modal).hide();
        jcNavigate(u.pathname.split('/').pop() + u.search + '#fvFeedback', root);
    });
})();
</script>
