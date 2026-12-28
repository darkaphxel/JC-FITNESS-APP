<?php
// ============================================
// PROJECT MANAGER DASHBOARD CONTENT
// Real-time, all-branch view: "How is the gym doing right now, and what
// needs attention?" No date filters by design — trends live in Analytics,
// period figures in Reports.
// All data sourced from live database — no hardcoded values
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/trainer_performance_functions.php'; // getCoverageGapCount()
require_once '../includes/feedback_intelligence.php';         // fiTrendSeries() / fiTrendDirection()
require_once '../includes/ui.php';
require_once '../includes/rental_payments.php';               // venue rentals: jcRentalReady(), payments with their branch
require_once '../includes/dashboard_metrics.php';             // dm*(): the definitions shared with the BA dashboard
require_once '../includes/membership_upkeep.php';             // ended memberships → Expired, once a day

// Ensure $auth is defined (included file may expose an Auth class/instance)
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
$db      = Database::getInstance();
$pdo     = $db->getConnection();   // raw PDO for LIMIT/OFFSET binding
// Ensure $session is defined (included file may expose a Session class/instance)
if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        $session = new Session();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Session service unavailable.');
    }
}
$auth->requireRole(['project_manager']);
jcMembershipStatusUpkeep();   // so Active members here = Members › Active (status and end date agree)

$user_id   = $session->getUserId();
$user_name = $session->getUserName();

$db = Database::getInstance();

// ── Needs Attention tile ────────────────────────────────────────────────────
// Neutral at 0; $t['severity'] ('red'|'amber') colors it once count > 0.
// Rendered as an <a> only when $t['load'] = [url, title] names a PM page to
// act on — otherwise a plain, non-clickable <div> (optionally with $t['tag']).
function pm_attn_tile(array $t) {
    // .jc-stat tile: neutral at 0; warning (amber) / brand (red) once count > 0
    $count = (int)$t['count'];
    return jcStat([
        'icon' => $t['icon'], 'label' => $t['label'], 'value' => number_format($count),
        'variant' => $count > 0 ? ($t['severity'] === 'red' ? 'brand' : 'warning') : 'neutral',
        'sub' => $t['sub'] ?? ($t['tag'] ?? ''),
        'onclick' => !empty($t['load']) ? sprintf("loadContent(%s,%s); return false;", json_encode($t['load'][0]), json_encode($t['load'][1])) : '',
    ]);
}

$scope_title = 'This dashboard always shows every branch combined — use Reports or Analytics to scope to one branch.';

// ═══ ROW 1 — TODAY AT A GLANCE ═════════════════════════════════════════════

// excludePending=true — Pending registrations aren't approved members yet;
// reviewing them is a Brand Ambassador task, not this (PM) dashboard's.
$stats = getDashboardStats(null, true);

// Today's gate activity (includes/dashboard_metrics.php — the same definitions as the BA
// dashboard, so this equals the branches added up). Only Granted taps count: a denied tap
// is logged as an Entry but the person never got in. Check-ins = unique members (stepping
// out and back in is one check-in); Currently in gym = members whose latest tap today is
// an Entry (a re-entry counts once, a tap-out always closes the visit).
$today_checkins   = dmCheckinsToday(null);
$currently_in_gym = dmCurrentlyIn(null);

