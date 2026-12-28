<?php
// ============================================================
// JC Fitness — shared ANALYTICS queries (trends over months)
// Used by includes/analytics_view.php (PM analytics.php; BA later).
// Built on includes/report_functions.php so every number uses the same
// definitions and branch axes as Reports:
//   Revenue   = Completed payments incl. venue rentals (payment's branch: jcPayBranchCol)
//   Active    = rptActiveAtSql() at a date (member's branch)
//   Check-in  = unique member-day with a Granted Entry (gate's branch)
//   Sessions  = trainer's branch; rates over RESOLVED sessions
//   Range end = capped at today
//
// Data functions take ($date_from, $date_to, $branch_id = null) like rpt*.
// Monthly series are keyed 'Y-m' and cover every month of the range
// (the first/last month may be partial — clipped to the range).
// ============================================================

require_once __DIR__ . '/report_functions.php';

if (!function_exists('anResolveRange')) {

// ── Filters ──────────────────────────────────────────────────────────────────

function anRangeOptions(): array {
    return [
        'last_3'    => 'Last 3 Months',
        'last_6'    => 'Last 6 Months',
        'last_12'   => 'Last 12 Months',
        'this_year' => 'This Year',
        'custom'    => 'Custom',
    ];
}

function anCompareOptions(): array {
    return [
        'previous'  => 'Previous period',
        'last_year' => 'Same period last year',
        'none'      => 'None',
    ];
}

/** 'Y-m-d' shifted by whole months, day clamped to the target month's length. */
function anShiftMonths(string $ymd, int $months): string {
    $d = new DateTimeImmutable($ymd);
    $first = $d->modify('first day of this month')->modify(($months >= 0 ? '+' : '') . $months . ' months');
    $day = min((int)$d->format('j'), (int)$first->format('t'));
    return $first->setDate((int)$first->format('Y'), (int)$first->format('n'), $day)->format('Y-m-d');
}

/**
 * Resolves the Range filter. Last N Months = the 1st of the month N-1 months
 * ago through today; This Year = Jan 1 – today; Custom = from/to (an end after
 * today is capped at today; invalid → Last 6 Months with 'invalid' => true).
 */
function anResolveRange(?string $key, ?string $from = null, ?string $to = null): array {
    $key = array_key_exists((string)$key, anRangeOptions()) ? $key : 'last_6';
    $today = date('Y-m-d');
    $invalid = false;
    if ($key === 'custom') {
        $f = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$from);
        $t = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$to);
        if ($f && $t && $f->format('Y-m-d') === $from && $t->format('Y-m-d') === $to) {
            if ($f > $t) { [$f, $t] = [$t, $f]; }
            $fromStr = $f->format('Y-m-d');
            $toStr   = min($t->format('Y-m-d'), $today);
            if ($fromStr > $toStr) $fromStr = $toStr;
        } else {
            $invalid = true;
            $key = 'last_6';
        }
    }
    if ($key !== 'custom') {
        $n = ['last_3' => 3, 'last_6' => 6, 'last_12' => 12][$key] ?? null;
        $fromStr = $n ? date('Y-m-01', strtotime('first day of -' . ($n - 1) . ' months')) : date('Y-01-01');
        $toStr   = $today;
    }
    return [
        'key'     => $key,
        'from'    => $fromStr,
        'to'      => $toStr,
        'label'   => rptDateRangeLabel($fromStr, $toStr),
        'invalid' => $invalid,
    ];
}

/**
 * Comparison window for a resolved range, or null for 'none'.
 * previous  — presets: shifted back by the range's month count (so partial
 *             months line up: Apr 1–Sep 27 → Oct 1–Mar 27); custom: the
 *             equal-length window immediately before (rptPreviousPeriod).
 * last_year — both ends minus 12 months.
 */
function anResolveCompare(array $range, ?string $mode): ?array {
    $mode = array_key_exists((string)$mode, anCompareOptions()) ? $mode : 'previous';
    if ($mode === 'none') return null;
    if ($mode === 'last_year') {
        $f = anShiftMonths($range['from'], -12); $t = anShiftMonths($range['to'], -12);
    } elseif ($range['key'] === 'custom') {
        [$f, $t] = rptPreviousPeriod($range['from'], $range['to']);
    } else {
        $n = count(anMonths($range['from'], $range['to']));
        $f = anShiftMonths($range['from'], -$n); $t = anShiftMonths($range['to'], -$n);
    }
    return ['mode' => $mode, 'from' => $f, 'to' => $t, 'label' => rptDateRangeLabel($f, $t)];
}

