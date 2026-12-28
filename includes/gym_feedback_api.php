<?php
// ============================================================
// Staff JSON for replies to gym feedback (includes/gym_feedback.php). Included by
// brand_ambassador/gym_feedback_api.php and project_manager/gym_feedback_api.php
// after they checked the role and set:
//   $GF_SCOPE = ['role' => 'ba'|'pm', 'user_id' => int, 'branch_id' => int|null]
//   (branch_id: the BA's session branch; null = every branch, the PM)
//
// GET  action=thread&id=…                       the check-in + conversation; marks this BA's notices read
// POST action=reply | resolve | reopen, id, csrf_token (+ message for reply)
// Answers: {success, item (gfStaffView), sender, needs_count (BA), bell (BA, for baBellSync), message}
// A check-in outside the BA's branch answers 404 — the same as one that doesn't exist.
// ============================================================

require_once __DIR__ . '/gym_feedback.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$gfFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
$gfOut = function (array $data, int $code = 200) use ($gfFlags) {
    http_response_code($code);
    echo json_encode($data, $gfFlags);
    exit;
};

if (!isset($GF_SCOPE) || !is_array($GF_SCOPE)) $gfOut(['success' => false, 'message' => 'Forbidden.'], 403);
$gfIsPm = ($GF_SCOPE['role'] ?? '') === 'pm';
$gfUid  = (int)($GF_SCOPE['user_id'] ?? 0);
$gfBid  = isset($GF_SCOPE['branch_id']) && $GF_SCOPE['branch_id'] !== null ? (int)$GF_SCOPE['branch_id'] : null;
if ($gfUid <= 0 || (!$gfIsPm && !$gfBid)) $gfOut(['success' => false, 'message' => 'Forbidden.'], 403);

$gfPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($gfPost) requirePostWithCsrf();
$gfAction = (string)($gfPost ? ($_POST['action'] ?? '') : ($_GET['action'] ?? ''));
$gfId     = (int)($gfPost ? ($_POST['id'] ?? 0) : ($_GET['id'] ?? 0));

if (!gfEnsureSchema()) {
    $gfOut(['success' => false, 'message' => 'Replies need a database update (migrations/2026_10_gym_feedback_replies.sql). Please contact the Project Manager.'], 500);
}
$gfFb = gfFeedback($gfId);
if (!$gfFb || !gfStaffCanSee($gfFb, $gfBid)) {
    $gfOut(['success' => false, 'gone' => true, 'message' => 'This feedback isn’t in your branch, or it was removed.'], 404);
}

/** The answer every action ends with: the check-in as staff may see it, plus the counts the page keeps current. */
$gfView = function (array $extra = []) use ($gfFb, $gfIsPm, $gfUid, $gfBid) {
    $id = (int)$gfFb['id'];
    return ['success' => true,
            'item' => gfStaffView($gfFb, gfThreadRow($id), gfMessages($id), $gfIsPm),
            'sender' => gfSenderLabel($gfUid, $gfBid),
            'needs_count' => $gfBid !== null ? gfNeedsReplyCount($gfBid) : null] + $extra;
};

try {
    switch ($gfAction) {
        case 'thread':
            $gfOut($gfView(['bell' => $gfIsPm ? null : gfStaffNotifsRead($gfId, $gfUid, false)]));

        case 'reply':
            if (!$gfPost) break;
            $res = gfStaffReply($gfFb, $gfUid, $gfBid, (string)($_POST['message'] ?? ''));
            if (!$res['ok']) {
                $gfOut(['success' => false, 'message' => $res['message']] + ($res['code'] === 409 ? $gfView(['success' => false]) : []), $res['code']);
            }
            $bell = $gfIsPm ? null : gfStaffNotifsRead($gfId, $gfUid, true);   // answered: off every BA's bell
            try { logActivity('REPLY_GYM_FEEDBACK', 'gym_sentiment', $gfId, null, ['ref' => gfRef($gfId)]); }
            catch (Throwable $e) { error_log("logActivity failed after REPLY_GYM_FEEDBACK ({$gfId}): " . $e->getMessage()); }
            $gfOut($gfView(['bell' => $bell, 'message' => 'Reply sent.']));

        case 'resolve':
            if (!$gfPost) break;
            gfStaffResolve($gfId, $gfUid);
            $bell = $gfIsPm ? null : gfStaffNotifsRead($gfId, $gfUid, true);
            try { logActivity('RESOLVE_GYM_FEEDBACK', 'gym_sentiment', $gfId, null, ['ref' => gfRef($gfId)]); }
            catch (Throwable $e) { error_log("logActivity failed after RESOLVE_GYM_FEEDBACK ({$gfId}): " . $e->getMessage()); }
            $gfOut($gfView(['bell' => $bell, 'message' => 'Marked as resolved.']));

        case 'reopen':
            if (!$gfPost) break;
            gfStaffReopen($gfId);
            try { logActivity('REOPEN_GYM_FEEDBACK', 'gym_sentiment', $gfId, null, ['ref' => gfRef($gfId)]); }
            catch (Throwable $e) { error_log("logActivity failed after REOPEN_GYM_FEEDBACK ({$gfId}): " . $e->getMessage()); }
            $gfOut($gfView(['message' => 'Reopened.']));
    }
    $gfOut(['success' => false, 'message' => 'Unknown action.'], 400);
} catch (Throwable $e) {
    error_log("gym_feedback_api {$gfAction} {$gfId}: " . $e->getMessage());
    $gfOut(['success' => false, 'message' => 'Something went wrong. Please try again.'], 500);
}
