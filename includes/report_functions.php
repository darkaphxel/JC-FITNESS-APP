<?php
// ============================================================
// JC Fitness — shared, period-based REPORT queries
// Used by project_manager/reports.php + reports_export.php, and by
// project_manager/analytics.php (rptRevenueByPlan). Written to be reused
// as-is by the Brand Ambassador Reports page (pass the BA's branch_id).
//
// Every report function takes ($date_from, $date_to, $branch_id = null):
//   $date_from / $date_to  inclusive 'Y-m-d' calendar dates
//   $branch_id             null|0 = all branches, otherwise one branch
//
// Shared definitions (same as the dashboards):
//   Revenue     = payments.payment_status = 'Completed'
//   Check-in    = one member-day with a Granted Entry (denied taps excluded)
//   Active      = rptActiveAtSql() at the reference date (the period end,
//                 capped at today), joined by ref: Active with end date >= ref (or no end
//                 date), or Expired with ref <= end date < today. Pending,
//                 Inactive and Terminated are excluded.
//   Period      = a period end later than today is capped at today.
//   Scheduled   = 'Scheduled' + 'Confirmed' sessions
//
// Branch axes (documented, deliberately different per subject):
//   payments            → the PAYMENT's branch: a member's payment under the
//                         member's branch (users.branch_id), a venue rental
//                         payment under the booking's branch (payments.branch_id)
//                         — jcPayFromSql() / jcPayBranchCol(), includes/rental_payments.php
//   members             → the MEMBER's branch (users.branch_id)
//   attendance          → the GATE's branch   (attendance_logs.branch_id)
//   sessions / ratings  → the TRAINER's branch (trainers.branch_id)
// Revenue includes venue rental payments (recorded by the BA); in the plan
// breakdown they are one "Venue rental" line, and the one-time sign-up fees
// (payments.fee_amount) one "One-time sign-up fees" line — so a plan's line is
// what was paid for the plan itself (discounts / extra charges included).
// Discounts and extra charges (payments.adjustment_amount) are listed by
// rptAdjustments() with who added them and why.
// ============================================================

require_once __DIR__ . '/acquisition_sources.php';   // "How did you find us?" answers (Acquisition tab)
require_once __DIR__ . '/rental_payments.php';       // payments with their branch (venue rentals have no member)

if (!function_exists('rptResolvePeriod')) {

// ── Filters ──────────────────────────────────────────────────────────────────

/** Period keys offered in the filter bar, in display order. */
function rptPeriodOptions(): array {
    return [
        'this_month'   => 'This Month',
        'last_month'   => 'Last Month',
        'last_quarter' => 'Last Quarter',
        'this_year'    => 'This Year',
        'custom'       => 'Custom',
    ];
}

/**
 * Resolves the period filter from request params into concrete dates.
 * Unknown keys fall back to this_month; an invalid custom range falls back
 * to this_month with 'invalid' => true so the page can say so.
 */
function rptResolvePeriod(?string $key, ?string $from = null, ?string $to = null): array {
    $key   = array_key_exists((string)$key, rptPeriodOptions()) ? $key : 'this_month';
    $today = new DateTimeImmutable('today');
    $invalid = false;

    switch ($key) {
        case 'last_month':
            $f = $today->modify('first day of last month');
            $t = $today->modify('last day of last month');
            break;
        case 'last_quarter':
            // The full quarter before the current one (Q1 → previous year's Q4).
            $q   = intdiv((int)$today->format('n') - 1, 3);
            $cur = $today->setDate((int)$today->format('Y'), $q * 3 + 1, 1);
            $f   = $cur->modify('-3 months');
            $t   = $cur->modify('-1 day');
            break;
        case 'this_year':
            $f = $today->setDate((int)$today->format('Y'), 1, 1);
            $t = $today->setDate((int)$today->format('Y'), 12, 31);
            break;
        case 'custom':
            $f = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$from);
            $t = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$to);
            if ($f && $t && $f->format('Y-m-d') === $from && $t->format('Y-m-d') === $to) {
                if ($f > $t) { [$f, $t] = [$t, $f]; }
                break;
            }
            $invalid = true;
            $key = 'this_month';
            // fall through to this_month
        default:
            $f = $today->modify('first day of this month');
            $t = $today->modify('last day of this month');
    }

    // Reports describe what HAS happened: a period end later than today is
    // capped at today (so "This Year" = Jan 1 – today, and "Active at Period
    // End" is evaluated on a real date). A start after today is capped too.
    $nominalTo = $t->format('Y-m-d');
    if ($t > $today) { $t = $today; }
    if ($f > $today) { $f = $today; }
    $fromStr = $f->format('Y-m-d');
    $toStr   = $t->format('Y-m-d');
    return [
        'key'        => $key,
        'from'       => $fromStr,
        'to'         => $toStr,
        'label'      => rptDateRangeLabel($fromStr, $toStr),
        'invalid'    => $invalid,
        'capped'     => $nominalTo !== $toStr,   // informational: the preset ran past today
        'nominal_to' => $nominalTo,
    ];
}

/** "Sep 1–30, 2026" · "Jul 1 – Sep 30, 2026" · "Dec 1, 2025 – Jan 31, 2026" */
function rptDateRangeLabel(string $from, string $to): string {
    $f = strtotime($from); $t = strtotime($to);
    if ($from === $to) return date('M j, Y', $f);
    if (date('Y-m', $f) === date('Y-m', $t)) return date('M j', $f) . '–' . date('j, Y', $t);
    if (date('Y', $f) === date('Y', $t))     return date('M j', $f) . ' – ' . date('M j, Y', $t);
    return date('M j, Y', $f) . ' – ' . date('M j, Y', $t);
}

/** All branches, for the filter dropdown. */
function rptBranches(): array {
    return Database::getInstance()->query("SELECT branch_id, branch_name FROM branches ORDER BY branch_name")->resultSet();
}

/** Validated branch id (0 = all) — an unknown id falls back to all branches. */
function rptResolveBranch($branch_id): int {
    $bid = (int)$branch_id;
    if ($bid <= 0) return 0;
    foreach (rptBranches() as $b) { if ((int)$b['branch_id'] === $bid) return $bid; }
    return 0;
}

function rptBranchName(?int $branch_id): string {
    if (!$branch_id) return 'All Branches';
    foreach (rptBranches() as $b) { if ((int)$b['branch_id'] === (int)$branch_id) return $b['branch_name']; }
    return 'All Branches';
}

/** The filter line shown under the title, in print, and as row 1 of exports. */
function rptFilterLine(?int $branch_id, string $date_from, string $date_to): string {
    return rptBranchName($branch_id) . ' · ' . rptDateRangeLabel($date_from, $date_to);
}

// ── Internal helpers ─────────────────────────────────────────────────────────

/**
 * 'p.<col>' when payments has that column, else '0' — for columns added by later
 * migrations (fee_amount: sign-up fees, adjustment_amount: discounts / extra charges),
 * so reports keep working on a database that hasn't run them yet.
 */
function rptPayColSql(string $col): string {
    static $has = [];
    if (!isset($has[$col])) {
        try {
            $has[$col] = (bool)Database::getInstance()->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = :c")->bind(':c', $col)->single();
        } catch (Exception $e) {
            $has[$col] = false;
        }
    }
    return $has[$col] ? 'p.' . $col : '0';
}

