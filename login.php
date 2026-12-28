<?php

require_once 'includes/session.php';
require_once 'includes/auth.php';
require_once 'includes/functions.php';
require_once 'includes/password_policy.php';
require_once 'includes/password_rules_ui.php';   // the sign-up's password requirements box
require_once 'includes/recaptcha.php';   // invisible reCAPTCHA v3 on sign in + the sign-up email code

// Which half of the sliding-panel page should be active. Read once, up
// front, because it also gates the "already logged in" redirect below —
// register-mode has a different exemption than login-mode does (see there).
$mode = (isset($_GET['mode']) && $_GET['mode'] === 'register') ? 'register' : 'login';

// A logged-in user landing on the LOGIN side has nothing to do here — send
// them straight to their dashboard (any role). The REGISTER side is
// different: a logged-in MEMBER signing up again makes no sense, but staff
// (PM/BA/trainer) can land here from the public site (e.g. the homepage's
// "Get Started" buttons) after choosing to stay logged in at index.php's
// "still logged in — log out now?" prompt — a real reason to still be
// looking at the page, so they're left alone in that case.
if ($session->isLoggedIn()) {
    if ($mode === 'register') {
        if ($session->getUserRole() === 'member') {
            header("Location: " . APP_URL . $auth->getRoleRedirectUrl('member'));
            exit();
        }
    } else {
        header("Location: " . APP_URL . $auth->getRoleRedirectUrl($session->getUserRole()));
        exit();
    }
}

// ============================================
// LOGIN-SIDE STATE
// ============================================
$error = '';
$success = '';

if (isset($_GET['message']) && $_GET['message'] == 'logged_out') {
    $success = 'You have been successfully logged out.';
}

if (isset($_GET['message']) && $_GET['message'] == 'deactivated') {
    $error = 'Your account has been deactivated. Please contact the gym for assistance.';
}

// Auth::enforceAccountActive() — this session signed in before the password changed
if (isset($_GET['message']) && $_GET['message'] == 'password_changed') {
    $error = 'Your password was changed, so you were signed out here. Please log in with your new password.';
}

// Auth::enforceAccountActive() — a Project Manager changed this staff account's access or branch
if (isset($_GET['message']) && $_GET['message'] == 'access_changed') {
    $success = 'Your access was updated by a Project Manager. Please log in again to continue.';
}

if (isset($_GET['registered']) && $_GET['registered'] == 'success') {
    $success = 'Registration successful! Please login with your credentials.';
}

if (isset($_GET['message']) && $_GET['message'] == 'no_google_account') {
    $error = 'No account found for that Google account. Please register first.';
}

if (isset($_GET['message']) && $_GET['message'] == 'google_failed') {
    $error = 'Google sign-in failed. Please try again.';
}

// A verified login (password or Google) that still needs its emailed sign-in
// code — see the SIGN-IN CODE section of includes/auth.php. The code screen
// itself resends with a POST; ?resend_2fa=1 stays for old links.
if (isset($_GET['cancel_2fa'])) {
    $auth->clearTwoFactor();
    header('Location: login.php');
    exit();
}

if (isset($_GET['resend_2fa']) && $auth->twoFactorPending()) {
    $resendResult = $auth->resendTwoFactorCode();
    if ($resendResult['success']) {
        $success = $resendResult['message'];
    } else {
        $error = $resendResult['message'];
    }
}

$pendingTwoFactor  = $auth->twoFactorPending();   // false once a code screen sat for 30 minutes
$pendingGoogleLink = $_SESSION['pending_google_link'] ?? null;

if (isset($_GET['cancel_google_link'])) {
    unset($_SESSION['pending_google_link']);
    header('Location: login.php');
    exit();
}

// ============================================
// REGISTER-SIDE STATE
// ============================================

// A verified Google identity with no matching account yet (see
// ajax/google_auth_handler.php) is stashed here — email/password/name are
// already confirmed, so step 1 just needs to collect the mobile number.
if (isset($_GET['cancel_google'])) {
    unset($_SESSION['pending_google']);
    // Defaults to staying on the register panel (the existing "Not you?"
    // link inside the wizard) — the login-side "no account found" prompt
    // below passes redirect_mode=login to stay on the login panel instead.
    $backTo = ($_GET['redirect_mode'] ?? 'register') === 'login' ? 'login.php' : 'login.php?mode=register';
    header('Location: ' . $backTo);
    exit();
}
$googleData = $_SESSION['pending_google'] ?? null;
$isGoogleSignup = $googleData !== null;

// A brand-new Google identity reached via the LOGIN panel (no matching
// account) — see ajax/google_auth_handler.php — gets a confirm modal
// instead of silently landing in the registration wizard.
$showRegisterPrompt = $isGoogleSignup && isset($_GET['message']) && $_GET['message'] === 'confirm_register_with_google';

$regError = isset($_GET['error']) && $_GET['error'] === 'google_failed'
    ? 'Google sign-in failed. Please try again or use email instead.'
    : '';
$regSuccess = '';
$branches = getBranches();

// Contract wording (PARQ, Risk & Release, Parental Consent), allowed values,
// and the live Terms & Conditions version — the same sources Auth::register()
// validates against.
require_once 'includes/registration_rules.php';
$regContent   = jcRegistrationContent();
$regOptions   = jcRegistrationOptions();
$termsVersion = jcActiveTermsVersion();

// One-time flash from ajax/google_auth_handler.php for failures that need
// to carry a real, possibly dynamic message (e.g. account state) through a
// redirect — see Auth::getInactiveAccountMessage().
if (!empty($_SESSION['login_flash_error'])) {
    if ($mode === 'register') {
        $regError = $_SESSION['login_flash_error'];
    } else {
        $error = $_SESSION['login_flash_error'];
    }
    unset($_SESSION['login_flash_error']);
}

// "We emailed you a verification code" — carried across the page load into
// the code screen after a fetch sign-in (see $isAjaxLogin below).
if (!empty($_SESSION['login_flash_success'])) {
    $success = $_SESSION['login_flash_success'];
    unset($_SESSION['login_flash_success']);
}

// #loginForm signs in with fetch (ajax=1) so a wrong password shows its error
// without reloading the page (see the LOGIN script). That path answers JSON;
// a plain form post (no JS) still gets the full page as before.
$isAjaxLogin = $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['ajax'] ?? '') === '1' && ($_POST['form_type'] ?? '') === 'login';
$loginJson = function (array $payload) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($payload);
    exit();
};

// Wizard step to show; a failed registration POST resets it below
// (see $isErrorRedisplay) to the step the server flagged.
$current_step = 1;
$regErrorStep = 0;

