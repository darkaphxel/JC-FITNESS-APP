<?php
// ============================================================
// BRAND AMBASSADOR — DASHBOARD (fragment, loaded by the BA shell)
// "What's happening in my branch today, and what do I need to act on?"
// Real-time view of THIS BA's branch only — no date filters by design.
//
// Every number has ONE definition (includes/dashboard_metrics.php, shared with the
// PM dashboard) and equals the page its tile or chart opens:
//   Check-ins today       = Attendance (today) "Unique members" = the sum of Today's traffic bars
//   Revenue today / month = Payments (today / this month) Revenue
//   Active members        = Members › Active (ended memberships are marked Expired once a
//                           day — includes/membership_upkeep.php — so status and dates agree)
//   Gym feedback to answer= Gym Sentiment, last 30 days, Reply: Needs reply (= sidebar badge)
//   Revenue · 30 days     = Payments for the same dates; Check-ins · 30 days = Reports › Attendance
// Live page (data-jc-live, assets/js/jc-ui.js): it refreshes itself in place every minute
// while it is on screen and the BA is active — no reload, the tables keep their search /
// page / sort, and the charts redraw from the chart-data part.
// ============================================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);
$db = Database::getInstance();

// Fail closed: the shared helpers below treat a falsy branch as "every branch".
$branch_id = (int)$session->getBranchId();
if ($branch_id <= 0) {
    http_response_code(403);
    exit('Your account is not assigned to a branch. Please contact the Project Manager.');
}
$branch_name = getBranchName($branch_id);

require_once '../includes/membership_upkeep.php';               // ended memberships → Expired, once a day
jcMembershipStatusUpkeep();
require_once '../includes/trainer_performance_functions.php';   // getCoverageGapCount()
require_once '../includes/dashboard_metrics.php';               // dm*(): the shared definitions (+ report_functions.php)
require_once '../includes/gym_feedback.php';                    // gfNeedsReplyCount(): gym feedback to answer
require_once '../includes/payment_proofs.php';                  // JC_TO_VERIFY_SQL
$PAY_FROM   = 'FROM ' . jcPayFromSql();                         // aliases p, m, u
$PAY_BRANCH = jcPayBranchCol();                                 // a rental by its booking's branch, else the member's
$today      = date('Y-m-d');

// ═══ TODAY AT A GLANCE ══════════════════════════════════════════════════════
$stats            = getDashboardStats($branch_id, true);   // active = status Active AND end date not passed
$currently_in_gym = dmCurrentlyIn($branch_id);
$today_checkins   = dmCheckinsToday($branch_id);

