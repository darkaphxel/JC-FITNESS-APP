<?php
require_once 'includes/session.php';
require_once 'includes/functions.php';
require_once 'includes/password_policy.php';
require_once 'includes/password_rules_ui.php';   // the requirements box under the fields

/** @var Database $db */

$error = '';
$formError = '';   // a rejected password — keeps the form up, unlike a bad link
$success = '';
$token = isset($_GET['token']) ? $_GET['token'] : '';

if (empty($token)) {
    header('Location: forgot_password.php');
    exit();
}

// Verify token
$db->query("SELECT user_id, email, first_name, last_name, last_login FROM users WHERE password_reset_token = :token AND password_reset_expires > NOW()");
$db->bind(':token', $token);
$user = $db->single();

if (!$user) {
    $error = "Invalid or expired reset link.";
}
// The same link sets the FIRST password of an account staff created (BA Add Member,
// Add Trainer, PM staff / branch managers — issueAccountSetupToken()): an account
// that has never signed in reads as "set up your account", not as a reset.
$isSetup = $user && empty($user['last_login']);
$firstName = $user ? html_entity_decode((string)$user['first_name'], ENT_QUOTES, 'UTF-8') : '';

if ($_SERVER['REQUEST_METHOD'] == 'POST' && empty($error)) {
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $formError = "Your session expired — please try again.";
    } elseif ($policyError = jcPasswordError($password, $user)) {
        $formError = $policyError;
    } elseif ($password !== $confirm_password) {
        $formError = "Passwords do not match.";
    } else {
        // Also voids the link and signs out every existing session — a reset
        // is how someone locks out whoever else knew the old password.
        try {
            jcSetPassword($db, (int)$user['user_id'], $password);
            logActivity('PASSWORD_RESET', 'users', $user['user_id']);
            $success = $isSetup ? "Your password is set! Sign in with your email and the password you just chose."
                                : "Password reset successfully! You can now login.";
        } catch (Exception $e) {
            error_log("reset_password.php: update failed for user {$user['user_id']}: " . $e->getMessage());
            $formError = "Failed to reset password. Please try again.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $isSetup ? 'Set Up Your Account' : 'Reset Password'; ?> — JC Fitness</title>
    <?php require_once __DIR__ . '/includes/site_fonts.php'; echo jcPublicFonts(); /* Bebas Neue / Outfit / Font Awesome from assets/vendor */ ?>
    <?php $jcPwAsset = fn($rel) => $rel . '?v=' . (int)@filemtime(__DIR__ . '/' . $rel); ?>
    <link rel="stylesheet" href="<?php echo $jcPwAsset('assets/css/jc-password.css'); ?>">
    <script src="<?php echo $jcPwAsset('assets/js/jc-password.js'); ?>" defer></script>

    <style>
        /* ═══════════════════════════════════════
           TOKENS
        ═══════════════════════════════════════ */
        :root {
            --red:        #dc3545;
            --red-dark:   #c82333;
            --red-glow:   rgba(220,53,69,.22);
            --red-faint:  rgba(220,53,69,.06);
            --green:      #28a745;
            --green-faint:rgba(40,167,69,.1);
            --amber:      #f59e0b;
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
        }

        *,*::before,*::after { margin:0; padding:0; box-sizing:border-box; }
        html,body { height:100%; overflow:hidden; }
        body { font-family:var(--f-body); background:var(--panel); display:flex; min-height:100vh; }

        /* ═══════════════════════════════════════
           LOADER
        ═══════════════════════════════════════ */
        .loader {
            position:fixed; inset:0; background:var(--panel);
            display:flex; flex-direction:column; align-items:center; justify-content:center;
            z-index:9999; gap:32px;
            transition:opacity .55s var(--ease), visibility .55s;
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
           PAGE SHELL
        ═══════════════════════════════════════ */
        .page {
            display:flex; width:100%;
            opacity:0; animation:fadeIn .8s var(--ease) 1.5s forwards;
        }
        @keyframes fadeIn { to{opacity:1} }

        /* ═══════════════════════════════════════
           LEFT — BRAND PANEL
        ═══════════════════════════════════════ */
        .left {
            width:52%; flex-shrink:0;
            background:var(--panel);
            display:flex; flex-direction:column; justify-content:space-between;
            padding:52px 56px;
            position:relative; overflow:hidden;
        }

        .left::after {
            content:''; position:absolute;
            top:0; right:0; bottom:0; width:1px;
            background:linear-gradient(to bottom,
                transparent 0%,
                rgba(220,53,69,.6) 30%,
                rgba(220,53,69,.6) 70%,
                transparent 100%);
            z-index:3;
        }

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

        .ghost {
            position:absolute; bottom:-70px; left:-8px;
            font-family:var(--f-disp);
            font-size:clamp(200px,25vw,340px);
            color:rgba(255,255,255,.018);
            line-height:1; letter-spacing:-4px;
            pointer-events:none; user-select:none; z-index:0;
        }

        .logo-wrap {
            position:relative; z-index:2;
            animation:fromLeft .7s var(--ease) 1.7s both;
        }
        @keyframes fromLeft { from{opacity:0;transform:translateX(-20px)} to{opacity:1;transform:none} }

        .logo-wrap img {
            width: 88%;
            max-width: 360px;
            display: block;
        }

        .hero {
            position:relative; z-index:2;
            animation:fromLeft .7s var(--ease) 1.85s both;
        }

        .kicker {
            display:flex; align-items:center; gap:12px;
            margin-bottom:20px;
        }
        .kicker-bar { width:34px; height:2px; background:var(--red); flex-shrink:0; }
        .kicker-txt {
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

        .hero-p {
            margin-top:20px;
            font-size:.9rem; font-weight:300;
            color:rgba(255,255,255,.38); line-height:1.75; max-width:300px;
        }

        .stats {
            position:relative; z-index:2;
            display:flex;
            animation:fromLeft .7s var(--ease) 2s both;
        }
        .stat {
            flex:1; padding-top:20px;
            border-top:1px solid var(--border-p);
            display:flex; flex-direction:column; gap:4px;
        }
        .stat + .stat { padding-left:28px; border-left:1px solid var(--border-p); margin-left:28px; }
        .stat-n { font-family:var(--f-disp); font-size:2.3rem; color:var(--white); line-height:1; }
        .stat-n span { color:var(--red); }
        .stat-l { font-size:.67rem; font-weight:600; letter-spacing:.18em; text-transform:uppercase; color:rgba(255,255,255,.28); }

        /* ═══════════════════════════════════════
           RIGHT — FORM PANEL
        ═══════════════════════════════════════ */
        /* align-items:flex-start + .form-wrap margin:auto = centred when the form fits,
           top-aligned and scrollable when it's taller than the screen. (align-items:center
           pushed the top — the logo and the title — above the scroll area, out of reach.) */
        .right {
            flex:1; background:var(--surface);
            display:flex; align-items:flex-start; justify-content:center;
            padding:44px 32px; overflow-y:auto; position:relative;
        }

        .right::before {
            content:''; position:absolute; inset:0; pointer-events:none;
            background-image:radial-gradient(circle, rgba(0,0,0,.06) 1px, transparent 1px);
            background-size:28px 28px;
        }

        .form-wrap {
            position:relative; z-index:1;
            width:100%; max-width:430px; margin:auto 0;
            animation:fromBottom .7s var(--ease) 1.85s both;
        }
        @keyframes fromBottom { from{opacity:0;transform:translateY(26px)} to{opacity:1;transform:none} }

        .m-logo {
            display:none;
            margin-bottom:36px;
        }
        .m-logo img {
            background:#0d0d0d;
            border-radius:12px;
            padding:10px 18px;
            width:220px; display:block;
        }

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

        /* ── State icon (success / error) ── */
        .state-icon {
            width:64px; height:64px; border-radius:18px;
            display:flex; align-items:center; justify-content:center;
            font-size:1.7rem; margin-bottom:22px;
        }
        .state-icon.ok  { background:var(--green-faint); color:var(--green); }
        .state-icon.err { background:var(--red-faint);   color:var(--red); }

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

        /* ── Fields ── */
        .field { margin-bottom:18px; }
        .field-top {
            display:flex; justify-content:space-between; align-items:center;
            margin-bottom:8px;
        }
        .field-top label { font-size:.8rem; font-weight:600; color:var(--ink); letter-spacing:.02em; }

        .ip { position:relative; display:flex; align-items:center; }
        .ip input {
            width:100%; padding:14px 14px 14px 16px;
            background:var(--white);
            border:1.5px solid var(--border-l);
            border-radius:12px;
            font-size:.9rem; font-family:var(--f-body); font-weight:400; color:var(--ink);
            transition:border-color var(--t), box-shadow var(--t);
            appearance: none;
            -webkit-appearance:none;
        }
        .ip input::placeholder { color:#c4c4d4; font-weight:300; }
        .ip input:focus { outline:none; border-color:var(--red); box-shadow:0 0 0 4px var(--red-glow); }
        .ip:focus-within .ip-ic { color:var(--red); }
        .ip input.is-invalid { border-color:var(--red); }
        .ip.has-t input { padding-right:46px; }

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

        .field-error {
            font-size:.78rem; color:var(--red); margin-top:6px; min-height:16px;
        }

        /* ── Password requirements box (assets/css/jc-password.css) in this page's look ── */
        .jc-pwr { margin-top:0; border-radius:10px; border-color:var(--border-l); background:var(--surface); color:var(--ink); font-family:var(--f-body, 'Outfit', sans-serif); }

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
        .submit:disabled { opacity:.75; cursor:default; transform:none; box-shadow:none; }
        .s-arrow { transition:transform var(--t); }
        .submit:hover .s-arrow { transform:translateX(5px); }

        /* ── Secondary action (back to login / request new link) ── */
        .signup {
            display:flex; align-items:center; justify-content:center; gap:8px;
            width:100%; padding:14px;
            background:transparent; border:1.5px solid var(--border-l);
            border-radius:12px; text-align:center; text-decoration:none;
            font-family:var(--f-body); font-size:.88rem; font-weight:600; color:var(--ink);
            transition:border-color var(--t), color var(--t), background var(--t);
        }
        .signup:hover { border-color:var(--red); color:var(--red); background:var(--red-faint); }

        /* ── Loading overlay — real request-triggered feedback, no artificial delay ── */
        .loading-overlay {
            position:fixed; inset:0;
            background:rgba(13,13,13,.55);
            backdrop-filter:blur(4px); -webkit-backdrop-filter:blur(4px);
            display:none; align-items:center; justify-content:center;
            z-index:9500;
        }
        .loading-overlay.active { display:flex; }
        .spinner {
            width:46px; height:46px;
            border:4px solid rgba(255,255,255,.25);
            border-top-color:var(--red);
            border-radius:50%;
            animation:spin .8s linear infinite;
        }
        @keyframes spin { to { transform:rotate(360deg); } }

        /* ═══════════════════════════════════════
           RESPONSIVE
        ═══════════════════════════════════════ */
        @media (max-width:860px) {
            .left { display:none; }
            body  { background:var(--surface); }
            .m-logo { display:block; }
        }
        @media (max-width:480px) {
            .right { padding:28px 18px; }
            .f-title { font-size:2.6rem; }
        }

        /* ═══════════════════════════════════════
           SHARED NAVBAR (auto-hide)
        ═══════════════════════════════════════ */
        .site-nav {
            position: fixed;
            top: 0; left: 0; right: 0;
            z-index: 9000;
            height: 62px;
            background: rgba(10,10,10,0.96);
            backdrop-filter: blur(24px) saturate(160%);
            -webkit-backdrop-filter: blur(24px) saturate(160%);
            border-bottom: 1px solid rgba(255,255,255,0.05);
            display: flex;
            align-items: center;
            padding: 0 40px;
            justify-content: space-between;
            transform: translateY(-100%);
            transition: transform 0.35s cubic-bezier(0.22,1,0.36,1), box-shadow 0.3s;
            box-shadow: 0 4px 32px rgba(0,0,0,0.35);
        }
        .site-nav.visible { transform: translateY(0); }

        .nav-trigger-zone {
            position: fixed;
            top: 0; left: 0; right: 0;
            height: 18px;
            z-index: 8999;
        }

        .site-nav-logo {
            display: flex; align-items: center; gap: 10px;
            font-family: 'Bebas Neue', sans-serif;
            font-size: 20px; letter-spacing: 3px;
            color: #fff; text-decoration: none;
        }
        .site-nav-logo img { height: 34px; width: auto; }
        .site-nav-logo em { color: var(--red); font-style: normal; }

        .site-nav-links {
            display: flex; align-items: center; gap: 4px; list-style: none;
        }
        .site-nav-links a {
            padding: 7px 16px;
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
        .site-nav-auth {
            display: flex; align-items: center;
            position: relative;
        }
        .site-nav-auth .sn-btn {
            height: 36px; padding: 0 16px;
            font-size: 13px; font-weight: 600;
            background: var(--red); color: #fff;
            border: none; border-radius: 7px 0 0 7px;
            cursor: pointer; text-decoration: none;
            display: flex; align-items: center;
            transition: background 0.2s;
            font-family: 'Outfit', sans-serif;
        }
        .site-nav-auth .sn-btn:hover { background: var(--red-dark); }
        .site-nav-auth .sn-arrow {
            height: 36px; width: 30px;
            background: var(--red-dark); color: #fff;
            border: none; border-left: 1px solid rgba(255,255,255,0.15);
            border-radius: 0 7px 7px 0;
            cursor: pointer; display: flex; align-items: center; justify-content: center;
            transition: background 0.2s;
        }
        .site-nav-auth .sn-arrow:hover { background: #7e1010; }
        .site-nav-auth .sn-arrow svg { transition: transform 0.2s; }
        .site-nav-auth .sn-arrow.open svg { transform: rotate(180deg); }
        .sn-dropdown {
            position: absolute; top: calc(100% + 8px); right: 0;
            background: rgba(15,15,15,0.97);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255,255,255,0.08);
            border-radius: 10px; min-width: 155px; padding: 6px;
            box-shadow: 0 16px 48px rgba(0,0,0,0.4);
            opacity: 0; visibility: hidden;
            transform: translateY(-6px);
            transition: opacity 0.2s, transform 0.2s, visibility 0.2s;
            z-index: 9100;
        }
        .sn-dropdown.open { opacity: 1; visibility: visible; transform: translateY(0); }
        .sn-dropdown a {
            display: flex; align-items: center; gap: 10px;
            padding: 10px 13px; font-size: 13px; font-weight: 500;
            color: rgba(255,255,255,0.65); border-radius: 7px;
            transition: background 0.15s, color 0.15s; text-decoration: none;
        }
        .sn-dropdown a:hover { background: rgba(200,40,30,0.18); color: #fff; }
        .sn-dropdown a.sn-active { color: #fff; background: rgba(200,40,30,0.12); }

    </style>
</head>
<body>

<!-- ══ SHARED AUTO-HIDE NAVBAR ══ -->
<div class="nav-trigger-zone" id="navTrigger"></div>
<nav class="site-nav" id="siteNav">
    <a href="index.php" class="site-nav-logo">
        <img src="assets/images/logo2.png" alt="JC Fitness"
             onerror="this.style.display='none'; document.getElementById('navFallbackText').style.display='inline';" />
        <span id="navFallbackText" style="display:none;">JC <em>FITNESS</em></span>
    </a>
    <ul class="site-nav-links">
        <li><a href="index.php">Home</a></li>
        <li><a href="index.php#about">About</a></li>
        <li><a href="index.php#location">Location</a></li>
        <li><a href="index.php#inquiry">Inquiry</a></li>
    </ul>
    <div class="site-nav-auth">
        <a href="login.php" class="sn-btn sn-active">Login</a>
        <button class="sn-arrow" id="snArrow" aria-label="More">
            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
        </button>
        <div class="sn-dropdown" id="snDropdown">
            <a href="login.php" class="sn-active">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
                Sign In
            </a>
            <a href="register.php">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>
                Register
            </a>
        </div>
    </div>
</nav>

<!-- ── LOADER ── -->
<div class="loader" id="loader">
    <img class="loader-logo" src="assets/images/logo2.png" alt="JC Fitness">
    <div class="loader-track"></div>
</div>

<!-- ── LOADING OVERLAY (shown for the actual in-flight request, not a timer) ── -->
<div class="loading-overlay" id="loadingOverlay">
    <div class="spinner"></div>
</div>

<div class="page">

    <!-- ════ LEFT BRAND PANEL ════ -->
    <section class="left" aria-hidden="true">
        <div class="glow glow-1"></div>
        <div class="glow glow-2"></div>
        <div class="ghost">JC</div>

        <div class="logo-wrap">
            <img src="assets/images/logo2.png" alt="JC Fitness">
        </div>

        <!-- Hero -->
        <div class="hero">
            <div class="kicker">
                <span class="kicker-bar"></span>
                <span class="kicker-txt"><?php echo $isSetup ? 'Welcome to JC Fitness' : 'Secure password reset'; ?></span>
            </div>
            <?php if ($isSetup): ?>
            <h1 class="hero-h">
                CREATE<br>
                <span class="c-red">YOUR</span><br>
                <span class="c-outline">PASSWORD</span>
            </h1>
            <p class="hero-p">
                One last step: choose the password you'll use to sign in to your JC Fitness account.
            </p>
            <?php else: ?>
            <h1 class="hero-h">
                CHOOSE<br>
                <span class="c-red">A NEW</span><br>
                <span class="c-outline">PASSWORD</span>
            </h1>
            <p class="hero-p">
                Pick something strong and memorable — you'll use it every time you sign back in.
            </p>
            <?php endif; ?>
        </div>

        <!-- Stats -->
        <div class="stats">
            <div class="stat"><div class="stat-n">4.9<span>/5</span></div><div class="stat-l">Star Rating on Google</div></div>
            <div class="stat"><div class="stat-n">100<span>%</span></div><div class="stat-l">Secure</div></div>
            <div class="stat"><div class="stat-n">24<span>/7</span></div><div class="stat-l">Access</div></div>
        </div>
    </section>

    <!-- ════ RIGHT FORM PANEL ════ -->
    <main class="right">
        <div class="form-wrap">

            <!-- Mobile logo -->
            <div class="m-logo">
                <img src="assets/images/logo2.png" alt="JC Fitness">
            </div>

            <?php if ($success): ?>

            <!-- Success state -->
            <div class="state-icon ok"><i class="fas fa-check-circle"></i></div>
            <div class="fhead">
                <div class="overline">
                    <span class="overline-dot"></span>
                    <span class="overline-txt">All set</span>
                </div>
                <?php if ($isSetup): ?>
                <h1 class="f-title">YOU'RE<br>ALL SET</h1>
                <p class="f-sub">Your JC Fitness account is ready to use.</p>
                <?php else: ?>
                <h1 class="f-title">PASSWORD<br>RESET</h1>
                <p class="f-sub">Your password has been successfully changed.</p>
                <?php endif; ?>
            </div>

            <div class="alert alert-success">
                <i class="fas fa-circle-check"></i>
                <span><?php echo $success; ?></span>
            </div>

            <a href="login.php" class="submit" style="text-decoration:none;">
                SIGN IN
                <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
            </a>

            <?php elseif ($error): ?>

            <!-- Error state -->
            <div class="state-icon err"><i class="fas fa-exclamation-circle"></i></div>
            <div class="fhead">
                <div class="overline">
                    <span class="overline-dot"></span>
                    <span class="overline-txt">Link problem</span>
                </div>
                <h1 class="f-title">INVALID<br>LINK</h1>
                <p class="f-sub">Your password reset link is invalid or has expired.</p>
            </div>

            <div class="alert alert-danger">
                <i class="fas fa-circle-exclamation"></i>
                <span><?php echo $error; ?></span>
            </div>

            <a href="forgot_password.php" class="signup">
                <i class="fas fa-redo-alt"></i> Request New Reset Link
            </a>

            <?php else: ?>

            <!-- Reset form -->
            <div class="fhead">
                <div class="overline">
                    <span class="overline-dot"></span>
                    <span class="overline-txt"><?php echo $isSetup ? 'Account setup' : 'Secure password reset'; ?></span>
                </div>
                <?php if ($isSetup): ?>
                <h1 class="f-title">CREATE<br>PASSWORD</h1>
                <p class="f-sub">Hi <?php echo htmlspecialchars($firstName ?: 'there', ENT_QUOTES, 'UTF-8'); ?>! Choose a password for <strong><?php echo htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8'); ?></strong>.</p>
                <?php else: ?>
                <h1 class="f-title">NEW<br>PASSWORD</h1>
                <p class="f-sub">Enter a new password for <strong><?php echo htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8'); ?></strong></p>
                <?php endif; ?>
            </div>

            <?php if ($formError): ?>
            <div class="alert alert-danger" role="alert">
                <i class="fas fa-circle-exclamation"></i>
                <span><?php echo htmlspecialchars($formError, ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <?php endif; ?>

            <!-- Plain POST to this same page -->
            <form id="resetForm" method="POST" action="" novalidate>
                <?php echo csrf_field(); ?>

                <div class="field">
                    <div class="field-top">
                        <label for="password">New Password</label>
                    </div>
                    <div class="ip has-t">
                        <input type="password" id="password" name="password"
                               placeholder="Enter new password"
                               autocomplete="new-password" required>
                        <button type="button" class="pw-btn" data-toggle-for="password" aria-label="Show password">
                            <i class="far fa-eye"></i>
                        </button>
                    </div>
                </div>

                <div class="field">
                    <div class="field-top">
                        <label for="confirmPassword">Confirm Password</label>
                    </div>
                    <div class="ip has-t">
                        <input type="password" id="confirmPassword" name="confirm_password"
                               placeholder="Confirm new password"
                               autocomplete="new-password" required>
                        <button type="button" class="pw-btn" data-toggle-for="confirmPassword" aria-label="Show password">
                            <i class="far fa-eye"></i>
                        </button>
                    </div>
                    <div class="field-error" id="passwordError"></div>
                </div>

                <!-- What the password needs, ticked off live (includes/password_rules_ui.php) -->
                <div class="field"><?php echo jcPasswordRulesBox('password', 'confirmPassword', ['base' => '']); ?></div>

                <button type="submit" class="submit" id="resetBtn">
                    <?php echo $isSetup ? 'CREATE PASSWORD' : 'RESET PASSWORD'; ?>
                    <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
                </button>
            </form>

            <a href="login.php" class="signup" style="margin-top:18px; border:none; padding:0; font-weight:500; color:var(--muted-form);">
                <i class="fas fa-arrow-left"></i> Remember your password? Log in
            </a>

            <?php endif; ?>

        </div>
    </main>

</div><!-- .page -->

<script>
    // Auto-hide navbar
    (function() {
        const nav = document.getElementById('siteNav');
        const trigger = document.getElementById('navTrigger');
        let hideTimer;
        function showNav() {
            nav.classList.add('visible');
            clearTimeout(hideTimer);
            hideTimer = setTimeout(() => { nav.classList.remove('visible'); }, 2800);
        }
        trigger.addEventListener('mouseenter', showNav);
        nav.addEventListener('mouseenter', () => { clearTimeout(hideTimer); nav.classList.add('visible'); });
        nav.addEventListener('mouseleave', () => { hideTimer = setTimeout(() => nav.classList.remove('visible'), 600); });

        // Dropdown
        const arrow = document.getElementById('snArrow');
        const dd    = document.getElementById('snDropdown');
        if (arrow && dd) {
            arrow.addEventListener('click', (e) => {
                e.stopPropagation();
                const open = dd.classList.toggle('open');
                arrow.classList.toggle('open', open);
            });
            document.addEventListener('click', () => { dd.classList.remove('open'); arrow.classList.remove('open'); });
        }
    })();

    // Page loader
    window.addEventListener('load', () => {
        setTimeout(() => document.getElementById('loader').classList.add('gone'), 1300);
    });

    // Password show/hide toggles (works for both fields)
    document.querySelectorAll('.pw-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const input = document.getElementById(btn.dataset.toggleFor);
            const icon  = btn.querySelector('i');
            const show  = input.type === 'password';
            input.type  = show ? 'text' : 'password';
            icon.className = show ? 'far fa-eye-slash' : 'far fa-eye';
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        });
    });

    // Strength + requirements: the box under Confirm Password (assets/js/jc-password.js)
    const password        = document.getElementById('password');
    const confirmPassword = document.getElementById('confirmPassword');
    const passwordError   = document.getElementById('passwordError');

    // Same character rules the server enforces (includes/password_policy.php)
    const PW = <?php echo json_encode(jcPasswordClientRules()); ?>;
    const pwRules = PW.rules.map(r => Object.assign({}, r, {
        test: r.re ? (s => new RegExp(r.re).test(s)) : (s => [...s].length >= PW.min),
    }));

    if (password) {
        password.addEventListener('input', function() {
            password.classList.remove('is-invalid');
            checkPasswordMatch();
        });
    }

    if (confirmPassword) {
        confirmPassword.addEventListener('input', checkPasswordMatch);
    }

    function checkPasswordMatch() {
        if (password && confirmPassword) {
            if (confirmPassword.value.length > 0) {
                if (password.value !== confirmPassword.value) {
                    passwordError.textContent = 'Passwords do not match';
                    confirmPassword.classList.add('is-invalid');
                } else {
                    passwordError.textContent = '';
                    confirmPassword.classList.remove('is-invalid');
                }
            } else {
                passwordError.textContent = '';
                confirmPassword.classList.remove('is-invalid');
            }
        }
    }

    // Validation + real request-triggered loading feedback
    const resetForm = document.getElementById('resetForm');
    const resetBtn  = document.getElementById('resetBtn');
    const loadingOverlay = document.getElementById('loadingOverlay');

    if (resetForm) {
        resetForm.addEventListener('submit', function(event) {
            // Outline in red whatever the requirements box still misses
            if (window.jcPasswordRules) jcPasswordRules.check(document.getElementById('passwordRules'));
            const failed = pwRules.find(r => !r.test(password.value));
            if (failed) {
                event.preventDefault();
                passwordError.textContent = failed.message;
                password.classList.add('is-invalid');
                password.focus();
                return;
            }

            if (password.value !== confirmPassword.value) {
                event.preventDefault();
                passwordError.textContent = 'Passwords do not match';
                confirmPassword.classList.add('is-invalid');
                confirmPassword.focus();
                return;
            }

            // Valid — let the browser submit for real. The overlay shows exactly
            // while that request is in flight and disappears when the server's
            // response (this same page, re-rendered with success/error state) loads.
            loadingOverlay.classList.add('active');
            resetBtn.disabled = true;
        });
    }

    // If the page is restored from bfcache (e.g. the user hits Back), make sure
    // the loading state doesn't stay stuck from a previous submit.
    window.addEventListener('pageshow', function(e) {
        if (e.persisted) {
            loadingOverlay.classList.remove('active');
            if (resetBtn) resetBtn.disabled = false;
        }
    });
</script>
</body>
</html>
