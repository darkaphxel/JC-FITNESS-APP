<?php
declare(strict_types=1);

/**
 * CLI equivalent of clicking "Generate Summaries Now" on
 * project_manager/feedback_analytics.php — calls the exact same shared
 * function rating_admin_api.php's run_generate_summaries action calls.
 */

$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/feedback_intelligence.php';

$result = fiGenerateSummariesForActivePeriods();
echo "Generated: {$result['generated']}  Errors: {$result['errors']}\n";
