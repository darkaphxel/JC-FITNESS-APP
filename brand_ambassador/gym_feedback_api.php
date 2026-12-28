<?php
// ============================================
// BA — replies to gym feedback (JSON, used by Feedback & Ratings › Gym Sentiment).
// Branch-locked: only check-ins of members of the session branch; the branch
// never comes from the request. Logic: includes/gym_feedback_api.php.
// A dead session answers 401 JSON (the shell's session guard takes the tab to login).
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

$session = Session::getInstance();
if (!$session->isLoggedIn() || $session->getUserRole() !== 'brand_ambassador') {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Your session has ended. Please log in again.']);
    exit;
}
Auth::getInstance()->requireRole(['brand_ambassador']);   // live account check (switched off / access changed)

$branchId = (int)$session->getBranchId();
if ($branchId <= 0) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Your account is not assigned to a branch. Please contact the Project Manager.']);
    exit;
}

$GF_SCOPE = ['role' => 'ba', 'user_id' => (int)$session->getUserId(), 'branch_id' => $branchId];
require __DIR__ . '/../includes/gym_feedback_api.php';
