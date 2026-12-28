<?php
// ============================================
// CHANGE PASSWORD - AJAX Handler
// Email-code verification (request code -> verify code -> set new password),
// matching member/profile.php — not a "current password" check, since a
// Google-linked trainer account may not have a password they know.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/password_policy.php';   // jcPasswordError() + jcSetPassword(), shared with every password form

header('Content-Type: application/json');

if (!$session->isLoggedIn() || $session->getUserRole() !== 'trainer') {
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit();
}

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit();
}

$user_id = $_SESSION['user_id'];
$db = Database::getInstance();
$data = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $data['action'] ?? '';

if ($action === 'request_code') {
    $user = $db->query("SELECT email, first_name, contact_number FROM users WHERE user_id = :uid")
               ->bind(':uid', $user_id)
               ->single();

    if (!$user) {
        echo json_encode(['success' => false, 'message' => 'User not found']);
        exit();
    }

    $code = sprintf('%06d', random_int(0, 999999));
    $expires = date('Y-m-d H:i:s', strtotime('+15 minutes'));

    $emailBody = "<p>Hi {$user['first_name']},</p>"
               . "<p>Your password change verification code is:</p>"
               . "<p style=\"font-size:24px; font-weight:bold; letter-spacing:4px;\">{$code}</p>"
               . "<p>This code will expire in 15 minutes. If you didn't request this, you can safely ignore this email.</p>";
    $smsMessage = "JC Fitness verification code: {$code}. Expires in 15 minutes. Didn't request this? Ignore this text.";

    // SMS is an additive second channel — sendSMS() no-ops on its own if SMS
    // is disabled or the number doesn't normalize, no per-user preference exists.
    $emailSent = queueEmail($user['email'], "JC Fitness Password Change Code", $emailBody, null, [], ['priority' => 'high', 'expires_in' => 900]);
    $smsSent   = sendSMS($user['contact_number'], $smsMessage);

    if ($emailSent || $smsSent) {
        $_SESSION['password_change'] = [
            'code'     => $code,
            'expires'  => $expires,
            'verified' => false,
        ];
        $via = $emailSent && $smsSent ? "your email and phone" : ($emailSent ? "your email" : "your phone");
        echo json_encode(['success' => true, 'message' => "Verification code sent to {$via}."]);
    } else {
        echo json_encode(['success' => false, 'message' => "We couldn't send your verification code. Please try again."]);
    }
    exit();
}

if ($action === 'verify_code') {
    $entered = trim($data['code'] ?? '');

    if (isset($_SESSION['password_change']) &&
        $_SESSION['password_change']['code'] === $entered &&
        strtotime($_SESSION['password_change']['expires']) > time()) {
        $_SESSION['password_change']['verified'] = true;
        echo json_encode(['success' => true, 'message' => 'Code verified! You can now set a new password.']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Invalid or expired verification code.']);
    }
    exit();
}

if ($action === 'change_password') {
    if (empty($_SESSION['password_change']['verified'])) {
        echo json_encode(['success' => false, 'message' => 'Please verify your email first.']);
        exit();
    }

    $new = (string)($data['new'] ?? '');
    $confirm = (string)($data['confirm'] ?? '');

    // The same rules as sign-up, resets and members (includes/password_policy.php)
    $me = $db->query("SELECT email, first_name, last_name, password_hash FROM users WHERE user_id = :uid")
             ->bind(':uid', $user_id)->single() ?: [];
    $policyError = jcPasswordError($new, ['email' => $me['email'] ?? '', 'first_name' => $me['first_name'] ?? '',
                                          'last_name' => $me['last_name'] ?? '', 'current_hash' => $me['password_hash'] ?? '']);
    if ($policyError) {
        echo json_encode(['success' => false, 'message' => $policyError]);
        exit();
    }
    if ($new !== $confirm) {
        echo json_encode(['success' => false, 'message' => 'Passwords do not match']);
        exit();
    }

    // Saves it, signs out every other session that used the old password and voids reset links
    jcSetPassword($db, (int)$user_id, $new);
    $_SESSION['auth_since'] = time();   // this session stays signed in

    unset($_SESSION['password_change']);
    logActivity('PASSWORD_CHANGE', 'users', $user_id);

    echo json_encode(['success' => true, 'message' => 'Password changed successfully']);
    exit();
}

echo json_encode(['success' => false, 'message' => 'Unknown action']);
