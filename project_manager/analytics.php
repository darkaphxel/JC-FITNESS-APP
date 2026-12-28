<?php
// ============================================================
// PROJECT MANAGER — ANALYTICS
// Trends over months: "How is the business moving?" Period facts live in
// Reports, today's figures on the Dashboard.
//
// The page itself is includes/analytics_view.php (to be shared with BA);
// every query comes from includes/analytics_functions.php, built on
// report_functions.php. Branch + Range + Compare filters apply to the KPI
// strip and every tab.
//
// GET: tab=revenue|members|attendance|trainers|branches (default revenue),
//      branch_id (0/absent = all), range=last_3|last_6|last_12|this_year|custom,
//      from/to (custom, Y-m-d), compare=previous|last_year|none
// Export: analytics_export.php (same config + builders) — Excel workbook with charts; format=csv for CSV.
// Read server-side: this page is loaded as an AJAX fragment by the PM shell.
// Previous version: _db_backups/analytics_old.php.txt
// ============================================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/analytics_functions.php';

// Ensure $auth is defined (included file may expose an Auth class/instance)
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

require __DIR__ . '/analytics_config.php';   // $AV — shared with analytics_export.php
require '../includes/analytics_view.php';