/** Runs a query, binding :df/:dt (+ :bid when a branch is selected) and extra params. */
function rptRun(string $sql, string $date_from, string $date_to, ?int $branch_id, array $extra = [], string $mode = 'all') {
    $q = Database::getInstance()->query($sql);
    // exact placeholder match — ':dt' must not match ':dtx' (binding an unused name makes PDO throw)
    $has = function ($name) use ($sql) { return (bool)preg_match('/' . preg_quote($name, '/') . '\b/', $sql); };
    if ($has(':df'))  $q->bind(':df', $date_from);
    if ($has(':dt'))  $q->bind(':dt', $date_to);
    if ($has(':dtx')) $q->bind(':dtx', date('Y-m-d', strtotime($date_to . ' +1 day'))); // exclusive upper bound for timestamps
    if ($branch_id && $has(':bid')) $q->bind(':bid', (int)$branch_id);
    foreach ($extra as $k => $v) { $q->bind($k, $v, is_int($v) ? PDO::PARAM_INT : null); }
    return $mode === 'one' ? $q->single() : $q->resultSet();
}

/** " AND <col> = :bid" when a branch is selected, else "". */
function rptBranchSql(?int $branch_id, string $column): string {
    return $branch_id ? " AND {$column} = :bid" : '';
}

/**
 * SQL predicate: member "active at date X" (:ref). Alias m. The one shared
 * rule for every "active" count in Reports + Analytics:
 *   Active  AND (end date >= X OR no end date)
 *   OR Expired AND end date >= X AND end date < today
 * and the member must have joined by X (created_at <= X) so a past X doesn't
 * count people who joined later. Join date, not membership_start_date: the
 * start date can be reset by reactivation, so it isn't the first-joined date.
 * Pending, Inactive, Terminated (and anything else) are excluded. At X = today
 * this equals the dashboards' Active Members count.
 */
function rptActiveAtSql(string $ref = ':dt'): string {
    return "(DATE(m.created_at) <= {$ref} AND
            ((m.membership_status = 'Active'  AND (m.membership_end_date >= {$ref} OR m.membership_end_date IS NULL))
          OR (m.membership_status = 'Expired' AND m.membership_end_date >= {$ref} AND m.membership_end_date < CURDATE())))";
}

// ═════════════════════════════════════════════════════════════════════════════
// REVENUE  (member's branch)
// ═════════════════════════════════════════════════════════════════════════════

/** Total Collected, Transactions, Average, Pending Amount. */
function rptRevenueSummary(string $date_from, string $date_to, ?int $branch_id = null): array {
    $fee = rptPayColSql('fee_amount'); $adj = rptPayColSql('adjustment_amount');
    $row = rptRun("
        SELECT COALESCE(SUM(CASE WHEN p.payment_status = 'Completed' THEN p.amount END), 0) AS total_collected,
               COALESCE(SUM(p.payment_status = 'Completed'), 0)                              AS transactions,
               COALESCE(SUM(CASE WHEN p.payment_status = 'Pending' THEN p.amount END), 0)    AS pending_amount,
               COALESCE(SUM(p.payment_status = 'Pending'), 0)                                AS pending_count,
               COALESCE(SUM(CASE WHEN p.payment_status = 'Completed' THEN {$fee} END), 0)    AS fees,
               COALESCE(SUM(CASE WHEN p.payment_status = 'Completed' AND {$adj} < 0 THEN -{$adj} END), 0) AS discounts,
               COALESCE(SUM(p.payment_status = 'Completed' AND {$adj} < 0), 0)              AS discount_count,
               COALESCE(SUM(CASE WHEN p.payment_status = 'Completed' AND {$adj} > 0 THEN {$adj} END), 0)  AS extra_charges,
               COALESCE(SUM(p.payment_status = 'Completed' AND {$adj} > 0), 0)              AS extra_count
        FROM " . jcPayFromSql() . "
        WHERE p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()),
        $date_from, $date_to, $branch_id, [], 'one');
    $total = (float)$row['total_collected'];
    $count = (int)$row['transactions'];
    return [
        'total_collected' => $total,
        'transactions'    => $count,
        'average'         => $count > 0 ? $total / $count : 0.0,
        'pending_amount'  => (float)$row['pending_amount'],
        'pending_count'   => (int)$row['pending_count'],
        // Completed only — part of total_collected, not on top of it
        'fees'            => (float)$row['fees'],            // one-time sign-up fees
        'discounts'       => (float)$row['discounts'],       // given (positive number)
        'discount_count'  => (int)$row['discount_count'],
        'extra_charges'   => (float)$row['extra_charges'],
        'extra_count'     => (int)$row['extra_count'],
    ];
}

/**
 * Completed revenue by plan. LEFT JOIN so a payment with no plan (or a
 * deleted plan) lands in an "Unassigned" bucket instead of vanishing — the
 * plan totals therefore always sum to rptRevenueSummary()'s Total Collected.
 * Venue rental payments are one "Venue rental" line (plan_id -1); the one-time sign-up
 * fees one "One-time sign-up fees" line (plan_id -2, 'transactions' = payments that had
 * fees — they are also counted on their plan's line, so don't add transactions up).
 * Single source of truth for BOTH Reports and Analytics:
 *   $byDay = false → one row per plan:  plan_id, plan_name, total, transactions
 *   $byDay = true  → one row per day+plan: date, plan_id, plan_name, total, transactions
 */
function rptRevenueByPlan(string $date_from, string $date_to, ?int $branch_id = null, bool $byDay = false): array {
    $dayCol   = $byDay ? "DATE(p.payment_date) AS date, " : '';
    $dayGroup = $byDay ? "DATE(p.payment_date), " : '';
    $order    = $byDay ? "date ASC, total DESC" : "total DESC";
    $key = jcPayPlanKeySql(); $name = jcPayPlanNameSql(); $fee = rptPayColSql('fee_amount');
    $rows = rptRun("
        SELECT {$dayCol}
               {$key} AS plan_id,
               {$name} AS plan_name,
               COALESCE(SUM(p.amount - {$fee}), 0) AS total,
               COUNT(*) AS transactions
        FROM " . jcPayFromSql() . "
        LEFT JOIN membership_plans mp ON p.plan_id = mp.plan_id
        WHERE p.payment_status = 'Completed'
          AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()) . "
        GROUP BY {$dayGroup} {$key}, {$name}
        ORDER BY {$order}",
        $date_from, $date_to, $branch_id);
    if ($fee === '0') return $rows;
    $fees = rptRun("
        SELECT {$dayCol} -2 AS plan_id, 'One-time sign-up fees' AS plan_name,
               COALESCE(SUM({$fee}), 0) AS total, COUNT(*) AS transactions
        FROM " . jcPayFromSql() . "
        WHERE p.payment_status = 'Completed' AND {$fee} > 0
          AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol())
        . ($byDay ? " GROUP BY DATE(p.payment_date)" : ''),
        $date_from, $date_to, $branch_id);
    $fees = array_values(array_filter($fees, fn($r) => (int)$r['transactions'] > 0));
    if (!$fees) return $rows;
    $rows = array_merge($rows, $fees);
    usort($rows, $byDay ? fn($a, $b) => strcmp($a['date'], $b['date']) ?: ((float)$b['total'] <=> (float)$a['total'])
                        : fn($a, $b) => (float)$b['total'] <=> (float)$a['total']);
    return $rows;
}

