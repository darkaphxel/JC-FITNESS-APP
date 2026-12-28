<?php
// ============================================================
// Shared FEEDBACK & SENTIMENT layout. Two modes:
//   combined — BA Analytics → Satisfaction: trainer + gym feedback together.
//   source   — PM Feedback & Ratings → Gym Sentiment / Trainer Sentiment
//              ($FV['source'] = 'gym' | 'trainer'): one feedback source only —
//              Positive / Neutral / Negative tiles, sentiment over time and that
//              source's category breakdown (radar, same as the trainer dashboard).
// Every number comes from functions that already exist:
//   anSatisfaction()              — combined: responses, average, negative, 1–5 distribution, weekly average
//   rptFeedbackSummary()          — combined: positive / neutral / negative split (scored rows)
//   rptGymFeedbackAggregate()     — gym categories + recurring themes (source mode: every gym number)
//   rptTrainerFeedbackAggregate() — trainer categories + recurring themes (source mode: every trainer number)
//   rptTrainerFeedbackTable()     — per-trainer ratings / average / positive / negative (+ previous period for the trend)
//   rptFeedbackUnionSql()         — the feedback list (same population as Reports → Feedback), paged here;
//                                   source mode also buckets it for the over-time charts
//
// Caller sets $FV and includes this file:
//   $FV = ['df' => 'Y-m-d', 'dt' => 'Y-m-d', 'bid' => ?int, 'prev' => ['from','to','label'],
//          'periodLabel' => 'Apr 1 – Sep 30, 2026', 'periodBar' => html, 'flagged' => html (PM)];
//   source mode adds 'source' => 'gym'|'trainer', 'beforeFeedback' => html (page cards above the
//   feedback table), 'trainers' => rptTrainerFeedbackTable() rows the caller already has, and
//   'trainerRanking' => false when the caller renders its own trainer table.
// GET (feedback table): q, page, per_page, sort, dir, ft (trainer name|gym), fr (1–5), theme,
//   fs: positive | neutral | negative (sentiment label) | alert (negative sentiment OR rated ≤ 2 —
//   RPT_NEGATIVE_SQL, the dashboards' "negative feedback" count).
// Gym source only — replies (includes/gym_feedback.php): the check-ins are anonymous (#FB-03051, never
//   a name), a Reply column + filter rs = needs | replied | resolved, and the reply window (#fvtModal,
//   gym_feedback_api.php next to the page). $FV['openTicket'] = id opens that conversation on load.
// Live-capable: inside a caller's [data-jc-live] root (BA sentiment pages) every section below is a
// data-jc-part, so the period pills, KPI tiles, theme chips and the table's search / filters / sort /
// pages swap in place; the charts redraw from the fv-data part. The PM and BA sentiment pages are all
// live now; without a live root the attributes are inert and links reload the page as before.
// ============================================================

require_once __DIR__ . '/analytics_functions.php';
require_once __DIR__ . '/ui.php';

$fvDf = $FV['df']; $fvDt = $FV['dt']; $fvBid = $FV['bid'] ?: null;
$fvSrc = in_array($FV['source'] ?? '', ['gym', 'trainer'], true) ? $FV['source'] : null;
// Gym check-ins: anonymous, with replies. The reply tables are created on the first visit.
$fvTickets = $fvSrc === 'gym';
if ($fvTickets) {
    require_once __DIR__ . '/gym_feedback.php';
    gfEnsureSchema();
}
$fvOpenTicket = $fvTickets ? (int)($FV['openTicket'] ?? 0) : 0;
$fvPrev = $FV['prev'] ?? null;
if (!$fvPrev) { [$pf, $pt] = rptPreviousPeriod($fvDf, $fvDt); $fvPrev = ['from' => $pf, 'to' => $pt, 'label' => 'previous period']; }

if ($fvSrc) {
    // one source: its aggregate carries the rating, sentiment split, categories and themes
    $fvAggFn   = $fvSrc === 'gym' ? 'rptGymFeedbackAggregate' : 'rptTrainerFeedbackAggregate';
    $fvAgg     = $fvAggFn($fvDf, $fvDt, $fvBid);
    $fvAggPrev = $fvAggFn($fvPrev['from'], $fvPrev['to'], $fvBid);
    $fvGymAgg  = $fvSrc === 'gym' ? $fvAgg : null;
    $fvTrAgg   = $fvSrc === 'trainer' ? $fvAgg : null;
} else {
    $fvSat     = anSatisfaction($fvDf, $fvDt, $fvBid);
    $fvSatPrev = anSatisfaction($fvPrev['from'], $fvPrev['to'], $fvBid);
    $fvSum     = rptFeedbackSummary($fvDf, $fvDt, $fvBid);
    $fvTrAgg   = rptTrainerFeedbackAggregate($fvDf, $fvDt, $fvBid);
    $fvGymAgg  = rptGymFeedbackAggregate($fvDf, $fvDt, $fvBid);
}
$fvTrainers = $fvSrc === 'gym' ? [] : ($FV['trainers'] ?? rptTrainerFeedbackTable($fvDf, $fvDt, $fvBid));
$fvShowRanking = $fvSrc !== 'gym' && ($FV['trainerRanking'] ?? true) !== false;
$fvTrainersPrev = [];
if ($fvShowRanking) {
    foreach (rptTrainerFeedbackTable($fvPrev['from'], $fvPrev['to'], $fvBid) as $r) { $fvTrainersPrev[(int)$r['trainer_id']] = $r; }
}

// ── Themes: recurring themes merged by theme key (gym + trainer, or the one source) ──
$fvThemes = ['pos' => [], 'neg' => []];
foreach (array_filter([$fvGymAgg, $fvTrAgg]) as $agg) {
    foreach (['pos' => 'recurring_compliments', 'neg' => 'recurring_complaints'] as $k => $src) {
        foreach ($agg[$src] as $t) {
            $key = $t['theme'];
            if (!isset($fvThemes[$k][$key])) $fvThemes[$k][$key] = ['theme' => $key, 'label' => $t['label'], 'count' => 0, 'score' => 0];
            $fvThemes[$k][$key]['count'] += (int)$t['count'];
            $fvThemes[$k][$key]['score'] += (float)$t['score'];
        }
    }
}
foreach ($fvThemes as $k => $list) { uasort($list, fn($a, $b) => $b['score'] <=> $a['score']); $fvThemes[$k] = array_slice($list, 0, 8); }

