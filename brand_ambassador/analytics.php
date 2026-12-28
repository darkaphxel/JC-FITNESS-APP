<?php
// ============================================================
// BRAND AMBASSADOR — ANALYTICS (SPA fragment, loaded by the BA shell)
// Same page as PM Analytics (includes/analytics_view.php +
// analytics_functions.php), locked to the BA's own branch, without the
// Branches tab, plus a Satisfaction tab.
//
// BRANCH LOCK: the branch comes ONLY from the session. There is no branch
// dropdown and any branch_id in GET/POST is ignored (the view never reads it
// when 'branch_locked' is true). No branch on the account → 403.
//
// GET: tab=revenue|members|attendance|trainers|satisfaction, range, from, to, compare
// CSV export: analytics_export.php (same config + builders, same lock).
// ============================================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/analytics_functions.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

// Fail closed — the shared analytics functions treat a missing branch as
// "every branch", so an unassigned BA must never reach them.
$BA_BRANCH_ID = (int)$session->getBranchId();
if ($BA_BRANCH_ID <= 0) {
    http_response_code(403);
    exit('Your account is not assigned to a branch. Please contact the Project Manager.');
}

require __DIR__ . '/analytics_config.php';   // $AV — shared with analytics_export.php
require '../includes/analytics_view.php';