/** Completed revenue by payment method. */
function rptRevenueByMethod(string $date_from, string $date_to, ?int $branch_id = null): array {
    return rptRun("
        SELECT p.payment_method, COUNT(*) AS transactions, COALESCE(SUM(p.amount), 0) AS total
        FROM " . jcPayFromSql() . "
        WHERE p.payment_status = 'Completed'
          AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()) . "
        GROUP BY p.payment_method
        ORDER BY total DESC",
        $date_from, $date_to, $branch_id);
}

/** Completed revenue by the payment's branch (LEFT JOIN: no-branch members → "No branch"). */
function rptRevenueByBranch(string $date_from, string $date_to, ?int $branch_id = null): array {
    return rptRun("
        SELECT b.branch_id, COALESCE(b.branch_name, 'No branch') AS branch_name,
               COUNT(*) AS transactions, COALESCE(SUM(p.amount), 0) AS total
        FROM " . jcPayFromSql() . "
        LEFT JOIN branches b ON b.branch_id = " . jcPayBranchCol() . "
        WHERE p.payment_status = 'Completed'
          AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()) . "
        GROUP BY b.branch_id, b.branch_name
        ORDER BY total DESC",
        $date_from, $date_to, $branch_id);
}

/**
 * Special offers — plans ticked "Special offer" in Settings › Payment plans
 * (payment_configurations.is_promo = 1), whatever they're called. Since 2026-10-08 offers
 * are sold to new sign-ups only (older data may include renewals on them).
 * One row per offer that sold (or was waiting) in the period, or that was on sale during it:
 *   plan_id, name, price, months, ends (Y-m-d|null), state running|ended|paused,
 *   signups (= completed payments, shown as "Sold"), total (completed ₱), pending (awaiting verification)
 * Most revenue first. ['ticked' => int] tells "no offers at all" apart from "none this period".
 */
function rptSpecialOffers(string $date_from, string $date_to, ?int $branch_id = null): array {
    $rows = rptRun("
        SELECT o.plan_id, o.name, o.price, o.months, o.ends, o.active, o.created,
               COALESCE(SUM(s.payment_status = 'Completed'), 0)                              AS signups,
               COALESCE(SUM(CASE WHEN s.payment_status = 'Completed' THEN s.amount END), 0) AS total,
               COALESCE(SUM(s.payment_status = 'Pending'), 0)                                AS pending
        FROM (SELECT pc.linked_plan_id AS plan_id, MIN(pc.name) AS name, MIN(pc.amount) AS price,
                     MAX(mp.duration_months) AS months,
                     IF(MAX(pc.promo_end_date IS NULL) = 1, NULL, MAX(pc.promo_end_date)) AS ends,   -- no end date wins
                     MAX(pc.is_active) AS active, MIN(DATE(pc.created_at)) AS created
              FROM payment_configurations pc
              JOIN membership_plans mp ON mp.plan_id = pc.linked_plan_id
              WHERE pc.is_promo = 1
              GROUP BY pc.linked_plan_id) o
        LEFT JOIN (SELECT p.plan_id, p.payment_status, p.amount - " . rptPayColSql('fee_amount') . " AS amount   -- the offer itself, not the one-time fees
                   FROM " . jcPayFromSql() . "
                   WHERE p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()) . ") s ON s.plan_id = o.plan_id
        GROUP BY o.plan_id, o.name, o.price, o.months, o.ends, o.active, o.created
        ORDER BY total DESC, signups DESC, o.name",
        $date_from, $date_to, $branch_id);
    $today = date('Y-m-d');
    $out = [];
    foreach ($rows as $r) {
        $ends    = $r['ends'] ?: null;
        $onSale  = (!$ends || $ends >= $date_from) && (!$r['created'] || $r['created'] <= $date_to);
        if ((int)$r['signups'] === 0 && (int)$r['pending'] === 0 && !$onSale) continue;   // ended before the period, sold nothing in it
        $out[] = [
            'plan_id' => (int)$r['plan_id'],
            'name'    => $r['name'],
            'price'   => (float)$r['price'],
            'months'  => max(1, (int)$r['months']),
            'ends'    => $ends,
            'state'   => !(int)$r['active'] ? 'paused' : ($ends && $ends < $today ? 'ended' : 'running'),
            'signups' => (int)$r['signups'],
            'total'   => (float)$r['total'],
            'pending' => (int)$r['pending'],
        ];
    }
    return ['rows' => $out, 'ticked' => count($rows)];
}

/** Every payment dated in the period by status (any status): payment_status, payments, total — Completed first. */
function rptPaymentsByStatus(string $date_from, string $date_to, ?int $branch_id = null): array {
    // derived table: the output name can't collide with payments.payment_status in ORDER BY (MariaDB error 1052)
    return rptRun("
        SELECT s.payment_status, COUNT(*) AS payments, COALESCE(SUM(s.amount), 0) AS total
        FROM (SELECT COALESCE(NULLIF(p.payment_status, ''), 'Unknown') AS payment_status, p.amount
              FROM " . jcPayFromSql() . "
              WHERE p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()) . ") s
        GROUP BY s.payment_status
        ORDER BY FIELD(s.payment_status, 'Completed', 'Pending', 'Failed', 'Refunded') = 0, FIELD(s.payment_status, 'Completed', 'Pending', 'Failed', 'Refunded'), payments DESC",
        $date_from, $date_to, $branch_id);
}

/** Every payment dated in the period (any status). $limit null = all rows (export). A rental's member_name is the payer. */
function rptTransactions(string $date_from, string $date_to, ?int $branch_id = null, ?int $limit = null, int $offset = 0): array {
    $page = $limit !== null ? " LIMIT :lim OFFSET :off" : '';
    $extra = $limit !== null ? [':lim' => (int)$limit, ':off' => max(0, (int)$offset)] : [];
    $adj = rptPayColSql('adjustment_amount');
    return rptRun("
        SELECT p.payment_id, p.payment_date, p.receipt_number,
               " . jcPayNameSql() . " AS member_name,
               COALESCE(b.branch_name, '—') AS branch_name,
               " . jcPayPlanNameSql() . " AS plan_name,
               p.payment_method, p.amount, p.payment_status,
               " . rptPayColSql('fee_amount') . " AS fee_amount, {$adj} AS adjustment_amount,
               " . ($adj !== '0' ? "p.adjustment_reason, CONCAT(au.first_name, ' ', au.last_name) AS adjusted_by_name"
                                 : "NULL AS adjustment_reason, NULL AS adjusted_by_name") . "
        FROM " . jcPayFromSql() . "
        LEFT JOIN branches b ON b.branch_id = " . jcPayBranchCol() . "
        LEFT JOIN membership_plans mp ON p.plan_id = mp.plan_id" . ($adj !== '0' ? "
        LEFT JOIN users au ON au.user_id = p.adjusted_by" : '') . "
        WHERE p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()) . "
        ORDER BY p.payment_date DESC, p.payment_id DESC{$page}",
        $date_from, $date_to, $branch_id, $extra);
}

/**
 * Payments in the period with a discount or extra charge (payments.adjustment_amount <> 0),
 * Completed or still Pending, newest first: payment_id, payment_date, receipt_number, member_name,
 * branch_name, plan_name, amount (paid), adjustment_amount (< 0 discount), adjustment_reason,
 * adjusted_by_name, adjusted_at, payment_status. [] before the adjustments migration.
 */