// ── Feedback table (server mode) ──
$fp = jcTableParams(['date' => 'f.submitted_at', 'rating' => 'f.rating', 'member' => 'f.member_name', 'ref' => 'f.id'], 'date', 'desc', 10);
$fvF = [
    'fs'    => in_array($_GET['fs'] ?? '', ['positive', 'neutral', 'negative', 'alert'], true) ? $_GET['fs'] : '',
    'ft'    => trim((string)($_GET['ft'] ?? '')),
    'fr'    => in_array((int)($_GET['fr'] ?? 0), [1, 2, 3, 4, 5], true) ? (int)$_GET['fr'] : 0,
    'theme' => isset(FI_LEXICON[$_GET['theme'] ?? '']) ? $_GET['theme'] : '',
    // gym only: the reply status (includes/gym_feedback.php)
    'rs'    => $fvTickets && in_array($_GET['rs'] ?? '', ['needs', 'replied', 'resolved'], true) ? $_GET['rs'] : '',
];
// the trainer filter only means something on trainer feedback
if ($fvSrc === 'gym' || ($fvSrc === 'trainer' && $fvF['ft'] === 'gym')) $fvF['ft'] = '';
$fvWhere = []; $fvBinds = [];
if ($fvSrc) $fvWhere[] = "f.source = '{$fvSrc}'"; // whitelisted above
if ($fvF['fs'] === 'alert') $fvWhere[] = RPT_NEGATIVE_SQL;
elseif ($fvF['fs'] !== '') $fvWhere[] = "f.sentiment_label = '" . ucfirst($fvF['fs']) . "'"; // whitelisted above
if ($fvF['fr']) { $fvWhere[] = 'f.rating = :fvfr'; $fvBinds[':fvfr'] = $fvF['fr']; }
if ($fvF['ft'] === 'gym') $fvWhere[] = "f.source = 'gym'";
elseif ($fvF['ft'] !== '') { $fvWhere[] = 'f.trainer_name = :fvft'; $fvBinds[':fvft'] = $fvF['ft']; }
if ($fvF['theme'] !== '') {
    // same case-insensitive substring match as fiExtractThemeHits()
    $or = []; $i = 0;
    foreach (FI_LEXICON[$fvF['theme']] as $words) foreach ($words as $kw) { $or[] = "LOWER(f.feedback) LIKE :fvth{$i}"; $fvBinds[":fvth{$i}"] = '%' . mb_strtolower($kw) . '%'; $i++; }
    $fvWhere[] = '(' . implode(' OR ', $or) . ')';
}
if ($fp['q'] !== '') {
    $fvWhere[] = '(f.member_name LIKE :fvq1 OR f.trainer_name LIKE :fvq2 OR f.feedback LIKE :fvq3)';
    $fvBinds[':fvq1'] = $fvBinds[':fvq2'] = $fvBinds[':fvq3'] = '%' . $fp['q'] . '%';
}
if ($fvF['rs'] !== '') $fvWhere[] = gfReplyFilterSql($fvF['rs']);
$fvWhereSql = $fvWhere ? ' WHERE ' . implode(' AND ', $fvWhere) : '';
// gym: each check-in's reply state comes along (alias gt); '' before the reply tables exist
$fvJoin    = $fvTickets ? gfJoinSql() : '';
$fvReplCol = $fvJoin !== '' ? ', gt.status AS reply_status' : ', NULL AS reply_status';
$fvTotal = (int)rptRun("SELECT COUNT(*) AS c FROM " . rptFeedbackUnionSql($fvBid) . $fvJoin . $fvWhereSql, $fvDf, $fvDt, $fvBid, $fvBinds, 'one')['c'];
jcTableClamp($fp, $fvTotal);
$fvRows = rptRun("SELECT f.*, " . RPT_NEGATIVE_SQL . " AS is_negative{$fvReplCol} FROM " . rptFeedbackUnionSql($fvBid) . $fvJoin . $fvWhereSql
    . " ORDER BY " . ($fp['order_sql'] ?: 'f.submitted_at DESC') . ", f.source, f.id DESC LIMIT :fvlim OFFSET :fvoff",
    $fvDf, $fvDt, $fvBid, $fvBinds + [':fvlim' => $fp['per_page'], ':fvoff' => $fp['offset']]);
// "Needs reply (N)" in the reply filter: this period, before the table's other filters
$fvNeedsCount = $fvTickets ? gfNeedsReplyCount($fvBid, $fvDf, $fvDt) : 0;
$fvFiltered = $fp['q'] !== '' || $fvF['fs'] || $fvF['ft'] !== '' || $fvF['fr'] || $fvF['theme'] || $fvF['rs'] !== '';
// a filter/page/sort change on the feedback table brings it back into view after the reload
$fvScroll = !empty($FV['scrollToFeedback']) || $fvFiltered || isset($_GET['page']) || isset($_GET['sort']) || isset($_GET['per_page']);

// ── Derived numbers ──
if ($fvSrc) {
    $fvAvg = $fvAgg['avg_rating']; $fvAvgPrev = $fvAggPrev['avg_rating'];
    $fvCounts = $fvAgg['sentiment_counts']; $fvResponses = (int)$fvAgg['volume'];
    $fvDist = [];
    foreach ([5, 4, 3, 2, 1] as $r) $fvDist[$r] = (int)($fvAgg['rating_distribution'][$r] ?? 0);
} else {
    $fvAvg = $fvSat['avg']; $fvAvgPrev = $fvSatPrev['avg'];
    $fvCounts = $fvSum['sentiment_counts']; $fvResponses = (int)$fvSum['responses'];
    $fvDist = $fvSat['dist'];
}
$fvScored = (int)array_sum($fvCounts);
$fvDelta = ($fvAvg !== null && $fvAvgPrev !== null) ? round($fvAvg - $fvAvgPrev, 2) : null;
$fvPct = function ($k) use ($fvCounts, $fvScored) { return $fvScored > 0 ? round(100 * $fvCounts[$k] / $fvScored, 1) : null; };
$fvCatLabel = function ($k) { return ucfirst(fiThemeLabel($k)); };
$fvGymCats = $fvGymAgg ? array_filter($fvGymAgg['category_averages'], fn($v) => $v !== null) : [];
$fvTrCats  = $fvTrAgg ? array_filter($fvTrAgg['category_averages'], fn($v) => $v !== null) : [];
$fvTrendDir = function ($cur, $prev) {
    if ($cur === null || $prev === null) return 'none';
    $d = (float)$cur - (float)$prev;
    return abs($d) < 0.05 ? 'flat' : ($d > 0 ? 'up' : 'down');
};
usort($fvTrainers, function ($a, $b) {
    $x = $a['avg_rating'] === null ? -1 : (float)$a['avg_rating']; $y = $b['avg_rating'] === null ? -1 : (float)$b['avg_rating'];
    return $y <=> $x ?: ((int)$b['ratings'] <=> (int)$a['ratings']);
});
// feedback-table links: a KPI tile / "Clear filters" replaces every table filter; a theme chip
// toggles theme + sentiment and keeps the search, trainer and rating filters
$fvFilterUrl = function (array $over) { return jcUrl($over + ['fs' => null, 'ft' => null, 'fr' => null, 'theme' => null, 'q' => null, 'rs' => null, 'page' => null]) . '#fvFeedback'; };
$fvThemeUrl  = function (?string $theme, string $fs) { return jcUrl(['theme' => $theme, 'fs' => $theme === null ? null : $fs, 'page' => null]) . '#fvFeedback'; };
$fvDistChart = ['labels' => array_map(fn($r) => $r . ((int)$r === 1 ? ' star' : ' stars'), array_keys($fvDist)), 'data' => array_values($fvDist)];

