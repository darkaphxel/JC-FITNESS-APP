<?php
// ============================================================
// BRAND AMBASSADOR — Analytics export (one Excel workbook per tab; format=csv → CSV)
// Built by includes/analytics_export.php (shared with PM), locked to the
// BA's own branch: the branch comes ONLY from the session and any branch_id
// in GET/POST is ignored. No branch on the account → 403.
// GET: tab, range, from, to, compare, format
// ============================================================
ob_start();
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/analytics_functions.php';
ob_end_clean();

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

$BA_BRANCH_ID = (int)$session->getBranchId();
if ($BA_BRANCH_ID <= 0) {
    http_response_code(403);
    exit('Your account is not assigned to a branch. Please contact the Project Manager.');
}

require __DIR__ . '/analytics_config.php';   // $AV — shared with analytics.php
require '../includes/analytics_export.php';
