<?php
// ============================================
// TRAINER — one session for the session drawer (training.js TR.session)
// The original fields stay (member_name, session_date, start/end, status,
// notes, can_change, alert) and the drawer adds: who (photo, code, health
// note, goal), the state + its ONE next step (trainer/training_helpers.php),
// the planned workout or what was logged, and which quick actions apply.
// Own sessions only (sessions.trainer_id).
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once __DIR__ . '/training_helpers.php';

header('Content-Type: application/json');

if (!$session->isLoggedIn() || $session->getUserRole() !== 'trainer') {
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit();
}
$session_id = (int)($_GET['session_id'] ?? 0);
if (!$session_id) {
    echo json_encode(['success' => false, 'message' => 'Missing session ID']);
    exit();
}

$db = Database::getInstance();
$trainer = trTrainer($db, (int)$_SESSION['user_id']);
if (!$trainer) {
    echo json_encode(['success' => false, 'message' => 'Trainer profile not found']);
    exit();
}

$s = trSessionRow($db, (int)$trainer['trainer_id'], $session_id);
if (!$s) {
    echo json_encode(['success' => false, 'message' => 'Session not found']);
    exit();
}

$today = date('Y-m-d');
$state = trSessionState($s, $today);
$open  = in_array($s['status'], ['Scheduled', 'Confirmed'], true);
$start_raw = substr((string)$s['start_time'], 0, 5);
$end_raw   = substr((string)$s['end_time'], 0, 5);
$not_over  = strtotime($s['session_date'] . ' ' . $end_raw) > time();

// Can it still be moved/cancelled, and does it need a new time? (includes/session_alerts.php)
require_once '../includes/session_alerts.php';
$alert = ($open && $not_over) ? (jcSessionAlerts($db, ['session_ids' => [$session_id]])[0] ?? null) : null;

$level = trLevel($s['fitness_level'] ?? '');
$plan = null;
if (trHasPlan($s)) {
    $items = [];
    foreach (trPlanItems($db, (int)$s['plan_day_id']) as $r) {
        $mode = wk_track_mode($r);
        $group = wk_muscle_group($r['category_name'] ?? null, $r['exercise_name']);
        $tgt = trTargetText($r, $level);
        $items[] = ['name' => trDec($r['exercise_name']), 'group' => $group, 'color' => wk_group_color($group),
                    'text' => max(1, (int)$r['sets']) . ' × ' . $tgt . ($mode === 'time' ? 's' : '')
                            . ($mode === 'load' && trim((string)$r['weight_recommended']) !== '' ? ' @ ' . trim((string)$r['weight_recommended']) . ' kg' : '')];
    }
    $plan = ['name' => trDec($s['plan_focus'] ?: $s['plan_name']) ?: 'Workout', 'items' => $items];
}
$log = null;
if ($state === 'done') {
    $l = trSessionLog($db, $s);
    if ($l) $log = ['items' => array_map(fn($x) => ['name' => $x['name'], 'label' => $x['label'], 'color' => $x['color'], 'feel' => $x['feel']], $l['items'])];
}

$health = trDec($s['health_conditions'] ?? '');
if (in_array(strtolower($health), ['none', 'n/a', 'na', 'no'], true)) $health = '';
$badge = trStateBadge($state, $s);
$next = trNextAction($s, $state);

echo json_encode([
    'success'      => true,
    'session_id'   => (int)$s['session_id'],
    'member_id'    => (int)$s['member_id'],
    'member_name'  => trName($s),
    'first_name'   => trFirst($s),
    'member_code'  => (string)$s['member_code'],
    'photo'        => trPhoto($s['profile_photo'] ?? ''),
    'initials'     => trInitials($s),
    'health'       => $health,
    'goal'         => trim(trGoalLabel($s['fitness_goal'] ?? '') . ' · ' . ucfirst($level), ' ·'),
    'session_date' => (string)$s['session_date'],
    'day_label'    => trDayLabel((string)$s['session_date'], $today) === 'Today' ? 'Today' : date('D, M j', strtotime($s['session_date'])),
    'time_label'   => trTimeRange($s['start_time'], $s['end_time']),
    'start_time'   => date('h:i A', strtotime($s['start_time'])),
    'end_time'     => date('h:i A', strtotime($s['end_time'])),
    'start_raw'    => $start_raw,
    'end_raw'      => $end_raw,
    'session_type' => (string)$s['session_type'],
    'status'       => (string)$s['status'],
    'state'        => $state,
    'badge'        => $badge,
    'next'         => $next['url'] ? $next : null,
    'notes'        => trDec($s['notes'] ?? ''),
    'plan'         => $plan,
    'log'          => $log,
    'can_change'   => $open && $not_over,
    'can_move'     => $open && $s['session_date'] >= $today,
    'can_cancel'   => $open && $s['session_date'] >= $today,
    'can_noshow'   => $open && $s['session_date'] <= $today,
    'alert'        => $alert ? jcSessionAlertWhy($alert, 'trainer') : null,
], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