function rptAdjustments(string $date_from, string $date_to, ?int $branch_id = null): array {
    if (rptPayColSql('adjustment_amount') === '0') return [];
    return rptRun("
        SELECT p.payment_id, p.payment_date, p.receipt_number,
               " . jcPayNameSql() . " AS member_name,
               COALESCE(b.branch_name, '—') AS branch_name,
               " . jcPayPlanNameSql() . " AS plan_name,
               p.amount, p.adjustment_amount, p.adjustment_reason, p.adjusted_at, p.payment_status,
               CONCAT(au.first_name, ' ', au.last_name) AS adjusted_by_name
        FROM " . jcPayFromSql() . "
        LEFT JOIN branches b ON b.branch_id = " . jcPayBranchCol() . "
        LEFT JOIN membership_plans mp ON p.plan_id = mp.plan_id
        LEFT JOIN users au ON au.user_id = p.adjusted_by
        WHERE p.adjustment_amount <> 0 AND p.payment_status IN ('Completed', 'Pending')
          AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()) . "
        ORDER BY p.payment_date DESC, p.payment_id DESC",
        $date_from, $date_to, $branch_id);
}

function rptTransactionsCount(string $date_from, string $date_to, ?int $branch_id = null): int {
    $row = rptRun("
        SELECT COUNT(*) AS c
        FROM " . jcPayFromSql() . "
        WHERE p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol()),
        $date_from, $date_to, $branch_id, [], 'one');
    return (int)$row['c'];
}

// ═════════════════════════════════════════════════════════════════════════════
// MEMBERSHIP  (member's branch; date-based, see header)
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Renewal = a Completed plan payment in the period from a member who already
 * had an EARLIER Completed plan payment (every later plan payment extends the
 * membership — see brand_ambassador/payments.php verify flow). Nothing in the
 * schema flags a payment as a renewal (payments.notes is free text), so this
 * is derived; it can only UNDER-count, for members whose payment history
 * starts after their sign-up.
 */
function rptRenewalCount(string $date_from, string $date_to, ?int $branch_id = null): int {
    $row = rptRun("
        SELECT COUNT(*) AS c
        FROM payments p
        JOIN members m ON p.member_id = m.member_id
        JOIN users u   ON m.user_id   = u.user_id
        WHERE p.payment_status = 'Completed' AND p.plan_id IS NOT NULL
          AND p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, 'u.branch_id') . "
          AND EXISTS (SELECT 1 FROM payments p2
                      WHERE p2.member_id = p.member_id AND p2.payment_status = 'Completed' AND p2.plan_id IS NOT NULL
                        AND (p2.payment_date < p.payment_date
                             OR (p2.payment_date = p.payment_date AND p2.payment_id < p.payment_id)))",
        $date_from, $date_to, $branch_id, [], 'one');
    return (int)$row['c'];
}

/** New Members, Expired During Period, Active at Period End, Renewals. */
function rptMembershipSummary(string $date_from, string $date_to, ?int $branch_id = null): array {
    $bsql = rptBranchSql($branch_id, 'u.branch_id');
    $row = rptRun("
        SELECT
          COALESCE(SUM(DATE(m.created_at) BETWEEN :df AND :dt AND m.membership_status <> 'Pending'), 0) AS new_members,
          COALESCE(SUM(m.membership_end_date BETWEEN :df AND :dt AND m.membership_status NOT IN ('Pending','Terminated')), 0) AS expired,
          COALESCE(SUM(" . rptActiveAtSql(':dt') . "), 0) AS active_at_end
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        WHERE 1 = 1{$bsql}",
        $date_from, $date_to, $branch_id, [], 'one');
    return [
        'new_members'   => (int)$row['new_members'],
        'expired'       => (int)$row['expired'],
        'active_at_end' => (int)$row['active_at_end'],
        'renewals'      => rptRenewalCount($date_from, $date_to, $branch_id),
    ];
}

/** Members who joined in the period (join date = members.created_at; excludes unapproved Pending). */
function rptNewMembers(string $date_from, string $date_to, ?int $branch_id = null): array {
    return rptRun("
        SELECT m.member_id, m.member_code, CONCAT(u.first_name, ' ', u.last_name) AS member_name,
               COALESCE(b.branch_name, '—') AS branch_name, COALESCE(mp.plan_name, '—') AS plan_name,
               DATE(m.created_at) AS join_date, m.registered_from, m.referral_source, m.referral_source_other
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        LEFT JOIN branches b ON u.branch_id = b.branch_id
        LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
        WHERE DATE(m.created_at) BETWEEN :df AND :dt
          AND m.membership_status <> 'Pending'" . rptBranchSql($branch_id, 'u.branch_id') . "
        ORDER BY m.created_at DESC",
        $date_from, $date_to, $branch_id);
}

/** Memberships whose end date falls within the period. */
function rptExpiredMembers(string $date_from, string $date_to, ?int $branch_id = null): array {
    return rptRun("
        SELECT m.member_id, m.member_code, CONCAT(u.first_name, ' ', u.last_name) AS member_name,
               COALESCE(b.branch_name, '—') AS branch_name, COALESCE(mp.plan_name, '—') AS plan_name,
               m.membership_end_date AS end_date
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        LEFT JOIN branches b ON u.branch_id = b.branch_id
        LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
        WHERE m.membership_end_date BETWEEN :df AND :dt
          AND m.membership_status NOT IN ('Pending','Terminated')" . rptBranchSql($branch_id, 'u.branch_id') . "
        ORDER BY m.membership_end_date ASC, member_name",
        $date_from, $date_to, $branch_id);
}

/** Members active at the period end, by plan (LEFT JOIN: no plan → "No plan"). */
function rptPlanDistribution(string $date_from, string $date_to, ?int $branch_id = null): array {
    return rptRun("
        SELECT mp.plan_id, COALESCE(mp.plan_name, 'No plan') AS plan_name, COUNT(*) AS members
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
        WHERE " . rptActiveAtSql(':dt') . rptBranchSql($branch_id, 'u.branch_id') . "
        GROUP BY mp.plan_id, mp.plan_name
        ORDER BY members DESC",
        $date_from, $date_to, $branch_id);
}

// ═════════════════════════════════════════════════════════════════════════════
// ACQUISITION — "How did you find us?"  (member's branch; the New Members
// population: joined in the period, unapproved Pending excluded)
// ═════════════════════════════════════════════════════════════════════════════

/**
 * New members in the period by their "How did you find us?" answer
 * (members.referral_source, includes/acquisition_sources.php), also split by
 * month and by branch. Every listed answer is always a column, in the fixed
 * order; "Not recorded" (no answer on file) is added last only when someone
 * has it. An unlisted stored value counts as Other. Totals equal the
 * Membership tab's New Members for the same filters.
 *   total, recorded   new members / how many of them have an answer
 *   sources           the columns: listed answers (+ Not recorded)
 *   ranked            listed answers, most members first (ties: list order), Other last — chart + table order
 *   top, social       most common answer (null if none) / Facebook + TikTok + Instagram
 *   by_source         [source => n]
 *   months            [ym => 'Sep 2026'] — every month the period touches
 *   by_month          [ym => ['counts' => [source => n], 'total' => n]]
 *   by_branch         [['branch_name', 'counts' => [source => n], 'total']] — every
 *                     branch, by name; [] when one branch is selected
 *   other_answers     [['answer', 'members']] — what "Other" members wrote, most common first
 */
