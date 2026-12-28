<?php
// ============================================================
// BRAND AMBASSADOR — Reports Excel export (one workbook per tab)
// Built by includes/report_export.php (shared with PM Reports), locked to
// the BA's own branch: the branch comes ONLY from the session and any
// branch_id in GET/POST is ignored. No branch on the account → 403.
//
// GET: tab=revenue|membership|acquisition|attendance|trainers, period, from, to
//      (feedback moved to Feedback & Ratings, like PM)
// ============================================================
ob_start();
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/report_functions.php';
require_once '../vendor/autoload.php';
ob_end_clean();

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

$branch_id = (int)$session->getBranchId();
if ($branch_id <= 0) {
    http_response_code(403);
    exit('Your account is not assigned to a branch. Please contact the Project Manager.');
}

$RX = [
    'tabs'          => ['revenue' => 'Revenue', 'membership' => 'Membership', 'acquisition' => 'Acquisition', 'attendance' => 'Attendance', 'trainers' => 'Trainers & Sessions'],
    'branch_locked' => true,
    'branch_id'     => $branch_id,
];
require '../includes/report_export.php';