/** Months touched by [from, to]: [['ym'=>'2026-04','label'=>'Apr 2026','from'=>..,'to'=>..], ...] (clipped to the range). */
function anMonths(string $date_from, string $date_to): array {
    $out = [];
    $m = new DateTimeImmutable(substr($date_from, 0, 7) . '-01');
    $end = substr($date_to, 0, 7);
    while ($m->format('Y-m') <= $end) {
        $out[] = [
            'ym'    => $m->format('Y-m'),
            'label' => $m->format('M Y'),
            'from'  => max($m->format('Y-m-d'), $date_from),
            'to'    => min($m->format('Y-m-t'), $date_to),
        ];
        $m = $m->modify('+1 month');
    }
    return $out;
}

/** [ym => 0] for every month of the range — the zero-filled base for every series. */
function anZeroMonths(string $date_from, string $date_to): array {
    return array_fill_keys(array_column(anMonths($date_from, $date_to), 'ym'), 0);
}

// ── Revenue ──────────────────────────────────────────────────────────────────

/** Completed revenue per month, zero-filled: [ym => total]. Same filter as rptRevenueSummary. */
function anRevenueByMonth(string $date_from, string $date_to, ?int $branch_id = null): array {
    $out = anZeroMonths($date_from, $date_to);
    $rows = rptRun("
        SELECT DATE_FORMAT(p.payment_date, '%Y-%m') AS ym, COALESCE(SUM(p.amount), 0) AS total
        FROM " . jcPayFromSql() . "
        WHERE p.payment_status = 'Completed'
          AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()) . "
        GROUP BY ym",
        $date_from, $date_to, $branch_id);
    foreach ($rows as $r) { $out[$r['ym']] = (float)$r['total']; }
    return $out;
}

/**
 * Completed revenue by plan per month — rolled up from the shared
 * rptRevenueByPlan(..., $byDay = true), so plan totals always match Reports
 * (the one-time sign-up fees are their own "One-time sign-up fees" series).
 * Returns ['series' => [plan_name, ...] (largest first), 'data' => [plan_name => [ym => total]]].
 */
function anRevenueByPlanMonthly(string $date_from, string $date_to, ?int $branch_id = null): array {
    $zero = anZeroMonths($date_from, $date_to);
    $data = []; $totals = [];
    foreach (rptRevenueByPlan($date_from, $date_to, $branch_id, true) as $r) {
        $name = $r['plan_name'];
        if (!isset($data[$name])) { $data[$name] = $zero; $totals[$name] = 0; }
        $ym = substr($r['date'], 0, 7);
        $data[$name][$ym] += (float)$r['total'];
        $totals[$name]    += (float)$r['total'];
    }
    arsort($totals);
    return ['series' => array_keys($totals), 'data' => $data];
}

/**
 * Completed revenue per special offer per month — only plans ticked "Special offer" in
 * Settings › Payment plans (payment_configurations.is_promo = 1), the same set Reports
 * › Special offers lists. Same shape as anRevenueByPlanMonthly, plus
 * 'sold' [name => completed payments], 'revenue' (all offers) and 'ticked' (offers set up at all).
 */
function anSpecialOffersMonthly(string $date_from, string $date_to, ?int $branch_id = null): array {
    $zero = anZeroMonths($date_from, $date_to);
    $rows = rptRun("
        SELECT DATE_FORMAT(p.payment_date, '%Y-%m') AS ym, o.name, COUNT(*) AS sold,
               COALESCE(SUM(p.amount - " . rptPayColSql('fee_amount') . "), 0) AS total   -- the offer itself, not the one-time fees
        FROM " . jcPayFromSql() . "
        JOIN (SELECT linked_plan_id AS plan_id, MIN(name) AS name FROM payment_configurations
              WHERE is_promo = 1 AND linked_plan_id IS NOT NULL GROUP BY linked_plan_id) o ON o.plan_id = p.plan_id
        WHERE p.payment_status = 'Completed'
          AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()) . "
        GROUP BY ym, o.plan_id, o.name",
        $date_from, $date_to, $branch_id);
    $data = []; $totals = []; $sold = [];
    foreach ($rows as $r) {
        $name = $r['name'];
        if (!isset($data[$name])) { $data[$name] = $zero; $totals[$name] = 0; $sold[$name] = 0; }
        $data[$name][$r['ym']] += (float)$r['total'];
        $totals[$name]         += (float)$r['total'];
        $sold[$name]           += (int)$r['sold'];
    }
    arsort($totals);
    $ticked = (int)(Database::getInstance()->query("SELECT COUNT(*) AS n FROM payment_configurations WHERE is_promo = 1")->single()['n'] ?? 0);
    return ['series' => array_keys($totals), 'data' => $data, 'sold' => $sold, 'revenue' => array_sum($totals), 'ticked' => $ticked];
}