function rptAcquisition(string $date_from, string $date_to, ?int $branch_id = null): array {
    $rows = rptRun("
        SELECT DATE_FORMAT(m.created_at, '%Y-%m') AS ym, u.branch_id, m.referral_source AS src, COUNT(*) AS n
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        WHERE DATE(m.created_at) BETWEEN :df AND :dt
          AND m.membership_status <> 'Pending'" . rptBranchSql($branch_id, 'u.branch_id') . "
        GROUP BY ym, u.branch_id, m.referral_source",
        $date_from, $date_to, $branch_id);

    $zero = array_fill_keys(JC_ACQUISITION_SOURCES, 0) + [JC_ACQUISITION_NONE => 0];
    $months = [];
    for ($mo = new DateTimeImmutable(substr($date_from, 0, 7) . '-01'); $mo->format('Y-m') <= substr($date_to, 0, 7); $mo = $mo->modify('+1 month')) {
        $months[$mo->format('Y-m')] = $mo->format('M Y');
    }
    $bySource = $zero;
    $byMonth  = array_fill_keys(array_keys($months), ['counts' => $zero, 'total' => 0]);
    $byBranch = [];
    $names    = array_column(rptBranches(), 'branch_name', 'branch_id');
    if (!$branch_id) {
        foreach ($names as $id => $name) { $byBranch[(int)$id] = ['branch_name' => $name, 'counts' => $zero, 'total' => 0]; }
    }
    foreach ($rows as $r) {
        $s = jcAcquisitionBucket($r['src']);
        $n = (int)$r['n'];
        $bySource[$s] += $n;
        if (isset($byMonth[$r['ym']])) { $byMonth[$r['ym']]['counts'][$s] += $n; $byMonth[$r['ym']]['total'] += $n; }
        if (!$branch_id) {
            $key = isset($names[$r['branch_id']]) ? (int)$r['branch_id'] : 0;   // no / unknown branch
            if (!isset($byBranch[$key])) $byBranch[$key] = ['branch_name' => 'No branch', 'counts' => $zero, 'total' => 0];
            $byBranch[$key]['counts'][$s] += $n;
            $byBranch[$key]['total']      += $n;
        }
    }

    $order  = array_flip(JC_ACQUISITION_SOURCES);
    $byRank = function ($a, $b) use ($bySource, $order) { return ($bySource[$b] <=> $bySource[$a]) ?: ($order[$a] <=> $order[$b]); };
    $ranked = array_values(array_diff(JC_ACQUISITION_SOURCES, [JC_ACQUISITION_OTHER]));
    usort($ranked, $byRank);
    $ranked[] = JC_ACQUISITION_OTHER;
    $answers = JC_ACQUISITION_SOURCES;
    usort($answers, $byRank);
    $total = array_sum($bySource);

    $other = rptRun("
        SELECT TRIM(m.referral_source_other) AS answer, COUNT(*) AS members
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        WHERE DATE(m.created_at) BETWEEN :df AND :dt
          AND m.membership_status <> 'Pending'
          AND m.referral_source = 'Other' AND TRIM(COALESCE(m.referral_source_other, '')) <> ''" . rptBranchSql($branch_id, 'u.branch_id') . "
        GROUP BY TRIM(m.referral_source_other)
        ORDER BY members DESC, answer",
        $date_from, $date_to, $branch_id);

    return [
        'total'         => $total,
        'recorded'      => $total - $bySource[JC_ACQUISITION_NONE],
        'sources'       => $bySource[JC_ACQUISITION_NONE] > 0 ? array_merge(JC_ACQUISITION_SOURCES, [JC_ACQUISITION_NONE]) : JC_ACQUISITION_SOURCES,
        'ranked'        => $ranked,
        'top'           => $bySource[$answers[0]] > 0 ? $answers[0] : null,
        'social'        => array_sum(array_intersect_key($bySource, array_flip(JC_ACQUISITION_SOCIAL))),
        'by_source'     => $bySource,
        'months'        => $months,
        'by_month'      => $byMonth,
        'by_branch'     => array_values($byBranch),
        'other_answers' => $other,
    ];
}

// ═════════════════════════════════════════════════════════════════════════════
// ATTENDANCE  (gate's branch for visits; member's branch for "active" members)
// ═════════════════════════════════════════════════════════════════════════════

/** Derived table: one row per member-day with a Granted Entry (first entry time). */
function rptCheckinDaysSql(?int $branch_id): string {
    return "(SELECT a.member_id, DATE(a.access_time) AS d, MIN(a.access_time) AS first_in
             FROM attendance_logs a
             WHERE a.access_type = 'Entry' AND a.status = 'Granted'
               AND a.access_time >= :df AND a.access_time < :dtx" . rptBranchSql($branch_id, 'a.branch_id') . "
             GROUP BY a.member_id, DATE(a.access_time))";
}

/** Total Check-ins, Unique Members, Avg Visits per Active Member, Peak Hour. */
function rptAttendanceSummary(string $date_from, string $date_to, ?int $branch_id = null): array {
    $row = rptRun("SELECT COUNT(*) AS checkins, COUNT(DISTINCT member_id) AS unique_members FROM " . rptCheckinDaysSql($branch_id) . " c",
        $date_from, $date_to, $branch_id, [], 'one');
    $active = rptMembershipSummary($date_from, $date_to, $branch_id)['active_at_end'];
    $peak = rptRun("SELECT HOUR(first_in) AS h, COUNT(*) AS n FROM " . rptCheckinDaysSql($branch_id) . " c GROUP BY h ORDER BY n DESC, h ASC LIMIT 1",
        $date_from, $date_to, $branch_id, [], 'one');
    return [
        'checkins'       => (int)$row['checkins'],
        'unique_members' => (int)$row['unique_members'],
        'active_members' => $active,
        'avg_visits'     => $active > 0 ? (int)$row['checkins'] / $active : null,
        'peak_hour'      => $peak ? (int)$peak['h'] : null,
        'peak_hour_n'    => $peak ? (int)$peak['n'] : 0,
    ];
}

/** Check-ins by weekday, Mon..Sun, zero-filled: [ ['dow'=>'Mon','n'=>..], ... ] */
function rptCheckinsByDow(string $date_from, string $date_to, ?int $branch_id = null): array {
    $rows = rptRun("SELECT WEEKDAY(d) AS wd, COUNT(*) AS n FROM " . rptCheckinDaysSql($branch_id) . " c GROUP BY wd",
        $date_from, $date_to, $branch_id);
    $map = [];
    foreach ($rows as $r) { $map[(int)$r['wd']] = (int)$r['n']; }
    $out = [];
    foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $i => $label) { $out[] = ['dow' => $label, 'n' => $map[$i] ?? 0]; }
    return $out;
}

/**
 * The hour range in which Granted check-ins actually occur in attendance_logs
 * (all time, all branches) — used as the fixed x-axis of the by-hour chart.
 */
