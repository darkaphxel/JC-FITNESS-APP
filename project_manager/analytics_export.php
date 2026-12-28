<?php
// ============================================================
// PROJECT MANAGER — Analytics export (one Excel workbook per tab; format=csv → CSV)
// Built by includes/analytics_export.php from the same builders as the
// on-screen page, so every number matches. Must use the same $AV as
// project_manager/analytics.php.
// GET: tab, branch_id, range, from, to, compare, format
// ============================================================
ob_start();
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/analytics_functions.php';
ob_end_clean();

if (!isset($auth)) {
    if (class_exists('Auth') && method_exists('Auth', 'getInstance')) {
        $auth = Auth::getInstance();
    } elseif (class_exists('Auth')) {
        $auth = new Auth();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Authentication service unavailable.');
    }
}
$auth->requireRole(['project_manager']);

require __DIR__ . '/analytics_config.php';   // $AV — shared with analytics.php
require '../includes/analytics_export.php';