// Sessions today — Rescheduled is counted in the total only. 'Confirmed' is
// an upcoming session too, so it's reported under "scheduled".
$sess = $db->query("
    SELECT COUNT(*) AS total,
           COALESCE(SUM(status IN ('Scheduled','Confirmed')), 0) AS scheduled,
           COALESCE(SUM(status = 'Completed'), 0) AS completed,
           COALESCE(SUM(status = 'No-Show'), 0)   AS no_show,
           COALESCE(SUM(status = 'Cancelled'), 0) AS cancelled
    FROM sessions
    WHERE session_date = CURDATE()
")->single();

$rev_today = dmRevenueTotal(null, date('Y-m-d'), date('Y-m-d'));

$new_this_week = (int)($db->query("
    SELECT COUNT(*) AS cnt FROM members
    WHERE YEARWEEK(created_at, 1) = YEARWEEK(CURDATE(), 1)
      AND membership_status != 'Pending'
")->single()['cnt'] ?? 0);
$week_start_label = date('D, M j', strtotime('monday this week'));

// ═══ ROW 2 — REVENUE HERO ══════════════════════════════════════════════════
// includes/dashboard_metrics.php — the BA dashboard's definitions, every branch:
// this month to today (= Payments "This month"), split by what was paid for
// (memberships / PT packages / venue rentals — the parts add up to the total),
// compared with the same days of last month (a whole month against a part of one
// would always look like a drop early in the month).
$split          = dmRevenueSplit(null, date('Y-m'));
$this_month_rev = $split['total'];
$vsLast         = dmRevenueVsLastMonth(null, $this_month_rev);
$revenue_growth_pct = $vsLast['pct'];

// ── Explicit period labels (used instead of vague "this/last month") ──
$this_month_short = date('M Y');
$period_label     = rptDateRangeLabel($split['from'], $split['to']);

// ── Last 6 months, zero-filled (a month without payments is a 0, not a missing point) ──
$heroMonths = dmRevenueMonths(null, 6);
$heroRange  = date('M', strtotime(array_key_first($heroMonths) . '-01')) . ' – ' . date('M Y');

// ═══ ROW 3 — NEEDS ATTENTION ═══════════════════════════════════════════════

// Payments awaiting verification — same definition as payments.php's own
// "Pending Payments" card (all Pending, no date window).
$pending_pay = $db->query("
    SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS amt
    FROM payments WHERE payment_status = 'Pending'
")->single();

// Negative feedback, last 7 calendar days (today + the 6 days before), all
// branches — the SAME function the BA dashboard tile uses (rating <= 2 OR
// sentiment Negative; hidden trainer ratings excluded).
require_once '../includes/report_functions.php';
$neg_from = date('Y-m-d', strtotime('-6 days')); $neg_to = date('Y-m-d');
$neg_alerts_7d = rptNegativeFeedbackCount($neg_from, $neg_to, null);
// Split by source so the tile opens the page holding most of them (Gym / Trainer
// Sentiment), pre-filtered to the same 7 days and fs=alert (the same predicate).
$neg_split = ['gym' => 0, 'trainer' => 0];
foreach (rptRun("SELECT f.source, COUNT(*) AS c FROM " . rptFeedbackUnionSql(null) . " WHERE " . RPT_NEGATIVE_SQL . " GROUP BY f.source", $neg_from, $neg_to, null) as $r) {
    $neg_split[$r['source']] = (int)$r['c'];
}
$neg_page = $neg_split['trainer'] > $neg_split['gym'] ? ['trainer_sentiment.php', 'Trainer Sentiment'] : ['gym_sentiment.php', 'Gym Sentiment'];

// Suspicious ratings — same population as ?action=suspicious_queue (no time
// window). The tile's count is the unreviewed subset (what the Suspicious
// Queue tab badges); the sub-label shows every flagged row.
$susp = $db->query("
    SELECT COUNT(*) AS total, COALESCE(SUM(reviewed_at IS NULL), 0) AS unreviewed,
           COALESCE(SUM(reviewed_at IS NULL AND src = 'gym'), 0) AS unreviewed_gym FROM (
        SELECT 'trainer' AS src, sr.suspicious_reviewed_at AS reviewed_at
        FROM session_ratings sr
        JOIN members m  ON sr.member_id  = m.member_id
        JOIN users u    ON m.user_id     = u.user_id
        JOIN trainers t ON sr.trainer_id = t.trainer_id
        JOIN users tu   ON t.user_id     = tu.user_id
        WHERE sr.is_suspicious = 1
        UNION ALL
        SELECT 'gym' AS src, gs.suspicious_reviewed_at AS reviewed_at
        FROM gym_sentiment gs
        JOIN members m ON gs.member_id = m.member_id
        JOIN users u   ON m.user_id    = u.user_id
        WHERE gs.is_suspicious = 1
    ) s
")->single();

// Trainer coverage gap — the one canonical definition (trainer_performance_functions.php).
$coverage_gap = getCoverageGapCount(null);

// Brand Ambassador queues — shown for awareness, not actionable from PM.
$pending_members_count = count(getPendingMembers());
$pending_timeoff = (int)($db->query("
    SELECT COUNT(*) AS cnt FROM trainer_timeoff_requests WHERE status = 'Pending'
")->single()['cnt'] ?? 0);

$attn_tiles = [
    [
        'count' => (int)($pending_pay['cnt'] ?? 0), 'severity' => 'amber', 'icon' => 'fa-receipt',
        'label' => 'Payments pending verification',
        'sub'   => '₱' . number_format((float)($pending_pay['amt'] ?? 0)) . ' awaiting review',
        'load'  => ['payments.php?status=Pending&date_from=&date_to=', 'Payments'],
    ],
    [
        'count' => $neg_alerts_7d, 'severity' => 'red', 'icon' => 'fa-face-frown',
        'label' => 'Negative feedback alerts',
        'sub'   => 'Last 7 days · ' . number_format($neg_split['gym']) . ' gym · ' . number_format($neg_split['trainer']) . ' trainer',
        'load'  => [$neg_page[0] . '?' . http_build_query(['range' => 'custom', 'from' => $neg_from, 'to' => $neg_to, 'fs' => 'alert']), $neg_page[1]],
    ],
    [
        'count' => (int)($susp['unreviewed'] ?? 0), 'severity' => 'red', 'icon' => 'fa-shield-halved',
        'label' => 'Suspicious ratings awaiting review', 'sub' => number_format((int)($susp['total'] ?? 0)) . ' flagged in total',
        // whichever page holds more of the unreviewed items (gym on a tie), scrolled to its flagged queue
        'load'  => (int)($susp['unreviewed'] ?? 0) > 2 * (int)($susp['unreviewed_gym'] ?? 0)
            ? ['trainer_sentiment.php?focus=flagged', 'Trainer Sentiment'] : ['gym_sentiment.php?focus=flagged', 'Gym Sentiment'],
    ],
    [
        'count' => $coverage_gap, 'severity' => 'amber', 'icon' => 'fa-user-slash',
        'label' => 'Trainer coverage gap', 'sub' => 'Members with personal training but no trainer',
    ],
    [
        'count' => $pending_members_count, 'severity' => 'amber', 'icon' => 'fa-user-clock',
        'label' => 'Members pending approval', 'tag' => 'Handled by Club Admin',
    ],
    [
        'count' => $pending_timeoff, 'severity' => 'amber', 'icon' => 'fa-calendar-xmark',
        'label' => 'Trainer time-off requests', 'tag' => 'Handled by Club Admin',
    ],
];

// ═══ ROW 4 — BRANCH COMPARISON ═════════════════════════════════════════════
// Base columns from vw_branch_performance. Check-ins use the same definition
// as Row 1 (unique Granted entries) instead of the view's today_attendance,
// which counts every gate row including exits and denied taps.
$branches = $db->query("SELECT * FROM vw_branch_performance ORDER BY branch_name")->resultSet();

$branchCheckins = [];
foreach ($db->query("
    SELECT branch_id, COUNT(DISTINCT member_id) AS cnt
    FROM attendance_logs
    WHERE access_type = 'Entry' AND status = 'Granted'
      AND access_time >= CURDATE() AND access_time < CURDATE() + INTERVAL 1 DAY
    GROUP BY branch_id
")->resultSet() as $r) { $branchCheckins[(int)$r['branch_id']] = (int)$r['cnt']; }

$branchExpiring = [];
foreach ($db->query("
    SELECT u.branch_id, COUNT(*) AS cnt
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    WHERE m.membership_status = 'Active'
      AND m.membership_end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
    GROUP BY u.branch_id
")->resultSet() as $r) { $branchExpiring[(int)$r['branch_id']] = (int)$r['cnt']; }

// Revenue this month per branch — the hero's definition (Completed, this month to today, so the
// column adds up to the hero) instead of the view's monthly_revenue, which sums every status,
// matches the month of ANY year, and misses venue rentals. A rental counts under its booking's branch.
$branchMonthRev = [];
foreach ($db->query("
    SELECT " . jcPayBranchCol() . " AS branch_id, COALESCE(SUM(p.amount), 0) AS total
    FROM " . jcPayFromSql() . "
    WHERE p.payment_status = 'Completed'
      AND p.payment_date BETWEEN :mfrom AND :mto
    GROUP BY " . jcPayBranchCol() . "
")->bind(':mfrom', $split['from'])->bind(':mto', $split['to'])->resultSet() as $r) { $branchMonthRev[(int)$r['branch_id']] = (float)$r['total']; }

foreach ($branches as &$b) {
    $b['checkins_today']  = $branchCheckins[(int)$b['branch_id']] ?? 0;
    $b['expiring_7d']     = $branchExpiring[(int)$b['branch_id']] ?? 0;
    $b['monthly_revenue'] = $branchMonthRev[(int)$b['branch_id']] ?? 0;
}
unset($b);

// ═══ ROW 5 — EXPIRING SOON + SENTIMENT SNAPSHOT ════════════════════════════
$expiring = $db->query("
    SELECT m.member_id, u.first_name, u.last_name, u.email, b.branch_name, mp.plan_name,
           m.membership_end_date,
           DATEDIFF(m.membership_end_date, CURDATE()) AS days_left
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    JOIN branches b ON u.branch_id = b.branch_id
    LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
    WHERE m.membership_status = 'Active'
      AND m.membership_end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
    ORDER BY m.membership_end_date, u.last_name, u.first_name
")->resultSet();

// Overall Gym Satisfaction — the same call Feedback Intelligence's Overview
// KPI makes (rating_admin_api.php ?action=gym_trend&granularity=week&periods=4,
// all branches): latest weekly bucket's average rating + direction.
$gymSatSeries = fiTrendSeries('gym_sentiment', 'week', 4, null, null);
$gymSatLast   = $gymSatSeries ? $gymSatSeries[count($gymSatSeries) - 1] : null;
$gymSatDir    = fiTrendDirection($gymSatSeries, 'avg_rating')['direction'] ?? 'flat';

// Positive / Neutral / Negative — live, last 30 days. Percentages are over
// scored rows only (sentiment_label set); the total shown is every response.
$sentiRows = $db->query("
    SELECT sentiment_label, COUNT(*) AS cnt
    FROM gym_sentiment
    WHERE created_at >= CURDATE() - INTERVAL 30 DAY
    GROUP BY sentiment_label
")->resultSet();
$senti = ['Positive' => 0, 'Neutral' => 0, 'Negative' => 0];
$senti_total = 0;
foreach ($sentiRows as $r) {
    $senti_total += (int)$r['cnt'];
    if ($r['sentiment_label'] !== null && isset($senti[$r['sentiment_label']])) {
        $senti[$r['sentiment_label']] = (int)$r['cnt'];
    }
}
$senti_scored = array_sum($senti);
$senti_pct = [];
foreach ($senti as $k => $v) {
    $senti_pct[$k] = $senti_scored > 0 ? round(100 * $v / $senti_scored, 1) : 0;
}

// Verdict — most recent gym-scope summary that actually has sentiment data.
// sentiment_pct is JSON text; a summary generated with no scored reviews
// stores JSON nulls, and JSON_EXTRACT() of a JSON null is NOT SQL NULL
// (IS NOT NULL would wrongly accept it) — JSON_TYPE() reports it as 'NULL'.
$verdictRow = $db->query("
    SELECT period_type, period_start, verdict, verdict_note, summary_text
    FROM ai_feedback_summaries
    WHERE scope = 'gym'
      AND JSON_VALID(sentiment_pct)
      AND (   JSON_TYPE(JSON_EXTRACT(sentiment_pct, '$.Positive')) <> 'NULL'
           OR JSON_TYPE(JSON_EXTRACT(sentiment_pct, '$.Neutral'))  <> 'NULL'
           OR JSON_TYPE(JSON_EXTRACT(sentiment_pct, '$.Negative')) <> 'NULL')
    ORDER BY period_start DESC, generated_at DESC
    LIMIT 1
")->single();

$verdictMeta = [
    'action'  => ['icon' => 'fa-triangle-exclamation', 'label' => 'Action recommended'],
    'monitor' => ['icon' => 'fa-eye',                  'label' => 'Monitor'],
    'ok'      => ['icon' => 'fa-circle-check',         'label' => 'No action needed'],
];
$verdictPeriod = '';
if ($verdictRow) {
    $ps = strtotime($verdictRow['period_start']);
    switch ($verdictRow['period_type']) {
        case 'week':    $verdictPeriod = 'Week of ' . date('M j, Y', $ps); break;
        case 'quarter': $verdictPeriod = 'Q' . ceil(date('n', $ps) / 3) . ' ' . date('Y', $ps); break;
        case 'year':    $verdictPeriod = date('Y', $ps); break;
        default:        $verdictPeriod = date('M Y', $ps);
    }
    $verdictPeriod .= ' summary';
}

// ═══ ROW 6 — DAILY REVENUE, LAST 30 DAYS (zero-filled) ═════════════════════
$daily30Raw = $db->query("
    SELECT payment_date, COALESCE(SUM(amount), 0) AS total
    FROM payments
    WHERE payment_status = 'Completed'
      AND payment_date >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
      AND payment_date <= CURDATE()
    GROUP BY payment_date
")->resultSet();
$daily30Map = [];
foreach ($daily30Raw as $r) { $daily30Map[$r['payment_date']] = (float)$r['total']; }
$daily30 = [];
for ($i = 29; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-{$i} days"));
    $daily30[] = ['date' => $d, 'total' => $daily30Map[$d] ?? 0];
}

?>
<div class="jc-page">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Dashboard</h2>
            <p class="jc-page-sub" title="<?= jcE($scope_title) ?>">Live · all branches combined · <?= jcE(date('D, M j')) ?></p>
        </div>
    </div>

    <!-- ══ Today at a glance ══ -->
    <section>
        <p class="jc-section-label">Today at a glance</p>
        <div class="jc-stat-grid jc-stat-grid--3">
            <?= jcStat(['icon' => 'fa-right-to-bracket', 'label' => 'Currently in gym', 'value' => number_format($currently_in_gym), 'variant' => 'info', 'sub' => 'Tapped in today, not out yet']) ?>
            <?= jcStat(['icon' => 'fa-clipboard-check', 'label' => 'Check-ins today', 'value' => number_format($today_checkins), 'variant' => 'neutral', 'sub' => 'Unique members checked in']) ?>
            <?= jcStat(['icon' => 'fa-calendar-check', 'label' => 'Sessions today', 'value' => number_format((int)($sess['total'] ?? 0)), 'variant' => 'neutral',
                        'sub' => number_format((int)$sess['scheduled']) . ' scheduled · ' . number_format((int)$sess['completed']) . ' completed · ' . number_format((int)$sess['no_show']) . ' no-show · ' . number_format((int)$sess['cancelled']) . ' cancelled']) ?>
            <?= jcStat(['icon' => 'fa-peso-sign', 'label' => 'Revenue today', 'value' => jcE(jcMoney($rev_today)), 'variant' => 'success', 'sub' => 'Completed payments only']) ?>
            <?= jcStat(['icon' => 'fa-user-plus', 'label' => 'New members this week', 'value' => number_format($new_this_week), 'variant' => 'neutral', 'sub' => 'Since ' . $week_start_label]) ?>
            <?= jcStat(['icon' => 'fa-users', 'label' => 'Active members', 'value' => number_format($stats['active_members']), 'variant' => 'neutral',
                        'sub' => 'of ' . number_format($stats['total_members']) . ' total · ' . round(($stats['active_members'] / max($stats['total_members'], 1)) * 100) . '%',
                        'href' => 'members.php?status=Active', 'attrs' => 'data-jc-nav']) ?>
        </div>
    </section>

    <!-- ══ Revenue this month (number block + 6-month sparkline) ══ -->
    <section class="jc-card">
        <div class="jc-card-header"><div class="jc-card-heading">
            <h3 class="jc-card-title">Revenue this month</h3>
            <p class="jc-card-sub"><?= jcE($period_label) ?> · all branches · completed payments</p>
        </div></div>
        <div class="jc-card-body jc-hero">
            <div>
                <div class="jc-hero-value"><?= jcE(jcMoney($this_month_rev)) ?></div>
                <div class="jc-stat-foot">
                    <?php if ($revenue_growth_pct === null): ?>
                    <span class="jc-delta jc-delta--flat"><i class="fa-solid fa-minus" aria-hidden="true"></i>Nothing to compare</span>
                    <span>with <?= jcE($vsLast['label']) ?></span>
                    <?php else: ?>
                    <span class="jc-delta jc-delta--<?= $revenue_growth_pct >= 0 ? 'up' : 'down' ?>"><i class="fa-solid fa-arrow-<?= $revenue_growth_pct >= 0 ? 'up' : 'down' ?>" aria-hidden="true"></i><?= ($revenue_growth_pct >= 0 ? '+' : '') . $revenue_growth_pct ?>%</span>
                    <span title="<?= jcE(jcMoney($vsLast['prev'])) ?>">vs <?= jcE($vsLast['label']) ?></span>
                    <?php endif; ?>
                </div>
                <dl class="jc-hero-split">
                    <div><dt>Memberships</dt><dd><?= jcE(jcMoney($split['membership'])) ?></dd></div>
                    <?php if (dmPtReady() || $split['pt'] > 0): ?><div><dt>PT packages</dt><dd><?= jcE(jcMoney($split['pt'])) ?></dd></div><?php endif; ?>
                    <?php if (jcRentalReady()): ?><div><dt>Venue rentals</dt><dd><?= jcE(jcMoney($split['rental'])) ?></dd></div><?php endif; ?>
                </dl>
            </div>
            <div>
                <?php $heroSparkValues = array_values($heroMonths); ?>
                <?= jcSparkline($heroSparkValues, ['id' => 'pmHeroRevenue', 'width' => 480, 'height' => 64, 'label' => 'Completed revenue per month, ' . $heroRange,
                                                  'labels' => array_map(function ($v) { return jcMoneyCompact($v); }, $heroSparkValues)]) ?>
                <p class="jc-hero-caption"><?= jcE($heroRange) ?></p>
            </div>
        </div>
    </section>

    <!-- ══ Needs attention ══ -->
    <section>
        <p class="jc-section-label">Needs attention</p>
        <div class="jc-stat-grid jc-stat-grid--3">
            <?php foreach ($attn_tiles as $t) { echo pm_attn_tile($t); } ?>
        </div>
    </section>

    <!-- ══ Branch comparison ══ -->
    <section class="jc-card">
        <div class="jc-card-header">
            <div class="jc-card-heading">
                <h3 class="jc-card-title">Branch comparison</h3>
                <p class="jc-card-sub">Today · <?= jcE($this_month_short) ?> revenue</p>
            </div>
            <div class="jc-card-actions"><a href="branches.php" class="jc-btn jc-btn--ghost jc-btn--sm" data-jc-nav>View all</a></div>
        </div>
        <div class="jc-table-wrap">
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): % = share of the width — the five figures get equal columns */ ?>
            <table class="jc-table jc-table--fixed" style="--jc-table-min: 840px">
                <thead><tr>
                    <th style="width:85%">Branch</th><th class="jc-num" style="width:60%">Active members</th><th class="jc-num" data-priority="mid" style="width:60%">Trainers</th>
                    <th class="jc-num" style="width:60%">Check-ins today</th><th class="jc-num" style="width:60%">Revenue · <?= jcE($this_month_short) ?></th><th class="jc-num" style="width:60%">Expiring ≤ 7 days</th>
                </tr></thead>
                <tbody>
                <?php if (empty($branches)): echo jcEmptyRow(6, 'No branches found', '', 'fa-building');
                else: foreach ($branches as $b): $exp = (int)$b['expiring_7d']; ?>
                    <tr>
                        <td><?= jcE($b['branch_name']) ?></td>
                        <td class="jc-num"><?= number_format($b['active_members']) ?></td>
                        <td class="jc-num" data-priority="mid"><?= number_format($b['total_trainers']) ?></td>
                        <td class="jc-num"><?= number_format((int)$b['checkins_today']) ?></td>
                        <td class="jc-num"><?= jcE(jcMoney($b['monthly_revenue'])) ?></td>
                        <td class="jc-num"><?= $exp > 0 ? '<span class="jc-badge jc-badge--warning jc-badge--nodot">' . number_format($exp) . '</span>' : '0' ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
                <?php if (!empty($branches)): ?>
                <tfoot><tr>
                    <td>Totals</td>
                    <td class="jc-num"><?= number_format(array_sum(array_column($branches, 'active_members'))) ?></td>
                    <td class="jc-num" data-priority="mid"><?= number_format(array_sum(array_column($branches, 'total_trainers'))) ?></td>
                    <td class="jc-num"><?= number_format(array_sum(array_column($branches, 'checkins_today'))) ?></td>
                    <td class="jc-num"><?= jcE(jcMoney(array_sum(array_column($branches, 'monthly_revenue')))) ?></td>
                    <td class="jc-num"><?= number_format(array_sum(array_column($branches, 'expiring_7d'))) ?></td>
                </tr></tfoot>
                <?php endif; ?>
            </table>
        </div>
    </section>

    <div class="jc-grid-2 jc-grid-2--xxl">
        <!-- ══ Expiring soon ══ -->
        <section class="jc-card jc-table-card">
            <?= jcTableToolbar(['title' => 'Expiring soon', 'count' => count($expiring), 'noun' => 'member', 'placeholder' => 'Search members…']) ?>
            <div class="jc-table-wrap">
                <?php /* Half-width card: plan + branch share one two-line column so nothing wraps */ ?>
                <table class="jc-table jc-table--fixed" data-jc-table data-per-page="5" id="pmExpiringTable" data-empty-title="Nothing expiring" data-empty-text="No memberships end in the next 7 days." data-empty-icon="fa-hourglass-half" style="--jc-table-min: 520px">
                    <thead><tr><th style="width:100%">Member</th><th style="width:82%">Membership</th><th style="width:80px">Ends</th><th class="jc-num" style="width:112px">Days left</th></tr></thead>
                    <tbody>
                    <?php foreach ($expiring as $m): $days = (int)$m['days_left']; ?>
                        <tr>
                            <td><div class="jc-cell-primary">
                                <span class="jc-avatar"><?= jcE(jcInitials($m['first_name'], $m['last_name'])) ?></span>
                                <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($m['first_name'] . ' ' . $m['last_name']) ?></div><div class="jc-cell-sub jc-truncate" title="<?= jcE($m['email']) ?>"><?= jcE($m['email']) ?></div></div>
                            </div></td>
                            <td><div class="jc-cell-name"><?= jcE($m['plan_name'] ?? '—') ?></div><div class="jc-cell-sub"><?= jcE($m['branch_name']) ?></div></td>
                            <td class="jc-nowrap" data-sort="<?= jcE($m['membership_end_date']) ?>"><?= jcE(date('M j', strtotime($m['membership_end_date']))) ?></td>
                            <td class="jc-num" data-sort="<?= $days ?>"><span class="jc-badge jc-badge--<?= $days <= 2 ? 'danger' : ($days <= 4 ? 'warning' : 'neutral') ?> jc-badge--nodot"><?= $days === 0 ? 'Today' : $days . 'd' ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ══ Member sentiment ══ -->
        <section class="jc-card">
            <div class="jc-card-header">
                <div class="jc-card-heading"><h3 class="jc-card-title">Member sentiment</h3><p class="jc-card-sub">All branches</p></div>
                <div class="jc-card-actions"><a href="gym_sentiment.php" class="jc-btn jc-btn--ghost jc-btn--sm" data-jc-nav>Gym Sentiment</a></div>
            </div>
            <div class="jc-card-body jc-stack">
                <div class="jc-stat-grid jc-stat-grid--2">
                    <?php
                    $satOk = $gymSatLast && $gymSatLast['avg_rating'] !== null;
                    echo jcStat([
                        'icon' => 'fa-star', 'label' => 'Gym satisfaction', 'variant' => 'warning',
                        'value' => $satOk ? number_format($gymSatLast['avg_rating'], 1) . ' <small>/ 5</small>' : '—',
                        'subHtml' => $satOk
                            ? ($gymSatDir === 'up' ? '<span class="jc-delta jc-delta--up"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i>Trending up</span>'
                               : ($gymSatDir === 'down' ? '<span class="jc-delta jc-delta--down"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i>Trending down</span>' : ''))
                              . '<span>' . number_format($gymSatLast['volume']) . ' responses in the latest week</span>'
                            : '<span>No data yet</span>',
                    ]);
                    foreach (['Positive' => ['fa-face-smile', 'success'], 'Neutral' => ['fa-face-meh', 'neutral'], 'Negative' => ['fa-face-frown', 'brand']] as $k => [$icon, $variant]) {
                        echo jcStat([
                            'icon' => $icon, 'label' => $k . ' · last 30 days', 'variant' => $variant,
                            'value' => $senti_scored > 0 ? number_format($senti_pct[$k], 1) . '%' : '—',
                            'sub' => $senti_total === 0 ? 'Not enough reviews' : ($senti_scored === 0 ? 'Sentiment scoring pending' : number_format($senti[$k]) . ' of ' . number_format($senti_scored) . ' scored'),
                        ]);
                    }
                    ?>
                </div>
                <p class="jc-help"><?= number_format($senti_total) ?> gym feedback response<?= $senti_total === 1 ? '' : 's' ?> in the last 30 days<?php if ($senti_scored < $senti_total): ?> · <?= number_format($senti_total - $senti_scored) ?> awaiting scoring<?php endif; ?></p>

                <?php if ($verdictRow):
                    $vm = $verdictMeta[$verdictRow['verdict']] ?? $verdictMeta['ok'];
                    $vVariant = ['action' => 'danger', 'monitor' => 'warning', 'ok' => 'success'][$verdictRow['verdict']] ?? 'success';
                    $vNote = $verdictRow['verdict_note'] ?: mb_strimwidth((string)$verdictRow['summary_text'], 0, 180, '…'); ?>
                <div class="jc-alert jc-alert--<?= $vVariant ?>">
                    <i class="fa-solid <?= jcE($vm['icon']) ?>" aria-hidden="true"></i>
                    <div><strong><?= jcE($vm['label']) ?></strong> <span class="jc-text-muted">· <?= jcE($verdictPeriod) ?></span><br><?= jcE($vNote) ?></div>
                </div>
                <?php else: ?>
                <p class="jc-help">No gym summary with sentiment data yet</p>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <!-- ══ Daily revenue, last 30 days ══ -->
    <section class="jc-card">
        <div class="jc-card-header"><div class="jc-card-heading">
            <h3 class="jc-card-title">Daily revenue</h3>
            <p class="jc-card-sub">Last 30 days · all branches · completed only</p>
        </div></div>
        <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="dailyRevenueChart" role="img" aria-label="Completed revenue per day, last 30 days"></canvas></div></div>
    </section>
</div>

<script>
(function () {
    var daily30 = <?= json_encode($daily30) ?>;
    function draw() {
        jcChart('dailyRevenueChart', { type: 'line', format: 'money', emptyText: 'No completed payments in the last 30 days',
            labels: daily30.map(function (d) { return new Date(d.date + 'T00:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric' }); }),
            series: [{ label: 'Revenue', data: daily30.map(function (d) { return parseFloat(d.total); }) }] });
    }
    if (typeof Chart === 'undefined') {
        var s = document.createElement('script');
        s.src = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js';
        s.onload = draw;
        document.head.appendChild(s);
    } else draw();
})();
</script>
