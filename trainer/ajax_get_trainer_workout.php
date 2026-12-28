<?php
// ============================================
// TRAINER - AJAX: Get Workout Details for Member
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

header('Content-Type: application/json');

if (!$session->isLoggedIn() || $session->getUserRole() !== 'trainer') {
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit();
}

if (!isset($_GET['day_id']) || !isset($_GET['program_id'])) {
    echo json_encode(['success' => false, 'message' => 'Missing required parameters']);
    exit();
}

$day_id = (int)$_GET['day_id'];
$program_id = (int)$_GET['program_id'];
$db = Database::getInstance();

$trainer = $db->query("SELECT trainer_id FROM trainers WHERE user_id = :uid")
    ->bind(':uid', $_SESSION['user_id'])->single();
if (!$trainer) {
    echo json_encode(['success' => false, 'message' => 'Trainer profile not found']);
    exit();
}

// Get workout day details — scoped to a member assigned to this trainer, so
// a day_id/program_id pair can't be used to read another trainer's member's
// workout plan.
$workout_day = $db->query("
    SELECT wd.*, wp.program_name, wp.difficulty_level
    FROM workout_days wd
    JOIN workout_programs wp ON wd.program_id = wp.program_id
    JOIN members m ON wp.member_id = m.member_id
    WHERE wd.day_id = :day_id AND wp.program_id = :program_id AND m.primary_trainer_id = :tid
")->bind(':day_id', $day_id)->bind(':program_id', $program_id)->bind(':tid', $trainer['trainer_id'])->single();

if (!$workout_day) {
    echo json_encode(['success' => false, 'message' => 'Workout day not found']);
    exit();
}

// Get exercises for this workout day
$exercises = $db->query("
    SELECT we.*, e.exercise_name, e.instructions, e.tips,
           ec.category_name, eq.equipment_name
    FROM workout_exercises we
    JOIN exercises e ON we.exercise_id = e.exercise_id
    LEFT JOIN exercise_categories ec ON e.category_id = ec.category_id
    LEFT JOIN equipment_types eq ON e.equipment_id = eq.equipment_id
    WHERE we.day_id = :day_id
    ORDER BY we.order_number
")->bind(':day_id', $day_id)->resultSet();

echo json_encode([
    'success' => true,
    'workout' => [
        'day_name' => $workout_day['day_name'],
        'focus_area' => $workout_day['focus_area'],
        'duration_minutes' => $workout_day['duration_minutes'],
        'program_name' => $workout_day['program_name'],
        'difficulty_level' => $workout_day['difficulty_level'],
        'exercises' => $exercises
    ]
]);