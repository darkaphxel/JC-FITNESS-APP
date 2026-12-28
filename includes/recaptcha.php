<?php
// ============================================
// GOOGLE reCAPTCHA v3 — BOT PROTECTION FOR THE PUBLIC FORMS
// Setup, keys and everything else needed: docs/recaptcha_setup.md
//
// No "I'm not a robot" checkbox anywhere (removed 2026-10-26). On every
// protected submit the page asks Google for a fresh invisible v3 token
// (assets/js/jc-captcha.js → JcCaptcha.send / token) and posts it WITH the
// form as recaptcha_token. The form's own handler checks it with
// jcCaptchaPassed('<action>') before it does anything else.
//
// The picture puzzle: when v3 scores the visitor below the PM sensitivity
// and the v2 "Invisible reCAPTCHA badge" key is in .env, the handler answers
// "puzzle" (jcCaptchaRefusal) instead of refusing. The page then runs
// Google's invisible v2 check — Google pops up its image puzzle when it
// suspects a bot, or lets the person through silently — and sends the form
// again with that answer as recaptcha_puzzle. Real visitors score high and
// never see it.
//
// Fails closed: a missing, expired, reused or foreign token, a low score
// with no puzzle key, a failed puzzle, or Google being unreachable all refuse
// the request with JC_CAPTCHA_FAIL_TEXT. Passing never does anything by
// itself — the form's own checks (password, email code, …) still run after.
//
// With no v3 keys in .env, or switched off in PM › Settings › Security,
// nothing loads and every check passes — the forms work as they did before.
// ============================================

require_once __DIR__ . '/config.php';

// Protected actions = the v3 action names Google reports back
const JC_CAPTCHA_ACTIONS = [
    'login'           => 'Sign in',
    'signup_otp'      => 'Sign-up email code',
    'forgot_password' => 'Forgot password',
    'inquiry'         => 'Homepage inquiry',
];

// Lowest v3 score accepted per PM sensitivity (0 = bot … 1 = human).
// 'always' (testing, only with the puzzle key) is above any score, so every
// submit goes through the picture-puzzle step.
const JC_CAPTCHA_SENSITIVITY = [
    'relaxed'  => 0.3,
    'balanced' => 0.5,
    'strict'   => 0.7,
    'always'   => 2.0,
];

// What a refusal says, whatever the reason (the reason itself stays internal)
const JC_CAPTCHA_FAIL_TEXT = 'Security verification failed. Please try again.';

// Google's public v2 test secret: every check passes with it (testing only)
const JC_CAPTCHA_GOOGLE_TEST_SECRET = '6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe';

// ── Configuration ───────────────────────────────────────────

