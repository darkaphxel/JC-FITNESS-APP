<?php
require_once 'includes/session.php';
require_once 'includes/functions.php';
require_once 'includes/mailer.php';
require_once 'includes/recaptcha.php';   // invisible reCAPTCHA v3 before a reset email is sent

/** @var Database $db */

$error = '';
$success = '';
$captchaPuzzle = false;   // Google wants its picture puzzle first: the form comes back and runs it
$step = isset($_GET['step']) ? $_GET['step'] : 'request';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = "Your session expired — please try again.";
    } elseif ($step == 'request' && !jcCaptchaPassed('forgot_password')) {
        // reCAPTCHA posted with the form (or the picture puzzle's answer),
        // checked before any lookup
        if (jcCaptchaWantsPuzzle()) {
            $captchaPuzzle = true;
        } else {
            $error = JC_CAPTCHA_FAIL_TEXT;
        }
    } elseif ($step == 'request') {
        $email = sanitize($_POST['email']);

        // Check if email exists
        $db->query("SELECT user_id, first_name, password_reset_expires FROM users WHERE email = :email");
        $db->bind(':email', $email);
        $user = $db->single();

        // Same message whether or not the email is registered — revealing
        // that distinction would let anyone enumerate member emails.
        $success = "If that email is registered with us, we've sent a password reset link to it.";

        // Cooldown: a token just issued (still >59 min from its own 1-hour
        // expiry, i.e. created <~1 min ago) isn't replaced or re-sent —
        // otherwise repeated requests let an attacker email-bomb a member's
        // inbox indefinitely. The generic message above still stands either
        // way so this can't be used to distinguish a real account either.
        $recentlyRequested = $user && !empty($user['password_reset_expires'])
            && strtotime($user['password_reset_expires']) > strtotime('+59 minutes');

        if ($user && !$recentlyRequested) {
            // Generate reset token
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));

            // Save token
            $db->query("UPDATE users SET password_reset_token = :token, password_reset_expires = :expires WHERE email = :email");
            $db->bind(':token', $token);
            $db->bind(':expires', $expires);
            $db->bind(':email', $email);
            $db->execute();

            $reset_link = APP_URL . "/reset_password.php?token=" . $token;
            $emailBody = "<p>Hi {$user['first_name']},</p>"
                       . "<p>We received a request to reset your JC Fitness password. Click the link below to choose a new one:</p>"
                       . "<p><a href=\"{$reset_link}\">{$reset_link}</a></p>"
                       . "<p>This link expires in 1 hour. If you didn't request this, you can safely ignore this email.</p>";

            if (!queueEmail($email, "Reset your JC Fitness password", $emailBody, null, [], ['priority' => 'high', 'expires_in' => 3600])) {
                // SMTP not configured/failed — only ever show the live link
                // in local dev. Anywhere else, fail closed: log it and keep
                // showing the generic message above so the token never
                // leaks into the HTTP response.
                if (APP_ENV === 'local') {
                    $success = "Password reset link (demo — email not configured yet): <a href='$reset_link'>$reset_link</a>";
                } else {
                    error_log("forgot_password.php: sendEmail failed for {$email}, reset link not delivered.");
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password — JC Fitness</title>
    <?php require_once __DIR__ . '/includes/site_fonts.php'; echo jcPublicFonts(); /* Bebas Neue / Outfit / Font Awesome from assets/vendor */ ?>
    <script src="https://accounts.google.com/gsi/client?hl=en" async defer></script>
    <?php echo jcCaptchaAssets(); ?>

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

        /* ── Demo reset-link box (SMTP not configured fallback) ── */
        .link-box {
            background:var(--white); border:1.5px solid var(--border-l); border-radius:12px;
            padding:14px 16px; margin-bottom:20px;
            font-size:.83rem; line-height:1.6; word-break:break-all;
        }
        .link-box a { color:var(--red); font-weight:500; text-decoration:none; }
        .link-box a:hover { text-decoration:underline; }

        /* ── Fields ── */
        .field { margin-bottom:18px; }
        .field-top {
            display:flex; justify-content:space-between; align-items:center;
            margin-bottom:8px;
        }
        .field-top label { font-size:.8rem; font-weight:600; color:var(--ink); letter-spacing:.02em; }

        .ip { position:relative; display:flex; align-items:center; }
        .ip-ic {
            position:absolute; left:0; width:46px; height:100%;
            display:flex; align-items:center; justify-content:center;
            color:#c2c2d0; font-size:.88rem; pointer-events:none;
            transition:color var(--t); z-index:1;
        }
        .ip input {
            width:100%; padding:14px 14px 14px 42px;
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

        .field-hint {
            display:flex; align-items:center; gap:6px;
            margin-top:8px; font-size:.78rem; color:#adb5bd;
        }
        .field-hint i { font-size:.72rem; color:var(--red); }
        .field-error {
            font-size:.78rem; color:var(--red); margin-top:6px; min-height:16px;
        }

        /* ── Google sign-in button (same pattern as login.php) ── */
        .g-btn-wrap { position:relative; height:48px; margin-bottom:20px; }
        .g-btn-visual {
            position:absolute; inset:0;
            display:flex; align-items:center; justify-content:center; gap:10px;
            background:var(--white); border:1.5px solid var(--border-l); border-radius:12px;
            font-family:var(--f-body); font-size:.88rem; font-weight:600; color:var(--ink);
            pointer-events:none; transition:border-color var(--t), box-shadow var(--t);
        }
        .g-btn-wrap:hover .g-btn-visual { border-color:#c2c2d0; box-shadow:0 2px 12px rgba(0,0,0,.06); }
        .g-btn-wrap #googleBtnContainer {
            position:absolute; inset:0; width:100%; height:100%;
            overflow:hidden; opacity:.01;
        }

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

        /* ── Divider ── */
        .divider { display:flex; align-items:center; gap:14px; margin:22px 0; }
        .div-line { flex:1; height:1px; background:var(--border-l); }
        .div-txt { font-size:.72rem; color:var(--muted-form); letter-spacing:.12em; white-space:nowrap; }

        /* ── Secondary action (back to login / try again) ── */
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
                <span class="kicker-txt">Account recovery</span>
            </div>
            <h1 class="hero-h">
                RESET<br>
                <span class="c-red">YOUR</span><br>
                <span class="c-outline">ACCESS</span>
            </h1>
            <p class="hero-p">
                No worries — it happens. Enter the email on your account and we'll send you a secure link to get back in.
            </p>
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
            <div class="state-icon ok"><i class="fas fa-envelope-open-text"></i></div>
            <div class="fhead">
                <div class="overline">
                    <span class="overline-dot"></span>
                    <span class="overline-txt">Check your email</span>
                </div>
                <h1 class="f-title">LINK<br>SENT</h1>
                <p class="f-sub">We've sent instructions to reset your password.</p>
            </div>

            <div class="alert alert-success">
                <i class="fas fa-circle-check"></i>
                <span>Reset link generated successfully</span>
            </div>

            <!-- Demo reset link (shown when SMTP isn't configured) -->
            <div class="link-box">
                <i class="fas fa-link" style="color:var(--muted-form); margin-right:6px;"></i><?php echo $success; ?>
            </div>

            <a href="login.php" class="signup">
                <i class="fas fa-arrow-left"></i> Back to Login
            </a>

            <?php elseif ($error): ?>

            <!-- Error state -->
            <div class="state-icon err"><i class="fas fa-exclamation-circle"></i></div>
            <div class="fhead">
                <div class="overline">
                    <span class="overline-dot"></span>
                    <span class="overline-txt">Something went wrong</span>
                </div>
                <h1 class="f-title">TRY<br>AGAIN</h1>
                <p class="f-sub">We couldn't process that request.</p>
            </div>

            <div class="alert alert-danger">
                <i class="fas fa-circle-exclamation"></i>
                <span><?php echo $error; ?></span>
            </div>

            <a href="forgot_password.php" class="signup">
                <i class="fas fa-redo-alt"></i> Try Again
            </a>

            <?php else: ?>

            <!-- Request form -->
            <div class="fhead">
                <div class="overline">
                    <span class="overline-dot"></span>
                    <span class="overline-txt">Account recovery</span>
                </div>
                <h1 class="f-title">FORGOT<br>PASSWORD</h1>
                <p class="f-sub">Enter your email and we'll send you a reset link</p>
            </div>

            <!-- Signed up with Google? Skip the reset entirely. -->
            <div class="g-btn-wrap" id="gBtnWrap">
                <div class="g-btn-visual">
                    <svg width="18" height="18" viewBox="0 0 18 18" aria-hidden="true">
                        <path fill="#4285F4" d="M17.64 9.2c0-.637-.057-1.251-.164-1.84H9v3.481h4.844a4.14 4.14 0 0 1-1.796 2.716v2.259h2.908c1.702-1.567 2.684-3.875 2.684-6.615z"/>
                        <path fill="#34A853" d="M9 18c2.43 0 4.467-.806 5.956-2.184l-2.908-2.259c-.806.54-1.837.86-3.048.86-2.344 0-4.328-1.584-5.036-3.711H.957v2.332A8.997 8.997 0 0 0 9 18z"/>
                        <path fill="#FBBC05" d="M3.964 10.706A5.41 5.41 0 0 1 3.68 9c0-.593.102-1.17.284-1.706V4.962H.957A8.996 8.996 0 0 0 0 9c0 1.452.348 2.827.957 4.038l3.007-2.332z"/>
                        <path fill="#EA4335" d="M9 3.58c1.321 0 2.508.454 3.44 1.345l2.582-2.58C13.463.891 11.426 0 9 0A8.997 8.997 0 0 0 .957 4.962L3.964 7.294C4.672 5.167 6.656 3.58 9 3.58z"/>
                    </svg>
                    <span>Continue with Google</span>
                </div>
                <div id="googleBtnContainer"></div>
            </div>

            <div class="divider">
                <div class="div-line"></div>
                <span class="div-txt">OR RESET YOUR PASSWORD</span>
                <div class="div-line"></div>
            </div>

            <form id="googleAuthForm" method="POST" action="ajax/google_auth_handler.php" style="display:none;">
                <input type="hidden" name="credential" id="googleCredentialInput">
                <input type="hidden" name="intent" value="login">
            </form>

            <!-- FORM — backend untouched, still a plain POST to this same page -->
            <form id="forgotForm" method="POST" action="" novalidate<?php echo $captchaPuzzle ? ' data-jcc-puzzle' : ''; ?>>
                <?php echo csrf_field(); ?>
                <input type="hidden" name="recaptcha_token" id="recaptchaToken" value="">
                <input type="hidden" name="recaptcha_puzzle" id="recaptchaPuzzle" value="">
                <div class="field">
                    <div class="field-top">
                        <label for="email">Email address</label>
                    </div>
                    <div class="ip">
                        <span class="ip-ic"><i class="far fa-envelope"></i></span>
                        <input type="email" id="email" name="email"
                               placeholder="you@example.com"
                               value="<?php echo $captchaPuzzle ? htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') : ''; ?>"
                               autocomplete="email" required>
                    </div>
                    <div class="field-error" id="emailError"></div>
                    <div class="field-hint">
                        <i class="fas fa-info-circle"></i>
                        <span>We'll send a reset link to this email</span>
                    </div>
                </div>

                <button type="submit" class="submit" id="submitBtn">
                    SEND LINK
                    <span class="s-arrow"><i class="fas fa-arrow-right"></i></span>
                </button>
                <?php echo jcCaptchaNotice(); ?>
            </form>

            <a href="login.php" class="signup" style="margin-top:18px; border:none; padding:0; font-weight:500; color:var(--muted-form);">
                <i class="fas fa-arrow-left"></i> Back to Login
            </a>

            <?php endif; ?>

        </div>
    </main>

</div><!-- .page -->

<script>
    function handleGoogleCredential(response) {
        document.getElementById('googleCredentialInput').value = response.credential;
        document.getElementById('googleAuthForm').submit();
    }

    window.addEventListener('load', function () {
        var container = document.getElementById('googleBtnContainer');
        if (!container || typeof google === 'undefined' || !google.accounts) return;

        google.accounts.id.initialize({
            client_id: '<?php echo htmlspecialchars(GOOGLE_CLIENT_ID); ?>',
            callback: handleGoogleCredential
        });
        google.accounts.id.renderButton(container, {
            type: 'standard',
            theme: 'outline',
            size: 'large',
            width: container.offsetWidth,
            locale: 'en'
        });
    });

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

    // Email validation + real request-triggered loading feedback
    const emailInput = document.getElementById('email');
    const emailError = document.getElementById('emailError');
    const forgotForm = document.getElementById('forgotForm');
    const submitBtn  = document.getElementById('submitBtn');
    const loadingOverlay = document.getElementById('loadingOverlay');
    const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

    if (emailInput) {
        emailInput.addEventListener('input', function() {
            const value = this.value;
            if (value.length > 0 && !emailPattern.test(value)) {
                emailError.textContent = 'Please enter a valid email address';
                emailInput.classList.add('is-invalid');
            } else {
                emailError.textContent = '';
                emailInput.classList.remove('is-invalid');
            }
        });
    }

    if (forgotForm) {
        forgotForm.addEventListener('submit', function(event) {
            if (!emailInput.value.trim()) {
                event.preventDefault();
                emailError.textContent = 'Please enter your email address';
                emailInput.classList.add('is-invalid');
                emailInput.focus();
                return;
            }

            if (!emailPattern.test(emailInput.value)) {
                event.preventDefault();
                emailError.textContent = 'Please enter a valid email address';
                emailInput.classList.add('is-invalid');
                emailInput.focus();
                return;
            }

            // Valid — let the browser submit for real. The overlay shows exactly
            // while that request is in flight and disappears when the server's
            // response (this same page, re-rendered with success/error state) loads.
            // With bot protection on, a fresh invisible reCAPTCHA v3 token goes in
            // with the form first (includes/recaptcha.php checks it).
            if (window.JcCaptcha && JcCaptcha.enabled) {
                event.preventDefault();
                if (submitBtn.disabled) return;   // already on its way
                setForgotBusy(true);
                JcCaptcha.token('forgot_password').then(function (token) {
                    sendForgot(token, '');
                }, function (err) {
                    setForgotBusy(false);
                    showForgotAlert(err.message);
                });
                return;
            }
            loadingOverlay.classList.add('active');
            submitBtn.disabled = true;
        });

        // The server sent the form back because Google wants its picture
        // puzzle first (the invisible check thought it might be a bot): run
        // it, then send the form again with its answer
        if (forgotForm.hasAttribute('data-jcc-puzzle') && window.JcCaptcha) {
            setForgotBusy(true);
            JcCaptcha.puzzle().then(function (answer) {
                sendForgot('', answer);
            }, function (err) {
                setForgotBusy(false);
                showForgotAlert(err.message);
            });
        }
    }

    // The real (classic) POST, carrying the token or the puzzle's answer
    function sendForgot(token, puzzleAnswer) {
        document.getElementById('recaptchaToken').value = token;
        document.getElementById('recaptchaPuzzle').value = puzzleAnswer;
        loadingOverlay.classList.add('active');
        HTMLFormElement.prototype.submit.call(forgotForm);
    }

    // Button while the security check runs: disabled, arrow → spinner
    function setForgotBusy(on) {
        submitBtn.disabled = on;
        var icon = submitBtn.querySelector('.s-arrow i');
        if (icon) icon.className = on ? 'fas fa-circle-notch fa-spin' : 'fas fa-arrow-right';
        if (on) { var old = document.getElementById('forgotAlert'); if (old) old.remove(); }
    }
    // The security check couldn't run (Google blocked or offline)
    function showForgotAlert(text) {
        var alert = document.createElement('div');
        alert.className = 'alert alert-danger';
        alert.id = 'forgotAlert';
        alert.setAttribute('role', 'alert');
        alert.innerHTML = '<i class="fas fa-circle-exclamation"></i><span></span>';
        alert.querySelector('span').textContent = text;
        forgotForm.before(alert);
    }

    // If the page is restored from bfcache (e.g. the user hits Back), make sure
    // the loading state doesn't stay stuck from a previous submit.
    window.addEventListener('pageshow', function(e) {
        if (e.persisted) {
            loadingOverlay.classList.remove('active');
            if (submitBtn) setForgotBusy(false);
        }
    });
</script>
</body>
</html>
