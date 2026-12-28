<?php
// ============================================================
// JC Fitness — AI Feedback Summary Generator
// Place in: E:\xampp\htdocs\JC\cron\generate_ai_summaries.php
//
// Regenerates the current month's AI-generated summary (strengths,
// weaknesses, recurring themes, narrative text, recommendations) for
// every active trainer, plus the gym-wide scope — and also the
// just-completed previous month, in case this hasn't run since the
// month rolled over. Idempotent: ai_feedback_summaries has a UNIQUE
// (scope, trainer_id, period_type, period_start) key, so re-running
// mid-month just refreshes the existing row (see fiSaveSummary()).
//
// Two ways to run:
//   1. CLI / Task Scheduler (monthly, e.g. 1st of each month):
//      E:\xampp\php\php.exe E:\xampp\htdocs\JC\cron\generate_ai_summaries.php
//   2. Browser, logged in as project_manager:
//      http://localhost/JC/cron/generate_ai_summaries.php
//      (also exposed as a one-click PM button via rating_admin_api.php action=run_generate_summaries)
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
        fwrite(STDERR, "[generate_ai_summaries] FATAL: Database class not found — check includes.\n");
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

require_once __DIR__ . '/../includes/feedback_intelligence.php';

$result = fiGenerateSummariesForActivePeriods();

if ($is_cli) {
    echo '[generate_ai_summaries] ' . date('Y-m-d H:i:s') . ' — '
       . 'generated: ' . $result['generated']
       . ', errors: '  . $result['errors'] . PHP_EOL;
} else {
    echo json_encode(['success' => true] + $result);
}
