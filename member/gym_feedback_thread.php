<?php
// ============================================
// MEMBER — the gym's replies to my weekly check-in (JSON)
// Staff answer a check-in from Feedback & Ratings › Gym Sentiment without ever
// seeing who wrote it (includes/gym_feedback.php); this endpoint is how the
// conversation reaches the member — only their own check-ins.
//   GET  action=thread&id=…                 the check-in + the conversation; marks its notices read
//   POST action=reply (message) | resolve, id, csrf_token
// Not gated by membership_gate.php: like Notifications, a member whose plan has
// ended can still read the gym's answer. Member actions are never written to the
// audit log — it would name them next to the feedback.
// Used by member/gym_feedback_widget.php.
// ============================================
ob_start();
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
ob_end_clean();

header('Content-Type: application/json');
header('Cache-Control: no-store');
$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
$out = function (array $data, int $code = 200) use ($flags) {
    http_response_code($code);
    echo json_encode($data, $flags);
    exit;
};

$session = Session::getInstance();
if (!$session->isLoggedIn() || $session->getUserRole() !== 'member') {
    $out(['success' => false, 'message' => 'Not authorized'], 401);   // session_guard.php sends the tab to login
}
Auth::getInstance()->requireRole(['member']);   // live account check (switched off)

$userId = (int)$session->getUserId();
$member = Database::getInstance()->query("SELECT member_id FROM members WHERE user_id = :uid")->bind(':uid', $userId)->single();
if (!$member) $out(['success' => false, 'message' => 'Member not found.'], 404);

require_once '../includes/gym_feedback.php';

$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($post && !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    $out(['success' => false, 'message' => 'Your session has expired. Please reload the page and try again.'], 403);
}
$action = (string)($post ? ($_POST['action'] ?? '') : ($_GET['action'] ?? ''));
$id     = (int)($post ? ($_POST['id'] ?? 0) : ($_GET['id'] ?? 0));

if (!gfEnsureSchema()) $out(['success' => false, 'message' => 'Replies aren’t available right now. Please try again later.'], 503);
$fb = gfFeedback($id);
// someone else's check-in answers exactly like one that doesn't exist
if (!$fb || (int)$fb['member_id'] !== (int)$member['member_id']) {
    $out(['success' => false, 'gone' => true, 'message' => 'This conversation isn’t available.'], 404);
}

$view = function (array $extra = []) use ($fb) {
    $id = (int)$fb['id'];
    return ['success' => true, 'item' => gfMemberView($fb, gfThreadRow($id), gfMessages($id))] + $extra;
};

try {
    switch ($action) {
        case 'thread':
            gfMemberSeen($id);
            $out($view(['bell' => gfMemberNotifsRead($id, $userId)]));

        case 'reply':
            if (!$post) break;
            $res = gfMemberReply($fb, (string)($_POST['message'] ?? ''));
            if (!$res['ok']) $out(['success' => false, 'message' => $res['message']], $res['code']);
            $out($view(['message' => 'Sent. The team will see your reply.']));

        case 'resolve':
            if (!$post) break;
            $res = gfMemberResolve($fb);
            if (!$res['ok']) $out(['success' => false, 'message' => $res['message']], $res['code']);
            $out($view(['message' => 'Glad it’s sorted. Thanks for letting us know.']));
    }
    $out(['success' => false, 'message' => 'Unknown action.'], 400);
} catch (Throwable $e) {
    error_log("gym_feedback_thread {$action} {$id}: " . $e->getMessage());
    $out(['success' => false, 'message' => 'Something went wrong. Please try again.'], 500);
}
