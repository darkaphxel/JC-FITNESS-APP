<?php
// ============================================
// PM — replies to gym feedback (JSON, used by Feedback & Ratings › Gym Sentiment).
// Every branch. Logic: includes/gym_feedback_api.php.
// A dead session answers 401 JSON instead of a login redirect.
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

$session = Session::getInstance();
if (!$session->isLoggedIn() || $session->getUserRole() !== 'project_manager') {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Your session has ended. Please log in again.']);
    exit;
}
Auth::getInstance()->requireRole(['project_manager']);   // live account check (switched off / access changed)

$GF_SCOPE = ['role' => 'pm', 'user_id' => (int)$session->getUserId(), 'branch_id' => null];
require __DIR__ . '/../includes/gym_feedback_api.php';