if ($fvSrc) {
    // ── Over time: Monday-start weeks up to ~3 months, calendar months beyond; zero-filled ──
    $fvMonthly = (strtotime($fvDt) - strtotime($fvDf)) / 86400 > 92;
    $fvBuckets = [];
    $b = new DateTimeImmutable($fvDf);
    $b = $fvMonthly ? $b->modify('first day of this month') : $b->modify('-' . ((int)$b->format('N') - 1) . ' days');
    while ($b->format('Y-m-d') <= $fvDt) {
        $fvBuckets[$b->format('Y-m-d')] = ['label' => $b->format($fvMonthly ? 'M Y' : 'M j'), 'avg' => null, 'pos' => 0, 'neu' => 0, 'neg' => 0];
        $b = $b->modify($fvMonthly ? '+1 month' : '+7 days');
    }
    $fvWritten = 0;
    $fvBucketSql = $fvMonthly ? "DATE_FORMAT(f.submitted_at, '%Y-%m-01')" : "DATE_SUB(DATE(f.submitted_at), INTERVAL WEEKDAY(f.submitted_at) DAY)";
    foreach (rptRun("SELECT {$fvBucketSql} AS b, AVG(f.rating) AS avg_rating,
                            COALESCE(SUM(f.sentiment_label = 'Positive'), 0) AS pos, COALESCE(SUM(f.sentiment_label = 'Neutral'), 0) AS neu,
                            COALESCE(SUM(f.sentiment_label = 'Negative'), 0) AS neg, COALESCE(SUM(TRIM(COALESCE(f.feedback, '')) <> ''), 0) AS written
                     FROM " . rptFeedbackUnionSql($fvBid) . " WHERE f.source = '{$fvSrc}' GROUP BY b", $fvDf, $fvDt, $fvBid) as $r) {
        $fvWritten += (int)$r['written'];
        if (!isset($fvBuckets[$r['b']])) continue;
        $fvBuckets[$r['b']] = ['label' => $fvBuckets[$r['b']]['label'], 'avg' => $r['avg_rating'] !== null ? round((float)$r['avg_rating'], 2) : null,
                               'pos' => (int)$r['pos'], 'neu' => (int)$r['neu'], 'neg' => (int)$r['neg']];
    }
    $fvBucketRows = array_values($fvBuckets);
    $fvCats = $fvSrc === 'gym' ? $fvGymCats : $fvTrCats;
    $fvChart = [
        'source' => $fvSrc,
        'time'   => ['labels' => array_column($fvBucketRows, 'label'), 'avg' => array_column($fvBucketRows, 'avg'),
                     'pos' => array_column($fvBucketRows, 'pos'), 'neu' => array_column($fvBucketRows, 'neu'), 'neg' => array_column($fvBucketRows, 'neg')],
        'cat'    => ['labels' => array_map($fvCatLabel, array_keys($fvCats)), 'data' => array_values($fvCats)],
        'sentEmpty' => $fvResponses > 0 ? 'Sentiment scoring pending' : 'No feedback in this period',
    ];
    $fvNoun = $fvSrc === 'gym' ? 'gym' : 'trainer';
} else {
    $fvChart = [
        'source' => null,
        'trend'  => ['labels' => array_column(array_values($fvSat['weekly']), 'label'), 'avg' => array_column(array_values($fvSat['weekly']), 'avg')],
        'dist'   => $fvDistChart,
        'gymCat' => ['labels' => array_map($fvCatLabel, array_keys($fvGymCats)), 'data' => array_values($fvGymCats)],
        'trCat'  => ['labels' => array_map($fvCatLabel, array_keys($fvTrCats)), 'data' => array_values($fvTrCats)],
    ];
}
?>
<div class="jc-page fv-root" id="fvRoot">

<?php if (!empty($FV['periodBar'])) echo $FV['periodBar']; ?>

<?php if ($fvSrc): /* ═══════════ ONE SOURCE (PM Gym Sentiment / Trainer Sentiment) ═══════════ */ ?>

    <!-- KPIs -->
    <div class="jc-stat-grid jc-stat-grid--5" data-jc-part="fv-kpis">
        <?= jcStat([
            'icon' => 'fa-star', 'label' => 'Average rating', 'variant' => 'warning',
            'value' => $fvAvg === null ? '—' : number_format($fvAvg, 1) . ' <small>/ 5</small>',
            'attrs' => 'title="' . jcE($fvAvg === null ? 'No ratings' : number_format($fvAvg, 2) . ' out of 5') . '" data-fv="avg" data-raw="' . jcE($fvAvg === null ? '' : round($fvAvg, 2)) . '"',
            'delta' => $fvDelta, 'deltaText' => $fvDelta === null ? null : (($fvDelta > 0 ? '+' : '') . number_format($fvDelta, 2)),
            'deltaLabel' => 'vs ' . $fvPrev['label'],
            'sub' => $fvDelta === null ? 'Nothing to compare with the ' . $fvPrev['label'] : '',
        ]) ?>
        <?= jcStat([
            'icon' => 'fa-comment-dots', 'label' => 'Responses', 'variant' => 'info',
            'value' => number_format($fvResponses), 'attrs' => 'data-fv="total" data-raw="' . $fvResponses . '"',
            'sub' => number_format($fvWritten) . ' with a written comment',
        ]) ?>
        <?php foreach (['Positive' => ['fa-face-smile', 'success'], 'Neutral' => ['fa-face-meh', 'neutral'], 'Negative' => ['fa-face-frown', 'brand']] as $k => [$icon, $variant]):
            $pct = $fvPct($k); $fs = strtolower($k); ?>
        <?= jcStat([
            'icon' => $icon, 'label' => $k, 'variant' => $variant,
            'value' => $pct === null ? '—' : number_format($pct, 1) . '%',
            'href' => $fvFilterUrl(['fs' => $fs]),
            'attrs' => 'data-jc-nav data-fv="' . $fs . '" data-raw="' . jcE((string)$pct) . '" title="Show ' . $fs . ' ' . $fvNoun . ' feedback in the table below"',
            'sub' => $fvScored > 0 ? number_format($fvCounts[$k]) . ' of ' . number_format($fvScored) . ' scored' : ($fvResponses > 0 ? 'Sentiment scoring pending' : 'No feedback in this period'),
        ]) ?>
        <?php endforeach; ?>
    </div>
    <div data-jc-part="fv-note"><?php if ($fvScored > 0 && $fvScored < $fvResponses): ?>
    <p class="fv-note fv-note--flush">Sentiment percentages are of <?= number_format($fvScored) ?> scored responses · <?= number_format($fvResponses - $fvScored) ?> awaiting scoring</p>
    <?php endif; ?></div>

    <!-- Sentiment over time + category breakdown -->
    <div class="jc-grid-2">
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Sentiment over time</h3><p class="jc-card-sub" data-jc-part="fv-sub-time"><?= $fvMonthly ? 'Monthly' : 'Weekly' ?> responses by sentiment</p></div></div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="fvSentTimeChart" role="img" aria-label="<?= $fvMonthly ? 'Monthly' : 'Weekly' ?> positive, neutral and negative <?= $fvNoun ?> feedback"></canvas></div></div>
        </section>
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Category breakdown</h3><p class="jc-card-sub">Average score per category, 1–5</p></div></div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="fvCatChart" role="img" aria-label="Average <?= $fvNoun ?> rating per category, 1 to 5"></canvas></div></div>
        </section>
    </div>

    <!-- Rating trend + themes -->
    <div class="jc-grid-2">
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Rating trend</h3><p class="jc-card-sub" data-jc-part="fv-sub-trend"><?= $fvMonthly ? 'Monthly' : 'Weekly' ?> average rating</p></div></div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="fvTrendChart" role="img" aria-label="<?= $fvMonthly ? 'Monthly' : 'Weekly' ?> average <?= $fvNoun ?> rating"></canvas></div></div>
        </section>
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Themes</h3><p class="jc-card-sub">Recurring topics in written feedback · select one to filter the table</p></div></div>
            <div class="jc-card-body jc-stack" data-jc-part="fv-themes">
                <?php foreach (['pos' => ['Praised', 'positive'], 'neg' => ['Concerns', 'alert']] as $k => [$title, $fs]): ?>
                <div>
                    <h4 class="fv-theme-title"><?= $title ?></h4>
                    <?php if (!$fvThemes[$k]): ?>
                        <p class="fv-note">No recurring themes in this period.</p>
                    <?php else: ?>
                    <div class="jc-chips">
                        <?php foreach ($fvThemes[$k] as $t): $on = $fvF['theme'] === $t['theme'] && $fvF['fs'] === $fs; ?>
                        <a class="jc-chip" data-jc-nav aria-pressed="<?= $on ? 'true' : 'false' ?>"
                           href="<?= jcE($fvThemeUrl($on ? null : $t['theme'], $fs)) ?>">
                            <?= jcE(ucfirst($t['label'])) ?> <span class="jc-chip-count"><?= number_format($t['count']) ?></span></a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
    </div>

<?php else: /* ═══════════ COMBINED (BA Analytics → Satisfaction) ═══════════ */ ?>

    <!-- KPIs -->
    <div class="jc-stat-grid">
        <?= jcStat([
            'icon' => 'fa-star', 'label' => 'Average rating', 'variant' => 'warning',
            'value' => $fvAvg === null ? '—' : number_format($fvAvg, 1) . ' <small>/ 5</small>',
            'attrs' => 'title="' . jcE($fvAvg === null ? 'No ratings' : number_format($fvAvg, 2) . ' out of 5') . '" data-fv="avg" data-raw="' . jcE($fvAvg === null ? '' : round($fvAvg, 2)) . '"',
            'delta' => $fvDelta, 'deltaText' => $fvDelta === null ? null : (($fvDelta > 0 ? '+' : '') . number_format($fvDelta, 2)),
            'deltaLabel' => 'vs ' . $fvPrev['label'],
            'sub' => $fvDelta === null ? 'No ratings in the ' . $fvPrev['label'] . ' to compare' : '',
        ]) ?>
        <?= jcStat([
            'icon' => 'fa-comment-dots', 'label' => 'Responses', 'variant' => 'info',
            'value' => number_format($fvSat['total']), 'attrs' => 'data-fv="total" data-raw="' . (int)$fvSat['total'] . '"',
            'sub' => number_format($fvSat['trainer_n']) . ' trainer · ' . number_format($fvSat['gym_n']) . ' gym',
        ]) ?>
        <?= jcStat([
            'icon' => 'fa-face-smile', 'label' => 'Positive', 'variant' => 'success',
            'value' => $fvPct('Positive') === null ? '—' : number_format($fvPct('Positive'), 1) . '%',
            'attrs' => 'data-fv="positive" data-raw="' . jcE((string)$fvPct('Positive')) . '"',
            'sub' => $fvScored > 0 ? number_format($fvCounts['Positive']) . ' of ' . number_format($fvScored) . ' scored' : 'Sentiment scoring pending',
        ]) ?>
        <?= jcStat([
            'icon' => 'fa-face-frown', 'label' => 'Negative', 'variant' => 'brand',
            'value' => number_format($fvSat['negative']), 'href' => $fvFilterUrl(['fs' => 'alert']),
            'attrs' => 'data-jc-nav data-fv="negative" data-raw="' . (int)$fvSat['negative'] . '" title="Show negative feedback in the table below"',
            'sub' => 'Rating ≤ 2 or negative sentiment',
        ]) ?>
    </div>

    <!-- Sentiment distribution -->
    <section class="jc-card">
        <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Sentiment distribution</h3><p class="jc-card-sub"><?= jcE($FV['periodLabel']) ?></p></div></div>
        <div class="jc-card-body">
        <?php if ($fvResponses === 0): ?>
            <?= jcEmpty('No feedback in this period', 'Try a longer period.', 'fa-comment-dots', '', 'jc-empty--compact') ?>
        <?php elseif ($fvScored === 0): ?>
            <?= jcEmpty('Sentiment scoring pending', number_format($fvResponses) . ' responses are waiting for the sentiment service.', 'fa-clock', '', 'jc-empty--compact') ?>
        <?php else: ?>
            <div class="jc-hbar" role="img" aria-label="<?= jcE('Positive ' . $fvPct('Positive') . '%, Neutral ' . $fvPct('Neutral') . '%, Negative ' . $fvPct('Negative') . '%') ?>">
                <?php foreach (['Positive' => 'is-success', 'Neutral' => 'is-neutral', 'Negative' => 'is-brand'] as $k => $cls): if ($fvCounts[$k] > 0): ?>
                <span class="<?= $cls ?>" style="width:<?= $fvPct($k) ?>%" title="<?= jcE($k . ': ' . $fvCounts[$k]) ?>"></span>
                <?php endif; endforeach; ?>
            </div>
            <div class="jc-legend jc-legend--static fv-legend">
                <?php foreach (['Positive' => 'is-success', 'Neutral' => 'is-neutral', 'Negative' => 'is-brand'] as $k => $cls): ?>
                <span class="jc-legend-item"><i class="jc-dot <?= $cls ?>"></i><?= $k ?> <b><?= number_format($fvCounts[$k]) ?></b> <?= number_format((float)$fvPct($k), 1) ?>%</span>
                <?php endforeach; ?>
            </div>
            <?php if ($fvScored < $fvResponses): ?>
            <p class="fv-note">Percentages are of <?= number_format($fvScored) ?> scored responses · <?= number_format($fvResponses - $fvScored) ?> awaiting scoring</p>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </section>

    <!-- Rating trend + distribution -->
    <div class="jc-grid-2">
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Rating trend</h3><p class="jc-card-sub">Weekly average · <?= jcE($FV['periodLabel']) ?></p></div></div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="fvTrendChart" role="img" aria-label="Weekly average rating"></canvas></div></div>
        </section>
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Rating distribution</h3><p class="jc-card-sub">Trainer + gym feedback</p></div></div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="fvDistChart" role="img" aria-label="Feedback count per star rating"></canvas></div></div>
        </section>
    </div>

    <!-- Category breakdown (radar, same as the trainer dashboard) -->
    <div class="jc-grid-2">
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Gym category breakdown</h3><p class="jc-card-sub">Average score per category, 1–5</p></div></div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="fvGymCatChart" role="img" aria-label="Average gym rating per category, 1 to 5"></canvas></div></div>
        </section>
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Trainer category breakdown</h3><p class="jc-card-sub">Average score per category, 1–5</p></div></div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="fvTrCatChart" role="img" aria-label="Average trainer rating per category, 1 to 5"></canvas></div></div>
        </section>
    </div>

    <!-- Themes -->
    <section class="jc-card">
        <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Themes</h3><p class="jc-card-sub">Most active topics in written feedback · select one to filter the feedback table</p></div></div>
        <div class="jc-card-body">
            <div class="jc-grid-2 fv-themes">
                <?php foreach (['pos' => ['Top positive', 'positive'], 'neg' => ['Top negative', 'alert']] as $k => [$title, $fs]): ?>
                <div>
                    <h4 class="fv-theme-title"><?= $title ?></h4>
                    <?php if (!$fvThemes[$k]): ?>
                        <p class="fv-note">No recurring themes in this period.</p>
                    <?php else: ?>
                    <div class="jc-chips">
                        <?php foreach ($fvThemes[$k] as $t): $on = $fvF['theme'] === $t['theme'] && $fvF['fs'] === $fs; ?>
                        <a class="jc-chip" data-jc-nav aria-pressed="<?= $on ? 'true' : 'false' ?>"
                           href="<?= jcE($fvThemeUrl($on ? null : $t['theme'], $fs)) ?>">
                            <?= jcE(ucfirst($t['label'])) ?> <span class="jc-chip-count"><?= number_format($t['count']) ?></span></a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

<?php endif; ?>

<?php if ($fvShowRanking): ?>
    <!-- Trainer ranking -->
    <section class="jc-card jc-table-card" data-jc-part="fv-ranking">
        <?= jcTableToolbar(['title' => 'Trainer ranking', 'count' => count($fvTrainers), 'noun' => 'trainer', 'placeholder' => 'Search trainers…']) ?>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="fvTrainerTable" data-empty-title="No trainers found">
                <thead><tr>
                    <th>Trainer</th><th class="jc-num">Sessions rated</th><th>Average rating</th>
                    <th class="jc-num">Positive</th><th class="jc-num">Negative</th><th data-nosort class="jc-center">Trend</th>
                </tr></thead>
                <tbody>
                <?php if (!$fvTrainers): echo jcEmptyRow(6, 'No trainers', 'No trainer feedback for this branch.', 'fa-dumbbell');
                else: foreach ($fvTrainers as $t):
                    $name = trim((string)$t['trainer_name']); $parts = preg_split('/\s+/', $name);
                    $scored = (int)$t['scored']; $posPct = $scored > 0 ? round(100 * $t['pos'] / $scored) : null;
                    $prevT = $fvTrainersPrev[(int)$t['trainer_id']] ?? null;
                    $dir = $fvTrendDir($t['avg_rating'], $prevT['avg_rating'] ?? null); ?>
                    <tr>
                        <td><div class="jc-cell-primary"><span class="jc-avatar"><?= jcE(jcInitials($parts[0] ?? '', end($parts) ?: '')) ?></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($name) ?></div><?php if (!(int)$t['is_active']): ?><div class="jc-cell-sub">Inactive</div><?php endif; ?></div></div></td>
                        <td class="jc-num"><?= number_format((int)$t['ratings']) ?></td>
                        <td data-sort="<?= $t['avg_rating'] === null ? -1 : round((float)$t['avg_rating'], 3) ?>"><?= jcStars($t['avg_rating'] === null ? null : (float)$t['avg_rating']) ?></td>
                        <td class="jc-num" data-sort="<?= $posPct ?? -1 ?>"><?= $posPct === null ? '—' : $posPct . '%' ?></td>
                        <td class="jc-num"><?= number_format((int)$t['neg']) ?></td>
                        <td class="jc-center"><?php if ($dir === 'up'): ?><i class="fa-solid fa-arrow-up fv-trend is-up" title="Up vs <?= jcE($fvPrev['label']) ?>"></i><?php elseif ($dir === 'down'): ?><i class="fa-solid fa-arrow-down fv-trend is-down" title="Down vs <?= jcE($fvPrev['label']) ?>"></i><?php else: ?><span class="fv-trend is-flat" title="No change or no earlier ratings">—</span><?php endif; ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>

<?php if (!empty($FV['beforeFeedback'])) echo $FV['beforeFeedback']; ?>

    <!-- Feedback -->
    <section class="jc-card jc-table-card" id="fvFeedback">
        <?php
        $fvShowTrainerCol = $fvSrc !== 'gym';
        $fvFilters = '<select class="jc-select" name="fs" aria-label="Sentiment"><option value="">All sentiment</option>'
            . implode('', array_map(fn($k, $l) => '<option value="' . $k . '"' . ($fvF['fs'] === $k ? ' selected' : '') . '>' . $l . '</option>',
                ['positive', 'neutral', 'negative', 'alert'], ['Positive', 'Neutral', 'Negative', 'Negative or rated ≤ 2'])) . '</select>';
        if ($fvShowTrainerCol) {
            $fvTrainerOpts = '<option value="">All trainers</option>' . ($fvSrc ? '' : '<option value="gym"' . ($fvF['ft'] === 'gym' ? ' selected' : '') . '>Gym feedback</option>');
            foreach ($fvTrainers as $t) { if ((int)$t['ratings'] > 0) $fvTrainerOpts .= '<option' . ($fvF['ft'] === $t['trainer_name'] ? ' selected' : '') . '>' . jcE($t['trainer_name']) . '</option>'; }
            $fvFilters .= '<select class="jc-select" name="ft" aria-label="Trainer">' . $fvTrainerOpts . '</select>';
        }
        $fvFilters .= '<select class="jc-select" name="fr" aria-label="Rating"><option value="">All ratings</option>'
            . implode('', array_map(fn($r) => '<option value="' . $r . '"' . ($fvF['fr'] === $r ? ' selected' : '') . '>' . $r . ($r === 1 ? ' star' : ' stars') . '</option>', [5, 4, 3, 2, 1])) . '</select>';
        if ($fvTickets) {
            $fvFilters .= '<select class="jc-select" name="rs" aria-label="Reply"><option value="">All replies</option>'
                . '<option value="needs"' . ($fvF['rs'] === 'needs' ? ' selected' : '') . '>Needs reply' . ($fvNeedsCount > 0 ? ' (' . number_format($fvNeedsCount) . ')' : '') . '</option>'
                . '<option value="replied"' . ($fvF['rs'] === 'replied' ? ' selected' : '') . '>Replied</option>'
                . '<option value="resolved"' . ($fvF['rs'] === 'resolved' ? ' selected' : '') . '>Resolved</option></select>';
        }
        $fvKeep = array_values(array_diff(array_keys($_GET), ['q', 'page', 'fs', 'ft', 'fr', 'rs', 'sort', 'dir', 'per_page', '_t']));
        $fvCols = 7;   // gym: Date · Ref · Rating · Sentiment · Comment · Reply · actions; otherwise Member + Trainer instead of Ref + Reply
        echo jcTableToolbar(['title' => $fvSrc === 'gym' ? 'Gym feedback' : ($fvSrc === 'trainer' ? 'Trainer feedback' : 'Feedback'), 'count' => $fvTotal, 'noun' => 'response', 'server' => true, 'q' => $fp['q'],
                             'placeholder' => $fvTickets ? 'Search comments…' : ($fvShowTrainerCol ? 'Search member, trainer or comment…' : 'Search member or comment…'), 'filters' => $fvFilters, 'keep' => $fvKeep]);
        /** Reply column: Needs reply (negative and untouched, or the member wrote back) · Replied · Resolved · — */
        $fvReplyBadge = function (?string $status, bool $needs): string {
            if ($needs) return '<span class="jc-badge jc-badge--warning jc-badge--nodot">' . ($status === 'open' ? 'Member replied' : 'Needs reply') . '</span>';
            if ($status === 'replied')  return '<span class="jc-badge jc-badge--info jc-badge--nodot">Replied</span>';
            if ($status === 'resolved') return '<span class="jc-badge jc-badge--success jc-badge--nodot">Resolved</span>';
            return '<span class="jc-text-muted">—</span>';
        };
        ?>
        <div data-jc-part="fv-theme-filter"><?php if ($fvF['theme'] !== ''): ?>
        <div class="fv-active-filter"><span class="jc-chip" aria-pressed="true"><?= jcE(ucfirst(fiThemeLabel($fvF['theme']))) ?></span>
            <a class="jc-btn jc-btn--ghost jc-btn--sm" href="<?= jcE(jcUrl(['theme' => null, 'page' => null]) . '#fvFeedback') ?>" data-jc-nav>Clear theme</a></div>
        <?php endif; ?></div>
        <div class="jc-table-wrap">
            <table class="jc-table">
                <thead data-jc-part="fv-thead"><tr>
                    <?= jcSortTh('Date', 'date', $fp) ?>
                    <?= $fvTickets ? jcSortTh('Ref', 'ref', $fp) : jcSortTh('Member', 'member', $fp) ?>
                    <?php if ($fvShowTrainerCol): ?><th data-priority="low">Trainer</th><?php endif; ?>
                    <?= jcSortTh('Rating', 'rating', $fp) ?>
                    <th>Sentiment</th>
                    <th data-priority="low">Comment</th>
                    <?php if ($fvTickets): ?><th>Reply</th><?php endif; ?>
                    <th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody data-jc-part="fv-rows">
                <?php if (!$fvRows):
                    echo jcEmptyRow($fvCols, $fvFiltered ? 'No feedback found' : 'No feedback in this period',
                        $fvFiltered ? 'Try a different search or filter.' : 'Try a longer period.', 'fa-comment-dots',
                        $fvFiltered ? '<a class="jc-btn jc-btn--secondary jc-btn--sm" data-jc-nav href="' . jcE($fvFilterUrl([])) . '">Clear filters</a>' : '');
                else: foreach ($fvRows as $r):
                    $sent = $r['sentiment_label'] ?: null;
                    if ($fvTickets):   /* gym: anonymous, opens the reply window */
                        $rStatus = $r['reply_status'] ?? null; $rRef = gfRef((int)$r['id']);
                        // gfNeedsReplySql()'s rule: the member wrote last, or negative from the last 30 days and untouched
                        $rNeeds  = $rStatus === 'open' || ($rStatus === null && (int)$r['is_negative'] === 1 && substr((string)$r['submitted_at'], 0, 10) >= gfCutoff()); ?>
                    <tr data-fvt-row="<?= (int)$r['id'] ?>">
                        <td class="jc-nowrap"><?= jcE(jcDate($r['submitted_at'])) ?></td>
                        <td class="jc-nowrap"><span class="fvt-ref" title="<?= jcE(GF_ANON) ?>"><i class="fa-solid fa-user-secret" aria-hidden="true"></i><?= jcE($rRef) ?></span></td>
                        <td><?= jcStars((int)$r['rating']) ?></td>
                        <td><?= $sent ? jcStatusBadge($sent) : jcStatusBadge('Pending', 'Pending') ?></td>
                        <td data-priority="low"><span class="jc-clamp-2 fv-comment"><?= $r['feedback'] !== null && trim($r['feedback']) !== '' ? jcE($r['feedback']) : '<span class="jc-text-muted">No written comment</span>' ?></span></td>
                        <td class="jc-nowrap"><?= $fvReplyBadge($rStatus, $rNeeds) ?></td>
                        <td class="jc-col-actions"><?= jcIconBtn('fa-comments', 'Open ' . $rRef, 'data-fvt-open="' . (int)$r['id'] . '"') ?></td>
                    </tr>
                <?php continue; endif;
                    $payload = ['date' => jcDateTime($r['submitted_at']), 'member' => $r['member_name'], 'source' => $r['source'] === 'trainer' ? 'Trainer: ' . $r['trainer_name'] : 'Gym feedback',
                                'rating' => $r['rating'], 'sentiment' => $sent ?: 'Pending', 'emotion' => $r['emotion_label'] ? fiFriendlyEmotionLabel($r['emotion_label'], fiExtractThemeHits((string)$r['feedback']), $sent) : '',
                                'comment' => (string)$r['feedback'], 'negative' => (int)$r['is_negative'] === 1]; ?>
                    <tr>
                        <td class="jc-nowrap"><?= jcE(jcDate($r['submitted_at'])) ?></td>
                        <td><span class="jc-cell-name"><?= jcE($r['member_name']) ?></span></td>
                        <?php if ($fvShowTrainerCol): ?><td data-priority="low" class="jc-muted"><?= $r['source'] === 'trainer' ? jcE($r['trainer_name']) : 'Gym' ?></td><?php endif; ?>
                        <td><?= jcStars($r['rating'] === null ? null : (int)$r['rating']) ?></td>
                        <td><?= $sent ? jcStatusBadge($sent) : jcStatusBadge('Pending', 'Pending') ?></td>
                        <td data-priority="low"><span class="jc-clamp-2 fv-comment"><?= $r['feedback'] !== null && trim($r['feedback']) !== '' ? jcE($r['feedback']) : '<span class="jc-text-muted">No written comment</span>' ?></span></td>
                        <td class="jc-col-actions"><?= jcIconBtn('fa-eye', 'View feedback', "data-fv-open='" . htmlspecialchars(json_encode($payload), ENT_QUOTES, 'UTF-8') . "'") ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= jcPagination($fvTotal, $fp, 'data-jc-part="fv-footer"') ?>
    </section>

<?php if (!empty($FV['flagged'])) echo $FV['flagged']; ?>

    <div hidden data-jc-part="fv-data" data-json="<?= jcE(json_encode($fvChart)) ?>"></div>
</div>

<!-- Feedback detail (master template) -->
<div class="modal fade" id="fvFeedbackModal" tabindex="-1" aria-hidden="true" aria-labelledby="fvFeedbackTitle">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="fvFeedbackTitle">Feedback</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body" id="fvFeedbackBody"></div>
      <div class="jc-modal-footer"><button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button></div>
    </div>
  </div>
</div>

<?php if ($fvTickets): ?>
<!-- Gym feedback: one anonymous check-in + its conversation (includes/gym_feedback.php). data-jc-nodirty: the
     reply being written is kept as a draft, so closing never needs a "discard changes?" question. -->
<div class="modal fade fvt-modal" id="fvtModal" tabindex="-1" aria-hidden="true" aria-labelledby="fvtTitle" data-jc-nodirty
     data-csrf="<?= jcE(csrf_token()) ?>" data-email="<?= function_exists('isEmailEnabled') && isEmailEnabled() ? '1' : '0' ?>" data-max="<?= GF_STAFF_MAX ?>">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="fvtTitle">Gym feedback</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body fvt-body" data-fvt="body"></div>
      <div class="jc-modal-footer fvt-foot" data-fvt="foot" hidden></div>
    </div>
  </div>
</div>
<style>
/* Gym feedback replies — the table's reference + the reply window (scoped fvt-) */
.fvt-ref { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; font-variant-numeric: tabular-nums; color: var(--jc-text); }
.fvt-ref > i { font-size: 12px; color: var(--jc-faint); }
tr[data-fvt-row] { cursor: pointer; }
.fvt-head { display: flex; align-items: center; gap: 14px; margin-bottom: 20px; }
.fvt-avatar { flex: none; width: 44px; height: 44px; border-radius: 50%; display: grid; place-items: center; background: var(--jc-surface-2); color: var(--jc-muted); font-size: 18px; }
.fvt-who { flex: 1; min-width: 0; }
.fvt-name { font-size: var(--jc-fs-card); font-weight: 600; line-height: 1.35; color: var(--jc-text); }
.fvt-meta-line { font-size: var(--jc-fs-sm); color: var(--jc-muted); overflow-wrap: anywhere; }
.fvt-badges { display: flex; flex-wrap: wrap; gap: 6px; justify-content: flex-end; }
.fvt-sub { margin: 18px 0 10px 13px; font-size: var(--jc-fs-xs); font-weight: 600; color: var(--jc-muted); }
.fvt-cats { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 24px; padding-left: 13px; }
.fvt-cat { display: grid; grid-template-columns: minmax(0, 1fr) 88px 32px; align-items: center; gap: 10px; font-size: var(--jc-fs-sm); color: var(--jc-text); }
.fvt-meter { height: 6px; border-radius: 99px; background: var(--jc-surface-2); overflow: hidden; }
.fvt-meter > i { display: block; height: 100%; border-radius: inherit; background: var(--jc-warning); }
.fvt-meter.is-low > i { background: var(--jc-brand); }
.fvt-cat-val { text-align: right; color: var(--jc-muted); font-variant-numeric: tabular-nums; }
.fvt-thread { display: flex; flex-direction: column; gap: 12px; margin-left: 13px; padding: 16px; border-radius: var(--jc-radius); background: var(--jc-bg); }
.fvt-day { display: flex; align-items: center; gap: 12px; font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.fvt-day::before, .fvt-day::after { content: ''; flex: 1; height: 1px; background: var(--jc-border); }
.fvt-msg { display: flex; flex-direction: column; gap: 4px; max-width: min(520px, 85%); }
.fvt-msg--in { align-self: flex-start; }
.fvt-msg--out { align-self: flex-end; align-items: flex-end; }
.fvt-bubble { padding: 10px 14px; border: 1px solid transparent; border-radius: 14px; font-size: var(--jc-fs-body); line-height: 1.55; white-space: pre-wrap; overflow-wrap: anywhere; color: var(--jc-text); }
.fvt-msg--in .fvt-bubble { background: var(--jc-surface); border-color: var(--jc-border); border-top-left-radius: 4px; }
.fvt-msg--out .fvt-bubble { background: var(--jc-brand-soft); border-top-right-radius: 4px; }
.fvt-meta { font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.fvt-note { align-self: center; display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: var(--jc-radius-pill); background: var(--jc-surface-2); font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.fvt-note > i { color: var(--jc-success-text); }
.fvt-empty { margin: 0; text-align: center; font-size: var(--jc-fs-sm); color: var(--jc-muted); }
.jc-staff .jc-modal-footer.fvt-foot { display: block; }
.jc-staff .jc-modal-footer.fvt-foot[hidden] { display: none; }
.fvt-compose { display: flex; flex-direction: column; gap: 8px; width: 100%; }
.fvt-to { font-size: var(--jc-fs-sm); color: var(--jc-muted); }
.fvt-to > i { margin-right: 6px; color: var(--jc-faint); }
.fvt-to b { font-weight: 500; color: var(--jc-text); }
.fvt-compose textarea.jc-input { min-height: 76px; max-height: 200px; resize: none; line-height: 1.5; }
.fvt-compose-foot { display: flex; align-items: center; gap: 8px; min-width: 0; }
.fvt-sig { flex: 1; min-width: 0; font-size: var(--jc-fs-xs); color: var(--jc-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.fvt-sig > i { margin-right: 6px; color: var(--jc-faint); }
.fvt-count { flex: none; font-size: var(--jc-fs-xs); color: var(--jc-muted); font-variant-numeric: tabular-nums; }
.fvt-count.is-over { color: var(--jc-brand-text); font-weight: 600; }
.fvt-compose-foot .jc-btn { flex: none; }
@media (max-width: 575.98px) {
    .fvt-head { flex-wrap: wrap; }
    .fvt-badges { justify-content: flex-start; width: 100%; }
    .fvt-cats { grid-template-columns: minmax(0, 1fr); }
    .fvt-thread { margin-left: 0; padding: 12px; }
    .fvt-msg { max-width: 92%; }
    .fvt-compose-foot { flex-wrap: wrap; }
    .fvt-sig { flex-basis: 100%; }
    .fvt-compose-foot .jc-btn { flex: 1 1 0; }
}
</style>
<?php endif; ?>

<script>
(function () {
    var DATA = <?= json_encode($fvChart) ?>;
    var D = window.jcDetail;
    var fvRoot = document.getElementById('fvRoot'), liveRoot = fvRoot && fvRoot.closest('[data-jc-live]');
    // the chart data of what's on screen (a live swap brings new data in the fv-data part)
    function currentData() {
        var el = fvRoot && fvRoot.querySelector('[data-jc-part="fv-data"]');
        if (el) { try { return JSON.parse(el.getAttribute('data-json')); } catch (e) {} }
        return DATA;
    }
    // one delegated handler, bound once per page load of the shell
    if (!window._fvOpenBound) {
        window._fvOpenBound = true;
        document.addEventListener('click', function (e) {
            var b = e.target.closest && e.target.closest('[data-fv-open]'); if (!b) return;
            var f = JSON.parse(b.getAttribute('data-fv-open'));
            var parts = String(f.member || '').trim().split(/\s+/);
            document.getElementById('fvFeedbackBody').innerHTML =
                D.head({ initials: ((parts[0] || '').charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '')).toUpperCase(),
                         name: f.member, code: f.date, badges: (f.sentiment === 'Pending' ? jcStatusBadge('Pending') : jcStatusBadge(f.sentiment)) + (f.negative ? jcStatusBadge('Negative', 'Flagged negative') : '') }) +
                D.section('Feedback', 'fa-comment-dots', D.grid([
                    { label: 'Source', value: f.source },
                    { label: 'Rating', html: jcStarsHtml(f.rating) },
                    { label: 'Sentiment', value: f.sentiment },
                    { label: 'Detected emotion', value: f.emotion, empty: 'Not detected' },
                    { label: 'Comment', value: f.comment, full: true, wrap: true, empty: 'No written comment' }
                ]));
            bootstrap.Modal.getOrCreateInstance(document.getElementById('fvFeedbackModal')).show();
        });
    }
    // category averages on a 0–5 radar — the trainer dashboard's "Category Breakdown" chart
    function radar(id, cat, emptyText) {
        jcChart(id, { type: 'radar', labels: cat.labels, series: [{ label: 'Average', data: cat.data }], format: 'rating', emptyText: emptyText,
            options: { scales: { r: { min: 0, max: 5, ticks: { stepSize: 1 } } } } });
    }
    function ratingLine(labels, data, color) {
        jcChart('fvTrendChart', { type: 'line', labels: labels, series: [{ label: 'Average rating', data: data, color: color }],
            format: 'rating', emptyText: 'No ratings in this period',
            options: { spanGaps: true, scales: { y: { min: 1, max: 5, beginAtZero: false, ticks: { stepSize: 1, callback: function (v) { return v; } } } } } });
    }
    // stacked bars: only the top visible, non-zero segment of each stack gets rounded corners
    function stackTop(c) {
        var i = c.dataIndex, sets = c.chart.data.datasets, top = -1;
        for (var k = 0; k < sets.length; k++) if (c.chart.isDatasetVisible(k) && Number(sets[k].data[i]) > 0) top = k;
        return c.datasetIndex === top ? { topLeft: 6, topRight: 6 } : 0;
    }
    function draw() {
        if (typeof window.jcChart !== 'function') return;
        DATA = currentData();
        if (DATA.source) {
            jcChart('fvSentTimeChart', { type: 'bar', id: 'fvSentTimeChart', emptyText: DATA.sentEmpty,
                data: { labels: DATA.time.labels, datasets: [
                    { label: 'Positive', data: DATA.time.pos, jcColor: 'success', stack: 's', borderRadius: stackTop },
                    { label: 'Neutral',  data: DATA.time.neu, jcColor: 'faint',   stack: 's', borderRadius: stackTop },
                    { label: 'Negative', data: DATA.time.neg, jcColor: 'brand',   stack: 's', borderRadius: stackTop }
                ] },
                options: { scales: { x: { stacked: true }, y: { stacked: true, ticks: { precision: 0 } } } } });
            radar('fvCatChart', DATA.cat, 'No category ratings in this period');
            ratingLine(DATA.time.labels, DATA.time.avg, 'warning');
            return;
        }
        ratingLine(DATA.trend.labels, DATA.trend.avg);
        jcChart('fvDistChart', { type: 'hbar', labels: DATA.dist.labels, series: [{ label: 'Responses', data: DATA.dist.data, color: 'warning' }], emptyText: 'No ratings in this period' });
        radar('fvGymCatChart', DATA.gymCat, 'No gym category ratings in this period');
        radar('fvTrCatChart', DATA.trCat, 'No trainer category ratings in this period');
    }
    if (typeof Chart === 'undefined') {
        var s = document.createElement('script');
        s.src = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js';
        s.onload = draw; document.head.appendChild(s);
    } else draw();
    if (liveRoot) {
        // live page: redraw after each swap; a tile / theme chip (links ending in #fvFeedback) brings the table into view
        liveRoot.addEventListener('jc:live', function (e) {
            if (!fvRoot.isConnected) return;   // this view was swapped out (e.g. another tab)
            draw();
            if (e.detail && /#fvFeedback$/.test(e.detail.url || '')) { var el = document.getElementById('fvFeedback'); if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
        });
    }
    // opened already filtered (a dashboard tile's deep link): start at the feedback table
    if (<?= json_encode($fvScroll) ?>) {
        setTimeout(function () { var el = document.getElementById('fvFeedback'); if (el) el.scrollIntoView({ block: 'start' }); }, 50);
    }
})();
</script>
<?php if ($fvTickets): ?>
<script>
// Gym feedback replies — the reply window (#fvtModal). Data and actions: gym_feedback_api.php next to
// this page (includes/gym_feedback_api.php). The member stays anonymous: nothing here names them.
(function () {
    'use strict';
    var fvRoot = document.getElementById('fvRoot');
    // this visit's window: until jc-ui.js moves it to <body>, a hidden copy from an earlier visit may still be there
    var M = (fvRoot && fvRoot.parentNode && fvRoot.parentNode.querySelector('#fvtModal')) || document.getElementById('fvtModal');
    if (!M || M._fvtInit) return;
    M._fvtInit = true;
    var API = 'gym_feedback_api.php', OPEN = <?= (int)$fvOpenTicket ?>;
    var MAX = parseInt(M.getAttribute('data-max'), 10) || 2000, EMAIL = M.getAttribute('data-email') === '1';
    var esc = window.jcEsc, D = window.jcDetail;
    var body = M.querySelector('[data-fvt="body"]'), foot = M.querySelector('[data-fvt="foot"]'), title = M.querySelector('#fvtTitle');
    var S = { item: null, sender: '', busy: false, seq: 0 };

    function parse(r) { return r.json().catch(function () { return { success: false, message: 'Unexpected answer from the server. Please reload the page.' }; }); }
    function getThread(id) {
        return fetch(API + '?action=thread&id=' + encodeURIComponent(id), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(parse);
    }
    function post(fields) {
        var fd = new FormData();
        fd.append('csrf_token', M.getAttribute('data-csrf') || '');
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        return fetch(API, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(parse);
    }
    // the reply being written, kept per check-in until it is sent
    function draft(id, v) {
        var k = 'jc-fvt-draft-' + id;
        try {
            if (v === undefined) return localStorage.getItem(k) || '';
            if (v) localStorage.setItem(k, v); else localStorage.removeItem(k);
        } catch (e) {}
        return '';
    }
    function badge(cls, text) { return '<span class="jc-badge jc-badge--' + cls + ' jc-badge--nodot">' + esc(text) + '</span>'; }
    function statusBadge(it) {
        if (it.needs) return badge('warning', it.status === 'open' ? 'Member replied' : 'Needs reply');
        if (it.status === 'replied') return badge('info', 'Replied');
        if (it.status === 'resolved') return badge('success', 'Resolved');
        return '';
    }
    function headHtml(it) {
        var meta = ['#' + it.ref, it.week, 'sent ' + it.submitted].concat(it.branch ? [it.branch] : []);
        return '<div class="fvt-head"><span class="fvt-avatar" aria-hidden="true"><i class="fa-solid fa-user-secret"></i></span>' +
            '<div class="fvt-who"><div class="fvt-name">' + esc(it.who) + '</div><div class="fvt-meta-line">' + esc(meta.join(' · ')) + '</div></div>' +
            '<div class="fvt-badges">' + (it.sentiment === 'Pending' ? jcStatusBadge('Pending') : jcStatusBadge(it.sentiment)) + statusBadge(it) + '</div></div>';
    }
    function feedbackHtml(it) {
        var cats = it.categories.map(function (c) {
            return '<div class="fvt-cat"><span>' + esc(c.label) + '</span>' +
                   '<span class="fvt-meter' + (c.value <= 2 ? ' is-low' : '') + '" aria-hidden="true"><i style="width:' + (c.value * 20) + '%"></i></span>' +
                   '<span class="fvt-cat-val">' + c.value + '/5</span></div>';
        }).join('');
        return D.section('Feedback', 'fa-comment-dots', D.grid([
                { label: 'Overall rating', html: jcStarsHtml(it.rating) },
                { label: 'Detected emotion', value: it.emotion, empty: 'Not detected' },
                { label: 'Comment', value: it.comment, full: true, wrap: true, empty: 'No written comment' },
                { label: 'Suggestions', value: it.suggestions, full: true, wrap: true, empty: 'None' }
            ]) + (cats ? '<h4 class="fvt-sub">Category ratings</h4><div class="fvt-cats">' + cats + '</div>' : ''));
    }
    function threadHtml(it) {
        var html = '', last = '';
        it.messages.forEach(function (m) {
            if (m.date !== last) { html += '<div class="fvt-day">' + esc(m.date) + '</div>'; last = m.date; }
            var out = m.author === 'staff';
            html += '<div class="fvt-msg fvt-msg--' + (out ? 'out' : 'in') + '"><div class="fvt-bubble">' + esc(m.body) + '</div>' +
                '<div class="fvt-meta"' + (out && m.label ? ' title="' + esc('The member sees: ' + m.label) + '"' : '') + '>' +
                esc(out ? m.who + (m.time ? ' · ' + m.time : '') : 'Member') + '</div></div>';
        });
        if (it.seen) html += '<div class="fvt-note"><i class="fa-solid fa-check-double" aria-hidden="true"></i>Seen by the member · ' + esc(it.seen) + '</div>';
        if (it.resolved) html += '<div class="fvt-note"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Resolved by ' + esc(it.resolved.by) + (it.resolved.date ? ' · ' + esc(it.resolved.date) : '') + '</div>';
        return html || '<p class="fvt-empty">No replies yet.</p>';
    }
    function composeHtml(it) {
        var act = it.status === 'resolved'
            ? '<button type="button" class="jc-btn jc-btn--secondary" data-fvt-act="reopen"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Reopen</button>'
            : '<button type="button" class="jc-btn jc-btn--secondary" data-fvt-act="resolve"><i class="fa-solid fa-check" aria-hidden="true"></i>Mark resolved</button>';
        return '<div class="fvt-compose">' +
            '<div class="fvt-to"><i class="fa-solid fa-user-secret" aria-hidden="true"></i>To <b>' + esc(it.who) + '</b> · in the app' + (EMAIL ? ' and by email' : '') + '</div>' +
            '<textarea class="jc-input" data-fvt="text" rows="3" maxlength="' + MAX + '" placeholder="Write a reply…" aria-label="Your reply"></textarea>' +
            '<div class="fvt-compose-foot"><span class="fvt-sig" title="What the member sees as the sender"><i class="fa-solid fa-signature" aria-hidden="true"></i>' + esc(S.sender) + '</span>' +
            '<span class="fvt-count" data-fvt="count"></span>' + act +
            '<button type="button" class="jc-btn jc-btn--primary" data-fvt-act="send"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Send reply</button></div></div>';
    }
    function textArea() { return foot.querySelector('[data-fvt="text"]'); }
    function autosize(ta) { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight + 2, 200) + 'px'; }
    function count() {
        var ta = textArea(), out = foot.querySelector('[data-fvt="count"]'), btn = foot.querySelector('[data-fvt-act="send"]');
        if (!ta || !out) return;
        var n = ta.value.trim().length;
        out.textContent = n > MAX - 300 ? n.toLocaleString('en-US') + ' / ' + MAX.toLocaleString('en-US') : '';
        out.classList.toggle('is-over', n > MAX);
        if (btn && !S.busy) btn.disabled = n > MAX;
    }
    function render(it, keepText) {
        var ta = textArea(), text = keepText && ta ? ta.value : draft(it.id);
        S.item = it;
        title.textContent = 'Gym feedback · ' + it.ref;
        body.innerHTML = headHtml(it) + feedbackHtml(it) + D.section('Conversation', 'fa-comments', '<div class="fvt-thread">' + threadHtml(it) + '</div>');
        foot.innerHTML = composeHtml(it);
        foot.hidden = false;
        ta = textArea(); ta.value = text; autosize(ta); count();
    }
    // the shell's sidebar badge (BA) and bell follow what was answered here
    function sync(res) {
        if (res.bell && typeof window.baBellSync === 'function') window.baBellSync(res.bell);
        if (typeof res.needs_count !== 'number') return;
        var nav = document.getElementById('nav-gym-sentiment'); if (!nav) return;
        var b = nav.querySelector('.sb-badge');
        if (res.needs_count > 0) {
            if (!b) { b = document.createElement('span'); b.className = 'jc-sb-badge sb-badge'; nav.appendChild(b); }
            b.textContent = res.needs_count;
        } else if (b) b.remove();
    }
    // the table's Reply column, in place (live page: keeps its filters, page and scroll)
    function refreshTable() {
        var live = fvRoot && fvRoot.isConnected && fvRoot.closest('[data-jc-live]');
        if (live && window.jcLiveRefresh) window.jcLiveRefresh(live);
    }
    function open(id) {
        id = parseInt(id, 10); if (!id) return;
        var seq = ++S.seq;
        S.item = null; S.busy = false;
        title.textContent = 'Gym feedback';
        body.innerHTML = D.loading('Loading feedback…');
        foot.hidden = true; foot.innerHTML = '';
        bootstrap.Modal.getOrCreateInstance(M).show();
        getThread(id).then(function (res) {
            if (seq !== S.seq) return;
            if (!res.success) { body.innerHTML = D.error(res.message || 'Could not load this feedback.'); return; }
            S.sender = res.sender || '';
            render(res.item, false);
            // a conversation opens at its latest message, next to the reply box (the check-in is above it)
            if (res.item.messages.length) body.scrollTop = body.scrollHeight;
            sync(res);
        }).catch(function () { if (seq === S.seq) body.innerHTML = D.error('Network error. Please try again.'); });
    }
    function settle(btn) { S.busy = false; jcBtnLoading(btn, false); var ta = textArea(); if (ta) ta.readOnly = false; count(); }
    function gone(res) {
        bootstrap.Modal.getOrCreateInstance(M).hide();
        jcToast(res.message || 'This feedback is no longer available.', 'warning');
        refreshTable();
    }
    function send(btn) {
        var it = S.item, ta = textArea();
        if (!it || !ta || S.busy) return;
        var text = ta.value.trim(), id = it.id;
        if (!text) { jcToast('Write your reply first.', 'warning'); ta.focus(); return; }
        if (text.length > MAX) return;
        S.busy = true; ta.readOnly = true; jcBtnLoading(btn, true);
        post({ action: 'reply', id: id, message: text }).then(function (res) {
            settle(btn);
            if (res.gone) { gone(res); return; }
            if (!res.success) {
                if (res.item && S.item && S.item.id === id) render(res.item, true);
                jcToast(res.message || 'The reply could not be sent.', 'error');
                return;
            }
            draft(id, '');
            if (S.item && S.item.id === id) { render(res.item, false); body.scrollTop = body.scrollHeight; }
            sync(res); refreshTable();
            jcToast(res.message || 'Reply sent.', 'success');
        }).catch(function () {
            settle(btn);
            jcToast('No answer from the server — the reply may not have gone out. Open this feedback again to check before sending it again.', 'error');
        });
    }
    function setStatus(action, btn) {
        var it = S.item; if (!it || S.busy) return;
        var id = it.id;
        S.busy = true; jcBtnLoading(btn, true);
        post({ action: action, id: id }).then(function (res) {
            settle(btn);
            if (res.gone) { gone(res); return; }
            if (!res.success) { jcToast(res.message || 'Could not update this feedback.', 'error'); return; }
            if (S.item && S.item.id === id) render(res.item, true);
            sync(res); refreshTable();
            jcToast(res.message || 'Updated.', 'success');
        }).catch(function () { settle(btn); jcToast('Network error. Please try again.', 'error'); });
    }

    M.addEventListener('click', function (e) {
        var b = e.target.closest('[data-fvt-act]'); if (!b || !M.contains(b)) return;
        var act = b.getAttribute('data-fvt-act');
        if (act === 'send') send(b);
        else if (act === 'resolve' || act === 'reopen') setStatus(act, b);
    });
    M.addEventListener('input', function (e) {
        if (!e.target.getAttribute || e.target.getAttribute('data-fvt') !== 'text') return;
        if (S.item) draft(S.item.id, e.target.value);
        autosize(e.target); count();
    });
    M.addEventListener('keydown', function (e) {   // Ctrl / Cmd + Enter sends
        if (e.key !== 'Enter' || !(e.ctrlKey || e.metaKey) || !e.target.getAttribute || e.target.getAttribute('data-fvt') !== 'text') return;
        e.preventDefault();
        var b = foot.querySelector('[data-fvt-act="send"]'); if (b && !b.disabled) send(b);
    });

    // A row (or its button) opens its conversation. Bound once per shell; it calls this visit's window.
    window.fvtOpen = open;
    if (!window._fvtBound) {
        window._fvtBound = true;
        document.addEventListener('click', function (e) {
            if (!e.target.closest) return;
            var b = e.target.closest('[data-fvt-open]'), id;
            if (b) id = b.getAttribute('data-fvt-open');
            else {
                var row = e.target.closest('tr[data-fvt-row]');
                if (!row || e.target.closest('a, button, input, select, textarea, label')) return;
                id = row.getAttribute('data-fvt-row');
            }
            e.preventDefault();
            if (typeof window.fvtOpen === 'function') window.fvtOpen(id);
        });
    }
    // opened from a notification (?ticket=…)
    if (OPEN) setTimeout(function () { open(OPEN); }, 80);
})();
</script>
<?php endif; ?>
