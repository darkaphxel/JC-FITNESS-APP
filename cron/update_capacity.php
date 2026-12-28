<?php
// ============================================
// CRON JOB: Update Trainer Capacity
// Run daily to recalculate trainer hours
// ============================================

// __DIR__, not '../': a scheduler (Task Scheduler, Hostinger cron) doesn't
// start the script inside cron/, so CWD-relative paths fail to load.
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/TrainerAssignment.php';

$db = Database::getInstance();
$assigner = new TrainerAssignment();

// Get all active trainers
$trainers = $db->query("SELECT trainer_id FROM trainers WHERE is_active = 1")->resultSet();

// Trainers book sessions weeks ahead, so a current-week-only recompute
// would leave near-term weeks drifting whenever capacity was missed
// inline. Recompute this week and the next three.
$this_monday = date('Y-m-d', strtotime('monday this week'));
foreach ($trainers as $t) {
    for ($w = 0; $w < 4; $w++) {
        $week_start = date('Y-m-d', strtotime("{$this_monday} +{$w} week"));
        $assigner->updateTrainerCapacity($t['trainer_id'], $week_start);
    }
}

// Check for inactive trainers
$assigner->checkInactiveTrainers();

echo "Capacity update completed at " . date('Y-m-d H:i:s');