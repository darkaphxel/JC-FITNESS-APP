<?php
// ============================================================
// JC Fitness — Feedback Intelligence Batch Runner
// Place in: E:\xampp\htdocs\JC\cron\feedback_intelligence_batch.php
//
// Companion to cron/sentiment_batch.php: re-analyzes every rating /
// gym-sentiment row missing sentiment OR emotion (processPendingIntelligence),
// then runs the cross-member suspicious-duplicate reconciliation pass
// (fsReconcileRecent) that single-submission evaluation can't catch.
//
// Two ways to run:
//   1. CLI / Task Scheduler:
//      E:\xampp\php\php.exe E:\xampp\htdocs\JC\cron\feedback_intelligence_batch.php
//   2. Browser, logged in as project_manager:
//      http://localhost/JC/cron/feedback_intelligence_batch.php
//      (also exposed as a one-click PM button via rating_admin_api.php action=run_intelligence_batch)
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
        fwrite(STDERR, "[feedback_intelligence_batch] FATAL: Database class not found — check includes.\n");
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

require_once __DIR__ . '/../includes/sentiment_functions.php';
require_once __DIR__ . '/../includes/feedback_suspicion.php';

$intel = processPendingIntelligence();
$susp  = fsReconcileRecent(30);

$result = [
    'processed'             => $intel['processed'],
    'failed'                => $intel['failed'],
    'skipped_service_down'  => $intel['skipped_service_down'],
    'suspicious_flagged'    => $susp['flagged'],
];

if ($is_cli) {
    echo '[feedback_intelligence_batch] ' . date('Y-m-d H:i:s') . ' — '
       . 'processed: ' . $result['processed']
       . ', failed: '  . $result['failed']
       . ', suspicious_flagged: ' . $result['suspicious_flagged']
       . ($result['skipped_service_down'] ? ' — SKIPPED: ML service is not running' : '')
       . PHP_EOL;
} else {
    echo json_encode(['success' => true] + $result);
}