function rptCheckinHourRange(): array {
    $r = Database::getInstance()->query("
        SELECT MIN(HOUR(access_time)) AS lo, MAX(HOUR(access_time)) AS hi
        FROM attendance_logs WHERE access_type = 'Entry' AND status = 'Granted'")->single();
    return ($r && $r['lo'] !== null) ? [(int)$r['lo'], (int)$r['hi']] : [6, 22];
}

/** Check-ins by hour of first entry, zero-filled across rptCheckinHourRange(). */
function rptCheckinsByHour(string $date_from, string $date_to, ?int $branch_id = null): array {
    [$lo, $hi] = rptCheckinHourRange();
    $rows = rptRun("SELECT HOUR(first_in) AS h, COUNT(*) AS n FROM " . rptCheckinDaysSql($branch_id) . " c GROUP BY h",
        $date_from, $date_to, $branch_id);
    $map = [];
    foreach ($rows as $r) { $map[(int)$r['h']] = (int)$r['n']; }
    $out = [];
    for ($h = min($lo, $map ? min(array_keys($map)) : $lo); $h <= max($hi, $map ? max(array_keys($map)) : $hi); $h++) {
        $out[] = ['hour' => $h, 'label' => date('g A', mktime($h, 0)), 'n' => $map[$h] ?? 0];
    }
    return $out;
}

/**
 * Members active at the period end (member's branch) with no Granted entry
 * at ANY gate during the period, plus their last visit on/before period end.
 */
function rptActiveNoVisits(string $date_from, string $date_to, ?int $branch_id = null): array {
    return rptRun("
        SELECT m.member_id, m.member_code, CONCAT(u.first_name, ' ', u.last_name) AS member_name,
               COALESCE(b.branch_name, '—') AS branch_name, COALESCE(mp.plan_name, '—') AS plan_name,
               (SELECT MAX(DATE(a2.access_time)) FROM attendance_logs a2
                 WHERE a2.member_id = m.member_id AND a2.access_type = 'Entry' AND a2.status = 'Granted'
                   AND a2.access_time < :dtx) AS last_visit
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        LEFT JOIN branches b ON u.branch_id = b.branch_id
        LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
        WHERE " . rptActiveAtSql(':dt') . rptBranchSql($branch_id, 'u.branch_id') . "
          AND NOT EXISTS (SELECT 1 FROM attendance_logs a
                          WHERE a.member_id = m.member_id AND a.access_type = 'Entry' AND a.status = 'Granted'
                            AND a.access_time >= :df AND a.access_time < :dtx)
        ORDER BY last_visit IS NULL DESC, last_visit ASC, member_name",
        $date_from, $date_to, $branch_id);
}

// ═════════════════════════════════════════════════════════════════════════════
// TRAINERS & SESSIONS  (trainer's branch)
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Sessions dated in the period. Rates are over RESOLVED sessions only
 * (Completed + No-Show + Cancelled); still-scheduled/confirmed and
 * rescheduled sessions are 'unresolved' and reported separately.
 * resolved + unresolved = Total Sessions.
 */
function rptSessionSummary(string $date_from, string $date_to, ?int $branch_id = null): array {
    $row = rptRun("
        SELECT COUNT(*) AS total,
               COALESCE(SUM(s.status IN ('Scheduled','Confirmed')), 0) AS scheduled,
               COALESCE(SUM(s.status = 'Completed'), 0)   AS completed,
               COALESCE(SUM(s.status = 'No-Show'), 0)     AS no_show,
               COALESCE(SUM(s.status = 'Cancelled'), 0)   AS cancelled,
               COALESCE(SUM(s.status = 'Rescheduled'), 0) AS rescheduled
        FROM sessions s
        JOIN trainers t ON s.trainer_id = t.trainer_id
        WHERE s.session_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, 't.branch_id'),
        $date_from, $date_to, $branch_id, [], 'one');
    $total    = (int)$row['total'];
    $resolved = (int)$row['completed'] + (int)$row['no_show'] + (int)$row['cancelled'];
    $pct = function ($n) use ($resolved) { return $resolved > 0 ? 100 * $n / $resolved : null; };
    return [
        'total'           => $total,
        'resolved'        => $resolved,
        'unresolved'      => $total - $resolved,
        'scheduled'       => (int)$row['scheduled'],
        'completed'       => (int)$row['completed'],
        'no_show'         => (int)$row['no_show'],
        'cancelled'       => (int)$row['cancelled'],
        'rescheduled'     => (int)$row['rescheduled'],
        'completion_rate' => $pct((int)$row['completed']),
        'no_show_rate'    => $pct((int)$row['no_show']),
        'cancel_rate'     => $pct((int)$row['cancelled']),
    ];
}

/**
 * Per trainer (in the branch): assigned members active at period end,
 * session outcomes in the period, completion %, and the average session
 * rating given IN THE PERIOD (session_ratings.rated_at, hidden ratings
 * excluded — not the all-time composite score). Lists every active trainer
 * plus any inactive trainer who still had sessions or ratings in the period.
 */
function rptTrainerTable(string $date_from, string $date_to, ?int $branch_id = null): array {
    return rptRun("
        SELECT t.trainer_id, CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name,
               COALESCE(b.branch_name, '—') AS branch_name, t.is_active,
               COALESCE(am.assigned, 0) AS assigned_members,
               COALESCE(ss.total, 0) AS total, COALESCE(ss.scheduled, 0) AS scheduled,
               COALESCE(ss.completed, 0) AS completed, COALESCE(ss.no_show, 0) AS no_show,
               COALESCE(ss.cancelled, 0) AS cancelled, COALESCE(ss.rescheduled, 0) AS rescheduled,
               rt.avg_rating, COALESCE(rt.ratings, 0) AS ratings
        FROM trainers t
        JOIN users tu ON t.user_id = tu.user_id
        LEFT JOIN branches b ON t.branch_id = b.branch_id
        LEFT JOIN (SELECT m.primary_trainer_id AS trainer_id, COUNT(*) AS assigned
                   FROM members m
                   WHERE m.assignment_status = 'Assigned' AND " . rptActiveAtSql(':dt') . "
                   GROUP BY m.primary_trainer_id) am ON am.trainer_id = t.trainer_id
        LEFT JOIN (SELECT s.trainer_id, COUNT(*) AS total,
                          SUM(s.status IN ('Scheduled','Confirmed')) AS scheduled,
                          SUM(s.status = 'Completed') AS completed, SUM(s.status = 'No-Show') AS no_show,
                          SUM(s.status = 'Cancelled') AS cancelled, SUM(s.status = 'Rescheduled') AS rescheduled
                   FROM sessions s WHERE s.session_date BETWEEN :df AND :dt
                   GROUP BY s.trainer_id) ss ON ss.trainer_id = t.trainer_id
        LEFT JOIN (SELECT sr.trainer_id, AVG(sr.rating) AS avg_rating, COUNT(*) AS ratings
                   FROM session_ratings sr
                   WHERE sr.is_hidden = 0 AND sr.rated_at >= :df AND sr.rated_at < :dtx
                   GROUP BY sr.trainer_id) rt ON rt.trainer_id = t.trainer_id
        WHERE (t.is_active = 1 OR ss.total > 0 OR rt.ratings > 0)" . rptBranchSql($branch_id, 't.branch_id') . "
        ORDER BY total DESC, trainer_name",
        $date_from, $date_to, $branch_id);
}

// ═════════════════════════════════════════════════════════════════════════════
// FEEDBACK  (gym side by the MEMBER's branch, trainer side by the TRAINER's
// branch — the rating_admin_api.php feedback_alerts convention). Moderation-
// hidden trainer ratings (session_ratings.is_hidden) are excluded everywhere;
// gym_sentiment has no moderation flag.
// ═════════════════════════════════════════════════════════════════════════════

require_once __DIR__ . '/feedback_intelligence.php';

/** Negative = rating <= 2 OR sentiment_label 'Negative' (same as feedback_alerts). */
define('RPT_NEGATIVE_SQL', "(f.rating <= 2 OR f.sentiment_label = 'Negative')");