/** Completed revenue by payment method per month. Same shape as anRevenueByPlanMonthly. */
function anRevenueByMethodMonthly(string $date_from, string $date_to, ?int $branch_id = null): array {
    $zero = anZeroMonths($date_from, $date_to);
    $rows = rptRun("
        SELECT DATE_FORMAT(p.payment_date, '%Y-%m') AS ym, p.payment_method AS method, COALESCE(SUM(p.amount), 0) AS total
        FROM " . jcPayFromSql() . "
        WHERE p.payment_status = 'Completed'
          AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()) . "
        GROUP BY ym, p.payment_method",
        $date_from, $date_to, $branch_id);
    $data = []; $totals = [];
    foreach ($rows as $r) {
        $name = $r['method'] ?: 'Unknown';
        if (!isset($data[$name])) { $data[$name] = $zero; $totals[$name] = 0; }
        $data[$name][$r['ym']] += (float)$r['total'];
        $totals[$name]         += (float)$r['total'];
    }
    arsort($totals);
    return ['series' => array_keys($totals), 'data' => $data];
}

/**
 * Next-month revenue estimate: least-squares linear trend over the last 6
 * FULL calendar months (the current, partial month is excluded), for the
 * selected branch, independent of the Range filter. Extended to next month.
 */
function anRevenueEstimate(?int $branch_id = null): array {
    $from = date('Y-m-01', strtotime('first day of -6 months'));
    $to   = date('Y-m-t',  strtotime('last day of last month'));
    $series = anRevenueByMonth($from, $to, $branch_id);
    $ys = array_values($series);
    $n = count($ys);
    $xs = range(1, $n);
    $sx = array_sum($xs); $sy = array_sum($ys);
    $sxy = 0; $sxx = 0;
    foreach ($xs as $i => $x) { $sxy += $x * $ys[$i]; $sxx += $x * $x; }
    $den = $n * $sxx - $sx * $sx;
    $slope = $den != 0 ? ($n * $sxy - $sx * $sy) / $den : 0;
    $intercept = ($sy - $slope * $sx) / $n;
    // x = n is last month; this month is n+1; next month is n+2
    $estimate = max(0, $intercept + $slope * ($n + 2));
    return [
        'estimate'     => $estimate,
        'slope'        => $slope,
        'months'       => $series,
        'basis_label'  => rptDateRangeLabel($from, $to),
        'target_label' => date('F Y', strtotime('first day of +1 month')),
    ];
}

// ── Members ──────────────────────────────────────────────────────────────────

/** Members active at $date (rptActiveAtSql), member's branch. */
function anActiveAt(string $date, ?int $branch_id = null): int {
    $row = rptRun("
        SELECT COUNT(*) AS c
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        WHERE " . rptActiveAtSql(':dt') . rptBranchSql($branch_id, 'u.branch_id'),
        $date, $date, $branch_id, [], 'one');
    return (int)$row['c'];
}

/** Active members at each month's end (clipped to the range end): [ym => count]. */
function anActiveByMonthEnd(string $date_from, string $date_to, ?int $branch_id = null): array {
    $out = [];
    foreach (anMonths($date_from, $date_to) as $m) { $out[$m['ym']] = anActiveAt($m['to'], $branch_id); }
    return $out;
}

/**
 * New vs expired members per month — the same definitions as Reports'
 * Membership summary (new = joined, not Pending; expired = end date in the
 * month, not Pending/Terminated). Returns [ym => ['new'=>, 'expired'=>, 'net'=>]].
 */
