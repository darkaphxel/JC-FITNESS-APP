<?php
// ============================================================
// PROJECT MANAGER — Reports Excel export (one workbook per tab)
// The workbook is built by includes/report_export.php (shared with BA
// Reports) from the same functions as the on-screen report, so every number
// matches the screen: an Overview sheet (KPI cards, native charts,
// highlights) plus one styled sheet per breakdown / full list.
//
// GET: tab=revenue|membership|acquisition|attendance|trainers, branch_id, period, from, to
// ============================================================
ob_start();
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/report_functions.php';
require_once '../vendor/autoload.php';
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

$RX = [
    'tabs'          => ['revenue' => 'Revenue', 'membership' => 'Membership', 'acquisition' => 'Acquisition', 'attendance' => 'Attendance', 'trainers' => 'Trainers & Sessions'],
    'branch_locked' => false,   // PM: ?branch_id= selects a branch; absent/0 = all
    'branch_id'     => 0,
];
require '../includes/report_export.php';
