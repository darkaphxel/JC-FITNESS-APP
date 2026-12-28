<?php
// ============================================================
// DASHBOARD NUMBERS — one definition per number, shared by the PM dashboard
// (project_manager/dashboard_content.php, every branch: $bid = null) and the
// BA dashboard (brand_ambassador/dashboard_content.php, the session branch).
// Each function names the page whose figure it must equal, so a tile, a chart
// and the list it opens can't drift apart.
//
// Branch axes — the same as includes/report_functions.php:
//   payments   the payment's branch: jcPayBranchCol() (a venue rental by its booking, else the member's)
//   attendance the gate's branch (attendance_logs.branch_id)
//   feedback   the member's branch (gym feedback has no branch of its own)
// Every series is zero-filled, so a day / month without data is a 0 (or a gap
// for an average), never a missing point.
// ============================================================

require_once __DIR__ . '/report_functions.php';   // rptRun(), rptBranchSql(), rptCheckinDaysSql(), rptCheckinHourRange(), jcPay*()

/**
 * True when payments can be filed as 'PT Package'. A read-only column check on purpose:
 * including pt_packages.php would load plan_pricing.php, which sets the price list up
 * in the database the first time it is included.
 */
function dmPtReady(): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    if (function_exists('jcPtReady')) return $ready = jcPtReady();
    try {
        $col = Database::getInstance()->query("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
                                               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'payment_category'")->single();
        $ready = $col && stripos((string)$col['COLUMN_TYPE'], 'PT Package') !== false;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/** First and last day of a window of $days days ending today: [Y-m-d, Y-m-d]. */
function dmWindow(int $days): array {
    return [date('Y-m-d', strtotime('-' . max(0, $days - 1) . ' days')), date('Y-m-d')];
}

/**
 * Completed revenue of one calendar month ('Y-m'), split by what was paid for. The current
 * month runs to today — the Payments page's "This month" — so total = its Revenue tile.
 * membership = everything that is neither a PT package nor a venue rental (plans, renewals,
 * sign-up fees), so the three parts always add up to the total.
 */
function dmRevenueSplit(?int $bid, string $ym): array {
    $from = $ym . '-01';
    $to   = min(date('Y-m-t', strtotime($from)), date('Y-m-d'));
    $cat  = jcRentalReady() ? 'p.payment_category' : "'Membership'";
    $r = rptRun("SELECT COALESCE(SUM(p.amount), 0) AS total,
                        COALESCE(SUM(CASE WHEN {$cat} = 'Rental' THEN p.amount END), 0) AS rental,
                        COALESCE(SUM(CASE WHEN {$cat} = 'PT Package' THEN p.amount END), 0) AS pt
                 FROM " . jcPayFromSql() . "
                 WHERE p.payment_status = 'Completed'
                   AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($bid, jcPayBranchCol()),
                 $from, $to, $bid, [], 'one');
    $total = (float)($r['total'] ?? 0); $rental = (float)($r['rental'] ?? 0); $pt = (float)($r['pt'] ?? 0);
    return ['total' => $total, 'membership' => max(0.0, $total - $rental - $pt), 'pt' => $pt, 'rental' => $rental,
            'from' => $from, 'to' => $to];
}

/** Completed revenue in [$from, $to] — the Payments page's Revenue tile for range=custom with those dates. */
function dmRevenueTotal(?int $bid, string $from, string $to): float {
    $r = rptRun("SELECT COALESCE(SUM(p.amount), 0) AS total
                 FROM " . jcPayFromSql() . "
                 WHERE p.payment_status = 'Completed'
                   AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($bid, jcPayBranchCol()),
                 $from, $to, $bid, [], 'one');
    return (float)($r['total'] ?? 0);
}

/**
 * This month so far against the same days of last month (Oct 1–24 vs Sep 1–24; a short
 * month is capped at its last day) — a fair comparison on any day of the month, unlike
 * month-to-date against a whole month. pct is null when last month had nothing to compare.
 */
function dmRevenueVsLastMonth(?int $bid, float $thisMonth): array {
    $from = date('Y-m-d', strtotime('first day of last month'));
    $to   = min(date('Y-m-t', strtotime($from)), date('Y-m-d', strtotime($from . ' +' . ((int)date('j') - 1) . ' days')));
    $prev = dmRevenueTotal($bid, $from, $to);
    return ['prev' => $prev, 'from' => $from, 'to' => $to, 'label' => rptDateRangeLabel($from, $to),
            'pct' => $prev > 0 ? round(($thisMonth - $prev) / $prev * 100, 1) : null];
}

/** Completed revenue per month for the last $n months, this one included (to today), zero-filled: ['Y-m' => total]. */
function dmRevenueMonths(?int $bid, int $n = 6): array {
    $out = [];
    for ($i = $n - 1; $i >= 0; $i--) $out[date('Y-m', strtotime("first day of -{$i} months"))] = 0.0;
    $rows = rptRun("SELECT DATE_FORMAT(p.payment_date, '%Y-%m') AS ym, COALESCE(SUM(p.amount), 0) AS total
                    FROM " . jcPayFromSql() . "
                    WHERE p.payment_status = 'Completed'
                      AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($bid, jcPayBranchCol()) . "
                    GROUP BY ym", array_key_first($out) . '-01', date('Y-m-d'), $bid);
    foreach ($rows as $r) { if (isset($out[$r['ym']])) $out[$r['ym']] = (float)$r['total']; }
    return $out;
}

/** ['labels' => ['Oct 1', …], 'dates' => [Y-m-d, …], 'data' => [0, …]] for every day of [$from, $to]. */
function dmDays(string $from, string $to): array {
    $out = ['labels' => [], 'dates' => [], 'data' => []];
    for ($d = new DateTime($from), $end = new DateTime($to); $d <= $end; $d->modify('+1 day')) {
        $out['labels'][] = $d->format('M j');
        $out['dates'][]  = $d->format('Y-m-d');
        $out['data'][]   = 0;
    }
    return $out;
}

/**
 * Completed revenue per day for the last $days days, zero-filled. The total equals the
 * Payments page's Revenue tile for range=custom, date_from = from, date_to = to.
 */
function dmDailyRevenue(?int $bid, int $days = 30): array {
    [$from, $to] = dmWindow($days);
    $out = dmDays($from, $to) + ['from' => $from, 'to' => $to, 'total' => 0.0];
    $map = [];
    foreach (rptRun("SELECT p.payment_date AS d, COALESCE(SUM(p.amount), 0) AS total
                     FROM " . jcPayFromSql() . "
                     WHERE p.payment_status = 'Completed'
                       AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($bid, jcPayBranchCol()) . "
                     GROUP BY p.payment_date", $from, $to, $bid) as $r) { $map[$r['d']] = (float)$r['total']; }
    foreach ($out['dates'] as $i => $d) { $out['data'][$i] = round($map[$d] ?? 0, 2); $out['total'] += $map[$d] ?? 0; }
    return $out;
}

/**
 * Check-ins per day for the last $days days, zero-filled: a member checked in at most once a
 * day (first Granted entry, gate's branch — rptCheckinDaysSql). The total equals Reports ›
 * Attendance "Check-ins" for period=custom, from = from, to = to.
 */
function dmDailyCheckins(?int $bid, int $days = 30): array {
    [$from, $to] = dmWindow($days);
    $out = dmDays($from, $to) + ['from' => $from, 'to' => $to, 'total' => 0];
    $map = [];
    foreach (rptRun("SELECT c.d, COUNT(*) AS n FROM " . rptCheckinDaysSql($bid) . " c GROUP BY c.d", $from, $to, $bid) as $r) {
        $map[$r['d']] = (int)$r['n'];
    }
    foreach ($out['dates'] as $i => $d) { $out['data'][$i] = $map[$d] ?? 0; $out['total'] += $map[$d] ?? 0; }
    return $out;
}

/** Unique members checked in today (Granted entry) — the Attendance page's "Unique members" for today. */
function dmCheckinsToday(?int $bid): int {
    $today = date('Y-m-d');
    return (int)(rptRun("SELECT COUNT(*) AS c FROM " . rptCheckinDaysSql($bid) . " c", $today, $today, $bid, [], 'one')['c'] ?? 0);
}

/**
 * Members in the gym now: those whose latest Granted tap today is an Entry. A re-entry
 * counts once and a tap-out always closes the visit (entries − exits double-counted both).
 */
function dmCurrentlyIn(?int $bid): int {
    $today = date('Y-m-d');
    $r = rptRun("SELECT COUNT(*) AS n FROM (
                     SELECT a.member_id,
                            SUBSTRING_INDEX(GROUP_CONCAT(a.access_type ORDER BY a.access_time DESC, a.log_id DESC), ',', 1) AS last_type
                     FROM attendance_logs a
                     WHERE a.status = 'Granted'
                       AND a.access_time >= :df AND a.access_time < :dtx" . rptBranchSql($bid, 'a.branch_id') . "
                     GROUP BY a.member_id
                 ) t WHERE t.last_type = 'Entry'", $today, $today, $bid, [], 'one');
    return (int)($r['n'] ?? 0);
}

/**
 * Today's traffic: unique members by the hour of their first entry today (the bars add up
 * to dmCheckinsToday), and the usual for this weekday — the average of the same weekday in
 * each of the last 8 weeks, counting only days on or after the branch's first check-in.
 * status: 'busier' | 'quieter' | 'usual' comparing today with the usual up to this hour
 * (±20 %), or null while the usual is too small to compare (under 3 check-ins).
 */
function dmTodayTraffic(?int $bid): array {
    $today = date('Y-m-d');
    $now   = (int)date('G');
    $todayN = [];
    foreach (rptRun("SELECT HOUR(c.first_in) AS h, COUNT(*) AS n FROM " . rptCheckinDaysSql($bid) . " c GROUP BY h", $today, $today, $bid) as $r) {
        $todayN[(int)$r['h']] = (int)$r['n'];
    }

    $first = rptRun("SELECT MIN(DATE(a.access_time)) AS d FROM attendance_logs a
                     WHERE a.access_type = 'Entry' AND a.status = 'Granted'" . rptBranchSql($bid, 'a.branch_id'),
                    $today, $today, $bid, [], 'one')['d'] ?? null;
    $from  = date('Y-m-d', strtotime('-56 days'));
    if ($first && $first > $from) $from = $first;
    $to    = date('Y-m-d', strtotime('-7 days'));
    $days  = 0;
    for ($k = 1; $k <= 8; $k++) { if ($first && date('Y-m-d', strtotime("-" . (7 * $k) . " days")) >= $from) $days++; }
    $usualN = [];
    if ($days > 0 && $from <= $to) {
        foreach (rptRun("SELECT HOUR(c.first_in) AS h, COUNT(*) AS n FROM " . rptCheckinDaysSql($bid) . " c
                         WHERE WEEKDAY(c.d) = :wd GROUP BY h", $from, $to, $bid, [':wd' => (int)date('N') - 1]) as $r) {
            $usualN[(int)$r['h']] = (int)$r['n'] / $days;
        }
    }

    [$lo, $hi] = rptCheckinHourRange();
    $keys = array_merge(array_keys($todayN), array_keys($usualN));
    if ($keys) { $lo = min($lo, min($keys)); $hi = max($hi, max($keys)); }
    $out = ['labels' => [], 'today' => [], 'usual' => [], 'weekday' => date('l'), 'days' => $days,
            'total' => array_sum($todayN), 'status' => null];
    $cumToday = 0; $cumUsual = 0.0;
    for ($h = $lo; $h <= $hi; $h++) {
        $out['labels'][] = date('g A', mktime($h, 0, 0));
        $out['today'][]  = $todayN[$h] ?? 0;
        $out['usual'][]  = $days > 0 ? round($usualN[$h] ?? 0, 1) : null;
        if ($h <= $now) { $cumToday += $todayN[$h] ?? 0; $cumUsual += $usualN[$h] ?? 0; }
    }
    if ($days > 0 && $cumUsual >= 3) {
        $ratio = $cumToday / $cumUsual;
        $out['status'] = $ratio >= 1.2 ? 'busier' : ($ratio <= 0.8 ? 'quieter' : 'usual');
    }
    if ($days === 0) $out['usual'] = [];
    return $out;
}

/**
 * Gym feedback per Monday-start week for the last $weeks weeks (this one included), member's
 * branch: average rating (null when nobody answered that week) and responses.
 */
function dmGymWeeklyRating(?int $bid, int $weeks = 8): array {
    $monday = new DateTime('monday this week');
    $start  = (clone $monday)->modify('-' . ($weeks - 1) . ' weeks');
    $out = ['labels' => [], 'avg' => [], 'n' => []];
    $map = [];
    foreach (rptRun("SELECT DATE_SUB(DATE(gs.created_at), INTERVAL WEEKDAY(gs.created_at) DAY) AS wk,
                            AVG(gs.rating) AS avg_rating, COUNT(*) AS n
                     FROM gym_sentiment gs
                     JOIN members m ON gs.member_id = m.member_id
                     JOIN users u   ON m.user_id    = u.user_id
                     WHERE gs.created_at >= :df AND gs.created_at < :dtx" . rptBranchSql($bid, 'u.branch_id') . "
                     GROUP BY wk", $start->format('Y-m-d'), date('Y-m-d'), $bid) as $r) {
        $map[$r['wk']] = $r;
    }
    for ($w = clone $start; $w <= $monday; $w->modify('+7 days')) {
        $k = $w->format('Y-m-d');
        $out['labels'][] = $w->format('M j');
        $out['avg'][]    = isset($map[$k]) && $map[$k]['avg_rating'] !== null ? round((float)$map[$k]['avg_rating'], 2) : null;
        $out['n'][]      = (int)($map[$k]['n'] ?? 0);
    }
    return $out;
}
