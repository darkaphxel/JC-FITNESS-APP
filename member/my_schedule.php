<?php
// ============================================
// MY SCHEDULE - CALENDAR STYLE (SPA Compatible)
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        // fallback: instantiate if no singleton
        $session = new Session();
    } else {
        $session = null;
    }
}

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
$auth->requireRole(['member']);
require_once __DIR__ . '/membership_gate.php';
jcGate('page', 'My Schedule');

$session = Session::getInstance();
$user_id = $session->getUserId();
$db = Database::getInstance();

$is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
// Fragment only — a direct visit (bookmark, email link) opens it inside the portal shell.
if (!$is_ajax) {
    header('Location: dashboard.php?page=my_schedule');
    exit();
}

$member = $db->query("SELECT m.*, u.first_name, u.last_name, u.profile_photo, mp.plan_name, mp.features AS plan_features
                      FROM members m
                      JOIN users u ON m.user_id = u.user_id
                      LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
                      WHERE m.user_id = :user_id")
             ->bind(':user_id', $user_id)
             ->single();

// ── RS-1: trainer access — PT sessions left, or an old Premium plan (includes/pt_packages.php) ──
require_once '../includes/pt_packages.php';
$rs_access     = jcMemberTrainerAccess((int)$member['member_id']);
$rs_is_premium = $rs_access['access'];
// PT used up (a package that was active): the page stays open on their history
$rs_pt_done    = !$rs_is_premium && jcMemberHadPt((int)$member['member_id']);

$view = $_GET['view'] ?? 'month';
$selected_date = isset($_GET['date']) ? $_GET['date'] : date('Y-m-d');

function getProfilePhotoUrl(string $photo_path): string {
    if (empty($photo_path)) return '';
    $full = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $photo_path;
    if (file_exists($full)) {
        return BASE_PATH . '/' . $photo_path . '?v=' . filemtime($full);
    }
    return '';
}
$photoUrl = getProfilePhotoUrl($member['profile_photo'] ?? '');

// Same trainer-access rule as $rs_is_premium above, not a "premium"
// substring in the plan name.
$plan_badge_class = 'success';
if ($rs_is_premium) {
    $plan_badge_class = 'danger';
} elseif (stripos($member['plan_name'] ?? '', 'quarterly') !== false) {
    $plan_badge_class = 'info';
} elseif (stripos($member['plan_name'] ?? '', 'annual') !== false) {
    $plan_badge_class = 'warning';
}

$all_sessions = $db->query("SELECT s.*, 
                             DATE_FORMAT(s.session_date, '%Y-%m-%d') as session_date_formatted,
                             DATE_FORMAT(s.start_time, '%h:%i %p') as time_formatted,
                             CONCAT(tu.first_name, ' ', tu.last_name) as trainer_name,
                             sr.rating AS my_rating
                             FROM sessions s
                             LEFT JOIN trainers t ON s.trainer_id = t.trainer_id
                             LEFT JOIN users tu ON t.user_id = tu.user_id
                             LEFT JOIN session_ratings sr ON s.session_id = sr.session_id
                             WHERE s.member_id = :member_id
                             ORDER BY s.session_date, s.start_time")
                    ->bind(':member_id', $member['member_id'])
                    ->resultSet();

$sessions_by_date = [];
foreach ($all_sessions as $session) {
    $date = $session['session_date_formatted'];
    if (!isset($sessions_by_date[$date])) {
        $sessions_by_date[$date] = [];
    }
    $sessions_by_date[$date][] = $session;
}

// Booked sessions the trainer can't make (on leave, branch changed their
// hours): banner + flags; the trainer picks a new time (includes/session_alerts.php)
require_once __DIR__ . '/../includes/session_alerts.php';
$session_alerts = jcSessionAlerts($db, ['member_id' => (int)$member['member_id']]);
$alert_by_sid = [];
foreach ($session_alerts as $a) $alert_by_sid[$a['session_id']] = $a;
$sessAlert = function ($s) use ($alert_by_sid) { return $alert_by_sid[(int)$s['session_id']] ?? null; };

$workout_schedules = $db->query(
    "SELECT ws.schedule_id, ws.scheduled_date, ws.status, ws.notes,
            wd.day_id, wd.day_name, wd.focus_area, wd.duration_minutes, wd.day_number,
            wp.program_id, wp.program_name, wp.difficulty_level, wp.program_type, wp.created_by,
            CONCAT(tu.first_name, ' ', tu.last_name) as trainer_name,
            t.trainer_id
     FROM workout_schedule ws
     LEFT JOIN workout_days wd ON ws.workout_day_id = wd.day_id
     LEFT JOIN workout_programs wp ON ws.program_id = wp.program_id
     LEFT JOIN trainers t ON ws.trainer_id = t.trainer_id
     LEFT JOIN users tu ON t.user_id = tu.user_id
     LEFT JOIN sessions ss ON ss.session_id = ws.session_id
     WHERE ws.member_id = :member_id
       AND wp.is_active = 1
       AND (ss.session_id IS NULL OR ss.status <> 'Cancelled')   -- not the workout of a cancelled trainer session
     ORDER BY ws.scheduled_date, wd.day_number")
    ->bind(':member_id', $member['member_id'])
    ->resultSet();

$schedules_by_date = [];
foreach ($workout_schedules as $ws) {
    $schedules_by_date[$ws['scheduled_date']][] = $ws;
}

$assigned_trainer = null;
if (!empty($member['primary_trainer_id'])) {
    $assigned_trainer = $db->query(
        "SELECT t.*, u.first_name, u.last_name, u.email, u.contact_number
         FROM trainers t JOIN users u ON t.user_id = u.user_id
         WHERE t.trainer_id = :tid AND t.is_active = 1")
        ->bind(':tid', $member['primary_trainer_id'])
        ->single();
}

$current_date = date('Y-m-d');
$upcoming_count = 0;
$past_count = 0;
$today_count = 0;

foreach ($all_sessions as $session) {
    if ($session['session_date'] >= $current_date) {
        // Same status filter as the "Upcoming Sessions" stat on
        // dashboard.php — a Cancelled/No-Show session dated today-or-later
        // isn't actually upcoming, so it shouldn't inflate this pill.
        if (in_array($session['status'], ['Scheduled', 'Confirmed'], true)) {
            $upcoming_count++;
        }
    } else {
        $past_count++;
    }
    if ($session['session_date'] == $current_date) {
        $today_count++;
    }
}

$upcoming_workout_count = count(array_filter($workout_schedules, function($ws) use ($current_date) {
    return $ws['scheduled_date'] >= $current_date && $ws['status'] === 'Scheduled';
}));

$unread_count = getUnreadCount($user_id);

function getDaySessions($date, $sessions_by_date) {
    return $sessions_by_date[$date] ?? [];
}

function h($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

if ($is_ajax) {
?>

<!-- ========== AJAX CONTENT START ========== -->
<?php
$sched_tab = 'sessions';
$sched_sessions_locked = !$rs_is_premium && !$rs_pt_done;
include __DIR__ . '/schedule_tabs_widget.php';
// Trainer sessions come with personal training — members who never had it get the PT card instead
if ($sched_sessions_locked) { include __DIR__ . '/schedule_locked_widget.php'; exit; }
?>

<?php if ($rs_pt_done): ?>
<!-- Every PT session used: the history stays, booking more needs a new package -->
<section class="pt-out mb-5" aria-labelledby="ptOutTitle">
    <span class="pt-out-icon" aria-hidden="true"><i class="fas fa-dumbbell"></i></span>
    <div class="pt-out-text">
        <div class="pt-out-title" id="ptOutTitle"><?= $rs_access['pending'] ? 'Your new PT package is on its way' : 'You\'ve used all your PT sessions' ?></div>
        <div class="pt-out-sub"><?= $rs_access['pending']
            ? 'The front desk is verifying your payment. Your trainer can book you again as soon as it\'s active.'
            : 'Your past sessions are below, and you can still rate them. Add a package so your trainer can book your next one.' ?></div>
    </div>
    <?php if (!$rs_access['pending']): ?>
    <button type="button" class="pt-out-btn" onclick="loadContent('payments.php?pt=1','My Payments')"><i class="fas fa-plus"></i>Add PT sessions</button>
    <?php endif; ?>
</section>
<?php endif; ?>

<!-- Stats Row -->
<div class="stats-row mb-5">
    <div class="stat-pill">
        <span class="stat-pill-value"><?= h($upcoming_count) ?></span>
        <span class="stat-pill-label">Upcoming Sessions</span>
    </div>
    <div class="stat-pill stat-pill--today">
        <span class="stat-pill-value"><?= h($today_count) ?></span>
        <span class="stat-pill-label">Today</span>
    </div>
    <div class="stat-pill stat-pill--workout">
        <span class="stat-pill-value"><?= h($upcoming_workout_count) ?></span>
        <span class="stat-pill-label">Workouts Ahead</span>
    </div>
</div>

<?php if ($session_alerts): $n_alerts = count($session_alerts); ?>
<!-- Booked sessions the trainer can't make (includes/session_alerts.php) -->
<section class="sched-alert mb-5" aria-labelledby="schedAlertTitle">
    <div class="sched-alert-head">
        <span class="sched-alert-icon" aria-hidden="true"><i class="fas fa-calendar-xmark"></i></span>
        <div>
            <div class="sched-alert-title" id="schedAlertTitle"><?= $n_alerts === 1 ? 'A session needs a new time' : $n_alerts . ' sessions need a new time' ?></div>
            <div class="sched-alert-sub">Your trainer can't make <?= $n_alerts === 1 ? 'this booking' : 'these bookings' ?> any more. They'll pick a new time and you'll get a notification.</div>
        </div>
    </div>
    <ul class="sched-alert-list">
        <?php foreach ($session_alerts as $a): ?>
        <li>
            <button type="button" class="sched-alert-row" onclick="schedNav('my_schedule.php?view=day&date=<?= h($a['date']) ?>')">
                <span class="sched-alert-when"><?= h(date('D, M j', strtotime($a['date']))) ?> · <?= h(jcAvailLabel($a['start'])) ?></span>
                <span class="sched-alert-why">with <?= h($a['trainer_name']) ?> · <?= h(jcSessionAlertWhy($a, 'member')) ?></span>
                <i class="fas fa-chevron-right" aria-hidden="true"></i>
            </button>
        </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php if ($assigned_trainer): ?>
<!-- Trainer Banner -->
<div class="trainer-banner mb-5">
    <div class="trainer-banner-avatar">
        <?= strtoupper(substr($assigned_trainer['first_name'],0,1).substr($assigned_trainer['last_name'],0,1)) ?>
    </div>
    <div class="trainer-banner-info">
        <span class="trainer-banner-label">Your Trainer</span>
        <span class="trainer-banner-name"><?= h($assigned_trainer['first_name'].' '.$assigned_trainer['last_name']) ?></span>
    </div>
    <i class="fas fa-dumbbell trainer-banner-icon"></i>
</div>
<?php endif; ?>

<!-- View Toggle -->
<div class="view-toggle-row mb-4">
    <div class="view-toggle-group">
        <button class="vtoggle-btn <?= $view == 'month' ? 'vtoggle-btn--active' : '' ?>"
                onclick="schedNav('my_schedule.php?view=month&date=<?= h($selected_date) ?>')">
            <i class="fas fa-calendar-alt"></i><span>Month</span>
        </button>
        <button class="vtoggle-btn <?= $view == 'week' ? 'vtoggle-btn--active' : '' ?>"
                onclick="schedNav('my_schedule.php?view=week&date=<?= h($selected_date) ?>')">
            <i class="fas fa-calendar-week"></i><span>Week</span>
        </button>
        <button class="vtoggle-btn <?= $view == 'day' ? 'vtoggle-btn--active' : '' ?>"
                onclick="schedNav('my_schedule.php?view=day&date=<?= h($selected_date) ?>')">
            <i class="fas fa-calendar-day"></i><span>Day</span>
        </button>
    </div>
</div>

<!-- Calendar Card -->
<div class="cal-card">
    <!-- Calendar Header -->
    <div class="cal-card-head">
        <div class="cal-period-label">
            <?php 
            if ($view == 'month') {
                echo date('F Y', strtotime($selected_date));
            } elseif ($view == 'week') {
                $week_start = date('M d', strtotime('monday this week', strtotime($selected_date)));
                $week_end = date('M d, Y', strtotime('sunday this week', strtotime($selected_date)));
                echo "$week_start – $week_end";
            } else {
                echo date('l, F j, Y', strtotime($selected_date));
            }
            ?>
        </div>
        <div class="cal-nav-group">
            <?php
            if ($view == 'month') {
                $prev_date = date('Y-m-d', strtotime('-1 month', strtotime($selected_date)));
                $next_date = date('Y-m-d', strtotime('+1 month', strtotime($selected_date)));
            } elseif ($view == 'week') {
                $prev_date = date('Y-m-d', strtotime('-7 days', strtotime($selected_date)));
                $next_date = date('Y-m-d', strtotime('+7 days', strtotime($selected_date)));
            } else {
                $prev_date = date('Y-m-d', strtotime('-1 day', strtotime($selected_date)));
                $next_date = date('Y-m-d', strtotime('+1 day', strtotime($selected_date)));
            }
            ?>
            <button class="cal-nav-btn" onclick="schedNav('my_schedule.php?view=<?= h($view) ?>&date=<?= h($prev_date) ?>')">
                <i class="fas fa-chevron-left"></i>
            </button>
            <button class="cal-today-btn" onclick="schedNav('my_schedule.php?view=<?= h($view) ?>&date=<?= date('Y-m-d') ?>')">
                Today
            </button>
            <button class="cal-nav-btn" onclick="schedNav('my_schedule.php?view=<?= h($view) ?>&date=<?= h($next_date) ?>')">
                <i class="fas fa-chevron-right"></i>
            </button>
        </div>
    </div>

    <?php if($view == 'month'): 
        $first_day = mktime(0,0,0, date('m', strtotime($selected_date)), 1, date('Y', strtotime($selected_date)));
        $days_in_month = date('t', $first_day);
        $start_offset = date('w', $first_day);
        $start_offset = $start_offset == 0 ? 6 : $start_offset - 1;
    ?>
    <div class="cal-grid-wrap">
        <!-- Weekday headers -->
        <div class="cal-grid-head">
            <?php foreach(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $wd): ?>
                <div class="cal-wday"><?= $wd ?></div>
            <?php endforeach; ?>
        </div>
        <!-- Days grid -->
        <div class="cal-grid-body">
            <?php for($i = 0; $i < $start_offset; $i++): ?>
                <div class="cal-cell cal-cell--empty"></div>
            <?php endfor; ?>
            <?php for($day = 1; $day <= $days_in_month; $day++): 
                $date = sprintf('%04d-%02d-%02d', date('Y', strtotime($selected_date)), date('m', strtotime($selected_date)), $day);
                $is_today = $date == date('Y-m-d');
                $day_sessions = getDaySessions($date, $sessions_by_date);
                $session_count = count($day_sessions);
                $day_workouts = $schedules_by_date[$date] ?? [];
                $workout_count = count($day_workouts);
                $day_alert = (bool)array_filter($day_sessions, $sessAlert);
            ?>
                <div class="cal-cell <?= $is_today ? 'cal-cell--today' : '' ?> <?= ($session_count > 0 || $workout_count > 0) ? 'cal-cell--has-events' : '' ?>"
                     onclick="schedNav('my_schedule.php?view=day&date=<?= h($date) ?>')">
                    <span class="cal-day-num"><?= $day ?></span>
                    <div class="cal-dot-row">
                        <?php if($day_alert): ?>
                            <span class="cal-dot cal-dot--alert" title="A session needs a new time"></span>
                        <?php elseif($session_count > 0): ?>
                            <span class="cal-dot cal-dot--session" title="<?= $session_count ?> session(s)"></span>
                        <?php endif; ?>
                        <?php if($workout_count > 0): ?>
                            <span class="cal-dot cal-dot--workout" title="Workout scheduled"></span>
                        <?php endif; ?>
                    </div>
                    <?php if($workout_count > 0): ?>
                        <div class="cal-cell-label"><?= h($day_workouts[0]['focus_area'] ?? 'Workout') ?></div>
                    <?php endif; ?>
                </div>
            <?php endfor; ?>
        </div>
        <!-- Legend -->
        <div class="cal-legend">
            <span class="cal-legend-item"><span class="cal-dot cal-dot--session"></span> Trainer Session</span>
            <span class="cal-legend-item"><span class="cal-dot cal-dot--workout"></span> Workout Day</span>
            <?php if ($session_alerts): ?><span class="cal-legend-item"><span class="cal-dot cal-dot--alert"></span> Needs a new time</span><?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if($view == 'week'):
        $week_start_ts = strtotime('monday this week', strtotime($selected_date));
    ?>
    <div class="week-view-wrap">
        <?php for($d = 0; $d < 7; $d++):
            $ts = strtotime("+{$d} days", $week_start_ts);
            $date = date('Y-m-d', $ts);
            $is_today = $date == date('Y-m-d');
            $day_sessions = getDaySessions($date, $sessions_by_date);
            $day_workouts = $schedules_by_date[$date] ?? [];
            $has_events = !empty($day_sessions) || !empty($day_workouts);
        ?>
        <div class="week-row <?= $is_today ? 'week-row--today' : '' ?>" onclick="schedNav('my_schedule.php?view=day&date=<?= h($date) ?>')">
            <div class="week-row-date">
                <span class="week-row-dayname"><?= date('D', $ts) ?></span>
                <span class="week-row-daynum <?= $is_today ? 'week-row-daynum--today' : '' ?>"><?= date('j', $ts) ?></span>
            </div>
            <div class="week-row-events">
                <?php if(empty($day_sessions) && empty($day_workouts)): ?>
                    <span class="week-row-empty">–</span>
                <?php endif; ?>
                <?php foreach($day_workouts as $ws): ?>
                    <div class="week-event week-event--workout">
                        <i class="fas fa-dumbbell"></i> <?= h($ws['focus_area'] ?? 'Workout') ?>
                    </div>
                <?php endforeach; ?>
                <?php foreach($day_sessions as $sess): $al = $sessAlert($sess); ?>
                    <div class="week-event week-event--session<?= $al ? ' week-event--alert' : '' ?>"<?= $al ? ' title="' . h(jcSessionAlertWhy($al, 'member')) . '"' : '' ?>>
                        <i class="fas <?= $al ? 'fa-triangle-exclamation' : 'fa-user' ?>"></i> <?= date('g:i A', strtotime($sess['start_time'])) ?><?= $al ? ' · needs a new time' : '' ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endfor; ?>
    </div>
    <?php endif; ?>

    <?php if($view == 'day'):
        $day_sessions = getDaySessions($selected_date, $sessions_by_date);
        $day_workouts = $schedules_by_date[$selected_date] ?? [];
        $nothing_today = empty($day_sessions) && empty($day_workouts);
    ?>
    <div class="day-view-wrap">
        <?php if($nothing_today): ?>
            <div class="day-empty">
                <div class="day-empty-icon"><i class="fas fa-moon"></i></div>
                <strong>Rest Day</strong>
                <p>No workouts or sessions scheduled.</p>
            </div>
        <?php else: ?>

            <?php if(!empty($day_workouts)): ?>
            <div class="day-section-label"><i class="fas fa-dumbbell" style="color:#22c55e;"></i> Workout Program</div>
            <?php foreach($day_workouts as $ws): ?>
                <div class="day-event-card day-event-card--workout">
                    <div class="day-event-accent day-event-accent--workout"></div>
                    <div class="day-event-body">
                        <div class="day-event-title"><?= h($ws['focus_area'] ?? $ws['day_name'] ?? 'Workout Day') ?></div>
                        <div class="day-event-meta">
                            <span><i class="fas fa-clock"></i> <?= h($ws['duration_minutes'] ?? 60) ?> min</span>
                            <span><i class="fas fa-signal"></i> <?= ucfirst(h($ws['difficulty_level'] ?? 'Beginner')) ?></span>
                        </div>
                        <div class="day-event-footer">
                            <span class="day-event-program"><i class="fas fa-clipboard-list"></i> <?= h($ws['program_name']) ?></span>
                            <?php $modal_day_id = !empty($ws['workout_day_id']) ? $ws['workout_day_id'] : $ws['day_id']; ?>
                            <button class="day-event-cta" onclick="openWorkoutModal(<?= (int)$modal_day_id ?>, <?= (int)$ws['program_id'] ?>)">
                                View Workout <i class="fas fa-arrow-right"></i>
                            </button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php endif; ?>

            <?php if(!empty($day_sessions)): ?>
            <div class="day-section-label" style="<?= !empty($day_workouts) ? 'margin-top:28px;' : '' ?>">
                <i class="fas fa-user-check" style="color:var(--red);"></i> Trainer Sessions
            </div>
            <?php foreach($day_sessions as $session): $al = $sessAlert($session); ?>
                <div class="day-event-card day-event-card--session">
                    <div class="day-event-accent day-event-accent--session<?= $al ? ' day-event-accent--alert' : '' ?>"></div>
                    <div class="day-event-body">
                        <div class="day-event-time"><?= date('g:i A', strtotime($session['start_time'])) ?></div>
                        <div class="day-event-title"><?= h($session['trainer_name'] ?? 'Trainer') ?></div>
                        <?php
                            $status_map = ['Scheduled' => 'status--blue', 'Completed' => 'status--green', 'Cancelled' => 'status--grey'];
                            $status_cls = $status_map[$session['status']] ?? 'status--grey';
                        ?>
                        <?php if ($al): ?>
                            <span class="status-badge status--alert"><i class="fas fa-triangle-exclamation"></i> Needs a new time</span>
                            <div class="day-event-alert"><?= h(jcSessionAlertWhy($al, 'member')) ?>. Your trainer will pick a new time and you'll get a notification.</div>
                        <?php else: ?>
                        <span class="status-badge <?= $status_cls ?>"><?= h($session['status']) ?></span>
                        <?php endif; ?>
                        <?php // ── RS-1: trainer rating entry point ──
                        if ($session['status'] === 'Completed' && !empty($session['trainer_id'])):
                            if ($session['my_rating'] !== null): ?>
                                <span class="status-badge rate-chip--done" title="You rated this session">
                                    <i class="fas fa-star"></i> Rated <?= (int)$session['my_rating'] ?>/5
                                </span>
                            <?php elseif ($rs_is_premium || !empty($session['pt_package_id'])): /* jcSessionRatable */ ?>
                                <button class="rate-btn" onclick="openRatingModal(<?= (int)$session['session_id'] ?>)">
                                    <i class="fas fa-star"></i> Rate
                                </button>
                            <?php endif;
                        endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php endif; ?>

        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<!-- Workout Modal -->
<div class="modal fade" id="trainerWorkoutModal" tabindex="-1" aria-hidden="true" onclick="if(event.target===this)closeWorkoutModal()">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header jc-modal-header--red">
                <div class="jc-modal-title" id="wModalTitle"><i class="fas fa-dumbbell"></i> Workout Details</div>
                <button type="button" class="jc-modal-close" onclick="closeWorkoutModal()"><i class="fas fa-times"></i></button>
            </div>
            <div id="wModalBody" class="jc-modal-body" style="max-height:70vh;overflow-y:auto;">
                <div class="wmodal-loading"><i class="fas fa-spinner fa-spin"></i> Loading...</div>
            </div>
        </div>
    </div>
</div>

<!-- RS-1: Trainer Rating Modal -->
<div class="modal fade" id="sessionRatingModal" tabindex="-1" aria-hidden="true" onclick="if(event.target===this)closeRatingModal()">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header jc-modal-header--red">
                <div class="jc-modal-title"><i class="fas fa-star"></i> Rate Your Session</div>
                <button type="button" class="jc-modal-close" onclick="closeRatingModal()"><i class="fas fa-times"></i></button>
            </div>
            <div id="rModalBody" class="jc-modal-body" style="max-height:70vh;overflow-y:auto;">
                <div class="wmodal-loading"><i class="fas fa-spinner fa-spin"></i> Loading...</div>
            </div>
        </div>
    </div>
</div>

<style>
/* ===== SCHEDULE PAGE STYLES ===== */
/* Page header + Sessions/Attendance tabs: schedule_tabs_widget.php */

/* Stats Row */
.stats-row {
    display: flex;
    gap: var(--jc-space-3);
    flex-wrap: wrap;
}
.stat-pill {
    flex: 1;
    min-width: 120px;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: var(--jc-space-5);
    display: flex;
    flex-direction: column;
    gap: var(--jc-space-1);
    transition: box-shadow .18s ease, transform .18s ease;
}
.stat-pill:hover { box-shadow: 0 4px 16px rgba(0,0,0,.08); transform: translateY(-1px); }
.stat-pill--today { border-color: var(--red); background: var(--red-soft); }
.stat-pill--workout { border-color: rgba(34,197,94,.3); background: rgba(34,197,94,.05); }
.stat-pill-value {
    font-size: var(--jc-fs-hero);
    font-weight: 800;
    line-height: 1;
    color: var(--text);
    letter-spacing: -1px;
    font-variant-numeric: tabular-nums;
}
.stat-pill--today .stat-pill-value { color: var(--red); }
.stat-pill--workout .stat-pill-value { color: #16a34a; }
.stat-pill-label { font-size: var(--jc-fs-meta); font-weight: 600; color: var(--text-muted); text-transform: uppercase; letter-spacing: .05em; }

/* Trainer Banner */
.trainer-banner {
    display: flex;
    align-items: center;
    gap: 16px;
    background: linear-gradient(135deg, var(--red) 0%, #c82333 100%);
    border-radius: 14px;
    padding: 16px 22px;
    color: white;
    position: relative;
    overflow: hidden;
}
.trainer-banner::before {
    content: '';
    position: absolute;
    right: -20px; top: -20px;
    width: 120px; height: 120px;
    border-radius: 50%;
    background: rgba(255,255,255,.07);
}
.trainer-banner-avatar {
    width: 44px; height: 44px;
    border-radius: 50%;
    background: rgba(255,255,255,.2);
    display: flex; align-items: center; justify-content: center;
    font-size: 16px; font-weight: 700;
    flex-shrink: 0;
    border: 2px solid rgba(255,255,255,.35);
}
.trainer-banner-info { display: flex; flex-direction: column; gap: 2px; }
.trainer-banner-label { font-size: 10px; opacity: .75; text-transform: uppercase; letter-spacing: .08em; font-weight: 600; }
.trainer-banner-name { font-size: 16px; font-weight: 700; }
.trainer-banner-icon { margin-left: auto; font-size: 24px; opacity: .15; position: relative; z-index: 1; }

/* View Toggle */
.view-toggle-row { display: flex; align-items: center; }
.view-toggle-group {
    display: inline-flex;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 4px;
    gap: 2px;
}
.vtoggle-btn {
    display: flex; align-items: center; gap: 6px;
    padding: 7px 18px;
    border-radius: 9px;
    border: none;
    background: transparent;
    color: var(--text-muted);
    font-family: 'Inter', system-ui, sans-serif;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    transition: all .15s ease;
}
.vtoggle-btn:hover { color: var(--text); background: var(--surface-2); }
.vtoggle-btn--active {
    background: var(--red);
    color: white;
}
.vtoggle-btn--active:hover { background: var(--red-dark); }

/* Calendar Card */
.cal-card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 16px;
    overflow: hidden;
}
.cal-card-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 18px 22px;
    border-bottom: 1px solid var(--border);
    flex-wrap: wrap;
    gap: 12px;
}
.cal-period-label {
    font-size: 17px;
    font-weight: 700;
    color: var(--text);
}
.cal-nav-group { display: flex; align-items: center; gap: 6px; }
.cal-nav-btn {
    width: 34px; height: 34px;
    border-radius: 8px;
    border: 1px solid var(--border);
    background: var(--surface);
    color: var(--text-muted);
    cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    font-size: 12px;
    transition: all .15s;
}
.cal-nav-btn:hover { background: var(--red-soft); color: var(--red); border-color: var(--red-mid); }
.cal-today-btn {
    padding: 7px 16px;
    border-radius: 8px;
    background: var(--red);
    color: white;
    border: none;
    font-family: 'Inter', system-ui, sans-serif;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
    transition: background .15s;
}
.cal-today-btn:hover { background: var(--red-dark); }

/* Month Grid */
.cal-grid-wrap { padding: 0; }
.cal-grid-head {
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    border-bottom: 1px solid var(--border);
}
.cal-wday {
    padding: 10px 6px;
    text-align: center;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .06em;
    color: var(--text-muted);
}
.cal-grid-body {
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    gap: 1px;
    background: var(--border);
}
.cal-cell {
    background: var(--surface);
    min-height: 90px;
    padding: 10px 10px 8px;
    cursor: pointer;
    transition: background .13s;
    position: relative;
}
.cal-cell:hover { background: var(--red-soft); }
.cal-cell--empty { background: var(--surface-2); cursor: default; }
.cal-cell--today { background: rgba(220,53,69,.06); }
.cal-cell--today:hover { background: rgba(220,53,69,.1); }
.cal-day-num {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 26px; height: 26px;
    font-size: 13px;
    font-weight: 700;
    color: var(--text);
    border-radius: 50%;
}
.cal-cell--today .cal-day-num {
    background: var(--red);
    color: white;
}
.cal-dot-row { display: flex; gap: 3px; margin-top: 5px; }
.cal-dot {
    width: 6px; height: 6px;
    border-radius: 50%;
    display: inline-block;
}
.cal-dot--session { background: var(--red); }
.cal-dot--workout { background: #22c55e; }
.cal-cell-label {
    margin-top: 4px;
    font-size: 10px;
    font-weight: 600;
    color: #16a34a;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.cal-legend {
    display: flex;
    gap: 20px;
    padding: 12px 18px;
    border-top: 1px solid var(--border);
    background: var(--surface-2);
}
.cal-legend-item {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 11px;
    color: var(--text-muted);
    font-weight: 600;
}

/* Week View */
.week-view-wrap { padding: 8px 0; }
.week-row {
    display: flex;
    align-items: flex-start;
    gap: 16px;
    padding: 14px 22px;
    border-bottom: 1px solid var(--border);
    cursor: pointer;
    transition: background .13s;
}
.week-row:last-child { border-bottom: none; }
.week-row:hover { background: var(--surface-2); }
.week-row--today { background: rgba(220,53,69,.04); }
.week-row-date {
    display: flex;
    flex-direction: column;
    align-items: center;
    min-width: 44px;
    gap: 2px;
    flex-shrink: 0;
}
.week-row-dayname { font-size: var(--jc-fs-meta); font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: var(--text-muted); }
/* .week-row-daynum (20px) sits in a 44px-wide date column — left at its
   own size rather than forced to --jc-fs-hero; tabular-nums added. */
.week-row-daynum {
    font-size: 20px;
    font-weight: 800;
    color: var(--text);
    line-height: 1;
    font-variant-numeric: tabular-nums;
}
.week-row-daynum--today {
    color: var(--red);
}
.week-row-events { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; flex: 1; padding-top: 3px; }
.week-row-empty { font-size: 12px; color: var(--text-light); }
.week-event {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 600;
}
.week-event--workout { background: rgba(34,197,94,.12); color: #16a34a; }
.week-event--session { background: var(--red-soft); color: var(--red); }

/* Day View */
.day-view-wrap { padding: 20px 22px; }
.day-empty {
    text-align: center;
    padding: 60px 20px;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10px;
}
.day-empty-icon {
    width: 60px; height: 60px;
    border-radius: 50%;
    background: var(--surface-2);
    display: flex; align-items: center; justify-content: center;
    font-size: 24px;
    color: var(--text-muted);
    margin-bottom: 6px;
}
.day-empty strong { font-size: 16px; color: var(--text); }
.day-empty p { font-size: 13px; color: var(--text-muted); margin: 0; }
.day-section-label {
    font-size: var(--jc-fs-meta);
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .08em;
    color: var(--text-muted);
    margin-bottom: var(--jc-space-3);
    display: flex;
    align-items: center;
    gap: 6px;
}
.day-event-card {
    display: flex;
    background: var(--surface-2);
    border-radius: 12px;
    overflow: hidden;
    margin-bottom: 10px;
    transition: box-shadow .15s, transform .15s;
}
.day-event-card:hover { box-shadow: 0 4px 14px rgba(0,0,0,.08); transform: translateX(2px); }
.day-event-accent {
    width: 4px;
    flex-shrink: 0;
}
.day-event-accent--workout { background: #22c55e; }
.day-event-accent--session { background: var(--red); }
.day-event-body { padding: 16px 18px; flex: 1; }
.day-event-time {
    font-size: var(--jc-fs-h2);
    font-weight: 800;
    color: var(--red);
    line-height: 1;
    margin-bottom: 4px;
    letter-spacing: -0.5px;
    font-variant-numeric: tabular-nums;
}
.day-event-title {
    font-size: 15px;
    font-weight: 700;
    color: var(--text);
    margin-bottom: 8px;
}
.day-event-meta {
    display: flex;
    gap: 14px;
    flex-wrap: wrap;
    font-size: 12px;
    color: var(--text-muted);
    margin-bottom: 10px;
}
.day-event-meta span { display: flex; align-items: center; gap: 5px; }
.day-event-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px;
    padding-top: 10px;
    border-top: 1px solid var(--border);
}
.day-event-program { font-size: 12px; color: var(--text-muted); display: flex; align-items: center; gap: 5px; }
.day-event-cta {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 14px;
    border-radius: 20px;
    background: var(--red);
    color: white;
    border: none;
    font-family: 'Inter', system-ui, sans-serif;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
    transition: background .15s;
}
.day-event-cta:hover { background: var(--red-dark); }
.status-badge {
    display: inline-flex;
    align-items: center;
    padding: 3px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    margin-top: 6px;
}
.status--blue { background: rgba(13,110,253,.1); color: #0d6efd; }
.status--green { background: rgba(34,197,94,.1); color: #16a34a; }
.status--grey { background: var(--surface); color: var(--text-muted); }

/* Sessions that need a new time (includes/session_alerts.php) */
.status--alert { background: var(--jc-warning-soft); color: var(--jc-warning-text, #b45309); gap: 5px; }
.cal-dot--alert { background: var(--jc-warning, #f59f00); }
.week-event--alert { background: var(--jc-warning-soft); color: var(--jc-warning-text, #b45309); }
.day-event-accent--alert { background: var(--jc-warning, #f59f00); }
.day-event-alert { margin-top: 8px; font-size: 12.5px; line-height: 1.5; color: var(--text-muted); }
.sched-alert {
    background: var(--surface);
    border: 1px solid var(--border); border-left: 4px solid var(--jc-warning, #f59f00);
    border-radius: 14px; overflow: hidden;
}
.sched-alert-head { display: flex; gap: 14px; align-items: flex-start; padding: 16px 20px; background: var(--jc-warning-soft); }
.sched-alert-icon {
    width: 40px; height: 40px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--surface); color: var(--jc-warning, #f59f00); font-size: 17px;
}
.sched-alert-title { font-size: 15px; font-weight: 700; color: var(--text); }
.sched-alert-sub { font-size: 12.5px; color: var(--text-muted); line-height: 1.5; margin-top: 2px; }
.sched-alert-list { list-style: none; margin: 0; padding: 0; }
.sched-alert-row {
    display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: 4px 14px; align-items: center;
    width: 100%; padding: 12px 20px; border: 0; border-top: 1px solid var(--border);
    background: transparent; text-align: left; font: inherit; color: inherit; cursor: pointer;
    transition: background .15s ease;
}
.sched-alert-row:hover { background: var(--surface-2); }
.sched-alert-row:focus-visible { outline: 2px solid var(--red); outline-offset: -2px; }
.sched-alert-when { font-weight: 700; font-size: 13px; color: var(--text); white-space: nowrap; font-variant-numeric: tabular-nums; }
.sched-alert-why { font-size: 12.5px; color: var(--text-muted); min-width: 0; }
.sched-alert-row > i { color: var(--text-muted); font-size: 11px; }
@media (max-width: 575.98px) {
    .sched-alert-row { grid-template-columns: minmax(0, 1fr) auto; }
    .sched-alert-why { grid-column: 1; }
    .sched-alert-row > i { grid-column: 2; grid-row: 1 / span 2; }
}

/* Every PT session used: history stays, "Add PT sessions" */
.pt-out {
    display: flex; align-items: center; gap: 16px; flex-wrap: wrap;
    padding: 16px 20px; border-radius: 14px;
    background: linear-gradient(135deg, var(--surface) 0%, var(--red-soft) 100%);
    border: 1px solid var(--border); border-left: 4px solid var(--red);
}
.pt-out-icon {
    width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--red); color: #fff; font-size: 18px;
    box-shadow: 0 8px 18px -8px rgba(220,53,69,.6);
}
.pt-out-text { flex: 1; min-width: 200px; }
.pt-out-title { font-size: 15px; font-weight: 700; color: var(--text); }
.pt-out-sub { font-size: 12.5px; color: var(--text-muted); line-height: 1.5; margin-top: 2px; }
.pt-out-btn {
    display: inline-flex; align-items: center; gap: 8px; flex-shrink: 0;
    padding: 10px 18px; border: 0; border-radius: 12px;
    background: var(--red); color: #fff; font: inherit; font-size: 13px; font-weight: 700; cursor: pointer;
    transition: transform .15s ease, box-shadow .15s ease;
}
.pt-out-btn:hover { transform: translateY(-1px); box-shadow: 0 8px 18px -8px rgba(220,53,69,.7); }
.pt-out-btn:focus-visible { outline: 2px solid var(--red); outline-offset: 2px; }
@media (max-width: 575.98px) { .pt-out-btn { width: 100%; justify-content: center; } }

/* ── RS-1: trainer rating UI ── */
.rate-chip--done { background: rgba(245,158,11,.12); color: #b45309; }
.rate-btn {
    display: inline-flex; align-items: center; gap: 5px;
    margin-left: 6px; padding: 3px 10px;
    font-size: 11px; font-weight: 700;
    color: #fff; background: #f59e0b;
    border: none; border-radius: 20px; cursor: pointer;
    transition: background .15s ease;
}
.rate-btn:hover { background: #d97706; }
.rstars { display: flex; gap: 8px; justify-content: center; margin: 14px 0 4px; }
.rstar {
    font-size: 30px; color: var(--border, #e9ecef); cursor: pointer;
    transition: color .1s ease, transform .1s ease;
    background: none; border: none; padding: 0; line-height: 1;
}
.rstar:hover { transform: scale(1.15); }
.rstar.on { color: #f59e0b; }
.rstar--ro { cursor: default; }
.rstar--ro:hover { transform: none; }
.rstar-label { text-align: center; font-size: 12px; color: var(--text-muted); min-height: 16px; margin-bottom: 10px; }
.rfeedback {
    width: 100%; min-height: 90px; resize: vertical;
    padding: 10px 12px; font-size: 13px;
    border: 1px solid var(--border, #e9ecef); border-radius: 10px;
    background: var(--surface, #fff); color: var(--text, #212529);
}
.rfeedback--ro { min-height: auto; background: var(--surface-2); }
.rsubmit {
    width: 100%; margin-top: 12px; padding: 11px;
    font-size: 14px; font-weight: 700; color: #fff;
    background: #f59e0b; border: none; border-radius: 10px; cursor: pointer;
}
.rsubmit:disabled { opacity: .55; cursor: not-allowed; }
.rmsg { margin-top: 10px; font-size: 13px; text-align: center; }
.rmsg--err { color: #dc3545; }
.rmsg--ok { color: #16a34a; }
.rmsg--muted { color: var(--text-muted); }
.rmeta { font-size: 13px; color: var(--text-muted); text-align: center; margin-bottom: 4px; }
.rmeta b { color: var(--text); }

/* ── Feedback Intelligence: category sub-ratings + recommend toggle ── */
.rcat-list { margin: 14px 0 2px; border-top: 1px solid var(--border, #e9ecef); padding-top: 10px; }
.rcat-row {
    display: flex; align-items: center; justify-content: space-between;
    gap: 10px; padding: 6px 0;
}
.rcat-label { font-size: 12.5px; color: var(--text, #212529); flex: 1; }
.rcat-stars { display: flex; gap: 3px; flex-shrink: 0; }
.rstar--sm {
    font-size: 17px; color: var(--border, #e9ecef); cursor: pointer;
    background: none; border: none; padding: 0; line-height: 1;
    transition: color .1s ease;
}
.rstar--sm.on { color: #f59e0b; }
.rstar--ro-sm { cursor: default; font-size: 15px; }
.rrec-row {
    display: flex; align-items: center; justify-content: space-between;
    gap: 10px; padding: 10px 0 4px; border-top: 1px solid var(--border, #e9ecef); margin-top: 6px;
}
.rrec-label { font-size: 12.5px; color: var(--text, #212529); }
.rrec-btns { display: flex; gap: 6px; }
.rrec-btn {
    padding: 5px 14px; font-size: 12px; font-weight: 600;
    border: 1px solid var(--border, #e9ecef); border-radius: 20px;
    background: var(--surface, #fff); color: var(--text-muted, #6c757d); cursor: pointer;
    transition: all .15s;
}
.rrec-btn.on { background: #f59e0b; border-color: #f59e0b; color: #fff; }
.rcat-summary { display: flex; flex-wrap: wrap; gap: 6px; margin: 10px 0; }
.rcat-chip {
    font-size: 11px; padding: 3px 9px; border-radius: 12px;
    background: var(--surface-2, #f3f4f6); color: var(--text-muted, #6c757d);
}
.rrec-badge {
    display: inline-block; margin: 4px 0 0; font-size: 11.5px; font-weight: 700;
    padding: 3px 10px; border-radius: 12px;
}
.rrec-badge--yes { background: #dcfce7; color: #16a34a; }
.rrec-badge--no { background: #fee2e2; color: #dc3545; }

/* Workout Modal — shell now the shared .jc-modal system
   (assets/css/jc-modal.css). Only in-body content styles stay here. */
.wmodal-loading { text-align: center; padding: 40px; color: var(--text-muted); font-size: 14px; }
.wmodal-ex-item {
    display: flex;
    align-items: flex-start;
    gap: 14px;
    padding: 14px 0;
    border-bottom: 1px solid var(--border);
}
.wmodal-ex-item:last-child { border-bottom: none; }
.wmodal-ex-num {
    width: 28px; height: 28px;
    border-radius: 50%;
    background: var(--red);
    color: white;
    font-size: 12px;
    font-weight: 700;
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0;
    margin-top: 1px;
}
.wmodal-ex-name { font-size: 14px; font-weight: 700; color: var(--text); margin-bottom: 3px; }
.wmodal-ex-meta { font-size: 12px; color: var(--text-muted); }
</style>

<script>
// ── Shared .jc-modal open/close (assets/css/jc-modal.css) — no Bootstrap JS
// on this portal, so this hand-rolled pair reproduces the same show/hide
// lifecycle (.modal.show + a real .modal-backdrop) that Bootstrap's own JS
// drives on PM/BA/trainer. Bootstrap's CSS (already loaded) still supplies
// the base .modal/.modal-dialog/.modal-backdrop positioning; this just
// toggles the classes at the right time. ──────────────────────────────────
function jcOpenModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    const backdrop = document.createElement('div');
    backdrop.className = 'modal-backdrop fade';
    backdrop.id = id + 'Backdrop';
    document.body.appendChild(backdrop);
    document.body.style.overflow = 'hidden';
    el.style.display = 'block';
    void el.offsetHeight; // force reflow so the enter transition plays
    requestAnimationFrame(() => { el.classList.add('show'); backdrop.classList.add('show'); });
}
function jcCloseModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.remove('show');
    const backdrop = document.getElementById(id + 'Backdrop');
    if (backdrop) backdrop.classList.remove('show');
    document.body.style.overflow = '';
    setTimeout(() => {
        el.style.display = 'none';
        if (backdrop && backdrop.parentNode) backdrop.parentNode.removeChild(backdrop);
    }, 200);
}

function schedNav(href) {
    if (window.parent && window.parent.loadContent) {
        window.parent.loadContent(href, 'My Schedule');
    } else if (typeof loadPage === 'function') {
        loadPage(href);
    } else {
        window.location.href = href;
    }
}

window.openWorkoutModal = function(dayId, programId) {
    var body = document.getElementById('wModalBody');
    jcOpenModal('trainerWorkoutModal');
    body.innerHTML = '<div class="wmodal-loading"><i class="fas fa-spinner fa-spin"></i> Loading workout...</div>';

    fetch('ajax_get_trainer_workout.php?day_id=' + dayId + '&program_id=' + programId)
        .then(function(r){ return r.json(); })
        .then(function(data){
            if(data.success){
                var html = '';
                if(data.workout.exercises && data.workout.exercises.length > 0){
                    data.workout.exercises.forEach(function(ex, idx){
                        html += '<div class="wmodal-ex-item">';
                        html += '<div class="wmodal-ex-num">' + (idx+1) + '</div>';
                        html += '<div>';
                        html += '<div class="wmodal-ex-name">' + escHtml(ex.exercise_name) + '</div>';
                        html += '<div class="wmodal-ex-meta">';
                        html += (ex.sets || 3) + ' sets &times; ' + (ex.reps || 12) + ' reps';
                        if(ex.rest_seconds) html += ' &nbsp;·&nbsp; ' + ex.rest_seconds + 's rest';
                        html += '</div></div></div>';
                    });
                } else {
                    html = '<p style="text-align:center;color:var(--text-muted);padding:30px 0;">No exercises found for this workout.</p>';
                }
                body.innerHTML = html;
            } else {
                body.innerHTML = '<p style="text-align:center;color:var(--red);padding:30px 0;">Could not load workout details.</p>';
            }
        })
        .catch(function(){
            body.innerHTML = '<p style="text-align:center;color:var(--red);padding:30px 0;">Error loading workout.</p>';
        });
};

window.closeWorkoutModal = function() {
    jcCloseModal('trainerWorkoutModal');
};

// ══════════════════════════════════════════════════════════════
// RS-1: TRAINER SESSION RATING MODAL
// ══════════════════════════════════════════════════════════════
var rsCurrentSession = 0;
var rsCurrentStars   = 0;
var RS_STAR_LABELS = ['', 'Poor', 'Fair', 'Good', 'Very Good', 'Excellent'];

// Feedback Intelligence: 7 category sub-ratings + would-recommend toggle
var RS_CATEGORIES = [
    ['rating_communication',   'Communication'],
    ['rating_professionalism', 'Professionalism'],
    ['rating_knowledge',       'Knowledge'],
    ['rating_motivation',      'Motivation'],
    ['rating_effectiveness',   'Workout Effectiveness'],
    ['rating_punctuality',     'Punctuality'],
    ['rating_safety',          'Safety'],
];
var rsCategoryValues = {};
var rsWouldRecommend = null;

window.openRatingModal = function(sessionId) {
    rsCurrentSession = sessionId;
    rsCurrentStars   = 0;
    rsCategoryValues = {};
    rsWouldRecommend = null;
    var body  = document.getElementById('rModalBody');
    jcOpenModal('sessionRatingModal');
    body.innerHTML = '<div class="wmodal-loading"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';

    fetch('trainer_session_rating.php?action=get_session&session_id=' + sessionId, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(function(r){ return r.json(); })
    .then(function(res){
        if (!res.success) {
            body.innerHTML = '<p class="rmsg rmsg--err">' + escHtml(res.message || 'Could not load session.') + '</p>';
            return;
        }
        var s = res.session;

        // Already rated → read-only view (ratings are locked)
        if (s.already_rated) {
            var stars = '';
            for (var i = 1; i <= 5; i++) {
                stars += '<span class="rstar rstar--ro' + (i <= s.rating ? ' on' : '') + '">★</span>';
            }
            var catChips = '';
            RS_CATEGORIES.forEach(function(c){
                var v = s[c[0]];
                if (v === null || v === undefined) return;
                catChips += '<span class="rcat-chip">' + escHtml(c[1]) + ': ' + escHtml(v) + '/5</span>';
            });
            var recBadge = '';
            if (s.would_recommend !== null && s.would_recommend !== undefined) {
                recBadge = parseInt(s.would_recommend, 10) === 1
                    ? '<span class="rrec-badge rrec-badge--yes"><i class="fas fa-thumbs-up"></i> Would recommend</span>'
                    : '<span class="rrec-badge rrec-badge--no"><i class="fas fa-thumbs-down"></i> Would not recommend</span>';
            }
            body.innerHTML =
                '<div class="rmeta">Session with <b>' + escHtml(s.trainer_name) + '</b><br>' + escHtml(s.session_date) + '</div>' +
                '<div class="rstars">' + stars + '</div>' +
                '<div class="rstar-label">' + escHtml(RS_STAR_LABELS[s.rating] || '') + ' — rated ' + escHtml(s.rated_at || '') + '</div>' +
                (catChips ? '<div class="rcat-summary">' + catChips + '</div>' : '') +
                recBadge +
                (s.feedback ? '<div class="rfeedback rfeedback--ro">' + escHtml(s.feedback) + '</div>' : '') +
                '<p class="rmsg rmsg--muted">Ratings are locked after submission.</p>';
            return;
        }

        // No personal training for this session → explain instead of a dead form
        if (!s.can_rate) {
            body.innerHTML =
                '<div class="rmeta">Session with <b>' + escHtml(s.trainer_name) + '</b><br>' + escHtml(s.session_date) + '</div>' +
                '<p class="rmsg">Trainer rating is for members with <b>personal training</b> (a PT package).</p>';
            return;
        }

        // Fresh rating form
        var starsBtns = '';
        for (var j = 1; j <= 5; j++) {
            starsBtns += '<button type="button" class="rstar" data-v="' + j + '" onclick="rsPickStar(' + j + ')" onmouseover="rsHoverStar(' + j + ')" onmouseout="rsHoverStar(0)">★</button>';
        }

        var catRows = '<div class="rcat-list">';
        RS_CATEGORIES.forEach(function(c){
            var field = c[0], label = c[1];
            var starsHtml = '';
            for (var k = 1; k <= 5; k++) {
                starsHtml += '<button type="button" class="rstar rstar--sm" data-v="' + k + '" onclick="rsPickCat(\'' + field + '\',' + k + ')">★</button>';
            }
            catRows += '<div class="rcat-row"><span class="rcat-label">' + escHtml(label) + '</span>' +
                       '<span class="rcat-stars" data-cat-stars="' + field + '">' + starsHtml + '</span></div>';
        });
        catRows += '</div>';

        var recRow =
            '<div class="rrec-row">' +
                '<span class="rrec-label">Would you recommend this trainer?</span>' +
                '<div class="rrec-btns">' +
                    '<button type="button" class="rrec-btn" id="rsRecYes" onclick="rsPickRecommend(1)">Yes</button>' +
                    '<button type="button" class="rrec-btn" id="rsRecNo" onclick="rsPickRecommend(0)">No</button>' +
                '</div>' +
            '</div>';

        body.innerHTML =
            '<div class="rmeta">How was your session with <b>' + escHtml(s.trainer_name) + '</b>?<br>' + escHtml(s.session_date) + ' · ' + escHtml(s.start_time || '') + '</div>' +
            '<div class="rstars" id="rsStars">' + starsBtns + '</div>' +
            '<div class="rstar-label" id="rsStarLabel">Tap a star to rate</div>' +
            catRows +
            recRow +
            '<textarea class="rfeedback" id="rsFeedback" maxlength="1000" placeholder="Tell us more (optional) — punctuality, coaching, program quality..."></textarea>' +
            '<button class="rsubmit" id="rsSubmitBtn" onclick="rsSubmitRating()" disabled>Submit Rating</button>' +
            '<div class="rmsg" id="rsMsg">Rate the overall session, all 7 categories, and let us know if you\'d recommend this trainer to enable submit.</div>';
    })
    .catch(function(){
        body.innerHTML = '<p class="rmsg rmsg--err">Error loading session.</p>';
    });
};

window.closeRatingModal = function() {
    jcCloseModal('sessionRatingModal');
};

window.rsPaintStars = function(n) {
    var stars = document.querySelectorAll('#rsStars .rstar');
    stars.forEach(function(st){
        st.classList.toggle('on', parseInt(st.getAttribute('data-v'), 10) <= n);
    });
};

window.rsHoverStar = function(n) {
    rsPaintStars(n > 0 ? n : rsCurrentStars);
    var lbl = document.getElementById('rsStarLabel');
    if (lbl) lbl.textContent = (n > 0 ? RS_STAR_LABELS[n] : (rsCurrentStars ? RS_STAR_LABELS[rsCurrentStars] : 'Tap a star to rate'));
};

window.rsPickStar = function(n) {
    rsCurrentStars = n;
    rsPaintStars(n);
    var lbl = document.getElementById('rsStarLabel');
    if (lbl) lbl.textContent = RS_STAR_LABELS[n];
    rsCheckReady();
};

window.rsPickCat = function(field, n) {
    rsCategoryValues[field] = n;
    var wrap = document.querySelector('[data-cat-stars="' + field + '"]');
    if (wrap) {
        wrap.querySelectorAll('.rstar--sm').forEach(function(st){
            st.classList.toggle('on', parseInt(st.getAttribute('data-v'), 10) <= n);
        });
    }
    rsCheckReady();
};

window.rsPickRecommend = function(v) {
    rsWouldRecommend = v;
    var yes = document.getElementById('rsRecYes');
    var no  = document.getElementById('rsRecNo');
    if (yes) yes.classList.toggle('on', v === 1);
    if (no)  no.classList.toggle('on', v === 0);
    rsCheckReady();
};

window.rsCheckReady = function() {
    var btn = document.getElementById('rsSubmitBtn');
    if (!btn) return;
    var allCats = RS_CATEGORIES.every(function(c){ return !!rsCategoryValues[c[0]]; });
    var ready = rsCurrentStars > 0 && allCats && rsWouldRecommend !== null;
    btn.disabled = !ready;
    var msg = document.getElementById('rsMsg');
    if (msg && msg.className.indexOf('rmsg--err') === -1 && msg.className.indexOf('rmsg--ok') === -1) {
        msg.textContent = ready ? '' : 'Rate the overall session, all 7 categories, and let us know if you\'d recommend this trainer to enable submit.';
    }
};

window.rsSubmitRating = function() {
    var allCats = RS_CATEGORIES.every(function(c){ return !!rsCategoryValues[c[0]]; });
    if (!rsCurrentStars || !rsCurrentSession || !allCats || rsWouldRecommend === null) return;
    var btn = document.getElementById('rsSubmitBtn');
    var msg = document.getElementById('rsMsg');
    btn.disabled = true;
    btn.textContent = 'Submitting...';

    var fd = new FormData();
    fd.append('action', 'submit_rating');
    fd.append('session_id', rsCurrentSession);
    fd.append('rating', rsCurrentStars);
    RS_CATEGORIES.forEach(function(c){ fd.append(c[0], rsCategoryValues[c[0]]); });
    fd.append('would_recommend', rsWouldRecommend);
    fd.append('feedback', (document.getElementById('rsFeedback') || {}).value || '');

    fetch('trainer_session_rating.php', {
        method: 'POST',
        body: fd,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(function(r){ return r.json(); })
    .then(function(res){
        if (res.success) {
            msg.className = 'rmsg rmsg--ok';
            msg.textContent = res.message || 'Thank you for your feedback!';
            btn.style.display = 'none';
            // Reload the schedule fragment so the card shows the Rated chip
            setTimeout(function(){
                closeRatingModal();
                schedNav('my_schedule.php');
            }, 1200);
        } else {
            msg.className = 'rmsg rmsg--err';
            msg.textContent = res.message || 'Could not submit rating.';
            btn.disabled = false;
            btn.textContent = 'Submit Rating';
        }
    })
    .catch(function(){
        msg.className = 'rmsg rmsg--err';
        msg.textContent = 'Network error — please try again.';
        btn.disabled = false;
        btn.textContent = 'Submit Rating';
    });
};

// Auto-open hook: dashboard popup (RS-1b) deep-links here with ?rate=SESSION_ID,
// or sets sessionStorage 'jc_rate_session' before navigating.
(function(){
    try {
        var m = window.location.search.match(/[?&]rate=(\d+)/);
        var sid = m ? parseInt(m[1], 10) : parseInt(sessionStorage.getItem('jc_rate_session') || '0', 10);
        if (sid > 0) {
            sessionStorage.removeItem('jc_rate_session');
            setTimeout(function(){ openRatingModal(sid); }, 300);
        }
    } catch (e) { /* sessionStorage unavailable — ignore */ }
})();


function escHtml(str) {
    if(!str) return '';
    return String(str).replace(/[&<>"']/g, function(m) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
    });
}

window.updateSidebarProfile = function(data) {
    if (window.parent && window.parent.updateSidebarProfile) {
        window.parent.updateSidebarProfile(data);
    }
};
</script>

<?php
    exit();
}
