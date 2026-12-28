<?php
// ============================================
// SEND REGISTRATION EMAIL OTP
// Sends a 6-digit code to a manually-typed registration email so its
// ownership can be verified before the account is created. Google sign-ups
// never call this — their email is already verified by Google itself.
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/recaptcha.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    echo json_encode(['success' => false, 'message' => 'Your session expired. Please refresh the page and try again.']);
    exit;
}

// Every send, Resend included, needs its own fresh reCAPTCHA token (or the
// picture puzzle's answer when this asked for one — includes/recaptcha.php).
// Without it this endpoint could be used to spray verification emails at any
// address (the cooldown below is per session + address only).
if (!jcCaptchaPassed('signup_otp')) {
    echo json_encode(['success' => false, 'captcha' => true] + jcCaptchaRefusal());
    exit;
}

echo json_encode($auth->sendRegistrationEmailOtp(trim($_POST['email'] ?? '')));