// Sessions today (same population as Today's schedule + the Sessions calendar: the member's branch)
$sess = $db->query("
    SELECT COUNT(*) AS total,
           COALESCE(SUM(s.status IN ('Scheduled','Confirmed')), 0) AS scheduled,
           COALESCE(SUM(s.status = 'Completed'), 0) AS completed,
           COALESCE(SUM(s.status = 'No-Show'), 0)   AS no_show,
           COALESCE(SUM(s.status = 'Cancelled'), 0) AS cancelled
    FROM sessions s
    JOIN members m ON s.member_id = m.member_id
    JOIN users u   ON m.user_id   = u.user_id
    WHERE u.branch_id = :branch_id AND s.session_date = CURDATE()
")->bind(':branch_id', $branch_id)->single();

$rev_today = dmRevenueTotal($branch_id, $today, $today);

$new_this_week = (int)($db->query("
    SELECT COUNT(*) AS cnt
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    WHERE u.branch_id = :branch_id
      AND YEARWEEK(m.created_at, 1) = YEARWEEK(CURDATE(), 1)
      AND m.membership_status != 'Pending'
")->bind(':branch_id', $branch_id)->single()['cnt'] ?? 0);
$week_start_label = date('D, M j', strtotime('monday this week'));
$active_pct = round(((int)$stats['active_members'] / max((int)$stats['total_members'], 1)) * 100);

// ═══ TODAY'S TRAFFIC (check-ins by hour vs a usual <weekday>) ═══════════════
$traffic = dmTodayTraffic($branch_id);
$trafficBadge = [
    'busier'  => ['warning', 'fa-arrow-trend-up',   'Busier than usual'],
    'quieter' => ['info',    'fa-arrow-trend-down', 'Quieter than usual'],
    'usual'   => ['neutral', 'fa-equals',           'About usual'],
][$traffic['status'] ?? ''] ?? null;

// ═══ REVENUE THIS MONTH (hero) ═════════════════════════════════════════════
$split      = dmRevenueSplit($branch_id, date('Y-m'));   // to today: the Payments page's "This month"
$vsLast     = dmRevenueVsLastMonth($branch_id, $split['total']);
$heroMonths = dmRevenueMonths($branch_id, 6);
$heroSpark  = array_values($heroMonths);
$heroRange  = date('M', strtotime(array_key_first($heroMonths) . '-01')) . ' – ' . date('M Y');
$period_label = rptDateRangeLabel($split['from'], $split['to']);

// ═══ NEEDS ATTENTION (all actionable by the BA) ════════════════════════════
$pending_members = (int)($db->query("SELECT COUNT(*) AS c FROM members m JOIN users u ON m.user_id = u.user_id
                                     WHERE m.membership_status = 'Pending' AND u.branch_id = :bid")
                            ->bind(':bid', $branch_id)->single()['c'] ?? 0);

// Same definition as the Payments page's "Pending verification" tile (payment's branch, every
// date): renewals only — a new member's payment is part of their application above, so one
// sign-up is never counted twice (includes/payment_proofs.php JC_TO_VERIFY_SQL).
$pending_pay = $db->query("
    SELECT COUNT(*) AS cnt, COALESCE(SUM(p.amount), 0) AS amt
    $PAY_FROM
    WHERE $PAY_BRANCH = :branch_id AND " . JC_TO_VERIFY_SQL . "
")->bind(':branch_id', $branch_id)->single();

// Same definition as the Sessions page's time-off queue (trainer's branch)
$pending_timeoff = (int)($db->query("
    SELECT COUNT(*) AS cnt
    FROM trainer_timeoff_requests ttr
    JOIN trainers t ON ttr.trainer_id = t.trainer_id
    WHERE t.branch_id = :branch_id AND ttr.status = 'Pending'
")->bind(':branch_id', $branch_id)->single()['cnt'] ?? 0);

$coverage_gap = getCoverageGapCount($branch_id);

// Gym feedback to answer: negative check-ins of the last 30 days nobody has answered or closed, and
// conversations where the member wrote back — the rows Gym Sentiment lists with Reply: Needs reply
// for these dates (they reach back further only when a member wrote back on an older check-in)
[$gf_from, $gf_to] = gfNeedsReplyRange($branch_id);
$gym_to_answer = gfNeedsReplyCount($branch_id, $gf_from, $gf_to);

// Negative trainer feedback, last 7 days (today + the 6 days before) — counted on the SAME rows the
// Trainer Sentiment page lists (rating <= 2 OR sentiment Negative, the trainer's branch, hidden
// ratings excluded); the tile opens that page with the identical dates + "Negative or rated ≤ 2".
$neg_from = date('Y-m-d', strtotime('-6 days'));
$neg_trainer = (int)(rptRun("SELECT COUNT(*) AS c FROM " . rptFeedbackUnionSql($branch_id) . " WHERE f.source = 'trainer' AND " . RPT_NEGATIVE_SQL,
                            $neg_from, $today, $branch_id, [], 'one')['c'] ?? 0);

$attn_tiles = [
    ['id' => 'baAttnPendingMembers', 'count' => $pending_members, 'severity' => 'amber', 'icon' => 'fa-user-clock',
     'label' => 'Members pending approval', 'sub' => 'New sign-ups · payment checked on approval', 'href' => 'approve_members.php'],
    ['count' => (int)($pending_pay['cnt'] ?? 0), 'severity' => 'amber', 'icon' => 'fa-receipt',
     'label' => 'Payments pending verification', 'sub' => 'Renewals · ' . jcMoney((float)($pending_pay['amt'] ?? 0)) . ' to verify',
     'href' => 'payments.php?status=Pending&range=all'],
    ['count' => $pending_timeoff, 'severity' => 'amber', 'icon' => 'fa-calendar-xmark',
     'label' => 'Trainer time-off requests', 'sub' => 'Approve or reject in Sessions', 'href' => 'sessions.php?focus=timeoff'],
    ['count' => $coverage_gap, 'severity' => 'amber', 'icon' => 'fa-user-slash',
     'label' => 'Trainer coverage gap', 'sub' => 'Members with personal training but no trainer', 'href' => 'members.php?trainer=coverage'],
    ['id' => 'baAttnGymReplies', 'count' => $gym_to_answer, 'severity' => 'red', 'icon' => 'fa-comments',
     'label' => 'Gym feedback to answer', 'sub' => 'Negative in the last 30 days, or the member wrote back',
     'href' => 'gym_sentiment.php?' . http_build_query(['range' => 'custom', 'from' => $gf_from, 'to' => $gf_to, 'rs' => 'needs'])],
    ['count' => $neg_trainer, 'severity' => 'red', 'icon' => 'fa-user-tie',
     'label' => 'Negative trainer feedback', 'sub' => 'Last 7 days · rated ≤ 2 or negative',
     'href' => 'trainer_sentiment.php?' . http_build_query(['range' => 'custom', 'from' => $neg_from, 'to' => $today, 'fs' => 'alert'])],
];
/** Needs-attention tile: neutral at 0, warning (amber) / brand (red) once count > 0. */
$attnTile = function (array $t) {
    $count = (int)$t['count'];
    $variant = $t['severity'] === 'red' ? 'brand' : 'warning';
    return jcStat([
        'icon' => $t['icon'], 'label' => $t['label'], 'value' => number_format($count),
        'variant' => $count > 0 ? $variant : 'neutral', 'sub' => $t['sub'] ?? '',
        'id' => $t['id'] ?? '', 'href' => $t['href'], 'attrs' => 'data-jc-nav data-variant="' . $variant . '"',
    ]);
};

// ═══ TODAY'S SCHEDULE + ACCESS LOG ══════════════════════════════════════════
$today_sessions = $db->query("SELECT s.session_id, s.start_time, s.session_type, s.status, m.member_id,
                              CONCAT(u.first_name, ' ', u.last_name) AS member_name,
                              CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name
                              FROM sessions s
                              JOIN members m ON s.member_id = m.member_id
                              JOIN users u ON m.user_id = u.user_id
                              LEFT JOIN trainers t ON s.trainer_id = t.trainer_id
                              LEFT JOIN users tu ON t.user_id = tu.user_id
                              WHERE u.branch_id = :branch_id
                              AND s.session_date = CURDATE()
                              ORDER BY s.start_time")
                       ->bind(':branch_id', $branch_id)->resultSet();
$today_attendance = array_slice(getTodayAttendance($branch_id), 0, 10);   // most recent 10

// ═══ EXPIRING SOON ═════════════════════════════════════════════════════════
$expiring = $db->query("
    SELECT m.member_id, u.first_name, u.last_name, u.email, u.contact_number, mp.plan_name, mp.price,
           m.membership_end_date, DATEDIFF(m.membership_end_date, CURDATE()) AS days_left
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
    WHERE u.branch_id = :branch_id
      AND m.membership_status = 'Active'
      AND m.membership_end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
    ORDER BY m.membership_end_date, u.last_name, u.first_name
")->bind(':branch_id', $branch_id)->resultSet();

// ═══ BRANCH SENTIMENT — gym feedback, exactly the last 30 days vs the 30 before ═══
// fiAggregateGymFeedback (member's branch); sentiment % is over scored responses only
[$s_from, $s_to] = dmWindow(30);
$senti_agg   = fiAggregateGymFeedback($s_from, $s_to, $branch_id);
$senti_prev  = fiAggregateGymFeedback(date('Y-m-d', strtotime('-59 days')), date('Y-m-d', strtotime('-30 days')), $branch_id);
$senti_total = (int)$senti_agg['volume'];
$senti       = $senti_agg['sentiment_counts'];
$senti_scored = array_sum($senti);
$senti_avg   = $senti_agg['avg_rating'];
$senti_delta = ($senti_avg !== null && $senti_prev['avg_rating'] !== null) ? round($senti_avg - $senti_prev['avg_rating'], 2) : null;
$rating_weeks = dmGymWeeklyRating($branch_id, 8);
$top_concern  = $senti_agg['recurring_complaints'][0] ?? null;
$top_praise   = $senti_agg['recurring_compliments'][0] ?? null;
$themeLink = function (array $t, string $fs) use ($s_from, $s_to) {
    return 'gym_sentiment.php?' . http_build_query(['range' => 'custom', 'from' => $s_from, 'to' => $s_to, 'theme' => $t['theme'], 'fs' => $fs]);
};
// Under the tiles: responses still waiting for the sentiment service + the top concern / praise
// (the branch's own recurring themes; each opens Gym Sentiment filtered to it). '' = nothing to show.
$sentiFoot = '';
if ($senti_total > 0 && $senti_scored < $senti_total) {
    $sentiFoot .= '<p class="jc-help">' . number_format($senti_total - $senti_scored) . ' of ' . number_format($senti_total) . ' responses awaiting sentiment scoring</p>';
}
if ($top_concern || $top_praise) {
    $chip = function (array $t, string $fs, string $what) use ($themeLink) {
        return '<a class="jc-chip" data-jc-nav href="' . jcE($themeLink($t, $fs)) . '">' . jcE($what . ': ' . ucfirst($t['label']))
             . ' <span class="jc-chip-count">' . number_format((int)$t['count']) . '</span></a>';
    };
    $sentiFoot .= '<div class="jc-chips">' . ($top_concern ? $chip($top_concern, 'alert', 'Top concern') : '')
                . ($top_praise ? $chip($top_praise, 'positive', 'Most praised') : '') . '</div>';
}

// ═══ LAST 30 DAYS: revenue + check-ins per day (zero-filled) ═══════════════
$rev30 = dmDailyRevenue($branch_id, 30);
$chk30 = dmDailyCheckins($branch_id, 30);

// ═══ QUICK ACTIONS ═════════════════════════════════════════════════════════
$shortcuts = [
    ['href' => 'members.php?add=1',                     'icon' => 'fa-user-plus',     'label' => 'Add member'],
    ['href' => 'approve_members.php',                   'icon' => 'fa-user-clock',    'label' => 'Approve members', 'count' => $pending_members],
    ['href' => 'payments.php?status=Pending&range=all', 'icon' => 'fa-receipt',       'label' => 'Verify renewals', 'count' => (int)($pending_pay['cnt'] ?? 0)],
    ['href' => 'sessions.php?book=1',                   'icon' => 'fa-calendar-plus', 'label' => 'Book venue'],
    ['href' => 'upload_attendance.php',                 'icon' => 'fa-file-arrow-up', 'label' => 'Upload attendance'],
    ['href' => 'reports.php',                           'icon' => 'fa-chart-line',    'label' => 'Branch reports'],
];

$chartData = [
    'traffic' => ['labels' => $traffic['labels'], 'today' => $traffic['today'], 'usual' => $traffic['usual'], 'weekday' => $traffic['weekday']],
    'rev30'   => ['labels' => $rev30['labels'], 'data' => $rev30['data']],
    'chk30'   => ['labels' => $chk30['labels'], 'data' => $chk30['data']],
    'rating'  => ['labels' => $rating_weeks['labels'], 'avg' => $rating_weeks['avg']],
];

$dx = function ($s) { return jcE(html_entity_decode((string)($s ?? ''), ENT_QUOTES, 'UTF-8')); };
?>
<div class="jc-page" id="baDash" data-jc-live="ba-dashboard" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Branch dashboard</h2>
            <p class="jc-page-sub" data-jc-part="sub" title="Everything on this dashboard is limited to your branch. It refreshes by itself every minute.">
                <span class="jc-live-dot" aria-hidden="true"></span>Live · <?= jcE($branch_name) ?> · <?= jcE(date('D, M j')) ?> · updated <?= jcE(date('g:i A')) ?></p>
        </div>
    </div>

    <!-- ══ Quick actions ══ -->
    <nav class="jc-shortcuts" aria-label="Quick actions" data-jc-part="shortcuts">
        <?php foreach ($shortcuts as $s): ?>
        <a class="jc-shortcut" href="<?= jcE($s['href']) ?>" data-jc-nav<?= !empty($s['count']) ? ' aria-label="' . jcE($s['label'] . ', ' . number_format((int)$s['count']) . ' waiting') . '"' : '' ?>>
            <span class="jc-shortcut-icon"><i class="fa-solid <?= jcE($s['icon']) ?>" aria-hidden="true"></i><?php if (!empty($s['count'])): ?><span class="jc-shortcut-count" aria-hidden="true"><?= (int)$s['count'] > 99 ? '99+' : (int)$s['count'] ?></span><?php endif; ?></span>
            <span class="jc-shortcut-label"><?= jcE($s['label']) ?></span>
        </a>
        <?php endforeach; ?>
    </nav>

    <!-- ══ Today at a glance ══ -->
    <section data-jc-part="glance">
        <p class="jc-section-label">Today at a glance</p>
        <div class="jc-stat-grid jc-stat-grid--3">
            <?= jcStat(['icon' => 'fa-right-to-bracket', 'label' => 'Currently in gym', 'value' => number_format($currently_in_gym), 'variant' => 'info', 'sub' => 'Tapped in today, not out yet']) ?>
            <?= jcStat(['icon' => 'fa-clipboard-check', 'label' => 'Check-ins today', 'value' => number_format($today_checkins), 'variant' => 'neutral', 'sub' => 'Unique members checked in',
                        'href' => 'attendance.php?range=today', 'attrs' => 'data-jc-nav']) ?>
            <?= jcStat(['icon' => 'fa-calendar-check', 'label' => 'Sessions today', 'value' => number_format((int)($sess['total'] ?? 0)), 'variant' => 'neutral',
                        'sub' => number_format((int)$sess['scheduled']) . ' scheduled · ' . number_format((int)$sess['completed']) . ' completed · ' . number_format((int)$sess['no_show']) . ' no-show · ' . number_format((int)$sess['cancelled']) . ' cancelled',
                        'href' => 'sessions.php', 'attrs' => 'data-jc-nav']) ?>
            <?= jcStat(['icon' => 'fa-peso-sign', 'label' => 'Revenue today', 'value' => jcE(jcMoney($rev_today)), 'variant' => 'success', 'sub' => 'Completed payments only',
                        'href' => 'payments.php?range=today', 'attrs' => 'data-jc-nav']) ?>
            <?= jcStat(['icon' => 'fa-user-plus', 'label' => 'New members this week', 'value' => number_format($new_this_week), 'variant' => 'neutral', 'sub' => 'Since ' . $week_start_label]) ?>
            <?= jcStat(['icon' => 'fa-users', 'label' => 'Active members', 'value' => number_format($stats['active_members']), 'variant' => 'neutral',
                        'sub' => $active_pct . '% of ' . number_format($stats['total_members']) . ' (excl. pending)',
                        'href' => 'members.php?status=Active', 'attrs' => 'data-jc-nav']) ?>
        </div>
    </section>

    <!-- ══ Today's traffic: check-ins per hour vs a usual <weekday> ══ -->
    <section class="jc-card">
        <div class="jc-card-header">
            <div class="jc-card-heading">
                <h3 class="jc-card-title">Today's traffic</h3>
                <p class="jc-card-sub" data-jc-part="traffic-sub"><?= number_format($traffic['total']) ?> check-in<?= $traffic['total'] === 1 ? '' : 's' ?> by hour<?php if ($traffic['days'] > 0): ?> · vs the average of the last <?= $traffic['days'] === 1 ? '' : (int)$traffic['days'] . ' ' ?><?= jcE($traffic['weekday']) ?><?= $traffic['days'] === 1 ? '' : 's' ?><?php endif; ?></p>
            </div>
            <div class="jc-card-actions" data-jc-part="traffic-badge">
                <?php if ($trafficBadge): ?><span class="jc-badge jc-badge--<?= $trafficBadge[0] ?> jc-badge--nodot"><i class="fa-solid <?= $trafficBadge[1] ?>" aria-hidden="true"></i> <?= jcE($trafficBadge[2]) ?></span><?php endif; ?>
                <a href="attendance.php?range=today" class="jc-btn jc-btn--ghost jc-btn--sm" data-jc-nav>Attendance</a>
            </div>
        </div>
        <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="baTrafficChart" role="img" aria-label="Check-ins per hour today, compared with a usual <?= jcE($traffic['weekday']) ?>"></canvas></div></div>
    </section>

    <!-- ══ Revenue this month (number block + 6-month sparkline) ══ -->
    <section class="jc-card">
        <div class="jc-card-header">
            <div class="jc-card-heading">
                <h3 class="jc-card-title">Revenue this month</h3>
                <p class="jc-card-sub" data-jc-part="hero-sub"><?= jcE($period_label) ?> · completed payments</p>
            </div>
            <div class="jc-card-actions"><a href="payments.php?range=this_month" class="jc-btn jc-btn--ghost jc-btn--sm" data-jc-nav>Payments</a></div>
        </div>
        <div class="jc-card-body jc-hero" data-jc-part="hero">
            <div>
                <div class="jc-hero-value"><?= jcE(jcMoney($split['total'])) ?></div>
                <div class="jc-stat-foot">
                    <?php if ($vsLast['pct'] === null): ?>
                    <span class="jc-delta jc-delta--flat"><i class="fa-solid fa-minus" aria-hidden="true"></i>Nothing to compare</span>
                    <span>with <?= jcE($vsLast['label']) ?></span>
                    <?php else: ?>
                    <span class="jc-delta jc-delta--<?= $vsLast['pct'] >= 0 ? 'up' : 'down' ?>"><i class="fa-solid fa-arrow-<?= $vsLast['pct'] >= 0 ? 'up' : 'down' ?>" aria-hidden="true"></i><?= ($vsLast['pct'] >= 0 ? '+' : '') . $vsLast['pct'] ?>%</span>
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
                <?= jcSparkline($heroSpark, ['id' => 'baHeroRevenue', 'width' => 480, 'height' => 64, 'label' => 'Completed revenue per month, ' . $heroRange,
                                             'labels' => array_map(function ($v) { return jcMoneyCompact($v); }, $heroSpark)]) ?>
                <p class="jc-hero-caption"><?= jcE($heroRange) ?></p>
            </div>
        </div>
    </section>

    <!-- ══ Needs attention ══ -->
    <section data-jc-part="attention">
        <p class="jc-section-label">Needs attention</p>
        <div class="jc-stat-grid jc-stat-grid--3">
            <?php foreach ($attn_tiles as $t) echo $attnTile($t); ?>
        </div>
    </section>

    <div class="jc-grid-2">
        <!-- ══ Today's schedule ══ -->
        <section class="jc-card jc-table-card" data-jc-part="schedule">
            <?= jcTableToolbar(['title' => "Today's schedule", 'count' => count($today_sessions), 'noun' => 'session', 'search' => false,
                                'actions' => '<a class="jc-btn jc-btn--ghost jc-btn--sm" href="sessions.php" data-jc-nav>View all</a>']) ?>
            <div class="jc-table-wrap">
                <table class="jc-table jc-table--fixed" data-jc-table data-per-page="5" id="baTodaySessions" data-empty-title="No sessions today" data-empty-text="Nothing is scheduled for today." data-empty-icon="fa-calendar-check" style="--jc-table-min: 480px">
                    <thead><tr><th style="width:104px">Time</th><th style="width:100%">Member · trainer</th><th class="jc-col-status">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($today_sessions as $ts): ?>
                        <tr title="<?= jcE((string)$ts['session_type']) ?>">
                            <td data-sort="<?= jcE($ts['start_time']) ?>"><?= jcE(date('g:i A', strtotime($ts['start_time']))) ?></td>
                            <td><div class="jc-cell-name"><?= $dx($ts['member_name']) ?></div><div class="jc-cell-sub"><?= $ts['trainer_name'] ? 'with ' . $dx($ts['trainer_name']) : 'No trainer assigned' ?></div></td>
                            <td><?= jcStatusBadge($ts['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ══ Recent access logs ══ -->
        <section class="jc-card jc-table-card" data-jc-part="access">
            <?= jcTableToolbar(['title' => 'Recent access logs', 'count' => count($today_attendance), 'noun' => 'entry', 'nouns' => 'entries', 'search' => false,
                                'actions' => '<a class="jc-btn jc-btn--ghost jc-btn--sm" href="attendance.php" data-jc-nav>View all</a>']) ?>
            <div class="jc-table-wrap">
                <table class="jc-table jc-table--fixed" data-jc-table data-per-page="5" id="baTodayAccess" data-empty-title="No access logs today" data-empty-text="Gate taps from today appear here." data-empty-icon="fa-clipboard-check" style="--jc-table-min: 480px">
                    <thead><tr><th style="width:104px">Time</th><th style="width:100%">Member</th><th style="width:88px">Type</th><th style="width:112px">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($today_attendance as $log): ?>
                        <tr>
                            <td data-sort="<?= jcE($log['access_time']) ?>"><?= jcE(date('g:i A', strtotime($log['access_time']))) ?></td>
                            <td><div class="jc-cell-name"><?= $log['member_name'] ? $dx($log['member_name']) : 'Unknown card' ?></div><div class="jc-cell-sub"><?= jcE($log['member_code'] ?: ($log['rfid_used'] ?? '—')) ?></div></td>
                            <td><span class="jc-badge jc-badge--<?= $log['access_type'] === 'Entry' ? 'info' : 'neutral' ?> jc-badge--nodot"><?= jcE($log['access_type']) ?></span></td>
                            <td><?= jcStatusBadge($log['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <?php /* --xxl: side by side from 1400px (as the PM dashboard) — narrower, the table gets the full width */ ?>
    <div class="jc-grid-2 jc-grid-2--xxl">
        <!-- ══ Expiring soon ══ -->
        <section class="jc-card jc-table-card" data-jc-part="expiring">
            <?= jcTableToolbar(['title' => 'Expiring soon', 'count' => count($expiring), 'noun' => 'member', 'placeholder' => 'Search members…']) ?>
            <div class="jc-table-wrap">
                <table class="jc-table jc-table--fixed" data-jc-table data-per-page="5" id="baExpiringTable" data-empty-title="Nothing expiring" data-empty-text="No memberships end in the next 7 days." data-empty-icon="fa-hourglass-half" style="--jc-table-min: 480px">
                    <thead><tr><th style="width:100%">Member</th><th style="width:80%">Plan</th><th style="width:132px">Ends</th><th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($expiring as $m): $days = (int)$m['days_left']; ?>
                        <tr>
                            <td><div class="jc-cell-primary">
                                <span class="jc-avatar"><?= jcE(jcInitials($m['first_name'], $m['last_name'])) ?></span>
                                <div class="jc-cell-text"><div class="jc-cell-name"><?= $dx($m['first_name'] . ' ' . $m['last_name']) ?></div><div class="jc-cell-sub" title="<?= jcE($m['email']) ?>"><?= jcE($m['contact_number'] ?: $m['email']) ?></div></div>
                            </div></td>
                            <td><div class="jc-cell-name"><?= jcE($m['plan_name'] ?? '—') ?></div><div class="jc-cell-sub"><?= $m['price'] !== null ? jcE(jcMoney($m['price'])) : '—' ?></div></td>
                            <td data-sort="<?= jcE($m['membership_end_date']) ?>"><div><?= jcE(date('M j', strtotime($m['membership_end_date']))) ?></div><div class="jc-cell-sub"><span class="jc-badge jc-badge--<?= $days <= 2 ? 'danger' : ($days <= 4 ? 'warning' : 'neutral') ?> jc-badge--nodot jc-badge--tiny"><?= $days === 0 ? 'Today' : 'in ' . $days . ' day' . ($days === 1 ? '' : 's') ?></span></div></td>
                            <td class="jc-col-actions"><?= jcIconBtn('fa-eye', 'View member', 'onclick="openViewMemberModal(' . (int)$m['member_id'] . ')"') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ══ Branch sentiment (gym feedback, last 30 days) ══ -->
        <section class="jc-card">
            <div class="jc-card-header">
                <div class="jc-card-heading"><h3 class="jc-card-title">Branch sentiment</h3><p class="jc-card-sub" data-jc-part="senti-sub">Gym feedback · <?= jcE(rptDateRangeLabel($s_from, $s_to)) ?></p></div>
                <div class="jc-card-actions">
                    <a href="gym_sentiment.php" class="jc-btn jc-btn--ghost jc-btn--sm" data-jc-nav>Gym Sentiment</a>
                    <a href="trainer_sentiment.php" class="jc-btn jc-btn--ghost jc-btn--sm" data-jc-nav>Trainer Sentiment</a>
                </div>
            </div>
            <div class="jc-card-body jc-stack">
                <div class="jc-stat-grid jc-stat-grid--2" data-jc-part="sentiment">
                    <?php
                    echo jcStat([
                        'icon' => 'fa-star', 'label' => 'Gym satisfaction', 'variant' => 'warning',
                        'value' => $senti_avg !== null ? number_format($senti_avg, 1) . ' <small>/ 5</small>' : '—',
                        'delta' => $senti_delta, 'deltaText' => $senti_delta === null ? null : (($senti_delta > 0 ? '+' : '') . number_format($senti_delta, 2)),
                        'deltaLabel' => 'vs the 30 days before',
                        'sub' => $senti_avg === null ? 'No feedback in the last 30 days' : ($senti_delta === null ? number_format($senti_total) . ' response' . ($senti_total === 1 ? '' : 's') : ''),
                    ]);
                    foreach (['Positive' => ['fa-face-smile', 'success'], 'Neutral' => ['fa-face-meh', 'neutral'], 'Negative' => ['fa-face-frown', 'brand']] as $k => [$icon, $variant]) {
                        echo jcStat([
                            'icon' => $icon, 'label' => $k, 'variant' => $variant,
                            'value' => $senti_scored > 0 ? number_format((float)($senti_agg['sentiment_pct'][$k] ?? 0), 1) . '%' : '—',
                            'sub' => $senti_total === 0 ? 'Not enough reviews' : ($senti_scored === 0 ? 'Sentiment scoring pending' : number_format($senti[$k]) . ' of ' . number_format($senti_scored) . ' scored'),
                        ]);
                    }
                    ?>
                </div>
                <div class="ba-senti-foot" data-jc-part="senti-foot"><?= $sentiFoot ?></div>
                <div>
                    <p class="jc-section-label ba-senti-label">Weekly average rating · last 8 weeks</p>
                    <div class="jc-chart-box"><canvas id="baRatingChart" role="img" aria-label="Average gym rating per week, last 8 weeks"></canvas></div>
                </div>
            </div>
        </section>
    </div>

    <!-- ══ Last 30 days: revenue + check-ins per day ══ -->
    <div class="jc-grid-2">
        <section class="jc-card">
            <div class="jc-card-header">
                <div class="jc-card-heading">
                    <h3 class="jc-card-title">Revenue · last 30 days</h3>
                    <p class="jc-card-sub" data-jc-part="rev30-sub"><?= jcE(jcMoney($rev30['total'])) ?> completed · <?= jcE(rptDateRangeLabel($rev30['from'], $rev30['to'])) ?></p>
                </div>
                <div class="jc-card-actions" data-jc-part="rev30-link"><a href="<?= jcE('payments.php?' . http_build_query(['range' => 'custom', 'date_from' => $rev30['from'], 'date_to' => $rev30['to']])) ?>" class="jc-btn jc-btn--ghost jc-btn--sm" data-jc-nav>Payments</a></div>
            </div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="baRev30Chart" role="img" aria-label="Completed revenue per day, last 30 days"></canvas></div></div>
        </section>
        <section class="jc-card">
            <div class="jc-card-header">
                <div class="jc-card-heading">
                    <h3 class="jc-card-title">Check-ins · last 30 days</h3>
                    <p class="jc-card-sub" data-jc-part="chk30-sub"><?= number_format($chk30['total']) ?> check-in<?= $chk30['total'] === 1 ? '' : 's' ?> · <?= jcE(rptDateRangeLabel($chk30['from'], $chk30['to'])) ?></p>
                </div>
                <div class="jc-card-actions" data-jc-part="chk30-link"><a href="<?= jcE('reports.php?' . http_build_query(['tab' => 'attendance', 'period' => 'custom', 'from' => $chk30['from'], 'to' => $chk30['to']])) ?>" class="jc-btn jc-btn--ghost jc-btn--sm" data-jc-nav>Reports</a></div>
            </div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="baChk30Chart" role="img" aria-label="Members checked in per day, last 30 days"></canvas></div></div>
        </section>
    </div>
    <div hidden data-jc-part="chart-data" data-json="<?= jcE(json_encode($chartData)) ?>"></div>
</div>
<style>
/* Branch sentiment: the theme chips + the weekly rating line under the tiles */
#baDash .ba-senti-foot:empty { display: none; }
#baDash .ba-senti-foot .jc-help + .jc-chips { margin-top: 8px; }
#baDash .ba-senti-label { margin: 0 0 8px; }
#baDash .ba-senti-label + .jc-chart-box { height: 180px; }
</style>
<script>
(function () {
    var root = document.getElementById('baDash');
    if (!root) return;
    function draw() {
        var el = root.querySelector('[data-jc-part="chart-data"]'); if (!el || typeof window.jcChart !== 'function') return;
        var d; try { d = JSON.parse(el.getAttribute('data-json')); } catch (e) { return; }
        // Today's traffic: bars = members checked in by the hour of their first entry; dashed = a usual <weekday>
        var sets = [{ label: 'Today', data: d.traffic.today, type: 'bar', jcColor: 'brand' }];
        if (d.traffic.usual && d.traffic.usual.length) sets.push({ label: 'Usual ' + d.traffic.weekday, data: d.traffic.usual, jcCompare: true });
        jcChart('baTrafficChart', { type: 'line', id: 'baTrafficChart', emptyText: 'No check-ins yet today',
            data: { labels: d.traffic.labels, datasets: sets }, options: { scales: { y: { ticks: { precision: 0 } } } } });
        jcChart('baRev30Chart', { type: 'bar', format: 'money', emptyText: 'No completed payments in the last 30 days',
            labels: d.rev30.labels, series: [{ label: 'Revenue', data: d.rev30.data }] });
        jcChart('baChk30Chart', { type: 'bar', emptyText: 'No check-ins in the last 30 days',
            labels: d.chk30.labels, series: [{ label: 'Check-ins', data: d.chk30.data, color: 'info' }], options: { scales: { y: { ticks: { precision: 0 } } } } });
        jcChart('baRatingChart', { type: 'line', format: 'rating', emptyText: 'No gym feedback in the last 8 weeks',
            labels: d.rating.labels, series: [{ label: 'Average rating', data: d.rating.avg, color: 'warning' }],
            options: { spanGaps: true, scales: { y: { min: 1, max: 5, beginAtZero: false, ticks: { stepSize: 1, callback: function (v) { return v; } } } } } });
    }
    root.addEventListener('jc:live', draw);
    draw();

    // Self-refresh every minute while this page is on screen, the tab is visible, no dialog
    // is open and the BA used the app in the last 15 minutes (an idle BA must still time out).
    if (window._baDashTimer) clearInterval(window._baDashTimer);
    var active = Date.now();
    if (!window._baDashActivity) {
        window._baDashActivity = true;
        ['pointerdown', 'keydown', 'wheel', 'touchstart'].forEach(function (ev) {
            document.addEventListener(ev, function () { window._baDashLastActive = Date.now(); }, { passive: true });
        });
    }
    window._baDashLastActive = active;
    window._baDashTimer = setInterval(function () {
        if (!root.isConnected) { clearInterval(window._baDashTimer); window._baDashTimer = null; return; }
        if (document.visibilityState !== 'visible' || document.querySelector('.modal.show')) return;
        if (Date.now() - (window._baDashLastActive || 0) > 15 * 60 * 1000) return;
        if (window.jcLiveRefresh) jcLiveRefresh(root);
    }, 60000);
})();
</script>
