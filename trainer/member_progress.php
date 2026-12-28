<?php
// ============================================
// TRAINER - MEMBER PROGRESS  (fixed)
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

$auth->requireRole(['trainer']);

$user_id   = $_SESSION['user_id'];
$member_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$member_id) {
    echo '<div class="alert alert-danger">Member ID required</div>';
    exit();
}

$db = Database::getInstance();

$trainer = $db->query("SELECT trainer_id FROM trainers WHERE user_id = :uid")
    ->bind(':uid', $user_id)->single();

if (!$trainer) {
    echo '<div class="alert alert-danger">Trainer not found</div>';
    exit();
}
$trainer_id = $trainer['trainer_id'];

$member = $db->query("
    SELECT m.*,
           u.first_name, u.last_name, u.email, u.contact_number,
           mp.plan_name, mp.plan_type
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
    WHERE m.member_id = :mid AND m.primary_trainer_id = :tid
")->bind(':mid', $member_id)->bind(':tid', $trainer_id)->single();

if (!$member) {
    echo '<div class="alert alert-danger">Member not found or not assigned to you</div>';
    exit();
}

// Stats — computed in PHP from raw logs
$exercise_logs_raw = $db->query("
    SELECT log_date, sets_completed, reps_completed, weight_used
    FROM exercise_logs WHERE member_id = :mid
    ORDER BY log_date ASC
")->bind(':mid', $member_id)->resultSet();

$stats = ['total_days' => 0, 'total_logs' => count($exercise_logs_raw), 'max_weight' => 0];
$days_seen = [];
foreach ($exercise_logs_raw as $log) {
    $w = (float)$log['weight_used'];
    if ($w > $stats['max_weight']) $stats['max_weight'] = $w;
    $days_seen[$log['log_date']] = true;
}
$stats['total_days'] = count($days_seen);

// Sessions
$sessions = $db->query("
    SELECT s.session_id, s.session_date, s.start_time, s.end_time,
           s.session_type, s.status, s.notes, s.workout_day_id
    FROM sessions s
    WHERE s.member_id = :mid
    ORDER BY s.session_date DESC, s.start_time DESC
    LIMIT 20
")->bind(':mid', $member_id)->resultSet();

// This trainer's sessions among them, with plan info — each gets the same one
// next step as everywhere else (trainer/training_helpers.php trNextAction)
require_once __DIR__ . '/training_helpers.php';
$tr_rows = [];
foreach (trSessions($db, (int)$trainer_id, ['ids' => array_column($sessions, 'session_id')]) as $r) $tr_rows[(int)$r['session_id']] = $r;
$tr_next = trSessions($db, (int)$trainer_id, ['member_id' => $member_id, 'from' => date('Y-m-d'), 'statuses' => TR_OPEN_STATUSES, 'limit' => 1])[0] ?? null;

// Status counts
$session_counts = $db->query("
    SELECT status, COUNT(*) AS cnt FROM sessions
    WHERE member_id = :mid GROUP BY status
")->bind(':mid', $member_id)->resultSet();

$sc = ['Completed' => 0, 'Scheduled' => 0, 'Cancelled' => 0, 'No-Show' => 0];
foreach ($session_counts as $row) $sc[$row['status']] = (int)$row['cnt'];

// Monthly (last 6 months)
$monthly = $db->query("
    SELECT DATE_FORMAT(session_date,'%b %Y') AS month_label,
           DATE_FORMAT(session_date,'%Y-%m') AS month_sort,
           COUNT(*) AS total,
           SUM(CASE WHEN status='Completed' THEN 1 ELSE 0 END) AS completed
    FROM sessions
    WHERE member_id = :mid AND session_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
    GROUP BY month_sort, month_label ORDER BY month_sort ASC
")->bind(':mid', $member_id)->resultSet();

// Active program
$program = $db->query("
    SELECT wp.*, COUNT(DISTINCT wd.day_id) AS total_days
    FROM workout_programs wp
    LEFT JOIN workout_days wd ON wp.program_id = wd.program_id
    WHERE wp.member_id = :mid AND wp.is_active = 1
    GROUP BY wp.program_id LIMIT 1
")->bind(':mid', $member_id)->single();

$progress_pct   = 0;
$completed_days = 0;
if ($program) {
    $total_program_days = (int)($program['total_days'] ?? 1);
    $cd = $db->query("
        SELECT COUNT(DISTINCT wd.day_id) AS completed_days
        FROM exercise_logs el
        JOIN workout_exercises we ON el.workout_exercise_id = we.workout_exercise_id
        JOIN workout_days wd ON we.day_id = wd.day_id
        WHERE el.member_id = :mid AND wd.program_id = :pid
    ")->bind(':mid', $member_id)->bind(':pid', $program['program_id'])->single();
    $completed_days = (int)($cd['completed_days'] ?? 0);
    $progress_pct   = $total_program_days > 0
        ? min(100, round(($completed_days / $total_program_days) * 100)) : 0;
}

// Milestones
$milestones = $db->query("
    SELECT * FROM progress_milestones
    WHERE member_id = :mid ORDER BY achieved_date DESC LIMIT 10
")->bind(':mid', $member_id)->resultSet();

// Plateau Watch — exercises with no weight increase across the last 3 sessions
$plateaus = getMemberExercisePlateaus($db, $member_id);

// Body weight history (last 90 days, for the Weight Trend chart)
$weight_logs_chart = $db->query("
    SELECT mwl.log_date, mwl.body_weight,
           CONCAT(u.first_name, ' ', u.last_name) as recorded_by_name
    FROM member_weight_logs mwl
    JOIN users u ON mwl.recorded_by = u.user_id
    WHERE mwl.member_id = :mid
    AND mwl.log_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
    ORDER BY mwl.log_date ASC
")->bind(':mid', $member_id)->resultSet();

$bw_latest = !empty($weight_logs_chart) ? end($weight_logs_chart)['body_weight'] : ($member['weight'] ?? null);
$bw_first  = !empty($weight_logs_chart) ? $weight_logs_chart[0]['body_weight'] : null;
$bw_change = ($bw_latest && $bw_first) ? round($bw_latest - $bw_first, 1) : null;

// PHP flags consumed in JS — avoids repeated count() calls in script blocks
$has_monthly    = count($monthly) > 0;
$has_bw_chart   = !empty($weight_logs_chart);
$total_sessions = array_sum($sc);

// Chart JSON (only compute once, server-side)
$chart_months    = json_encode(array_column($monthly, 'month_label'));
$chart_completed = json_encode(array_map('intval',   array_column($monthly, 'completed')));
$chart_total     = json_encode(array_map('intval',   array_column($monthly, 'total')));
$chart_bw_dates  = json_encode(array_column($weight_logs_chart, 'log_date'));
$chart_bw_vals   = json_encode(array_map('floatval', array_column($weight_logs_chart, 'body_weight')));

$initials   = strtoupper(substr($member['first_name'],0,1).substr($member['last_name'],0,1));
$full_name  = htmlspecialchars($member['first_name'].' '.$member['last_name']);
$is_active  = $member['membership_status'] === 'Active';
$goal_label = ucwords(str_replace('_', ' ', $member['fitness_goal'] ?? 'Not set'));
$level      = ucfirst($member['fitness_level'] ?? 'Beginner');
?>
<!-- Chart.js 4.4.4 comes from the trainer shell (includes/ui_head.php) -->

<style>
/* ─── Page-scoped accent variables ───────────────────────────────
   NOTE: --border / --surface-2 / --text-muted are intentionally NOT
   redeclared here — they're already defined on :root by the trainer
   shell (dashboard.php) with dark-mode-aware values. Redeclaring them
   on :root would win the cascade and silently break dark mode across
   the whole app the moment this view loads. ── */
:root {
    --mp-red:        #dc3545;
    --mp-red-mid:    rgba(220,53,69,0.45);
    --mp-red-light:  rgba(220,53,69,0.12);
    --mp-grey:       #6c757d;
    --mp-grey-light: rgba(108,117,125,0.12);
    --mp-green:      #16a34a;
}

/* ─── Breadcrumb nav ─────────────────────────────────────────── */
.mp-breadcrumb {
    display: flex;
    align-items: center;
    gap: var(--jc-space-2);
    font-size: 13px;
    color: var(--text-muted);
    margin-bottom: var(--jc-space-5);
    flex-wrap: wrap;
}
.mp-breadcrumb a {
    color: var(--mp-red);
    text-decoration: none;
    font-weight: 500;
}
.mp-breadcrumb a:hover { text-decoration: underline; }
.mp-breadcrumb .sep { color: var(--text-light); }
.mp-breadcrumb .current { color: var(--text); font-weight: 600; }

/* ─── Quick-action bar ───────────────────────────────────────── */
.mp-actions {
    display: flex;
    gap: var(--jc-space-2);
    flex-wrap: wrap;
    margin-bottom: var(--jc-space-5);
}
.mp-actions .btn {
    font-size: 12px;
    padding: var(--jc-space-2) var(--jc-space-4);
    border-radius: 8px;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-weight: 500;
    border: none;
    cursor: pointer;
    transition: opacity .15s, transform .1s;
    text-decoration: none;
}
.mp-actions .btn:hover  { opacity: .85; transform: translateY(-1px); }
.mp-actions .btn:active { transform: translateY(0); }
.mp-actions .btn-primary-mp { background: var(--mp-red); color: #fff; }
.mp-actions .btn-outline-mp { background: var(--surface); color: var(--mp-red);
    border: 1.5px solid var(--mp-red); }
.mp-actions .btn-neutral { background: var(--surface-2); color: var(--text);
    border: 1.5px solid var(--border); }

/* ─── Avatar ─────────────────────────────────────────────────── */
.mp-avatar {
    width: 72px; height: 72px; border-radius: 50%;
    background: var(--mp-red);
    color: #fff; font-size: 1.6rem; font-weight: 700;
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0;
}
.mp-info-row {
    display: flex; align-items: center; gap: var(--jc-space-2);
    font-size: 12px; color: var(--text-muted);
}
.mp-info-row i { width: 14px; text-align: center; color: var(--mp-red); }

/* ─── KPI strip ──────────────────────────────────────────────── */
.mp-kpi {
    text-align: center; padding: var(--jc-space-4) var(--jc-space-2);
    border-right: 1px solid var(--border);
    flex: 1;
}
.mp-kpi:last-child { border-right: none; }
/* .mp-kpi-value (~25px) sits in a tight 3-up strip with only 8px of side
   padding — left at its own size rather than forced to --jc-fs-hero. */
.mp-kpi-value { font-size: 1.55rem; font-weight: 700; color: var(--mp-red); line-height: 1; font-variant-numeric: tabular-nums; }
.mp-kpi-label { font-size: var(--jc-fs-meta); color: var(--text-muted);
    text-transform: uppercase; letter-spacing: .06em; margin-top: 4px; }

/* ─── Chart tab buttons ──────────────────────────────────────── */
.mp-chart-tabs { display: flex; gap: 4px; }
.mp-chart-tabs .tab-btn {
    font-size: 12px; padding: 5px 14px;
    border-radius: 6px; color: var(--text-muted);
    border: 1.5px solid var(--border);
    background: var(--surface); cursor: pointer;
    transition: all .15s;
}
.mp-chart-tabs .tab-btn:hover { border-color: var(--mp-red); color: var(--mp-red); }
.mp-chart-tabs .tab-btn.active {
    background: var(--mp-red); color: #fff;
    border-color: var(--mp-red); font-weight: 600;
}

/* ─── Chart pane ─────────────────────────────────────────────── */
.jc-chart-box.mp-chart-pane { height: 260px; }
.jc-chart-box.mp-donut-box { height: 180px; }

/* ─── Progress ring ──────────────────────────────────────────── */
.mp-prog-ring-wrap { position: relative; width: 88px; height: 88px; flex-shrink: 0; }
.mp-prog-ring-wrap svg { transform: rotate(-90deg); }
.mp-prog-ring-center {
    position: absolute; inset: 0;
    display: flex; align-items: center; justify-content: center;
    font-size: 13px; font-weight: 700; color: var(--mp-red);
}

/* ─── Tables ─────────────────────────────────────────────────── */
.mp-table th {
    font-size: var(--jc-fs-meta); text-transform: uppercase; letter-spacing: .05em;
    color: var(--text-muted); font-weight: 600;
    padding: var(--jc-space-2) var(--jc-space-4);
    border-bottom: 1px solid var(--border);
    background: var(--surface-2);
    white-space: nowrap;
}
.mp-table td {
    padding: var(--jc-space-3) var(--jc-space-4); vertical-align: middle;
    border-bottom: 1px solid var(--border);
    font-size: 13px;
}
.mp-table tbody tr:last-child td { border-bottom: none; }
.mp-table tbody tr:hover { background: var(--surface-2); }
.mp-table { font-variant-numeric: tabular-nums; }

/* ─── Empty state ────────────────────────────────────────────── */
.mp-empty {
    display: flex; flex-direction: column;
    align-items: center; justify-content: center;
    padding: 36px var(--jc-space-5); text-align: center; color: var(--text-muted);
}
.mp-empty i { font-size: 2rem; margin-bottom: 10px; opacity: .35; }
.mp-empty p { font-size: 13px; margin: 0; }

/* ─── Shimmer skeleton ───────────────────────────────────────── */
@keyframes shimmer {
    0%   { background-position: -200% 0; }
    100% { background-position:  200% 0; }
}
.mp-skeleton {
    border-radius: 8px;
    background: linear-gradient(90deg,#f0f0f0 25%,#e4e4e4 50%,#f0f0f0 75%);
    background-size: 200% 100%;
    animation: shimmer 1.4s infinite;
}
[data-theme="dark"] .mp-skeleton {
    background: linear-gradient(90deg,var(--surface-2) 25%,var(--border) 50%,var(--surface-2) 75%);
    background-size: 200% 100%;
}
</style>

<!-- ── Breadcrumb ─────────────────────────────────────────────── -->
<nav class="mp-breadcrumb">
    <a href="#" onclick="showDashboard();return false;">
        <i class="fas fa-home"></i> Dashboard
    </a>
    <span class="sep">/</span>
    <a href="#" onclick="loadContent('my_members.php','My Members');return false;">
        My Members
    </a>
    <span class="sep">/</span>
    <span class="current"><?= $full_name ?> — Progress</span>
</nav>

<!-- ── Quick-action bar ───────────────────────────────────────── -->
<div class="mp-actions">
    <a href="#"
       onclick="loadContent('<?= $tr_next ? 'create_routine.php?session_id=' . (int)$tr_next['session_id'] : 'create_routine.php?member_id=' . $member_id ?>','Workout Planner');return false;"
       class="btn btn-primary-mp" title="<?= $tr_next ? 'Next session: ' . htmlspecialchars(trDayLabel($tr_next['session_date']) . ', ' . date('g:i A', strtotime($tr_next['start_time']))) : 'Nothing booked yet' ?>">
        <i class="fas fa-dumbbell me-1"></i><?= $tr_next && trHasPlan($tr_next) ? 'Edit next workout' : 'Plan workout' ?>
    </a>
    <a href="#" onclick="TR.book({member_id: <?= (int)$member_id ?>});return false;" class="btn btn-outline-mp">
        <i class="fas fa-calendar-plus me-1"></i>Book session
    </a>
    <a href="#"
       onclick="loadContent('schedule_calendar.php?view=list&member_id=<?= $member_id ?>','Sessions');return false;"
       class="btn btn-outline-mp">
        <i class="fas fa-calendar-alt"></i> Session History
    </a>
   
    <a href="#"
       onclick="loadContent('my_members.php','My Members');return false;"
       class="btn btn-neutral">
        <i class="fas fa-arrow-left"></i> Back to Members
    </a>
</div>

<!-- ── Profile + KPI card ─────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-body" style="padding: 20px 24px;">

        <div class="d-flex gap-3 align-items-center flex-wrap">
            <div class="mp-avatar"><?= $initials ?></div>
            <div style="flex:1; min-width:200px;">
                <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                    <h5 class="mb-0 fw-bold"><?= $full_name ?></h5>
                    <span class="badge <?= $is_active ? 'badge-success' : 'badge-warning' ?>">
                        <?= htmlspecialchars($member['membership_status']) ?>
                    </span>
                </div>
                <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                    <code style="font-size:11px;background:var(--surface-2);
                                 border:1px solid var(--border);border-radius:4px;
                                 padding:1px 7px;color:var(--text-muted)">
                        <?= htmlspecialchars($member['member_code']) ?>
                    </code>
                    <span class="badge badge-info"><?= htmlspecialchars($member['plan_name'] ?? 'Standard') ?></span>
                </div>
                <div class="d-flex flex-wrap" style="gap: 5px 18px;">
                    <span class="mp-info-row"><i class="fas fa-envelope"></i><?= htmlspecialchars($member['email']) ?></span>
                    <span class="mp-info-row"><i class="fas fa-phone"></i><?= htmlspecialchars($member['contact_number'] ?? 'N/A') ?></span>
                    <span class="mp-info-row"><i class="fas fa-bullseye"></i><?= $goal_label ?></span>
                    <span class="mp-info-row"><i class="fas fa-signal"></i><?= $level ?></span>
                    <span class="mp-info-row"><i class="fas fa-calendar-alt"></i>Joined <?= date('M d, Y', strtotime($member['created_at'])) ?></span>
                    <span class="mp-info-row"><i class="fas fa-clock"></i><?= $member['workout_days'] ?? 3 ?> days/week</span>
                    <?php if ($bw_latest && $bw_change !== null): ?>
                    <span class="mp-info-row">
                        <i class="fas fa-balance-scale"></i>
                        <?= htmlspecialchars($bw_first) ?> → <?= htmlspecialchars($bw_latest) ?> kg
                        <strong style="color:<?= $bw_change <= 0 ? 'var(--mp-green)' : 'var(--mp-red)' ?>; margin-left:3px;">
                            (<?= $bw_change >= 0 ? '+' : '' ?><?= $bw_change ?> kg)
                        </strong>
                    </span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- KPI strip -->
        <div class="d-flex mt-4" style="border:1px solid var(--border);border-radius:10px;overflow:hidden;flex-wrap:wrap;">
            <div class="mp-kpi">
                <div class="mp-kpi-value"><?= $sc['Completed'] ?></div>
                <div class="mp-kpi-label">Sessions Done</div>
            </div>
            <div class="mp-kpi">
                <div class="mp-kpi-value"><?= $stats['total_days'] ?? 0 ?></div>
                <div class="mp-kpi-label">Days Trained</div>
            </div>
            <div class="mp-kpi">
                <div class="mp-kpi-value"><?= number_format($stats['max_weight'] ?? 0, 1) ?><span style="font-size:.85rem">kg</span></div>
                <div class="mp-kpi-label">Personal Best</div>
            </div>
            <?php if ($bw_latest): ?>
            <div class="mp-kpi">
                <div class="mp-kpi-value"><?= number_format((float)$bw_latest, 1) ?><span style="font-size:.85rem">kg</span></div>
                <div class="mp-kpi-label">Body Weight</div>
            </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($member['health_conditions'])): ?>
        <div class="alert alert-warning mt-3 mb-0" style="font-size:13px;">
            <i class="fas fa-exclamation-triangle me-2"></i>
            <strong>Health Note:</strong> <?= htmlspecialchars($member['health_conditions']) ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ── Charts Row ─────────────────────────────────────────────── -->
<div class="row mb-4">

    <!-- Performance charts (tabbed) -->
    <div class="col-lg-7 mb-4 mb-lg-0">
        <!-- data-jc-chart-card: jcChart puts each chart's "Values" switch in this header
             (only the shown tab's switch is visible — see syncValueToggles below) -->
        <div class="card h-100" id="mpPerfCard" data-jc-chart-card>
            <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div class="card-header-title">
                    <i class="fas fa-chart-bar"></i> Performance Charts
                </div>
                <div class="jc-card-actions">
                    <!-- FIX 1: Plain buttons (not nav-links) with data-target attribute -->
                    <div class="mp-chart-tabs" role="tablist">
                        <button class="tab-btn active" data-chart-tab="sessions" aria-selected="true">
                            <i class="fas fa-calendar-check me-1"></i>Sessions
                        </button>
                        <button class="tab-btn" data-chart-tab="weight" aria-selected="false">
                            <i class="fas fa-balance-scale me-1"></i>Weight Trend
                        </button>
                    </div>
                </div>
            </div>

            <!-- Sessions pane -->
            <div id="chart-pane-sessions">
                <?php if ($has_monthly): ?>
                <div class="jc-chart-body">
                    <!-- Skeleton shown until chart.js renders -->
                    <div id="skel-sessions" class="mp-skeleton" style="height:260px;"></div>
                    <!-- Canvas wrapped in a sized div; hidden initially to allow Chart.js to measure correctly -->
                    <div class="jc-chart-box mp-chart-pane" id="wrap-sessions" style="display:none;">
                        <canvas id="sessionChart" role="img" aria-label="Bar chart of completed and scheduled sessions per month"></canvas>
                    </div>
                </div>
                <?php else: ?>
                <div class="mp-empty">
                    <i class="fas fa-calendar-times"></i>
                    <p>No session data in the last 6 months</p>
                </div>
                <?php endif; ?>
            </div>

            <!-- Weight-trend pane (hidden by default) -->
            <div id="chart-pane-weight" style="display:none;">
                <?php if ($has_bw_chart): ?>
                <div class="jc-chart-body">
                    <div id="skel-weight" class="mp-skeleton" style="height:260px;"></div>
                    <div class="jc-chart-box mp-chart-pane" id="wrap-weight" style="display:none;">
                        <canvas id="weightTrendChart" role="img" aria-label="Line chart of body weight over the last 90 days"></canvas>
                    </div>
                </div>
                <?php else: ?>
                <div class="mp-empty">
                    <i class="fas fa-balance-scale"></i>
                    <p>No weight data yet — log weight during sessions</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Doughnut + Active program -->
    <div class="col-lg-5">
        <div class="row h-100 g-4">

            <!-- Doughnut -->
            <div class="col-12">
                <div class="card" data-jc-chart-card>
                    <div class="card-header">
                        <div class="card-header-title"><i class="fas fa-chart-pie"></i> Session Breakdown</div>
                    </div>
                    <?php if ($total_sessions > 0): ?>
                    <!-- jcChart adds the list (status · count · share) beside the ring -->
                    <div class="jc-chart-body" data-jc-stack-at="300">
                        <div class="jc-chart-box mp-donut-box">
                            <canvas id="statusChart" role="img" aria-label="Doughnut chart of this member's sessions by status"></canvas>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="card-body" style="padding:16px 20px;">
                        <div class="mp-empty" style="padding:24px;">
                            <i class="fas fa-chart-pie"></i>
                            <p>No sessions recorded yet</p>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Active Program -->
            <div class="col-12">
                <div class="card">
                    <div class="card-header">
                        <div class="card-header-title"><i class="fas fa-dumbbell"></i> Active Program</div>
                        <a href="#"
                           onclick="loadContent('create_routine.php?member_id=<?= $member_id ?>','Workout Planner');return false;"
                           class="card-header-action">
                            Plan workout <i class="fas fa-arrow-right"></i>
                        </a>
                    </div>
                    <div class="card-body" style="padding:16px 20px;">
                        <?php if ($program): ?>
                        <div class="d-flex align-items-center gap-3">
                            <div class="mp-prog-ring-wrap">
                                <svg width="88" height="88" viewBox="0 0 88 88">
                                    <circle cx="44" cy="44" r="37" fill="none"
                                            stroke="var(--surface-2)" stroke-width="9"/>
                                    <circle cx="44" cy="44" r="37" fill="none"
                                            stroke="var(--mp-red)" stroke-width="9"
                                            stroke-dasharray="<?= round(2 * M_PI * 37, 2) ?>"
                                            stroke-dashoffset="<?= round(2 * M_PI * 37 * (1 - $progress_pct / 100), 2) ?>"
                                            stroke-linecap="round"/>
                                </svg>
                                <div class="mp-prog-ring-center"><?= $progress_pct ?>%</div>
                            </div>
                            <div style="flex:1;min-width:0;">
                                <div class="fw-semibold mb-1" style="font-size:13px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                                    <?= htmlspecialchars(html_entity_decode($program['program_name'], ENT_QUOTES)) ?>
                                </div>
                                <div class="text-muted mb-2" style="font-size:11px;">
                                    <?= $completed_days ?>/<?= $program['total_days'] ?? 0 ?> days &bull;
                                    <?= $program['duration_weeks'] ?>wk &bull;
                                    <?= $program['frequency_per_week'] ?>x/wk
                                </div>
                                <div style="height:6px;border-radius:3px;background:var(--surface-2);overflow:hidden;">
                                    <div style="height:100%;width:<?= $progress_pct ?>%;background:var(--mp-red);border-radius:3px;transition:.4s"></div>
                                </div>
                            </div>
                        </div>
                        <?php else: ?>
                        <div class="mp-empty" style="padding:20px;">
                            <i class="fas fa-dumbbell"></i>
                            <p class="mb-2">No active program</p>
                            <a href="#"
                               onclick="loadContent('create_routine.php?member_id=<?= $member_id ?>','Workout Planner');return false;"
                               class="btn btn-sm btn-danger"><i class="fas fa-dumbbell me-1"></i>Plan a workout</a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<!-- ── Milestones + Session History ───────────────────────────── -->
<div class="row mb-4">
    <div class="col-md-5 mb-4 mb-md-0">
        <div class="card h-100">
            <div class="card-header">
                <div class="card-header-title"><i class="fas fa-trophy"></i> Milestones</div>
            </div>
            <?php if (count($milestones) > 0): ?>
            <div class="table-responsive">
                <table class="mp-table w-100">
                    <thead>
                        <tr><th>Exercise</th><th>Type</th><th>Value</th><th>Date</th></tr>
                    </thead>
                    <tbody>
                    <?php
                    // reps_pr / time_pr: bodyweight moves are recorded in reps, holds in seconds
                    $m_labels  = ['weight_pr'=>'Weight PR','reps_pr'=>'Reps PR','time_pr'=>'Hold PR','volume_pr'=>'Volume PR','consistency'=>'Consistency'];
                    $m_classes = ['weight_pr'=>'badge-danger','reps_pr'=>'badge-danger','time_pr'=>'badge-danger','volume_pr'=>'badge-neutral','consistency'=>'badge-neutral'];
                    $m_units   = ['weight_pr'=>' kg','reps_pr'=>' reps','time_pr'=>' sec'];
                    foreach ($milestones as $m):
                        $lbl = $m_labels[$m['milestone_type']]  ?? $m['milestone_type'];
                        $cls = $m_classes[$m['milestone_type']] ?? 'badge-neutral';
                    ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars($m['exercise_name']) ?></td>
                            <td><span class="badge <?= $cls ?>"><?= $lbl ?></span></td>
                            <td><?= htmlspecialchars($m['milestone_value']) . ($m_units[$m['milestone_type']] ?? '') ?></td>
                            <td class="text-muted" style="white-space:nowrap"><?= date('M d, Y', strtotime($m['achieved_date'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="mp-empty"><i class="fas fa-trophy"></i><p>No milestones recorded yet</p></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="col-md-7">
        <div class="card h-100">
            <div class="card-header">
                <div class="card-header-title"><i class="fas fa-history"></i> Recent Sessions</div>
                <a href="#"
                   onclick="loadContent('schedule_calendar.php?view=list&member_id=<?= $member_id ?>','Sessions');return false;"
                   class="card-header-action">View All <i class="fas fa-arrow-right"></i></a>
            </div>
            <?php if (count($sessions) > 0): ?>
            <div class="table-responsive">
                <table class="mp-table w-100">
                    <thead>
                        <tr><th>Date</th><th>Time</th><th>Type</th><th>Status</th><th></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($sessions as $s): ?>
                        <tr>
                            <td class="fw-semibold" style="white-space:nowrap">
                                <?= date('M d, Y', strtotime($s['session_date'])) ?>
                            </td>
                            <td class="text-muted" style="white-space:nowrap;font-size:12px;">
                                <?= date('g:i A', strtotime($s['start_time'])) ?>
                                <?php if (!empty($s['end_time']) && $s['end_time'] !== $s['start_time']): ?>
                                <span style="opacity:.4">–</span><?= date('g:i A', strtotime($s['end_time'])) ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge badge-neutral" style="white-space:nowrap;">
                                    <?= htmlspecialchars($s['session_type'] ?? '—') ?>
                                </span>
                            </td>
                            <td><?= getStatusBadge($s['status']) ?></td>
                            <td class="jc-staff" style="white-space:nowrap;text-align:right">
                                <?php $tr = $tr_rows[(int)$s['session_id']] ?? null; if ($tr): ?>
                                <?= trActionButton($tr, trNextAction($tr)) ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="mp-empty"><i class="fas fa-calendar-times"></i><p>No sessions recorded yet</p></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ── Plateau Watch — exercises with no weight gain across the last 3 sessions ── -->
<div class="row mb-4">
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <div class="card-header-title"><i class="fas fa-chart-line" style="color:var(--mp-amber, #f59e0b);"></i> Plateau Watch</div>
            </div>
            <?php if (count($plateaus) > 0): ?>
            <div class="table-responsive">
                <table class="mp-table w-100">
                    <thead>
                        <tr><th>Exercise</th><th>Stuck At</th><th>Weight 3 Sessions Ago</th><th>Sessions Logged</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($plateaus as $p): ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars($p['exercise_name']) ?></td>
                            <td><?= htmlspecialchars((string)$p['latest_weight']) ?> kg</td>
                            <td class="text-muted"><?= htmlspecialchars((string)$p['weight_n_sessions_ago']) ?> kg</td>
                            <td class="text-muted"><?= (int)$p['sessions'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="mp-empty"><i class="fas fa-chart-line"></i><p>No plateaus detected — progress looks healthy</p></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ── Scripts ────────────────────────────────────────────────── -->
<script>
(function () {
    // Every chart here goes through jcChart (assets/js/jc-ui.js): the trainer
    // shell's red palette, the numbers on the chart, and a "Values" switch in
    // the card header to hide them (remembered per chart in this browser).
    if (typeof jcChart !== 'function') return;

    // ── Helper: hide skeleton, show canvas wrapper ───────────────
    function revealCanvas(skelId, wrapId) {
        const s = document.getElementById(skelId);
        const w = document.getElementById(wrapId);
        if (s) s.remove();
        if (w) w.style.display = '';
    }

    // ── Chart registries ─────────────────────────────────────────
    const charts   = {};  // keyed by chart name
    const inited   = {};  // keyed by tab id

    // ── Session Activity Chart ───────────────────────────────────
    function initSessionChart() {
        <?php if ($has_monthly): ?>
        revealCanvas('skel-sessions', 'wrap-sessions');
        charts.session = jcChart('sessionChart', {
            type: 'bar',
            labels: <?= $chart_months ?>,
            series: [
                { label: 'Completed',       data: <?= $chart_completed ?> },
                { label: 'Total Scheduled', data: <?= $chart_total ?>, color: 'red-4' }   // the soft red behind "Completed"
            ],
            format: v => (Number(v) || 0) + ' sessions',
            labelFormat: 'number',
            emptyText: 'No session data in the last 6 months',
            options: { scales: { y: { ticks: { precision: 0, callback: v => v } } } }
        });
        <?php endif; ?>
    }

    // ── Weight Trend Chart ────────────────────────────────────────
    function initWeightTrendChart() {
        <?php if ($has_bw_chart): ?>
        revealCanvas('skel-weight', 'wrap-weight');
        const kg = v => (Number(v) || 0).toLocaleString('en-US', { maximumFractionDigits: 1 }) + ' kg';
        charts.weight = jcChart('weightTrendChart', {
            type: 'line',
            // "2026-10-03" → "Oct 3"
            labels: <?= $chart_bw_dates ?>.map(d => new Date(String(d).slice(0, 10) + 'T00:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric' })),
            series: [{ label: 'Body weight', data: <?= $chart_bw_vals ?> }],
            format: kg,
            labelFormat: 'number',
            emptyText: 'No weight data yet — log weight during sessions',
            options: { scales: { y: { beginAtZero: false, grace: '5%' } } }
        });
        <?php endif; ?>
    }

    // Both tab charts share the card header: show only the shown chart's "Values" switch
    function syncValueToggles(active) {
        const shownId = active === 'weight' ? 'weightTrendChart' : 'sessionChart';
        document.querySelectorAll('#mpPerfCard .jc-values-toggle').forEach(t => {
            t.style.display = t.getAttribute('data-jc-for') === shownId ? '' : 'none';
        });
    }

    // ── Tab switcher (FIX: proper show/hide + lazy init + resize) ─
    const tabBtns = document.querySelectorAll('.mp-chart-tabs .tab-btn');
    const panes   = {
        sessions: document.getElementById('chart-pane-sessions'),
        weight:   document.getElementById('chart-pane-weight'),
    };

    tabBtns.forEach(btn => {
        btn.addEventListener('click', function () {
            const target = this.dataset.chartTab;

            // Toggle button states
            tabBtns.forEach(b => {
                b.classList.remove('active');
                b.setAttribute('aria-selected', 'false');
            });
            this.classList.add('active');
            this.setAttribute('aria-selected', 'true');

            // Show/hide panes
            Object.entries(panes).forEach(([key, el]) => {
                if (!el) return;
                el.style.display = key === target ? '' : 'none';
            });

            // Lazy init + resize
            if (target === 'sessions') {
                if (!inited.sessions) { initSessionChart(); inited.sessions = true; }
                else if (charts.session) charts.session.resize();
            }
            if (target === 'weight') {
                if (!inited.weight) { initWeightTrendChart(); inited.weight = true; }
                else if (charts.weight) charts.weight.resize();
            }
            syncValueToggles(target);
        });
    });

    // Init default (sessions) immediately after DOM is ready
    initSessionChart();
    inited.sessions = true;

    // ── Doughnut ─────────────────────────────────────────────────
    <?php if ($total_sessions > 0): ?>
    jcChart('statusChart', {
        type: 'doughnut',
        labels: ['Completed','Scheduled','Cancelled','No-Show'],
        series: [{ label: 'Sessions', data: [<?= (int)$sc['Completed'] ?>, <?= (int)$sc['Scheduled'] ?>, <?= (int)$sc['Cancelled'] ?>, <?= (int)$sc['No-Show'] ?>] }],
        centerLabel: 'sessions'
    });
    <?php endif; ?>

})(); // end IIFE
</script>

<!-- "Complete Session" now routes to the canonical record_session.php flow
     (dashboard/sessions/calendar all use the same entry point) instead of
     this page's own separate, simpler write path — retired to avoid two
     independently-drifting implementations of "complete a session"
     (different notifications, different stats touched). See
     trainer/record_session.php. -->