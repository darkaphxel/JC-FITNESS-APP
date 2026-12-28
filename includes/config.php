<?php
// ============================================
// JC FITNESS GYM MANAGEMENT SYSTEM
// Configuration File
// ============================================

// ── .ENV ─────────────────────────────────────────────────────
// Real credentials live in .env (gitignored) — never hardcode them here,
// since this file (unlike .env) is tracked in git. Loaded FIRST so every
// setting below (DB, APP_URL, APP_ENV, SMTP...) can come from it.
// See .env.example for the keys. SMTP_USER is a real Gmail address and
// SMTP_PASS a 16-character Gmail App Password, NOT the account password
// (requires 2-Step Verification enabled on that Google account).
// Read from the folder ABOVE the app first, then the app folder. On a host
// the app is the web root (public_html), so a .env one level up can never be
// downloaded; locally it stays in htdocs/JC. The first file to set a key wins.
foreach ([dirname(__DIR__, 2) . '/.env', dirname(__DIR__) . '/.env'] as $_envFile) {
    if (!is_file($_envFile)) continue;
    foreach (file($_envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $_envLine) {
        $_envLine = trim($_envLine);
        if ($_envLine === '' || $_envLine[0] === '#' || strpos($_envLine, '=') === false) continue;
        [$_envKey, $_envVal] = explode('=', $_envLine, 2);
        $_envKey = trim($_envKey);
        // Don't clobber a real OS/Apache-level env var (e.g. SetEnv) with a blank .env line
        if (getenv($_envKey) === false) {
            putenv($_envKey . '=' . trim($_envVal));
        }
    }
}
unset($_envFile, $_envLine, $_envKey, $_envVal);

// Database Configuration — defaults are local XAMPP's; a host sets DB_* in .env
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('DB_NAME', getenv('DB_NAME') ?: 'jc_fitness_db');

// ── URL & PATH CONFIGURATION ─────────────────────────────────
// APP_URL in .env = the site's address, e.g. https://jcfitness.site. Set it on
// a live server: email links and cron mail are built from it.
//
// Left blank (local XAMPP), it is worked out from the request, and the path
// from where the app sits under the web root: '/JC' in htdocs/JC, '' when
// the app IS the web root (e.g. Hostinger's public_html). Same code, both places.
// ─────────────────────────────────────────────────────────────
$_jcAppDir  = str_replace('\\', '/', (string)realpath(__DIR__ . '/..'));
$_jcDocRoot = !empty($_SERVER['DOCUMENT_ROOT'])
    ? str_replace('\\', '/', rtrim((string)realpath($_SERVER['DOCUMENT_ROOT']), '/\\'))
    : '';
$_jcPath = ($_jcDocRoot !== '' && stripos($_jcAppDir . '/', $_jcDocRoot . '/') === 0)
    ? substr($_jcAppDir, strlen($_jcDocRoot))
    : '/JC';   // CLI (cron) has no web root — the old default; APP_URL decides on a live server
$_detected_url = (getenv('APP_URL') ?: '') !== ''
    ? rtrim(getenv('APP_URL'), '/')
    : (function () use ($_jcPath) {
        // Derive from the actual request instead of hardcoding 'localhost', so the
        // site still loads its assets correctly when opened via 127.0.0.1, a LAN IP
        // (e.g. testing on a phone), a custom local hostname, or a non-default port.
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            ? 'https'
            : ($_SERVER['REQUEST_SCHEME'] ?? 'http');
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return $scheme . '://' . $host . $_jcPath;
    })();
unset($_jcAppDir, $_jcDocRoot, $_jcPath);

// URL path of the app: '/JC' locally, '' at a domain root. Build links as BASE_PATH . '/uploads/...'.
define('BASE_PATH', rtrim((string)parse_url($_detected_url, PHP_URL_PATH), '/'));
define('APP_URL',   $_detected_url);
define('BASE_URL',  $_detected_url);   // alias — used across the codebase

// 'local' (default, matches today's XAMPP-with-no-.env behavior) or
// 'production' — set via .env / vhost SetEnv, same pattern as APP_URL above.
// Gates dev-only conveniences (e.g. the forgot-password demo reset link)
// so they can't leak into a misconfigured production deploy.
define('APP_ENV', getenv('APP_ENV') ?: 'local');

// Server filesystem path for saving uploaded files
// Trailing slash included.
// From the app's own folder (not DOCUMENT_ROOT), so it is also right in CLI/cron runs.
define('UPLOAD_PATH', str_replace('\\', '/', dirname(__DIR__)) . '/assets/uploads/');

// Public URL for rendering uploaded files in HTML (src=, background-image: url())
// Trailing slash included.
define('UPLOAD_URL', BASE_URL . '/assets/uploads/');

// Application constants
define('APP_NAME',     'JC Fitness Gym Management System');
define('APP_VERSION',  '1.0.0');
define('APP_TIMEZONE', 'Asia/Manila');

// Set Timezone
date_default_timezone_set(APP_TIMEZONE);

// Session Configuration
ini_set('session.cookie_httponly', 1);
ini_set('session.use_only_cookies', 1);
// HTTPS-only cookie whenever the request arrived over HTTPS (same rule as
// session.php) — stays off on local XAMPP's plain HTTP.
$_jcHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.cookie_secure', $_jcHttps ? 1 : 0);
ini_set('session.cookie_samesite', 'Strict');

// File Upload Configuration — UPLOAD_PATH and UPLOAD_URL defined above
define('MAX_FILE_SIZE', 5242880); // 5MB
define('ALLOWED_EXTENSIONS', ['jpg', 'jpeg', 'png', 'gif', 'pdf']);

// Pagination
define('ITEMS_PER_PAGE', 20);

// Security
define('PASSWORD_MIN_LENGTH', 6);
define('SESSION_TIMEOUT', 3600); // 1 hour
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_TIMEOUT', 900); // 15 minutes

// Business Rules
// Cosmetic-only "how full does this trainer look" threshold used by workload
// badges/bars across the BA admin pages. NOT an enforced cap — the real,
// enforced trainer capacity rule is hour-based (trainer_capacity table,
// see the auto_assign_trainer_to_member stored procedure). This constant
// exists so the display badges can't drift out of sync with each other the
// way they previously did (one file used 10, another used 15).
define('TRAINER_MEMBER_CAP_DISPLAY', 10);
define('MAX_ADVANCE_BOOKING_DAYS', 30);
define('DEFAULT_SESSION_DURATION', 60); // minutes
define('PAYMENT_REMINDER_DAYS', '7,3,1'); // Send reminders 7, 3, and 1 day before due

// ── EMAIL (SMTP) CONFIGURATION ── values come from .env (loaded at the top)
define('SMTP_HOST', getenv('SMTP_HOST') ?: 'smtp.gmail.com');
define('SMTP_PORT', (int)(getenv('SMTP_PORT') ?: 587));
define('SMTP_USER', getenv('SMTP_USER') ?: '');
define('SMTP_PASS', getenv('SMTP_PASS') ?: '');
define('SMTP_FROM_NAME', getenv('SMTP_FROM_NAME') ?: 'JC Fitness Gym');

// PhilSMS gateway (see docs/sms_implementation_plan.md). Credentials stay
// blank until a real account exists; sendSMS() (includes/functions.php)
// no-ops safely when they're empty, same as sendEmail() does for blank SMTP.
define('PHILSMS_API_TOKEN', getenv('PHILSMS_API_TOKEN') ?: '');
// Alphanumeric sender name shown as the "from", max 11 characters — PhilSMS
// requires this on every send, not just a per-message override. 'PhilSMS' is
// the account's free, pre-approved default sender ID (confirmed working);
// a custom one (e.g. a gym-branded name) needs requesting via the PhilSMS
// dashboard's Sender ID page first, and may involve a fee/approval wait.
define('PHILSMS_SENDER_ID', getenv('PHILSMS_SENDER_ID') ?: 'PhilSMS');
// Shared secret api/notifications.php's send_sms action checks incoming
// requests against (parallel to send_email reusing SMTP_PASS the same way).
// Was hardcoded to a placeholder string before — now .env-driven like every
// other secret in this file.
define('SMS_API_KEY', getenv('SMS_API_KEY') ?: '');
// Dev-only: '1' fakes every SMS send as successful, 'fail' fakes failure —
// lets sendSMS() callers be tested end-to-end without spending real credits
// or having PHILSMS_API_TOKEN configured yet. Leave unset in production.
define('SMS_FAKE_MODE', getenv('SMS_FAKE_MODE') ?: '');

// Google Identity Services — Client ID only (no secret needed; ID tokens are
// verified server-side via Google's tokeninfo endpoint, see includes/google_auth.php)
define('GOOGLE_CLIENT_ID', getenv('GOOGLE_CLIENT_ID') ?: '');

// Claude API — used by includes/ai_narrative_client.php to write the AI
// feedback summary narrative. Leave blank to disable (falls back to the
// deterministic template in fiGenerateSummaryText()).
define('ANTHROPIC_API_KEY', getenv('ANTHROPIC_API_KEY') ?: '');

// GIPHY GIF search — used by member/messages.php & trainer/messages.php's
// chat GIF picker. Leave blank to fall back to the old "reuse a GIF someone
// already shared" picker instead of live search. (Tenor's API was
// discontinued by Google in 2026 — GIPHY replaced it here.)
define('GIPHY_API_KEY', getenv('GIPHY_API_KEY') ?: '');

// Google reCAPTCHA v3 — invisible bot protection on the public forms (sign
// in, sign-up email code, forgot password, homepage inquiry). One "Score
// based (v3)" key pair from https://www.google.com/recaptcha/admin/create
// with the site's domain(s) on it; there is no checkbox anywhere. Leave the
// v3 pair blank to turn bot protection off. Everything needed (keys,
// domains, privacy text, testing): docs/recaptcha_setup.md
define('RECAPTCHA_V3_SITE_KEY',   getenv('RECAPTCHA_V3_SITE_KEY') ?: '');
define('RECAPTCHA_V3_SECRET_KEY', getenv('RECAPTCHA_V3_SECRET_KEY') ?: '');
// Optional: Google's picture puzzle for the visitors v3 thinks may be bots —
// a "Challenge (v2) › Invisible reCAPTCHA badge" key pair (the checkbox type
// doesn't work for this). Blank = those visitors are refused instead.
define('RECAPTCHA_V2_INVISIBLE_SITE_KEY',   getenv('RECAPTCHA_V2_INVISIBLE_SITE_KEY') ?: '');
define('RECAPTCHA_V2_INVISIBLE_SECRET_KEY', getenv('RECAPTCHA_V2_INVISIBLE_SECRET_KEY') ?: '');
// Optional: the hostnames a token must come from, comma separated (www. is
// added automatically). Blank = APP_URL's host. Checked in production only.
define('RECAPTCHA_HOSTNAMES', getenv('RECAPTCHA_HOSTNAMES') ?: '');
// Dev-only: '1' treats every v3 check as a low score, so the picture puzzle
// (or, without its key, the refusal) can be tried with real keys. Ignored in
// production.
define('RECAPTCHA_FORCE_CHALLENGE', getenv('RECAPTCHA_FORCE_CHALLENGE') ?: '');

// Error Reporting
if (($_SERVER['SERVER_NAME'] ?? '') == 'localhost' || ($_SERVER['SERVER_NAME'] ?? '') == '127.0.0.1') {
    error_reporting(E_ALL);
    // FIX: Keep display_errors OFF even locally — PHP notices/warnings printed to output
    // corrupt JSON AJAX responses with "<br /><b>Notice</b>..." before the JSON starts.
    // Errors are still logged to your PHP error_log where you can read them safely.
    ini_set('display_errors', 0);
    ini_set('log_errors', 1);
} elseif (APP_ENV === 'production') {
    // Live server: never shown, always logged, into storage/logs/ (web access
    // denied). Hosts often default to an "error_log" file next to each script,
    // inside the public folders. A log already pointed at storage/ (the mail
    // worker's) is kept.
    error_reporting(E_ALL & ~E_DEPRECATED);
    ini_set('display_errors', 0);
    ini_set('log_errors', 1);
    if (strpos(str_replace('\\', '/', (string)ini_get('error_log')), '/storage/') === false) {
        $_jcLogDir = __DIR__ . '/../storage/logs';
        if (is_dir($_jcLogDir) || @mkdir($_jcLogDir, 0750, true)) {
            ini_set('error_log', $_jcLogDir . '/php_errors.log');
        }
        unset($_jcLogDir);
    }
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
}

// Start Session if not started
// FIX: always use the app's named session (JCFITNESS_SESSION) so every
// bootstrap path lands in the SAME session store. Without the name, this
// session_start() would create a separate PHPSESSID session — a request
// entering through config.php first would then look "logged out" even
// though the user is logged in under JCFITNESS_SESSION (split-brain).
if (session_status() == PHP_SESSION_NONE) {
    session_name('JCFITNESS_SESSION');
    session_set_cookie_params([
        'lifetime' => 86400,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $_jcHttps,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);
    session_start();
}

// Helper function for legacy code
function getDBConnection() {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        die("Connection failed: " . $conn->connect_error);
    }
    return $conn;
}
?>