// ============================================
// POST DISPATCH — both forms post to this same page ("").
// A hidden form_type field tells the two flows apart; everything below
// this line is otherwise untouched from the original login.php /
// register.php processing.
// ============================================
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    if (($_POST['form_type'] ?? '') === 'register') {
        $mode = 'register';
        $regError = 'Your session expired — please try again.';
    } else {
        $error = 'Your session expired — please try again.';
        if ($isAjaxLogin) {
            $loginJson(['success' => false, 'message' => 'Your session expired. Please refresh the page and try again.']);
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['form_type'] ?? '') === 'register') {

    // Validation errors on registration must re-render the register side,
    // not silently fall back to login.
    $mode = 'register';

    // ============================================
    // PROCESS REGISTRATION FORM SUBMISSION
    // ============================================

    // Validate required fields — Google sign-ups already verified their email
    // and don't set a password, so those fields aren't collected in step 1.
    $required = ['first_name', 'last_name', 'contact_number', 'branch_id', 'plan_id', 'payment_method'];
    if (!$isGoogleSignup) {
        $required = array_merge(['email', 'password', 'confirm_password'], $required);
    }
    $missing = [];
    foreach ($required as $field) {
        if (empty($_POST[$field])) {
            $missing[] = $field;
        }
    }

    // Payment: online sign-up is cashless — GCash or Bank Transfer only (no Cash, no Card),
    // each with a reference number and a proof of payment. Auth::register() re-checks the method.
    $onlinePaymentError = null;
    if (!empty($_POST['payment_method'])) {
        require_once __DIR__ . '/includes/payment_proofs.php';
        if (!in_array($_POST['payment_method'], JC_ONLINE_PAYMENT_METHODS, true)) {
            $onlinePaymentError = 'Online sign-up accepts GCash or Bank Transfer only.';
        } else {
            if (empty($_POST['reference_number'])) {
                $missing[] = 'reference_number';
            }
            if (empty($_FILES['proof_of_payment']['name']) || $_FILES['proof_of_payment']['error'] != 0) {
                $missing[] = 'proof_of_payment';
            }
        }
    }

    // Which wizard step each basic field lives on — a failed check reopens it.
    $fieldStep = ['email' => 1, 'password' => 1, 'confirm_password' => 1, 'first_name' => 1, 'last_name' => 1,
                  'contact_number' => 1, 'branch_id' => 5, 'plan_id' => 5,
                  'payment_method' => 7, 'reference_number' => 7, 'proof_of_payment' => 7];

    // Terms/privacy/Risk & Release ticks and all contract fields are checked
    // by Auth::register() (includes/registration_rules.php).
    if (!empty($missing)) {
        $regError = 'Missing required fields: ' . implode(', ', $missing);
        $regErrorStep = $fieldStep[$missing[0]] ?? 0;
    } elseif ($onlinePaymentError) {
        $regError = $onlinePaymentError; $regErrorStep = 7;
    } elseif (!$isGoogleSignup && $_POST['password'] !== $_POST['confirm_password']) {
        $regError = 'Passwords do not match'; $regErrorStep = 1;
    } elseif (!$isGoogleSignup && ($pwError = jcPasswordError($_POST['password'], [
                  'email' => $_POST['email'] ?? '', 'first_name' => $_POST['first_name'] ?? '', 'last_name' => $_POST['last_name'] ?? '',
              ]))) {
        // Shared with reset_password.php and member/profile.php (includes/password_policy.php)
        $regError = $pwError; $regErrorStep = 1;
    } elseif (!$isGoogleSignup && !filter_var(trim($_POST['email']), FILTER_VALIDATE_EMAIL)) {
        $regError = 'Please enter a valid email address'; $regErrorStep = 1;
    } elseif (!$isGoogleSignup && $auth->isEmailExists($_POST['email'])) {
        $regError = 'Email already registered'; $regErrorStep = 1;
    } elseif (!$isGoogleSignup && (
            empty($_SESSION['verified_registration_email']) ||
            strtolower(trim($_SESSION['verified_registration_email'])) !== strtolower(trim($_POST['email']))
        )) {
        $regError = 'Please verify your email address with the code we sent before continuing.';
        $regErrorStep = 1;
    } else {
        // Handle file upload for proof of payment
        // (shared helper: JPG/PNG/PDF by real type, 5 MB, random name, storage/proofs/)
        $proofPath = null;
        if (isset($_FILES['proof_of_payment']) && ($_FILES['proof_of_payment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            require_once __DIR__ . '/includes/payment_proofs.php';
            $stored = jcStorePaymentProof($_FILES['proof_of_payment']);
            if ($stored['success']) {
                $proofPath = $stored['path'];
            } else {
                $regError = $stored['message'];
                $regErrorStep = 7;
            }
        }

        if (empty($regError)) {
            // One tick per item of the live T&C version (loaded above) — same as BA Add Member
            $tcNos = array_keys($termsVersion['items'] ?? []);
            // Prepare data for registration
            $userData = [
                'email' => $isGoogleSignup ? $googleData['email'] : sanitize($_POST['email']),
                'password' => $isGoogleSignup ? null : $_POST['password'],
                'confirm_password' => $isGoogleSignup ? null : $_POST['confirm_password'],
                'google_id' => $isGoogleSignup ? $googleData['google_id'] : null,
                'first_name' => sanitize($_POST['first_name']),
                'last_name' => sanitize($_POST['last_name']),
                'contact_number' => sanitize($_POST['contact_number']),
                'branch_id' => !empty($_POST['branch_id']) ? $_POST['branch_id'] : null,
                'plan_id' => !empty($_POST['plan_id']) ? $_POST['plan_id'] : null,
                'emergency_contact' => sanitize($_POST['emergency_contact'] ?? ''),
                'emergency_phone' => sanitize($_POST['emergency_phone'] ?? ''),
                'health_conditions' => sanitize($_POST['health_conditions'] ?? ''),
                'experience_level' => $_POST['experience_level'] ?? 'Beginner',
                'preferred_time' => sanitize($_POST['preferred_time'] ?? ''),
                // "How did you find us?" — must be a listed answer; validated by Auth::register()
                'referral_source' => $_POST['referral_source'] ?? '',
                'referral_source_other' => $_POST['referral_source_other'] ?? '',
                'height' => !empty($_POST['height']) ? floatval($_POST['height']) : null,
                'weight' => !empty($_POST['weight']) ? floatval($_POST['weight']) : null,
                'fitness_level' => $_POST['fitness_level'] ?? 'beginner',
                // A listed goal, or "other" + the typed goal (registration_rules.php saves it)
                'fitness_goal' => $_POST['fitness_goal'] ?? 'weight_loss',
                'fitness_goal_other' => $_POST['fitness_goal_other'] ?? '',
                'workout_days' => $_POST['workout_days'] ?? 3,
                'workout_time' => $_POST['workout_time'] ?? 60,
                'payment_method' => $_POST['payment_method'] ?? null,
                'reference_number' => sanitize($_POST['reference_number'] ?? ''),
                'proof_of_payment' => $proofPath,
                'terms_accepted' => !empty($_POST['terms_accepted']),
                // Contract fields — passed as typed; Auth::register() validates
                // every one of them (includes/registration_rules.php).
                'address' => $_POST['address'] ?? '',
                'birthdate' => $_POST['birthdate'] ?? '',
                'gender' => $_POST['gender'] ?? '',   // optional (JC_GENDER_OPTIONS)
                'emergency_contact_relationship' => $_POST['emergency_contact_relationship'] ?? '',
                'guardian_name' => $_POST['guardian_name'] ?? '',
                'guardian_phone' => $_POST['guardian_phone'] ?? '',
                'guardian_signature' => $_POST['guardian_signature'] ?? '',
                'parq' => array_combine(range(1, 7), array_map(fn($i) => $_POST["parq_$i"] ?? '', range(1, 7))),
                'terms_version_id' => $_POST['terms_version_id'] ?? 0,
                'tc' => array_combine($tcNos, array_map(fn($n) => !empty($_POST["tc_$n"]), $tcNos)),
                'risk_release_accepted' => !empty($_POST['risk_release_accepted']),
                'member_signature' => $_POST['member_signature'] ?? '',
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            ];

            $result = $auth->register($userData);

            if ($result['success']) {
                unset($_SESSION['pending_google']);
                unset($_SESSION['verified_registration_email'], $_SESSION['reg_email_otp']);
                $regSuccess = $result['message'];
            } else {
                $regError = $result['message'];
                $regErrorStep = (int)($result['step'] ?? 0);
                // Nothing was saved — don't leave the uploaded proof orphaned on disk.
                if ($proofPath) { jcDeletePaymentProof($proofPath); }
            }
        }
    }

} elseif ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // The sign-in code screen (Auth::twoFactorScreen) answers JSON for its
    // fetch calls (ajax=1) — the code, and "Resend code" — and still works as
    // plain posts without JS. 'otp' = fresh timers for the screen.
    $otpRefusal = fn(array $r) => ['success' => false, 'otp' => $auth->twoFactorScreen()]
                                + array_intersect_key($r, array_flip(['message', 'tries_left', 'expired', 'locked', 'restart', 'retry_after']));
    if ($pendingTwoFactor && !empty($_POST['resend_2fa'])) {
        $resendResult = $auth->resendTwoFactorCode();
        if ($isAjaxLogin) {
            $loginJson($resendResult['success'] ? ['success' => true, 'message' => $resendResult['message'], 'otp' => $auth->twoFactorScreen()]
                                                : $otpRefusal($resendResult));
        }
        if ($resendResult['success']) { $success = $resendResult['message']; } else { $error = $resendResult['message']; }
        if (!empty($resendResult['restart'])) { $pendingTwoFactor = false; }
    } elseif ($pendingTwoFactor && isset($_POST['code'])) {
        // trust_device: the "Trust this device" box — this browser skips the code next time
        $result = $auth->verifyTwoFactorCode($_POST['code'], !empty($_POST['trust_device']));

        if ($result['success']) {
            if ($isAjaxLogin) {
                $loginJson(['success' => true, 'redirect' => APP_URL . $result['redirect']]);
            }
            header("Location: " . APP_URL . $result['redirect']);
            exit();
        }
        if ($isAjaxLogin) {
            $loginJson($otpRefusal($result));
        }
        $error = $result['message'];
        if (!empty($result['restart'])) { $pendingTwoFactor = false; }
    } elseif ($pendingGoogleLink && isset($_POST['confirm_google_link'])) {
        $password = $_POST['password'] ?? '';

        if (empty($password)) {
            $error = 'Please enter your password';
        } else {
            $result = $auth->confirmGoogleLink($pendingGoogleLink, $password);

            if ($result['success']) {
                header("Location: " . APP_URL . $result['redirect']);
                exit();
            } elseif (!empty($result['requires_2fa'])) {
                $pendingTwoFactor = true;   // the code screen says where the code went
            } else {
                $error = $result['message'];
            }
        }
    } elseif (isset($_POST['code']) || !empty($_POST['resend_2fa'])) {
        // A code screen that timed out (30 minutes) or was finished in another tab
        $error = 'Your sign-in timed out. Please sign in again.';
        if ($isAjaxLogin) {
            $loginJson(['success' => false, 'restart' => true, 'message' => $error]);
        }
    } elseif (!$pendingTwoFactor && !$pendingGoogleLink) {
        $email    = sanitize($_POST['email']);
        $password = $_POST['password'];

        if (empty($email) || empty($password)) {
            $error = 'Please fill in all fields';
        } elseif (!jcCaptchaPassed('login')) {
            // reCAPTCHA on this very request, before any account lookup: the
            // page posts a fresh token per attempt, or the picture puzzle's
            // answer when this asked for one (includes/recaptcha.php)
            if ($isAjaxLogin && !isset($_POST['recaptcha_token']) && !isset($_POST['recaptcha_puzzle'])) {
                $loginJson(['success' => false, 'reload' => true]);   // a tab opened before the check existed
            }
            if ($isAjaxLogin && jcCaptchaWantsPuzzle()) {
                $loginJson(['success' => false, 'puzzle' => true]);   // the page runs Google's puzzle, then sends again
            }
            $error = JC_CAPTCHA_FAIL_TEXT;
        } else {
            $result = $auth->login($email, $password);

            if ($result['success']) {
                if ($isAjaxLogin) {
                    $loginJson(['success' => true, 'redirect' => APP_URL . $result['redirect']]);
                }
                header("Location: " . APP_URL . $result['redirect']);
                exit();
            } elseif (!empty($result['requires_2fa'])) {
                $pendingTwoFactor = true;   // the code screen says where the code went
            } else {
                $error = $result['message'];
                logActivity('LOGIN_FAILED', 'users', null, ['email' => $email]);
            }
        }

        if ($isAjaxLogin) {
            if ($pendingTwoFactor) {
                // The page opens the code pop-up in place with these timers
                $loginJson(['success' => false, 'requires_2fa' => true, 'otp' => $auth->twoFactorScreen()]);
            }
            // field: which input the error points at, so only a wrong password shakes the box
            $loginJson(['success' => false, 'message' => $error,
                        'field' => !empty($result['bad_credentials']) ? 'password' : null]);
        }
    }

    // A fetch sign-in that met another step (e.g. a code screen opened in
    // another tab): reload to show it instead of answering with HTML.
    if ($isAjaxLogin) {
        $loginJson(['success' => false, 'reload' => true]);
    }
}

if ($pendingGoogleLink && !$pendingTwoFactor && empty($error) && empty($success)) {
    $success = 'An account already exists for <strong>' . htmlspecialchars($pendingGoogleLink['email']) . '</strong>. Enter your password to connect Google sign-in.';
}

// True only when this request just re-rendered the register panel because
// server-side validation failed THIS submit — never true on a plain
// GET/refresh. Drives whether the wizard silently redisplays the correct
// step (this case) or shows the resume-or-start-over draft modal instead.
$isErrorRedisplay = ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_type'] ?? '') === 'register' && !empty($regError));
// Reopen the step the server flagged (else the step the form was on).
if ($isErrorRedisplay) {
    $current_step = !empty($regErrorStep) ? $regErrorStep : max(1, min(7, (int)($_POST['current_step'] ?? 7)));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In / Register — JC Fitness</title>
    <?php require_once __DIR__ . '/includes/site_fonts.php'; echo jcPublicFonts(); /* Bebas Neue / Outfit / Font Awesome from assets/vendor */ ?>
    <link rel="icon" type="image/png" href="assets/images/logo3.png">

    <script src="https://accounts.google.com/gsi/client?hl=en" async defer></script>
    <?php echo jcCaptchaAssets(['badge' => true]); /* invisible reCAPTCHA v3 for sign in + the sign-up email code, with Google's badge */ ?>
    <?php /* Sign-up address: Region → Province → City picker (same files as BA Add Member / member profile) */
          $jcAddrAsset = fn($rel) => $rel . '?v=' . (int)@filemtime(__DIR__ . '/' . $rel); ?>
    <link rel="stylesheet" href="<?php echo $jcAddrAsset('assets/css/jc-address.css'); ?>">
    <script src="<?php echo $jcAddrAsset('assets/js/jc-address.js'); ?>" defer></script>
    <?php /* Sign-up password requirements box (same files as reset_password.php and the staff pages) */ ?>
    <link rel="stylesheet" href="<?php echo $jcAddrAsset('assets/css/jc-password.css'); ?>">
    <script src="<?php echo $jcAddrAsset('assets/js/jc-password.js'); ?>" defer></script>

    <style>
        /* ═══════════════════════════════════════
           TOKENS
        ═══════════════════════════════════════ */
        :root {
            --red:        #dc3545;
            --red-dark:   #c82333;
            --red-glow:   rgba(220,53,69,.22);
            --red-faint:  rgba(220,53,69,.06);
            --ink:        #0d0d0d;
            --panel:      #0d0d0d;   /* matches logo black exactly */
            --white:      #ffffff;
            --surface:    #f8f9fa;
            --muted:      rgba(255,255,255,.35);
            --muted-form: #6c757d;
            --border-l:   #e9ecef;
            --border-p:   rgba(255,255,255,.07);
            --f-disp: 'Bebas Neue', sans-serif;
            --f-body: 'Outfit', sans-serif;
            --ease:   cubic-bezier(.22,1,.36,1);
            --t:      .25s;

            /* Aliases so the registration wizard's markup (ported from the
               old standalone register.php, which had its own token names)
               resolves to this page's shared palette/fonts without needing
               every rule rewritten. */
            --black:        var(--ink);
            --gray-100:     var(--surface);
            --gray-200:     var(--border-l);
            --gray-400:     #c4c4d4;
            --gray-600:     var(--muted-form);
            --green:        #198754;
            --red-muted:    var(--red-faint);
            --font-display: var(--f-disp);
            --font-body:    var(--f-body);
            --radius:       10px;
            --radius-lg:    14px;
            --transition:   var(--t);
        }

        *,*::before,*::after { margin:0; padding:0; box-sizing:border-box; }
        html,body { height:100%; overflow:hidden; }
        body { font-family:var(--f-body); background:var(--panel); }

        /* ═══════════════════════════════════════
           LOADER
        ═══════════════════════════════════════ */
        .loader {
            position:fixed; inset:0; background:var(--panel);
            display:flex; flex-direction:column; align-items:center; justify-content:center;
            z-index:9999; gap:32px;
            transition:opacity .45s var(--ease), visibility .45s;
        }
        .loader.gone { opacity:0; visibility:hidden; }

        .loader-logo {
            width:320px;
            animation:loaderPulse 1.6s ease-in-out infinite;
        }
        @keyframes loaderPulse { 0%,100%{opacity:1} 50%{opacity:.4} }

        .loader-track {
            width:120px; height:2px;
            background:rgba(255,255,255,.1); border-radius:2px; overflow:hidden;
        }
        .loader-track::after {
            content:''; display:block; height:100%; width:42%;
            background:var(--red); border-radius:2px;
            animation:barRun 1.1s ease-in-out infinite;
        }
        @keyframes barRun { 0%{transform:translateX(-130%)} 100%{transform:translateX(360%)} }

        /* ═══════════════════════════════════════
           AUTH SHELL — the sliding-panel container
        ═══════════════════════════════════════ */
        .auth-shell {
            position:relative;
            width:100%; height:100vh;
            overflow:hidden;
            /* Shows right away (was held back 1.5 s behind the loader) */
            opacity:0; animation:fadeIn .5s var(--ease) .1s forwards;
        }
        @keyframes fadeIn { to{opacity:1} }

        /* Suppress the slide/fade transitions on first paint when the page
           loads directly into register mode (?mode=register) — removed by
           JS a couple of frames after load so later toggles animate. */
        .auth-shell.no-anim .brand-overlay,
        .auth-shell.no-anim .brand-edge-glow,
        .auth-shell.no-anim .form-panel-login,
        .auth-shell.no-anim .form-panel-register,
        .auth-shell.no-anim .hero-copy,
        .auth-shell.no-anim .hl-word {
            transition:none !important;
        }

        /* ═══════════════════════════════════════
           BRAND PANEL — absolutely positioned overlay,
           slides between covering the left and right half
        ═══════════════════════════════════════ */
        .brand-overlay {
            position:absolute; top:0; left:0;
            width:50%; height:100%;
            z-index:5;
            background:var(--panel);
            display:flex; flex-direction:column; justify-content:space-between;
            /* Top padding scaled down along with the logo (160px, was ~247px)
               so the gap above it stays proportional instead of looking
               oversized next to the smaller mark. */
            padding:32px 56px 52px;
            overflow:hidden;
            /* Diagonal leading edge — gentler than the 8-12% examples so it
               never grazes the stats row's own right edge near the bottom.
               translate/scale/clip-path are used as independent longhand
               properties (not the `transform` shorthand) so the slide
               transition here and the scale-pulse keyframes below never
               fight over the same property. */
            translate: 0 0;
            clip-path: polygon(0 0, 100% 0, 95% 100%, 0 100%);
            transition: translate .8s cubic-bezier(.77,0,.175,1), clip-path .8s cubic-bezier(.77,0,.175,1);
            will-change: translate, clip-path;
        }
        .auth-shell.register-mode .brand-overlay {
            translate: 100% 0;
            clip-path: polygon(5% 0, 100% 0, 100% 100%, 0 100%);
        }
        /* Transient scale "weight" dip while actively switching — added and
           removed by JS around the .register-mode toggle (see setMode()). */
        .brand-overlay.panel-pulse {
            animation: panelScalePulse .8s cubic-bezier(.77,0,.175,1);
        }
        @keyframes panelScalePulse {
            0%   { scale:1; }
            50%  { scale:.98; }
            100% { scale:1; }
        }

        /* Red trailing edge — a SEPARATE sibling (not a pseudo-element of
           .brand-overlay), because clip-path on a parent clips its entire
           subtree; a pseudo-element nested inside .brand-overlay could
           never peek out past its parent's own clipped boundary. This
           sibling tracks the exact same position/shape, just a couple of
           percent larger, so a thin red rim shows around the edge —
           most visible along the diagonal. */
        .brand-edge-glow {
            position:absolute; top:0; left:0;
            width:50%; height:100%;
            z-index:4;
            background:var(--red);
            filter: drop-shadow(0 0 24px rgba(220,53,69,.5));
            clip-path: polygon(0 0, 100% 0, 95% 100%, 0 100%);
            translate: 0 0;
            scale: 1.02;
            pointer-events:none;
            transition: translate .8s cubic-bezier(.77,0,.175,1), clip-path .8s cubic-bezier(.77,0,.175,1), filter .3s ease;
        }
        .auth-shell.register-mode .brand-edge-glow {
            translate: 100% 0;
            clip-path: polygon(5% 0, 100% 0, 100% 100%, 0 100%);
        }
        /* Widens and glows brighter while moving, settles back once landed —
           same transient trigger class as the panel's own scale-pulse. */
        .brand-edge-glow.panel-pulse {
            animation: edgeGlowPulse .8s cubic-bezier(.77,0,.175,1);
        }
        @keyframes edgeGlowPulse {
            0%   { scale:1.02; filter: drop-shadow(0 0 24px rgba(220,53,69,.5)); }
            50%  { scale:1.03; filter: drop-shadow(0 0 36px rgba(220,53,69,.75)); }
            100% { scale:1.02; filter: drop-shadow(0 0 24px rgba(220,53,69,.5)); }
        }

        /* Atmospheric red glows */
        .glow {
            position:absolute; border-radius:50%;
            pointer-events:none; z-index:0;
        }
        .glow-1 {
            width:520px; height:520px;
            top:-160px; right:-180px;
            background:radial-gradient(circle, rgba(220,53,69,.16) 0%, transparent 65%);
        }
        .glow-2 {
            width:380px; height:380px;
            bottom:20px; left:-100px;
            background:radial-gradient(circle, rgba(220,53,69,.09) 0%, transparent 65%);
        }

        /* Ghost watermark */
        .ghost {
            position:absolute; bottom:-70px; left:-8px;
            font-family:var(--f-disp);
            font-size:clamp(200px,25vw,340px);
            color:rgba(255,255,255,.018);
            line-height:1; letter-spacing:-4px;
            pointer-events:none; user-select:none; z-index:0;
        }

        /* ── Logo image ──
           logo2.png has a lot of built-in transparent margin (measured:
           content occupies only the middle ~62% of the file's width, ~89%
           of its height, roughly centered) — displaying the file as-is left
           the visible mark sitting inset to the right of where the hero
           heading starts, instead of sharing its left edge. Cropped that
           margin away here with an overflow:hidden window + an oversized,
           shifted <img>, rather than touching the shared logo2.png file
           itself (also used by the sidebar dark-mode logo, the mobile pill
           logo, and the loader — none of which have this alignment
           problem, so they're left reading the original file unchanged). */
        .logo-wrap {
            position:relative; z-index:2;
            animation:fromLeft .7s var(--ease) .2s both;
            overflow: hidden;
            height: 160px;
            width: auto;
            max-width: 600px;
            aspect-ratio: 1125 / 774; /* logo2.png's content-only bounding box */
            /* .brand-overlay is a column flex container, so the default
               align-items:stretch overrides width:auto and stretches this
               box to the panel's full width — breaking the aspect-ratio
               crop entirely. align-self opts this item out of that stretch. */
            align-self: flex-start;
            flex-shrink: 0;
        }
        @keyframes fromLeft { from{opacity:0;transform:translateX(-20px)} to{opacity:1;transform:none} }

        .logo-wrap img {
            position: absolute;
            left: -30.23%;
            top: -6.46%;
            width: 160.36%;
            max-width: none;
            display: block;
        }

        /* ── Hero copy — two variants cross-fade in place via CSS grid
               stacking (grid-area overlap), so switching text never causes
               a layout jump. Logo, description and stats are shared and
               never swap. ── */
        .hero-content {
            max-width:520px;
            margin-top:32px;
        }

        .hero-copy-wrap {
            position:relative; z-index:2;
            display:grid;
            animation:fromLeft .7s var(--ease) .3s both;
        }
        .hero-copy {
            grid-area:1 / 1;
        }
        /* Container-level visibility is a hard, untransitioned toggle —
           JS times it to hide the outgoing set (its kicker-bar included)
           only once its words have fully slid off, and reveal the incoming
           set right as its words start entering. All the visible motion
           comes from the per-word slide below, not from this. */
        .hero-copy.hero-hidden { opacity:0; pointer-events:none; }

        .kicker {
            display:flex; align-items:center; gap:12px;
            margin-bottom:20px;
        }
        .kicker-bar { width:34px; height:2px; background:var(--red); flex-shrink:0; }
        .kicker-slot { display:inline-block; overflow:hidden; }
        .kicker-txt {
            display:inline-block;
            font-size:.68rem; font-weight:600;
            letter-spacing:.26em; text-transform:uppercase; color:var(--red);
        }

        .hero-h {
            font-family:var(--f-disp);
            font-size:clamp(3.6rem,5.5vw,6.4rem);
            line-height:.88; letter-spacing:.01em; color:var(--white);
        }
        .hero-h .c-red     { color:var(--red); }
        .hero-h .c-outline {
            -webkit-text-stroke:1.5px rgba(255,255,255,.2);
            color:transparent;
        }

        /* ── Word-slot stagger animation ──
           Each word/kicker-label sits in an overflow:hidden slot. Default
           (unset) state is "waiting below" — every word, from either the
           login or register set, rests there until JS marks it .is-visible.
           Exiting words get .is-leaving instead, which slides them up and
           out. Because the "waiting" state is always below regardless of
           which direction the switch is going, both directions animate
           identically: outgoing always slides up-and-out, incoming always
           slides up-from-below. Plays even with the system's "reduce
           motion" switched on — it's a short, gentle text slide. */
        .hl-slot { display:block; overflow:hidden; }
        .hl-word {
            display:inline-block;
            transform:translateY(100%);
            opacity:0;
            transition:transform .5s cubic-bezier(.22,1,.36,1), opacity .5s cubic-bezier(.22,1,.36,1);
            transition-delay:calc(var(--i, 0) * 90ms);
        }
        .hl-word.is-visible {
            transform:translateY(0);
            opacity:1;
            transition:transform .5s cubic-bezier(.22,1,.36,1), opacity .5s cubic-bezier(.22,1,.36,1);
            transition-delay:calc(var(--i, 0) * 90ms);
        }
        .hl-word.is-leaving {
            transform:translateY(-100%);
            opacity:0;
            transition:transform .35s cubic-bezier(.55,0,1,.45), opacity .35s cubic-bezier(.55,0,1,.45);
            transition-delay:calc(var(--i, 0) * 60ms);
        }
        @media (max-width:992px) {
            .hl-word, .hl-word.is-visible, .hl-word.is-leaving { transition:none !important; }
        }

        .hero-p {
            position:relative; z-index:2;
            margin-top:20px;
            font-size:.9rem; font-weight:300;
            color:rgba(255,255,255,.38); line-height:1.75; max-width:300px;
            animation:fromLeft .7s var(--ease) .35s both;
        }

        /* ── Stats ── */
        .stats {
            position:relative; z-index:2;
            display:grid;
            grid-template-columns:repeat(3, 1fr);
            align-items:start;
            max-width:520px;
            animation:fromLeft .7s var(--ease) .4s both;
        }
        .stat {
            padding-top:20px;
            border-top:1px solid var(--border-p);
            display:flex; flex-direction:column; gap:4px;
        }
        .stat + .stat { padding-left:28px; border-left:1px solid var(--border-p); margin-left:28px; }
        .stat-n { font-family:var(--f-disp); font-size:2.3rem; color:var(--white); line-height:1; }
        .stat-n span { color:var(--red); }
        .stat-l { font-size:.67rem; font-weight:600; letter-spacing:.18em; text-transform:uppercase; color:rgba(255,255,255,.28); }

        /* ═══════════════════════════════════════
           FORM PANELS — login sits on the right, registration on the
           left, both fixed in place. Only the brand overlay moves; these
           fade + slightly slide when switching between them.
        ═══════════════════════════════════════ */
        .form-panel-login,
        .form-panel-register {
            position:absolute; top:0; height:100%;
            width:50%;
            background:var(--surface);
            display:flex; align-items:center; justify-content:center;
            padding:44px 32px; overflow-y:auto;
        }
        .form-panel-login::before,
        .form-panel-register::before {
            content:''; position:absolute; inset:0; pointer-events:none;
            background-image:radial-gradient(circle, rgba(0,0,0,.06) 1px, transparent 1px);
            background-size:28px 28px;
        }

        /* Scrollbar hidden entirely — it sat right beside the red diagonal
           edge and looked cluttered. Scrolling itself still works (this
           only hides the bar, overflow-y:auto is untouched). */
        .form-panel-register { scrollbar-width:none; }
        .form-panel-register::-webkit-scrollbar { display:none; }

        .form-panel-login    { right:0; }
        .form-panel-register { left:0; }

        /* The registration wizard's content can run taller than the panel.
           align-items:center on a scrolling flex container clips whatever
           overflows ABOVE center (scrollTop can't go negative) — that's why
           the heading/overline were getting cut off. Login's content is
           short enough that this never showed up, so it keeps centering
           unchanged; register instead top-aligns so everything stays
           reachable no matter how tall the active step is. */
        .form-panel-register { align-items:flex-start; }
        .form-panel-register .form-wrap { padding-top:8px; padding-bottom:40px; }

        /* Each rule below carries its OWN transition timing rather than a
           shared one, because a CSS transition always uses whichever
           transition-duration/delay is declared on the rule matching the
           TARGET state — so "becoming visible" (entrance: slower, delayed
           so it lands as the panel clears) and "becoming hidden" (exit:
           quick, immediate) need to be specified separately, per state,
           for both login and register. */
        .form-panel-login {
            opacity:1; transform:translateX(0);
            transition:opacity .4s ease, transform .4s ease;
            transition-delay:.4s;
        }
        .form-panel-register {
            opacity:0; transform:translateX(-20px); pointer-events:none;
            transition:opacity .3s ease, transform .3s ease;
        }
        .auth-shell.register-mode .form-panel-login {
            opacity:0; transform:translateX(20px); pointer-events:none;
            transition:opacity .3s ease, transform .3s ease;
        }
        .auth-shell.register-mode .form-panel-register {
            opacity:1; transform:translateX(0); pointer-events:auto;
            transition:opacity .4s ease, transform .4s ease;
            transition-delay:.4s;
        }

        .form-wrap {
            position:relative; z-index:1;
            width:100%; max-width:440px;
            animation:fromBottom .7s var(--ease) .15s both;
        }
        @keyframes fromBottom { from{opacity:0;transform:translateY(26px)} to{opacity:1;transform:none} }

        /* Mobile brand banner — only shows when the brand panel is hidden
           (<992px): the dark logo panel shrunk to a card above the form,
           so phones still get the JC look instead of a plain grey form. */
        .m-logo {
            display:none; position:relative; overflow:hidden;
            margin-bottom:28px; padding:22px 22px 18px; border-radius:20px;
            background:
                radial-gradient(260px 160px at 100% 0%, rgba(220,53,69,.38), transparent 70%),
                radial-gradient(200px 120px at 0% 100%, rgba(220,53,69,.14), transparent 70%),
                #0d0d0d;
            box-shadow:0 18px 40px -22px rgba(13,13,13,.6);
        }
        .m-logo img { width:170px; display:block; }
        .m-kicker {
            display:flex; align-items:center; gap:10px; margin-top:8px;
            font-size:.64rem; font-weight:600; letter-spacing:.24em; text-transform:uppercase;
            color:rgba(255,255,255,.62);
        }
        .m-kicker::before { content:''; width:22px; height:2px; border-radius:2px; background:var(--red); }
        .m-back {
            position:absolute; top:14px; right:14px; display:inline-flex; align-items:center; gap:6px;
            padding:6px 11px; border-radius:999px; border:1px solid rgba(255,255,255,.18);
            font-size:.72rem; font-weight:500; color:rgba(255,255,255,.75); text-decoration:none;
            transition:background var(--t), color var(--t), border-color var(--t);
        }
        .m-back:hover { background:var(--red); border-color:var(--red); color:var(--white); }
        .m-back i { font-size:.62rem; }

        /* Desktop: always-visible way back to the website (the top menu hides itself) */
        .back-site {
            position:fixed; top:22px; right:24px; z-index:600;
            display:inline-flex; align-items:center; gap:8px; padding:9px 16px; border-radius:999px;
            background:rgba(13,13,13,.88); color:var(--white); text-decoration:none;
            font-size:.8rem; font-weight:500; border:1px solid rgba(255,255,255,.12);
            box-shadow:0 6px 20px rgba(0,0,0,.18);
            opacity:0; animation:fadeIn .5s var(--ease) .4s forwards;
            transition:background var(--t), transform var(--t);
        }
        .back-site:hover { background:var(--red); transform:translateX(-2px); }
        .back-site i { font-size:.72rem; }

        /* ── Form header ── */
        .fhead { margin-bottom:30px; }

        .overline {
            display:flex; align-items:center; gap:8px; margin-bottom:12px; margin-top: 10px;
        }
        .overline-dot {
            width:7px; height:7px; background:var(--red); border-radius:50%;
            animation:blink 2.8s ease-in-out infinite;
        }
        @keyframes blink { 0%,100%{opacity:1} 50%{opacity:.2} }
        .overline-txt {
            font-size:.67rem; font-weight:600;
            letter-spacing:.22em; text-transform:uppercase; color:var(--red);
        }

        .f-title {
            font-family:var(--f-disp);
            font-size:3.2rem; letter-spacing:.02em; color:var(--ink); line-height:.92;
        }
        .f-sub {
            margin-top:10px; font-size:.88rem;
            font-weight:300; color:var(--muted-form); line-height:1.6;
        }

        /* ── Alerts ── */
        .alert {
            display:flex; align-items:flex-start; gap:10px;
            padding:13px 15px; border-radius:11px;
            margin-bottom:22px; font-size:.86rem; line-height:1.5;
            animation:alertIn .3s var(--ease);
        }
        @keyframes alertIn { from{opacity:0;transform:translateY(-6px)} to{opacity:1;transform:none} }
        .alert i { flex-shrink:0; margin-top:2px; }
        .alert-success { background:#edfaf3; color:#1a6641; border:1px solid #b6e8cf; }
        .alert-danger  { background:#fff1f3; color:#9b1c2e; border:1px solid #f8bcc8; }

        /* ── Fields (shared login + registration input style) ── */
        .field { margin-bottom:18px; }
        .field-top {
            display:flex; justify-content:space-between; align-items:center;
            margin-bottom:8px;
        }
        .field-top label { font-size:.8rem; font-weight:600; color:var(--ink); letter-spacing:.02em; }
        .field-top a {
            font-size:.78rem; color:var(--red); text-decoration:none;
            font-weight:500; transition:opacity var(--t);
        }
        .field-top a:hover { opacity:.7; text-decoration:underline; }

        .ip { position:relative; display:flex; align-items:center; }
        .ip-ic {
            position:absolute; left:0; width:46px; height:100%;
            display:flex; align-items:center; justify-content:center;
            color:#c2c2d0; font-size:.88rem; pointer-events:none;
            transition:color var(--t); z-index:1;
        }
        .ip input, .ip select {
            width:100%; height:48px; padding:0 14px 0 42px;
            background:var(--white);
            border:1.5px solid var(--border-l);
            border-radius:12px;
            font-size:.9rem; font-family:var(--f-body); font-weight:400; color:var(--ink);
            transition:border-color var(--t), box-shadow var(--t);
            appearance: none;
            -webkit-appearance:none;
        }
        .ip select {
            background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath d='M1 1l5 5 5-5' stroke='%23999' stroke-width='1.5' fill='none' stroke-linecap='round'/%3E%3C/svg%3E");
            background-repeat:no-repeat;
            background-position:right 14px center;
            padding-right:36px;
            cursor:pointer;
        }
        .ip input::placeholder { color:#c4c4d4; font-weight:300; }
        .ip input:focus, .ip select:focus { outline:none; border-color:var(--red); box-shadow:0 0 0 4px var(--red-glow); }
        .ip:focus-within .ip-ic { color:var(--red); }
        .ip.has-t input { padding-right:46px; }

        /* Registration-only input refinements — scoped so the login form's
           inputs (same .ip/.ip-ic classes) are completely unaffected. */
        .form-panel-register .ip-ic { width:44px; justify-content:flex-start; padding-left:16px; }
        .form-panel-register .ip input,
        .form-panel-register .ip select {
            padding-left:44px; border-radius:10px; border:1px solid #e5e7eb;
        }
        .form-panel-register .ip input:focus,
        .form-panel-register .ip select:focus {
            border-color:var(--red); box-shadow:0 0 0 3px rgba(220,53,69,.12);
        }
        .form-panel-register .plain-box { border-radius:10px; border:1px solid #e5e7eb; }

        .pw-btn {
            position:absolute; right:2px;
            background:none; border:none; cursor:pointer;
            width:44px; height:calc(100% - 4px);
            display:flex; align-items:center; justify-content:center;
            color:#c2c2d0; font-size:.88rem;
            border-radius:10px;
            transition:color var(--t), background var(--t);
        }
        .pw-btn:hover { color:var(--red); background:var(--red-faint); }
        .pw-btn:focus { outline:none; }

        /* Plain bordered box for fields with no natural icon (textareas) */
        .plain-box {
            width:100%; padding:14px;
            background:var(--white);
            border:1.5px solid var(--border-l); border-radius:12px;
            font-size:.9rem; font-family:var(--f-body); color:var(--ink);
            resize:vertical; min-height:100px; line-height:1.5;
            transition:border-color var(--t), box-shadow var(--t);
        }
        .plain-box:focus { outline:none; border-color:var(--red); box-shadow:0 0 0 4px var(--red-glow); }
        .plain-box::placeholder { color:#c4c4d4; font-weight:300; }

        /* ── Google sign-in button (custom-styled overlay over Google's real,
               invisible button so alignment/spacing is fully ours) ── */
        .g-btn-wrap { position:relative; height:48px; margin-bottom:18px; }
        /* Match the divider's own 20px gap below it — scoped to register so
           login's spacing stays exactly as it was. */
        .form-panel-register .g-btn-wrap { margin-bottom:20px; }
        /* Login: Google sits under the form, between the "or" divider and the
           sign-up divider — the dividers carry the spacing. */
        .form-panel-login .g-btn-wrap { margin-bottom:0; }
        .form-panel-login .divider-or { margin:20px 0 16px; }
        .g-btn-visual {
            position:absolute; inset:0;
            display:flex; align-items:center; justify-content:center; gap:10px;
            background:var(--white); border:1.5px solid var(--border-l); border-radius:12px;
            font-family:var(--f-body); font-size:.88rem; font-weight:600; color:var(--ink);
            pointer-events:none; transition:border-color var(--t), box-shadow var(--t);
        }
        .g-btn-wrap:hover .g-btn-visual { border-color:#c2c2d0; box-shadow:0 2px 12px rgba(0,0,0,.06); }
        .g-btn-wrap [id^="googleBtnContainer"] {
            position:absolute; inset:0; width:100%; height:100%;
            overflow:hidden; opacity:.01;
        }

        /* ── Remember row ── */
        .rem-row { display:flex; align-items:center; gap:9px; margin-bottom:24px; }
        .chk {
            appearance:none; -webkit-appearance:none;
            width:17px; height:17px; flex-shrink:0;
            border:1.5px solid var(--border-l); border-radius:5px;
            background:var(--white); cursor:pointer; position:relative;
            transition:border-color var(--t), background var(--t);
        }
        .chk:checked { background:var(--red); border-color:var(--red); }
        .chk:checked::after {
            content:''; position:absolute;
            top:2px; left:5px; width:5px; height:9px;
            border:2px solid white; border-left:0; border-top:0;
            transform:rotate(45deg);
        }
        .chk-lbl { font-size:.83rem; color:var(--muted-form); cursor:pointer; user-select:none; }
        /* "Trust this device" on the 2FA code screen */
        .trust-row { align-items:flex-start; margin:2px 0 22px; cursor:pointer; }
        .trust-row .chk { margin-top:2px; }
        .trust-row .chk:focus-visible { outline:3px solid var(--red-glow); outline-offset:2px; }
        .trust-row .chk-lbl { color:var(--ink); font-weight:500; }
        .trust-hint { display:block; margin-top:2px; font-size:.74rem; font-weight:400; color:var(--muted-form); line-height:1.45; }

        /* ── Submit ── */
        .submit {
            width:100%; padding:15px;
            background:var(--red); color:var(--white); border:none;
            border-radius:12px;
            font-family:var(--f-disp); font-size:1.3rem; letter-spacing:.14em;
            cursor:pointer; position:relative; overflow:hidden;
            display:flex; align-items:center; justify-content:center; gap:12px;
            transition:background var(--t), transform var(--t), box-shadow var(--t);
        }
        .submit::before {
            content:''; position:absolute; inset:0;
            background:linear-gradient(130deg, rgba(255,255,255,.13) 0%, transparent 55%);
            pointer-events:none;
        }
        .submit:hover { background:var(--red-dark); transform:translateY(-2px); box-shadow:0 14px 40px rgba(220,53,69,.38); }
        .submit:active { transform:none; box-shadow:none; }
        .submit:focus { outline:3px solid var(--red-glow); outline-offset:3px; }
        .submit:disabled { opacity:.6; cursor:default; transform:none; box-shadow:none; }
        .s-arrow { transition:transform var(--t); }
        .submit:hover .s-arrow { transform:translateX(5px); }

        /* ── Back (ghost) button for wizard steps ── */
        .form-back {
            display:inline-flex; align-items:center; gap:8px; flex-shrink:0;
            background:transparent; border:1.5px solid var(--border-l);
            border-radius:12px; padding:0 20px; height:52px;
            font-family:var(--f-body); font-weight:600; font-size:.85rem; color:var(--muted-form);
            cursor:pointer; transition:all var(--t); white-space:nowrap;
        }
        .form-back:hover { border-color:var(--red); color:var(--red); background:var(--red-faint); }
        .btn-row-reg { display:flex; gap:12px; margin-top:28px; }
        .btn-row-reg .submit { flex:1; }

        /* ── Divider ── */
        .divider { display:flex; align-items:center; gap:14px; margin:22px 0; }
        .div-line { flex:1; height:1px; background:var(--border-l); }
        .div-txt { font-size:.72rem; color:var(--muted-form); letter-spacing:.12em; white-space:nowrap; }

        /* ── Signup / Signin outline links ── */
        .signup {
            display:block; width:100%; padding:14px;
            background:transparent; border:1.5px solid var(--border-l);
            border-radius:12px; text-align:center; text-decoration:none;
            font-family:var(--f-body); font-size:.88rem; font-weight:600; color:var(--ink);
            transition:border-color var(--t), color var(--t), background var(--t);
        }
        .signup:hover { border-color:var(--red); color:var(--red); background:var(--red-faint); }

        /* ═══════════════════════════════════════
           REGISTRATION WIZARD — ported from the old standalone
           register.php. Field names/ids/validation are untouched; only
           the surrounding chrome is restyled to match the login form
           (see the token aliases above and the .ip/.plain-box rules).
        ═══════════════════════════════════════ */
        .field-grid {
            display:grid;
            grid-template-columns:1fr 1fr;
            gap:20px 16px;
            margin-bottom:0;
        }
        .field-grid.cols-1 { grid-template-columns:1fr; }
        .field-span { grid-column:span 2; }
        .referral-other { margin-top:8px; }
        .goal-other { margin-top:10px; }   /* Primary Fitness Goal → Others: "Type your fitness goal" */

        .form-group { display:flex; flex-direction:column; margin-bottom:20px; }
        .field-grid .form-group { margin-bottom:0; }

        .form-group label {
            font-size:.76rem; font-weight:600; letter-spacing:.03em;
            text-transform:uppercase; color:var(--ink);
            margin-bottom:6px;
        }
        .form-group label .req { color:var(--red); margin-left:2px; }

        .field-hint, .field-error { margin-top:6px; }
        .field-hint:empty, .field-error:empty { margin-top:0; }
        .field-hint { font-size:.73rem; color:var(--muted-form); }
        .field-hint--warn { color:#8A5A00; }
        .field-error { font-size:.73rem; color:var(--red); }

        input.is-invalid, select.is-invalid { border-color:var(--red) !important; box-shadow:0 0 0 3px rgba(220,53,69,.08) !important; }

        /* Step 5: membership plans as cards (radios named plan_id). The .form-group label
           rule above (small caps) must not reach the cards, which are labels too. */
        .plan-group-title { font-size:.7rem; font-weight:600; letter-spacing:.08em; text-transform:uppercase; color:var(--muted-form); margin:2px 0 8px; }
        .plan-group-title i { color:var(--red); margin-right:4px; }
        .plan-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(190px, 1fr)); gap:10px; }
        .plan-grid + .plan-group-title { margin-top:16px; }
        .form-group label.plan-card {
            position:relative; display:flex; flex-direction:column; gap:2px; margin:0;
            padding:13px 15px; border:1.5px solid #e5e7eb; border-radius:12px; background:var(--white);
            font-size:inherit; font-weight:400; letter-spacing:normal; text-transform:none; color:var(--ink);
            cursor:pointer; transition:border-color var(--t), box-shadow var(--t), background var(--t);
        }
        .form-group label.plan-card:hover { border-color:#cfd4da; }
        .plan-card input { position:absolute; opacity:0; width:0; height:0; pointer-events:none; }
        .form-group label.plan-card.is-checked { border-color:var(--red); background:var(--red-faint); box-shadow:0 0 0 3px var(--red-glow); }
        .plan-card:has(input:focus-visible) { outline:2px solid var(--red); outline-offset:2px; }
        .plan-top { display:flex; align-items:center; gap:6px; margin-bottom:6px; }
        .plan-tier, .plan-offer { font-size:.64rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; padding:3px 8px; border-radius:100px; line-height:1.2; }
        .plan-tier { background:var(--surface); color:var(--muted-form); }
        .plan-tier.is-premium { background:#FFF4D6; color:#8A5A00; }
        .plan-tier i { margin-right:4px; font-size:.6rem; }
        .plan-offer { background:var(--red); color:#fff; }
        .plan-check { margin-left:auto; font-size:1.05rem; color:#d6dae0; transition:color var(--t); }
        .plan-card.is-checked .plan-check { color:var(--red); }
        .plan-name { font-weight:600; font-size:.9rem; line-height:1.3; }
        .plan-price { font-weight:700; font-size:1.2rem; line-height:1.3; }
        .plan-price small { font-weight:500; font-size:.74rem; color:var(--muted-form); }
        .plan-sub { font-size:.74rem; color:var(--muted-form); line-height:1.4; }
        .plan-choice.is-invalid label.plan-card { border-color:rgba(220,53,69,.45); }
        .plan-none { margin:0; padding:12px 14px; border:1px dashed var(--border-l); border-radius:10px; font-size:.82rem; color:var(--muted-form); }
        .plan-fees { margin:10px 0 0; font-size:.76rem; color:var(--muted-form); line-height:1.45; }
        .plan-fees i { color:var(--red); margin-right:4px; }

        /* Section headings inside a step (Step 2: About you / Body & health / …) */
        .reg-section {
            display:flex; align-items:center; gap:10px;
            margin:26px 0 14px; padding-top:22px; border-top:1px solid var(--border-l);
        }
        .form-step > .reg-section:first-child { margin-top:0; padding-top:0; border-top:0; }
        .reg-section-ic {
            width:30px; height:30px; border-radius:9px; flex-shrink:0;
            display:flex; align-items:center; justify-content:center;
            background:rgba(220,53,69,.1); color:var(--red); font-size:.8rem;
        }
        .reg-section-title { font-size:.8rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:var(--ink); }
        .reg-section-sub { font-size:.72rem; color:var(--muted-form); margin-top:1px; }

        /* Height / weight: label row with a unit switch, unit-aware inputs, live conversion */
        .mz-head { display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:6px; }
        .form-group .mz-head > label { margin-bottom:0; }
        .unit-seg {
            display:inline-flex; padding:2px; flex-shrink:0;
            background:var(--surface); border:1px solid #e5e7eb; border-radius:100px;
        }
        .form-group .unit-seg label {
            position:relative; margin:0; cursor:pointer;
            font-size:.7rem; font-weight:600; letter-spacing:0; text-transform:none; color:var(--muted-form);
        }
        .unit-seg input { position:absolute; opacity:0; width:0; height:0; }
        .unit-seg span { display:block; padding:3px 10px; border-radius:100px; white-space:nowrap; transition:background var(--t), color var(--t), box-shadow var(--t); }
        .unit-seg label:hover span { color:var(--ink); }
        .unit-seg input:checked + span { background:var(--white); color:var(--red); box-shadow:0 1px 3px rgba(0,0,0,.12); }
        .unit-seg input:focus-visible + span { outline:2px solid var(--red); outline-offset:1px; }

        .mz-pane[hidden] { display:none; }
        .mz-ftin { display:grid; grid-template-columns:1fr 1fr; gap:8px; }
        .form-panel-register .mz-ftin .ip select { padding-left:40px; padding-right:28px; background-position:right 11px center; }
        .form-panel-register .mz-ftin .ip.ip-bare select { padding-left:14px; }
        .ip-unit {
            position:absolute; right:14px; pointer-events:none;
            font-size:.8rem; font-weight:600; color:var(--muted-form);
        }
        .form-panel-register .ip:has(.ip-unit) input { padding-right:44px; }
        .mz-conv { display:flex; align-items:center; gap:6px; min-height:1.1em; }
        .mz-conv i { display:none; font-size:.66rem; color:var(--red); }
        .mz-conv.has-val i { display:inline-block; }
        .mz-conv.has-val span { color:var(--ink); font-weight:600; }

        /* BMI read-out (appears once height and weight are both filled in) */
        .bmi-card { padding:14px 16px; border:1px solid #e5e7eb; border-radius:12px; background:var(--surface); }
        .bmi-card[hidden] { display:none; }
        .bmi-top { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
        .bmi-label { font-size:.7rem; font-weight:700; letter-spacing:.08em; color:var(--muted-form); }
        .bmi-value { font-family:var(--f-disp); font-size:1.9rem; line-height:1; letter-spacing:.02em; color:var(--ink); }
        .bmi-cat { font-size:.7rem; font-weight:600; padding:3px 10px; border-radius:100px; }
        .bmi-cat:empty { display:none; }
        .bmi-cat[data-cat="under"]   { background:#e8f1fd; color:#1d5fbf; }
        .bmi-cat[data-cat="healthy"] { background:#e7f6ee; color:#1a6641; }
        .bmi-cat[data-cat="over"]    { background:#fdf1e3; color:#8a5a00; }
        .bmi-cat[data-cat="obese"]   { background:#fdecee; color:#9b1c2e; }
        .bmi-gauge-wrap[hidden] { display:none; }
        .bmi-gauge {
            position:relative; height:8px; margin:14px 0 4px; border-radius:100px;
            /* 15–40 BMI across the bar: 18.5 → 14%, 25 → 40%, 30 → 60% */
            background:linear-gradient(to right, #8ab8ef 0 14%, #4cc38a 14% 40%, #f0b04a 40% 60%, #e8707d 60% 100%);
        }
        .bmi-marker {
            position:absolute; top:50%; left:var(--pos, 0%);
            width:16px; height:16px; border-radius:50%;
            background:var(--white); border:3px solid var(--ink);
            transform:translate(-50%, -50%); transition:left .35s var(--ease);
        }
        .bmi-scale { position:relative; height:14px; font-size:.64rem; color:#9ca3af; }
        .bmi-scale span { position:absolute; transform:translateX(-50%); }
        .bmi-note { margin-top:6px; font-size:.72rem; color:var(--muted-form); }

        /* Show one wizard step at a time — this rule was missing, which is
           why every step rendered stacked on top of each other. */
        .form-step { display:none; }
        .form-step.active { display:flex; flex-direction:column; }
        .form-step.active.step-enter-fwd  { animation:stepInFromRight .32s ease both; }
        .form-step.active.step-enter-back { animation:stepInFromLeft .32s ease both; }
        @keyframes stepInFromRight { from{opacity:0;transform:translateX(24px)} to{opacity:1;transform:none} }
        @keyframes stepInFromLeft  { from{opacity:0;transform:translateX(-24px)} to{opacity:1;transform:none} }

        /* Step progress indicator */
        .step-progress { width:100%; margin-bottom:24px; }
        .step-progress-track { display:flex; justify-content:space-between; position:relative; }
        .step-node {
            display:flex; flex-direction:column; align-items:center; gap:6px;
            position:relative; flex:1;
            /* No z-index here (stays auto) on purpose — giving every node
               its own stacking context (via position + z-index together)
               made whichever node comes LATER in source order paint its
               entire subtree — connector line included — on top of the
               PREVIOUS node's circle, regardless of the circle's own
               higher z-index relative to its own connector. Leaving this
               at z-index:auto keeps all nodes' circles and connectors in
               one flat stacking order, so a single circle-above-connector
               rule (below) applies globally instead of per-node. */
        }
        /* Connector segment leading INTO this node from the previous one —
           colored per-segment so the filled portion can turn red
           independently of the segments still ahead. */
        .step-node:not(:first-child)::before {
            content:''; position:absolute; top:16px; right:50%; width:100%; height:2px;
            background:var(--border-l); z-index:0;
        }
        .step-node.is-done:not(:first-child)::before,
        .step-node.is-active:not(:first-child)::before {
            background:var(--red);
        }
        .step-node-circle {
            width:32px; height:32px; border-radius:50%;
            background:var(--white); border:2px solid var(--border-l);
            display:flex; align-items:center; justify-content:center;
            line-height:1;
            font-size:.76rem; font-weight:700; color:#9ca3af;
            position:relative; z-index:1;
            transition:background var(--t), border-color var(--t), color var(--t);
        }
        .step-node-label {
            font-size:10px; font-weight:600; letter-spacing:.03em; text-transform:uppercase;
            color:#9ca3af; text-align:center; transition:color var(--t);
        }
        .step-node.is-active .step-node-circle { background:var(--red); border-color:var(--red); color:var(--white); }
        .step-node.is-active .step-node-label   { color:var(--ink); }
        .step-node.is-done .step-node-circle    { background:var(--red); border-color:var(--red); color:var(--white); }
        .step-node.is-done .step-node-label     { color:var(--muted-form); }
        .step-progress-text {
            text-align:center; font-size:.72rem; color:var(--muted-form);
            margin-top:10px; letter-spacing:.04em;
        }
        .step-node-label { max-width:100%; overflow-wrap:anywhere; }

        /* Contract steps: guardian consent, PARQ, Terms & Risk and Release */
        .guardian-box { margin-top:18px; padding:16px; border:1px solid var(--border-l); border-left:3px solid var(--red); border-radius:var(--radius); background:var(--surface); }
        .guardian-title { font-weight:700; font-size:.85rem; margin-bottom:8px; color:var(--ink); }
        .guardian-title i { color:var(--red); margin-right:4px; }
        .guardian-text { font-size:.78rem; line-height:1.5; color:var(--muted-form); margin:0 0 8px; }
        ul.guardian-text { padding-left:18px; }
        .parq-intro, .parq-note { font-size:.8rem; line-height:1.55; color:var(--muted-form); margin:0 0 14px; }
        .parq-note em { display:block; margin-top:4px; }
        .parq-q { padding:12px 0; border-bottom:1px solid var(--border-l); }
        .parq-q-text { font-size:.85rem; line-height:1.45; color:var(--ink); margin-bottom:8px; }
        .parq-yes-notice { margin-top:14px; }
        .tc-head { font-weight:700; font-size:.85rem; letter-spacing:.02em; color:var(--ink); margin:4px 0 10px; }
        .tc-head span { font-weight:500; font-size:.72rem; color:var(--muted-form); margin-left:6px; }
        .tc-item { display:flex; gap:10px; align-items:flex-start; padding:10px 0; border-bottom:1px solid var(--border-l); font-size:.78rem; line-height:1.5; color:var(--ink); cursor:pointer; }
        .tc-item input { margin-top:3px; flex-shrink:0; accent-color:var(--red); width:16px; height:16px; }
        /* "Mark all" above the T&C items: ticked when all are, a dash when only some are */
        .tc-all { display:flex; align-items:center; gap:10px; margin:0 0 2px; padding:11px 14px; border:1px solid var(--border-l); border-radius:var(--radius); background:var(--surface); font-size:.8rem; line-height:1.4; color:var(--ink); cursor:pointer; user-select:none; transition:border-color var(--t); }
        .tc-all:hover { border-color:rgba(220,53,69,.4); }
        .tc-all input { flex-shrink:0; accent-color:var(--red); width:18px; height:18px; margin:0; cursor:pointer; }
        .tc-all-text { flex:1; min-width:0; }
        .tc-all-count { flex-shrink:0; font-size:.72rem; font-weight:600; color:var(--muted-form); font-variant-numeric:tabular-nums; white-space:nowrap; }
        .tc-all:has(input:checked) { border-color:var(--red); }
        .tc-all:has(input:checked) .tc-all-count { color:var(--red); }
        .risk-text { max-height:220px; overflow-y:auto; padding:12px 14px; border:1px solid var(--border-l); border-radius:var(--radius); background:var(--surface); margin-bottom:8px; }
        .risk-text p { font-size:.76rem; line-height:1.5; color:var(--muted-form); margin:0 0 8px; }

        /* Password requirements box (assets/css/jc-password.css) in the sign-up's look */
        .form-panel-register .jc-pwr { margin-top:0; border-radius:10px; border-color:#e5e7eb; background:var(--surface); color:var(--ink); font-family:var(--f-body); }

        /* Radio & Checkbox pill groups */
        .radio-group, .check-group { display:flex; flex-wrap:wrap; gap:8px; margin-top:2px; }
        .radio-pill, .check-pill {
            display:flex; align-items:center; justify-content:center; gap:8px;
            min-height:40px; padding:0 16px; border:1.5px solid var(--border-l); border-radius:100px;
            cursor:pointer; font-size:.85rem; font-weight:500; color:var(--muted-form);
            transition:all var(--t); user-select:none; box-sizing:border-box;
        }
        .radio-pill:hover, .check-pill:hover { border-color:rgba(220,53,69,.4); }
        .radio-pill:has(input:checked), .check-pill:has(input:checked) {
            border-color:var(--red); background:var(--red); color:var(--white);
        }
        .radio-pill input, .check-pill input { position:absolute; opacity:0; width:0; height:0; }

        /* Terms row */
        .terms-row {
            display:flex; align-items:flex-start; gap:12px; padding:16px;
            background:var(--surface); border-radius:12px; margin-bottom:8px; cursor:pointer;
        }
        .terms-row input[type="checkbox"] {
            width:18px; height:18px; min-width:18px; accent-color:var(--red);
            margin-top:2px; cursor:pointer;
        }
        .terms-row label {
            font-size:.85rem; font-weight:400; text-transform:none; letter-spacing:0;
            color:var(--muted-form); cursor:pointer;
        }
        .terms-row label a, .legal-link {
            color:var(--ink); font-weight:600; text-decoration:underline; text-underline-offset:2px;
        }
        .legal-link { background:none; border:none; padding:0; font:inherit; cursor:pointer; }
        .legal-link:hover { color:var(--red); }

        /* Terms & Privacy modal */
        .legal-modal-backdrop {
            position:fixed; inset:0; background:rgba(33,37,41,.55);
            display:none; align-items:center; justify-content:center; padding:24px; z-index:10000;
        }
        .legal-modal-backdrop.active { display:flex; }
        .legal-modal {
            background:var(--white); border-radius:16px; width:100%; max-width:640px;
            max-height:min(720px, 88vh); display:flex; flex-direction:column;
            box-shadow:0 24px 64px rgba(0,0,0,.28); animation:legalModalIn .22s ease;
        }
        @keyframes legalModalIn { from{opacity:0;transform:translateY(12px) scale(.98)} to{opacity:1;transform:none} }
        .legal-modal-header {
            display:flex; align-items:center; justify-content:space-between;
            padding:20px 24px; border-bottom:1px solid var(--border-l);
        }
        .legal-modal-header h3 { font-family:var(--f-disp); font-size:1.6rem; letter-spacing:.02em; }
        .legal-modal-close {
            background:var(--surface); border:none; width:32px; height:32px; border-radius:50%;
            display:flex; align-items:center; justify-content:center; color:var(--muted-form);
            cursor:pointer; transition:background var(--t), color var(--t);
        }
        .legal-modal-close:hover { background:var(--border-l); color:var(--ink); }
        .legal-modal-body { padding:20px 24px; overflow-y:auto; font-size:.88rem; line-height:1.65; color:var(--muted-form); }
        .legal-modal-body h4 { font-family:var(--f-body); font-size:.95rem; font-weight:700; color:var(--ink); margin:20px 0 8px; }
        .legal-modal-body h4:first-child { margin-top:0; }
        .legal-modal-body p, .legal-modal-body ul { margin-bottom:10px; }
        .legal-modal-body ul { padding-left:20px; }
        .legal-modal-body li { margin-bottom:4px; }
        .legal-modal-updated { font-size:.73rem; color:#adb5bd; margin-bottom:16px; }
        .legal-modal-body a { color:var(--red); text-underline-offset:2px; }
        .legal-modal-footer { display:flex; justify-content:flex-end; gap:12px; padding:16px 24px; border-top:1px solid var(--border-l); }

        /* Registration email code — six single-digit boxes */
        .otp-body { text-align:center; }
        .otp-body strong { color:var(--ink); word-break:break-all; }
        .otp-icon {
            width:56px; height:56px; margin:2px auto 14px; border-radius:50%;
            display:flex; align-items:center; justify-content:center;
            background:var(--red-faint); color:var(--red); font-size:1.35rem;
        }
        .otp-boxes {
            display:grid; grid-template-columns:repeat(6, minmax(0, 52px));
            justify-content:center; gap:10px; margin:20px 0 4px;
        }
        /* Login 2FA: boxes span the field and stay white like the inputs around them */
        .otp-boxes--fill { grid-template-columns:repeat(6, minmax(0, 1fr)); margin:0; }
        .otp-boxes--fill .otp-box { background:var(--white); }
        .otp-box {
            width:100%; height:60px; padding:0;
            background:var(--surface); border:1.5px solid var(--border-l); border-radius:12px;
            font-family:var(--f-body); font-size:1.6rem; font-weight:600; color:var(--ink);
            font-variant-numeric:tabular-nums; text-align:center; caret-color:var(--red);
            transition:border-color var(--t), box-shadow var(--t), background var(--t), transform .15s var(--ease);
            -webkit-appearance:none; appearance:none;
        }
        .otp-box:focus { outline:none; background:var(--white); border-color:var(--red); box-shadow:0 0 0 4px var(--red-glow); }
        .otp-box.filled { background:var(--white); border-color:#adb5bd; }
        .otp-box.filled:focus { border-color:var(--red); }
        .otp-boxes.is-busy .otp-box { opacity:.6; }
        .otp-boxes.is-error { animation:otpShake .4s ease; }
        .otp-boxes.is-error .otp-box { border-color:var(--red); background:var(--red-faint); }
        .otp-boxes.is-success .otp-box { border-color:var(--green); background:rgba(25,135,84,.07); color:var(--green); }
        @keyframes otpShake { 0%,100%{transform:none} 20%,60%{transform:translateX(-6px)} 40%,80%{transform:translateX(6px)} }
        .otp-status { font-size:.8rem; min-height:1.3em; margin-top:8px !important; }
        .otp-resend { margin:4px 0 0 !important; font-size:.82rem; }
        .otp-resend .legal-link { color:var(--red); font-weight:600; text-decoration:none; }
        .otp-resend .legal-link:hover { text-decoration:underline; }
        .otp-resend--login { margin-top:18px !important; text-align:center; color:var(--muted-form); }
        .otp-resend--login .otp-alt-link { color:var(--muted-form); text-decoration:none; }
        .otp-resend--login .otp-alt-link:hover { color:var(--ink); text-decoration:underline; }
        @media (max-width:420px) {
            .otp-boxes { gap:6px; }
            .otp-box { height:52px; font-size:1.35rem; border-radius:10px; }
        }

        /* ── Sign-in code pop-up (#otpModal > #otpStep) ──
           Opens over the sign-in page (dimmed + blurred behind it) instead of
           replacing the form. Lives outside .auth-shell: the form panels use
           transform, which would trap a position:fixed child inside them. */
        .otp-modal {
            position:fixed; inset:0; z-index:9500;   /* above the auto-hide menu (9000), below the loader */
            display:flex; align-items:center; justify-content:center;
            padding:20px; overflow-y:auto;
            background:rgba(8,8,10,.62);
            backdrop-filter:blur(8px); -webkit-backdrop-filter:blur(8px);
            animation:otpFade .3s ease both;
        }
        .otp-modal[hidden] { display:none; }
        @keyframes otpFade { from { opacity:0; } to { opacity:1; } }
        .otp-step {
            position:relative; width:100%; max-width:460px; margin:auto;
            background:var(--surface); border-radius:24px; padding:38px 32px 26px;
            box-shadow:0 40px 90px rgba(0,0,0,.35), 0 0 0 1px rgba(255,255,255,.06);
            animation:modalPop .45s var(--ease) both;
        }
        .otp-step::before {   /* thin red accent along the top */
            content:''; position:absolute; top:0; left:32px; right:32px; height:3px; border-radius:0 0 3px 3px;
            background:linear-gradient(90deg, var(--red), rgba(220,53,69,.15));
        }
        .otp-close {
            position:absolute; top:14px; right:14px; width:36px; height:36px; border-radius:50%;
            display:flex; align-items:center; justify-content:center;
            border:none; background:#eceef1; color:var(--muted-form); cursor:pointer; font-size:.9rem;
            transition:background var(--t), color var(--t), transform var(--t);
        }
        .otp-close:hover { background:var(--red); color:var(--white); transform:rotate(90deg); }
        .otp-close:focus-visible { outline:3px solid var(--red-glow); outline-offset:2px; }
        .otp-hero { margin-bottom:24px; text-align:center; }
        .otp-hero .overline { justify-content:center; }
        .otp-hero .f-title { font-size:2.6rem; }
        .otp-mail {
            position:relative; width:62px; height:62px; margin:0 auto 18px;
            display:grid; place-items:center; border-radius:18px;
            background:linear-gradient(150deg, #262626, var(--ink) 70%); color:var(--white);
            box-shadow:0 14px 30px -10px rgba(13,13,13,.45);
            animation:otpFloat 3.4s ease-in-out infinite;
        }
        .otp-mail svg { width:30px; height:30px; }
        .otp-mail-dot {
            position:absolute; top:-6px; right:-6px; min-width:22px; height:22px; padding:0 6px;
            display:grid; place-items:center; border-radius:11px;
            background:var(--red); color:var(--white); font-size:.68rem; font-weight:700;
            box-shadow:0 0 0 3px var(--surface);
        }
        .otp-mail-dot::after {
            content:''; position:absolute; inset:0; border-radius:inherit;
            border:2px solid var(--red); animation:otpPing 2.2s var(--ease) infinite;
        }
        @keyframes otpFloat { 0%,100% { transform:translateY(0); } 50% { transform:translateY(-4px); } }
        @keyframes otpPing { 0% { opacity:.7; transform:scale(1); } 80%,100% { opacity:0; transform:scale(1.9); } }
        .otp-addr { color:var(--ink); font-weight:600; overflow-wrap:anywhere; }

        .otp-field { margin-bottom:16px; }
        .otp-field-top { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:10px; }
        .otp-field-top label { font-size:.8rem; font-weight:600; color:var(--ink); letter-spacing:.02em; }
        .otp-timer {
            display:inline-flex; align-items:center; gap:6px; padding:4px 10px; border-radius:999px;
            background:var(--white); border:1px solid var(--border-l);
            font-size:.74rem; color:var(--muted-form); font-variant-numeric:tabular-nums; white-space:nowrap;
            transition:color var(--t), border-color var(--t), background var(--t);
        }
        .otp-timer b { color:var(--ink); font-weight:600; }
        .otp-timer.is-low { color:#b45309; border-color:#f5d0a6; background:#fff8ef; }
        .otp-timer.is-low b { color:#b45309; }
        .otp-timer.is-out { color:var(--red); border-color:#f8bcc8; background:#fff1f3; }
        .otp-timer.is-out b { color:var(--red); }

        .otp-boxes--split { grid-template-columns:repeat(3, minmax(0,1fr)) 14px repeat(3, minmax(0,1fr)); gap:8px; }
        .otp-sep { align-self:center; justify-self:center; width:10px; height:2px; border-radius:2px; background:#ced4da; }
        .otp-step .otp-box { height:62px; font-size:1.8rem; border-radius:14px; }
        .otp-step .otp-box:not(.filled):not(:focus) { background:var(--white); }
        .otp-boxes.is-off .otp-box { opacity:.45; background:var(--surface) !important; cursor:not-allowed; }
        .otp-boxes.is-success .otp-box { transform:translateY(-2px); }
        .otp-msg {
            display:flex; align-items:flex-start; gap:7px; min-height:1.45em; margin-top:10px;
            font-size:.8rem; font-weight:500; line-height:1.45; color:var(--muted-form);
        }
        .otp-msg.is-error { color:var(--red); }
        .otp-msg.is-warn { color:#b45309; }
        .otp-msg.is-ok { color:var(--green); }
        .otp-msg.is-error::before, .otp-msg.is-warn::before, .otp-msg.is-ok::before {
            font-family:'Font Awesome 6 Free'; font-weight:900; font-size:.78rem; margin-top:1px;
        }
        .otp-msg.is-error::before { content:'\f06a'; }
        .otp-msg.is-warn::before { content:'\f017'; }
        .otp-msg.is-ok::before { content:'\f058'; }
        .otp-step .trust-row { margin:0 0 20px; }
        .otp-step .trust-row[hidden] { display:none; }
        .otp-step .submit.is-done, .otp-step .submit.is-done:disabled { background:var(--green); opacity:1; }
        .otp-timer.is-done { color:var(--green); border-color:#b6e8cf; background:#edfaf3; }
        .otp-timer.is-done b { color:var(--green); }

        .otp-mailapp {
            display:flex; align-items:center; justify-content:center; gap:10px;
            height:48px; margin-top:12px; border:1.5px solid var(--border-l); border-radius:12px;
            background:var(--white); color:var(--ink); text-decoration:none;
            font-size:.88rem; font-weight:600;
            transition:border-color var(--t), box-shadow var(--t), color var(--t);
        }
        .otp-mailapp[hidden] { display:none; }
        .otp-mailapp:hover { border-color:#c2c2d0; box-shadow:0 2px 12px rgba(0,0,0,.06); }
        .otp-mailapp:focus-visible { outline:3px solid var(--red-glow); outline-offset:2px; }
        .otp-mailapp .fa-envelope-open-text { color:var(--red); }
        .otp-mailapp .otp-ext { font-size:.68rem; color:var(--muted-form); }
        .otp-foot {
            display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px 16px;
            margin-top:20px; font-size:.82rem; color:var(--muted-form);
        }
        .otp-resend-form { display:inline-flex; align-items:center; gap:6px; margin:0; }
        .otp-link {
            padding:0; border:0; background:none; font:inherit; font-weight:700; color:var(--red);
            cursor:pointer; font-variant-numeric:tabular-nums;
        }
        .otp-link:hover:not(:disabled) { text-decoration:underline; text-underline-offset:3px; }
        .otp-link:disabled { color:var(--muted-form); font-weight:500; cursor:default; }
        .otp-link:focus-visible, .otp-switch:focus-visible { outline:3px solid var(--red-glow); outline-offset:3px; border-radius:4px; }
        .otp-switch { display:inline-flex; align-items:center; gap:7px; color:var(--muted-form); text-decoration:none; font-weight:500; }
        .otp-switch i { font-size:.72rem; }
        .otp-switch:hover { color:var(--ink); }
        .otp-tip {
            display:flex; align-items:flex-start; gap:9px; margin-top:16px; padding:11px 13px; border-radius:12px;
            background:rgba(13,13,13,.035); font-size:.76rem; line-height:1.5; color:var(--muted-form);
        }
        .otp-tip i { margin-top:3px; font-size:.75rem; }
        @media (max-width:480px) {
            .otp-modal { padding:12px; }
            .otp-step { padding:34px 18px 22px; border-radius:20px; }
            .otp-step::before { left:18px; right:18px; }
            .otp-hero .f-title { font-size:2.2rem; }
        }
        @media (max-width:420px) {
            .otp-boxes--split { grid-template-columns:repeat(3, minmax(0,1fr)) 10px repeat(3, minmax(0,1fr)); gap:6px; }
            .otp-step .otp-box { height:54px; font-size:1.5rem; border-radius:12px; }
            .otp-sep { width:7px; }
        }

        /* The sign-in panel scrolls when its content is taller than the screen:
           auto margins centre it only while it fits, so nothing gets cut off
           above the fold. */
        .form-panel-login { align-items:flex-start; }
        .form-panel-login > .form-wrap { margin:auto 0; }

        /* Payment info card */
        .info-card { border:1.5px solid var(--border-l); border-radius:14px; padding:20px 22px; margin-bottom:20px; }
        .info-card-header { font-size:.72rem; font-weight:600; letter-spacing:.1em; text-transform:uppercase; color:#adb5bd; margin-bottom:12px; }
        .info-card-row { display:flex; justify-content:space-between; align-items:center; font-size:.875rem; padding:8px 0; border-bottom:1px solid var(--surface); }
        .info-card-row:last-child { border-bottom:none; }
        .info-card-row strong { font-weight:600; }
        .info-card-value { font-weight:700; color:var(--red); font-size:.95rem; }

        .cash-notice {
            background:#FFFBF0; border:1.5px solid rgba(232,149,42,.3); border-radius:10px;
            padding:14px 16px; font-size:.85rem; color:#8A5A00; display:flex; gap:10px; align-items:flex-start;
        }

        /* File Upload */
        .file-drop { border:1.5px dashed var(--border-l); border-radius:12px; padding:22px; text-align:center; cursor:pointer; transition:all var(--t); }
        .file-drop:hover { border-color:var(--red); background:var(--red-faint); }
        .file-drop-icon { font-size:1.4rem; color:#c4c4d4; margin-bottom:8px; }
        .file-drop-text { font-size:.85rem; color:var(--muted-form); }
        .file-drop-text span { color:var(--ink); font-weight:600; text-decoration:underline; text-underline-offset:2px; }
        .file-name-display { display:none; margin-top:10px; font-size:.8rem; color:#198754; font-weight:500; }
        .file-name-display i { margin-right:4px; }

        .section-divider { height:1px; background:var(--surface); margin:20px 0; }

        /* Loading overlay for registration submit */
        .loading-overlay {
            position:fixed; inset:0; background:rgba(255,255,255,.92);
            display:none; align-items:center; justify-content:center; flex-direction:column;
            gap:16px; z-index:9998;
        }
        .loading-overlay.active { display:flex; }
        .spinner { width:40px; height:40px; border:3px solid var(--border-l); border-top-color:var(--red); border-radius:50%; animation:spin .7s linear infinite; }
        @keyframes spin { to{transform:rotate(360deg)} }
        .loading-text { font-size:.875rem; color:var(--muted-form); font-weight:500; }

        /* ═══════════════════════════════════════
           DEMO PILL
        ═══════════════════════════════════════ */
        .demo-pill {
            position:fixed; bottom:28px; right:28px; z-index:500;
            display:flex; align-items:center; gap:9px;
            padding:11px 22px;
            background:var(--panel); color:var(--white);
            border:1px solid rgba(255,255,255,.1);
            border-radius:100px;
            font-family:var(--f-body); font-size:.8rem; font-weight:500;
            cursor:pointer;
            box-shadow:0 4px 24px rgba(0,0,0,.3);
            transition:all var(--t);
        }
        .demo-pill:hover { background:var(--red); border-color:var(--red); box-shadow:0 8px 32px rgba(220,53,69,.4); }
        .pill-dot { width:6px; height:6px; background:var(--red); border-radius:50%; transition:background var(--t); }
        .demo-pill:hover .pill-dot { background:rgba(255,255,255,.55); }

        /* Demo Accounts only applies to the login form — hide it while the
           register side is active so it can't sit on top of the brand
           panel's stats row. */
        .auth-shell.register-mode ~ .demo-pill { display:none; }
        /* Google's reCAPTCHA badge owns the bottom-right corner here (jc-captcha.js) */
        html.jcc-badge-on .demo-pill { bottom:92px; }

        /* ═══════════════════════════════════════
           MODAL (demo accounts)
        ═══════════════════════════════════════ */
        .overlay {
            position:fixed; inset:0;
            background:rgba(8,8,10,.7);
            backdrop-filter:blur(6px); -webkit-backdrop-filter:blur(6px);
            display:none; align-items:center; justify-content:center;
            z-index:1000; padding:20px;
        }
        .overlay.open { display:flex; }

        .modal {
            background:var(--white); border-radius:22px;
            width:100%; max-width:450px; overflow:hidden;
            box-shadow:0 40px 90px rgba(0,0,0,.25);
            animation:modalPop .4s var(--ease);
        }
        @keyframes modalPop { from{opacity:0;transform:scale(.88) translateY(14px)} to{opacity:1;transform:none} }

        .modal-head { background:var(--panel); padding:28px 28px 24px; }
        .modal-head-row { display:flex; align-items:center; justify-content:space-between; margin-bottom:4px; }
        .modal-logo { width:140px; display:block; }

        .modal-close {
            width:34px; height:34px; border-radius:50%;
            background:rgba(255,255,255,.08); border:none;
            color:rgba(255,255,255,.45); font-size:1rem;
            cursor:pointer; display:flex; align-items:center; justify-content:center;
            transition:all var(--t);
        }
        .modal-close:hover { background:var(--red); color:var(--white); }
        .modal-hint { font-size:.77rem; color:rgba(255,255,255,.3); margin-top:4px; }

        .modal-body { padding:20px 24px 26px; display:flex; flex-direction:column; gap:10px; }

        .acct-row {
            display:flex; align-items:center; gap:14px;
            padding:14px 16px; border-radius:13px;
            border:1.5px solid var(--border-l);
            cursor:pointer;
            transition:all var(--t);
        }
        .acct-row:hover { border-color:var(--red); background:var(--red-faint); transform:translateX(5px); }
        .acct-row:focus { outline:2px solid var(--red-glow); outline-offset:2px; }

        .acct-av {
            width:40px; height:40px; border-radius:11px;
            background:#f0f0f5;
            display:flex; align-items:center; justify-content:center;
            font-size:.9rem; color:var(--red); flex-shrink:0;
            transition:background var(--t), color var(--t);
        }
        .acct-row:hover .acct-av { background:var(--red); color:var(--white); }

        .acct-info { flex:1; min-width:0; }
        .acct-role {
            font-size:.69rem; font-weight:700;
            letter-spacing:.17em; text-transform:uppercase; color:var(--red); margin-bottom:2px;
        }
        .acct-email { font-size:.83rem; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }

        .acct-arr { color:#ccc; font-size:.78rem; transition:color var(--t), transform var(--t); }
        .acct-row:hover .acct-arr { color:var(--red); transform:translateX(3px); }

        /* ═══════════════════════════════════════
           RESPONSIVE — below 992px the panel no longer slides: the brand
           overlay is hidden and the dark mobile banner (.m-logo) takes its
           place above each form; the two forms cross-fade, full width.
        ═══════════════════════════════════════ */
        @media (max-width:992px) {
            .brand-overlay, .brand-edge-glow, .back-site { display:none; }
            body { background:var(--surface); }
            .m-logo { display:block; }

            /* Simple fade only — no diagonal, no slide, no directional shift */
            .form-panel-login, .form-panel-register {
                width:100%; left:0; right:0; transform:none !important;
                transition:opacity .3s ease !important; transition-delay:0s !important;
            }
            .form-panel-register { opacity:0; pointer-events:none; }
            .auth-shell.register-mode .form-panel-login { opacity:0; pointer-events:none; }
            .auth-shell.register-mode .form-panel-register { opacity:1; pointer-events:auto; }
        }
        @media (max-width:576px) {
            .field-grid { grid-template-columns:1fr; }
            .field-span { grid-column:span 1; }
            .btn-row-reg .form-back { padding:0 14px; font-size:.78rem; }
        }
        @media (max-width:480px) {
            .form-panel-login, .form-panel-register { padding:20px 16px 28px; }
            .f-title { font-size:2.6rem; }
            .demo-pill { bottom:16px; right:16px; }
        }
        /* Full-width form: room to scroll the last button clear of Google's badge */
        @media (max-width:992px) {
            html.jcc-badge-on .form-panel-login,
            html.jcc-badge-on .form-panel-register { padding-bottom:88px; }
        }
        /* ═══════════════════════════════════════
           SHARED NAVBAR (auto-hide) — peeks in for a few seconds when the
           page opens so people know it's there, then tucks away; moving the
           mouse to the top edge brings it back.
        ═══════════════════════════════════════ */
        .site-nav {
            position: fixed;
            top: 0; left: 0; right: 0;
            z-index: 9000;
            height: 76px;
            background: rgba(10,10,10,0.96);
            backdrop-filter: blur(24px) saturate(160%);
            -webkit-backdrop-filter: blur(24px) saturate(160%);
            border-bottom: 1px solid rgba(255,255,255,0.05);
            transform: translateY(-100%);
            transition: transform 0.35s cubic-bezier(0.22,1,0.36,1), box-shadow 0.3s;
            box-shadow: 0 4px 32px rgba(0,0,0,0.35);
        }
        .site-nav.visible { transform: translateY(0); }

        .site-nav-wrap {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 40px;
            height: 100%;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .nav-trigger-zone {
            position: fixed;
            top: 0; left: 0; right: 0;
            height: 28px;
            z-index: 8999;
        }

        .site-nav-logo {
            display: flex; align-items: center; gap: 10px;
            font-family: 'Bebas Neue', sans-serif;
            font-size: 20px; letter-spacing: 3px;
            color: #fff; text-decoration: none;
        }
        .site-nav-logo img { height: 44px; width: auto; }
        .site-nav-logo em { color: var(--red); font-style: normal; }

        .site-nav-links {
            display: flex; align-items: center; gap: 2px; list-style: none;
        }
        .site-nav-links a {
            padding: 8px 20px;
            font-size: 13px; font-weight: 500;
            color: rgba(255,255,255,0.45);
            border-radius: 6px;
            transition: color 0.2s, background 0.2s;
            text-decoration: none;
        }
        .site-nav-links a:hover {
            color: rgba(255,255,255,0.88);
            background: rgba(200,40,30,0.22);
        }
        .site-nav-links a.current {
            color: #fff;
            background: rgba(200,40,30,0.18);
        }
        .site-nav-auth {
            display: flex; align-items: center; gap: 10px;
        }
        .site-nav-auth .sn-btn {
            height: 40px; padding: 0 18px;
            font-size: 13px; font-weight: 600;
            background: var(--red); color: #fff;
            border: none; border-radius: 8px;
            cursor: pointer; text-decoration: none;
            display: flex; align-items: center;
            transition: background 0.2s, border-color 0.2s;
            font-family: 'Outfit', sans-serif;
        }
        .site-nav-auth .sn-btn:hover { background: var(--red-dark); }
        .site-nav-auth .sn-btn-outline {
            background: transparent;
            border: 1.5px solid rgba(255,255,255,0.35);
        }
        .site-nav-auth .sn-btn-outline:hover {
            background: rgba(255,255,255,0.08);
            border-color: #fff;
        }
        @media (max-width:768px) {
            .site-nav-links { display:none; }
            .site-nav-wrap { padding:0 16px; }
        }

    </style>

</head>
<body>

<!-- ══ SHARED AUTO-HIDE NAVBAR ══ -->
<div class="nav-trigger-zone" id="navTrigger"></div>
<nav class="site-nav" id="siteNav">
    <div class="site-nav-wrap">
        <a href="index.php" class="site-nav-logo">
            <img src="assets/images/logo2.png" alt="JC Fitness"
                 onerror="this.style.display='none'; document.getElementById('navFallbackText').style.display='inline';" />
            <span id="navFallbackText" style="display:none;">JC <em>FITNESS</em></span>
        </a>
        <!-- Same sections as the homepage menu (About is left out while that section is switched off) -->
        <ul class="site-nav-links">
            <li><a href="index.php">Home</a></li>
            <li><a href="index.php#pricing">Plans</a></li>
            <li><a href="index.php#location">Location</a></li>
            <li><a href="index.php#inquiry">Contact Us</a></li>
        </ul>
        <div class="site-nav-auth">
            <a href="login.php" class="sn-btn js-to-login">Login</a>
            <a href="login.php?mode=register" class="sn-btn sn-btn-outline js-to-register">Register</a>
        </div>
    </div>
</nav>

<a href="index.php" class="back-site"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to website</a>

<!-- ── LOADER ── -->
<div class="loader" id="loader">
    <img class="loader-logo" src="assets/images/logo2.png" alt="JC Fitness">
    <div class="loader-track"></div>
</div>

<div class="auth-shell no-anim <?php echo $mode === 'register' ? 'register-mode' : ''; ?>" id="authShell">

    <!-- Red trailing edge — separate element, see .brand-edge-glow CSS for why -->
    <div class="brand-edge-glow" id="brandEdgeGlow" aria-hidden="true"></div>

    <!-- ════ BRAND PANEL (overlay, slides between halves) ════ -->
    <section class="brand-overlay" id="brandOverlay" aria-hidden="true">
        <div class="glow glow-1"></div>
        <div class="glow glow-2"></div>
        <div class="ghost">JC</div>

        <!-- Real logo — sits perfectly on matching black background -->
        <div class="logo-wrap">
            <img src="assets/images/logo2.png" alt="JC Fitness">
        </div>

        <?php $loginActive = $mode === 'login'; ?>
        <div class="hero-content">
            <div class="hero-copy-wrap">
                <div class="hero-copy hero-copy--login <?php echo $loginActive ? '' : 'hero-hidden'; ?>" id="heroLogin">
                    <div class="kicker">
                        <span class="kicker-bar"></span>
                        <span class="kicker-slot"><span class="kicker-txt hl-word <?php echo $loginActive ? 'is-visible' : ''; ?>" style="--i:0">Sign in to continue</span></span>
                    </div>
                    <h1 class="hero-h">
                        <span class="hl-slot"><span class="hl-word <?php echo $loginActive ? 'is-visible' : ''; ?>" style="--i:1">PUSH</span></span>
                        <span class="hl-slot"><span class="hl-word c-red <?php echo $loginActive ? 'is-visible' : ''; ?>" style="--i:2">YOUR</span></span>
                        <span class="hl-slot"><span class="hl-word c-outline <?php echo $loginActive ? 'is-visible' : ''; ?>" style="--i:3">LIMITS</span></span>
                    </h1>
                </div>
                <div class="hero-copy hero-copy--register <?php echo !$loginActive ? '' : 'hero-hidden'; ?>" id="heroRegister">
                    <div class="kicker">
                        <span class="kicker-bar"></span>
                        <span class="kicker-slot"><span class="kicker-txt hl-word <?php echo !$loginActive ? 'is-visible' : ''; ?>" style="--i:0">Join the team</span></span>
                    </div>
                    <h1 class="hero-h">
                        <span class="hl-slot"><span class="hl-word <?php echo !$loginActive ? 'is-visible' : ''; ?>" style="--i:1">START</span></span>
                        <span class="hl-slot"><span class="hl-word c-red <?php echo !$loginActive ? 'is-visible' : ''; ?>" style="--i:2">YOUR</span></span>
                        <span class="hl-slot"><span class="hl-word c-outline <?php echo !$loginActive ? 'is-visible' : ''; ?>" style="--i:3">JOURNEY</span></span>
                    </h1>
                </div>
            </div>
            <p class="hero-p">
                Track workouts, manage teams, and achieve peak performance — all in one powerful platform.
            </p>
        </div>

        <!-- Stats — shared across both modes -->
        <div class="stats">
            <div class="stat"><div class="stat-n">4.9<span>/5</span></div><div class="stat-l">Star Rating on Google</div></div>
            <div class="stat"><div class="stat-n">100<span>%</span></div><div class="stat-l">Secure</div></div>
            <div class="stat"><div class="stat-n">24<span>/7</span></div><div class="stat-l">Access</div></div>
        </div>
    </section>

    <!-- ════ RIGHT — LOGIN FORM PANEL ════ -->
    <main class="form-panel-login">
        <div class="form-wrap">

            <div class="m-logo">
                <img src="assets/images/logo2.png" alt="JC Fitness">
                <span class="m-kicker">Sign in to continue</span>
                <a href="index.php" class="m-back"><i class="fas fa-arrow-left" aria-hidden="true"></i> Website</a>
            </div>

            <?php
            // The sign-in code pop-up (#otpModal, after .auth-shell below): open
            // while a code is pending, or opened by the LOGIN script after a fetch
            // sign-in. Address + timers: Auth::twoFactorScreen(). Its messages
            // show inside it, not in the alerts.
            $otpInfo = $pendingTwoFactor ? $auth->twoFactorScreen() : null;
            if (!$otpInfo) { $pendingTwoFactor = false; }
            $otpError = $pendingTwoFactor ? $error : '';
            $otpNote  = $pendingTwoFactor ? $success : '';
            $otpEsc   = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
            ?>
            <div class="fhead" id="loginHead">
                <div class="overline">
                    <span class="overline-dot"></span>
                    <span class="overline-txt">Secure Sign In</span>
                </div>
                <h1 class="f-title">WELCOME<br>BACK</h1>
                <p class="f-sub">Enter your credentials to access your dashboard</p>
            </div>

            <?php if($success && !$pendingTwoFactor): ?>
            <div class="alert alert-success">
                <i class="fas fa-circle-check"></i>
                <span><?php echo $success; ?></span>
            </div>
            <?php endif; ?>
            <?php if($error && !$pendingTwoFactor): ?>
            <div class="alert alert-danger">
                <i class="fas fa-circle-exclamation"></i>
                <span><?php echo $error; ?></span>
            </div>
            <?php endif; ?>

            <?php if ($pendingGoogleLink && !$pendingTwoFactor): ?>

            <!-- Google link confirmation: prove ownership of the existing
                 account with its password before Google gets attached to it -->
            <form method="POST" action="" novalidate>
                <?php echo csrf_field(); ?>
                <input type="hidden" name="form_type" value="login">
                <input type="hidden" name="confirm_google_link" value="1">

                <div class="field">
                    <div class="field-top">
                        <label for="password">Password</label>
                        <a href="forgot_password.php">Forgot password?</a>
                    </div>
                    <div class="ip has-t">
                        <span class="ip-ic"><i class="fas fa-lock"></i></span>
                        <input type="password" id="password" name="password"
                               placeholder="Enter your password"
                               autocomplete="current-password" required autofocus>
                        <button type="button" class="pw-btn" id="togglePassword" aria-label="Show password">
                            <i class="far fa-eye" id="toggleIcon"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" class="submit">
                    CONNECT GOOGLE
                    <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
                </button>
            </form>

            <div style="text-align:center; margin-top:18px; font-size:0.85rem;">
                <a href="login.php?cancel_google_link=1">Not you? Use a different account</a>
            </div>

            <?php else: ?>

            <!-- Sign in (stays in place; the code pop-up opens over it) -->
            <div id="loginStep">

            <form id="googleAuthFormLogin" method="POST" action="ajax/google_auth_handler.php" style="display:none;">
                <input type="hidden" name="credential" id="googleCredentialInputLogin">
                <input type="hidden" name="intent" value="login">
            </form>

            <!-- FORM — plain POST; the LOGIN script below adds a fresh reCAPTCHA v3 token to each attempt -->
            <form id="loginForm" method="POST" action="" novalidate>
                <?php echo csrf_field(); ?>
                <input type="hidden" name="form_type" value="login">

                <div class="field">
                    <div class="field-top">
                        <label for="email">Email address</label>
                    </div>
                    <div class="ip">
                        <span class="ip-ic"><i class="far fa-envelope"></i></span>
                        <input type="email" id="email" name="email"
                               placeholder="you@example.com"
                               autocomplete="email" required>
                    </div>
                </div>

                <div class="field">
                    <div class="field-top">
                        <label for="password">Password</label>
                        <a href="forgot_password.php">Forgot password?</a>
                    </div>
                    <div class="ip has-t">
                        <span class="ip-ic"><i class="fas fa-lock"></i></span>
                        <input type="password" id="password" name="password"
                               placeholder="Enter your password"
                               autocomplete="current-password" required>
                        <button type="button" class="pw-btn" id="togglePassword" aria-label="Show password">
                            <i class="far fa-eye" id="toggleIcon"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" class="submit" id="loginSubmitBtn">
                    <span class="submit-label">SIGN IN</span>
                    <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
                </button>
                <?php echo jcCaptchaNotice(); /* Google's required reCAPTCHA disclosure */ ?>

            </form>

            <div class="divider divider-or">
                <div class="div-line"></div>
                <span class="div-txt">OR</span>
                <div class="div-line"></div>
            </div>

            <!-- Google Sign-In — Google's own rendered button can't be
                 restyled and defaults to a personalized "Sign in as X" the
                 moment it sees an active Google session, which reads as
                 already-connected before anyone has clicked anything. We
                 render it invisibly and overlay our own consistently-styled,
                 identity-free button on top; the real click still lands on
                 Google's element underneath. -->
            <div class="g-btn-wrap" id="gBtnWrapLogin">
                <div class="g-btn-visual">
                    <svg width="18" height="18" viewBox="0 0 18 18" aria-hidden="true">
                        <path fill="#4285F4" d="M17.64 9.2c0-.637-.057-1.251-.164-1.84H9v3.481h4.844a4.14 4.14 0 0 1-1.796 2.716v2.259h2.908c1.702-1.567 2.684-3.875 2.684-6.615z"/>
                        <path fill="#34A853" d="M9 18c2.43 0 4.467-.806 5.956-2.184l-2.908-2.259c-.806.54-1.837.86-3.048.86-2.344 0-4.328-1.584-5.036-3.711H.957v2.332A8.997 8.997 0 0 0 9 18z"/>
                        <path fill="#FBBC05" d="M3.964 10.706A5.41 5.41 0 0 1 3.68 9c0-.593.102-1.17.284-1.706V4.962H.957A8.996 8.996 0 0 0 0 9c0 1.452.348 2.827.957 4.038l3.007-2.332z"/>
                        <path fill="#EA4335" d="M9 3.58c1.321 0 2.508.454 3.44 1.345l2.582-2.58C13.463.891 11.426 0 9 0A8.997 8.997 0 0 0 .957 4.962L3.964 7.294C4.672 5.167 6.656 3.58 9 3.58z"/>
                    </svg>
                    <span>Continue with Google</span>
                </div>
                <div id="googleBtnContainerLogin"></div>
            </div>

            <div class="divider">
                <div class="div-line"></div>
                <span class="div-txt">NEW TO JC FITNESS?</span>
                <div class="div-line"></div>
            </div>

            <a href="login.php?mode=register" class="signup js-to-register">Create an account &rarr;</a>

            </div>

            <?php endif; ?>

        </div>
    </main>

    <!-- ════ LEFT — REGISTRATION FORM PANEL ════ -->
    <aside class="form-panel-register">
        <div class="form-wrap">

            <div class="m-logo">
                <img src="assets/images/logo2.png" alt="JC Fitness">
                <span class="m-kicker">Join the team</span>
                <a href="index.php" class="m-back"><i class="fas fa-arrow-left" aria-hidden="true"></i> Website</a>
            </div>

            <div class="fhead">
                <div class="overline">
                    <span class="overline-dot"></span>
                    <span class="overline-txt">New Member</span>
                </div>
                <h1 class="f-title" id="regTitle">CREATE<br>ACCOUNT</h1>
                <p class="f-sub" id="regSubtitle">Let's get your basic info</p>
            </div>

            <div class="step-progress">
                <div class="step-progress-track" id="stepProgressTrack">
                    <div class="step-node" data-step="1"><span class="step-node-circle">1</span><span class="step-node-label">Account</span></div>
                    <div class="step-node" data-step="2"><span class="step-node-circle">2</span><span class="step-node-label">Body</span></div>
                    <div class="step-node" data-step="3"><span class="step-node-circle">3</span><span class="step-node-label">Goals</span></div>
                    <div class="step-node" data-step="4"><span class="step-node-circle">4</span><span class="step-node-label">Health</span></div>
                    <div class="step-node" data-step="5"><span class="step-node-circle">5</span><span class="step-node-label">Plan</span></div>
                    <div class="step-node" data-step="6"><span class="step-node-circle">6</span><span class="step-node-label">Terms</span></div>
                    <div class="step-node" data-step="7"><span class="step-node-circle">7</span><span class="step-node-label">Pay</span></div>
                </div>
                <div class="step-progress-text" id="stepProgressText">Step 1 of 7</div>
            </div>

            <?php if($regError): ?>
            <div class="alert alert-danger" id="regAlert">
                <i class="fas fa-circle-exclamation"></i>
                <span><?php echo htmlspecialchars($regError); ?></span>
            </div>
            <?php endif; ?>
            <?php if($regSuccess): ?>
            <div class="alert alert-success" id="regAlert">
                <i class="fas fa-circle-check"></i>
                <span><?php echo htmlspecialchars($regSuccess); ?> You will receive an email once approved.</span>
            </div>
            <?php endif; ?>

            <form id="registerForm" method="POST" action="" enctype="multipart/form-data" novalidate>
                <?php echo csrf_field(); ?>
                <input type="hidden" name="form_type" value="register">
                <input type="hidden" name="current_step" id="hiddenStep" value="<?php echo $current_step; ?>">

                <!-- ══ STEP 1: Account Details ══ -->
                <div class="form-step <?php echo ($current_step == 1) ? 'active' : ''; ?>" id="step1">

                    <?php if ($isGoogleSignup): ?>
                    <div class="cash-notice" style="margin-bottom:20px;">
                        <i class="fas fa-check-circle" style="color:#198754; margin-top:2px; flex-shrink:0;"></i>
                        <div>
                            <strong>Signed in with Google as <?php echo htmlspecialchars($googleData['email']); ?></strong><br>
                            Not you? <a href="login.php?cancel_google=1">Use a different account</a>.
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="g-btn-wrap" id="gBtnWrapRegister">
                        <div class="g-btn-visual">
                            <svg width="18" height="18" viewBox="0 0 18 18" aria-hidden="true">
                                <path fill="#4285F4" d="M17.64 9.2c0-.637-.057-1.251-.164-1.84H9v3.481h4.844a4.14 4.14 0 0 1-1.796 2.716v2.259h2.908c1.702-1.567 2.684-3.875 2.684-6.615z"/>
                                <path fill="#34A853" d="M9 18c2.43 0 4.467-.806 5.956-2.184l-2.908-2.259c-.806.54-1.837.86-3.048.86-2.344 0-4.328-1.584-5.036-3.711H.957v2.332A8.997 8.997 0 0 0 9 18z"/>
                                <path fill="#FBBC05" d="M3.964 10.706A5.41 5.41 0 0 1 3.68 9c0-.593.102-1.17.284-1.706V4.962H.957A8.996 8.996 0 0 0 0 9c0 1.452.348 2.827.957 4.038l3.007-2.332z"/>
                                <path fill="#EA4335" d="M9 3.58c1.321 0 2.508.454 3.44 1.345l2.582-2.58C13.463.891 11.426 0 9 0A8.997 8.997 0 0 0 .957 4.962L3.964 7.294C4.672 5.167 6.656 3.58 9 3.58z"/>
                            </svg>
                            <span>Continue with Google</span>
                        </div>
                        <div id="googleBtnContainerRegister"></div>
                    </div>
                    <div style="display:flex; align-items:center; gap:14px; margin:20px 0; color:#999; font-size:0.8rem;">
                        <div style="flex:1; height:1px; background:#e0e0e0;"></div>
                        or continue with email
                        <div style="flex:1; height:1px; background:#e0e0e0;"></div>
                    </div>
                    <?php endif; ?>

                    <div class="field-grid">
                        <div class="form-group">
                            <label for="firstName">First Name <span class="req">*</span></label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-user"></i></span>
                                <input type="text" id="firstName" name="first_name" placeholder="e.g. Maria" value="<?php echo $isGoogleSignup ? htmlspecialchars($googleData['first_name']) : ''; ?>" required>
                            </div>
                            <?php if ($isGoogleSignup && empty($googleData['first_name'])): ?>
                                <div class="field-hint field-hint--warn"><i class="fas fa-info-circle"></i> Google didn't share your first name — please enter it</div>
                            <?php endif; ?>
                            <div class="field-error" id="firstNameError"></div>
                        </div>

                        <div class="form-group">
                            <label for="lastName">Last Name <span class="req">*</span></label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-user"></i></span>
                                <input type="text" id="lastName" name="last_name" placeholder="e.g. Santos" value="<?php echo $isGoogleSignup ? htmlspecialchars($googleData['last_name']) : ''; ?>" required>
                            </div>
                            <?php if ($isGoogleSignup && empty($googleData['last_name'])): ?>
                                <div class="field-hint field-hint--warn"><i class="fas fa-info-circle"></i> Google didn't share your last name — please enter it</div>
                            <?php endif; ?>
                            <div class="field-error" id="lastNameError"></div>
                        </div>

                        <div class="form-group field-span">
                            <label for="regEmail">Email Address <span class="req">*</span></label>
                            <div class="ip">
                                <span class="ip-ic"><i class="far fa-envelope"></i></span>
                                <input type="email" id="regEmail" name="email" placeholder="you@example.com" value="<?php echo $isGoogleSignup ? htmlspecialchars($googleData['email']) : ''; ?>" <?php echo $isGoogleSignup ? 'readonly style="background:var(--surface); color:var(--muted-form);"' : 'required'; ?>>
                            </div>
                            <?php if ($isGoogleSignup): ?>
                                <!-- Already stated once, clearly, in the "Signed in with Google as..."
                                     banner above — repeating it here per-field was redundant. -->
                            <?php else: ?>
                                <!-- The actual code entry lives in the emailOtpModal (below, near the
                                     other modals) — a hard-to-miss dedicated dialog, not a strip
                                     tucked under the field that's easy to scroll past. -->
                                <div class="field-hint" id="emailVerifiedHint" style="display:none;">
                                    <i class="fas fa-check-circle" style="color:#198754;"></i> Verified
                                </div>
                            <?php endif; ?>
                            <div class="field-error" id="emailError"></div>
                        </div>

                        <div class="form-group field-span">
                            <label for="mobile">Mobile Number <span class="req">*</span></label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-phone"></i></span>
                                <input type="tel" id="mobile" name="contact_number" placeholder="09XXXXXXXXX" maxlength="11" required>
                            </div>
                            <div class="field-error" id="mobileError"></div>
                        </div>

                        <div class="form-group field-span" style="<?php echo $isGoogleSignup ? 'display:none;' : ''; ?>">
                            <label for="regPassword">Password <span class="req">*</span></label>
                            <div class="ip has-t">
                                <span class="ip-ic"><i class="fas fa-lock"></i></span>
                                <input type="password" id="regPassword" name="password" placeholder="8+ chars: Aa, 0-9 and a symbol" autocomplete="new-password" title="<?php echo htmlspecialchars(jcPasswordHint(), ENT_QUOTES, 'UTF-8'); ?>" <?php echo $isGoogleSignup ? '' : 'required'; ?>>
                                <button type="button" class="pw-btn" onclick="togglePassword('regPassword', this)" aria-label="Show password">
                                    <i class="far fa-eye"></i>
                                </button>
                            </div>
                        </div>

                        <div class="form-group field-span" style="<?php echo $isGoogleSignup ? 'display:none;' : ''; ?>">
                            <label for="regConfirmPassword">Confirm Password <span class="req">*</span></label>
                            <div class="ip has-t">
                                <span class="ip-ic"><i class="fas fa-lock"></i></span>
                                <input type="password" id="regConfirmPassword" name="confirm_password" placeholder="Re-enter password" <?php echo $isGoogleSignup ? '' : 'required'; ?>>
                                <button type="button" class="pw-btn" onclick="togglePassword('regConfirmPassword', this)" aria-label="Show password">
                                    <i class="far fa-eye"></i>
                                </button>
                            </div>
                            <div class="field-error" id="passwordError"></div>
                        </div>

                        <!-- What the password needs, ticked off live (includes/password_rules_ui.php) -->
                        <div class="form-group field-span" style="<?php echo $isGoogleSignup ? 'display:none;' : ''; ?>">
                            <?php echo jcPasswordRulesBox('regPassword', 'regConfirmPassword', ['base' => '']); ?>
                        </div>
                    </div>

                    <div class="btn-row-reg">
                        <button type="button" class="submit" id="step1ContinueBtn" onclick="handleStep1Continue()">
                            CONTINUE <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
                        </button>
                    </div>
                    <?php if (!$isGoogleSignup) echo jcCaptchaNotice(); /* Continue sends the email code — checked by invisible reCAPTCHA v3 */ ?>
                </div>

                <!-- ══ STEP 2: Personal Info ══ -->
                <div class="form-step <?php echo ($current_step == 2) ? 'active' : ''; ?>" id="step2">

                    <!-- Grouped so the member's own details (date of birth, address)
                         can't be mistaken for the emergency contact's. -->
                    <div class="reg-section">
                        <span class="reg-section-ic"><i class="fas fa-user"></i></span>
                        <div>
                            <div class="reg-section-title">About you</div>
                            <div class="reg-section-sub">Your own details for your membership contract.</div>
                        </div>
                    </div>

                    <div class="field-grid">
                        <div class="form-group">
                            <label for="birthdate">Your Date of Birth <span class="req">*</span></label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-cake-candles"></i></span>
                                <input type="date" id="birthdate" name="birthdate" max="<?php echo date('Y-m-d'); ?>" required>
                            </div>
                            <div class="field-hint" id="dobHint">You must be at least 14 to join.</div>
                            <div class="field-error" id="birthdateError"></div>
                        </div>

                        <!-- Optional — same choices as BA Add Member and the member profile (JC_GENDER_OPTIONS) -->
                        <div class="form-group">
                            <label for="gender">Gender</label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-venus-mars"></i></span>
                                <select id="gender" name="gender">
                                    <option value="">Optional</option>
                                    <?php foreach ($regOptions['gender'] as $g): ?><option value="<?php echo htmlspecialchars($g); ?>"><?php echo htmlspecialchars($g); ?></option><?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <!-- Region → Province → City / municipality → Barangay (PSGC lists, same as PM › Branches) + street line.
                             assets/js/jc-address.js composes them into the one `address` field the server checks. -->
                        <div class="form-group field-span">
                            <label for="addressRegion">Your Address <span class="req">*</span></label>
                            <div class="jc-addr" data-jc-addr>
                                <input type="text" id="address" name="address" data-part="value" autocomplete="off" hidden>
                                <div class="jc-addr-sel" data-part="selects">
                                    <div class="ip"><span class="ip-ic"><i class="fas fa-map"></i></span>
                                        <select id="addressRegion" data-part="region" aria-label="Region" disabled><option value="">Region</option></select></div>
                                    <div class="ip"><span class="ip-ic"><i class="fas fa-map-location-dot"></i></span>
                                        <select id="addressProvince" data-part="province" aria-label="Province" disabled><option value="">Province</option></select></div>
                                    <div class="ip"><span class="ip-ic"><i class="fas fa-city"></i></span>
                                        <select id="addressCity" data-part="city" aria-label="City or municipality" disabled><option value="">City / municipality</option></select></div>
                                    <div class="ip"><span class="ip-ic"><i class="fas fa-house-flag"></i></span>
                                        <select id="addressBarangay" data-part="barangay" aria-label="Barangay" disabled><option value="">Barangay</option></select></div>
                                </div>
                                <div class="ip">
                                    <span class="ip-ic"><i class="fas fa-location-dot"></i></span>
                                    <input type="text" id="addressStreet" data-part="street" maxlength="180" autocomplete="address-line1"
                                           placeholder="House no., street, subdivision" aria-label="House number, street and subdivision">
                                </div>
                                <div class="field-hint jc-addr-hint" data-part="hint" aria-live="polite"></div>
                            </div>
                            <div class="field-error" id="addressError"></div>
                        </div>
                    </div>

                    <div class="reg-section">
                        <span class="reg-section-ic"><i class="fas fa-heart-pulse"></i></span>
                        <div>
                            <div class="reg-section-title">Body &amp; health</div>
                            <div class="reg-section-sub">Optional, but it helps your trainer plan safely.</div>
                        </div>
                    </div>

                    <div class="field-grid">
                        <!-- Height: feet & inches (default — most members know it that way) or cm.
                             The hidden `height` field always carries centimetres, which is what the
                             server validates (50–250) and stores. -->
                        <div class="form-group">
                            <div class="mz-head">
                                <label for="heightFt" id="heightLabel">Height</label>
                                <div class="unit-seg" role="radiogroup" aria-label="Height unit">
                                    <label><input type="radio" name="height_unit" value="ftin" checked><span>ft · in</span></label>
                                    <label><input type="radio" name="height_unit" value="cm"><span>cm</span></label>
                                </div>
                            </div>
                            <div class="mz-pane mz-ftin" id="heightFtInPane">
                                <div class="ip">
                                    <span class="ip-ic"><i class="fas fa-ruler-vertical"></i></span>
                                    <select id="heightFt" aria-label="Height, feet">
                                        <option value="">Feet</option>
                                        <?php for ($ft = 3; $ft <= 7; $ft++): ?><option value="<?php echo $ft; ?>"><?php echo $ft; ?> ft</option><?php endfor; ?>
                                    </select>
                                </div>
                                <div class="ip ip-bare">
                                    <select id="heightIn" aria-label="Height, inches">
                                        <option value="">Inches</option>
                                        <?php for ($in = 0; $in <= 11; $in++): ?><option value="<?php echo $in; ?>"><?php echo $in; ?> in</option><?php endfor; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="mz-pane" id="heightCmPane" hidden>
                                <div class="ip">
                                    <span class="ip-ic"><i class="fas fa-ruler-vertical"></i></span>
                                    <input type="text" id="heightCm" inputmode="decimal" autocomplete="off" placeholder="e.g. 170" aria-label="Height in centimetres">
                                    <span class="ip-unit">cm</span>
                                </div>
                            </div>
                            <input type="hidden" name="height" id="height">
                            <div class="field-hint mz-conv" id="heightConv"><i class="fas fa-right-left"></i><span></span></div>
                            <div class="field-error" id="heightError"></div>
                        </div>

                        <!-- Weight: typed (no spinner arrows), in kg or lb.
                             The hidden `weight` field always carries kilograms (server: 20–300). -->
                        <div class="form-group">
                            <div class="mz-head">
                                <label for="weightVal">Weight</label>
                                <div class="unit-seg" role="radiogroup" aria-label="Weight unit">
                                    <label><input type="radio" name="weight_unit" value="kg" checked><span>kg</span></label>
                                    <label><input type="radio" name="weight_unit" value="lb"><span>lb</span></label>
                                </div>
                            </div>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-weight-scale"></i></span>
                                <input type="text" id="weightVal" inputmode="decimal" autocomplete="off" placeholder="e.g. 65">
                                <span class="ip-unit" id="weightUnitTag">kg</span>
                            </div>
                            <input type="hidden" name="weight" id="weight">
                            <div class="field-hint mz-conv" id="weightConv"><i class="fas fa-right-left"></i><span></span></div>
                            <div class="field-error" id="weightError"></div>
                        </div>

                        <div class="bmi-card field-span" id="bmiCard" hidden>
                            <div class="bmi-top">
                                <span class="bmi-label">BMI</span>
                                <span class="bmi-value" id="bmiValue"></span>
                                <span class="bmi-cat" id="bmiCat"></span>
                            </div>
                            <div class="bmi-gauge-wrap" id="bmiGaugeWrap">
                                <div class="bmi-gauge"><span class="bmi-marker" id="bmiMarker"></span></div>
                                <div class="bmi-scale"><span style="left:14%">18.5</span><span style="left:40%">25</span><span style="left:60%">30</span></div>
                            </div>
                            <div class="bmi-note" id="bmiNote"></div>
                        </div>

                        <div class="form-group field-span">
                            <label for="healthConditions">Health Conditions</label>
                            <textarea id="healthConditions" name="health_conditions" class="plain-box" placeholder="e.g. Asthma, High Blood Pressure, Diabetes, Back problems — or leave blank if none"></textarea>
                            <div class="field-hint">This helps us keep your workouts safe.</div>
                        </div>
                    </div>

                    <div class="reg-section">
                        <span class="reg-section-ic"><i class="fas fa-phone-volume"></i></span>
                        <div>
                            <div class="reg-section-title">Emergency contact</div>
                            <div class="reg-section-sub">Who we call if something happens while you train.</div>
                        </div>
                    </div>

                    <div class="field-grid">
                        <div class="form-group field-span">
                            <label for="emergencyContact">Contact Name</label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-user-shield"></i></span>
                                <input type="text" id="emergencyContact" name="emergency_contact" placeholder="Full name">
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="emergencyPhone">Contact Number <span class="req">*</span></label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-phone"></i></span>
                                <input type="tel" id="emergencyPhone" name="emergency_phone" placeholder="09XXXXXXXXX" maxlength="11" required>
                            </div>
                            <div class="field-error" id="emergencyPhoneError"></div>
                        </div>

                        <div class="form-group">
                            <label for="emergencyRelationship">Relationship <span class="req">*</span></label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-people-arrows"></i></span>
                                <select id="emergencyRelationship" name="emergency_contact_relationship" required>
                                    <option value="">Select relationship</option>
                                    <?php foreach ($regOptions['relationship'] as $rel): ?>
                                    <option value="<?php echo htmlspecialchars($rel); ?>"><?php echo htmlspecialchars($rel); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field-hint">How they're related to you.</div>
                            <div class="field-error" id="relationshipError"></div>
                        </div>
                    </div>

                    <!-- Parent / guardian consent — shown (and required) only for ages 14–17.
                         The server applies the same age rule from the date of birth. -->
                    <div class="guardian-box" id="guardianBox" style="display:none;">
                        <div class="guardian-title"><i class="fas fa-user-shield"></i> <?php echo htmlspecialchars($regContent['consent_title']); ?></div>
                        <p class="guardian-text"><?php echo htmlspecialchars($regContent['consent_intro']); ?></p>
                        <ul class="guardian-text">
                            <?php foreach ($regContent['consent_bullets'] as $b): ?><li><?php echo htmlspecialchars($b); ?></li><?php endforeach; ?>
                        </ul>
                        <p class="guardian-text"><?php echo htmlspecialchars($regContent['consent_closing']); ?></p>
                        <div class="field-grid">
                            <div class="form-group">
                                <label for="guardianName">Parent/Guardian Full Name <span class="req">*</span></label>
                                <div class="ip">
                                    <span class="ip-ic"><i class="fas fa-user"></i></span>
                                    <input type="text" id="guardianName" name="guardian_name" maxlength="150" placeholder="Full name">
                                </div>
                            </div>
                            <div class="form-group">
                                <label for="guardianPhone">Parent/Guardian Phone <span class="req">*</span></label>
                                <div class="ip">
                                    <span class="ip-ic"><i class="fas fa-phone"></i></span>
                                    <input type="tel" id="guardianPhone" name="guardian_phone" maxlength="11" placeholder="09XXXXXXXXX">
                                </div>
                            </div>
                            <div class="form-group field-span">
                                <label for="guardianSignature">Parent/Guardian Signature <span class="req">*</span></label>
                                <div class="ip">
                                    <span class="ip-ic"><i class="fas fa-signature"></i></span>
                                    <input type="text" id="guardianSignature" name="guardian_signature" maxlength="150" placeholder="Parent/guardian types their full name" autocomplete="off">
                                </div>
                                <div class="field-hint">Typing the guardian's full name counts as their signature. It must match the name above.</div>
                            </div>
                        </div>
                        <div class="field-error" id="guardianError"></div>
                    </div>
                    <div class="field-error" id="ageError"></div>

                    <div class="reg-section">
                        <span class="reg-section-ic"><i class="fas fa-dumbbell"></i></span>
                        <div>
                            <div class="reg-section-title">Training preferences</div>
                            <div class="reg-section-sub">So we can match you with the right schedule.</div>
                        </div>
                    </div>

                    <div class="field-grid">
                        <div class="form-group field-span">
                            <label>Experience Level</label>
                            <div class="radio-group">
                                <label class="radio-pill">
                                    <input type="radio" name="experience_level" value="Beginner" checked> Beginner
                                </label>
                                <label class="radio-pill">
                                    <input type="radio" name="experience_level" value="Intermediate"> Intermediate
                                </label>
                                <label class="radio-pill">
                                    <input type="radio" name="experience_level" value="Advanced"> Advanced
                                </label>
                            </div>
                        </div>

                        <div class="form-group field-span">
                            <label for="preferredTime">Preferred Workout Time</label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-clock"></i></span>
                                <select id="preferredTime" name="preferred_time">
                                    <option value="">Select time</option>
                                    <option value="Morning (6AM-9AM)">Morning (6AM–9AM)</option>
                                    <option value="Mid-Morning (9AM-12PM)">Mid-Morning (9AM–12PM)</option>
                                    <option value="Afternoon (12PM-3PM)">Afternoon (12PM–3PM)</option>
                                    <option value="Late Afternoon (3PM-6PM)">Late Afternoon (3PM–6PM)</option>
                                    <option value="Evening (6PM-9PM)">Evening (6PM–9PM)</option>
                                    <option value="Late Evening (9PM-12AM)">Late Evening (9PM–12AM)</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="btn-row-reg">
                        <button type="button" class="form-back" onclick="prevStep(1)">
                            <i class="fas fa-arrow-left"></i> Back
                        </button>
                        <button type="button" class="submit" onclick="nextStep(3)">
                            CONTINUE <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
                        </button>
                    </div>
                </div>

                <!-- ══ STEP 3: Fitness Goals ══ -->
                <div class="form-step <?php echo ($current_step == 3) ? 'active' : ''; ?>" id="step3">

                    <div class="field-grid cols-1">
                        <!-- A listed goal, or "Others" + their own words (registration_rules.php saves those as general_fitness) -->
                        <div class="form-group">
                            <label id="goalLabel">Primary Fitness Goal</label>
                            <div class="radio-group" role="radiogroup" aria-labelledby="goalLabel">
                                <label class="radio-pill">
                                    <input type="radio" name="fitness_goal" value="weight_loss" checked> Weight Loss
                                </label>
                                <label class="radio-pill">
                                    <input type="radio" name="fitness_goal" value="muscle_gain"> Muscle Gain
                                </label>
                                <label class="radio-pill">
                                    <input type="radio" name="fitness_goal" value="strength"> Strength
                                </label>
                                <label class="radio-pill">
                                    <input type="radio" name="fitness_goal" value="endurance"> Endurance
                                </label>
                                <label class="radio-pill">
                                    <input type="radio" name="fitness_goal" value="toning"> Toning
                                </label>
                                <label class="radio-pill">
                                    <input type="radio" name="fitness_goal" value="<?php echo JC_GOAL_OTHER; ?>"> Others
                                </label>
                            </div>
                            <!-- Shown only for "Others" (refreshContractUi) -->
                            <div class="ip goal-other" id="goalOtherWrap" style="display:none;">
                                <span class="ip-ic"><i class="fas fa-pen"></i></span>
                                <input type="text" id="goalOther" name="fitness_goal_other" maxlength="<?php echo JC_GOAL_OTHER_MAX; ?>"
                                       placeholder="Type your fitness goal" aria-label="Your fitness goal" autocomplete="off">
                            </div>
                            <div class="field-error" id="goalError"></div>
                        </div>

                        <div class="form-group">
                            <label>Current Fitness Level</label>
                            <div class="radio-group">
                                <label class="radio-pill">
                                    <input type="radio" name="fitness_level" value="beginner" checked> Beginner
                                </label>
                                <label class="radio-pill">
                                    <input type="radio" name="fitness_level" value="intermediate"> Intermediate
                                </label>
                                <label class="radio-pill">
                                    <input type="radio" name="fitness_level" value="advanced"> Advanced
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="section-divider"></div>

                    <div class="field-grid">
                        <div class="form-group">
                            <label for="workoutDays">Workout Days per Week</label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-calendar-days"></i></span>
                                <select id="workoutDays" name="workout_days">
                                    <option value="1">1 day</option>
                                    <option value="2">2 days</option>
                                    <option value="3" selected>3 days</option>
                                    <option value="4">4 days</option>
                                    <option value="5">5 days</option>
                                    <option value="6">6 days</option>
                                    <option value="7">7 days</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="workoutTime">Preferred Session Duration</label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-hourglass-half"></i></span>
                                <select id="workoutTime" name="workout_time">
                                    <option value="30">30 minutes</option>
                                    <option value="45">45 minutes</option>
                                    <option value="60" selected>60 minutes</option>
                                    <option value="75">75 minutes</option>
                                    <option value="90">90 minutes</option>
                                    <option value="120">120 minutes</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-group field-span">
                            <label for="referralSource">How did you find us? <span class="req">*</span></label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-bullhorn"></i></span>
                                <select id="referralSource" name="referral_source" required>
                                    <option value="">Select an answer</option>
                                    <?php foreach ($regOptions['referral_source'] as $src): ?>
                                    <option value="<?php echo htmlspecialchars($src); ?>"><?php echo htmlspecialchars($src); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <!-- Shown only for "Other" (refreshContractUi) -->
                            <div class="ip referral-other" id="referralOtherWrap" style="display:none;">
                                <span class="ip-ic"><i class="fas fa-pen"></i></span>
                                <input type="text" id="referralOther" name="referral_source_other" maxlength="<?php echo JC_ACQUISITION_OTHER_MAX; ?>"
                                       placeholder="Where did you hear about us? (optional)" aria-label="Other — please specify">
                            </div>
                            <div class="field-error" id="referralError"></div>
                        </div>
                    </div>

                    <div class="btn-row-reg">
                        <button type="button" class="form-back" onclick="prevStep(2)">
                            <i class="fas fa-arrow-left"></i> Back
                        </button>
                        <button type="button" class="submit" onclick="nextStep(4)">
                            CONTINUE <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
                        </button>
                    </div>
                </div>

                <!-- ══ STEP 4: Health Declaration (PARQ, page 2 of the contract) ══ -->
                <div class="form-step <?php echo ($current_step == 4) ? 'active' : ''; ?>" id="step4">
                    <p class="parq-intro"><?php echo htmlspecialchars($regContent['parq_intro']); ?></p>

                    <?php foreach ($regContent['parq_questions'] as $i => $q): $n = $i + 1; ?>
                    <div class="parq-q">
                        <div class="parq-q-text"><?php echo $n; ?>. <?php echo htmlspecialchars($q); ?> <span class="req">*</span></div>
                        <div class="radio-group">
                            <label class="radio-pill"><input type="radio" name="parq_<?php echo $n; ?>" value="yes"> Yes</label>
                            <label class="radio-pill"><input type="radio" name="parq_<?php echo $n; ?>" value="no"> No</label>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <div class="field-error" id="parqError"></div>

                    <!-- Shown when any answer is Yes. The member may still continue. -->
                    <div class="cash-notice parq-yes-notice" id="parqYesNotice" style="display:none;">
                        <i class="fas fa-user-doctor" style="margin-top:2px; flex-shrink:0;"></i>
                        <div><strong><?php echo htmlspecialchars($regContent['parq_yes_notice']); ?></strong><br>
                            You can still continue your registration.</div>
                    </div>

                    <p class="parq-note"><?php echo htmlspecialchars($regContent['parq_sample_note']); ?></p>
                    <p class="parq-note"><i class="fas fa-signature"></i> <?php echo htmlspecialchars($regContent['parq_declaration']); ?>
                        <em>You'll sign this declaration with your typed full name on the Terms step.</em></p>

                    <div class="btn-row-reg">
                        <button type="button" class="form-back" onclick="prevStep(3)">
                            <i class="fas fa-arrow-left"></i> Back
                        </button>
                        <button type="button" class="submit" onclick="nextStep(5)">
                            CONTINUE <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
                        </button>
                    </div>
                </div>

                <!-- ══ STEP 5: Membership ══ -->
                <div class="form-step <?php echo ($current_step == 5) ? 'active' : ''; ?>" id="step5">

                    <div class="field-grid">
                        <div class="form-group field-span">
                            <label for="branchSelect">Preferred Branch <span class="req">*</span></label>
                            <div class="ip">
                                <span class="ip-ic"><i class="fas fa-building"></i></span>
                                <select id="branchSelect" name="branch_id" required>
                                    <option value="">Select a branch</option>
                                    <?php foreach($branches as $branch): ?>
                                        <option value="<?php echo $branch['branch_id']; ?>">
                                            <?php echo htmlspecialchars($branch['branch_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field-error" id="branchError"></div>
                        </div>

                        <div class="form-group field-span">
                            <label id="planLabel">Membership Plan <span class="req">*</span></label>
<?php
    // Plans on sale + special offers still running (includes/plan_pricing.php), as cards — each
    // a radio named plan_id. Special offers are for new sign-ups only, so they come first. The
    // homepage's "Claim offer" button links here with ?plan=ID to pre-pick one. data-price /
    // -name / -term / -offer feed the payment step's amount due. Premium = a personal trainer;
    // the number of trainer sessions isn't shown (the trainer books sessions with the member).
    require_once __DIR__ . '/includes/plan_pricing.php';
    $reg_plans = jcPlansOnSale('live');
    $reg_pick  = (int)($_POST['plan_id'] ?? $_GET['plan'] ?? 0);
    $reg_peso  = fn($n) => '₱' . number_format($n, fmod((float)$n, 1.0) ? 2 : 0);
    $reg_all   = jcPlansOnSale('none');   // for "save ₱X" against the monthly contract
    $reg_card  = function (array $plan) use ($reg_pick, $reg_peso, $reg_all) {
        $id   = (int)$plan['plan_id'];
        $m    = $plan['months'];
        $term = jcPlanTermText($plan);    // "Billed monthly · 6-month contract" · "Paid once · 6 + 1 free month"
        $h    = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $save = jcPlanSaving($plan, $reg_all);
        $sub  = $plan['offer'] && $plan['offer_end'] ? ['Until ' . date('M j', strtotime($plan['offer_end']))] : [];
        if ($plan['billing'] === 'monthly') $sub[] = (int)$plan['commitment'] > 1 ? (int)$plan['commitment'] . '-month contract, paid monthly' : 'Paid monthly, no contract';
        else $sub[] = ($plan['bonus'] > 0 ? ($m - $plan['bonus']) . ' + ' . $plan['bonus'] . ' free month' . ($plan['bonus'] > 1 ? 's' : '') : $m . ' month' . ($m > 1 ? 's' : '')) . ($m > 1 ? ' · ' . $reg_peso(round($plan['amount'] / $m)) . '/mo' : '');
        if ($save > 0) $sub[] = 'Save ' . $reg_peso($save);
        if ($plan['premium']) $sub[] = 'Personal trainer';
        return '<label class="plan-card' . ($reg_pick === $id ? ' is-checked' : '') . '" for="plan' . $id . '">'
             . '<input type="radio" id="plan' . $id . '" name="plan_id" value="' . $id . '" data-price="' . $h($plan['amount']) . '"'
             .   ' data-name="' . $h($plan['name']) . '" data-term="' . $h($term) . '"'
             .   ($plan['offer'] ? ' data-offer="' . $h($plan['offer_end'] ? date('M j, Y', strtotime($plan['offer_end'])) : '') . '"' : '')
             .   ($reg_pick === $id ? ' checked' : '') . '>'
             . '<span class="plan-top">'
             .   ($plan['billing'] === 'monthly' ? '<span class="plan-tier">Monthly</span>' : '<span class="plan-tier is-premium">Paid in full</span>')
             .   ($plan['offer'] ? '<span class="plan-offer">Offer</span>' : '')
             .   '<i class="fas fa-circle-check plan-check" aria-hidden="true"></i>'
             . '</span>'
             . '<span class="plan-name">' . $h($plan['name']) . '</span>'
             . '<span class="plan-price">' . $reg_peso($plan['amount']) . ' <small>' . $h(jcPlanPer($plan)) . '</small></span>'
             . '<span class="plan-sub">' . $h(implode(' · ', $sub)) . '</span>'
             . '</label>';
    };
    $reg_offers  = array_filter($reg_plans, fn($p) => $p['offer']);
    $reg_regular = array_filter($reg_plans, fn($p) => !$p['offer']);
?>
                            <div class="plan-choice" id="planGrid" role="radiogroup" aria-labelledby="planLabel">
                                <?php if (!$reg_plans): ?>
                                <p class="plan-none">No membership plans are open for sign-up right now. Please contact the gym.</p>
                                <?php endif; ?>
                                <?php if ($reg_offers): ?>
                                <div class="plan-group-title"><i class="fas fa-star"></i> Special offers — new members only</div>
                                <div class="plan-grid"><?php foreach ($reg_offers as $plan) echo $reg_card($plan); ?></div>
                                <div class="plan-group-title">Membership plans</div>
                                <?php endif; ?>
                                <div class="plan-grid"><?php foreach ($reg_regular as $plan) echo $reg_card($plan); ?></div>
                                <?php if (jcSignupFees()): ?>
                                <p class="plan-fees"><i class="fas fa-id-card"></i> One-time for new members: <?= htmlspecialchars(jcSignupFeesText()) ?> — added to your first payment.</p>
                                <?php endif; ?>
                                <?php require_once __DIR__ . '/includes/pt_packages.php'; $reg_pt = jcPtPackagesOnSale(); ?>
                                <?php if (!empty($reg_pt)): ?>
                                <p class="plan-fees"><i class="fas fa-dumbbell"></i> Personal training is separate: <?= htmlspecialchars(implode(' · ', array_map(fn($p) => jcPtSessionsText($p['sessions']) . ' ' . $reg_peso($p['price']), $reg_pt))) ?>. Add a package at the front desk or in your member portal once you're approved.</p>
                                <?php endif; ?>
                            </div>
                            <div class="field-error" id="planError"></div>
                        </div>
                    </div>

                    <div class="btn-row-reg">
                        <button type="button" class="form-back" onclick="prevStep(4)">
                            <i class="fas fa-arrow-left"></i> Back
                        </button>
                        <button type="button" class="submit" onclick="nextStep(6)">
                            CONTINUE <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
                        </button>
                    </div>
                </div>

                <!-- ══ STEP 6: Terms & Conditions, Risk & Release, signature ══ -->
                <div class="form-step <?php echo ($current_step == 6) ? 'active' : ''; ?>" id="step6">
                    <?php if ($termsVersion && !empty($termsVersion['items'])): ?>
                    <input type="hidden" name="terms_version_id" value="<?php echo (int)$termsVersion['version_id']; ?>">
                    <div class="tc-head">JC FITNESS Terms and Conditions <span>Tick each box once read, or mark all</span></div>
                    <!-- Ticks / clears every item below (syncTcAll); unnamed, so only the items are posted -->
                    <label class="tc-all">
                        <input type="checkbox" id="tcAll" aria-describedby="tcCount">
                        <span class="tc-all-text"><strong>Mark all</strong> — I have read all <?php echo count($termsVersion['items']); ?> terms below</span>
                        <span class="tc-all-count" id="tcCount">0 of <?php echo count($termsVersion['items']); ?></span>
                    </label>
                    <?php foreach ($termsVersion['items'] as $no => $text): ?>
                    <label class="tc-item">
                        <input type="checkbox" name="tc_<?php echo (int)$no; ?>" value="1" class="tc-box">
                        <span><strong><?php echo (int)$no; ?>.</strong> <?php echo htmlspecialchars($text); ?></span>
                    </label>
                    <?php endforeach; ?>
                    <div class="field-error" id="tcError"></div>
                    <?php else: ?>
                    <div class="field-error" id="tcError">The Terms &amp; Conditions are unavailable right now — please try again later.</div>
                    <?php endif; ?>

                    <div class="section-divider"></div>

                    <div class="tc-head"><?php echo htmlspecialchars($regContent['risk_title']); ?></div>
                    <div class="risk-text">
                        <?php foreach ($regContent['risk_paragraphs'] as $p): ?><p><?php echo htmlspecialchars($p); ?></p><?php endforeach; ?>
                    </div>
                    <label class="tc-item">
                        <input type="checkbox" id="riskRelease" name="risk_release_accepted" value="1">
                        <span>I have read and agree to the JC Fitness Risk and Release. <span class="req">*</span></span>
                    </label>
                    <label class="tc-item">
                        <input type="checkbox" id="terms" name="terms_accepted" value="1">
                        <span>I have read the <button type="button" class="legal-link" onclick="openLegalModal('privacy', event)">Privacy Policy</button> and consent to JC Fitness collecting and processing my health declaration (PARQ) answers for safety purposes. <span class="req">*</span></span>
                    </label>
                    <div class="field-error" id="termsError"></div>

                    <div class="form-group" style="margin-top:16px;">
                        <label for="memberSignature">Signature — type your full name <span class="req">*</span></label>
                        <div class="ip">
                            <span class="ip-ic"><i class="fas fa-signature"></i></span>
                            <input type="text" id="memberSignature" name="member_signature" maxlength="150" placeholder="First and last name, as entered in step 1" autocomplete="off">
                        </div>
                        <div class="field-hint">Typing your full name counts as your signature. It signs the Terms &amp; Conditions, the Risk and Release, and your health declaration.</div>
                        <div class="field-error" id="signatureError"></div>
                    </div>

                    <div class="btn-row-reg">
                        <button type="button" class="form-back" onclick="prevStep(5)">
                            <i class="fas fa-arrow-left"></i> Back
                        </button>
                        <button type="button" class="submit" onclick="nextStep(7)">
                            CONTINUE <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
                        </button>
                    </div>
                </div>

                <!-- ══ STEP 7: Payment ══ -->
                <div class="form-step <?php echo ($current_step == 7) ? 'active' : ''; ?>" id="step7">

                    <div class="info-card">
                        <div class="info-card-header">Send payment to</div>
                        <div class="info-card-row">
                            <span>Amount</span>
                            <strong class="info-card-value" id="regAmountDue" data-fees="<?= htmlspecialchars((string)jcSignupFeesTotal()) ?>">Choose a plan in step 5</strong>
                        </div>
                        <?php $reg_fees = jcSignupFees(); if ($reg_fees): // one-time fees switched on in membership_fees ?>
                        <div class="info-card-row">
                            <span>Includes</span>
                            <strong>Plan + <?= htmlspecialchars(implode(' + ', array_map(fn($f) => $f['name'] . ' ₱' . number_format($f['amount'], 2), $reg_fees))) ?></strong>
                        </div>
                        <?php endif; ?>
                        <div class="info-card-row">
                            <span>GCash</span>
                            <strong class="info-card-value">09123456789 · JC Fitness Gym</strong>
                        </div>
                        <div class="info-card-row">
                            <span>BDO Bank Transfer</span>
                            <strong>Account No. 1234567890 · JC Fitness Gym</strong>
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom:20px;">
                        <label>Payment Method <span class="req">*</span></label>
                        <div class="radio-group">
                            <label class="radio-pill">
                                <input type="radio" name="payment_method" id="payGCash" value="GCash" required> GCash
                            </label>
                            <label class="radio-pill">
                                <input type="radio" name="payment_method" id="payBankTransfer" value="Bank Transfer"> Bank Transfer
                            </label>
                        </div>
                        <div class="field-error" id="paymentMethodError"></div>
                    </div>

                    <div id="onlinePaymentFields" style="display:none;">
                        <div class="field-grid">
                            <div class="form-group field-span">
                                <label for="referenceNumber">Reference / Transaction No. <span class="req">*</span></label>
                                <div class="ip">
                                    <span class="ip-ic"><i class="fas fa-receipt"></i></span>
                                    <input type="text" id="referenceNumber" name="reference_number" placeholder="e.g. GCash ref or bank transaction ID">
                                </div>
                                <div class="field-hint">Found on your payment receipt.</div>
                                <div class="field-error" id="referenceError"></div>
                            </div>

                            <div class="form-group field-span">
                                <label>Proof of Payment <span class="req">*</span></label>
                                <div class="file-drop" onclick="document.getElementById('proofFile').click()">
                                    <div class="file-drop-icon"><i class="fas fa-cloud-upload-alt"></i></div>
                                    <div class="file-drop-text"><span>Click to upload</span> a screenshot or receipt</div>
                                    <div class="file-drop-text" style="margin-top:4px; font-size:0.75rem; color:#c4c4d4;">JPG, PNG or PDF · Max 5MB</div>
                                </div>
                                <input type="file" id="proofFile" name="proof_of_payment" accept="image/*,.pdf" style="display:none;">
                                <div class="file-name-display" id="fileName"><i class="fas fa-check-circle"></i><span></span></div>
                                <div class="field-error" id="proofError"></div>
                            </div>
                        </div>
                    </div>

                    <div class="btn-row-reg">
                        <button type="button" class="form-back" onclick="prevStep(6)">
                            <i class="fas fa-arrow-left"></i> Back
                        </button>
                        <button type="submit" class="submit" id="registerBtn">
                            SIGN UP <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
                        </button>
                    </div>
                </div>

            </form>

            <!-- Hand-off form for the Google Identity Services credential — posts to a
                 separate endpoint since it needs its own request/redirect cycle. -->
            <form id="googleAuthFormRegister" method="POST" action="ajax/google_auth_handler.php" style="display:none;">
                <input type="hidden" name="credential" id="googleCredentialInputRegister">
                <input type="hidden" name="intent" value="register">
            </form>

            <div class="divider">
                <div class="div-line"></div>
                <span class="div-txt">ALREADY HAVE AN ACCOUNT?</span>
                <div class="div-line"></div>
            </div>

            <a href="login.php" class="signup js-to-login">Sign in &rarr;</a>

        </div>
    </aside>

</div><!-- .auth-shell -->

<?php if (!($pendingGoogleLink && !$pendingTwoFactor)): ?>
<!-- SIGN-IN CODE POP-UP — step 2 after the password or Google: members at
     every sign-in, staff when the PM turns it on (includes/auth.php). Opens
     over the sign-in page. Six boxes (otpBoxes) send as soon as the last
     digit is in; until the script runs the first box carries name="code" so
     a typed code still posts. data-otp = Auth::twoFactorScreen() for the
     timers. × / Esc / "Use a different account" cancel the sign-in. -->
<div class="otp-modal" id="otpModal" <?php echo $pendingTwoFactor ? '' : 'hidden'; ?>>
    <section class="otp-step" id="otpStep" role="dialog" aria-modal="true" aria-labelledby="otpTitle"
             data-otp="<?php echo $otpEsc(json_encode($otpInfo ?: new stdClass())); ?>">
        <a href="login.php?cancel_2fa=1" class="otp-close js-otp-cancel" aria-label="Cancel sign-in"><i class="fas fa-xmark" aria-hidden="true"></i></a>

        <div class="otp-hero">
            <div class="otp-mail" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="m3.8 7.2 8.2 6.1 8.2-6.1"/></svg>
                <span class="otp-mail-dot">1</span>
            </div>
            <div class="overline">
                <span class="overline-dot"></span>
                <span class="overline-txt">Step 2 of 2 &middot; Verify it's you</span>
            </div>
            <h1 class="f-title" id="otpTitle">CHECK YOUR EMAIL</h1>
            <p class="f-sub">Enter the 6-digit code we sent to <strong class="otp-addr" id="otpEmail"><?php echo $otpEsc($otpInfo['email'] ?? ''); ?></strong></p>
        </div>

        <form method="POST" action="login.php" id="twoFactorForm" novalidate>
            <?php echo csrf_field(); ?>
            <input type="hidden" name="form_type" value="login">
            <input type="hidden" id="twoFactorCode">
            <div class="otp-field">
                <div class="otp-field-top">
                    <label id="twoFactorLabel" for="otpDigit1">Sign-in code</label>
                    <span class="otp-timer" id="otpTimer"><i class="far fa-clock" aria-hidden="true"></i><span id="otpTimerText">Expires in <b>10:00</b></span></span>
                </div>
                <div class="otp-boxes otp-boxes--fill otp-boxes--split<?php echo $otpError ? ' is-error' : ''; ?>"
                     id="twoFactorBoxes" role="group" aria-labelledby="twoFactorLabel">
                    <?php for ($otpI = 1; $otpI <= 6; $otpI++): ?>
                    <input type="text" class="otp-box" id="otpDigit<?php echo $otpI; ?>" inputmode="numeric" pattern="[0-9]*"
                           <?php echo $otpI === 1 ? 'name="code" autocomplete="one-time-code"' . ($pendingTwoFactor ? ' autofocus' : '') : 'autocomplete="off"'; ?>
                           aria-label="Digit <?php echo $otpI; ?> of 6">
                    <?php if ($otpI === 3): ?><span class="otp-sep" aria-hidden="true"></span><?php endif; ?>
                    <?php endfor; ?>
                </div>
                <p class="otp-msg<?php echo $otpError ? ' is-error' : ($otpNote ? ' is-ok' : ''); ?>" id="twoFactorError" role="alert"><?php echo $otpEsc($otpError ?: $otpNote); ?></p>
            </div>

            <!-- Auth::trustThisDevice(): this browser skips the code until the trust
                 expires or the password changes. Offered to staff, and to members
                 only when the PM asks members for a code on new devices only. -->
            <label class="rem-row trust-row" for="trustDevice" id="otpTrust" <?php echo !empty($otpInfo['trust_days']) ? '' : 'hidden'; ?>>
                <input type="checkbox" class="chk" id="trustDevice" name="trust_device" value="1" checked>
                <span class="chk-lbl">
                    Trust this device for <span id="otpTrustDays"><?php echo (int)($otpInfo['trust_days'] ?? 30); ?></span> days
                    <span class="trust-hint">You won't need a code here again. Untick this on a shared or public computer.</span>
                </span>
            </label>

            <button type="submit" class="submit" id="twoFactorSubmitBtn">
                <span class="submit-label">VERIFY &amp; SIGN IN</span>
                <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
            </button>
        </form>

        <a class="otp-mailapp" id="otpMailApp" href="<?php echo $otpEsc($otpInfo['mail']['url'] ?? '#'); ?>" target="_blank" rel="noopener" <?php echo !empty($otpInfo['mail']) ? '' : 'hidden'; ?>>
            <i class="fas fa-envelope-open-text" aria-hidden="true"></i>
            <span id="otpMailLabel">Open <?php echo $otpEsc($otpInfo['mail']['label'] ?? 'your email'); ?></span>
            <i class="fas fa-arrow-up-right-from-square otp-ext" aria-hidden="true"></i>
        </a>

        <div class="otp-foot">
            <form method="POST" action="login.php" id="otpResendForm" class="otp-resend-form">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="form_type" value="login">
                <input type="hidden" name="resend_2fa" value="1">
                <span>Didn't get it?</span>
                <button type="submit" class="otp-link" id="otpResendBtn">Resend code</button>
            </form>
            <a href="login.php?cancel_2fa=1" class="otp-switch js-otp-cancel"><i class="fas fa-arrow-left" aria-hidden="true"></i>Use a different account</a>
        </div>
        <p class="otp-tip"><i class="fas fa-circle-info" aria-hidden="true"></i><span>Not in your inbox? Check Spam or Promotions. The code works once and expires after 10 minutes.</span></p>
    </section>
</div>
<?php endif; ?>

<?php
// Demo Accounts shortcut: a local-dev convenience only. Not rendered on a
// published site (APP_ENV=production) or for anyone who isn't on this machine.
// It fills the email only. Passwords never go into the page, since a tunnel
// that rewrites Host to localhost would otherwise hand them to the public.
$jcShowDemoAccounts = APP_ENV !== 'production'
    && in_array(strtolower($_SERVER['SERVER_NAME'] ?? ''), ['localhost', '127.0.0.1'], true)
    && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if ($jcShowDemoAccounts): ?>
<!-- DEMO PILL -->
<button class="demo-pill" id="demoBtn" aria-haspopup="dialog">
    <span class="pill-dot"></span>
    Demo Accounts
</button>

<!-- MODAL -->
<div class="overlay" id="overlay" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
    <div class="modal">

        <div class="modal-head">
            <div class="modal-head-row">
                <!-- Logo in modal header — matches black background perfectly -->
                <img class="modal-logo" src="assets/images/logo2.png" alt="JC Fitness" id="modalTitle">
                <button class="modal-close" id="closeModal" aria-label="Close">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <p class="modal-hint">Click any card to fill the email, then type the password</p>
        </div>

        <div class="modal-body">
            <div class="acct-row" data-email="jcfitnessgym1@gmail.com"
                 role="button" tabindex="0" aria-label="Project Manager demo account">
                <div class="acct-av"><i class="fas fa-briefcase"></i></div>
                <div class="acct-info">
                    <div class="acct-role">Project Manager</div>
                    <div class="acct-email">jcfitnessgym1@gmail.com</div>
                </div>
                <i class="fas fa-arrow-right acct-arr"></i>
            </div>
            <div class="acct-row" data-email="dark.aphxel@gmail.com"
                 role="button" tabindex="0" aria-label="Club Admin, Main Branch demo account">
                <div class="acct-av"><i class="fas fa-building"></i></div>
                <div class="acct-info">
                    <div class="acct-role">Club Admin · Main</div>
                    <div class="acct-email">dark.aphxel@gmail.com</div>
                </div>
                <i class="fas fa-arrow-right acct-arr"></i>
            </div>
            <div class="acct-row" data-email="daphxel@gmail.com"
                 role="button" tabindex="0" aria-label="Club Admin, Annex demo account">
                <div class="acct-av"><i class="fas fa-building"></i></div>
                <div class="acct-info">
                    <div class="acct-role">Club Admin · Annex</div>
                    <div class="acct-email">daphxel@gmail.com</div>
                </div>
                <i class="fas fa-arrow-right acct-arr"></i>
            </div>
            <div class="acct-row" data-email="mark.bautista@demo.jcfitness.test"
                 role="button" tabindex="0" aria-label="Trainer demo account">
                <div class="acct-av"><i class="fas fa-dumbbell"></i></div>
                <div class="acct-info">
                    <div class="acct-role">Trainer (demo)</div>
                    <div class="acct-email">mark.bautista@demo.jcfitness.test</div>
                </div>
                <i class="fas fa-arrow-right acct-arr"></i>
            </div>
            <div class="acct-row" data-email="jmgdeleon@kld.edu.ph"
                 role="button" tabindex="0" aria-label="Member demo account">
                <div class="acct-av"><i class="fas fa-person-running"></i></div>
                <div class="acct-info">
                    <div class="acct-role">Member</div>
                    <div class="acct-email">jmgdeleon@kld.edu.ph</div>
                </div>
                <i class="fas fa-arrow-right acct-arr"></i>
            </div>
        </div>

    </div>
</div>
<?php endif; ?>

<!-- Registration submit spinner -->
<div class="loading-overlay" id="loadingOverlay">
    <div class="spinner"></div>
    <div class="loading-text">Processing your registration…</div>
</div>

<!-- Terms & Privacy modal -->
<div class="legal-modal-backdrop" id="legalModalBackdrop" onclick="if (event.target === this) closeLegalModal();">
    <div class="legal-modal" role="dialog" aria-modal="true" aria-labelledby="legalModalTitle">
        <div class="legal-modal-header">
            <h3 id="legalModalTitle">Terms & Conditions</h3>
            <button type="button" class="legal-modal-close" onclick="closeLegalModal()" aria-label="Close">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="legal-modal-body" id="legalModalBody"></div>
        <div class="legal-modal-footer">
            <button type="button" class="form-back" onclick="closeLegalModal()">Close</button>
            <button type="button" class="submit" style="width:auto; padding:0 22px; height:44px; font-size:1rem;" onclick="agreeFromLegalModal()">
                <i class="fas fa-check"></i> I Agree
            </button>
        </div>
    </div>
</div>

<!-- Resume-or-start-over draft modal — deliberately no close button and not
     wired into the Escape-key handler below, so it's a true blocking choice
     rather than a dismissible notice. -->
<div class="legal-modal-backdrop" id="resumeDraftModalBackdrop">
    <div class="legal-modal" role="dialog" aria-modal="true" aria-labelledby="resumeDraftModalTitle" style="max-width:440px;">
        <div class="legal-modal-header">
            <h3 id="resumeDraftModalTitle">Continue your registration?</h3>
        </div>
        <div class="legal-modal-body">
            <p>You have an unfinished registration at <strong>Step <span id="resumeDraftStepNum"></span> of 7</strong>. Continue where you left off, or start over?</p>
        </div>
        <div class="legal-modal-footer">
            <button type="button" class="form-back" onclick="startOverDraft()">Start Over</button>
            <button type="button" class="submit" style="width:auto; padding:0 22px; height:44px; font-size:1rem;" onclick="continueDraft()">
                Continue <i class="fas fa-arrow-right"></i>
            </button>
        </div>
    </div>
</div>

<?php if ($showRegisterPrompt): ?>
<!-- "No account found for this Google account" prompt — offers to carry
     the already-verified identity straight into the registration wizard. -->
<div class="legal-modal-backdrop active">
    <div class="legal-modal" role="dialog" aria-modal="true" aria-labelledby="noAccountModalTitle" style="max-width:440px;">
        <div class="legal-modal-header">
            <h3 id="noAccountModalTitle">No account found</h3>
        </div>
        <div class="legal-modal-body">
            <p>We don't have an account for <strong><?php echo htmlspecialchars($googleData['email']); ?></strong> yet. Would you like to create one?</p>
        </div>
        <div class="legal-modal-footer">
            <a href="login.php?cancel_google=1&redirect_mode=login" class="form-back" style="display:inline-flex; align-items:center; justify-content:center; text-decoration:none;">Use a different account</a>
            <a href="login.php?mode=register" class="submit" style="width:auto; padding:0 22px; height:44px; font-size:1rem; display:inline-flex; align-items:center; justify-content:center; text-decoration:none;">
                Create Account <i class="fas fa-arrow-right"></i>
            </a>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Email OTP verification modal (manual registration only) — a dedicated,
     hard-to-miss dialog instead of a small strip tucked under the email
     field. Opened by sendRegistrationOtp() on a successful send. -->
<div class="legal-modal-backdrop" id="emailOtpModalBackdrop">
    <div class="legal-modal" role="dialog" aria-modal="true" aria-labelledby="emailOtpModalTitle" style="max-width:420px;">
        <div class="legal-modal-header">
            <h3 id="emailOtpModalTitle">Verify your email</h3>
        </div>
        <div class="legal-modal-body otp-body">
            <div class="otp-icon"><i class="fas fa-envelope-open-text"></i></div>
            <p>We sent a 6-digit code to<br><strong id="emailOtpModalEmail"></strong></p>
            <!-- One box per digit; JS joins them (otpBoxes). Only the first
                 box takes autofill so a suggested code lands whole and is
                 spread across the rest. -->
            <div class="otp-boxes" id="regOtpBoxes" role="group" aria-label="6-digit verification code">
                <?php for ($otpI = 1; $otpI <= 6; $otpI++): ?>
                <input type="text" class="otp-box" inputmode="numeric" pattern="[0-9]*"
                       autocomplete="<?php echo $otpI === 1 ? 'one-time-code' : 'off'; ?>"
                       aria-label="Digit <?php echo $otpI; ?> of 6">
                <?php endfor; ?>
            </div>
            <div class="field-hint otp-status" id="emailOtpStatus"></div>
            <p class="otp-resend">Didn't get it? <a href="#" id="resendOtpLink" class="legal-link" onclick="sendRegistrationOtp(event)">Resend code</a></p>
        </div>
        <div class="legal-modal-footer">
            <button type="button" class="form-back" onclick="closeEmailOtpModal()">Cancel</button>
            <button type="button" class="submit" id="emailOtpModalVerifyBtn" style="width:auto; padding:0 22px; height:44px; font-size:1rem;" onclick="verifyRegistrationOtpFromModal()">
                Verify <i class="fas fa-arrow-right"></i>
            </button>
        </div>
    </div>
</div>

<script>
    // ══════════════════════════════════════════
    // LOADER — leaves as soon as the page is parsed (it no longer waits for
    // Google's scripts and images to finish loading), with a hard fallback so
    // its animated red bar can never linger on screen.
    // ══════════════════════════════════════════
    (function () {
        var hidden = false;
        window.hideLoader = function () {
            if (hidden) return;
            hidden = true;
            var l = document.getElementById('loader');
            if (l) l.classList.add('gone');
        };
        document.addEventListener('DOMContentLoaded', function () { setTimeout(window.hideLoader, 120); });
        setTimeout(window.hideLoader, 1200);
    })();

    // ══════════════════════════════════════════
    // MODE SWITCHING (sliding panel)
    // ══════════════════════════════════════════
    const authShell     = document.getElementById('authShell');
    const brandOverlay  = document.getElementById('brandOverlay');
    const brandEdgeGlow = document.getElementById('brandEdgeGlow');

    // The slide and word animations play whenever the brand panel is on
    // screen (992px and up) — including with the system's "reduce motion"
    // setting on, which had them frozen on many Windows PCs.
    function panelEffectsActive() {
        return window.innerWidth >= 992;
    }

    // ── Headline word-stagger animation ───────
    const heroLogin    = document.getElementById('heroLogin');
    const heroRegister = document.getElementById('heroRegister');
    let heroAnimating = false;

    const HERO_EXIT_DURATION = 350;
    const HERO_EXIT_STAGGER  = 60;
    const HERO_EXIT_TOTAL    = HERO_EXIT_DURATION + HERO_EXIT_STAGGER * 3; // last word (--i:3) finishes

    const HERO_ENTER_SYNC_DELAY = 430; // ~50-60% of the .8s panel slide
    const HERO_ENTER_STAGGER    = 90;
    const HERO_ENTER_DURATION   = 500;
    const HERO_ENTER_TOTAL      = HERO_ENTER_SYNC_DELAY + HERO_ENTER_STAGGER * 3 + HERO_ENTER_DURATION;

    const PANEL_DURATION = 800; // matches .brand-overlay's transition duration

    function setSwitchLock(locked) {
        document.querySelectorAll('.js-to-register, .js-to-login').forEach(function (el) {
            el.style.pointerEvents = locked ? 'none' : '';
            el.style.opacity = locked ? '.6' : '';
        });
    }

    // Outgoing words always slide up-and-out; incoming words always slide
    // up-from-below — regardless of which direction the switch is going —
    // so both directions play identically. That only works because the
    // "waiting" resting state (see .hl-word in CSS) is always the
    // below-the-slot position; nothing here ever animates downward.
    function animateHero(toMode) {
        const outgoing = toMode === 'register' ? heroLogin : heroRegister;
        const incoming = toMode === 'register' ? heroRegister : heroLogin;
        const outWords = outgoing.querySelectorAll('.hl-word');
        const inWords  = incoming.querySelectorAll('.hl-word');

        // Brand panel (and its headline) is hidden below 992px — sync state
        // right away instead of holding the lock for a timeline nobody sees.
        if (!panelEffectsActive()) {
            outWords.forEach(function (w) { w.classList.remove('is-visible'); });
            outgoing.classList.add('hero-hidden');
            incoming.classList.remove('hero-hidden');
            inWords.forEach(function (w) { w.classList.add('is-visible'); });
            return;
        }

        heroAnimating = true;
        setSwitchLock(true);

        outWords.forEach(function (w) {
            w.classList.remove('is-visible');
            w.classList.add('is-leaving');
        });

        setTimeout(function () {
            outgoing.classList.add('hero-hidden');
            outWords.forEach(function (w) { w.classList.remove('is-leaving'); });
        }, HERO_EXIT_TOTAL);

        setTimeout(function () {
            incoming.classList.remove('hero-hidden');
            inWords.forEach(function (w) { w.classList.add('is-visible'); });
        }, HERO_ENTER_SYNC_DELAY);

        setTimeout(function () {
            heroAnimating = false;
            setSwitchLock(false);
        }, HERO_ENTER_TOTAL);
    }

    function setMode(mode, push) {
        const current = authShell.classList.contains('register-mode') ? 'register' : 'login';
        if (current === mode) {
            if (push !== false) {
                const url = mode === 'register' ? 'login.php?mode=register' : 'login.php';
                history.pushState({ mode: mode }, '', url);
            }
            return;
        }
        if (heroAnimating) return;

        if (mode === 'register') {
            authShell.classList.add('register-mode');
        } else {
            authShell.classList.remove('register-mode');
        }

        // Transient "weight" dip (panel) + widen-and-glow (red edge) for the
        // duration of the slide only — settles back once it lands.
        if (panelEffectsActive()) {
            brandOverlay.classList.add('panel-pulse');
            brandEdgeGlow.classList.add('panel-pulse');
            setTimeout(function () {
                brandOverlay.classList.remove('panel-pulse');
                brandEdgeGlow.classList.remove('panel-pulse');
            }, PANEL_DURATION);
        }

        animateHero(mode);
        if (push !== false) {
            const url = mode === 'register' ? 'login.php?mode=register' : 'login.php';
            history.pushState({ mode: mode }, '', url);
        }
    }

    document.querySelectorAll('.js-to-register').forEach(function (el) {
        el.addEventListener('click', function (e) { e.preventDefault(); setMode('register', true); });
    });
    document.querySelectorAll('.js-to-login').forEach(function (el) {
        el.addEventListener('click', function (e) { e.preventDefault(); setMode('login', true); });
    });

    window.addEventListener('popstate', function (e) {
        const params = new URLSearchParams(location.search);
        const m = (e.state && e.state.mode) || (params.get('mode') === 'register' ? 'register' : 'login');
        setMode(m, false);
    });

    // Let the initial mode render with no transition, then re-enable animation
    // for subsequent user-triggered toggles.
    requestAnimationFrame(function () {
        requestAnimationFrame(function () { authShell.classList.remove('no-anim'); });
    });

    // ══════════════════════════════════════════
    // GOOGLE SIGN-IN (both login + register buttons share one callback;
    // which one fired is inferred from which panel is currently active)
    // ══════════════════════════════════════════
    function handleGoogleCredential(response) {
        const intent = authShell.classList.contains('register-mode') ? 'register' : 'login';
        document.getElementById(intent === 'register' ? 'googleCredentialInputRegister' : 'googleCredentialInputLogin').value = response.credential;
        // No intermediate "Continue as X" confirmation for either intent —
        // submit straight away. Google's own account chooser is what already
        // let the user pick which identity to use before we ever get here.
        document.getElementById('loadingOverlay').classList.add('active');
        document.getElementById(intent === 'register' ? 'googleAuthFormRegister' : 'googleAuthFormLogin').submit();
    }

    // ══════════════════════════════════════════
    // LOGIN — password toggle
    // ══════════════════════════════════════════
    const pwInput  = document.getElementById('password');
    const pwToggle = document.getElementById('togglePassword');
    const pwIcon   = document.getElementById('toggleIcon');
    if (pwToggle) {
        pwToggle.addEventListener('click', () => {
            const show = pwInput.type === 'password';
            pwInput.type  = show ? 'text' : 'password';
            pwIcon.className = show ? 'far fa-eye-slash' : 'far fa-eye';
            pwToggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        });
    }

    // ══════════════════════════════════════════
    // LOGIN — signs in with fetch, so a wrong password shows its error right
    // above the fields and keeps the email typed, with no page reload. Each
    // attempt carries a fresh, invisible reCAPTCHA v3 token (action 'login')
    // that login.php checks before the password — no checkbox. When Google
    // thinks it may be a bot, its picture puzzle pops up first; a refusal is
    // just an error above the fields and Sign In can be retried.
    // A sign-in that needs its emailed code opens the code pop-up over the
    // form (showOtpStep); success is a real page load. Without JS the form
    // still posts the classic way (login.php's $isAjaxLogin).
    // ══════════════════════════════════════════
    const loginForm = document.getElementById('loginForm');
    if (loginForm) {
        const loginBtn = document.getElementById('loginSubmitBtn');
        // state: 'checking' (getting the reCAPTCHA token), 'sending' (being checked on the server) or false
        const setLoginBusy = (state) => {
            loginBtn.disabled = !!state;
            loginBtn.querySelector('.submit-label').textContent = state === 'checking' ? 'VERIFYING' : state ? 'SIGNING IN' : 'SIGN IN';
            loginBtn.querySelector('.s-arrow i').className = state ? 'fas fa-circle-notch fa-spin' : 'fas fa-arrow-right';
        };
        window.jcLoginReady = () => setLoginBusy(false);
        const clearLoginError = () => {
            loginForm.closest('.form-wrap').querySelectorAll('.alert').forEach(a => a.remove());
            loginForm.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
        };
        // Server messages may hold a link (e.g. the terminated-membership one), same as the PHP render
        const showLoginError = (html, field) => {
            clearLoginError();
            const alert = document.createElement('div');
            alert.className = 'alert alert-danger';
            alert.setAttribute('role', 'alert');
            alert.innerHTML = '<i class="fas fa-circle-exclamation"></i><span></span>';
            alert.querySelector('span').innerHTML = html;
            loginForm.querySelector('.field').before(alert);
            if (field) {
                field.classList.add('is-invalid');
                field.closest('.ip').animate(
                    [{ transform: 'none' }, { transform: 'translateX(-6px)' }, { transform: 'translateX(6px)' },
                     { transform: 'translateX(-4px)' }, { transform: 'translateX(4px)' }, { transform: 'none' }],
                    { duration: 380, easing: 'ease-in-out' });
            }
        };
        ['email', 'password'].forEach(n => loginForm[n].addEventListener('input', () => loginForm[n].classList.remove('is-invalid')));

        loginForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (loginBtn.disabled) return;
            const email = loginForm.email, pw = loginForm.password;
            if (!email.value.trim() || !pw.value) {
                const empty = email.value.trim() ? pw : email;
                showLoginError('Please enter your email and password.', empty);
                empty.focus();
                return;
            }
            setLoginBusy('checking');
            // The form + reCAPTCHA's fields: a new invisible token every attempt,
            // then Google's picture puzzle's answer if it asks (jc-captcha.js)
            const post = async (captcha) => {
                const fd = new FormData(loginForm);
                fd.append('ajax', '1');
                for (const k in captcha) fd.append(k, captcha[k]);
                setLoginBusy('sending');
                const res = await fetch('login.php', {
                    method: 'POST', body: fd, credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                if (res.redirected) return { redirect: res.url };   // already signed in (another tab)
                return res.json();
            };
            let data;
            try {
                data = window.JcCaptcha ? await JcCaptcha.send('login', post, () => setLoginBusy('checking')) : await post({});
            } catch (err) {
                setLoginBusy(false);
                showLoginError(err && err.captcha ? err.message : "We couldn't reach the server. Check your connection and try again.");
                return;
            }
            // The emailed sign-in code comes next — the code pop-up, over this form
            if (data.requires_2fa && data.otp) { clearLoginError(); setLoginBusy(false); showOtpStep(data.otp); return; }
            // Dashboard — the button stays busy while it loads
            if (data.redirect) { location.href = data.redirect; return; }
            if (data.reload) { location.reload(); return; }
            setLoginBusy(false);
            const wrongPassword = data.field === 'password';
            showLoginError(data.message || 'Sign in failed. Please try again.', wrongPassword ? pw : null);
            if (wrongPassword) {
                pw.focus();
                pw.select(); // typing replaces it; a click fixes a typo
            }
        });
        // Back button (bfcache) must not show a stuck "SIGNING IN"
        window.addEventListener('pageshow', (e) => { if (e.persisted) setLoginBusy(false); });
    }

    // ══════════════════════════════════════════
    // 6-BOX CODE ENTRY — the login 2FA pop-up below and the sign-up email
    // check (regOtp) share this. One digit per .otp-box: typing advances,
    // Backspace steps back, a paste/autofill is spread across the boxes,
    // and onComplete runs once every box holds a digit (Enter runs it too).
    // ══════════════════════════════════════════
    function otpBoxes(group, onComplete) {
        const boxes = group ? Array.from(group.querySelectorAll('.otp-box')) : [];
        const api = {
            boxes,
            code: () => boxes.map(b => b.value).join(''),
            firstEmpty: () => boxes.findIndex(b => !b.value),
            set(box, digit) {
                box.value = digit;
                box.dataset.v = digit;
                box.classList.toggle('filled', digit !== '');
            },
            clear() { boxes.forEach(b => api.set(b, '')); },
            state(name) {
                if (!group) return;
                group.classList.remove('is-error', 'is-success');
                if (name) {
                    void group.offsetWidth; // reflow so a repeat error replays the shake
                    group.classList.add('is-' + name);
                }
            },
            busy(on) {
                if (!group) return;
                group.classList.toggle('is-busy', on);
                boxes.forEach(b => { b.readOnly = on || group.classList.contains('is-off'); });
            },
            // Greyed out and read-only (a code that expired or is locked out)
            off(on) {
                if (!group) return;
                group.classList.toggle('is-off', on);
                boxes.forEach(b => { b.readOnly = on || group.classList.contains('is-busy'); });
            },
            focus(index) {
                const box = boxes[Math.max(0, Math.min(index, boxes.length - 1))];
                if (box) box.focus();
            },
            // Writes digits starting at `index`, then moves to the next empty
            // box — or hands off to onComplete once all of them are in.
            fill(index, digits) {
                api.state('');
                for (let i = 0; i < digits.length && index + i < boxes.length; i++) {
                    api.set(boxes[index + i], digits[i]);
                }
                let next = boxes.findIndex((b, i) => i >= index && !b.value);
                if (next === -1) next = api.firstEmpty();
                if (next !== -1) { api.focus(next); return; }
                api.focus(Math.min(index + digits.length, boxes.length - 1));
                onComplete();
            }
        };
        boxes.forEach((box, i) => {
            box.addEventListener('focus', () => box.select());
            box.addEventListener('keydown', (e) => {
                // Read-only (busy / off): moving around and Enter still work
                if (box.readOnly && (e.key === 'Backspace' || e.key === 'Delete')) { e.preventDefault(); return; }
                if (e.key === 'Backspace') {
                    if (!box.value && i > 0) {
                        e.preventDefault();
                        api.set(boxes[i - 1], '');
                        boxes[i - 1].focus();
                    }
                } else if (e.key === 'Delete') {
                    e.preventDefault();
                    api.set(box, '');
                } else if (e.key === 'ArrowLeft' && i > 0) {
                    e.preventDefault();
                    boxes[i - 1].focus();
                } else if (e.key === 'ArrowRight' && i < boxes.length - 1) {
                    e.preventDefault();
                    boxes[i + 1].focus();
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    onComplete();
                }
            });
            box.addEventListener('input', (e) => {
                if (e.inputType && e.inputType.startsWith('delete')) {
                    api.set(box, '');
                    api.state('');
                    return;
                }
                // A typed key replaces this box's digit; anything longer
                // (autofill, keyboard suggestion) is spread across the boxes.
                const raw = (e.inputType === 'insertText' && e.data != null) ? e.data : box.value;
                const digits = raw.replace(/\D/g, '');
                if (!digits) { box.value = box.dataset.v || ''; return; }
                api.fill(i, digits);
            });
            box.addEventListener('paste', (e) => {
                e.preventDefault();
                if (box.readOnly) return;
                const digits = (e.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '');
                if (!digits) return;
                // A whole code always starts from the first box.
                api.fill(digits.length >= boxes.length ? 0 : i, digits.slice(0, boxes.length));
            });
        });
        return api;
    }

    // ══════════════════════════════════════════
    // SIGN-IN CODE POP-UP (#otpModal > #otpStep) — step 2 after the password
    // or Google. Open from the server while a code is pending, or opened in
    // place by showOtpStep() after a fetch sign-in. The six boxes send as soon
    // as the last digit is in — never a short code: the server would count it
    // toward the lockout. Wrong code → shake, clear, tries left; expired or
    // cancelled → the button sends a new code; locked → wait it out. The
    // timers count down from the server's seconds (Auth::twoFactorScreen).
    // × / Esc / "Use a different account" cancel the sign-in and close it.
    // ══════════════════════════════════════════
    const otpModal = document.getElementById('otpModal');
    const otpStep  = document.getElementById('otpStep');
    const tfaForm  = document.getElementById('twoFactorForm');
    const otpScreen = (otpModal && otpStep && tfaForm) ? (() => {
        const btn     = document.getElementById('twoFactorSubmitBtn');
        const label   = btn.querySelector('.submit-label');
        const arrow   = btn.querySelector('.s-arrow i');
        const msg     = document.getElementById('twoFactorError');
        const hidden  = document.getElementById('twoFactorCode');
        const timer   = document.getElementById('otpTimer');
        const timerTx = document.getElementById('otpTimerText');
        const emailEl = document.getElementById('otpEmail');
        const trust   = document.getElementById('otpTrust');
        const trustN  = document.getElementById('otpTrustDays');
        const mailBtn = document.getElementById('otpMailApp');
        const mailLbl = document.getElementById('otpMailLabel');
        const rForm   = document.getElementById('otpResendForm');
        const rBtn    = document.getElementById('otpResendBtn');
        const S = { expiresAt: 0, resendAt: 0, state: 'ready', busy: false, resending: false, ticker: null };
        const clock = (s) => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
        const NET = "We couldn't reach the server. Check your connection and try again.";

        const setMsg = (text, tone) => {
            msg.textContent = text || '';
            msg.className = 'otp-msg' + (text && tone ? ' is-' + tone : '');
        };
        const setBtn = (text, icon, disabled) => {
            label.textContent = text;
            arrow.className = icon;
            btn.disabled = !!disabled;
        };
        // 'ready' | 'expired' (button sends a new code) | 'locked' | 'done'
        const setState = (name, text, tone) => {
            S.state = name;
            boxes.off(name === 'expired' || name === 'locked');
            btn.classList.toggle('is-done', name === 'done');
            if (name === 'done')         { boxes.state('success'); setBtn('SIGNED IN', 'fas fa-check', true); }
            else if (name === 'expired') { setBtn('SEND A NEW CODE', 'fas fa-rotate-right', false); }
            else if (name === 'locked')  { setBtn('TRY AGAIN LATER', 'fas fa-lock', true); }
            else                         { setBtn('VERIFY & SIGN IN', 'fas fa-arrow-right', false); }
            if (text !== undefined) setMsg(text, tone);
            tick();
        };
        const setBusy = (on) => {
            S.busy = on;
            boxes.busy(on);
            if (on) setBtn('VERIFYING', 'fas fa-circle-notch fa-spin', true);
            else if (S.state === 'ready') setBtn('VERIFY & SIGN IN', 'fas fa-arrow-right', false);
        };

        // Once a second: the expiry chip, "Resend in 0:24", and the expired state
        function tick() {
            const now  = Date.now();
            const left = Math.max(0, Math.round((S.expiresAt - now) / 1000));
            const wait = Math.max(0, Math.ceil((S.resendAt - now) / 1000));
            if (S.state === 'ready' && !S.busy && S.expiresAt && left === 0) {
                // A dead code: empty the boxes and hand the keyboard to "Send a new code"
                const typing = document.activeElement && document.activeElement.classList.contains('otp-box');
                boxes.clear();
                setState('expired', 'This code has expired. Send yourself a new one.', 'warn');
                if (typing) btn.focus();
                return;
            }
            const out  = S.state === 'expired' || left === 0;
            const done = S.state === 'done';
            timer.classList.toggle('is-out', out && !done);
            timer.classList.toggle('is-low', !out && !done && left <= 60);
            timer.classList.toggle('is-done', done);
            timer.querySelector('i').className = done ? 'fas fa-circle-check' : 'far fa-clock';
            timerTx.innerHTML = S.state === 'done' ? '<b>Verified</b>' : out ? '<b>Code expired</b>' : 'Expires in <b>' + clock(left) + '</b>';
            rBtn.disabled = S.resending || S.state === 'locked' || S.state === 'done' || wait > 0;
            rBtn.textContent = S.resending ? 'Sending…' : wait > 0 ? 'Resend in ' + clock(wait) : 'Resend code';
            if (S.state === 'expired' && !S.resending) {
                setBtn(wait > 0 ? 'NEW CODE IN ' + clock(wait) : 'SEND A NEW CODE', 'fas fa-rotate-right', wait > 0);
            }
        }

        // Auth::twoFactorScreen(): email, expires_in, resend_in, trust_days, mail
        function apply(info) {
            if (!info) return;
            const now = Date.now();
            if (info.expires_in !== undefined) S.expiresAt = now + info.expires_in * 1000;
            if (info.resend_in !== undefined) S.resendAt = now + info.resend_in * 1000;
            if (info.email) emailEl.textContent = info.email;
            const days = info.trust_days || 0;
            trust.hidden = !days;
            if (days) trustN.textContent = days;
            if (info.mail && info.mail.url) {
                mailBtn.href = info.mail.url;
                mailLbl.textContent = 'Open ' + info.mail.label;
                mailBtn.hidden = false;
            } else {
                mailBtn.hidden = true;
            }
        }

        function start(info) {
            apply(info);
            if (!S.ticker) S.ticker = setInterval(tick, 1000);
            if (S.expiresAt && S.expiresAt <= Date.now()) setState('expired', 'This code has expired. Send yourself a new one.', 'warn');
            else tick();
            setTimeout(() => { if (S.state === 'ready') boxes.focus(Math.max(0, boxes.firstEmpty())); }, 60);
        }

        async function post(form, extra) {
            const fd = new FormData(form);
            fd.append('ajax', '1');
            for (const k in (extra || {})) fd.set(k, extra[k]);
            const res = await fetch('login.php', {
                method: 'POST', body: fd, credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (res.redirected) { location.href = res.url; return null; }   // signed in meanwhile (another tab)
            return res.json();
        }

        // The code screen sat too long (or the account is gone): back to step 1
        function restart(text) {
            setState('locked', text || 'Your sign-in timed out. Please sign in again.', 'warn');
            setTimeout(() => { location.href = 'login.php?cancel_2fa=1'; }, 1800);
        }

        async function send() {
            if (S.busy || S.state === 'locked' || S.state === 'done') return;
            if (S.state === 'expired') { resend(); return; }
            const code = boxes.code();
            if (code.length !== boxes.boxes.length) {
                boxes.state('error');
                setMsg('Enter all 6 digits of your code.', 'error');
                boxes.focus(boxes.firstEmpty());
                return;
            }
            hidden.value = code;
            setBusy(true);
            setMsg('Checking your code…');
            let data;
            try { data = await post(tfaForm, { code }); }
            catch (e) { setBusy(false); setMsg(NET, 'error'); return; }
            if (!data) return;
            setBusy(false);
            if (data.success && data.redirect) {
                if (document.activeElement && document.activeElement.blur) document.activeElement.blur();
                setState('done', "You're verified. Signing you in…", 'ok');
                setTimeout(() => { location.href = data.redirect; }, 700);
                return;
            }
            if (data.restart) { restart(data.message); return; }
            apply(data.otp);
            boxes.clear();
            if (data.locked)  { setState('locked', data.message, 'error'); return; }
            if (data.expired) { setState('expired', data.message, 'warn'); return; }
            boxes.state('error');
            setMsg(data.message || "That code isn't right.", 'error');
            boxes.focus(0);
        }

        async function resend() {
            if (S.resending || S.state === 'locked' || S.state === 'done') return;
            if (S.resendAt > Date.now()) { tick(); return; }
            S.resending = true;
            tick();
            if (S.state === 'expired') setBtn('SENDING…', 'fas fa-circle-notch fa-spin', true);
            let data;
            try { data = await post(rForm); }
            catch (e) { S.resending = false; setMsg(NET, 'error'); tick(); return; }
            S.resending = false;
            if (!data) return;
            if (data.restart) { restart(data.message); return; }
            apply(data.otp);
            if (data.success) {
                boxes.clear();
                boxes.state('');
                setState('ready', data.message || 'New code sent.', 'ok');
                boxes.focus(0);
                return;
            }
            if (data.locked) { setState('locked', data.message, 'error'); return; }
            setMsg(data.message || "We couldn't send a new code. Please try again shortly.", 'warn');
            tick();
        }

        // Cancel: the server forgets the pending sign-in, the pop-up closes and
        // the sign-in form behind it is ready for another try. Without JS the
        // same links reload the page through login.php?cancel_2fa=1.
        let lastFocus = null;
        async function cancel() {
            if (S.state === 'done') return;
            otpModal.hidden = true;
            if (S.ticker) { clearInterval(S.ticker); S.ticker = null; }
            try { await fetch('login.php?cancel_2fa=1', { credentials: 'same-origin', cache: 'no-store' }); } catch (e) { /* the next sign-in starts fresh anyway */ }
            if (window.jcLoginReady) window.jcLoginReady();
            const pw = document.getElementById('password');
            if (pw) { pw.value = ''; pw.focus(); }
            else if (lastFocus && lastFocus.focus) lastFocus.focus();
        }

        const boxes = otpBoxes(document.getElementById('twoFactorBoxes'), send);
        // The first box only posts "code" when this script never runs.
        boxes.boxes[0].removeAttribute('name');
        hidden.name = 'code';
        tfaForm.addEventListener('submit', (e) => { e.preventDefault(); send(); });
        rForm.addEventListener('submit', (e) => { e.preventDefault(); resend(); });
        // Typing clears the last note
        tfaForm.addEventListener('input', () => { if (S.state === 'ready' && !S.busy) setMsg(''); });
        otpModal.querySelectorAll('.js-otp-cancel').forEach(a => a.addEventListener('click', (e) => { e.preventDefault(); cancel(); }));
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !otpModal.hidden) cancel(); });
        // Back button (bfcache) must not show a stuck "VERIFYING"
        window.addEventListener('pageshow', (e) => { if (e.persisted) { setBusy(false); tick(); } });

        // Rendered open by the server (a code is pending): start the timers now
        if (!otpModal.hidden) {
            let info = {};
            try { info = JSON.parse(otpStep.dataset.otp || '{}'); } catch (e) { info = {}; }
            start(info);
        }

        return {
            // From the sign-in form: the pop-up opens over it
            show(info) {
                lastFocus = document.activeElement;
                otpModal.hidden = false;
                boxes.clear();
                boxes.state('');
                setMsg('');
                S.state = 'ready';
                btn.classList.remove('is-done');
                boxes.off(false);
                setBtn('VERIFY & SIGN IN', 'fas fa-arrow-right', false);
                start(info);
                otpModal.scrollTop = 0;
            }
        };
    })() : null;

    // Called by the LOGIN form once the password checks out and a code was sent
    function showOtpStep(info) {
        if (otpScreen) otpScreen.show(info);
        else location.href = 'login.php';   // no code pop-up on this page — the server renders it
    }

    // ══════════════════════════════════════════
    // DEMO ACCOUNTS MODAL (login only)
    // ══════════════════════════════════════════
    // Only rendered on localhost (see the PHP gate above the markup) — the rest
    // of this script (the registration wizard below) must run without it.
    const demoBtn  = document.getElementById('demoBtn');
    if (demoBtn) {
        const overlay  = document.getElementById('overlay');
        const closeBtn = document.getElementById('closeModal');
        const openModal  = () => { overlay.classList.add('open');  closeBtn.focus(); };
        const closeModal = () => { overlay.classList.remove('open'); demoBtn.focus(); };
        demoBtn.addEventListener('click', openModal);
        closeBtn.addEventListener('click', closeModal);
        overlay.addEventListener('click', e => { if (e.target === overlay) closeModal(); });
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && overlay.classList.contains('open')) closeModal();
        });

        document.querySelectorAll('.acct-row').forEach(row => {
            const fill = () => {
                setMode('login', true);
                const email = document.getElementById('email');
                const pw    = document.getElementById('password');
                email.value = row.dataset.email;
                pw.value    = '';
                closeModal();
                email.style.borderColor = '#dc3545';
                email.style.boxShadow   = '0 0 0 4px rgba(220,53,69,.2)';
                setTimeout(() => { email.style.borderColor = ''; email.style.boxShadow = ''; }, 900);
                pw.focus();
            };
            row.addEventListener('click', fill);
            row.addEventListener('keydown', e => {
                if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fill(); }
            });
        });
    }

    // ══════════════════════════════════════════
    // REGISTRATION WIZARD (ported from the old standalone register.php)
    // ══════════════════════════════════════════
    let currentStep = <?php echo $current_step; ?>;
    const totalSteps = 7;
    const isGoogleSignup = <?php echo $isGoogleSignup ? 'true' : 'false'; ?>;
    const isErrorRedisplay = <?php echo $isErrorRedisplay ? 'true' : 'false'; ?>;
    // Password character rules, shared with the server (includes/password_policy.php)
    const PW_POLICY = <?php echo json_encode(jcPasswordClientRules()); ?>;
    const PW_RULES = PW_POLICY.rules.map(r => Object.assign({}, r, {
        test: r.re ? (s => new RegExp(r.re).test(s)) : (s => [...s].length >= PW_POLICY.min),
    }));
    const verifiedRegistrationEmail = <?php echo json_encode($_SESSION['verified_registration_email'] ?? null); ?>;
    const CSRF_TOKEN = document.querySelector('#registerForm input[name="csrf_token"]')?.value || '';

    const STEP_INFO = {
        1: { title: 'CREATE<br>ACCOUNT',    sub: "Let's get your basic info" },
        2: { title: 'PERSONAL<br>INFO',     sub: 'Help us tailor your training safely' },
        3: { title: 'FITNESS<br>GOALS',     sub: 'Tell us what you want to achieve' },
        4: { title: 'HEALTH<br>CHECK',      sub: 'Physical Activity Readiness Questionnaire' },
        5: { title: 'CHOOSE<br>YOUR PLAN',  sub: 'Pick a branch and membership' },
        6: { title: 'TERMS &amp;<br>SIGNATURE', sub: 'Read, tick each item, and sign' },
        7: { title: 'ALMOST<br>THERE',      sub: 'Complete your payment details' }
    };

    function updateStepHeader() {
        const info = STEP_INFO[currentStep];
        if (!info) return;
        document.getElementById('regTitle').innerHTML = info.title;
        document.getElementById('regSubtitle').textContent = info.sub;
    }

    function updateStepProgress() {
        document.querySelectorAll('#stepProgressTrack .step-node').forEach(node => {
            const step = parseInt(node.dataset.step, 10);
            const circle = node.querySelector('.step-node-circle');
            node.classList.remove('is-active', 'is-done');
            if (step < currentStep) {
                node.classList.add('is-done');
                circle.innerHTML = '<i class="fas fa-check"></i>';
            } else {
                circle.textContent = step;
                if (step === currentStep) node.classList.add('is-active');
            }
        });
        document.getElementById('stepProgressText').textContent = `Step ${currentStep} of ${totalSteps}`;
    }

    // ── Terms & Privacy modal ──────────────────
    const LEGAL_CONTENT = {
        // (The Terms & Conditions are shown in full on step 6, from the active terms version.)
        privacy: {
            title: 'Privacy Policy',
            // includes/privacy_policy.php — the one copy (BA Add Member's Terms step shows it too)
            html: <?php require_once __DIR__ . '/includes/privacy_policy.php'; echo json_encode(jcPrivacyPolicyHtml(), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>
        }
    };

    function openLegalModal(type, evt) {
        if (evt) { evt.preventDefault(); evt.stopPropagation(); }
        const content = LEGAL_CONTENT[type];
        if (!content) return;
        document.getElementById('legalModalTitle').textContent = content.title;
        document.getElementById('legalModalBody').innerHTML = content.html;
        document.getElementById('legalModalBody').scrollTop = 0;
        document.getElementById('legalModalBackdrop').classList.add('active');
        document.body.style.overflow = 'hidden';
    }

    function closeLegalModal() {
        document.getElementById('legalModalBackdrop').classList.remove('active');
        document.body.style.overflow = '';
    }

    function agreeFromLegalModal() {
        const checkbox = document.getElementById('terms');
        checkbox.checked = true;
        const err = document.getElementById('termsError');
        if (err) err.textContent = '';
        closeLegalModal();
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeLegalModal();
    });

    // ── Step Navigation ───────────────────────
    function nextStep(step) {
        if (!validateStep(currentStep)) {
            const firstError = document.querySelector('.field-error:not(:empty)');
            if (firstError) {
                firstError.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            return;
        }

        document.getElementById('hiddenStep').value = step;
        const oldStep = currentStep;
        currentStep = step;
        saveFormData();

        document.getElementById(`step${oldStep}`).classList.remove('active');
        enterStep(currentStep, 'step-enter-fwd');
        updateStepHeader();
        updateStepProgress();
        document.querySelector('.form-panel-register').scrollTo({ top: 0, behavior: 'smooth' });
    }

    function prevStep(step) {
        document.getElementById('hiddenStep').value = step;
        const oldStep = currentStep;
        currentStep = step;
        saveFormData();

        document.getElementById(`step${oldStep}`).classList.remove('active');
        enterStep(currentStep, 'step-enter-back');
        updateStepHeader();
        updateStepProgress();
        document.querySelector('.form-panel-register').scrollTo({ top: 0, behavior: 'smooth' });
    }

    // Adds the active class plus a directional entrance animation (stripped
    // once it finishes, so the same step can replay it on a later visit).
    function enterStep(step, directionClass) {
        const el = document.getElementById(`step${step}`);
        el.classList.remove('step-enter-fwd', 'step-enter-back');
        el.classList.add('active', directionClass);
        el.addEventListener('animationend', function handler() {
            el.classList.remove(directionClass);
            el.removeEventListener('animationend', handler);
        });
    }

    // ── Save form data to survive page refreshes ──
    // Never persist passwords, and never persist the Google-verified identity
    // fields — a stale draft from before "Sign up with Google" was clicked
    // must not silently overwrite what Google just verified (or the blank
    // fields Google intentionally left for the user to fill in themselves).
    // Typed signatures aren't kept in the draft either — they're re-typed on purpose.
    const DRAFT_EXCLUDED_FIELDS = ['password', 'confirm_password', 'member_signature', 'guardian_signature'];
    const GOOGLE_OWNED_FIELDS = ['email', 'first_name', 'last_name'];

    function saveFormData() {
        const formData = {};
        document.querySelectorAll('#registerForm input, #registerForm select, #registerForm textarea').forEach(field => {
            if (!field.name || DRAFT_EXCLUDED_FIELDS.includes(field.name)) return;
            if (field.type === 'checkbox') {
                formData[field.name] = field.checked;
            } else if (field.type === 'radio') {
                if (field.checked) formData[field.name] = field.value;
            } else if (field.type !== 'file') {
                formData[field.name] = field.value;
            }
        });
        sessionStorage.setItem('registrationFormData', JSON.stringify(formData));
        sessionStorage.setItem('currentStep', currentStep);
    }

    // keepServerStep: after a server-side validation error the server already
    // chose the step to reopen — restore the values but not the saved step.
    function loadSavedFormData(keepServerStep) {
        const saved = sessionStorage.getItem('registrationFormData');
        if (saved) {
            const formData = JSON.parse(saved);
            Object.keys(formData).forEach(key => {
                if (isGoogleSignup && GOOGLE_OWNED_FIELDS.includes(key)) return;
                const field = document.querySelector(`#registerForm [name="${key}"]`);
                if (field && !field.readOnly) {
                    if (field.type === 'checkbox') {
                        field.checked = formData[key];
                    } else if (field.type === 'radio') {
                        // pick the radio in the group whose value matches (not just the first one)
                        document.querySelectorAll(`#registerForm input[type="radio"][name="${key}"]`).forEach(r => {
                            r.checked = (r.value === formData[key]);
                        });
                    } else {
                        field.value = formData[key];
                    }
                }
            });
            syncBodyControls();   // redraw height/weight inputs from the restored cm/kg
            if (window.jcAddress) jcAddress.refresh(document.getElementById('registerForm'));   // and the address picker
            if (window.jcRegSyncPlan) jcRegSyncPlan();   // and the chosen plan card + amount due
            refreshContractUi();
        }
        const savedStep = sessionStorage.getItem('currentStep');
        if (!keepServerStep && savedStep && savedStep != 1) {
            currentStep = parseInt(savedStep);
            for (let i = 1; i <= totalSteps; i++) {
                document.getElementById(`step${i}`).classList.remove('active');
            }
            document.getElementById(`step${currentStep}`).classList.add('active');
            updateStepHeader();
            updateStepProgress();
        }
    }

    // ── Email OTP verification (manual signups only) ──
    // isGoogleSignup emails are already verified by Google itself; this
    // whole block is a no-op on that path since the widget isn't rendered.
    let emailOtpVerifiedFor = null; // lowercased email verified this pageview, else null
    let otpCooldownTimer = null;

    let otpVerifying = false;

    function setOtpStatus(msg, isError, isOk) {
        const el = document.getElementById('emailOtpStatus');
        if (!el) return;
        el.textContent = msg;
        el.style.color = isError ? 'var(--red)' : (isOk ? 'var(--green)' : '');
    }

    // Six code boxes (see otpBoxes() in the LOGIN section); all six in → verify.
    const regOtp = otpBoxes(document.getElementById('regOtpBoxes'), () => verifyRegistrationOtpFromModal());

    // Continue while the code is being sent: disabled, arrow → spinner
    function setStep1ContinueBusy(busy) {
        const btn = document.getElementById('step1ContinueBtn');
        if (!btn) return;
        btn.disabled = busy;
        const icon = btn.querySelector('.s-arrow i');
        if (icon) icon.className = busy ? 'fas fa-circle-notch fa-spin' : 'fas fa-arrow-right';
    }

    function showEmailOtpModal(email) {
        document.getElementById('emailOtpModalEmail').textContent = email;
        regOtp.clear();
        regOtp.state('');
        document.getElementById('emailOtpModalBackdrop').classList.add('active');
        document.body.style.overflow = 'hidden';
        setTimeout(() => regOtp.focus(0), 50);
    }

    function closeEmailOtpModal() {
        document.getElementById('emailOtpModalBackdrop').classList.remove('active');
        document.body.style.overflow = '';
    }

    function startOtpCooldown(seconds) {
        const link = document.getElementById('resendOtpLink');
        if (!link) return;
        if (otpCooldownTimer) clearInterval(otpCooldownTimer);
        let remaining = seconds;
        link.style.pointerEvents = 'none';
        link.style.opacity = '0.6';
        link.textContent = `Resend code (${remaining}s)`;
        otpCooldownTimer = setInterval(() => {
            remaining--;
            if (remaining <= 0) {
                clearInterval(otpCooldownTimer);
                otpCooldownTimer = null;
                link.style.pointerEvents = '';
                link.style.opacity = '';
                link.textContent = 'Resend code';
            } else {
                link.textContent = `Resend code (${remaining}s)`;
            }
        }, 1000);
    }

    let otpSending = false;   // one send at a time (Continue / Resend clicked twice)

    async function sendRegistrationOtp(evt) {
        if (evt) evt.preventDefault();
        if (otpSending) return false;
        const email = document.getElementById('regEmail').value.trim();
        if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            fieldError('emailError', 'Enter a valid email address first.');
            return false;
        }
        // Before the modal is open (first send, triggered by Continue), errors
        // belong next to the email field. Once it's open (resend), they
        // belong inside the modal itself.
        const modalOpen = document.getElementById('emailOtpModalBackdrop').classList.contains('active');
        otpSending = true;
        setStep1ContinueBusy(true);
        if (modalOpen) setOtpStatus('Sending code…', false);
        try {
            // Bot check before any email goes out (ajax/send_registration_otp.php
            // checks it first): a fresh invisible reCAPTCHA token with every
            // send, Resend included, then Google's picture puzzle if it asks
            const post = (captcha) => fetch('ajax/send_registration_otp.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams(Object.assign({ email, csrf_token: CSRF_TOKEN }, captcha))
            }).then(r => r.json());
            let data;
            try {
                data = window.JcCaptcha ? await JcCaptcha.send('signup_otp', post) : await post({});
            } catch (err) {
                if (!err || !err.captcha) throw err;   // a network problem: the catch below
                if (modalOpen) setOtpStatus(err.message, true);
                else fieldError('emailError', err.message);
                return false;
            }
            if (data.success) {
                showEmailOtpModal(email);
                // The modal already says where the code went; only a resend needs a note.
                setOtpStatus(modalOpen ? 'A new code is on its way.' : '', false);
                startOtpCooldown(data.cooldown || 45);
                return true;
            } else {
                if (modalOpen) setOtpStatus(data.message, true);
                else fieldError('emailError', data.message);
                if (data.retry_after) startOtpCooldown(data.retry_after);
                return false;
            }
        } catch (e) {
            const msg = "We couldn't send your code. Please try again.";
            if (modalOpen) setOtpStatus(msg, true);
            else fieldError('emailError', msg);
            return false;
        } finally {
            otpSending = false;
            setStep1ContinueBusy(false);
        }
    }

    async function verifyRegistrationOtp(evt) {
        if (evt) evt.preventDefault();
        if (otpVerifying) return false;
        const email = document.getElementById('regEmail').value.trim();
        const code = regOtp.code();
        if (code.length !== 6) {
            setOtpStatus('Enter all 6 digits of the code sent to your email.', true);
            regOtp.focus(regOtp.firstEmpty());
            return false;
        }
        const verifyBtn = document.getElementById('emailOtpModalVerifyBtn');
        otpVerifying = true;
        if (verifyBtn) verifyBtn.disabled = true;
        regOtp.busy(true);
        setOtpStatus('Verifying…', false);
        let verified = false;
        try {
            const res = await fetch('ajax/verify_registration_otp.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({ email, code, csrf_token: CSRF_TOKEN })
            });
            const data = await res.json();
            verified = !!data.success;
            if (!verified) setOtpStatus(data.message, true);
        } catch (e) {
            setOtpStatus('Verification failed. Please try again.', true);
        } finally {
            otpVerifying = false;
            if (verifyBtn) verifyBtn.disabled = false;
            regOtp.busy(false);
        }
        if (verified) {
            if (document.activeElement && document.activeElement.classList.contains('otp-box')) document.activeElement.blur();
            regOtp.state('success');
            setOtpStatus('Email verified!', false, true);
            await new Promise(r => setTimeout(r, 550)); // let the green state register
            markEmailVerified(email);
            return true;
        }
        regOtp.state('error');
        regOtp.clear();
        regOtp.focus(0);
        return false;
    }

    async function verifyRegistrationOtpFromModal() {
        const verified = await verifyRegistrationOtp();
        if (verified) {
            closeEmailOtpModal();
            nextStep(2);
        }
    }

    function markEmailVerified(email) {
        emailOtpVerifiedFor = email.trim().toLowerCase();
        if (otpCooldownTimer) { clearInterval(otpCooldownTimer); otpCooldownTimer = null; }
        closeEmailOtpModal();
        const hint = document.getElementById('emailVerifiedHint');
        if (hint) hint.style.display = '';
        document.getElementById('emailError').textContent = '';
    }

    function resetEmailOtpState() {
        emailOtpVerifiedFor = null;
        if (otpCooldownTimer) { clearInterval(otpCooldownTimer); otpCooldownTimer = null; }
        closeEmailOtpModal();
        const hint = document.getElementById('emailVerifiedHint');
        if (hint) hint.style.display = 'none';
        setOtpStatus('', false);
    }

    async function handleStep1Continue() {
        if (isGoogleSignup) { nextStep(2); return; }
        if (!validateStep(1)) return;

        const email = document.getElementById('regEmail').value.trim().toLowerCase();
        if (emailOtpVerifiedFor === email) { nextStep(2); return; }

        await sendRegistrationOtp(); // opens the verification modal on success
    }

    function applyEmailVerifiedStateIfMatching() {
        if (isGoogleSignup) return;
        const emailField = document.getElementById('regEmail');
        if (!emailField) return;
        const currentEmail = emailField.value.trim().toLowerCase();
        if (verifiedRegistrationEmail && currentEmail && currentEmail === verifiedRegistrationEmail.toLowerCase()) {
            markEmailVerified(currentEmail);
        }
    }

    if (!isGoogleSignup) {
        document.getElementById('regEmail')?.addEventListener('input', function () {
            if (emailOtpVerifiedFor !== null && this.value.trim().toLowerCase() !== emailOtpVerifiedFor) {
                resetEmailOtpState();
            }
        });
    }

    // ── Resume-or-start-over draft modal ──────
    function showResumeDraftModal(step) {
        document.getElementById('resumeDraftStepNum').textContent = step;
        document.getElementById('resumeDraftModalBackdrop').classList.add('active');
        document.body.style.overflow = 'hidden';
    }

    function continueDraft() {
        document.getElementById('resumeDraftModalBackdrop').classList.remove('active');
        document.body.style.overflow = '';
        loadSavedFormData();
        applyEmailVerifiedStateIfMatching();
    }

    function startOverDraft() {
        sessionStorage.removeItem('registrationFormData');
        sessionStorage.removeItem('currentStep');
        document.getElementById('resumeDraftModalBackdrop').classList.remove('active');
        document.body.style.overflow = '';
    }

    // ── Validation ────────────────────────────
    let validationErrors = {};

    function clearErrors() {
        document.querySelectorAll('#registerForm .field-error').forEach(el => el.textContent = '');
        document.querySelectorAll('#registerForm .is-invalid').forEach(el => el.classList.remove('is-invalid'));
        validationErrors = {};
    }

    function fieldError(id, msg) {
        const el = document.getElementById(id);
        if (el) {
            el.textContent = msg;
            validationErrors[id] = msg;
        }
    }

    function validateStep(step) {
        clearErrors();
        let isValid = true;

        if (step === 1) {
            const fn = document.getElementById('firstName').value.trim();
            const ln = document.getElementById('lastName').value.trim();
            const mo = document.getElementById('mobile').value.trim();

            if (!fn) { fieldError('firstNameError', 'First name is required.'); isValid = false; }
            if (!ln) { fieldError('lastNameError', 'Last name is required.'); isValid = false; }
            if (!mo || !/^09\d{9}$/.test(mo)) {
                fieldError('mobileError', 'Enter a valid 11-digit number starting with 09.'); isValid = false;
            }

            if (!isGoogleSignup) {
                const em = document.getElementById('regEmail').value.trim();
                const pw = document.getElementById('regPassword').value;
                const cp = document.getElementById('regConfirmPassword').value;

                if (!em || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)) {
                    fieldError('emailError', 'Enter a valid email address.'); isValid = false;
                }
                if (!pw) {
                    fieldError('passwordError', 'Password is required.');
                    isValid = false;
                } else {
                    const failed = PW_RULES.find(r => !r.test(pw));
                    if (failed) {
                        fieldError('passwordError', failed.message);
                        isValid = false;
                    }
                }
                if (pw !== cp) { fieldError('passwordError', 'Passwords do not match.'); isValid = false; }
                // Outline in red whatever the requirements box still misses
                if (window.jcPasswordRules && (!pw || pw !== cp || PW_RULES.some(r => !r.test(pw)))) {
                    jcPasswordRules.check(document.getElementById('regPasswordRules'));
                }
            }
        }

        // Same rules as the server (includes/registration_rules.php) — the server re-checks everything.
        if (step === 2) {
            const address = document.getElementById('address').value.trim();
            const dob = document.getElementById('birthdate').value;
            const rel = document.getElementById('emergencyRelationship').value;
            const ePhone = document.getElementById('emergencyPhone').value.trim();
            // The picker (assets/js/jc-address.js) says which part is missing and outlines it
            const addressProblem = window.jcAddress ? jcAddress.problem(document.getElementById('step2')) : (address ? '' : 'Please enter your address.');
            if (addressProblem) { fieldError('addressError', addressProblem); isValid = false; }
            if (!rel) { fieldError('relationshipError', 'Please choose the relationship.'); isValid = false; }
            if (!/^09\d{9}$/.test(ePhone)) { fieldError('emergencyPhoneError', 'Enter an 11-digit number starting with 09.'); isValid = false; }
            if (!checkBodyRanges()) isValid = false;
            const age = ageFromDob(dob);
            if (age === null) { fieldError('birthdateError', 'Please enter a valid date of birth.'); isValid = false; }
            else if (age < 14) { fieldError('birthdateError', 'Sorry — JC Fitness does not accept members under 14 years old.'); isValid = false; }
            else if (age < 18) {
                const gName = document.getElementById('guardianName').value.trim();
                const gPhone = document.getElementById('guardianPhone').value.trim();
                const gSign = document.getElementById('guardianSignature').value.trim();
                if (!gName || !/^09\d{9}$/.test(gPhone) || !gSign) {
                    fieldError('guardianError', 'Members aged 14–17 need a parent or guardian: enter their full name, 11-digit phone (09…), and typed signature.'); isValid = false;
                } else if (normName(gSign) !== normName(gName)) {
                    fieldError('guardianError', "The guardian's typed signature must match the guardian's full name."); isValid = false;
                }
            }
        }

        if (step === 3) {
            // "Others" needs their own words (registration_rules.php checks the same)
            const goalOther = document.getElementById('goalOther');
            if (document.querySelector('#step3 input[name="fitness_goal"]:checked')?.value === <?php echo json_encode(JC_GOAL_OTHER); ?>
                && goalOther && !goalOther.value.trim()) {
                fieldError('goalError', 'Please type your fitness goal, or choose one of the listed goals.');
                goalOther.classList.add('is-invalid'); isValid = false;
            }
            if (!document.getElementById('referralSource').value) {
                fieldError('referralError', 'Please tell us how you found JC Fitness.'); isValid = false;
            }
        }

        if (step === 4) {
            for (let i = 1; i <= 7; i++) {
                if (!document.querySelector(`input[name="parq_${i}"]:checked`)) {
                    fieldError('parqError', `Please answer Yes or No to question ${i}.`); isValid = false; break;
                }
            }
        }

        if (step === 5) {
            const branch = document.getElementById('branchSelect').value;
            const plan = document.querySelector('#planGrid input[name="plan_id"]:checked');
            if (!branch) { fieldError('branchError', 'Please select a branch.'); isValid = false; }
            if (!plan) { fieldError('planError', 'Please choose a membership plan.'); document.getElementById('planGrid').classList.add('is-invalid'); isValid = false; }
        }

        if (step === 6) {
            const boxes = document.querySelectorAll('#step6 .tc-box');
            const unticked = Array.from(boxes).findIndex(b => !b.checked);
            if (!boxes.length) { fieldError('tcError', 'The Terms & Conditions are unavailable right now — please try again later.'); isValid = false; }
            else if (unticked !== -1) { fieldError('tcError', `Please tick item ${unticked + 1} (or Mark all) to confirm you have read the terms.`); isValid = false; }
            if (!document.getElementById('riskRelease').checked || !document.getElementById('terms').checked) {
                fieldError('termsError', 'Please tick the Risk and Release box and the Privacy Policy / health declaration consent box.'); isValid = false;
            }
            const sig = document.getElementById('memberSignature').value.trim();
            const full = document.getElementById('firstName').value + ' ' + document.getElementById('lastName').value;
            if (!sig) { fieldError('signatureError', 'Please type your full name as your signature.'); isValid = false; }
            else if (normName(sig) !== normName(full)) { fieldError('signatureError', 'Your signature must match your first and last name exactly.'); isValid = false; }
        }

        if (step === 7) {
            const pm = document.querySelector('input[name="payment_method"]:checked');
            if (!pm) { fieldError('paymentMethodError', 'Please select a payment method.'); isValid = false; }
            else {
                const ref = document.getElementById('referenceNumber').value.trim();
                const proof = document.getElementById('proofFile').files[0];
                if (!ref) { fieldError('referenceError', 'Please enter the reference / transaction number.'); isValid = false; }
                if (!proof) { fieldError('proofError', 'Please upload your proof of payment.'); isValid = false; }
                else if (proof.size > 5 * 1024 * 1024) { fieldError('proofError', 'File must be under 5MB.'); isValid = false; }
                else if (!['image/jpeg','image/png','application/pdf'].includes(proof.type)) {
                    fieldError('proofError', 'Accepted formats: JPG, PNG, PDF.'); isValid = false;
                }
            }
        }

        return isValid;
    }

    // ── Contract helpers: age, name matching, guardian box, PARQ notice ──
    function ageFromDob(v) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(v || '')) return null;
        const [y, m, d] = v.split('-').map(Number);
        const dob = new Date(y, m - 1, d);
        if (dob.getFullYear() !== y || dob.getMonth() !== m - 1 || dob.getDate() !== d) return null;
        const now = new Date();
        if (dob > now) return null;
        let age = now.getFullYear() - y;
        if (now.getMonth() < m - 1 || (now.getMonth() === m - 1 && now.getDate() < d)) age--;
        return age > 120 ? null : age;
    }
    function normName(s) {
        const t = document.createElement('textarea'); t.innerHTML = s || '';   // decode entities like the server
        return t.value.trim().replace(/\s+/g, ' ').toLowerCase();
    }
    function refreshContractUi() {
        const age = ageFromDob(document.getElementById('birthdate')?.value);
        const gBox = document.getElementById('guardianBox');
        if (gBox) gBox.style.display = (age !== null && age >= 14 && age < 18) ? 'block' : 'none';
        const dobHint = document.getElementById('dobHint');
        if (dobHint) {
            dobHint.textContent = (age === null || age < 14) ? 'You must be at least 14 to join.'
                : age < 18 ? `You're ${age} — a parent or guardian will need to sign below.`
                : `You're ${age} years old.`;
        }
        const anyYes = !!document.querySelector('#step4 input[type="radio"][value="yes"]:checked');
        const notice = document.getElementById('parqYesNotice');
        if (notice) notice.style.display = anyYes ? 'flex' : 'none';
        renderBodyHints();   // BMI wording depends on age
        // "How did you find us?" → Other: offer the optional "please specify" box
        const otherWrap = document.getElementById('referralOtherWrap');
        if (otherWrap) otherWrap.style.display = document.getElementById('referralSource')?.value === 'Other' ? 'flex' : 'none';
        syncGoalOther();
        syncTcAll();
    }
    document.getElementById('birthdate')?.addEventListener('change', refreshContractUi);
    document.getElementById('referralSource')?.addEventListener('change', refreshContractUi);
    document.querySelectorAll('#step4 input[type="radio"]').forEach(r => r.addEventListener('change', refreshContractUi));

    // Primary Fitness Goal → Others: the "Type your fitness goal" box (required while Others is picked)
    function syncGoalOther() {
        const wrap = document.getElementById('goalOtherWrap');
        const other = document.querySelector('#step3 input[name="fitness_goal"]:checked')?.value === <?php echo json_encode(JC_GOAL_OTHER); ?>;
        if (wrap) wrap.style.display = other ? 'flex' : 'none';
        if (!other) { document.getElementById('goalOther')?.classList.remove('is-invalid'); const e = document.getElementById('goalError'); if (e) e.textContent = ''; }
        return other;
    }
    document.querySelectorAll('#step3 input[name="fitness_goal"]').forEach(r => r.addEventListener('change', () => {
        if (syncGoalOther()) document.getElementById('goalOther')?.focus();
    }));
    document.getElementById('goalOther')?.addEventListener('input', function () {
        if (this.value.trim()) { this.classList.remove('is-invalid'); const e = document.getElementById('goalError'); if (e) e.textContent = ''; }
    });

    // Terms & Conditions → "Mark all": ticks / clears every item; ticked when all are, a dash when some are
    function syncTcAll() {
        const all = document.getElementById('tcAll');
        if (!all) return;
        const boxes = Array.from(document.querySelectorAll('#step6 .tc-box'));
        const n = boxes.filter(b => b.checked).length;
        all.checked = boxes.length > 0 && n === boxes.length;
        all.indeterminate = n > 0 && n < boxes.length;
        const count = document.getElementById('tcCount');
        if (count) count.textContent = `${n} of ${boxes.length}`;
        if (all.checked) { const e = document.getElementById('tcError'); if (e) e.textContent = ''; }
    }
    document.getElementById('tcAll')?.addEventListener('change', function () {
        document.querySelectorAll('#step6 .tc-box').forEach(b => { b.checked = this.checked; });
        syncTcAll();
    });
    document.querySelectorAll('#step6 .tc-box').forEach(b => b.addEventListener('change', syncTcAll));
    syncGoalOther();   // a reload can bring back ticked boxes / a picked goal without change events
    syncTcAll();

    // ── Height & weight ───────────────────────
    // The visible controls work in whichever unit the member picks (ft·in / cm,
    // kg / lb); the hidden `height` (cm) and `weight` (kg) fields are the only
    // ones submitted. Hidden values change only when the member edits a value —
    // switching units just re-displays it, so nothing drifts from rounding.
    const CM_PER_IN = 2.54, LB_PER_KG = 2.20462;
    const hHidden = document.getElementById('height'), wHidden = document.getElementById('weight');
    const hFt = document.getElementById('heightFt'), hIn = document.getElementById('heightIn');
    const hCm = document.getElementById('heightCm'), wVal = document.getElementById('weightVal');

    const heightUnit = () => document.querySelector('input[name="height_unit"]:checked')?.value || 'ftin';
    const weightUnit = () => document.querySelector('input[name="weight_unit"]:checked')?.value || 'kg';
    const fmtNum = (n, dp) => String(Number(n.toFixed(dp)));
    const hiddenNum = el => (el && el.value !== '' && isFinite(el.value)) ? parseFloat(el.value) : null;
    const cleanDecimal = s => s.replace(',', '.').replace(/[^\d.]/g, '').replace(/(\..*)\./g, '$1');
    function cmToFtIn(cm) {
        const total = Math.round(cm / CM_PER_IN);
        return { ft: Math.floor(total / 12), inch: total % 12 };
    }
    const ftInText = cm => { const { ft, inch } = cmToFtIn(cm); return `${ft}′ ${inch}″`; };
    function setHidden(el, v) {
        el.value = (v === null || !isFinite(v)) ? '' : fmtNum(v, 2);
        renderBodyHints();
    }
    function clearBodyError(which) {
        const err = document.getElementById(which + 'Error');
        if (err) err.textContent = '';
        document.querySelectorAll(which === 'height' ? '#heightFt, #heightIn, #heightCm' : '#weightVal')
            .forEach(el => el.classList.remove('is-invalid'));
    }

    // Hidden → visible (unit switch, draft restore, page load)
    function syncBodyControls() {
        if (!hHidden || !wHidden) return;
        const cm = hiddenNum(hHidden);
        if (heightUnit() === 'ftin' && cm !== null) {
            const { ft } = cmToFtIn(cm);
            if (ft < 3 || ft > 7) {   // outside the feet list — show it in cm instead
                document.querySelector('input[name="height_unit"][value="cm"]').checked = true;
            }
        }
        const ftin = heightUnit() === 'ftin';
        document.getElementById('heightFtInPane').hidden = !ftin;
        document.getElementById('heightCmPane').hidden = ftin;
        document.getElementById('heightLabel').htmlFor = ftin ? 'heightFt' : 'heightCm';
        if (cm === null) {
            hFt.value = ''; hIn.value = ''; hCm.value = '';
        } else {
            const { ft, inch } = cmToFtIn(cm);
            hFt.value = String(ft); hIn.value = String(inch);
            hCm.value = fmtNum(cm, 1);
        }

        const kg = hiddenNum(wHidden);
        const lb = weightUnit() === 'lb';
        wVal.value = kg === null ? '' : (lb ? fmtNum(kg * LB_PER_KG, 1) : fmtNum(kg, 1));
        wVal.placeholder = lb ? 'e.g. 145' : 'e.g. 65';
        document.getElementById('weightUnitTag').textContent = lb ? 'lb' : 'kg';
        renderBodyHints();
    }

    // Conversion hints and BMI — derived from the hidden values
    function renderBodyHints() {
        if (!hHidden || !wHidden) return;
        const cm = hiddenNum(hHidden), kg = hiddenNum(wHidden);
        const lb = weightUnit() === 'lb';

        const hConv = document.getElementById('heightConv');
        const ftin = heightUnit() === 'ftin';
        let hText;
        if (cm === null) hText = ftin ? "Don't know it in cm? Just pick feet and inches." : 'Know it in feet? Switch to ft · in.';
        else if (ftin)   hText = `That's ${fmtNum(cm, 1)} cm`;
        else             hText = `That's about ${ftInText(cm)}`;
        hConv.classList.toggle('has-val', cm !== null);
        hConv.querySelector('span').textContent = hText;

        const wConv = document.getElementById('weightConv');
        wConv.classList.toggle('has-val', kg !== null);
        wConv.querySelector('span').textContent = kg === null ? (lb ? 'Know it in kg? Switch to kg.' : 'Know it in pounds? Switch to lb.')
            : lb ? `That's about ${fmtNum(kg, 1)} kg` : `That's about ${Math.round(kg * LB_PER_KG)} lb`;

        const card = document.getElementById('bmiCard');
        if (cm === null || kg === null || cm < 50 || cm > 250 || kg < 20 || kg > 300) { card.hidden = true; return; }
        const bmi = kg / Math.pow(cm / 100, 2);
        const age = ageFromDob(document.getElementById('birthdate')?.value);
        const minor = age !== null && age < 18;
        const [cat, label] = bmi < 18.5 ? ['under', 'Underweight'] : bmi < 25 ? ['healthy', 'Healthy range']
                           : bmi < 30 ? ['over', 'Overweight'] : ['obese', 'Obese range'];
        card.hidden = false;
        document.getElementById('bmiValue').textContent = bmi.toFixed(1);
        const catEl = document.getElementById('bmiCat');
        catEl.dataset.cat = minor ? '' : cat;
        catEl.textContent = minor ? '' : label;
        document.getElementById('bmiGaugeWrap').hidden = minor;
        document.getElementById('bmiMarker').style.setProperty('--pos', (Math.min(1, Math.max(0, (bmi - 15) / 25)) * 100) + '%');
        document.getElementById('bmiNote').textContent = minor
            ? "Adult BMI ranges don't apply under 18 — your trainer uses age-based charts instead."
            : 'A rough guide only — your trainer looks at the full picture.';
    }

    // Visible → hidden (the member edits a value)
    function heightFromFtIn() {
        if (hFt.value === '') { setHidden(hHidden, null); return; }
        if (hIn.value === '') hIn.value = '0';
        setHidden(hHidden, (parseInt(hFt.value, 10) * 12 + parseInt(hIn.value, 10)) * CM_PER_IN);
    }
    function weightFromTyped() {
        const v = parseFloat(wVal.value);
        setHidden(wHidden, isFinite(v) ? (weightUnit() === 'lb' ? v / LB_PER_KG : v) : null);
    }
    function checkBodyRanges() {
        let ok = true;
        const cm = hiddenNum(hHidden), kg = hiddenNum(wHidden);
        if (heightUnit() === 'ftin' && hFt.value === '' && hIn.value !== '') {
            fieldError('heightError', 'Please pick feet as well.'); hFt.classList.add('is-invalid'); ok = false;
        } else if (cm !== null && (cm < 50 || cm > 250)) {
            fieldError('heightError', 'Height must be between 50 and 250 cm.'); hCm.classList.add('is-invalid'); ok = false;
        }
        if (kg !== null && (kg < 20 || kg > 300)) {
            fieldError('weightError', weightUnit() === 'lb' ? 'Weight must be between 45 and 661 lb.' : 'Weight must be between 20 and 300 kg.');
            wVal.classList.add('is-invalid'); ok = false;
        }
        return ok;
    }

    if (hHidden && wHidden) {
        document.querySelectorAll('input[name="height_unit"], input[name="weight_unit"]').forEach(r =>
            r.addEventListener('change', () => { clearBodyError(r.name === 'height_unit' ? 'height' : 'weight'); syncBodyControls(); }));
        [hFt, hIn].forEach(s => s.addEventListener('change', () => { clearBodyError('height'); heightFromFtIn(); }));
        hCm.addEventListener('input', function () {
            this.value = cleanDecimal(this.value);
            clearBodyError('height');
            const v = parseFloat(this.value);
            setHidden(hHidden, isFinite(v) ? v : null);
        });
        wVal.addEventListener('input', function () {
            this.value = cleanDecimal(this.value);
            clearBodyError('weight');
            weightFromTyped();
        });
        // Range errors show once the member leaves the box, not mid-typing
        [hCm, wVal].forEach(el => el.addEventListener('change', checkBodyRanges));
    }

    // ── Payment Method Toggle ─────────────────
    document.querySelectorAll('input[name="payment_method"]').forEach(r => {
        r.addEventListener('change', function () {
            // Online sign-up: GCash / Bank Transfer only — both need a reference and a proof.
            document.getElementById('onlinePaymentFields').style.display = 'block';
            document.getElementById('referenceNumber').setAttribute('required', 'required');
            document.getElementById('proofFile').setAttribute('required', 'required');
        });
    });

    // ── File Upload ───────────────────────────
    document.getElementById('proofFile').addEventListener('change', function () {
        const display = document.getElementById('fileName');
        const span = display.querySelector('span');
        if (this.files[0]) {
            span.textContent = this.files[0].name;
            display.style.display = 'block';
        } else {
            display.style.display = 'none';
        }
    });

    // ── Register password toggle (Continue/Confirm) ──
    function togglePassword(id, btn) {
        const inp = document.getElementById(id);
        const icon = btn.querySelector('i');
        if (inp.type === 'password') {
            inp.type = 'text';
            icon.classList.replace('fa-eye', 'fa-eye-slash');
        } else {
            inp.type = 'password';
            icon.classList.replace('fa-eye-slash', 'fa-eye');
        }
    }

    // Password strength + requirements: the box under Confirm Password (assets/js/jc-password.js)

    // ── Real-time input validation ────────────
    const regEmailEl = document.getElementById('regEmail');
    const emailErr = document.getElementById('emailError');
    if (regEmailEl) {
        regEmailEl.addEventListener('input', function () {
            const ok = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(this.value);
            emailErr.textContent = (this.value && !ok) ? 'Enter a valid email address.' : '';
            this.classList.toggle('is-invalid', this.value.length > 0 && !ok);
        });
    }

    const mobileEl = document.getElementById('mobile');
    const mobileErr = document.getElementById('mobileError');
    if (mobileEl) {
        mobileEl.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '');
            const ok = /^09\d{9}$/.test(this.value);
            mobileErr.textContent = (this.value && !ok) ? 'Must be 11 digits starting with 09.' : '';
            this.classList.toggle('is-invalid', this.value.length > 0 && !ok);
        });
    }

    const regCpEl = document.getElementById('regConfirmPassword');
    const cpErr = document.getElementById('passwordError');
    if (regCpEl) {
        regCpEl.addEventListener('input', function () {
            const match = document.getElementById('regPassword').value === this.value;
            cpErr.textContent = (this.value && !match) ? 'Passwords do not match.' : '';
            this.classList.toggle('is-invalid', this.value.length > 0 && !match);
        });
    }

    document.getElementById('branchSelect')?.addEventListener('change', function () {
        document.getElementById('branchError').textContent = '';
        this.classList.remove('is-invalid');
    });

    // Step 5 plan cards (radios named plan_id) + the payment step's amount due for the chosen plan.
    // window.jcRegSyncPlan also runs after the draft is restored (loadSavedFormData), which sets
    // .checked without a change event.
    (function () {
        const grid = document.getElementById('planGrid'), out = document.getElementById('regAmountDue');
        if (!grid) return;
        const sync = () => {
            const o = grid.querySelector('input[name="plan_id"]:checked');
            grid.querySelectorAll('.plan-card').forEach(c => c.classList.toggle('is-checked', !!o && c.contains(o)));
            if (o) { grid.classList.remove('is-invalid'); document.getElementById('planError').textContent = ''; }
            if (!out) return;
            if (!o) { out.textContent = 'Choose a plan in step 5'; out.removeAttribute('title'); return; }
            const fees = Number(out.dataset.fees || 0);   // one-time sign-up fees on top of the plan
            const amt = '₱' + (Number(o.dataset.price) + fees).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            out.textContent = amt + ' · ' + o.dataset.name + (fees > 0 ? ' + one-time fees' : '');
            out.title = o.dataset.name + ' (' + o.dataset.term + ')' + (o.dataset.offer !== undefined ? ' · special offer' + (o.dataset.offer ? ' until ' + o.dataset.offer : '') : '');
        };
        grid.addEventListener('change', sync);
        window.jcRegSyncPlan = sync;
        sync();
    })();

    document.getElementById('terms')?.addEventListener('change', function () {
        if (this.checked) document.getElementById('termsError').textContent = '';
    });

    // ── Form Submit / Loading ─────────────────
    document.getElementById('registerForm').addEventListener('submit', function (e) {
        if (!validateStep(7)) {
            e.preventDefault();
            const firstError = document.querySelector('.field-error:not(:empty)');
            if (firstError) {
                firstError.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        } else {
            // Keep the draft until the server confirms success (cleared on the
            // success page below) — a server-side rejection must not wipe the form.
            saveFormData();
            document.getElementById('loadingOverlay').classList.add('active');
            const btn = document.getElementById('registerBtn');
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Creating your account…';
        }
    });

    // ── Auto-dismiss alerts (login + register) ─
    setTimeout(() => {
        const a = document.getElementById('regAlert');
        if (a) a.remove();
    }, 6000);

    // ══════════════════════════════════════════
    // PAGE INIT
    // ══════════════════════════════════════════
    window.addEventListener('load', function () {
        hideLoader();

        // Google Identity Services — one client, two rendered buttons
        if (typeof google !== 'undefined' && google.accounts) {
            google.accounts.id.initialize({
                client_id: '<?php echo htmlspecialchars(GOOGLE_CLIENT_ID); ?>',
                callback: handleGoogleCredential
            });
            var loginContainer = document.getElementById('googleBtnContainerLogin');
            if (loginContainer) {
                google.accounts.id.renderButton(loginContainer, {
                    type: 'standard', theme: 'outline', size: 'large',
                    width: loginContainer.offsetWidth, locale: 'en'
                });
            }
            var regContainer = document.getElementById('googleBtnContainerRegister');
            if (regContainer) {
                google.accounts.id.renderButton(regContainer, {
                    type: 'standard', theme: 'outline', size: 'large', text: 'signup_with',
                    width: regContainer.offsetWidth, locale: 'en'
                });
            }
        }

        updateStepHeader();
        updateStepProgress();

        const savedDraftStep = sessionStorage.getItem('currentStep');
        if (<?php echo $regSuccess ? 'true' : 'false'; ?>) {
            // Registration succeeded — the draft is no longer needed.
            sessionStorage.removeItem('registrationFormData');
            sessionStorage.removeItem('currentStep');
        } else if (isErrorRedisplay) {
            loadSavedFormData(true); // restore the values; stay on the step the server flagged
        } else if (savedDraftStep && parseInt(savedDraftStep, 10) > 1) {
            showResumeDraftModal(parseInt(savedDraftStep, 10));
        }
        applyEmailVerifiedStateIfMatching();
        syncBodyControls();
        refreshContractUi();

        const selectedPayment = document.querySelector('input[name="payment_method"]:checked');
        if (selectedPayment) {
            selectedPayment.dispatchEvent(new Event('change'));
        }
    });

    // Auto-hide navbar — slides in for a moment when the page opens so people
    // see it's there, then tucks away; the top edge of the screen brings it back.
    (function() {
        const nav = document.getElementById('siteNav');
        const trigger = document.getElementById('navTrigger');
        let hideTimer;
        function showNav(ms) {
            nav.classList.add('visible');
            clearTimeout(hideTimer);
            hideTimer = setTimeout(() => { nav.classList.remove('visible'); }, ms || 2800);
        }
        trigger.addEventListener('mouseenter', () => showNav());
        nav.addEventListener('mouseenter', () => { clearTimeout(hideTimer); nav.classList.add('visible'); });
        nav.addEventListener('mouseleave', () => { hideTimer = setTimeout(() => nav.classList.remove('visible'), 600); });
        if (window.innerWidth >= 992 && (!document.getElementById('otpModal') || document.getElementById('otpModal').hidden)) {
            setTimeout(() => showNav(2600), 500);
        }
    })();
</script>
</body>
</html>