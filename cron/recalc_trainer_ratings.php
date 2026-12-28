<?php
// ============================================================
// JC Fitness — Trainer Ratings Recalc Runner (RS-4)
// Place in: E:\xampp\htdocs\JC\cron\recalc_trainer_ratings.php
//
// Recomputes the trainer_ratings cache for every active trainer.
// Individual trainers are also recalculated incrementally the moment
// a new rating is submitted (hook in member/trainer_session_rating.php),
// so this full sweep mainly refreshes time-decaying metrics
// (leave_days_30d, retention, load) — nightly is plenty.
//
// Two ways to run:
//   1. CLI / Task Scheduler:
//      E:\xampp\php\php.exe E:\xampp\htdocs\JC\cron\recalc_trainer_ratings.php
//   2. Browser, logged in as project_manager:
//      http://localhost/JC/cron/recalc_trainer_ratings.php
// ============================================================

$is_cli = (php_sapi_name() === 'cli');

if ($is_cli) {
    require_once __DIR__ . '/../includes/config.php';
    if (!class_exists('Database')) {
        foreach (['database.php', 'db.php', 'Database.php'] as $dbFile) {
            $p = __DIR__ . '/../includes/' . $dbFile;
            if (is_file($p)) { require_once $p; break; }
        }
    }
    require_once __DIR__ . '/../includes/functions.php';
    if (!class_exists('Database')) {
        fwrite(STDERR, "[recalc_trainer_ratings] FATAL: Database class not found — check includes.\n");
        exit(1);
    }
} else {
    require_once '../includes/session.php';
    require_once '../includes/auth.php';
    require_once '../includes/functions.php';
    if (isset($auth) && is_object($auth) && method_exists($auth, 'requireRole')) {
        $auth->requireRole(['project_manager']);
    } else {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Auth not initialized']);
        exit;
    }
    header('Content-Type: application/json');
}

require_once __DIR__ . '/../includes/trainer_performance_functions.php';

$result = recalcAllTrainerRatings();

if ($is_cli) {
    echo '[recalc_trainer_ratings] ' . date('Y-m-d H:i:s') . ' — '
       . 'recalculated: ' . $result['recalculated'] . PHP_EOL;
} else {
    echo json_encode(['success' => true] + $result);
}