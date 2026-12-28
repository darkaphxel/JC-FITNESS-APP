<?php
// ============================================
// GOOGLE SIGN-IN / SIGN-UP HANDLER
// Receives the ID token from the Google Identity Services button on
// register.php / login.php, verifies it, then either logs the user in,
// links it to a matching local account, or hands a brand-new identity
// back to the registration wizard.
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/google_auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../login.php');
    exit();
}

$intent = ($_POST['intent'] ?? 'login') === 'register' ? 'register' : 'login';
$fallbackPage = $intent === 'register' ? '../login.php?mode=register' : '../login.php';

$tokenData = verifyGoogleIdToken($_POST['credential'] ?? '');

if (!$tokenData) {
    header('Location: ' . $fallbackPage . ($intent === 'register' ? '&error=google_failed' : '?message=google_failed'));
    exit();
}

$result = $auth->loginWithGoogle($tokenData, $intent);

if (!empty($result['success'])) {
    header('Location: ' . APP_URL . $result['redirect']);
    exit();
}

if (!empty($result['requires_2fa'])) {
    // pending_2fa_user_id is already set in session by loginWithGoogle() —
    // login.php's OTP step picks it up automatically.
    header('Location: ../login.php');
    exit();
}

if (!empty($result['link_required'])) {
    // pending_google_link is already set in session by loginWithGoogle() —
    // login.php's password-confirm step picks it up automatically.
    header('Location: ../login.php');
    exit();
}

if (!empty($result['new_signup'])) {
    $_SESSION['pending_google'] = $result['google_data'];
    if ($intent === 'register') {
        header('Location: ../login.php?mode=register');
    } else {
        // Clicked "Continue with Google" on the LOGIN panel — don't silently
        // drop them into registration, ask first. login.php renders this
        // from $_SESSION['pending_google'] via ?message=confirm_register_with_google.
        header('Location: ../login.php?message=confirm_register_with_google');
    }
    exit();
}

// Any other failure (e.g. an inactive account) — surface the real reason
// via a one-time session flash instead of guessing a generic message.
$_SESSION['login_flash_error'] = $result['message'] ?? 'Google sign-in failed. Please try again.';
header('Location: ' . $fallbackPage);
exit();
