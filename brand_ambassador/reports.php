<?php
// ============================================================
// BRAND AMBASSADOR — REPORTS (SPA fragment, loaded by the BA shell)
// Same page as PM Reports (includes/report_view.php + report_functions.php),
// locked to the BA's own branch. Feedback is not a Reports tab any more (same
// as PM): it lives under Feedback & Ratings → Gym / Trainer Sentiment.
//
// BRANCH LOCK: the branch comes ONLY from the session. There is no branch
// dropdown and any branch_id in GET/POST is ignored (report_view.php never
// reads it when 'branch_locked' is true). No branch on the account → 403.
//
// GET: tab=revenue|membership|acquisition|attendance|trainers, period, from, to, page
//      (an old tab=feedback link opens the first tab)
// ============================================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/report_functions.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

// Fail closed — the shared report functions treat a missing branch as
// "every branch", so an unassigned BA must never reach them.
$branch_id = (int)$session->getBranchId();
if ($branch_id <= 0) {
    http_response_code(403);
    exit('Your account is not assigned to a branch. Please contact the Project Manager.');
}

$RV = [
    'tabs' => [
        'revenue'    => ['Revenue',              'fa-peso-sign'],
        'membership' => ['Membership',           'fa-id-card'],
        'acquisition'=> ['Acquisition',          'fa-bullhorn'],   // "How did you find us?"
        'attendance' => ['Attendance',           'fa-door-open'],
        'trainers'   => ['Trainers & Sessions',  'fa-user-tie'],
    ],
    'branch_locked' => true,
    'branch_id'     => $branch_id,
    'title'         => 'Branch Reports',
    'scope_tag'     => 'Your branch: ' . rptBranchName($branch_id),
];
require '../includes/report_view.php';