function anNetGrowthByMonth(string $date_from, string $date_to, ?int $branch_id = null): array {
    $bsql = rptBranchSql($branch_id, 'u.branch_id');
    $new = rptRun("
        SELECT DATE_FORMAT(m.created_at, '%Y-%m') AS ym, COUNT(*) AS n
        FROM members m JOIN users u ON m.user_id = u.user_id
        WHERE DATE(m.created_at) BETWEEN :df AND :dt AND m.membership_status <> 'Pending'{$bsql}
        GROUP BY ym", $date_from, $date_to, $branch_id);
    $exp = rptRun("
        SELECT DATE_FORMAT(m.membership_end_date, '%Y-%m') AS ym, COUNT(*) AS n
        FROM members m JOIN users u ON m.user_id = u.user_id
        WHERE m.membership_end_date BETWEEN :df AND :dt AND m.membership_status NOT IN ('Pending','Terminated'){$bsql}
        GROUP BY ym", $date_from, $date_to, $branch_id);
    $out = [];
    foreach (anZeroMonths($date_from, $date_to) as $ym => $_) { $out[$ym] = ['new' => 0, 'expired' => 0, 'net' => 0]; }
    foreach ($new as $r) { $out[$r['ym']]['new'] = (int)$r['n']; }
    foreach ($exp as $r) { $out[$r['ym']]['expired'] = (int)$r['n']; }
    foreach ($out as $ym => $v) { $out[$ym]['net'] = $v['new'] - $v['expired']; }
    return $out;
}

/**
 * New members per month by registration channel (members.registered_from: online /
 * walk-in / ambassador). Not the "How did you find us?" answer — that is
 * rptAcquisition() (Reports › Acquisition). Same shape as anRevenueByPlanMonthly.
 */
function anAcquisitionByMonth(string $date_from, string $date_to, ?int $branch_id = null): array {
    $zero = anZeroMonths($date_from, $date_to);
    $rows = rptRun("
        SELECT DATE_FORMAT(m.created_at, '%Y-%m') AS ym, m.registered_from AS ch, COUNT(*) AS n
        FROM members m JOIN users u ON m.user_id = u.user_id
        WHERE DATE(m.created_at) BETWEEN :df AND :dt AND m.membership_status <> 'Pending'" . rptBranchSql($branch_id, 'u.branch_id') . "
        GROUP BY ym, m.registered_from", $date_from, $date_to, $branch_id);
    $labels = ['online' => 'Online', 'walk-in' => 'Walk-in', 'ambassador' => 'Club Admin'];
    $data = []; $totals = [];
    foreach ($rows as $r) {
        $name = $labels[$r['ch']] ?? ($r['ch'] ? ucfirst($r['ch']) : 'Unknown');
        if (!isset($data[$name])) { $data[$name] = $zero; $totals[$name] = 0; }
        $data[$name][$r['ym']] += (int)$r['n'];
        $totals[$name]         += (int)$r['n'];
    }
    arsort($totals);
    return ['series' => array_keys($totals), 'data' => $data];
}

// ── KPI strip ────────────────────────────────────────────────────────────────

/**
 * Headline KPIs for a window:
 *   revenue          Completed payments (rptRevenueSummary)
 *   active           active at the window end (rptActiveAtSql)
 *   net_growth       new − expired (rptMembershipSummary definitions)
 *   visits_per_week  check-ins ÷ active at end ÷ weeks in the window
 *   completion_rate  Completed ÷ resolved sessions, % (rptSessionSummary)
 */
function anKpis(string $date_from, string $date_to, ?int $branch_id = null): array {
    $mem = rptMembershipSummary($date_from, $date_to, $branch_id);
    $chk = rptRun("SELECT COUNT(*) AS c FROM " . rptCheckinDaysSql($branch_id) . " c", $date_from, $date_to, $branch_id, [], 'one');
    $weeks = ((strtotime($date_to) - strtotime($date_from)) / 86400 + 1) / 7;
    $active = (int)$mem['active_at_end'];
    return [
        'revenue'         => rptRevenueSummary($date_from, $date_to, $branch_id)['total_collected'],
        'active'          => $active,
        'new'             => (int)$mem['new_members'],
        'expired'         => (int)$mem['expired'],
        'net_growth'      => (int)$mem['new_members'] - (int)$mem['expired'],
        'checkins'        => (int)$chk['c'],
        'visits_per_week' => ($active > 0 && $weeks > 0) ? (int)$chk['c'] / $active / $weeks : null,
        'completion_rate' => rptSessionSummary($date_from, $date_to, $branch_id)['completion_rate'],
    ];
}

// ── Attendance ───────────────────────────────────────────────────────────────

/**
 * Check-ins (unique member-days with a Granted entry, gate's branch) by
 * weekday × hour of first entry. Hours span rptCheckinHourRange() (widened to
 * any data outside it). grid[hour][0..6 = Mon..Sun] => count.
 */
function anCheckinHeatmap(string $date_from, string $date_to, ?int $branch_id = null): array {
    $rows = rptRun("SELECT WEEKDAY(c.d) AS wd, HOUR(c.first_in) AS h, COUNT(*) AS n
                    FROM " . rptCheckinDaysSql($branch_id) . " c GROUP BY wd, h",
        $date_from, $date_to, $branch_id);
    [$lo, $hi] = rptCheckinHourRange();
    foreach ($rows as $r) { $lo = min($lo, (int)$r['h']); $hi = max($hi, (int)$r['h']); }
    $grid = [];
    for ($h = $lo; $h <= $hi; $h++) { $grid[$h] = array_fill(0, 7, 0); }
    $total = 0; $max = 0;
    foreach ($rows as $r) {
        $grid[(int)$r['h']][(int)$r['wd']] = (int)$r['n'];
        $total += (int)$r['n']; $max = max($max, (int)$r['n']);
    }
    return ['days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], 'grid' => $grid, 'total' => $total, 'max' => $max];
}

/**
 * Engagement: members active at the range end (rptActiveAtSql, member's
 * branch) and how many days each visited in the range (Granted entry at ANY
 * gate — same reading as Reports' "Active members with no visits").
 */
function anEngagement(string $date_from, string $date_to, ?int $branch_id = null): array {
    $rows = rptRun("
        SELECT m.member_id,
               (SELECT COUNT(DISTINCT DATE(a.access_time)) FROM attendance_logs a
                 WHERE a.member_id = m.member_id AND a.access_type = 'Entry' AND a.status = 'Granted'
                   AND a.access_time >= :df AND a.access_time < :dtx) AS visits
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        WHERE " . rptActiveAtSql(':dt') . rptBranchSql($branch_id, 'u.branch_id'),
        $date_from, $date_to, $branch_id);
    $buckets = ['0' => 0, '1–2' => 0, '3–5' => 0, '6–10' => 0, '11+' => 0];
    $visits = 0;
    foreach ($rows as $r) {
        $v = (int)$r['visits']; $visits += $v;
        $k = $v === 0 ? '0' : ($v <= 2 ? '1–2' : ($v <= 5 ? '3–5' : ($v <= 10 ? '6–10' : '11+')));
        $buckets[$k]++;
    }
    $active = count($rows);
    $weeks = ((strtotime($date_to) - strtotime($date_from)) / 86400 + 1) / 7;
    return [
        'active'          => $active,
        'visits'          => $visits,
        'avg'             => $active ? $visits / $active : null,
        'avg_per_week'    => ($active && $weeks > 0) ? $visits / $active / $weeks : null,
        'zero'            => $buckets['0'],
        'zero_pct'        => $active ? 100 * $buckets['0'] / $active : null,
        'buckets'         => $buckets,
    ];
}

// ── Trainers ─────────────────────────────────────────────────────────────────

/**
 * Per trainer (trainer's branch): Reports' rptTrainerTable() row (assigned
 * members active at range end, sessions in the range by outcome, avg rating)
 * + negative feedback in the range — same population as the Reports
 * Feedback list (not hidden; rating <= 2 OR sentiment Negative; same joins).
 */
function anTrainerRows(string $date_from, string $date_to, ?int $branch_id = null): array {
    $neg = rptRun("
        SELECT sr.trainer_id, COUNT(*) AS n
        FROM session_ratings sr
        JOIN trainers t ON sr.trainer_id = t.trainer_id
        JOIN users tu   ON t.user_id     = tu.user_id
        JOIN members m  ON sr.member_id  = m.member_id
        JOIN users mu   ON m.user_id     = mu.user_id
        WHERE sr.is_hidden = 0 AND sr.rated_at >= :df AND sr.rated_at < :dtx
          AND (sr.rating <= 2 OR sr.sentiment_label = 'Negative')" . rptBranchSql($branch_id, 't.branch_id') . "
        GROUP BY sr.trainer_id",
        $date_from, $date_to, $branch_id);
    $negMap = array_column($neg, 'n', 'trainer_id');
    $rows = rptTrainerTable($date_from, $date_to, $branch_id);
    foreach ($rows as &$r) {
        $r['negative'] = (int)($negMap[$r['trainer_id']] ?? 0);
        $resolved = (int)$r['completed'] + (int)$r['no_show'] + (int)$r['cancelled'];
        $r['completion_rate'] = $resolved > 0 ? 100 * (int)$r['completed'] / $resolved : null;
    }
    unset($r);
    return $rows;
}

/** Trainer coverage gap right now (canonical definition): count + top 3 fitness goals. */
function anCoverageGap(?int $branch_id = null): array {
    require_once __DIR__ . '/trainer_performance_functions.php';
    $goals = [];
    foreach (getCoverageGapByBranchGoal($branch_id) as $r) {
        $goals[$r['fitness_goal']] = ($goals[$r['fitness_goal']] ?? 0) + (int)$r['cnt'];
    }
    arsort($goals);
    return ['count' => getCoverageGapCount($branch_id), 'top_goals' => array_slice($goals, 0, 3, true)];
}

// ── Branches (PM) ────────────────────────────────────────────────────────────

/**
 * One row per branch + an all-branches total computed independently (not
 * summed), each from the shared definitions: active at range end
 * (rptActiveAtSql), new signups + revenue (member's branch), check-ins (gate's branch).
 */
function anBranchComparison(string $date_from, string $date_to): array {
    $one = function (?int $bid, string $name) use ($date_from, $date_to) {
        $mem = rptMembershipSummary($date_from, $date_to, $bid);
        $chk = rptRun("SELECT COUNT(*) AS c FROM " . rptCheckinDaysSql($bid) . " c", $date_from, $date_to, $bid, [], 'one');
        return [
            'branch_id' => $bid,
            'branch'    => $name,
            'active'    => (int)$mem['active_at_end'],
            'new'       => (int)$mem['new_members'],
            'checkins'  => (int)$chk['c'],
            'revenue'   => (float)rptRevenueSummary($date_from, $date_to, $bid)['total_collected'],
        ];
    };
    $rows = [];
    foreach (rptBranches() as $b) { $rows[] = $one((int)$b['branch_id'], $b['branch_name']); }
    return ['rows' => $rows, 'total' => $one(null, 'All Branches')];
}

// ── Satisfaction (BA) ────────────────────────────────────────────────────────

/**
 * Feedback for the range, from the same trainer + gym population as the
 * Reports Feedback tab (rptFeedbackUnionSql: trainer ratings by the
 * TRAINER's branch, gym feedback by the MEMBER's branch, hidden excluded).
 * Weekly trend: Monday-start weeks, zero-filled.
 */
function anSatisfaction(string $date_from, string $date_to, ?int $branch_id = null): array {
    $u = rptFeedbackUnionSql($branch_id);
    $sum = rptRun("SELECT COUNT(*) AS n, AVG(f.rating) AS avg_rating, COALESCE(SUM(" . RPT_NEGATIVE_SQL . "), 0) AS neg,
                          COALESCE(SUM(f.source = 'trainer'), 0) AS trainer_n, COALESCE(SUM(f.source = 'gym'), 0) AS gym_n
                   FROM {$u}", $date_from, $date_to, $branch_id, [], 'one');
    $dist = array_fill_keys([5, 4, 3, 2, 1], 0);
    foreach (rptRun("SELECT f.rating AS r, COUNT(*) AS n FROM {$u} WHERE f.rating BETWEEN 1 AND 5 GROUP BY f.rating", $date_from, $date_to, $branch_id) as $r) {
        $dist[(int)$r['r']] = (int)$r['n'];
    }
    $weekly = [];
    $w = new DateTimeImmutable($date_from);
    $w = $w->modify('-' . ((int)$w->format('N') - 1) . ' days');
    while ($w->format('Y-m-d') <= $date_to) {
        $weekly[$w->format('Y-m-d')] = ['label' => $w->format('M j'), 'n' => 0, 'avg' => null, 'neg' => 0];
        $w = $w->modify('+7 days');
    }
    $rows = rptRun("SELECT DATE_SUB(DATE(f.submitted_at), INTERVAL WEEKDAY(f.submitted_at) DAY) AS wk,
                           COUNT(*) AS n, AVG(f.rating) AS avg_rating, COALESCE(SUM(" . RPT_NEGATIVE_SQL . "), 0) AS neg
                    FROM {$u} GROUP BY wk", $date_from, $date_to, $branch_id);
    foreach ($rows as $r) {
        if (!isset($weekly[$r['wk']])) continue;
        $weekly[$r['wk']]['n']   = (int)$r['n'];
        $weekly[$r['wk']]['avg'] = $r['avg_rating'] !== null ? round((float)$r['avg_rating'], 2) : null;
        $weekly[$r['wk']]['neg'] = (int)$r['neg'];
    }
    return [
        'total'      => (int)$sum['n'],
        'avg'        => $sum['avg_rating'] !== null ? (float)$sum['avg_rating'] : null,
        'negative'   => (int)$sum['neg'],
        'trainer_n'  => (int)$sum['trainer_n'],
        'gym_n'      => (int)$sum['gym_n'],
        'dist'       => $dist,
        'weekly'     => $weekly,
        'recent_neg' => rptFeedbackList($date_from, $date_to, $branch_id, true, 10),
    ];
}

// ── Page plumbing shared by the view and the CSV export ─────────────────────

function anMoney($v): string { return '₱' . number_format((float)$v, 0); }

/**
 * Change vs the comparison window. $kind: 'pct' relative %, 'pp' percentage
 * points, 'abs' plain difference. Returns null when there's nothing to compare.
 */
function anDelta($cur, $prev, string $kind, int $dec = 1): ?array {
    if ($cur === null || $prev === null) return null;
    if ($kind === 'pct') {
        if ((float)$prev == 0) return null;
        $d = 100 * ($cur - $prev) / abs($prev);
        $txt = number_format(abs($d), $dec) . '%';
    } elseif ($kind === 'pp') {
        $d = $cur - $prev;
        $txt = number_format(abs($d), $dec) . ' pts';
    } else {
        $d = $cur - $prev;
        $txt = number_format(abs($d), $dec);
    }
    $dir = abs($d) < 0.05 ? 'flat' : ($d > 0 ? 'up' : 'down');
    return ['dir' => $dir, 'text' => ($dir === 'up' ? '+' : ($dir === 'down' ? '−' : '')) . $txt];
}

/**
 * Resolves every filter from the request for the page AND its export.
 * $AV['branch_locked'] = true → branch comes ONLY from $AV['branch_id'];
 * any branch_id in $get is never read.
 */
function anResolveFilters(array $AV, array $get): array {
    $tabs   = $AV['tabs'];
    $tab    = array_key_exists($get['tab'] ?? '', $tabs) ? $get['tab'] : array_key_first($tabs);
    $locked = !empty($AV['branch_locked']);
    $branch = $locked ? (int)$AV['branch_id'] : rptResolveBranch($get['branch_id'] ?? 0);
    $range  = anResolveRange($get['range'] ?? 'last_6', $get['from'] ?? null, $get['to'] ?? null);
    $cmpKey = array_key_exists($get['compare'] ?? '', anCompareOptions()) ? $get['compare'] : 'previous';
    $cmp    = anResolveCompare($range, $cmpKey);
    $bid    = $branch ?: null;
    return [
        'tabs' => $tabs, 'tab' => $tab, 'locked' => $locked, 'branch' => $branch, 'bid' => $bid,
        'range' => $range, 'df' => $range['from'], 'dt' => $range['to'], 'cmpKey' => $cmpKey, 'cmp' => $cmp,
        'filterLine' => rptFilterLine($bid, $range['from'], $range['to']) . ($cmp ? ' · vs ' . $cmp['label'] : ''),
    ];
}

/** KPI strip rows: [label, icon, display, prevDisplay, delta, help, raw, prevRaw]. */
function anKpiStrip(array $F): array {
    $cur  = anKpis($F['df'], $F['dt'], $F['bid']);
    $prev = $F['cmp'] ? anKpis($F['cmp']['from'], $F['cmp']['to'], $F['bid']) : null;
    $visits = function ($v) { return $v === null ? '—' : number_format($v, 2); };
    $rate   = function ($v) { return $v === null ? '—' : number_format($v, 1) . '%'; };
    $net    = function ($v) { return ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . number_format(abs($v)); };
    $row = function ($label, $icon, $key, $fmt, $kind, $help, $dec = 1) use ($cur, $prev) {
        return [$label, $icon, $fmt($cur[$key]), $prev ? $fmt($prev[$key]) : null,
                anDelta($cur[$key], $prev[$key] ?? null, $kind, $dec), $help, $cur[$key], $prev[$key] ?? null];
    };
    return [
        $row('Revenue', 'fa-sack-dollar', 'revenue', 'anMoney', 'pct', 'Completed payments in the range, venue rentals included (member\'s branch; a rental by its booking\'s branch).'),
        $row('Active members', 'fa-users', 'active', 'number_format', 'pct', 'Members active at the range end — same rule as Reports\' "Active at Period End" and the dashboard.'),
        $row('Net growth', 'fa-arrow-trend-up', 'net_growth', $net, 'abs',
             'New members (' . number_format($cur['new']) . ') minus memberships that ended (' . number_format($cur['expired']) . ') in the range — Reports\' New Members and Expired definitions.', 0),
        $row('Avg weekly visits', 'fa-door-open', 'visits_per_week', $visits, 'pct',
             'Per active member: check-ins (' . number_format($cur['checkins']) . ' unique member-days with a Granted entry, gate\'s branch) ÷ active members at range end ÷ weeks in the range.'),
        $row('Session completion', 'fa-circle-check', 'completion_rate', $rate, 'pp', 'Completed ÷ resolved sessions (Completed + No-Show + Cancelled), trainer\'s branch.'),
    ];
}

/** Data for one tab — the single source for the charts/tables AND the CSV export. */
function anTabData(array $F): array {
    [$df, $dt, $bid, $cmp] = [$F['df'], $F['dt'], $F['bid'], $F['cmp']];
    $months = anMonths($df, $dt);
    $T = ['months' => $months];
    switch ($F['tab']) {
        case 'revenue':
            $T['rev'] = anRevenueByMonth($df, $dt, $bid);
            if ($cmp) {
                $T['revCmp'] = anRevenueByMonth($cmp['from'], $cmp['to'], $bid);
                $T['revCmpMonths'] = anMonths($cmp['from'], $cmp['to']);
            }
            $T['plan']   = anRevenueByPlanMonthly($df, $dt, $bid);
            $T['method'] = anRevenueByMethodMonthly($df, $dt, $bid);
            $T['offers'] = anSpecialOffersMonthly($df, $dt, $bid);
            $T['activeEnd'] = anActiveByMonthEnd($df, $dt, $bid);
            $T['arpm'] = [];
            foreach ($T['rev'] as $ym => $v) { $T['arpm'][$ym] = $T['activeEnd'][$ym] > 0 ? round($v / $T['activeEnd'][$ym], 2) : null; }
            $T['estimate'] = anRevenueEstimate($bid);
            $T['revTotal'] = array_sum($T['rev']);
            break;
        case 'members':
            $T['growth']  = anNetGrowthByMonth($df, $dt, $bid);
            $T['acq']     = anAcquisitionByMonth($df, $dt, $bid);
            $T['planMix'] = rptPlanDistribution($df, $dt, $bid);
            break;
        case 'attendance':
            $T['heatmap']    = anCheckinHeatmap($df, $dt, $bid);
            $T['engagement'] = anEngagement($df, $dt, $bid);
            break;
        case 'trainers':
            $T['trainers'] = anTrainerRows($df, $dt, $bid);
            $T['coverage'] = anCoverageGap($bid);
            break;
        case 'branches':
            $T['branches'] = anBranchComparison($df, $dt);
            break;
        case 'satisfaction':
            $T['sat']  = anSatisfaction($df, $dt, $bid);
            $T['neg7'] = ['from' => date('Y-m-d', strtotime('-6 days')), 'to' => date('Y-m-d')];
            $T['neg7']['count'] = rptNegativeFeedbackCount($T['neg7']['from'], $T['neg7']['to'], $bid);
            break;
    }
    return $T;
}

} // function_exists guard