/** The period immediately before [$from, $to], same length — for "vs. previous period" narratives. */
function rptPreviousPeriod(string $date_from, string $date_to): array {
    $days = (int)round((strtotime($date_to) - strtotime($date_from)) / 86400) + 1;
    $to   = date('Y-m-d', strtotime($date_from . ' -1 day'));
    $from = date('Y-m-d', strtotime($to . ' -' . ($days - 1) . ' days'));
    return [$from, $to];
}

/** Gym feedback aggregate (fiBuildAggregate shape) — same function BA Reports/FI already use. */
function rptGymFeedbackAggregate(string $date_from, string $date_to, ?int $branch_id = null): array {
    return fiAggregateGymFeedback($date_from, $date_to, $branch_id ?: null);
}

/** Trainer (session-rating) feedback aggregate, trainer's branch, hidden excluded. */
function rptTrainerFeedbackAggregate(string $date_from, string $date_to, ?int $branch_id = null): array {
    $rows = rptRun("
        SELECT sr.rating, sr.member_id, sr.rated_at AS entry_date,
               sr.rating_communication   AS communication,
               sr.rating_professionalism AS professionalism,
               sr.rating_knowledge       AS knowledge,
               sr.rating_motivation      AS motivation,
               sr.rating_effectiveness   AS effectiveness,
               sr.rating_punctuality     AS punctuality,
               sr.rating_safety          AS safety,
               sr.would_recommend, sr.feedback, sr.sentiment_label, sr.sentiment_score,
               sr.emotion_label, sr.emotion_score
        FROM session_ratings sr
        JOIN trainers t ON sr.trainer_id = t.trainer_id
        WHERE sr.is_hidden = 0
          AND sr.rated_at >= :df AND sr.rated_at < :dtx" . rptBranchSql($branch_id, 't.branch_id'),
        $date_from, $date_to, $branch_id);
    return fiBuildAggregate($rows, FI_TRAINER_THEMES, $date_from, $date_to);
}

/**
 * Feedback tab cards + sentiment split. Positive/Negative/Neutral % are over
 * SCORED rows only (sentiment_label set), gym + trainer combined.
 */
function rptFeedbackSummary(string $date_from, string $date_to, ?int $branch_id = null): array {
    $gym = rptGymFeedbackAggregate($date_from, $date_to, $branch_id);
    $tr  = rptTrainerFeedbackAggregate($date_from, $date_to, $branch_id);
    $counts = [];
    foreach (['Positive', 'Neutral', 'Negative'] as $k) { $counts[$k] = (int)$gym['sentiment_counts'][$k] + (int)$tr['sentiment_counts'][$k]; }
    $scored = array_sum($counts);
    $pct = [];
    foreach ($counts as $k => $v) { $pct[$k] = $scored > 0 ? round(100 * $v / $scored, 1) : null; }
    return [
        'avg_gym_rating'     => $gym['avg_rating'],
        'avg_session_rating' => $tr['avg_rating'],
        'gym_responses'      => (int)$gym['volume'],
        'trainer_responses'  => (int)$tr['volume'],
        'responses'          => (int)$gym['volume'] + (int)$tr['volume'],
        'sentiment_counts'   => $counts,
        'sentiment_pct'      => $pct,
        'scored'             => $scored,
        'category_averages'  => $gym['category_averages'],   // "Gym Sentiment by Category" chart
    ];
}

/** Per-trainer feedback in the period (trainer's branch, hidden excluded): ratings, average, positive / neutral / negative. */
function rptTrainerFeedbackTable(string $date_from, string $date_to, ?int $branch_id = null): array {
    return rptRun("
        SELECT t.trainer_id, CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name, t.is_active,
               COUNT(sr.rating_id) AS ratings,
               AVG(sr.rating) AS avg_rating,
               COALESCE(SUM(sr.sentiment_label = 'Positive'), 0) AS pos,
               COALESCE(SUM(sr.sentiment_label = 'Neutral'), 0) AS neu,
               COALESCE(SUM(sr.sentiment_label = 'Negative'), 0) AS neg,
               COALESCE(SUM(sr.sentiment_label IS NOT NULL), 0) AS scored
        FROM trainers t
        JOIN users tu ON t.user_id = tu.user_id
        LEFT JOIN session_ratings sr ON sr.trainer_id = t.trainer_id AND sr.is_hidden = 0
             AND sr.rated_at >= :df AND sr.rated_at < :dtx
        WHERE 1 = 1" . rptBranchSql($branch_id, 't.branch_id') . "
        GROUP BY t.trainer_id, trainer_name, t.is_active
        HAVING t.is_active = 1 OR ratings > 0
        ORDER BY ratings DESC, trainer_name",
        $date_from, $date_to, $branch_id);
}

/**
 * UNION of gym + trainer feedback rows (aliased f.*), period/branch-scoped.
 * Gym check-ins are anonymous to staff: member_name is 'Anonymous member' on every gym
 * row (pages, exports, searches) — includes/gym_feedback.php relays replies to the
 * member without staff learning who wrote. Trainer feedback keeps the member's name.
 */
function rptFeedbackUnionSql(?int $branch_id): string {
    return "(SELECT 'trainer' AS source, sr.rating_id AS id, sr.rated_at AS submitted_at, sr.rating, sr.sentiment_label,
                    sr.emotion_label, sr.feedback, CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name,
                    CONCAT(mu.first_name, ' ', mu.last_name) AS member_name
             FROM session_ratings sr
             JOIN trainers t  ON sr.trainer_id = t.trainer_id
             JOIN users tu    ON t.user_id     = tu.user_id
             JOIN members m   ON sr.member_id  = m.member_id
             JOIN users mu    ON m.user_id     = mu.user_id
             WHERE sr.is_hidden = 0 AND sr.rated_at >= :df AND sr.rated_at < :dtx" . rptBranchSql($branch_id, 't.branch_id') . "
             UNION ALL
             SELECT 'gym' AS source, gs.gym_sentiment_id AS id, gs.created_at AS submitted_at, gs.rating, gs.sentiment_label,
                    gs.emotion_label, gs.feedback, NULL AS trainer_name,
                    'Anonymous member' AS member_name
             FROM gym_sentiment gs
             JOIN members m ON gs.member_id = m.member_id
             JOIN users mu  ON m.user_id    = mu.user_id
             WHERE gs.created_at >= :df AND gs.created_at < :dtx" . rptBranchSql($branch_id, 'mu.branch_id') . ") f";
}

/** Feedback list (newest first). $negativeOnly: rating <= 2 OR sentiment Negative. $limit null = all (export). */
function rptFeedbackList(string $date_from, string $date_to, ?int $branch_id = null, bool $negativeOnly = false, ?int $limit = null, int $offset = 0): array {
    $page  = $limit !== null ? " LIMIT :lim OFFSET :off" : '';
    $extra = $limit !== null ? [':lim' => (int)$limit, ':off' => max(0, (int)$offset)] : [];
    return rptRun("SELECT f.*, " . RPT_NEGATIVE_SQL . " AS is_negative FROM " . rptFeedbackUnionSql($branch_id)
        . ($negativeOnly ? " WHERE " . RPT_NEGATIVE_SQL : '') . " ORDER BY f.submitted_at DESC, f.source, f.id DESC{$page}",
        $date_from, $date_to, $branch_id, $extra);
}

