<?php
// ============================================
// MEMBER - MY PROGRESS
// SPA fragment loaded into the member dashboard shell via loadContent();
// a direct visit redirects to dashboard.php?page=workout_summary.
//
// A red hero (this week + 6 months of consistency), then four tabs that each
// answer one question, all scoped by one range (30 days / 90 days / 12 months / all):
//   Overview  — how is my training going: totals vs the previous period,
//               recent workouts, the latest records
//   Exercises — is each exercise improving: any logged exercise, charted
//   Records   — every personal best and when it fell
//   Body      — body weight (the member's own weigh-ins and the trainer's)
//               and which muscles were trained
// Every exercise is counted in its own unit — kg for loaded lifts, reps for
// bodyweight moves, seconds for holds (wk_track_mode() in workout_helpers.php),
// so a push-up record is reps, never a "weight". Logs before per-set logging
// only stored the planned range; those count its low end (see wk_log_sets()).
// The server ships compact per-day / per-exercise data; the page script
// slices it for the selected range.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/body_units.php';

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
jcGate('page', 'My Progress');

$is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
if (!$is_ajax) {
    header('Location: dashboard.php?page=workout_summary');
    exit;
}

if (!function_exists('h')) {
    function h($str) {
        return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
    }
}

// Counting rules, muscle groups and the body figure are shared with My Workout
require_once __DIR__ . '/workout_helpers.php';

$user_id = (int)$_SESSION['user_id'];
$db = Database::getInstance();