// recaptcha_enabled / recaptcha_sensitivity from the settings table,
// read once per request (index.php doesn't load functions.php/getSetting).
function jcCaptchaSetting(string $key, $default) {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            require_once __DIR__ . '/database.php';
            $rows = Database::getInstance()
                ->query("SELECT setting_key, setting_value FROM settings
                         WHERE setting_key IN ('recaptcha_enabled', 'recaptcha_sensitivity')")
                ->resultSet();
            foreach ($rows as $row) {
                $cache[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Throwable $e) {
            error_log('reCAPTCHA: could not read settings — ' . $e->getMessage());
        }
    }
    return $cache[$key] ?? $default;
}

function jcCaptchaConfigured(): bool {
    return RECAPTCHA_V3_SITE_KEY !== '' && RECAPTCHA_V3_SECRET_KEY !== '';
}

function jcCaptchaEnabled(): bool {
    return jcCaptchaConfigured() && (string)jcCaptchaSetting('recaptcha_enabled', '1') === '1';
}

function jcCaptchaSensitivity(): string {
    $value = (string)jcCaptchaSetting('recaptcha_sensitivity', 'balanced');
    if ($value === 'always' && !jcCaptchaPuzzleReady()) {
        return 'balanced';   // without the puzzle it would refuse everyone
    }
    return isset(JC_CAPTCHA_SENSITIVITY[$value]) ? $value : 'balanced';
}

// The picture puzzle's key: Google's v2 "Invisible reCAPTCHA badge" type
// (a checkbox-type key doesn't work invisibly). Google's public test pair
// passes everything, so it only counts outside production.
function jcCaptchaPuzzleReady(): bool {
    return RECAPTCHA_V2_INVISIBLE_SITE_KEY !== '' && RECAPTCHA_V2_INVISIBLE_SECRET_KEY !== ''
        && !(APP_ENV === 'production' && RECAPTCHA_V2_INVISIBLE_SECRET_KEY === JC_CAPTCHA_GOOGLE_TEST_SECRET);
}

function jcCaptchaMinScore(): float {
    return JC_CAPTCHA_SENSITIVITY[jcCaptchaSensitivity()];
}

// Hostnames a token may have been made on, checked in production only:
// RECAPTCHA_HOSTNAMES in .env (comma separated), else APP_URL's host. Each
// with and without "www.".
function jcCaptchaExpectedHosts(): array {
    $list  = RECAPTCHA_HOSTNAMES !== '' ? explode(',', RECAPTCHA_HOSTNAMES) : [(string)parse_url(APP_URL, PHP_URL_HOST)];
    $hosts = [];
    foreach ($list as $host) {
        $host = preg_replace('/^www\./', '', strtolower(trim($host)));
        if ($host !== '') {
            $hosts[] = $host;
            $hosts[] = 'www.' . $host;
        }
    }
    return array_values(array_unique($hosts));
}

// One summary for the PM settings card.
function jcCaptchaStatus(): array {
    return [
        'configured'  => jcCaptchaConfigured(),
        'switched_on' => (string)jcCaptchaSetting('recaptcha_enabled', '1') === '1',
        'active'      => jcCaptchaEnabled(),
        'sensitivity' => jcCaptchaSensitivity(),
        'min_score'   => jcCaptchaMinScore(),
        'puzzle'      => jcCaptchaPuzzleReady(),
    ];
}

// ── Talking to Google ───────────────────────────────────────

// POSTs a token to Google's siteverify. 'reachable' => false means Google
// couldn't be asked at all (network/DNS/TLS), not that the token was bad.
function jcCaptchaSiteVerify(string $secret, string $token): array {
    // CLI test seam only (see docs/recaptcha_setup.md › Testing) — a web
    // request can never set it.
    if (PHP_SAPI === 'cli' && isset($GLOBALS['jcCaptchaFakeVerify']) && is_callable($GLOBALS['jcCaptchaFakeVerify'])) {
        return $GLOBALS['jcCaptchaFakeVerify']($secret, $token);
    }

    $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'secret'   => $secret,
            'response' => $token,
            'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_CONNECTTIMEOUT => 4,
    ]);
    $body  = curl_exec($ch);
    $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    unset($ch); // PHP 8 frees the handle (curl_close is deprecated in 8.5)

    if ($body === false || $code !== 200) {
        return ['reachable' => false, 'error' => $error !== '' ? $error : "HTTP {$code}"];
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return ['reachable' => false, 'error' => 'unreadable response'];
    }
    return ['reachable' => true] + $data;
}

// Google tokens are long opaque strings; anything else isn't worth a call.
function jcCaptchaTokenLooksValid(string $token): bool {
    $len = strlen($token);
    return $len >= 20 && $len <= 5000 && preg_match('/^[A-Za-z0-9_\-]+$/', $token);
}

// ── The check ───────────────────────────────────────────────

