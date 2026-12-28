<?php
// ============================================================
// JC Fitness — Sentiment Batch Runner (RS-2b)
// Place in: E:\xampp\htdocs\JC\cron\sentiment_batch.php
//
// Re-analyzes every rating / gym-sentiment row whose sentiment_run_at
// IS NULL (i.e. rows submitted while the ML service was down).
//
// Two ways to run:
//   1. CLI / Task Scheduler:  php E:\xampp\htdocs\JC\cron\sentiment_batch.php
//      (Task Scheduler: trigger Daily or every N hours; program:
//       E:\xampp\php\php.exe, arguments: the path above)
//   2. Browser, logged in as project_manager:
//      http://localhost/JC/cron/sentiment_batch.php
//      (RS-5 will also expose this as a one-click PM button.)
// ============================================================

$is_cli = (php_sapi_name() === 'cli');

if ($is_cli) {
    // CLI: no session — bootstrap config + DB directly.
    require_once __DIR__ . '/../includes/config.php';
    // Defensive: the Database class may live in its own include depending
    // on how config.php is structured. Load it if config didn't.
    if (!class_exists('Database')) {
        foreach (['database.php', 'db.php', 'Database.php'] as $dbFile) {
            $p = __DIR__ . '/../includes/' . $dbFile;
            if (is_file($p)) { require_once $p; break; }
        }
    }
    require_once __DIR__ . '/../includes/functions.php';
    if (!class_exists('Database')) {
        fwrite(STDERR, "[sentiment_batch] FATAL: Database class not found — check includes.\n");
        exit(1);
    }
} else {
    // Web: must be an authenticated project manager.
    require_once '../includes/session.php';
    require_once '../includes/auth.php';
    require_once '../includes/functions.php';
    // Ensure $auth is defined (some setups may not auto-instantiate it)
    if (!isset($auth) || !is_object($auth)) {
        if (class_exists('Auth')) {
            $auth = new Auth();
        } else {
            header('Content-Type: application/json', true, 500);
            echo json_encode(['success' => false, 'error' => 'Auth not available']);
            exit;
        }
    }
    $auth->requireRole(['project_manager']);
    header('Content-Type: application/json');
}

require_once __DIR__ . '/../includes/sentiment_functions.php';

$result = processPendingSentiment();

if ($is_cli) {
    echo '[sentiment_batch] ' . date('Y-m-d H:i:s') . ' — '
       . 'processed: '  . $result['processed']
       . ', failed: '   . $result['failed']
       . ($result['skipped_service_down'] ? ' — SKIPPED: ML service is not running' : '')
       . PHP_EOL;
} else {
    echo json_encode(['success' => true] + $result);
}