$member = $db->query("SELECT m.member_id, m.fitness_goal, m.fitness_level, m.workout_days,
                             m.weight, m.height, u.first_name
                      FROM members m
                      JOIN users u ON m.user_id = u.user_id
                      WHERE m.user_id = :user_id")
             ->bind(':user_id', $user_id)
             ->single();

if (!$member) {
    http_response_code(404);
    exit('Member profile not found.');
}

$member_id    = (int)$member['member_id'];
$target_days  = max(1, min(7, (int)($member['workout_days'] ?? 0) ?: 3)); // same rule as My Workout
$fitness_goal = $member['fitness_goal'] ?: 'general_fitness';

$today    = date('Y-m-d');
$today_ts = strtotime($today);

// ── 1. Exercise logs → per-day totals, per-exercise sessions, workouts ──
// LEFT JOINs so a log whose program exercise was since deleted still counts
// toward workout days and sets.
$logs = $db->query("
    SELECT el.log_date, el.sets_completed, el.reps_completed, el.weight_used, " . wk_set_col($db) . ",
           we.day_id, e.exercise_name, e.movement_type, ec.category_name, eq.equipment_name,
           wd.focus_area, wd.day_name
    FROM exercise_logs el
    LEFT JOIN workout_exercises we ON el.workout_exercise_id = we.workout_exercise_id
    LEFT JOIN exercises e ON we.exercise_id = e.exercise_id
    LEFT JOIN exercise_categories ec ON e.category_id = ec.category_id
    LEFT JOIN equipment_types eq ON e.equipment_id = eq.equipment_id
    LEFT JOIN workout_days wd ON wd.day_id = we.day_id
    WHERE el.member_id = :mid AND el.log_date <= CURDATE()
    ORDER BY el.log_date, el.log_id
")->bind(':mid', $member_id)->resultSet();

$days   = [];   // date => [s => sets, v => kg lifted, x => [exercise => true], t => trainer session]
$muscle = [];   // date => [group => sets]
$ex     = [];   // exercise key => [n => name, g => group, m => mode, d => [date => sets]]
$wo     = [];   // date => [day_id => [t => title, k => [exercise key => true]]]

foreach ($logs as $l) {
    $d = $l['log_date'];
    if (!isset($days[$d])) $days[$d] = ['s' => 0, 'v' => 0.0, 'x' => [], 't' => 0];
    if ($l['exercise_name'] === null) {          // exercise removed from the library
        $days[$d]['s'] += max(0, (int)$l['sets_completed']);
        continue;
    }
    $mode = wk_track_mode($l);
    $sets = wk_log_sets($l, $mode);
    $st   = wk_log_stats($sets, $mode);
    $grp  = wk_muscle_group($l['category_name'], $l['exercise_name']);
    // The library repeats some names ("L-sit" three times) — one entry per name
    $key  = strtolower(trim($l['exercise_name']));

    $days[$d]['s'] += $st['sets'];
    $days[$d]['v'] += $st['volume'];
    $days[$d]['x'][$key] = true;
    $muscle[$d][$grp] = ($muscle[$d][$grp] ?? 0) + $st['sets'];

    if (!isset($ex[$key])) $ex[$key] = ['n' => $l['exercise_name'], 'g' => $grp, 'm' => $mode, 'd' => []];
    $ex[$key]['m'] = $mode;   // the latest log decides how it's counted
    foreach ($sets as $s) $ex[$key]['d'][$d][] = $s;

    $did = (int)($l['day_id'] ?? 0);
    $wo[$d][$did]['t'] = $l['focus_area'] ?: ($l['day_name'] ?: 'Workout');
    $wo[$d][$did]['k'][$key] = true;
}

// Per exercise: one entry per session — [date, best set (in its unit), sets, reps, kg lifted, label]
$ex_out = [];
$ex_idx = [];
foreach ($ex as $key => $e) {
    $series = [];
    foreach ($e['d'] as $d => $sets) {
        $st = wk_log_stats($sets, $e['m']);
        $series[] = [$d, round($st['top'], 2), $st['sets'], $st['reps'], (int)round($st['volume']), $st['label']];
    }
    $ex_idx[$key] = count($ex_out);
    $ex_out[] = ['n' => $e['n'], 'g' => $e['g'], 'm' => $e['m'], 's' => $series];
}

// ── 2. Completed trainer sessions also count as workout days ──
$session_days = $db->query("
    SELECT DISTINCT session_date
    FROM sessions
    WHERE member_id = :mid AND status = 'Completed' AND session_date <= CURDATE()
")->bind(':mid', $member_id)->resultSet();

foreach ($session_days as $s) {
    $d = $s['session_date'];
    if (!isset($days[$d])) {
        $days[$d] = ['s' => 0, 'v' => 0.0, 'x' => [], 't' => 1];
        $wo[$d][-1] = ['t' => 'Trainer session', 'k' => []];
    } else {
        $days[$d]['t'] = 1;
    }
}
ksort($days);

// Workout durations (player sessions since per-set logging)
$durations = [];
if (wk_schema($db)['sessions']) {
    $rows = $db->query("SELECT log_date, day_id, duration_seconds FROM workout_session_logs WHERE member_id = :mid")
               ->bind(':mid', $member_id)->resultSet();
    foreach ($rows as $r) $durations[$r['log_date'] . '|' . (int)$r['day_id']] = (int)$r['duration_seconds'];
}

// Recent workouts, newest first: [date, title, [exercise index…], seconds|null, trainer-only]
krsort($wo);
$wo_rows = [];
foreach ($wo as $d => $by_day) {
    foreach ($by_day as $did => $w) {
        $wo_rows[] = [
            $d, $w['t'],
            array_values(array_map(fn($k) => $ex_idx[$k], array_keys($w['k']))),
            $durations[$d . '|' . $did] ?? null,
            $did === -1 ? 1 : 0,
        ];
    }
    if (count($wo_rows) >= 240) break;
}

// ── 3. Body weight — the member's own weigh-ins and the trainer's (last per day wins) ──
$bw = [];
$bw_raw = $db->query("
    SELECT log_date, body_weight, recorded_by
    FROM member_weight_logs
    WHERE member_id = :mid AND log_date <= CURDATE()
    ORDER BY log_date, log_id
")->bind(':mid', $member_id)->resultSet();
foreach ($bw_raw as $r) {
    $bw[$r['log_date']] = [$r['log_date'], (float)$r['body_weight'], (int)$r['recorded_by'] === $user_id ? 1 : 0];
}
$bw_rows = array_values($bw);

// ── 4. This week (Mon–Sun) ──
$week_start_ts = strtotime('monday this week', $today_ts);
$week = [];
$week_done = 0;
for ($i = 0; $i < 7; $i++) {
    $ts = strtotime("+$i day", $week_start_ts);
    $d  = date('Y-m-d', $ts);
    $done = isset($days[$d]);
    if ($done) $week_done++;
    $week[] = [
        'date'  => $d,
        'label' => date('D', $ts),
        'state' => $done ? 'done' : ($d > $today ? 'future' : 'missed'),
        'today' => $d === $today,
    ];
}
$week_end_ts = strtotime('+6 day', $week_start_ts);
$week_range  = date('M j', $week_start_ts) . ' – ' . (date('M', $week_start_ts) === date('M', $week_end_ts) ? date('j', $week_end_ts) : date('M j', $week_end_ts));
$goal_pct    = min(100, (int)round($week_done / $target_days * 100));
$remaining   = max(0, $target_days - $week_done);
$days_left   = (7 - (int)date('N', $today_ts)) + (isset($days[$today]) ? 0 : 1);

$last_workout = $days ? array_key_last($days) : null;
$days_since   = $last_workout ? (int)round(($today_ts - strtotime($last_workout)) / 86400) : null;

if (!$last_workout) {
    $hero_title = "Let's log your first workout";
    $hero_msg   = 'Your progress fills in here as soon as you or your trainer log a session.';
} elseif ($remaining === 0) {
    $hero_title = 'Weekly goal reached';
    $hero_msg   = "{$week_done} workout" . ($week_done != 1 ? 's' : '') . " this week — you hit your {$target_days}-day target. Anything extra is a bonus, and rest days count too.";
} else {
    $hero_title = "{$week_done} of {$target_days} workouts this week";
    if ($days_since > 7) {
        $hero_msg = 'Your last workout was ' . date('M j', strtotime($last_workout)) . " — {$days_since} days ago. One session this week gets you back on track.";
    } elseif ($remaining > $days_left) {
        $hero_msg = "{$remaining} more needed with {$days_left} day" . ($days_left != 1 ? 's' : '') . ' left — get in what you can and start strong on Monday.';
    } else {
        $hero_msg = "{$remaining} more to hit your {$target_days}-day goal · {$days_left} day" . ($days_left != 1 ? 's' : '') . ' left this week.';
    }
}

if (!$last_workout)        $last_label = 'No workouts yet';
elseif ($days_since === 0) $last_label = 'Today';
elseif ($days_since === 1) $last_label = 'Yesterday';
else                       $last_label = date('M j', strtotime($last_workout)) . " · {$days_since} days ago";

// Weeks in a row on the weekly goal — a day streak breaks on every rest day
$streak = wk_streaks($days, $target_days);
if ($streak['current'] > 0)  $streak_label = $streak['current'] . '-week streak';
elseif ($streak['best'] > 0) $streak_label = 'New streak starts at ' . $target_days . ' days';
else                         $streak_label = 'Hit ' . $target_days . ' days to start a streak';

// ── 5. Activity heatmap: 26 weeks ending this week ──
$hm_weeks    = 26;
$hm_old      = 8;   // leading weeks hidden on phones
$hm_start_ts = strtotime('-' . ($hm_weeks - 1) . ' weeks', $week_start_ts);
$hm_start    = date('Y-m-d', $hm_start_ts);
$hm_max = 1; $hm_total = 0;
foreach ($days as $d => $info) {
    if ($d >= $hm_start && $d <= $today) {
        $hm_total++;
        $hm_max = max($hm_max, $info['s']);
    }
}
$hm_months = [];
$prev_m = null;
for ($w = 0; $w < $hm_weeks; $w++) {
    $m = date('M', strtotime('+' . ($w * 7) . ' days', $hm_start_ts));
    if ($m !== $prev_m) $hm_months[$w] = $m;
    $prev_m = $m;
}
// Drop a leading partial-month label that would collide with the next one
$hm_keys = array_keys($hm_months);
if (count($hm_keys) > 1 && $hm_keys[0] === 0 && $hm_keys[1] <= 2) unset($hm_months[0]);

// ── 6. Payload for the page script ──
$first_date = $last_workout ? array_key_first($days) : null;
if ($bw_rows && (!$first_date || $bw_rows[0][0] < $first_date)) $first_date = $bw_rows[0][0];

$muscle_rows = [];
foreach ($muscle as $d => $cats) {
    foreach ($cats as $cat => $sets) {
        if ($sets > 0) $muscle_rows[] = [$d, $cat, $sets];
    }
}
$day_rows = [];
foreach ($days as $d => $info) {
    $day_rows[] = [$d, $info['s'], (int)round($info['v']), count($info['x']), $info['t']];
}

$group_names = ['Chest', 'Back', 'Shoulders', 'Biceps', 'Triceps', 'Legs', 'Core', 'Full Body', 'Cardio', 'Mobility', 'Other'];
$payload = [
    'today'         => $today,
    'firstDate'     => $first_date,
    'goal'          => $fitness_goal,
    'profileWeight' => $member['weight'] !== null ? (float)$member['weight'] : null,
    'height'        => $member['height'] !== null ? (float)$member['height'] : null,
    'days'          => $day_rows,
    'ex'            => $ex_out,
    'wo'            => $wo_rows,
    'muscle'        => $muscle_rows,
    'bw'            => $bw_rows,
    'colors'        => array_combine($group_names, array_map('wk_group_color', $group_names)),
];

$goal_label  = ucfirst(str_replace('_', ' ', $fitness_goal));
$level_label = ucfirst($member['fitness_level'] ?? 'beginner');
$goal_icons  = [
    'weight_loss' => 'fa-fire-flame-curved', 'muscle_gain' => 'fa-dumbbell', 'strength' => 'fa-hand-fist',
    'endurance' => 'fa-person-running', 'toning' => 'fa-bolt', 'flexibility' => 'fa-child-reaching',
    'rehabilitation' => 'fa-heart-pulse', 'sports_training' => 'fa-medal',
];
$ring_c = round(2 * M_PI * 52, 2);
$latest_weight = $bw_rows ? end($bw_rows)[1] : ($member['weight'] !== null ? (float)$member['weight'] : null);
?>

<div class="mp" id="mpRoot">

    <!-- ===== Header ===== -->
    <header class="mp-head">
        <div class="mp-head-l">
            <div class="mp-head-ico"><i class="fas fa-chart-line"></i></div>
            <div>
                <h2 class="mp-title">My Progress</h2>
                <p class="mp-sub">Your workouts, records and body — from everything you and your trainer log</p>
            </div>
        </div>
        <div class="mp-chips">
            <span class="mp-chip"><i class="fas <?= $goal_icons[$fitness_goal] ?? 'fa-bullseye' ?>"></i><span>Goal</span><?= h($goal_label) ?></span>
            <span class="mp-chip"><i class="fas fa-signal"></i><span>Level</span><?= h($level_label) ?></span>
        </div>
    </header>

    <!-- ===== Hero: this week + 6-month consistency ===== -->
    <section class="mp-hero" aria-label="This week">
        <div class="mp-hero-main">
            <div class="mp-hero-top">
                <div class="mp-ring" role="img" aria-label="<?= $week_done ?> of <?= $target_days ?> workouts done this week">
                    <svg viewBox="0 0 120 120" aria-hidden="true">
                        <circle class="trk" cx="60" cy="60" r="52"/>
                        <circle class="val" cx="60" cy="60" r="52"
                                stroke-dasharray="<?= $ring_c ?>"
                                stroke-dashoffset="<?= round($ring_c * (1 - $goal_pct / 100), 2) ?>"
                                <?= $goal_pct === 0 ? 'hidden' : '' ?>/>
                    </svg>
                    <div class="mp-ring-c"><b><?= $week_done ?><small>/<?= $target_days ?></small></b><span>this week</span></div>
                </div>
                <div class="mp-hero-txt">
                    <div class="mp-eyebrow">This week · <?= h($week_range) ?></div>
                    <h3 class="mp-hero-h"><?= h($hero_title) ?></h3>
                    <p class="mp-hero-msg"><?= h($hero_msg) ?></p>
                </div>
            </div>

            <div class="mp-week" aria-label="Workout days this week">
                <?php foreach ($week as $wd): ?>
                <div class="mp-wd is-<?= $wd['state'] ?><?= $wd['today'] ? ' is-today' : '' ?>"
                     title="<?= h(date('D, M j', strtotime($wd['date'])) . ' — ' . ($wd['state'] === 'done' ? 'Worked out' : ($wd['state'] === 'future' ? 'Upcoming' : 'No workout'))) ?>">
                    <span class="mp-wd-dot"><i class="fas fa-check"></i></span>
                    <span class="mp-wd-lbl"><?= $wd['today'] ? 'Today' : substr($wd['label'], 0, 1) ?></span>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="mp-hero-foot">
                <span class="mp-gchip" title="Weeks in a row you trained at least <?= $target_days ?> days">
                    <i class="fas fa-fire"></i><?= h($streak_label) ?><?php if ($streak['best'] > 0): ?><span>· best <?= (int)$streak['best'] ?> wk</span><?php endif; ?>
                </span>
                <span class="mp-gchip"><i class="fas fa-clock-rotate-left"></i><span>Last workout</span><?= h($last_label) ?></span>
                <a class="mp-cta" href="dashboard.php?page=workout"
                   onclick="if(window.loadContent&&document.getElementById('content-area')){loadContent('workout.php','My Workout');return false;}">
                    My Workout <i class="fas fa-arrow-right"></i>
                </a>
            </div>
        </div>

        <div class="mp-hm" id="mpHm">
            <div class="mp-hm-head">
                <span class="mp-hm-title">Consistency</span>
                <span class="mp-hm-count"><?= $hm_total ?> workout<?= $hm_total != 1 ? 's' : '' ?> in the last 6 months</span>
            </div>
            <div class="mp-hm-grid" role="img" aria-label="Workout calendar: <?= $hm_total ?> workout days in the last 26 weeks">
                <span></span>
                <?php foreach (['', 'Mon', '', 'Wed', '', 'Fri', ''] as $dl): ?><span class="mp-hm-dl"><?= $dl ?></span><?php endforeach; ?>
                <?php for ($w = 0; $w < $hm_weeks; $w++):
                    $old = $w < $hm_old ? ' mp-hm-old' : ''; ?>
                    <span class="mp-hm-m<?= $old ?>"><?= $hm_months[$w] ?? '' ?></span>
                    <?php for ($dow = 0; $dow < 7; $dow++):
                        $ts = strtotime('+' . ($w * 7 + $dow) . ' days', $hm_start_ts);
                        $d  = date('Y-m-d', $ts);
                        if ($d > $today): ?>
                            <span class="mp-hm-c is-future<?= $old ?>"></span>
                        <?php continue; endif;
                        $info  = $days[$d] ?? null;
                        $level = 0;
                        if ($info) $level = $info['s'] > 0 ? min(4, max(1, (int)ceil($info['s'] / $hm_max * 4))) : 1;
                        $tip = date('D, M j', $ts) . ' · ' . (!$info ? 'Rest day'
                             : ($info['s'] > 0 ? $info['s'] . ' sets' . ($info['v'] > 0 ? ' · ' . number_format($info['v']) . ' kg' : '') . ($info['t'] ? ' · trainer session' : '') : 'Trainer session'));
                    ?>
                        <span class="mp-hm-c l<?= $level ?><?= $d === $today ? ' is-today' : '' ?><?= $old ?>" data-tip="<?= h($tip) ?>"></span>
                    <?php endfor; ?>
                <?php endfor; ?>
            </div>
            <div class="mp-hm-foot">
                <span>Darker = more sets</span>
                <span class="mp-hm-scale" aria-hidden="true">Less <i class="l0"></i><i class="l1"></i><i class="l2"></i><i class="l3"></i><i class="l4"></i> More</span>
            </div>
            <div class="mp-tip" id="mpHmTip" hidden></div>
        </div>
    </section>

    <!-- ===== Tabs + range (the range scopes every tab) ===== -->
    <div class="mp-bar">
        <div class="mp-tabs" role="tablist" aria-label="Progress views">
            <button type="button" role="tab" data-tab="overview" id="mpTabOverview" aria-controls="mpPaneOverview"><i class="fas fa-gauge-high"></i>Overview</button>
            <button type="button" role="tab" data-tab="exercises" id="mpTabExercises" aria-controls="mpPaneExercises"><i class="fas fa-chart-line"></i>Exercises</button>
            <button type="button" role="tab" data-tab="records" id="mpTabRecords" aria-controls="mpPaneRecords"><i class="fas fa-trophy"></i>Records</button>
            <button type="button" role="tab" data-tab="body" id="mpTabBody" aria-controls="mpPaneBody"><i class="fas fa-person"></i>Body</button>
        </div>
        <div class="mp-range" role="group" aria-label="Time range">
            <button type="button" data-range="30">30 days</button>
            <button type="button" data-range="90">90 days</button>
            <button type="button" data-range="365">12 months</button>
            <button type="button" data-range="all">All time</button>
        </div>
    </div>
    <div class="mp-range-lbl" id="mpRangeLabel">&nbsp;</div>

    <!-- ===== Overview ===== -->
    <section class="mp-pane" id="mpPaneOverview" role="tabpanel" aria-labelledby="mpTabOverview" data-pane="overview">
        <div class="mp-kpis">
            <div class="mp-kpi" data-kpi="workouts">
                <div class="mp-kpi-top"><span class="mp-kpi-label">Workouts</span><span class="mp-ico red"><i class="fas fa-calendar-check"></i></span></div>
                <div class="mp-kpi-val" data-v>0</div>
                <div class="mp-kpi-cmp" data-c></div>
                <div class="mp-kpi-sub" data-s></div>
            </div>
            <div class="mp-kpi" data-kpi="sets">
                <div class="mp-kpi-top"><span class="mp-kpi-label">Sets completed</span><span class="mp-ico slate"><i class="fas fa-layer-group"></i></span></div>
                <div class="mp-kpi-val" data-v>0</div>
                <div class="mp-kpi-cmp" data-c></div>
                <div class="mp-kpi-sub" data-s></div>
            </div>
            <div class="mp-kpi" data-kpi="volume">
                <div class="mp-kpi-top"><span class="mp-kpi-label">Weight lifted</span><span class="mp-ico slate"><i class="fas fa-weight-hanging"></i></span></div>
                <div class="mp-kpi-val" data-v>0</div>
                <div class="mp-kpi-cmp" data-c></div>
                <div class="mp-kpi-sub" data-s></div>
            </div>
            <div class="mp-kpi" data-kpi="prs">
                <div class="mp-kpi-top"><span class="mp-kpi-label">New records</span><span class="mp-ico amber"><i class="fas fa-trophy"></i></span></div>
                <div class="mp-kpi-val" data-v>0</div>
                <div class="mp-kpi-cmp" data-c></div>
                <div class="mp-kpi-sub" data-s></div>
            </div>
        </div>
        <div class="mp-bento">
            <section class="mp-card mp-s8">
                <div class="mp-card-head">
                    <div class="mp-ico red"><i class="fas fa-list-check"></i></div>
                    <div>
                        <h3 class="mp-card-title">Recent workouts</h3>
                        <div class="mp-card-sub">Tap a workout to see every exercise and set</div>
                    </div>
                </div>
                <div class="mp-card-body"><div class="mp-wo" id="mpWo"></div></div>
            </section>
            <section class="mp-card mp-s4">
                <div class="mp-card-head">
                    <div class="mp-ico amber"><i class="fas fa-medal"></i></div>
                    <div>
                        <h3 class="mp-card-title">Latest records</h3>
                        <div class="mp-card-sub">Personal bests you set in this period</div>
                    </div>
                </div>
                <div class="mp-card-body"><div id="mpLatest"></div></div>
            </section>
        </div>
    </section>

    <!-- ===== Exercises ===== -->
    <section class="mp-pane" id="mpPaneExercises" role="tabpanel" aria-labelledby="mpTabExercises" data-pane="exercises" hidden>
        <div class="mp-bento">
            <section class="mp-card mp-s4 mp-exlist-card">
                <div class="mp-card-head">
                    <div class="mp-ico slate"><i class="fas fa-dumbbell"></i></div>
                    <div>
                        <h3 class="mp-card-title">Your exercises</h3>
                        <div class="mp-card-sub" id="mpExCount"></div>
                    </div>
                </div>
                <div class="mp-card-body">
                    <label class="mp-search"><i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" id="mpExSearch" placeholder="Find an exercise" autocomplete="off" aria-label="Find an exercise">
                    </label>
                    <div class="mp-exlist" id="mpExList" role="listbox" aria-label="Exercises"></div>
                </div>
            </section>
            <section class="mp-card mp-s8">
                <div class="mp-card-head" id="mpExHead"></div>
                <div class="mp-card-body">
                    <div class="mp-figs" id="mpFigs"></div>
                    <div class="mp-chart" id="mpStrengthWrap"><canvas id="mpStrengthChart" aria-label="Exercise progress chart"></canvas></div>
                    <div class="mp-empty" id="mpStrengthEmpty" hidden>
                        <div class="mp-empty-ico"><i class="fas fa-chart-line"></i></div>
                        <p id="mpStrengthEmptyTxt"></p>
                    </div>
                    <div class="mp-note" id="mpStrengthNote" hidden></div>
                    <div class="mp-log" id="mpExLog"></div>
                </div>
            </section>
        </div>
    </section>

    <!-- ===== Records ===== -->
    <section class="mp-pane" id="mpPaneRecords" role="tabpanel" aria-labelledby="mpTabRecords" data-pane="records" hidden>
        <div class="mp-rec-bar">
            <div class="mp-filter" id="mpRecFilter" role="group" aria-label="Muscle group"></div>
            <div class="mp-seg" role="group" aria-label="Sort records">
                <button type="button" data-sort="recent">Newest</button>
                <button type="button" data-sort="gain">Most improved</button>
                <button type="button" data-sort="az">A–Z</button>
            </div>
        </div>
        <div class="mp-bento">
            <div class="mp-s8"><div class="mp-recs" id="mpRecs"></div></div>
            <section class="mp-card mp-s4">
                <div class="mp-card-head">
                    <div class="mp-ico amber"><i class="fas fa-bolt"></i></div>
                    <div>
                        <h3 class="mp-card-title">Record-breaking days</h3>
                        <div class="mp-card-sub">Workouts where you beat a best</div>
                    </div>
                </div>
                <div class="mp-card-body"><div class="mp-tl" id="mpRecDays"></div></div>
            </section>
        </div>
    </section>

    <!-- ===== Body ===== -->
    <section class="mp-pane" id="mpPaneBody" role="tabpanel" aria-labelledby="mpTabBody" data-pane="body" hidden>
        <div class="mp-bento">
            <section class="mp-card mp-s7">
                <div class="mp-card-head">
                    <div class="mp-ico red"><i class="fas fa-weight-scale"></i></div>
                    <div>
                        <h3 class="mp-card-title">Body weight</h3>
                        <div class="mp-card-sub">Your own weigh-ins and your trainer's</div>
                    </div>
                    <button type="button" class="mp-btn" id="mpBwOpen"><i class="fas fa-plus"></i> Log weight</button>
                </div>
                <div class="mp-card-body">
                    <form class="mp-bw-form" id="mpBwForm" hidden novalidate>
                        <div class="mp-bw-field">
                            <?= jcBodyUnitField('weight', $latest_weight, ['id' => 'mpBwValue', 'name' => 'weight', 'label' => "Today's weight", 'input_class' => 'mp-input', 'label_class' => 'mp-lbl']) ?>
                        </div>
                        <div class="mp-bw-acts">
                            <button type="button" class="mp-btn" id="mpBwCancel">Cancel</button>
                            <button type="submit" class="mp-btn mp-btn--primary" id="mpBwSave"><i class="fas fa-check"></i> Save</button>
                        </div>
                        <p class="mp-bw-err" id="mpBwErr" hidden></p>
                    </form>
                    <div class="mp-bw-fig" id="mpBwFig"></div>
                    <div class="mp-chart mp-chart--sm" id="mpBwWrap"><canvas id="mpBwChart" aria-label="Body weight chart"></canvas></div>
                    <div class="mp-bw-legend" id="mpBwLegend">
                        <span><i class="is-self"></i>Logged by you</span>
                        <span><i class="is-trainer"></i>Trainer weigh-in</span>
                    </div>
                    <div class="mp-empty" id="mpBwEmpty" hidden>
                        <div class="mp-empty-ico"><i class="fas fa-weight-scale"></i></div>
                        <p id="mpBwEmptyTxt"></p>
                    </div>
                </div>
            </section>
            <section class="mp-card mp-s5">
                <div class="mp-card-head">
                    <div class="mp-ico slate"><i class="fas fa-person-running"></i></div>
                    <div>
                        <h3 class="mp-card-title">Muscles trained</h3>
                        <div class="mp-card-sub">Share of your sets in this period</div>
                    </div>
                </div>
                <div class="mp-card-body">
                    <div class="mp-map"><?= wk_body_figures() ?></div>
                    <div class="mp-focus" id="mpFocus"></div>
                    <div class="mp-empty" id="mpFocusEmpty" hidden>
                        <div class="mp-empty-ico"><i class="fas fa-person-running"></i></div>
                        <p>No sets logged in this period.</p>
                    </div>
                    <div class="mp-note" id="mpFocusNote" hidden></div>
                </div>
            </section>
        </div>
    </section>
</div>

<style>
/* ============================================
   MY PROGRESS — hero, then four range-scoped tabs
   ============================================ */
.mp {
    --mp-gap: 20px;
    --mp-up: #15803d;        --mp-up-soft: rgba(34,197,94,.13);
    --mp-down: #c81e2f;      --mp-down-soft: rgba(220,53,69,.10);
    --mp-warn-ink: #92400e;  --mp-warn-soft: rgba(245,158,11,.14);
    --mp-gold: #a16207;      --mp-gold-soft: rgba(234,179,8,.15);
    --wk-fig: #e7eaef;       --wk-fig-m: #d2d8e0;
    max-width: 1320px; margin: 0 auto;
    container-type: inline-size;
}
[data-theme="dark"] .mp {
    --mp-up: #4ade80;        --mp-up-soft: rgba(74,222,128,.13);
    --mp-down: #f87171;      --mp-down-soft: rgba(248,113,113,.13);
    --mp-warn-ink: #fbbf24;  --mp-warn-soft: rgba(251,191,36,.12);
    --mp-gold: #facc15;      --mp-gold-soft: rgba(250,204,21,.12);
    --wk-fig: #3a4046;       --wk-fig-m: #4b5259;
}
.mp [hidden] { display: none !important; }
.mp button { font-family: inherit; }

/* ---------- Header ---------- */
.mp-head { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; margin-bottom: 24px; }
.mp-head-l { display: flex; align-items: center; gap: 14px; min-width: 0; }
.mp-head-ico {
    width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--red-soft); color: var(--red); font-size: 18px;
}
.mp-title { font-size: var(--jc-fs-h2); font-weight: 700; color: var(--text); line-height: 1.2; margin: 0 0 2px; }
.mp-sub { font-size: 13px; color: var(--text-muted); margin: 0; }
.mp-chips { display: flex; flex-wrap: wrap; gap: 8px; }
.mp-chip {
    display: inline-flex; align-items: center; gap: 7px; height: 34px; padding: 0 14px;
    border-radius: 30px; background: var(--surface); border: 1px solid var(--border);
    font-size: 13px; font-weight: 600; color: var(--text); white-space: nowrap;
    box-shadow: 0 1px 2px rgba(16,24,40,.04);
}
.mp-chip i { color: var(--red); font-size: 12px; }
.mp-chip span { color: var(--text-muted); font-weight: 500; }

/* ---------- Hero ---------- */
.mp-hero {
    position: relative; overflow: hidden; isolation: isolate;
    display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.08fr); gap: 28px; align-items: stretch;
    border-radius: 22px; color: #fff; padding: 28px 30px;
    background:
        radial-gradient(circle at 100% 0%, rgba(255,255,255,.18) 0, transparent 42%),
        radial-gradient(circle at 0% 130%, rgba(0,0,0,.28) 0, transparent 55%),
        linear-gradient(125deg, #ea4a58 0%, #dc3545 42%, #a51d2d 100%);
    box-shadow: 0 16px 34px -18px rgba(220,53,69,.65);
}
.mp-hero::before {
    content: ''; position: absolute; inset: 0; z-index: -1; pointer-events: none;
    background-image: radial-gradient(rgba(255,255,255,.14) 1px, transparent 1.5px);
    background-size: 16px 16px;
    -webkit-mask-image: linear-gradient(100deg, #000 0%, transparent 45%);
            mask-image: linear-gradient(100deg, #000 0%, transparent 45%);
}
.mp-hero::after {
    content: ''; position: absolute; z-index: -1; pointer-events: none;
    left: -120px; bottom: -190px; width: 360px; height: 360px; border-radius: 50%;
    border: 46px solid rgba(255,255,255,.06);
}
.mp-hero-main { display: flex; flex-direction: column; justify-content: space-between; gap: 22px; min-width: 0; }
.mp-hero-top { display: flex; align-items: center; gap: 22px; }

.mp-ring { position: relative; width: 116px; height: 116px; flex-shrink: 0; }
.mp-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); display: block; }
.mp-ring circle { fill: none; stroke-width: 10; }
.mp-ring .trk { stroke: rgba(255,255,255,.2); }
.mp-ring .val { stroke: #fff; stroke-linecap: round; }
.mp-ring .val[hidden] { display: none; }
.mp-ring-c { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; line-height: 1; }
.mp-ring-c b { font-size: 32px; font-weight: 800; letter-spacing: -1px; }
.mp-ring-c b small { font-size: 16px; font-weight: 600; opacity: .7; letter-spacing: 0; margin-left: 1px; }
.mp-ring-c span { font-size: 10px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; opacity: .75; margin-top: 6px; }

.mp-hero-txt { min-width: 0; }
.mp-eyebrow { font-size: 11.5px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; opacity: .8; margin-bottom: 6px; }
.mp-hero-h { font-size: 26px; font-weight: 800; letter-spacing: -.5px; line-height: 1.15; margin: 0 0 8px; color: #fff; }
.mp-hero-msg { font-size: 13.5px; line-height: 1.5; opacity: .92; margin: 0; max-width: 470px; }

.mp-week { display: flex; gap: 10px; }
.mp-wd { display: flex; flex-direction: column; align-items: center; gap: 6px; min-width: 34px; }
.mp-wd-dot {
    width: 34px; height: 34px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    background: rgba(255,255,255,.13); border: 1.5px solid transparent;
    font-size: 12px; color: transparent;
}
.mp-wd.is-done .mp-wd-dot { background: #fff; color: var(--red); box-shadow: 0 6px 14px -6px rgba(0,0,0,.4); }
.mp-wd.is-future .mp-wd-dot { background: transparent; border-color: rgba(255,255,255,.28); }
.mp-wd.is-today:not(.is-done) .mp-wd-dot { background: rgba(255,255,255,.2); border-color: #fff; }
.mp-wd-lbl { font-size: 11px; font-weight: 700; opacity: .72; }
.mp-wd.is-today .mp-wd-lbl { opacity: 1; }

.mp-hero-foot { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.mp-gchip {
    display: inline-flex; align-items: center; gap: 7px; height: 34px; padding: 0 13px;
    border-radius: 30px; background: rgba(255,255,255,.14); border: 1px solid rgba(255,255,255,.26);
    font-size: 12.5px; font-weight: 600; white-space: nowrap;
    -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px);
}
.mp-gchip i { font-size: 11px; opacity: .9; }
.mp-gchip span { opacity: .78; font-weight: 500; }
.mp-cta {
    display: inline-flex; align-items: center; gap: 8px; height: 36px; padding: 0 16px; margin-left: auto;
    border-radius: 30px; background: #fff; color: var(--red) !important;
    font-size: 13px; font-weight: 700; text-decoration: none; white-space: nowrap;
    box-shadow: 0 8px 18px -10px rgba(0,0,0,.5); transition: transform .15s ease;
}
.mp-cta:hover { transform: translateY(-1px); }
.mp-cta:focus-visible { outline: 2px solid #fff; outline-offset: 3px; }
.mp-cta i { font-size: 11px; }

/* Heatmap (white-on-red sequential ramp) */
.mp-hm {
    position: relative; min-width: 0;
    display: flex; flex-direction: column; justify-content: center; gap: 12px;
    padding: 18px 18px 14px; border-radius: 18px;
    background: rgba(255,255,255,.1); border: 1px solid rgba(255,255,255,.2);
    -webkit-backdrop-filter: blur(8px); backdrop-filter: blur(8px);
}
.mp-hm-head { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
.mp-hm-title { font-size: 14px; font-weight: 700; }
.mp-hm-count { font-size: 12px; opacity: .8; }
.mp-hm-grid {
    display: grid; grid-auto-flow: column; gap: 3px;
    grid-template-rows: 14px repeat(7, auto);
    grid-template-columns: 28px repeat(26, minmax(0, 1fr));
}
.mp-hm-m { font-size: 10.5px; font-weight: 600; opacity: .78; white-space: nowrap; line-height: 14px; overflow: visible; }
.mp-hm-dl { font-size: 10px; font-weight: 600; opacity: .7; line-height: 1; align-self: center; }
.mp-hm-c { aspect-ratio: 1; border-radius: 3px; background: rgba(255,255,255,.12); }
.mp-hm-c.l1, .mp-hm-scale .l1 { background: rgba(255,255,255,.36); }
.mp-hm-c.l2, .mp-hm-scale .l2 { background: rgba(255,255,255,.58); }
.mp-hm-c.l3, .mp-hm-scale .l3 { background: rgba(255,255,255,.8); }
.mp-hm-c.l4, .mp-hm-scale .l4 { background: #fff; }
.mp-hm-scale .l0 { background: rgba(255,255,255,.12); }
.mp-hm-c.is-future { background: transparent; }
.mp-hm-c.is-today { outline: 1.5px solid #fff; outline-offset: 1px; }
.mp-hm-foot { display: flex; align-items: center; justify-content: space-between; gap: 10px; font-size: 11px; opacity: .85; }
.mp-hm-scale { display: inline-flex; align-items: center; gap: 3px; }
.mp-hm-scale i { width: 10px; height: 10px; border-radius: 2px; display: inline-block; }
.mp-tip {
    position: absolute; z-index: 5; pointer-events: none; transform: translate(-50%, calc(-100% - 8px));
    background: #1f2328; color: #fff; font-size: 11.5px; font-weight: 600; line-height: 1.3;
    padding: 6px 10px; border-radius: 8px; white-space: nowrap; box-shadow: 0 8px 20px rgba(0,0,0,.3);
}

/* ---------- Tabs + range ---------- */
.mp-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px 16px; flex-wrap: wrap; margin: 28px 0 8px; }
.mp-tabs, .mp-range, .mp-seg {
    display: inline-flex; gap: 4px; padding: 4px;
    background: var(--surface); border: 1px solid var(--border); border-radius: 14px;
    box-shadow: 0 1px 2px rgba(16,24,40,.04);
}
.mp-tabs button, .mp-range button, .mp-seg button {
    display: inline-flex; align-items: center; gap: 8px;
    height: 38px; padding: 0 16px; border: 0; border-radius: 10px; background: transparent;
    font-size: 13.5px; font-weight: 700; color: var(--text-muted); white-space: nowrap; cursor: pointer;
    transition: background .15s ease, color .15s ease, box-shadow .15s ease;
}
.mp-tabs button i { font-size: 12.5px; }
.mp-range button, .mp-seg button { height: 34px; padding: 0 14px; font-size: 13px; font-weight: 600; }
.mp-tabs button:hover, .mp-range button:hover, .mp-seg button:hover { color: var(--text); background: var(--surface-2); }
.mp-tabs button[aria-selected="true"] { background: var(--text); color: var(--surface); }
.mp-tabs button[aria-selected="true"]:hover { background: var(--text); color: var(--surface); }
.mp-range button.active, .mp-seg button.active { background: var(--red); color: #fff; box-shadow: 0 6px 14px -6px rgba(220,53,69,.7); }
.mp-tabs button:focus-visible, .mp-range button:focus-visible, .mp-seg button:focus-visible { outline: 2px solid var(--red); outline-offset: 2px; }
.mp-range-lbl { font-size: 12.5px; color: var(--text-muted); margin: 0 0 16px 4px; }

/* ---------- KPI tiles ---------- */
.mp-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-bottom: var(--mp-gap); }
.mp-kpi {
    display: flex; flex-direction: column; min-width: 0;
    padding: 18px 20px; border-radius: 18px;
    background: var(--surface); border: 1px solid var(--border); box-shadow: 0 1px 2px rgba(16,24,40,.04);
}
.mp-kpi-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 10px; }
.mp-kpi-label { font-size: 13px; font-weight: 600; color: var(--text-muted); }
.mp-kpi-val { font-size: 30px; font-weight: 800; color: var(--text); letter-spacing: -.8px; line-height: 1.1; white-space: nowrap; }
.mp-kpi-val small { font-size: 14px; font-weight: 600; color: var(--text-muted); letter-spacing: 0; margin-left: 4px; }
.mp-kpi-cmp { display: flex; align-items: center; gap: 6px 8px; flex-wrap: wrap; min-height: 22px; margin: 10px 0 12px; font-size: 12px; color: var(--text-muted); }
.mp-kpi-sub { font-size: 12px; color: var(--text-muted); margin-top: auto; padding-top: 10px; border-top: 1px solid var(--border); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mp-delta { display: inline-flex; align-items: center; gap: 4px; height: 22px; padding: 0 8px; border-radius: 20px; font-size: 11.5px; font-weight: 700; white-space: nowrap; }
.mp-delta i { font-size: 9.5px; }
.mp-delta.up   { background: var(--mp-up-soft);   color: var(--mp-up); }
.mp-delta.down { background: var(--mp-down-soft); color: var(--mp-down); }
.mp-delta.flat { background: var(--surface-2);    color: var(--text-muted); }

.mp-ico {
    width: 36px; height: 36px; border-radius: 11px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center; font-size: 14px;
}
.mp-ico.red   { background: var(--red-soft); color: var(--red); }
.mp-ico.slate { background: var(--surface-2); color: var(--text); }
.mp-ico.amber { background: var(--mp-gold-soft); color: var(--mp-gold); }

/* ---------- Cards ---------- */
.mp-bento { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: var(--mp-gap); align-items: start; }
.mp-s8 { grid-column: span 8; } .mp-s4 { grid-column: span 4; }
.mp-s7 { grid-column: span 7; } .mp-s5 { grid-column: span 5; }
.mp-card {
    display: flex; flex-direction: column; min-width: 0;
    background: var(--surface); border: 1px solid var(--border); border-radius: 20px;
    box-shadow: 0 1px 2px rgba(16,24,40,.04);
}
.mp-card-head { display: flex; align-items: center; gap: 12px; padding: 20px 22px 0; flex-wrap: wrap; }
.mp-card-head > div:nth-child(2) { flex: 1; min-width: 0; }
.mp-card-title { font-size: 15px; font-weight: 700; color: var(--text); margin: 0; line-height: 1.3; }
.mp-card-sub { font-size: 12.5px; color: var(--text-muted); margin-top: 1px; }
.mp-card-body { display: flex; flex-direction: column; flex: 1; min-width: 0; padding: 18px 22px 22px; }
.mp-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 7px; height: 36px; padding: 0 15px;
    border-radius: 30px; border: 1px solid var(--border); background: var(--surface); color: var(--text);
    font-size: 13px; font-weight: 700; cursor: pointer; white-space: nowrap;
    transition: background .15s, color .15s, border-color .15s;
}
.mp-btn:hover { border-color: var(--red-mid); color: var(--red); background: var(--red-soft); }
.mp-btn--primary { background: var(--red); border-color: var(--red); color: #fff; }
.mp-btn--primary:hover { background: var(--red-dark); border-color: var(--red-dark); color: #fff; }
.mp-btn:disabled { opacity: .6; cursor: wait; }
.mp-btn i { font-size: 11.5px; }

.mp-note {
    display: flex; align-items: flex-start; gap: 10px; margin-top: 16px;
    padding: 12px 14px; border-radius: 12px; font-size: 13px; line-height: 1.45; color: var(--text);
    background: var(--surface-2);
}
.mp-note i { margin-top: 2px; flex-shrink: 0; }
.mp-note.warn { background: var(--mp-warn-soft); } .mp-note.warn i { color: #d97706; }
.mp-note.good { background: var(--mp-up-soft); }   .mp-note.good i { color: var(--mp-up); }
.mp-note.info i { color: var(--text-muted); }
[data-theme="dark"] .mp-note.warn i { color: var(--mp-warn-ink); }

/* Empty state */
.mp-empty { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 10px; text-align: center; padding: 28px 16px; }
.mp-empty-ico {
    width: 52px; height: 52px; border-radius: 16px; background: var(--surface-2);
    display: flex; align-items: center; justify-content: center; font-size: 20px; color: var(--text-muted);
}
.mp-empty p { font-size: 13px; color: var(--text-muted); margin: 0; line-height: 1.5; max-width: 340px; }

/* ---------- Overview: recent workouts ---------- */
.mp-wo { display: flex; flex-direction: column; gap: 8px; }
.mp-wo-item { border-radius: 16px; background: var(--surface-2); border: 1px solid transparent; transition: border-color .15s, background .15s; }
.mp-wo-item[open] { background: var(--surface); border-color: var(--border); }
.mp-wo-item summary { list-style: none; cursor: pointer; display: grid; grid-template-columns: 52px minmax(0, 1fr) auto 14px; gap: 14px; align-items: center; padding: 10px 14px 10px 10px; }
.mp-wo-item summary::-webkit-details-marker { display: none; }
.mp-wo-item summary:focus-visible { outline: 2px solid var(--red); outline-offset: 2px; border-radius: 16px; }
.mp-wo-date { width: 52px; height: 52px; border-radius: 13px; background: var(--surface); border: 1px solid var(--border); display: flex; flex-direction: column; align-items: center; justify-content: center; line-height: 1.05; }
.mp-wo-item[open] .mp-wo-date { background: var(--red-soft); border-color: transparent; }
.mp-wo-date small { font-size: 10px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--text-muted); }
.mp-wo-date b { font-size: 19px; font-weight: 800; color: var(--text); }
.mp-wo-t { min-width: 0; }
.mp-wo-t b { display: block; font-size: 14px; font-weight: 700; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mp-wo-t span { display: block; font-size: 12px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 2px; }
.mp-wo-badges { display: flex; align-items: center; gap: 6px; }
.mp-badge { display: inline-flex; align-items: center; gap: 5px; height: 24px; padding: 0 9px; border-radius: 20px; font-size: 11.5px; font-weight: 700; white-space: nowrap; background: var(--surface); color: var(--text-muted); border: 1px solid var(--border); }
.mp-badge--gold { background: var(--mp-gold-soft); color: var(--mp-gold); border-color: transparent; }
.mp-wo-chev { font-size: 11px; color: var(--text-light); transition: transform .2s; }
.mp-wo-item[open] .mp-wo-chev { transform: rotate(180deg); }
.mp-wo-ex { padding: 0 14px 12px 76px; display: flex; flex-direction: column; }
.mp-wo-ex button {
    display: grid; grid-template-columns: 10px minmax(0, 1fr) auto; gap: 10px; align-items: center; width: 100%;
    padding: 8px 4px; border: none; border-top: 1px solid var(--border); background: none; text-align: left; cursor: pointer;
    font-size: 13px; color: var(--text);
}
.mp-wo-ex button:first-child { border-top: none; }
.mp-wo-ex button:hover b { color: var(--red); }
.mp-wo-ex i.dot { width: 8px; height: 8px; border-radius: 50%; display: block; }
.mp-wo-ex b { font-weight: 600; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mp-wo-ex span { font-size: 12.5px; color: var(--text-muted); white-space: nowrap; font-variant-numeric: tabular-nums; }
.mp-wo-ex .fa-trophy { color: var(--mp-gold); margin-left: 6px; }
.mp-more { align-self: center; margin-top: 6px; }

/* Latest records */
.mp-latest { display: flex; flex-direction: column; gap: 8px; }
.mp-lr {
    display: grid; grid-template-columns: 34px minmax(0, 1fr) auto; gap: 12px; align-items: center; width: 100%; text-align: left;
    padding: 10px 12px; border-radius: 14px; border: 1px solid transparent; background: var(--surface-2); color: var(--text); cursor: pointer;
    transition: border-color .15s, transform .15s;
}
.mp-lr:hover { border-color: var(--border); transform: translateX(2px); }
.mp-lr-ico { width: 34px; height: 34px; border-radius: 10px; display: grid; place-items: center; background: var(--mp-gold-soft); color: var(--mp-gold); font-size: 13px; }
.mp-lr-t { min-width: 0; }
.mp-lr-t b { display: block; font-size: 13.5px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mp-lr-t small { display: block; font-size: 11.5px; color: var(--text-muted); margin-top: 1px; }
.mp-lr-v { text-align: right; }
.mp-lr-v b { display: block; font-size: 15px; font-weight: 800; white-space: nowrap; }
.mp-lr-v small { display: block; font-size: 11px; font-weight: 700; color: var(--mp-up); white-space: nowrap; }
.mp-link { align-self: flex-start; margin-top: 12px; padding: 0; border: none; background: none; font-size: 12.5px; font-weight: 700; color: var(--red); cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }

/* ---------- Exercises ---------- */
.mp-search { position: relative; display: block; margin-bottom: 12px; }
.mp-search i { position: absolute; left: 13px; top: 50%; transform: translateY(-50%); font-size: 12px; color: var(--text-muted); }
.mp-search input {
    width: 100%; height: 40px; padding: 0 12px 0 36px; border-radius: 12px; border: 1px solid var(--border);
    background: var(--surface-2); color: var(--text); font: inherit; font-size: 13px; outline: none;
}
.mp-search input:focus { border-color: var(--red); background: var(--surface); }
.mp-exlist { display: flex; flex-direction: column; gap: 2px; max-height: 620px; overflow-y: auto; margin: 0 -6px; padding: 0 6px; overscroll-behavior: contain; }
.mp-exgrp { display: flex; align-items: center; gap: 8px; padding: 12px 6px 6px; font-size: 11px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); }
.mp-exgrp:first-child { padding-top: 2px; }
.mp-exgrp i { width: 8px; height: 8px; border-radius: 50%; }
.mp-exrow {
    display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 10px; align-items: center; width: 100%; text-align: left;
    padding: 9px 10px; border-radius: 12px; border: 1px solid transparent; background: none; color: var(--text); cursor: pointer;
}
.mp-exrow:hover { background: var(--surface-2); }
.mp-exrow[aria-selected="true"] { background: var(--red-soft); border-color: var(--red); }
.mp-exrow b { display: block; font-size: 13.5px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mp-exrow small { display: block; font-size: 11.5px; color: var(--text-muted); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mp-exrow em { font-style: normal; font-size: 13px; font-weight: 800; color: var(--text); white-space: nowrap; }
.mp-exrow em small { display: inline; font-size: 11px; font-weight: 600; color: var(--text-muted); margin-left: 2px; }
.mp-exrow.is-out b, .mp-exrow.is-out em { color: var(--text-muted); }
.mp-exhead-t { flex: 1; min-width: 0; }
.mp-exhead-t h3 { font-size: 19px; font-weight: 800; letter-spacing: -.3px; color: var(--text); margin: 0; line-height: 1.25; }
.mp-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
.mp-tag { display: inline-flex; align-items: center; gap: 6px; height: 24px; padding: 0 10px; border-radius: 20px; background: var(--surface-2); color: var(--text-muted); font-size: 11.5px; font-weight: 600; white-space: nowrap; }
.mp-tag i.dot { width: 7px; height: 7px; border-radius: 50%; display: inline-block; }
.mp-tag--gold { background: var(--mp-gold-soft); color: var(--mp-gold); }

.mp-figs { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin-bottom: 16px; }
.mp-fig { min-width: 0; padding: 12px 14px; border-radius: 14px; background: var(--surface-2); }
.mp-fig-l { font-size: 11.5px; font-weight: 600; color: var(--text-muted); white-space: nowrap; }
.mp-fig-v { font-size: 20px; font-weight: 800; color: var(--text); letter-spacing: -.4px; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mp-fig-v small { font-size: 12px; font-weight: 600; color: var(--text-muted); letter-spacing: 0; margin-left: 3px; }
.mp-fig-d { font-size: 11.5px; color: var(--text-muted); margin-top: 1px; white-space: nowrap; }
.mp-fig-v.up { color: var(--mp-up); } .mp-fig-v.down { color: var(--mp-down); }
.mp-fig.is-best { background: var(--mp-gold-soft); }
.mp-fig.is-best .mp-fig-l { color: var(--mp-gold); }

/* Fixed basis + explicit min-height so the canvas can't feed back into its own container size */
.mp-chart { position: relative; flex: 0 0 280px; height: 280px; }
.mp-chart--sm { flex-basis: 240px; height: 240px; }

.mp-log { margin-top: 18px; }
.mp-log h4 { font-size: 11.5px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); margin: 0 0 8px; }
.mp-log table { width: 100%; border-collapse: collapse; font-size: 13px; font-variant-numeric: tabular-nums; }
.mp-log th { text-align: left; font-size: 11px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: .05em; padding: 6px 8px; border-bottom: 1px solid var(--border); }
.mp-log td { padding: 9px 8px; border-bottom: 1px solid var(--border); color: var(--text); }
.mp-log th:last-child, .mp-log td:last-child { text-align: right; }
.mp-log td:nth-child(2) { color: var(--text-muted); }
.mp-log tr.is-pr td:last-child { color: var(--mp-gold); font-weight: 800; }

/* ---------- Records ---------- */
.mp-rec-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
.mp-filter { display: flex; flex-wrap: wrap; gap: 8px; }
.mp-filter button {
    display: inline-flex; align-items: center; gap: 7px; height: 34px; padding: 0 13px; border-radius: 30px;
    border: 1px solid var(--border); background: var(--surface); color: var(--text); font-size: 12.5px; font-weight: 700; cursor: pointer;
}
.mp-filter button i { width: 8px; height: 8px; border-radius: 50%; display: inline-block; }
.mp-filter button small { font-size: 11px; font-weight: 700; color: var(--text-muted); }
.mp-filter button[aria-pressed="true"] { background: var(--text); color: var(--surface); border-color: var(--text); }
.mp-filter button[aria-pressed="true"] small { color: inherit; opacity: .7; }
.mp-recs { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.mp-rec {
    position: relative; display: flex; flex-direction: column; gap: 4px; min-width: 0; text-align: left;
    padding: 15px 16px 14px; border-radius: 18px; border: 1px solid var(--border); background: var(--surface); color: var(--text); cursor: pointer;
    box-shadow: 0 1px 2px rgba(16,24,40,.04); transition: border-color .15s, transform .15s, box-shadow .15s;
}
.mp-rec:hover { border-color: var(--red-mid); transform: translateY(-2px); box-shadow: 0 12px 24px -18px rgba(16,24,40,.45); }
.mp-rec-top { display: flex; align-items: center; gap: 7px; font-size: 11.5px; font-weight: 700; color: var(--text-muted); }
.mp-rec-top i { width: 8px; height: 8px; border-radius: 50%; }
.mp-rec-top em { margin-left: auto; font-style: normal; font-size: 9.5px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; padding: 2px 7px; border-radius: 20px; background: var(--mp-gold-soft); color: var(--mp-gold); }
.mp-rec-name { font-size: 14px; font-weight: 700; line-height: 1.3; min-height: 2.6em; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.mp-rec-val { font-size: 26px; font-weight: 800; letter-spacing: -.6px; line-height: 1.1; margin-top: 2px; }
.mp-rec-val small { font-size: 13px; font-weight: 700; color: var(--text-muted); letter-spacing: 0; margin-left: 3px; }
.mp-rec-sub { font-size: 12px; color: var(--text-muted); }
.mp-rec-sub b { color: var(--mp-up); font-weight: 700; }
.mp-rec-spark { width: 100%; height: 30px; display: block; margin-top: 8px; overflow: visible; }
.mp-tl { display: flex; flex-direction: column; }
.mp-tl-day { display: grid; grid-template-columns: 46px minmax(0, 1fr); gap: 12px; padding: 10px 0; border-top: 1px solid var(--border); }
.mp-tl-day:first-child { border-top: none; padding-top: 0; }
.mp-tl-date { text-align: center; line-height: 1.1; }
.mp-tl-date small { display: block; font-size: 10px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--text-muted); }
.mp-tl-date b { font-size: 18px; font-weight: 800; color: var(--text); }
.mp-tl-list { display: flex; flex-direction: column; gap: 5px; min-width: 0; }
.mp-tl-list button { display: flex; align-items: baseline; gap: 8px; padding: 0; border: none; background: none; text-align: left; cursor: pointer; font-size: 13px; color: var(--text); min-width: 0; }
.mp-tl-list button span { min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-weight: 600; }
.mp-tl-list button b { flex-shrink: 0; font-weight: 800; }
.mp-tl-list button small { flex-shrink: 0; font-size: 11.5px; font-weight: 700; color: var(--mp-up); }
.mp-tl-list button:hover span { color: var(--red); }

/* ---------- Body ---------- */
.mp-bw-form { display: flex; align-items: flex-end; gap: 12px; flex-wrap: wrap; padding: 14px; margin-bottom: 16px; border-radius: 16px; background: var(--surface-2); }
.mp-bw-field { flex: 1 1 220px; min-width: 0; }
.mp-bw-field .jc-bu-hint { margin-bottom: -4px; }
.mp-lbl { font-size: 12px; font-weight: 700; color: var(--text); }
.mp-input {
    height: 42px; padding: 0 12px; border-radius: 12px; border: 1px solid var(--border); background: var(--surface); color: var(--text);
    font: inherit; font-size: 15px; font-weight: 700; outline: none;
}
.mp-input:focus { border-color: var(--red); }
.mp-bw-acts { display: flex; gap: 8px; padding-bottom: 22px; }
.mp-bw-err { flex-basis: 100%; margin: 0; font-size: 12.5px; font-weight: 600; color: var(--red); }
.mp-bw-fig { display: flex; align-items: center; gap: 10px 14px; flex-wrap: wrap; margin-bottom: 14px; }
.mp-bw-val { font-size: 30px; font-weight: 800; color: var(--text); letter-spacing: -.8px; line-height: 1.1; }
.mp-bw-val small { font-size: 14px; font-weight: 600; color: var(--text-muted); letter-spacing: 0; margin-left: 4px; }
.mp-bw-meta { font-size: 12.5px; color: var(--text-muted); }
.mp-bw-hint { flex-basis: 100%; font-size: 12.5px; color: var(--text-muted); }
.mp-bmi { margin-left: auto; padding: 8px 12px; border-radius: 12px; background: var(--surface-2); text-align: right; line-height: 1.2; }
.mp-bmi b { display: block; font-size: 15px; font-weight: 800; color: var(--text); }
.mp-bmi small { font-size: 11px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: .05em; }
.mp-bw-legend { display: flex; gap: 16px; justify-content: center; margin-top: 10px; font-size: 12px; color: var(--text-muted); }
.mp-bw-legend span { display: inline-flex; align-items: center; gap: 6px; }
.mp-bw-legend i { width: 10px; height: 10px; border-radius: 50%; border: 2px solid var(--red); display: inline-block; }
.mp-bw-legend i.is-self { background: var(--red); }
.mp-bw-legend i.is-trainer { background: var(--surface); }

.mp-map { margin: -4px 0 14px; }
.mp-map .wk-figs { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; padding: 0 18px; }
.mp-map .wk-fig-wrap { display: flex; flex-direction: column; align-items: center; gap: 4px; margin: 0; }
.mp-map .wk-fig { width: 100%; max-width: 120px; height: auto; display: block; }
.mp-map .wk-fig-cap { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .1em; color: var(--text-light); }
.mp-map .wk-fig-base > * { fill: var(--wk-fig); }
.mp-map .wk-fig [data-m] { fill: var(--wk-fig-m); stroke: var(--surface); stroke-width: .8; transition: fill .35s ease; }
.mp-map .wk-fig-lines line { stroke: var(--surface); stroke-width: .9; opacity: .7; }
.mp-map .wk-fig .lv1 { fill: rgba(220,53,69,.3); }
.mp-map .wk-fig .lv2 { fill: rgba(220,53,69,.52); }
.mp-map .wk-fig .lv3 { fill: rgba(220,53,69,.76); }
.mp-map .wk-fig .lv4 { fill: #dc3545; }
.mp-focus { display: flex; flex-direction: column; gap: 11px; }
.mp-fr { display: grid; grid-template-columns: 86px minmax(0, 1fr) 92px; align-items: center; gap: 12px; font-size: 13px; }
.mp-fr-name { display: flex; align-items: center; gap: 7px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mp-fr-name i { width: 7px; height: 7px; border-radius: 50%; flex-shrink: 0; }
.mp-fr-track { height: 9px; border-radius: 0 4px 4px 0; background: var(--surface-2); overflow: hidden; }
.mp-fr-fill { display: block; height: 100%; border-radius: 0 4px 4px 0; background: var(--red); transition: width .5s cubic-bezier(.4,0,.2,1); }
.mp-fr-val { text-align: right; font-size: 12.5px; color: var(--text-muted); font-variant-numeric: tabular-nums; white-space: nowrap; }
.mp-fr-val b { color: var(--text); font-weight: 700; }
.mp-fr.zero .mp-fr-name { color: var(--text-muted); font-weight: 500; }

/* ---------- Responsive (container-based) ---------- */
@container (max-width: 1100px) {
    .mp-recs { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@container (max-width: 900px) {
    .mp-hero { grid-template-columns: 1fr; }
    .mp-hm { max-width: 620px; }
    .mp-s8, .mp-s4, .mp-s7, .mp-s5 { grid-column: span 12; }
    .mp-exlist { max-height: 300px; }
}
@container (max-width: 760px) {
    .mp-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .mp-figs { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .mp-tabs, .mp-range { display: flex; width: 100%; }
    .mp-tabs button, .mp-range button { flex: 1; justify-content: center; padding: 0 6px; }
}
@container (max-width: 600px) {
    .mp { --mp-gap: 16px; }
    .mp-hero { padding: 22px 18px; gap: 20px; border-radius: 20px; }
    .mp-hero-top { gap: 16px; }
    .mp-ring { width: 92px; height: 92px; }
    .mp-ring-c b { font-size: 26px; }
    .mp-hero-h { font-size: 20px; }
    .mp-hero-msg { font-size: 13px; }
    .mp-week { justify-content: space-between; gap: 4px; }
    .mp-wd { min-width: 0; }
    .mp-wd-dot { width: 30px; height: 30px; }
    .mp-cta { margin-left: 0; width: 100%; justify-content: center; }
    .mp-hm { padding: 14px 12px 12px; }
    .mp-hm-old { display: none; }
    .mp-hm-grid { grid-template-columns: 26px repeat(18, minmax(0, 1fr)); }
    .mp-bar { margin-top: 22px; }
    .mp-tabs button { flex-direction: column; gap: 3px; height: 50px; font-size: 11.5px; }
    .mp-tabs button i { font-size: 14px; }
    .mp-range button { font-size: 12.5px; }
    .mp-kpis { gap: 12px; }
    .mp-kpi { padding: 14px; border-radius: 16px; }
    .mp-kpi-val { font-size: 24px; }
    .mp-card-head { padding: 16px 16px 0; }
    .mp-card-body { padding: 16px; }
    .mp-chart, .mp-chart--sm { flex-basis: 220px; height: 220px; }
    .mp-recs { grid-template-columns: 1fr; }
    .mp-wo-item summary { grid-template-columns: 46px minmax(0, 1fr) 12px; gap: 12px; }
    .mp-wo-badges { display: none; }
    .mp-wo-date { width: 46px; height: 46px; }
    .mp-wo-ex { padding-left: 14px; }
    .mp-fr { grid-template-columns: 76px minmax(0, 1fr) 82px; gap: 10px; }
    .mp-bw-acts { padding-bottom: 0; width: 100%; }
    .mp-bw-acts .mp-btn { flex: 1; }
    .mp-bmi { margin-left: 0; }
}
@media (prefers-reduced-motion: reduce) {
    .mp *, .mp *::before { transition: none !important; animation: none !important; }
}
</style>

<script>
(function () {
    const root = document.getElementById('mpRoot');
    if (!root) return;

    // The SPA shell drops the old fragment without telling its charts; free any
    // Chart.js instances whose canvas is no longer in the page.
    if (window.Chart && Chart.instances) {
        Object.values(Chart.instances).forEach(c => { if (!c.canvas || !c.canvas.isConnected) c.destroy(); });
    }
    if (window.jcBodyUnits) window.jcBodyUnits.mount(root);

    const D = <?= json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    const RANGE_KEY = 'jcf-progress-range', TAB_KEY = 'jcf-progress-tab';
    const RANGES = { '30': 30, '90': 90, '365': 365, 'all': null };
    const TABS = ['overview', 'exercises', 'records', 'body'];
    const MAIN_GROUPS = ['Chest', 'Back', 'Legs', 'Shoulders', 'Biceps', 'Triceps', 'Core'];
    const GROUP_ORDER = ['Chest', 'Back', 'Shoulders', 'Biceps', 'Triceps', 'Legs', 'Core', 'Full Body', 'Cardio', 'Mobility', 'Other'];
    const MS_DAY = 86400000;

    /* ── helpers ── */
    const $ = sel => root.querySelector(sel);
    const $$ = sel => Array.from(root.querySelectorAll(sel));
    const toDate = s => { const p = s.split('-').map(Number); return new Date(p[0], p[1] - 1, p[2]); };
    const iso = dt => dt.getFullYear() + '-' + String(dt.getMonth() + 1).padStart(2, '0') + '-' + String(dt.getDate()).padStart(2, '0');
    const addDays = (s, n) => { const d = toDate(s); d.setDate(d.getDate() + n); return iso(d); };
    const fmtDate = (s, o) => toDate(s).toLocaleDateString('en-US', o || { month: 'short', day: 'numeric' });
    const fmtNum = n => Math.round(n).toLocaleString('en-US');
    const fmtCompact = n => n >= 1e6 ? (n / 1e6).toFixed(1).replace(/\.0$/, '') + 'M'
                          : n >= 1e4 ? (n / 1e3).toFixed(1).replace(/\.0$/, '') + 'K' : fmtNum(n);
    const fmtKg = w => (Math.round(w * 10) / 10).toLocaleString('en-US', { maximumFractionDigits: 1 });
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const inWin = (d, a, b) => d >= a && d <= b;   // ISO dates compare as strings
    const plural = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');
    const daysAgo = s => Math.round((toDate(D.today) - toDate(s)) / MS_DAY);
    const colorOf = g => (D.colors && D.colors[g]) || '#94a3b8';
    const fmtDur = s => s >= 3600 ? Math.floor(s / 3600) + 'h ' + Math.round(s % 3600 / 60) + 'm' : Math.max(1, Math.round(s / 60)) + ' min';

    // Every exercise in its own unit: kg (loaded lifts), reps (bodyweight), seconds (holds)
    const fmtSecs = s => s < 60 ? s + 's' : Math.floor(s / 60) + 'm ' + String(s % 60).padStart(2, '0') + 's';
    const fmtVal = (v, m) => m === 'load' ? fmtKg(v) + ' kg' : m === 'time' ? fmtSecs(Math.round(v)) : Math.round(v) + ' reps';
    const valHtml = (v, m) => m === 'load' ? fmtKg(v) + '<small>kg</small>'
                            : m === 'time' ? (v < 60 ? Math.round(v) + '<small>sec</small>' : fmtSecs(Math.round(v)))
                            : Math.round(v) + '<small>reps</small>';
    const gainText = (g, m) => '+' + (m === 'load' ? fmtKg(g) + ' kg' : m === 'time' ? Math.round(g) + 's' : plural(Math.round(g), 'rep'));
    const UNIT_NOTE = { load: 'Counted in kg', reps: 'Counted in reps', time: 'Counted in seconds' };

    let range = '90', tab = 'overview';
    try { const r = localStorage.getItem(RANGE_KEY); if (r && r in RANGES) range = r; } catch (e) {}
    try { const t = localStorage.getItem(TAB_KEY); if (TABS.includes(t)) tab = t; } catch (e) {}

    function windowFor(r) {
        const n = RANGES[r];
        if (!n) return { start: D.firstDate || D.today, end: D.today, prevStart: null, prevEnd: null, n: null };
        const start = addDays(D.today, -(n - 1));
        return { start, end: D.today, prevStart: addDays(start, -n), prevEnd: addDays(start, -1), n };
    }
    const periodName = w => w.n === 365 ? '12 months' : w.n + ' days';

    /* ── Exercises: records are measured in each exercise's own unit ──
       series entry: [date, best set, sets, reps, kg lifted, label] */
    const EX = D.ex || [];
    const PR = [];   // { d, i, v, prev } — a session that beat every earlier one
    EX.forEach((e, i) => {
        e.i = i; e.prd = new Set(); e.best = 0; e.bestDate = null; e.first = null;
        e.byDate = {};
        e.s.forEach(p => {
            e.byDate[p[0]] = p;
            const v = p[1];
            if (v > 0 && !e.first) e.first = p;
            if (v > 0 && e.best > 0 && v > e.best) { PR.push({ d: p[0], i, v, prev: e.best }); e.prd.add(p[0]); }
            if (v > e.best) { e.best = v; e.bestDate = p[0]; }
        });
    });
    PR.sort((a, b) => (a.d < b.d ? -1 : a.d > b.d ? 1 : 0));
    const seriesIn = (e, w) => e.s.filter(p => inWin(p[0], w.start, w.end));

    /* ═════════ Overview ═════════ */
    function summarize(a, b) {
        let workouts = 0, sets = 0, vol = 0;
        D.days.forEach(([d, s, v]) => {
            if (!inWin(d, a, b)) return;
            workouts++; sets += s; vol += v;
        });
        const exercises = EX.filter(e => e.s.some(p => inWin(p[0], a, b))).length;
        const prs = PR.filter(p => inWin(p.d, a, b));
        return { workouts, sets, vol, exercises, prs };
    }

    function deltaChip(cur, prev, asPct) {
        if (cur === prev) return '<span class="mp-delta flat"><i class="fas fa-minus"></i>Same</span>';
        const up = cur > prev;
        let txt;
        if (asPct && prev > 0 && cur / prev >= 3) txt = Math.round(cur / prev) + '×';   // "15×" reads better than "1405%"
        else if (asPct && prev > 0) txt = Math.round(Math.abs(cur - prev) / prev * 100) + '%';
        else txt = (up ? '+' : '−') + fmtCompact(Math.abs(cur - prev));
        return '<span class="mp-delta ' + (up ? 'up' : 'down') + '"><i class="fas fa-arrow-' + (up ? 'up' : 'down') + '"></i>' + txt + '</span>';
    }

    function setKpi(key, valueHtml, cmpHtml, sub) {
        const el = root.querySelector('[data-kpi="' + key + '"]');
        el.querySelector('[data-v]').innerHTML = valueHtml;
        el.querySelector('[data-c]').innerHTML = cmpHtml;
        el.querySelector('[data-s]').textContent = sub;
        el.querySelector('[data-s]').title = sub;
    }

    function renderKpis(w) {
        const cur = summarize(w.start, w.end);
        const prev = w.prevStart ? summarize(w.prevStart, w.prevEnd) : null;
        const cmp = (c, p, pct) => prev
            ? deltaChip(c, p, pct) + '<span>vs previous ' + periodName(w) + '</span>'
            : '<span>Since ' + (D.firstDate ? fmtDate(D.firstDate, { month: 'short', day: 'numeric', year: 'numeric' }) : 'you joined') + '</span>';

        const spanDays = daysAgo(w.start) + 1;
        const perWeek = cur.workouts / Math.max(1, spanDays / 7);
        setKpi('workouts', fmtNum(cur.workouts), cmp(cur.workouts, prev && prev.workouts, false),
            cur.workouts ? 'Avg ' + perWeek.toFixed(1) + ' per week' : 'No workouts in this period');
        setKpi('sets', fmtNum(cur.sets), cmp(cur.sets, prev && prev.sets, true),
            cur.exercises ? 'Across ' + plural(cur.exercises, 'exercise') : 'No sets in this period');
        setKpi('volume', fmtCompact(cur.vol) + '<small>kg</small>', cmp(cur.vol, prev && prev.vol, true),
            cur.vol ? 'Reps × kg on weighted lifts' : 'No weighted lifts in this period');
        const last = cur.prs[cur.prs.length - 1];
        setKpi('prs', fmtNum(cur.prs.length), cmp(cur.prs.length, prev && prev.prs.length, false),
            last ? 'Latest: ' + EX[last.i].n + ' · ' + fmtVal(last.v, EX[last.i].m) : 'Beat a previous best to set one');
    }

    let woShown = 8;
    function renderRecent(w) {
        const box = $('#mpWo');
        const list = (D.wo || []).filter(x => inWin(x[0], w.start, w.end));
        if (!list.length) {
            box.innerHTML = '<div class="mp-empty"><div class="mp-empty-ico"><i class="fas fa-dumbbell"></i></div><p>No workouts in this period yet. Start one from My Workout — every set you tick shows up here.</p></div>';
            return;
        }
        box.innerHTML = list.slice(0, woShown).map(x => {
            const [d, title, idx, dur, trainerOnly] = x;
            const rows = idx.map(i => ({ e: EX[i], p: EX[i].byDate[d] })).filter(r => r.p);
            const sets = rows.reduce((n, r) => n + r.p[2], 0);
            const prs = rows.filter(r => r.e.prd.has(d)).length;
            const dt = toDate(d);
            const meta = trainerOnly ? 'Completed with your trainer'
                : [plural(rows.length, 'exercise'), plural(sets, 'set'), dur ? fmtDur(dur) : ''].filter(Boolean).join(' · ');
            return `<details class="mp-wo-item">
                <summary>
                    <span class="mp-wo-date"><small>${dt.toLocaleDateString('en-US', { weekday: 'short' })}</small><b>${dt.getDate()}</b></span>
                    <span class="mp-wo-t"><b>${esc(title)}</b><span>${esc(fmtDate(d, { month: 'long', day: 'numeric' }))}${daysAgo(d) === 0 ? ' · today' : daysAgo(d) === 1 ? ' · yesterday' : ''} · ${esc(meta)}</span></span>
                    <span class="mp-wo-badges">${prs ? `<span class="mp-badge mp-badge--gold"><i class="fas fa-trophy"></i>${prs} record${prs > 1 ? 's' : ''}</span>` : ''}${trainerOnly ? '<span class="mp-badge"><i class="fas fa-user-tie"></i>Trainer</span>' : ''}</span>
                    <i class="fas fa-chevron-down mp-wo-chev" aria-hidden="true"></i>
                </summary>
                <div class="mp-wo-ex">${rows.length ? rows.map(r =>
                    `<button type="button" data-ex="${r.e.i}"><i class="dot" style="background:${colorOf(r.e.g)}"></i><b>${esc(r.e.n)}</b><span>${esc(r.p[5] || plural(r.p[2], 'set'))}${r.e.prd.has(d) ? '<i class="fas fa-trophy" title="Personal record"></i>' : ''}</span></button>`).join('')
                    : '<p class="mp-card-sub" style="padding:4px 0 2px;">Your trainer recorded this session.</p>'}</div>
            </details>`;
        }).join('') + (list.length > woShown ? `<button type="button" class="mp-btn mp-more" data-more>Show ${Math.min(8, list.length - woShown)} more</button>` : '');
    }

    function renderLatest(w) {
        const box = $('#mpLatest');
        const list = PR.filter(p => inWin(p.d, w.start, w.end)).slice(-6).reverse();
        const anyRecords = EX.some(e => e.best > 0);
        if (!list.length) {
            box.innerHTML = '<div class="mp-empty"><div class="mp-empty-ico"><i class="fas fa-medal"></i></div><p>' +
                (anyRecords ? 'No new records in this period — your all-time bests are on the Records tab.' : 'Your personal bests show up here once you log a few workouts.') + '</p></div>' +
                (anyRecords ? '<button type="button" class="mp-link" data-go-tab="records">See all records <i class="fas fa-arrow-right"></i></button>' : '');
            return;
        }
        box.innerHTML = '<div class="mp-latest">' + list.map(p => {
            const e = EX[p.i];
            return `<button type="button" class="mp-lr" data-ex="${p.i}">
                <span class="mp-lr-ico"><i class="fas fa-trophy"></i></span>
                <span class="mp-lr-t"><b>${esc(e.n)}</b><small>${esc(fmtDate(p.d, { month: 'short', day: 'numeric', year: 'numeric' }))}</small></span>
                <span class="mp-lr-v"><b>${esc(fmtVal(p.v, e.m))}</b><small>${esc(gainText(p.v - p.prev, e.m))}</small></span>
            </button>`;
        }).join('') + '</div><button type="button" class="mp-link" data-go-tab="records">See all records <i class="fas fa-arrow-right"></i></button>';
    }

    /* ═════════ Exercises ═════════ */
    let exSel = null, exPinned = false, exQuery = '';
    function pickExercise(w) {
        if (exSel !== null && (exPinned || seriesIn(EX[exSel], w).length)) return exSel;
        let best = null, bestN = 0;
        EX.forEach(e => {
            const n = seriesIn(e, w).length;
            if (n > bestN || (n === bestN && n > 0 && best !== null && e.best > EX[best].best && e.m === EX[best].m)) { bestN = n; best = e.i; }
        });
        return best !== null ? best : (EX.length ? 0 : null);
    }

    function renderExList(w) {
        const list = $('#mpExList');
        const q = exQuery.trim().toLowerCase();
        const groups = {};
        EX.forEach(e => { if (!q || e.n.toLowerCase().includes(q)) (groups[e.g] = groups[e.g] || []).push(e); });
        const order = Object.keys(groups).sort((a, b) => (GROUP_ORDER.indexOf(a) + 99) % 99 - (GROUP_ORDER.indexOf(b) + 99) % 99);
        const inRange = EX.filter(e => seriesIn(e, w).length).length;
        $('#mpExCount').textContent = EX.length ? plural(EX.length, 'exercise') + ' logged · ' + inRange + ' in this period' : 'Nothing logged yet';
        if (!EX.length) { list.innerHTML = '<div class="mp-empty"><p>Exercises you log appear here.</p></div>'; return; }
        if (!order.length) { list.innerHTML = '<div class="mp-empty"><p>No exercise matches "' + esc(exQuery) + '".</p></div>'; return; }
        list.innerHTML = order.map(g => {
            const rows = groups[g].map(e => ({ e, n: seriesIn(e, w).length }))
                .sort((a, b) => b.n - a.n || b.e.s.length - a.e.s.length || a.e.n.localeCompare(b.e.n));
            return `<div class="mp-exgrp"><i style="background:${colorOf(g)}"></i>${esc(g)}</div>` + rows.map(({ e, n }) => {
                const last = e.s[e.s.length - 1];
                const sub = n ? plural(n, 'session') + ' in this period' : 'Last done ' + fmtDate(last[0], { month: 'short', day: 'numeric', year: 'numeric' });
                return `<button type="button" class="mp-exrow${n ? '' : ' is-out'}" role="option" data-ex="${e.i}" aria-selected="${e.i === exSel}">
                    <span style="min-width:0"><b>${esc(e.n)}</b><small>${esc(sub)}</small></span>
                    <em>${e.best > 0 ? valHtml(e.best, e.m) : '—'}</em>
                </button>`;
            }).join('');
        }).join('');
    }

    function fig(label, valueHtml, sub, cls, boxCls) {
        return '<div class="mp-fig' + (boxCls ? ' ' + boxCls : '') + '"><div class="mp-fig-l">' + label + '</div><div class="mp-fig-v ' + (cls || '') + '">' + valueHtml +
               '</div><div class="mp-fig-d">' + (sub || '&nbsp;') + '</div></div>';
    }

    function renderExDetail(w) {
        const head = $('#mpExHead'), figs = $('#mpFigs'), note = $('#mpStrengthNote'), logBox = $('#mpExLog');
        note.hidden = true;
        if (exSel === null) {
            head.innerHTML = '';
            figs.hidden = true; $('#mpStrengthWrap').hidden = true; logBox.innerHTML = '';
            $('#mpStrengthEmptyTxt').textContent = 'Log a workout and every exercise you do gets its own progress chart here.';
            $('#mpStrengthEmpty').hidden = false;
            destroyChart('strength');
            return;
        }
        const e = EX[exSel];
        head.innerHTML = `<div class="mp-ico red"><i class="fas fa-chart-line"></i></div>
            <div class="mp-exhead-t"><h3>${esc(e.n)}</h3>
                <div class="mp-tags"><span class="mp-tag"><i class="dot" style="background:${colorOf(e.g)}"></i>${esc(e.g)}</span>
                <span class="mp-tag">${UNIT_NOTE[e.m]}</span>
                ${e.best > 0 ? `<span class="mp-tag mp-tag--gold"><i class="fas fa-trophy"></i> Best ${esc(fmtVal(e.best, e.m))}</span>` : ''}</div>
            </div>`;

        const all = seriesIn(e, w);
        const pts = all.filter(p => p[1] > 0).map(p => [p[0], p[1]]);
        const has = pts.length > 0;
        figs.hidden = !has;
        $('#mpStrengthWrap').hidden = !has;
        $('#mpStrengthEmpty').hidden = has;
        if (!has) {
            destroyChart('strength');
            $('#mpStrengthEmptyTxt').textContent = e.m === 'time' && e.s.length
                ? 'Hold times start counting from your next workout — the workout player times each set for you.'
                : all.length ? 'No measured sets in this period.' : 'Not done in this period. Try a longer time range.';
        } else {
            const first = pts[0], last = pts[pts.length - 1];
            const change = last[1] - first[1];
            const pct = first[1] > 0 ? Math.round(change / first[1] * 100) : 0;
            const sign = change > 0 ? '+' : change < 0 ? '−' : '';
            figs.innerHTML =
                fig('First in period', valHtml(first[1], e.m), fmtDate(first[0])) +
                fig('Latest', valHtml(last[1], e.m), fmtDate(last[0])) +
                fig('Change', pts.length > 1 ? sign + valHtml(Math.abs(change), e.m) : '—',
                    pts.length > 1 ? (change > 0 ? '+' : '') + pct + '% in this period' : 'Needs 2+ sessions',
                    pts.length > 1 ? (change > 0 ? 'up' : change < 0 ? 'down' : '') : '') +
                fig('All-time best', valHtml(e.best, e.m), e.bestDate ? fmtDate(e.bestDate, { month: 'short', day: 'numeric', year: 'numeric' }) : '', '', 'is-best');

            // Plateau = no increase across the last 3 measured sessions (same rule as isWeightPlateaued())
            const measured = e.s.filter(p => p[1] > 0);
            const recent = measured.slice(-3);
            const lastAll = measured[measured.length - 1];
            const what = { load: 'weight has', reps: 'reps have', time: 'hold time has' }[e.m];
            const tryNext = { load: 'a small jump (+2.5 kg) or one extra rep per set', reps: 'one more rep on your first set', time: '5 more seconds on your first hold' }[e.m];
            if (measured.length >= 3 && recent[2][1] <= recent[0][1]) {
                note.className = 'mp-note warn';
                note.innerHTML = '<i class="fas fa-triangle-exclamation"></i><span><b>Your ' + what + ' held steady</b> for 3 sessions at ' +
                    esc(fmtVal(recent[2][1], e.m)) + '. Next time, try ' + tryNext + '.</span>';
                note.hidden = false;
            } else if (lastAll && e.prd.has(lastAll[0])) {
                note.className = 'mp-note good';
                note.innerHTML = '<i class="fas fa-trophy"></i><span><b>New personal best</b> on ' + fmtDate(lastAll[0]) + ' — ' + esc(fmtVal(lastAll[1], e.m)) + '. Keep the momentum going.</span>';
                note.hidden = false;
            } else if (pts.length > 1 && change > 0) {
                note.className = 'mp-note good';
                note.innerHTML = '<i class="fas fa-arrow-trend-up"></i><span>Up <b>' + esc(gainText(change, e.m).slice(1)) + ' (' + pct + '%)</b> since ' + fmtDate(first[0]) + '.</span>';
                note.hidden = false;
            }
            const fmtY = v => e.m === 'load' ? fmtKg(v) + ' kg' : e.m === 'time' ? Math.round(v) + 's' : Math.round(v) + ' reps';
            withChart(() => lineChart('strength', $('#mpStrengthChart'), pts, {
                rgb: '220,53,69', fmtY, minSpan: e.m === 'load' ? 10 : e.m === 'time' ? 15 : 4,
                footer: d => e.prd.has(d) ? '★ Personal record' : ''
            }));
        }

        const rows = all.slice().reverse().slice(0, 12);
        logBox.innerHTML = rows.length ? `<h4>Sessions in this period</h4><table><thead><tr><th>Date</th><th>Sets</th><th>Best set</th></tr></thead><tbody>${rows.map(p =>
            `<tr class="${e.prd.has(p[0]) ? 'is-pr' : ''}"><td>${esc(fmtDate(p[0], { weekday: 'short', month: 'short', day: 'numeric' }))}</td><td>${esc(p[5] || plural(p[2], 'set'))}</td><td>${p[1] > 0 ? esc(fmtVal(p[1], e.m)) + (e.prd.has(p[0]) ? ' ★' : '') : '—'}</td></tr>`).join('')}</tbody></table>` +
            (all.length > rows.length ? `<p class="mp-card-sub" style="margin-top:8px;">Showing the latest 12 of ${all.length} sessions.</p>` : '') : '';
    }

    function renderExercises(w) {
        exSel = pickExercise(w);
        renderExList(w);
        renderExDetail(w);
    }
    function openExercise(i) {
        exSel = i; exPinned = true; exQuery = ''; $('#mpExSearch').value = '';
        // Widen the range when this exercise wasn't done in the current one
        if (!seriesIn(EX[i], windowFor(range)).length) { range = 'all'; saveRange(); }
        setTab('exercises');
        const row = root.querySelector('.mp-exrow[data-ex="' + i + '"]');
        if (row) row.scrollIntoView({ block: 'nearest' });
        const card = $('#mpExHead');
        if (card) {
            const y = card.getBoundingClientRect().top + window.scrollY - 90;
            if (card.getBoundingClientRect().top < 70 || card.getBoundingClientRect().top > window.innerHeight * .6) window.scrollTo({ top: y, behavior: 'smooth' });
        }
    }

    /* ═════════ Records ═════════ */
    let recFilter = 'All', recSort = 'recent';
    try { const s = localStorage.getItem('jcf-progress-recsort'); if (['recent', 'gain', 'az'].includes(s)) recSort = s; } catch (e) {}

    function sparkSvg(e) {
        const pts = e.s.filter(p => p[1] > 0).slice(-14);
        if (pts.length < 2) return '';
        const W = 200, H = 30, ys = pts.map(p => p[1]);
        const lo = Math.min(...ys), hi = Math.max(...ys), span = (hi - lo) || 1;
        const xy = pts.map((p, k) => [(k / (pts.length - 1)) * W, hi === lo ? H / 2 : H - 3 - ((p[1] - lo) / span) * (H - 6)]);
        const line = xy.map(q => q[0].toFixed(1) + ',' + q[1].toFixed(1)).join(' ');
        const lastPt = xy[xy.length - 1];
        return `<svg class="mp-rec-spark" viewBox="0 0 ${W} ${H}" preserveAspectRatio="none" aria-hidden="true">
            <polyline points="${line}" fill="none" stroke="var(--red)" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke"/>
            <circle cx="${lastPt[0].toFixed(1)}" cy="${lastPt[1].toFixed(1)}" r="3" fill="var(--red)"/></svg>`;
    }

    function renderRecords(w) {
        const recs = EX.filter(e => e.best > 0);
        const counts = {};
        recs.forEach(e => { counts[e.g] = (counts[e.g] || 0) + 1; });
        const groups = Object.keys(counts).sort((a, b) => (GROUP_ORDER.indexOf(a) + 99) % 99 - (GROUP_ORDER.indexOf(b) + 99) % 99);
        if (recFilter !== 'All' && !counts[recFilter]) recFilter = 'All';
        $('#mpRecFilter').innerHTML = [['All', recs.length]].concat(groups.map(g => [g, counts[g]])).map(([g, n]) =>
            `<button type="button" data-filter="${esc(g)}" aria-pressed="${g === recFilter}">${g === 'All' ? '' : `<i style="background:${colorOf(g)}"></i>`}${esc(g)} <small>${n}</small></button>`).join('');
        $$('.mp-seg [data-sort]').forEach(b => b.classList.toggle('active', b.dataset.sort === recSort));

        const box = $('#mpRecs');
        let list = recs.filter(e => recFilter === 'All' || e.g === recFilter);
        const rel = e => e.first && e.first[1] > 0 ? (e.best - e.first[1]) / e.first[1] : 0;
        if (recSort === 'recent') list.sort((a, b) => (a.bestDate < b.bestDate ? 1 : a.bestDate > b.bestDate ? -1 : a.n.localeCompare(b.n)));
        else if (recSort === 'gain') list.sort((a, b) => rel(b) - rel(a) || a.n.localeCompare(b.n));
        else list.sort((a, b) => a.n.localeCompare(b.n));
        if (!list.length) {
            box.innerHTML = '<div class="mp-card"><div class="mp-empty"><div class="mp-empty-ico"><i class="fas fa-trophy"></i></div><p>' +
                (EX.length ? 'Records appear once an exercise has a measured set — weight for lifts, reps for bodyweight moves, seconds for holds.' : 'Log your first workout and your personal bests start here.') + '</p></div></div>';
        } else {
            box.innerHTML = list.map(e => {
                const isNew = e.prd.has(e.bestDate) && inWin(e.bestDate, w.start, w.end);
                const gain = e.first && e.best > e.first[1] ? e.best - e.first[1] : 0;
                return `<button type="button" class="mp-rec" data-ex="${e.i}">
                    <span class="mp-rec-top"><i style="background:${colorOf(e.g)}"></i>${esc(e.g)}${isNew ? '<em>New</em>' : ''}</span>
                    <span class="mp-rec-name">${esc(e.n)}</span>
                    <span class="mp-rec-val">${valHtml(e.best, e.m)}</span>
                    <span class="mp-rec-sub">Set ${esc(fmtDate(e.bestDate, { month: 'short', day: 'numeric', year: 'numeric' }))}${gain ? ` · <b>${esc(gainText(gain, e.m))}</b> since ${esc(fmtDate(e.first[0]))}` : ''}</span>
                    ${sparkSvg(e)}
                </button>`;
            }).join('');
        }

        const daysBox = $('#mpRecDays');
        const byDay = {};
        PR.filter(p => inWin(p.d, w.start, w.end) && (recFilter === 'All' || EX[p.i].g === recFilter)).forEach(p => { (byDay[p.d] = byDay[p.d] || []).push(p); });
        const dates = Object.keys(byDay).sort().reverse().slice(0, 10);
        daysBox.innerHTML = dates.length ? dates.map(d => {
            const dt = toDate(d);
            return `<div class="mp-tl-day"><div class="mp-tl-date"><small>${dt.toLocaleDateString('en-US', { month: 'short' })}</small><b>${dt.getDate()}</b></div>
                <div class="mp-tl-list">${byDay[d].map(p => `<button type="button" data-ex="${p.i}"><span>${esc(EX[p.i].n)}</span><b>${esc(fmtVal(p.v, EX[p.i].m))}</b><small>${esc(gainText(p.v - p.prev, EX[p.i].m))}</small></button>`).join('')}</div></div>`;
        }).join('') : '<div class="mp-empty"><p>No records broken in this period.</p></div>';
    }

    /* ═════════ Body ═════════ */
    function bmiOf(w) {
        if (!D.height || !w) return null;
        const v = w / Math.pow(D.height / 100, 2);
        const cat = v < 18.5 ? 'Underweight' : v < 25 ? 'Normal' : v < 30 ? 'Overweight' : 'Obese';
        return { v: Math.round(v * 10) / 10, cat };
    }

    function renderBodyWeight(w) {
        const figEl = $('#mpBwFig');
        const latest = D.bw.length ? D.bw[D.bw.length - 1] : null;
        const pts = D.bw.filter(p => inWin(p[0], w.start, w.end));
        const hints = {
            weight_loss: 'Your goal is weight loss — a steady downward trend is progress.',
            muscle_gain: 'Your goal is muscle gain — a slow, steady rise is what you want.',
        };
        const shown = latest ? latest[1] : D.profileWeight;
        const bmi = bmiOf(shown);
        const bmiHtml = bmi ? `<span class="mp-bmi"><small>BMI</small><b>${bmi.v} · ${bmi.cat}</b></span>` : '';

        $('#mpBwLegend').hidden = !pts.length;
        if (!latest) {
            figEl.innerHTML = (D.profileWeight ? '<span class="mp-bw-val">' + fmtKg(D.profileWeight) + '<small>kg</small></span><span class="mp-bw-meta">From your profile</span>' : '') + bmiHtml;
            $('#mpBwEmptyTxt').innerHTML = 'No weigh-ins yet. Use <b>Log weight</b> to add today’s — your trainer’s weigh-ins show up here too.';
            $('#mpBwEmpty').hidden = false;
            $('#mpBwWrap').hidden = true;
            destroyChart('bw');
            return;
        }

        let chip = '';
        if (pts.length > 1) {
            const ch = Math.round((pts[pts.length - 1][1] - pts[0][1]) * 10) / 10;
            const dir = ch > 0 ? 'up' : ch < 0 ? 'down' : 'flat';
            const good = D.goal === 'weight_loss' ? ch < 0 : D.goal === 'muscle_gain' ? ch > 0 : null;
            const cls = ch === 0 || good === null ? 'flat' : good ? 'up' : 'down';
            chip = '<span class="mp-delta ' + cls + '"><i class="fas fa-' + (dir === 'up' ? 'arrow-up' : dir === 'down' ? 'arrow-down' : 'minus') + '"></i>' +
                   (ch === 0 ? 'Stable' : (ch > 0 ? '+' : '−') + fmtKg(Math.abs(ch)) + ' kg') + '</span>' +
                   '<span class="mp-bw-meta">' + (w.n ? 'in ' + periodName(w) : 'since ' + fmtDate(pts[0][0], { month: 'short', year: 'numeric' })) + '</span>';
        }
        const ago = daysAgo(latest[0]);
        figEl.innerHTML =
            '<span class="mp-bw-val">' + fmtKg(latest[1]) + '<small>kg</small></span>' + chip + bmiHtml +
            '<span class="mp-bw-hint">Last weigh-in ' + fmtDate(latest[0], { month: 'short', day: 'numeric', year: 'numeric' }) +
            (ago > 1 ? ' · ' + ago + ' days ago' : ago === 1 ? ' · yesterday' : ' · today') + (latest[2] ? ' · by you' : ' · by your trainer') +
            (hints[D.goal] ? '. ' + hints[D.goal] : '') + '</span>';

        const has = pts.length > 0;
        $('#mpBwWrap').hidden = !has;
        $('#mpBwEmpty').hidden = has;
        if (!has) {
            $('#mpBwEmptyTxt').innerHTML = 'No weigh-ins in this period. Try a longer time range.';
            destroyChart('bw');
            return;
        }
        const self = {};
        pts.forEach(p => { self[p[0]] = p[2]; });
        withChart(() => lineChart('bw', $('#mpBwChart'), pts.map(p => [p[0], p[1]]), {
            rgb: '220,53,69', fmtY: v => fmtKg(v) + ' kg', minSpan: 2,
            hollow: d => !self[d],
            footer: d => self[d] ? 'Logged by you' : 'Trainer weigh-in'
        }));
    }

    const REGIONS = {
        Chest: ['chest'], Back: ['lats', 'traps', 'lowerback'], Shoulders: ['delts'],
        Biceps: ['biceps', 'forearms'], Triceps: ['triceps'], Core: ['abs', 'obliques'],
        Legs: ['quads', 'hamstrings', 'glutes', 'calves'],
        'Full Body': ['chest', 'lats', 'delts', 'quads', 'glutes', 'hamstrings', 'abs'], Cardio: ['quads', 'hamstrings', 'calves']
    };
    function renderMuscles(w) {
        const totals = {};
        MAIN_GROUPS.forEach(g => { totals[g] = 0; });
        D.muscle.forEach(([d, cat, s]) => { if (inWin(d, w.start, w.end)) totals[cat] = (totals[cat] || 0) + s; });
        const sum = Object.values(totals).reduce((a, b) => a + b, 0);

        // Body map: shade each region by its share of the sets
        const score = {};
        Object.entries(totals).forEach(([g, s]) => (REGIONS[g] || []).forEach(m => {
            score[m] = (score[m] || 0) + s * (g === 'Full Body' || g === 'Cardio' ? 0.5 : 1);
        }));
        const max = Math.max(1, ...Object.values(score));
        $$('.mp-map [data-m]').forEach(r => {
            const s = score[r.dataset.m];
            r.setAttribute('class', s ? 'lv' + Math.min(4, Math.max(1, Math.ceil(s / max * 4))) : '');
        });

        const box = $('#mpFocus'), note = $('#mpFocusNote');
        $('#mpFocusEmpty').hidden = sum > 0;
        box.hidden = sum === 0;
        note.hidden = true;
        if (!sum) return;

        const top = Math.max(...Object.values(totals));
        const rows = Object.keys(totals)
            .filter(k => totals[k] > 0 || MAIN_GROUPS.includes(k))
            .sort((a, b) => totals[b] - totals[a] || MAIN_GROUPS.indexOf(a) - MAIN_GROUPS.indexOf(b));
        box.innerHTML = rows.map(k => {
            const v = totals[k];
            return '<div class="mp-fr' + (v ? '' : ' zero') + '"><span class="mp-fr-name"><i style="background:' + colorOf(k) + '"></i>' + esc(k) + '</span>' +
                   '<span class="mp-fr-track"><span class="mp-fr-fill" style="width:' + (v ? Math.max(2, v / top * 100) : 0) + '%"></span></span>' +
                   '<span class="mp-fr-val">' + (v ? '<b>' + Math.round(v / sum * 100) + '%</b> · ' + fmtNum(v) : '—') + '</span></div>';
        }).join('');

        const missing = MAIN_GROUPS.filter(g => !totals[g]);
        const lead = rows[0];
        if (missing.length) {
            note.className = 'mp-note info';
            note.innerHTML = '<i class="fas fa-circle-info"></i><span><b>Not trained in this period:</b> ' + missing.join(', ') +
                             '. A split that covers them keeps you balanced — change it with Adjust plan on My Workout.</span>';
        } else if (totals[lead] / sum > 0.4) {
            note.className = 'mp-note info';
            note.innerHTML = '<i class="fas fa-circle-info"></i><span>' + esc(lead) + ' takes ' + Math.round(totals[lead] / sum * 100) +
                             '% of your sets — every major group is covered, but the work leans one way.</span>';
        } else {
            note.className = 'mp-note good';
            note.innerHTML = '<i class="fas fa-circle-check"></i><span>Well balanced — every major muscle group was trained in this period.</span>';
        }
        note.hidden = false;
    }

    // Log weight
    const bwForm = $('#mpBwForm'), bwErr = $('#mpBwErr');
    function toggleBwForm(open) {
        bwForm.hidden = !open;
        bwErr.hidden = true;
        $('#mpBwOpen').hidden = open;
        if (open) { const inp = bwForm.querySelector('[data-part="num"]'); if (inp) inp.focus(); }
    }
    $('#mpBwOpen').addEventListener('click', () => toggleBwForm(true));
    $('#mpBwCancel').addEventListener('click', () => toggleBwForm(false));
    bwForm.addEventListener('submit', ev => {
        ev.preventDefault();
        const errs = window.jcBodyUnits ? window.jcBodyUnits.errors(bwForm) : [];
        const v = parseFloat($('#mpBwValue').value);
        if (errs.length || !(v > 0)) { bwErr.textContent = errs[0] || 'Enter your weight first.'; bwErr.hidden = false; return; }
        const btn = $('#mpBwSave');
        btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving…';
        fetch('workout_api.php?action=log_body_weight', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ weight: v })
        })
            .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected server response.' })))
            .then(d => {
                if (!d || !d.success) throw new Error((d && d.message) || 'Could not save your weight.');
                const day = d.date || D.today;
                D.bw = D.bw.filter(p => p[0] !== day).concat([[day, +d.weight, 1]]).sort((a, b) => (a[0] < b[0] ? -1 : 1));
                D.profileWeight = +d.weight;
                if (!D.firstDate || day < D.firstDate) D.firstDate = day;
                toggleBwForm(false);
                renderBodyWeight(windowFor(range));
                if (window.Swal) Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'Weight saved — ' + fmtKg(d.weight) + ' kg', timer: 2400, showConfirmButton: false, timerProgressBar: true, background: 'var(--surface)', color: 'var(--text)' });
            })
            .catch(err => { bwErr.textContent = err.message && err.message !== 'Failed to fetch' ? err.message : 'No connection — please try again.'; bwErr.hidden = false; })
            .finally(() => { btn.disabled = false; btn.innerHTML = '<i class="fas fa-check"></i> Save'; });
    });

    /* ── charts (Chart.js) ── */
    const charts = {};
    function destroyChart(key) { if (charts[key]) { charts[key].destroy(); charts[key] = null; } }

    function withChart(cb) {
        if (window.Chart) { cb(); return; }
        let s = document.querySelector('script[data-mp-chartjs]');
        if (!s) {
            s = document.createElement('script');
            s.src = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js';
            s.setAttribute('data-mp-chartjs', '1');
            document.head.appendChild(s);
        }
        s.addEventListener('load', () => { if (root.isConnected) cb(); }, { once: true });
    }

    function themeColors() {
        const cs = getComputedStyle(root);
        const v = (n, f) => cs.getPropertyValue(n).trim() || f;
        return {
            dark: document.documentElement.getAttribute('data-theme') === 'dark',
            surface: v('--surface', '#ffffff'), border: v('--border', '#e9ecef'),
            text: v('--text', '#212529'), muted: v('--text-muted', '#6c757d'),
        };
    }

    function dayTicks(min, max) {
        const span = (max - min) / MS_DAY;
        const step = [1, 2, 3, 7, 14, 30, 61, 91, 182, 365].find(s => span / s <= 6) || 730;
        const out = [];
        const d = new Date(min); d.setHours(0, 0, 0, 0);
        if (d.getTime() < min) d.setDate(d.getDate() + 1);
        while (d.getTime() <= max) { out.push({ value: d.getTime() }); d.setDate(d.getDate() + step); }
        return { ticks: out, long: span > 300 };
    }

    const crosshair = {
        id: 'mpCrosshair',
        beforeDatasetsDraw(chart) {
            const act = chart.tooltip && chart.tooltip.getActiveElements();
            if (!act || !act.length) return;
            const x = act[0].element.x, a = chart.chartArea, c = chart.ctx;
            c.save(); c.strokeStyle = 'rgba(128,128,128,.35)'; c.lineWidth = 1;
            c.beginPath(); c.moveTo(x, a.top); c.lineTo(x, a.bottom); c.stroke(); c.restore();
        }
    };

    // o: { rgb, fmtY, minSpan, footer(date) → text, hollow(date) → true for an outlined point }
    function lineChart(key, canvas, pts, o) {
        destroyChart(key);
        if (!canvas || !pts.length || !root.isConnected) return;
        const P = themeColors();
        const rgb = o.rgb, color = 'rgb(' + rgb + ')';
        const xs = pts.map(p => toDate(p[0]).getTime());
        const pad = Math.max(MS_DAY * 2, (xs[xs.length - 1] - xs[0]) * 0.04);
        const min = xs[0] - pad, max = xs[xs.length - 1] + pad;
        const tk = dayTicks(min, max);
        // Keep a sensible y span so near-flat series don't get 0.05 kg ticks
        const ys = pts.map(p => p[1]);
        const yLo = Math.min(...ys), yHi = Math.max(...ys), yMid = (yLo + yHi) / 2;
        const ySpan = Math.max(o.minSpan || 0, yHi - yLo);
        const font = { size: 11, family: 'Inter, system-ui, sans-serif' };
        const hollow = pts.map(p => !!(o.hollow && o.hollow(p[0])));

        charts[key] = new Chart(canvas, {
            type: 'line',
            data: {
                datasets: [{
                    data: pts.map((p, i) => ({ x: xs[i], y: p[1], d: p[0] })),
                    borderColor: color, borderWidth: 2, cubicInterpolationMode: 'monotone', fill: true,
                    borderJoinStyle: 'round', borderCapStyle: 'round',
                    backgroundColor: ctx => {
                        const a = ctx.chart.chartArea;
                        if (!a) return 'rgba(' + rgb + ',.1)';
                        const g = ctx.chart.ctx.createLinearGradient(0, a.top, 0, a.bottom);
                        g.addColorStop(0, 'rgba(' + rgb + ',' + (P.dark ? .22 : .14) + ')');
                        g.addColorStop(1, 'rgba(' + rgb + ',0)');
                        return g;
                    },
                    pointRadius: pts.length > 45 ? 0 : 4, pointHoverRadius: 6, pointHitRadius: 14,
                    pointBackgroundColor: hollow.map(h => h ? P.surface : color),
                    pointBorderColor: hollow.map(h => h ? color : P.surface), pointBorderWidth: 2,
                    pointHoverBorderColor: P.surface, pointHoverBorderWidth: 2,
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                animation: { duration: 450 },
                interaction: { mode: 'nearest', axis: 'x', intersect: false },
                layout: { padding: { top: 6, right: 6 } },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: P.surface, borderColor: P.border, borderWidth: 1,
                        titleColor: P.muted, bodyColor: P.text, footerColor: '#d97706',
                        titleFont: { ...font, weight: '600' }, bodyFont: { size: 14, weight: '700', family: font.family },
                        footerFont: { ...font, weight: '700' },
                        padding: 10, cornerRadius: 10, displayColors: false, caretSize: 0,
                        callbacks: {
                            title: items => fmtDate(items[0].raw.d, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' }),
                            label: item => o.fmtY(item.parsed.y),
                            footer: items => (o.footer ? o.footer(items[0].raw.d) : ''),
                        }
                    }
                },
                scales: {
                    x: {
                        type: 'linear', min, max,
                        afterBuildTicks: s => { s.ticks = tk.ticks; },
                        grid: { display: false }, border: { color: P.border },
                        ticks: {
                            color: P.muted, font, maxRotation: 0, autoSkip: true, autoSkipPadding: 12,
                            callback: v => new Date(v).toLocaleDateString('en-US', tk.long ? { month: 'short', year: '2-digit' } : { month: 'short', day: 'numeric' })
                        }
                    },
                    y: {
                        grace: '12%',
                        suggestedMin: yMid - ySpan / 2, suggestedMax: yMid + ySpan / 2,
                        grid: { color: P.border }, border: { display: false },
                        ticks: { color: P.muted, font, maxTicksLimit: 5, padding: 8, callback: v => o.fmtY(v) }
                    }
                }
            },
            plugins: [crosshair]
        });
    }

    /* ── heatmap tooltip ── */
    const hmBox = $('#mpHm'), hmTip = $('#mpHmTip');
    if (hmBox && hmTip) {
        hmBox.addEventListener('mouseover', e => {
            const c = e.target.closest('[data-tip]');
            if (!c) return;
            hmTip.textContent = c.dataset.tip;
            hmTip.hidden = false;
            const br = hmBox.getBoundingClientRect(), cr = c.getBoundingClientRect();
            const half = hmTip.offsetWidth / 2;
            let x = cr.left - br.left + cr.width / 2;
            x = Math.min(Math.max(x, half + 4), br.width - half - 4);
            hmTip.style.left = x + 'px';
            hmTip.style.top = (cr.top - br.top) + 'px';
        });
        hmBox.addEventListener('mouseleave', () => { hmTip.hidden = true; });
    }

    /* ── tabs + range ── */
    function saveRange() { try { localStorage.setItem(RANGE_KEY, range); } catch (e) {} }
    function renderTab(w) {
        if (tab === 'overview') { renderKpis(w); renderRecent(w); renderLatest(w); }
        else if (tab === 'exercises') renderExercises(w);
        else if (tab === 'records') renderRecords(w);
        else { renderBodyWeight(w); renderMuscles(w); }
    }
    function render() {
        const w = windowFor(range);
        $$('.mp-range button').forEach(b => {
            const on = b.dataset.range === range;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        $$('.mp-tabs [data-tab]').forEach(b => {
            const on = b.dataset.tab === tab;
            b.setAttribute('aria-selected', on ? 'true' : 'false');
            b.tabIndex = on ? 0 : -1;
        });
        $$('.mp-pane').forEach(p => { p.hidden = p.dataset.pane !== tab; });
        const sameYear = w.start.slice(0, 4) === w.end.slice(0, 4);
        $('#mpRangeLabel').textContent = w.n
            ? fmtDate(w.start, sameYear ? undefined : { month: 'short', day: 'numeric', year: 'numeric' }) + ' – ' + fmtDate(w.end, { month: 'short', day: 'numeric', year: 'numeric' }) +
              (tab === 'overview' ? ' · compared with the previous ' + periodName(w) : '')
            : 'Everything you have logged' + (D.firstDate ? ' since ' + fmtDate(D.firstDate, { month: 'long', year: 'numeric' }) : '');
        // Charts in a hidden pane would draw at zero size — they're rebuilt when it opens
        if (tab !== 'exercises') destroyChart('strength');
        if (tab !== 'body') destroyChart('bw');
        renderTab(w);
    }
    function setTab(t) {
        if (!TABS.includes(t)) return;
        tab = t;
        try { localStorage.setItem(TAB_KEY, tab); } catch (e) {}
        render();
    }

    root.querySelectorAll('.mp-range button').forEach(b => {
        b.addEventListener('click', () => {
            if (b.dataset.range === range) return;
            range = b.dataset.range; woShown = 8; saveRange(); render();
        });
    });
    const tabsEl = $('.mp-tabs');
    tabsEl.addEventListener('click', e => { const b = e.target.closest('[data-tab]'); if (b) setTab(b.dataset.tab); });
    tabsEl.addEventListener('keydown', e => {
        const i = TABS.indexOf(tab);
        const j = { ArrowRight: (i + 1) % TABS.length, ArrowLeft: (i + TABS.length - 1) % TABS.length, Home: 0, End: TABS.length - 1 }[e.key];
        if (j === undefined) return;
        e.preventDefault();
        setTab(TABS[j]);
        const b = tabsEl.querySelector('[data-tab="' + TABS[j] + '"]');
        if (b) b.focus();
    });

    // One delegated handler for exercise links, filters, sorts and "show more"
    root.addEventListener('click', e => {
        const ex = e.target.closest('[data-ex]');
        if (ex && root.contains(ex)) {
            const i = +ex.dataset.ex;
            if (ex.classList.contains('mp-exrow')) { exSel = i; exPinned = true; const w = windowFor(range); renderExList(w); renderExDetail(w); return; }
            openExercise(i);
            return;
        }
        const goTab = e.target.closest('[data-go-tab]');
        if (goTab) { setTab(goTab.dataset.goTab); return; }
        const more = e.target.closest('[data-more]');
        if (more) { woShown += 8; renderRecent(windowFor(range)); return; }
        const f = e.target.closest('[data-filter]');
        if (f) { recFilter = f.dataset.filter; renderRecords(windowFor(range)); return; }
        const s = e.target.closest('[data-sort]');
        if (s) {
            recSort = s.dataset.sort;
            try { localStorage.setItem('jcf-progress-recsort', recSort); } catch (err) {}
            renderRecords(windowFor(range));
        }
    });
    $('#mpExSearch').addEventListener('input', e => { exQuery = e.target.value; renderExList(windowFor(range)); });

    // Re-draw charts with the new palette when the dashboard theme toggles
    const themeObs = new MutationObserver(() => {
        if (!root.isConnected) { themeObs.disconnect(); Object.keys(charts).forEach(destroyChart); return; }
        render();
    });
    themeObs.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });

    render();
})();
</script>
