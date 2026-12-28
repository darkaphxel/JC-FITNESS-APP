<?php
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

header('Content-Type: application/json');

if (!$session->isLoggedIn() || $session->getUserRole() !== 'trainer') {
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit();
}

if (!isset($_GET['schedule_id'])) {
    echo json_encode(['success' => false, 'message' => 'Missing schedule ID']);
    exit();
}

$schedule_id = (int)$_GET['schedule_id'];
$db = Database::getInstance();

$trainer = $db->query("SELECT trainer_id FROM trainers WHERE user_id = :uid")
    ->bind(':uid', $_SESSION['user_id'])->single();
if (!$trainer) {
    echo json_encode(['success' => false, 'message' => 'Trainer profile not found']);
    exit();
}

// Get workout schedule details — scoped to a member assigned to this
// trainer, so a schedule_id can't be used to read another trainer's
// member's workout plan.
$workout = $db->query("
    SELECT ws.*,
           wp.program_name, wp.difficulty_level,
           wd.day_name, wd.focus_area, wd.duration_minutes,
           m.member_id, CONCAT(u.first_name, ' ', u.last_name) as member_name
    FROM workout_schedule ws
    JOIN workout_days wd ON ws.workout_day_id = wd.day_id
    JOIN workout_programs wp ON ws.program_id = wp.program_id
    JOIN members m ON ws.member_id = m.member_id
    JOIN users u ON m.user_id = u.user_id
    WHERE ws.schedule_id = :sid AND m.primary_trainer_id = :tid
")->bind(':sid', $schedule_id)->bind(':tid', $trainer['trainer_id'])->single();

if (!$workout) {
    echo json_encode(['success' => false, 'message' => 'Workout not found']);
    exit();
}

// Get exercises for this workout day
$exercises = $db->query("
    SELECT we.*, e.exercise_name, e.instructions, e.movement_type
    FROM workout_exercises we
    JOIN exercises e ON we.exercise_id = e.exercise_id
    WHERE we.day_id = :did
    ORDER BY we.order_number
")->bind(':did', $workout['workout_day_id'])->resultSet();

echo json_encode([
    'success' => true,
    'member_id' => $workout['member_id'],
    'member_name' => $workout['member_name'],
    'program_id' => $workout['program_id'],
    'day_id' => $workout['workout_day_id'],
    'session_id' => $workout['session_id'],
    'program_name' => $workout['program_name'],
    'focus_area' => $workout['focus_area'],
    'duration_minutes' => $workout['duration_minutes'],
    'difficulty_level' => $workout['difficulty_level'],
    'scheduled_date' => $workout['scheduled_date'],
    'status' => $workout['status'],
    'exercises' => $exercises
]);