function rptFeedbackCount(string $date_from, string $date_to, ?int $branch_id = null, bool $negativeOnly = false): int {
    $row = rptRun("SELECT COUNT(*) AS c FROM " . rptFeedbackUnionSql($branch_id) . ($negativeOnly ? " WHERE " . RPT_NEGATIVE_SQL : ''),
        $date_from, $date_to, $branch_id, [], 'one');
    return (int)$row['c'];
}

/** Negative feedback count — the BA dashboard tile uses this same function so tile = list. */
function rptNegativeFeedbackCount(string $date_from, string $date_to, ?int $branch_id = null): int {
    return rptFeedbackCount($date_from, $date_to, $branch_id, true);
}

/**
 * ML Insights for the period — the on-screen version of the old BA export's
 * "ML Insights" sheet: gym + trainer sentiment snapshots with their
 * template narratives (vs. the previous period of equal length), recurring
 * praised/flagged themes, the dominant detected mood, suggested actions, and
 * how many rows the ML service hasn't scored yet.
 */
function rptMlInsights(string $date_from, string $date_to, ?int $branch_id = null): array {
    [$pf, $pt] = rptPreviousPeriod($date_from, $date_to);
    $gym   = rptGymFeedbackAggregate($date_from, $date_to, $branch_id);
    $tr    = rptTrainerFeedbackAggregate($date_from, $date_to, $branch_id);
    $gymP  = rptGymFeedbackAggregate($pf, $pt, $branch_id);
    $trP   = rptTrainerFeedbackAggregate($pf, $pt, $branch_id);
    $scope = $branch_id ? 'This branch' : 'The gym';

    $themes = [];
    foreach ([['Gym', $gym], ['Trainers', $tr]] as [$where, $agg]) {
        foreach (array_slice($agg['recurring_compliments'], 0, 5) as $it) { $themes[] = ['type' => 'Praised', 'where' => $where] + $it; }
        foreach (array_slice($agg['recurring_complaints'], 0, 5) as $it)  { $themes[] = ['type' => 'Flagged', 'where' => $where] + $it; }
    }

    $emotions = $gym['emotion_distribution'];
    foreach ($tr['emotion_distribution'] as $k => $v) { $emotions[$k] = ($emotions[$k] ?? 0) + $v; }
    $mood = null;
    if ($emotions) {
        arsort($emotions);
        $top = array_key_first($emotions);
        $mood = ['label' => FI_EMOTION_BASE_LABEL[$top] ?? ucfirst($top), 'share' => round(100 * $emotions[$top] / array_sum($emotions)), 'detected' => array_sum($emotions)];
    }

    $pending = rptRun("SELECT
            (SELECT COUNT(*) FROM gym_sentiment gs JOIN members m ON gs.member_id = m.member_id JOIN users mu ON m.user_id = mu.user_id
              WHERE gs.sentiment_run_at IS NULL AND gs.created_at >= :df AND gs.created_at < :dtx" . rptBranchSql($branch_id, 'mu.branch_id') . ") AS gym,
            (SELECT COUNT(*) FROM session_ratings sr JOIN trainers t ON sr.trainer_id = t.trainer_id
              WHERE sr.sentiment_run_at IS NULL AND sr.is_hidden = 0 AND sr.rated_at >= :df AND sr.rated_at < :dtx" . rptBranchSql($branch_id, 't.branch_id') . ") AS trainer",
        $date_from, $date_to, $branch_id, [], 'one');

    return [
        'previous_period' => [$pf, $pt],
        'gym'          => $gym,
        'trainer'      => $tr,
        'gym_text'     => fiGenerateSummaryText($gym, $scope, $gymP),
        'trainer_text' => fiGenerateSummaryText($tr, $branch_id ? "This branch's trainers" : 'Trainers', $trP),
        'themes'       => $themes,
        'mood'         => $mood,
        'actions'      => array_slice(array_values(array_unique(array_merge(fiGenerateRecommendations($gym), fiGenerateRecommendations($tr)))), 0, 6),
        'pending'      => (int)$pending['gym'] + (int)$pending['trainer'],
    ];
}

// ═════════════════════════════════════════════════════════════════════════════
// PERSONAL TRAINING  (PT packages — includes/pt_packages.php; member's branch)
// ═════════════════════════════════════════════════════════════════════════════

/**
 * PT packages sold in the period (payments of category 'PT Package'):
 *   summary  sold (completed), sessions (sold), used (of those), total (₱ completed), pending (awaiting verification)
 *   packages one row per package: package_name, sessions_total, sold, total
 *   trainers one row per trainer: trainer_id, trainer_name, packages, sessions, used, total — most revenue first
 * Their revenue is also the "PT packages" line of rptRevenueByPlan(). Empty before the price-list schema exists.
 */
function rptPtSales(string $date_from, string $date_to, ?int $branch_id = null): array {
    require_once __DIR__ . '/plan_pricing.php';
    $out = ['summary' => ['sold' => 0, 'sessions' => 0, 'used' => 0, 'total' => 0.0, 'pending' => 0], 'packages' => [], 'trainers' => [], 'ready' => jcPricingReady()];
    if (!$out['ready']) return $out;
    $from   = jcPayFromSql() . " JOIN member_pt_packages mpp ON mpp.payment_id = p.payment_id";
    $where  = "p.payment_date BETWEEN :df AND :dt" . rptBranchSql($branch_id, jcPayBranchCol());
    $sum = rptRun("
        SELECT COALESCE(SUM(p.payment_status = 'Completed'), 0)                                AS sold,
               COALESCE(SUM(CASE WHEN p.payment_status = 'Completed' THEN mpp.sessions_total END), 0) AS sessions,
               COALESCE(SUM(CASE WHEN p.payment_status = 'Completed' THEN mpp.sessions_used END), 0)  AS used,
               COALESCE(SUM(CASE WHEN p.payment_status = 'Completed' THEN p.amount END), 0)    AS total,
               COALESCE(SUM(p.payment_status = 'Pending'), 0)                                  AS pending
        FROM {$from} WHERE {$where}", $date_from, $date_to, $branch_id, [], 'one');
    $out['summary'] = ['sold' => (int)$sum['sold'], 'sessions' => (int)$sum['sessions'], 'used' => (int)$sum['used'],
                       'total' => (float)$sum['total'], 'pending' => (int)$sum['pending']];
    $out['packages'] = rptRun("
        SELECT mpp.package_name, mpp.sessions_total, COUNT(*) AS sold, COALESCE(SUM(p.amount), 0) AS total
        FROM {$from}
        WHERE p.payment_status = 'Completed' AND {$where}
        GROUP BY mpp.package_name, mpp.sessions_total
        ORDER BY mpp.sessions_total ASC, mpp.package_name", $date_from, $date_to, $branch_id);
    $out['trainers'] = rptRun("
        SELECT mpp.trainer_id, COALESCE(NULLIF(TRIM(CONCAT(tu.first_name, ' ', tu.last_name)), ''), 'No trainer') AS trainer_name,
               COUNT(*) AS packages, COALESCE(SUM(mpp.sessions_total), 0) AS sessions,
               COALESCE(SUM(mpp.sessions_used), 0) AS used, COALESCE(SUM(p.amount), 0) AS total
        FROM {$from}
        LEFT JOIN trainers t ON t.trainer_id = mpp.trainer_id
        LEFT JOIN users tu ON tu.user_id = t.user_id
        WHERE p.payment_status = 'Completed' AND {$where}
        GROUP BY mpp.trainer_id, trainer_name
        ORDER BY total DESC, trainer_name", $date_from, $date_to, $branch_id);
    return $out;
}

} // function_exists guard