// Checks what was posted with $action's form: the v3 token, or the picture
// puzzle's answer ($puzzleToken) when the page was asked for one. Fails closed:
//   ['ok' => true,  'reason' => 'ok'|'puzzle'|'off', 'score' => float|null, 'puzzle' => false]
//   ['ok' => false, 'reason' => 'unknown'|'missing'|'malformed'|'unreachable'
//                   |'expired'|'secret'|'invalid'|'action'|'hostname'|'score'
//                   |'puzzle_expired'|'puzzle_invalid', 'score' => …, 'puzzle' => bool]
// 'puzzle' => true = don't just refuse: ask the page for the picture puzzle
// (a low v3 score, or a puzzle answer that didn't go through) — only when its
// key is set. Google answers a token only once (a reused one comes back as
// 'timeout-or-duplicate', like one older than 2 minutes), so no token can
// pass twice. 'off' = protection off or no v3 keys: not checked.
function jcCaptchaCheckToken(string $action, string $token, string $puzzleToken = ''): array {
    $result = fn(bool $ok, string $reason, $score = null, bool $puzzle = false)
            => ['ok' => $ok, 'reason' => $reason, 'score' => $score, 'puzzle' => $puzzle];
    if (!isset(JC_CAPTCHA_ACTIONS[$action])) {
        return $result(false, 'unknown');   // a typo in a handler shows up at once
    }
    if (!jcCaptchaEnabled()) {
        return $result(true, 'off');
    }

    // The picture puzzle's answer (Google's v2 invisible check)
    $puzzleToken = trim($puzzleToken);
    if ($puzzleToken !== '' && jcCaptchaPuzzleReady()) {
        if (!jcCaptchaTokenLooksValid($puzzleToken)) {
            return $result(false, 'puzzle_invalid', null, true);
        }
        $google = jcCaptchaSiteVerify(RECAPTCHA_V2_INVISIBLE_SECRET_KEY, $puzzleToken);
        if (!$google['reachable']) {
            error_log('reCAPTCHA: siteverify unreachable (' . ($google['error'] ?? '?') . ") — refused \"{$action}\" puzzle");
            return $result(false, 'unreachable');
        }
        if (empty($google['success'])) {
            $codes = $google['error-codes'] ?? [];
            if (in_array('invalid-input-secret', $codes, true) || in_array('missing-input-secret', $codes, true)) {
                error_log('reCAPTCHA: Google rejected RECAPTCHA_V2_INVISIBLE_SECRET_KEY — check .env');
                return $result(false, 'secret');
            }
            return $result(false, in_array('timeout-or-duplicate', $codes, true) ? 'puzzle_expired' : 'puzzle_invalid', null, true);
        }
        if (!jcCaptchaHostOk($google, $action)) {
            return $result(false, 'hostname');
        }
        return $result(true, 'puzzle');
    }

    $token = trim($token);
    if ($token === '') {
        return $result(false, 'missing');
    }
    if (!jcCaptchaTokenLooksValid($token)) {
        return $result(false, 'malformed');
    }

    $google = jcCaptchaSiteVerify(RECAPTCHA_V3_SECRET_KEY, $token);
    if (!$google['reachable']) {
        // Never let it through unchecked — that would be the bypass
        error_log('reCAPTCHA: siteverify unreachable (' . ($google['error'] ?? '?') . ") — refused \"{$action}\"");
        return $result(false, 'unreachable');
    }
    if (empty($google['success'])) {
        $codes = $google['error-codes'] ?? [];
        if (in_array('invalid-input-secret', $codes, true) || in_array('missing-input-secret', $codes, true)) {
            error_log('reCAPTCHA: Google rejected RECAPTCHA_V3_SECRET_KEY — check .env');
            return $result(false, 'secret');
        }
        return $result(false, in_array('timeout-or-duplicate', $codes, true) ? 'expired' : 'invalid');
    }

    $score = isset($google['score']) ? (float)$google['score'] : null;
    if (($google['action'] ?? '') !== $action) {
        return $result(false, 'action', $score);
    }
    if (!jcCaptchaHostOk($google, $action)) {
        return $result(false, 'hostname', $score);
    }
    $forceTest = RECAPTCHA_FORCE_CHALLENGE === '1' && APP_ENV !== 'production';
    if ($score === null || $score < jcCaptchaMinScore() || $forceTest) {
        return $result(false, 'score', $score, jcCaptchaPuzzleReady());
    }
    return $result(true, 'ok', $score);
}

// Production only: the token must have been made on this site (Google's
// 'hostname'). Logged when it wasn't — usually a domain missing from APP_URL.
function jcCaptchaHostOk(array $google, string $action): bool {
    if (APP_ENV !== 'production') {
        return true;
    }
    $hosts = jcCaptchaExpectedHosts();
    $host  = strtolower((string)($google['hostname'] ?? ''));
    if ($hosts && in_array($host, $hosts, true)) {
        return true;
    }
    error_log("reCAPTCHA: \"{$action}\" token made on \"{$host}\", expected " . implode(' / ', $hosts) . ' — set RECAPTCHA_HOSTNAMES if that host is yours');
    return false;
}

// The last check this request made (jcCaptchaPassed), for jcCaptchaRefusal()
function jcCaptchaLast(?array $set = null): array {
    static $last = ['ok' => true, 'reason' => 'off', 'score' => null, 'puzzle' => false];
    if ($set !== null) {
        $last = $set;
    }
    return $last;
}

