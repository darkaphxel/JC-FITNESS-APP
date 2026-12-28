<?php
// ============================================
// MEMBER - AJAX: Get Trainer Workout Details
// Place in: /JC/member/ajax_get_trainer_workout.php
// ============================================

// FIX: ob_start() MUST be the very first thing — before any require_once.
// session.php and auth.php can emit output or trigger fatal errors, and
// without buffering those would corrupt the JSON response or cause a 500.
ob_start();

// FIX: Set a global exception/error handler so any fatal during bootstrap
// returns clean JSON instead of a 500 HTML page.
set_exception_handler(function($e) {
    ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
    exit();
});
set_error_handler(function($errno, $errstr) {
    // Only escalate fatal-level errors
    if ($errno === E_ERROR || $errno === E_USER_ERROR) {
        ob_end_clean();
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Server error: ' . $errstr]);
        exit();
    }
    return false; // let PHP handle non-fatal warnings normally
});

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

// Now safe to discard any buffered bootstrap output and set JSON header
ob_end_clean();
header('Content-Type: application/json');

// Only members can call this endpoint
if (!$session || !$session->isLoggedIn() || $session->getUserRole() !== 'member') {
    http_response_code(401); // session_guard.php sends the tab to login on 401
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit();
}
require_once __DIR__ . '/membership_gate.php';
jcGate('json');

$session_obj = Session::getInstance();
$user_id     = $session_obj->getUserId();
$db          = Database::getInstance();

$day_id     = isset($_GET['day_id'])     ? (int)$_GET['day_id']     : 0;
$program_id = isset($_GET['program_id']) ? (int)$_GET['program_id'] : 0;

if (!$day_id || !$program_id) {
    echo json_encode(['success' => false, 'message' => 'Missing parameters.']);
    exit();
}

// Resolve the member_id for this logged-in user
$member = $db->query(
    "SELECT member_id FROM members WHERE user_id = :uid"
)->bind(':uid', $user_id)->single();

if (!$member) {
    echo json_encode(['success' => false, 'message' => 'Member record not found.']);
    exit();
}
$member_id = $member['member_id'];

// Security: verify this program+day is actually assigned to this member
// Simpler security check - verify this workout day belongs to an ACTIVE program assigned to this member
$allowed = $db->query("
    SELECT wp.program_id
    FROM workout_programs wp
    WHERE wp.program_id = :pid
      AND wp.member_id = :mid
      AND wp.is_active = 1
    LIMIT 1
")->bind(':pid', $program_id)
  ->bind(':mid', $member_id)
  ->single();

if (!$allowed) {
    echo json_encode(['success' => false, 'message' => 'Workout not found or not assigned to you.']);
    exit();
}

// Then also verify the day belongs to this program
$day_check = $db->query("
    SELECT day_id FROM workout_days 
    WHERE day_id = :did AND program_id = :pid
")->bind(':did', $day_id)
  ->bind(':pid', $program_id)
  ->single();

if (!$day_check) {
    echo json_encode(['success' => false, 'message' => 'Workout day not found for this program.']);
    exit();
}

// Fetch workout day info + program meta
$day = $db->query("
    SELECT wd.day_id, wd.day_name, wd.focus_area, wd.duration_minutes,
           wp.program_id, wp.program_name, wp.difficulty_level,
           wp.program_type, wp.notes AS program_notes,
           CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name
    FROM workout_days wd
    JOIN workout_programs wp ON wd.program_id = wp.program_id
    LEFT JOIN trainers t  ON wp.trainer_id = t.trainer_id
    LEFT JOIN users   tu  ON t.user_id     = tu.user_id
    WHERE wd.day_id     = :did
      AND wd.program_id = :pid
")->bind(':did', $day_id)
  ->bind(':pid', $program_id)
  ->single();

if (!$day) {
    echo json_encode(['success' => false, 'message' => 'Workout day not found.']);
    exit();
}

// Fetch exercises for this day
$exercises = $db->query("
    SELECT we.workout_exercise_id, we.sets, we.reps, we.rest_seconds,
           we.weight_recommended, we.order_number,
           e.exercise_id, e.exercise_name,
           e.difficulty, e.instructions,
           ec.category_name
    FROM workout_exercises we
    JOIN exercises e         ON we.exercise_id   = e.exercise_id
    LEFT JOIN exercise_categories ec ON e.category_id = ec.category_id
    WHERE we.day_id = :did
    ORDER BY we.order_number ASC
")->bind(':did', $day_id)->resultSet();

error_log("=== AJAX DEBUG START ===");
error_log("AJAX: day_id=$day_id, program_id=$program_id");
error_log("AJAX: member_id=$member_id");
error_log("AJAX: workout day found = " . ($day ? 'yes' : 'no'));
if($day) {
    error_log("AJAX: day_name = " . ($day['day_name'] ?? 'null'));
    error_log("AJAX: program_id from query = " . ($day['program_id'] ?? 'null'));
}
error_log("AJAX: exercises count = " . count($exercises));
if(count($exercises) > 0) {
    error_log("AJAX: first exercise name = " . ($exercises[0]['exercise_name'] ?? 'null'));
}
error_log("=== AJAX DEBUG END ===");

echo json_encode([
    'success' => true,
    'workout' => [
        'day_id'           => $day['day_id'],
        'program_id'       => $day['program_id'],
        'day_name'         => $day['day_name'],
        'focus_area'       => $day['focus_area'],
        'duration_minutes' => $day['duration_minutes'] ?? 60,
        'program_name'     => $day['program_name'],
        'difficulty_level' => $day['difficulty_level'],
        'program_type'     => $day['program_type'],
        'program_notes'    => $day['program_notes'],
        'trainer_name'     => $day['trainer_name'],
        'exercises'        => $exercises,
    ]
]);
exit();