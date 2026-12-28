<?php
// ============================================
// VERIFY REGISTRATION EMAIL OTP
// Confirms the code sent by ajax/send_registration_otp.php, marking the
// email as verified in $_SESSION so login.php's registration handler and
// Auth::register() can trust it (see 'verified_registration_email').
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    echo json_encode(['success' => false, 'message' => 'Your session expired. Please refresh the page and try again.']);
    exit;
}

echo json_encode($auth->verifyRegistrationEmailOtp($_POST['email'] ?? '', $_POST['code'] ?? ''));