// The protected handler's one call, before it does anything else: what was
// posted with the form (recaptcha_token, or recaptcha_puzzle), checked for
// $action.
function jcCaptchaPassed(string $action): bool {
    $check = jcCaptchaCheckToken($action, (string)($_POST['recaptcha_token'] ?? ''), (string)($_POST['recaptcha_puzzle'] ?? ''));
    jcCaptchaLast($check);
    return $check['ok'];
}

// After jcCaptchaPassed() said no: should the page run the picture puzzle?
function jcCaptchaWantsPuzzle(): bool {
    return !empty(jcCaptchaLast()['puzzle']);
}

// What a JSON handler answers after jcCaptchaPassed() said no: ask the page
// for the picture puzzle (jc-captcha.js runs it and sends again), or refuse.
function jcCaptchaRefusal(): array {
    return jcCaptchaWantsPuzzle() ? ['puzzle' => true] : ['message' => JC_CAPTCHA_FAIL_TEXT];
}

// ── Page output ─────────────────────────────────────────────

// Root-relative app path ('/JC' locally, '' at a domain root), worked out the
// same way as BASE_PATH (config.php).
function jcCaptchaBasePath(): string {
    return rtrim((string)(parse_url(BASE_URL, PHP_URL_PATH) ?? ''), '/');
}

// CSS + client script, once per page, only when protection is on. Not
// deferred: the pages' inline scripts need window.JcCaptcha while parsing.
// Config rides on the script tag's data-config (no JSON <script> blocks).
// $opts['prime'] = 'now' (load Google's script right away) or 'lazy'
// (when an element with [data-jcc-prime] scrolls near or is focused).
// $opts['badge'] = true shows Google's floating reCAPTCHA badge on this page
// (hidden everywhere else, where jcCaptchaNotice() stands in for it).
function jcCaptchaAssets(array $opts = []): string {
    if (!jcCaptchaEnabled()) {
        return '';
    }
    $config = [
        'v3'     => RECAPTCHA_V3_SITE_KEY,
        'puzzle' => jcCaptchaPuzzleReady() ? RECAPTCHA_V2_INVISIBLE_SITE_KEY : '',
        'prime'  => ($opts['prime'] ?? 'now') === 'lazy' ? 'lazy' : 'now',
        'badge'  => !empty($opts['badge']),
    ];
    $root = dirname(__DIR__);
    $css  = jcCaptchaBasePath() . '/assets/css/jc-captcha.css?v=' . (@filemtime($root . '/assets/css/jc-captcha.css') ?: time());
    $js   = jcCaptchaBasePath() . '/assets/js/jc-captcha.js?v=' . (@filemtime($root . '/assets/js/jc-captcha.js') ?: time());
    return '<link rel="stylesheet" href="' . htmlspecialchars($css, ENT_QUOTES, 'UTF-8') . '">' . "\n"
         . '<script src="' . htmlspecialchars($js, ENT_QUOTES, 'UTF-8') . '" data-config="'
         . htmlspecialchars(json_encode($config), ENT_QUOTES, 'UTF-8') . '"></script>' . "\n";
}

// Google requires this wording on every protected form where the floating
// reCAPTCHA badge is hidden (jc-captcha.css; login.php shows both).
function jcCaptchaNotice(string $extraClass = ''): string {
    if (!jcCaptchaEnabled()) {
        return '';
    }
    $class = trim('jcc-note ' . $extraClass);
    return '<p class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '">'
         . '<svg viewBox="0 0 24 24" width="13" height="13" aria-hidden="true"><path fill="currentColor" d="M12 2 4 5v6.1c0 5 3.4 9.7 8 10.9 4.6-1.2 8-5.9 8-10.9V5l-8-3Zm-1.2 14.2-3.5-3.5 1.4-1.4 2.1 2.1 4.9-4.9 1.4 1.4-6.3 6.3Z"/></svg>'
         . '<span>This site is protected by reCAPTCHA and the Google '
         . '<a href="https://policies.google.com/privacy" target="_blank" rel="noopener">Privacy Policy</a> and '
         . '<a href="https://policies.google.com/terms" target="_blank" rel="noopener">Terms of Service</a> apply.</span>'
         . '</p>';
}
