<?php
// ============================================
// AUTHENTICATION CLASS
// Enhanced Role-Based Access Control
// ============================================

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/email_templates.php';
require_once __DIR__ . '/plan_pricing.php';   // jcSignupFees()
require_once __DIR__ . '/discounts.php';      // the discount list + sales-import columns (sets a database up once)

class Auth {
    private static $instance = null;
    private $db;
    private $session;
    
    // Role hierarchy and permissions
    private $roleHierarchy = [
        'project_manager'  => 4,
        'brand_ambassador' => 3,
        'trainer'          => 2,
        'member'           => 1
    ];
    
    // Allowed pages per role
    private $allowedPaths = [
        'project_manager' => [
            '/project_manager/',
            '/api/'
        ],
        'brand_ambassador' => [
            '/brand_ambassador/',
            '/api/'
        ],
        'trainer' => [
            '/trainer/',
            '/api/'
        ],
        'member' => [
            '/member/',
            '/api/'
        ],
        'public' => [
            '/',
            '/index.php',
            '/login.php',
            '/register.php',
            '/forgot_password.php',
            '/reset_password.php',
            '/assets/',
            '/logout.php'
        ]
    ];
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function __construct() {
        try {
            $this->db = Database::getInstance();
            $this->session = Session::getInstance();
        } catch (Exception $e) {
            error_log("Auth constructor error: " . $e->getMessage());
        }
    }
    
    // ============================================
    // LOGIN METHOD
    // ============================================
    public function login($email, $password) {
        // Get max login attempts from settings
        $maxAttempts = $this->getMaxLoginAttempts();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';

        // Same PM-configured threshold locks either the one email being
        // guessed, or the source IP if it's spread its failures across many
        // different emails (password spraying) — neither check alone catches
        // both patterns.
        if ($this->isLoginLocked($email, $maxAttempts) || $this->isIpLoginLocked($ip, $maxAttempts)) {
            return ['success' => false, 'message' => 'Too many failed attempts. Please try again in 15 minutes.'];
        }
        
        try {
            $user = $this->db->query("SELECT u.*, r.role_name, r.permissions 
                                      FROM users u 
                                      JOIN roles r ON u.role_id = r.role_id 
                                      WHERE u.email = :email")
                             ->bind(':email', $email)
                             ->single();
            
            if ($user && password_verify($password, $user['password_hash'])) {
                if (!$user['is_active']) {
                    return ['success' => false, 'message' => $this->getInactiveAccountMessage($user)];
                }

                $this->resetLoginAttempts($email);

                if ($this->twoFactorNeeded($user)) {
                    return $this->beginTwoFactor($user);
                }

                $this->session->setUser($user);
                $redirectUrl = $this->getRoleRedirectUrl($user['role_name']);

                return ['success' => true, 'user' => $user, 'redirect' => $redirectUrl];
            } else {
                $this->recordFailedAttempt($email);
                return ['success' => false, 'message' => 'Invalid email or password', 'bad_credentials' => true];
            }
        } catch (Exception $e) {
            error_log("Login error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Login failed. Please try again.'];
        }
    }

    // `is_active = 0` is overloaded — it's the same flag for "brand-new
    // signup awaiting approval" and "member terminated by staff" (see
    // brand_ambassador/members.php's termination flow, which sets
    // members.terminated_at together with is_active = 0), and "application
    // rejected" (brand_ambassador/approve_members.php sets members.rejected_at).
    // Distinguish them here so login shows the right message instead of one
    // generic "not activated yet" for all three. Used by login(),
    // loginWithGoogle(), and confirmGoogleLink() — every place that checks
    // $user['is_active']. The result is shown as HTML, so data is escaped.
    private function getInactiveAccountMessage($user) {
        if ((int)($user['role_id'] ?? 0) === 4) { // role_id 4 = member
            try {
                // SELECT *: rejected_at only exists once add_rejection_columns.sql has run
                $member = $this->db->query("SELECT * FROM members WHERE user_id = :uid")
                                   ->bind(':uid', $user['user_id'])
                                   ->single();
                $terminated = $member && !empty($member['terminated_at']);
                $rejected   = $member && !$terminated && !empty($member['rejected_at']);
                if ($terminated || $rejected) {
                    $branch = !empty($user['branch_id'])
                        ? $this->db->query("SELECT branch_name, contact_number FROM branches WHERE branch_id = :bid")
                                   ->bind(':bid', $user['branch_id'])
                                   ->single()
                        : null;
                    $esc = fn($s) => htmlspecialchars(html_entity_decode((string)$s, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
                    $contactLine = $branch
                        ? "Please contact {$esc($branch['branch_name'])}" . (trim((string)$branch['contact_number']) !== '' ? " at {$esc($branch['contact_number'])}" : '')
                        : "Please contact your branch";
                    if ($terminated) {
                        return "Your membership has been terminated. {$contactLine}, or <a href=\"index.php#inquiry\">send us an inquiry</a>.";
                    }
                    // The branch can restore the application (Approve Members › Rejected)
                    $reason = rtrim(trim((string)($member['rejection_reason'] ?? '')), '.');
                    return "Your membership application was not approved" . ($reason !== '' ? " (reason: {$esc($reason)})" : '')
                         . ". {$contactLine} to have it reviewed again, or <a href=\"index.php#inquiry\">send us an inquiry</a>.";
                }
            } catch (Exception $e) {
                error_log("getInactiveAccountMessage: " . $e->getMessage());
            }
        }
        return "Your account is pending approval. We'll notify you once it's approved.";
    }

    // ============================================
    // SIGN-IN CODE (email one-time code, "2FA")
    // ============================================
    // Who gets it (twoFactorNeeded): members at EVERY sign-in by default —
    // PM › Settings › Security › "Sign-in code for members" (setting
    // member_signin_code: every | new_device | off); staff only while
    // 'require_2fa' is on, once per trusted device. Password and Google
    // sign-ins alike. The code: 6 digits, only its SHA-256 in
    // users.two_factor_code, valid CODE_TTL, CODE_TRIES wrong guesses before
    // it's cancelled (the failed-login lockout counts them too), re-sent at
    // most every CODE_RESEND seconds and CODE_SENDS times per sign-in. The
    // code screen (login.php) reads twoFactorScreen().
    private const CODE_TTL     = 600;    // 10 minutes
    private const CODE_RESEND  = 30;     // seconds between sends
    private const CODE_SENDS   = 6;      // the first code + 5 resends per sign-in
    private const CODE_TRIES   = 5;      // wrong guesses per code
    private const CODE_PENDING = 1800;   // an unfinished code screen is dropped after 30 minutes

    // 'every' (default) | 'new_device' | 'off'
    public static function memberCodeMode() {
        $mode = (string)getSetting('member_signin_code', 'every');
        return in_array($mode, ['every', 'new_device', 'off'], true) ? $mode : 'every';
    }

    private function beginTwoFactor($user) {
        if (!$this->sendTwoFactorCodeEmail($user)) {
            return ['success' => false, 'message' => "We couldn't send your sign-in code. Please try again or contact the gym."];
        }

        $_SESSION['pending_2fa_user_id'] = $user['user_id'];
        $_SESSION['2fa_started']   = time();
        $_SESSION['2fa_last_sent'] = time();
        $_SESSION['2fa_sends']     = 1;
        $_SESSION['2fa_tries']     = 0;
        return ['success' => false, 'requires_2fa' => true, 'message' => 'We emailed you a sign-in code.'];
    }

    // A code screen is open in this session (not left for more than CODE_PENDING)
    public function twoFactorPending() {
        if (empty($_SESSION['pending_2fa_user_id'])) {
            return false;
        }
        $started = (int)($_SESSION['2fa_started'] ?? 0);
        if ($started === 0) {
            $_SESSION['2fa_started'] = time();   // started before this version — give it the full window
        } elseif (time() - $started > self::CODE_PENDING) {
            $this->clearTwoFactor();
            return false;
        }
        return true;
    }

    public function clearTwoFactor() {
        unset($_SESSION['pending_2fa_user_id'], $_SESSION['2fa_started'], $_SESSION['2fa_last_sent'],
              $_SESSION['2fa_sends'], $_SESSION['2fa_tries']);
    }

    // What the code screen shows: the masked address, seconds left on the code
    // and until "Resend" works, whether "Trust this device" is offered, and a
    // shortcut into the person's webmail. null = no code screen open.
    public function twoFactorScreen() {
        if (!$this->twoFactorPending()) {
            return null;
        }
        try {
            $user = $this->db->query("SELECT u.user_id, u.email, u.two_factor_expires, r.role_name
                                      FROM users u JOIN roles r ON u.role_id = r.role_id
                                      WHERE u.user_id = :uid")
                             ->bind(':uid', $_SESSION['pending_2fa_user_id'])
                             ->single();
        } catch (Exception $e) {
            error_log("twoFactorScreen: " . $e->getMessage());
            $user = null;
        }
        if (!$user) {
            $this->clearTwoFactor();
            return null;
        }
        $left = !empty($user['two_factor_expires']) ? strtotime($user['two_factor_expires']) - time() : 0;
        return [
            'email'      => self::maskEmail((string)$user['email']),
            'expires_in' => max(0, $left),
            'resend_in'  => max(0, self::CODE_RESEND - (time() - (int)($_SESSION['2fa_last_sent'] ?? 0))),
            'trust_days' => $this->mayTrustDevice($user) ? self::trustedDeviceDays() : 0,
            'mail'       => self::webmailFor((string)$user['email']),
        ];
    }

    // "da•••••l@gmail.com" — enough to recognise, not enough to read off a screen
    public static function maskEmail($email) {
        [$local, $domain] = array_pad(explode('@', (string)$email, 2), 2, '');
        $n = mb_strlen($local);
        $shown = $n <= 2
            ? mb_substr($local, 0, 1) . str_repeat('•', max(1, $n - 1))
            : mb_substr($local, 0, 2) . str_repeat('•', min(6, max(3, $n - 3))) . mb_substr($local, -1);
        return $shown . ($domain !== '' ? '@' . $domain : '');
    }

    // ['label' => 'Gmail', 'url' => …] for the big webmail providers, else null.
    // Gmail opens on a search for the code email, Spam included.
    public static function webmailFor($email) {
        $domain = strtolower(substr(strrchr((string)$email, '@') ?: '', 1));
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $q = 'subject:"sign-in code" in:anywhere newer_than:1d' . (SMTP_USER !== '' ? ' from:' . SMTP_USER : '');
            return ['label' => 'Gmail', 'url' => 'https://mail.google.com/mail/u/0/#search/' . rawurlencode($q)];
        }
        $apps = [
            'Outlook'      => [['outlook.com', 'hotmail.com', 'live.com', 'msn.com'], 'https://outlook.live.com/mail/0/'],
            'Yahoo Mail'   => [['yahoo.com', 'ymail.com', 'yahoo.com.ph'], 'https://mail.yahoo.com/'],
            'iCloud Mail'  => [['icloud.com', 'me.com', 'mac.com'], 'https://www.icloud.com/mail'],
        ];
        foreach ($apps as $label => [$domains, $url]) {
            if (in_array($domain, $domains, true)) {
                return ['label' => $label, 'url' => $url];
            }
        }
        return null;
    }

    private function sendTwoFactorCodeEmail($user) {
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expires = date('Y-m-d H:i:s', time() + self::CODE_TTL);

        try {
            $this->db->query("UPDATE users SET two_factor_code = :code, two_factor_expires = :expires WHERE user_id = :uid")
                     ->bind(':code', hash('sha256', $code))
                     ->bind(':expires', $expires)
                     ->bind(':uid', $user['user_id'])
                     ->execute();
        } catch (Exception $e) {
            error_log("sendTwoFactorCodeEmail: failed to store code: " . $e->getMessage());
            return false;
        }

        // The code in the subject too, so it can be read straight off the
        // phone's notification; the body says when and on what it was asked.
        $minutes = (int)(self::CODE_TTL / 60);
        $subject = "{$code} is your JC Fitness sign-in code";
        $body = renderSignInCodeEmail($user['first_name'] ?? '', $code, $minutes,
                                      date('M j, Y · g:i A'), $this->deviceLabel($_SERVER['HTTP_USER_AGENT'] ?? ''),
                                      APP_URL . '/forgot_password.php');

        // SMS is an additive second channel here, same as the password-change
        // codes in member/profile.php and trainer/change_password.php — login
        // itself still succeeds off the email code alone if SMS fails/is off.
        $smsMessage = "JC Fitness sign-in code: {$code}. Expires in {$minutes} minutes. Didn't try to sign in? Change your password.";
        $smsSent = sendSMS($user['contact_number'] ?? '', $smsMessage);

        // Queued (sent by the background worker within seconds) so the login
        // request doesn't wait ~3-6s on Gmail SMTP. High priority: jumps ahead
        // of any bulk mail; dropped if still unsent when the code expires.
        return queueEmail($user['email'], $subject, $body, null, [], ['priority' => 'high', 'expires_in' => self::CODE_TTL]) || $smsSent;
    }

    // $trustDevice: the "Trust this device" box on the code screen — this
    // browser then skips the code (see TRUSTED DEVICES below), where allowed.
    // A refusal says why: 'tries_left' (wrong code), 'expired' (send a new
    // one), 'locked' (failed-login lockout) or 'restart' (sign in again).
    public function verifyTwoFactorCode($code, $trustDevice = false) {
        if (!$this->twoFactorPending()) {
            return ['success' => false, 'restart' => true, 'message' => 'Your sign-in timed out. Please sign in again.'];
        }
        $userId = $_SESSION['pending_2fa_user_id'];

        try {
            $user = $this->db->query("SELECT u.*, r.role_name, r.permissions
                                      FROM users u JOIN roles r ON u.role_id = r.role_id
                                      WHERE u.user_id = :uid")
                             ->bind(':uid', $userId)
                             ->single();

            if (!$user) {
                $this->clearTwoFactor();
                return ['success' => false, 'restart' => true, 'message' => 'Your sign-in timed out. Please sign in again.'];
            }

            $maxAttempts = $this->getMaxLoginAttempts();
            if ($this->isLoginLocked($user['email'], $maxAttempts) || $this->isIpLoginLocked($_SERVER['REMOTE_ADDR'] ?? '', $maxAttempts)) {
                return ['success' => false, 'locked' => true, 'message' => 'Too many failed attempts. Please try again in 15 minutes.'];
            }

            if (empty($user['two_factor_code']) || empty($user['two_factor_expires'])) {
                return ['success' => false, 'expired' => true, 'message' => 'That code can\'t be used any more. Send yourself a new one.'];
            }
            if (strtotime($user['two_factor_expires']) <= time()) {
                return ['success' => false, 'expired' => true, 'message' => 'This code has expired. Send yourself a new one.'];
            }

            $code = preg_replace('/\D/', '', (string)$code);
            if (strlen($code) !== 6 || !hash_equals($user['two_factor_code'], hash('sha256', $code))) {
                $this->recordFailedAttempt($user['email']);
                $tries = (int)($_SESSION['2fa_tries'] ?? 0) + 1;
                $_SESSION['2fa_tries'] = $tries;
                if ($this->isLoginLocked($user['email'], $maxAttempts)) {
                    return ['success' => false, 'locked' => true, 'tries_left' => 0,
                            'message' => 'Too many wrong codes. For your security, please try again in 15 minutes.'];
                }
                $left = self::CODE_TRIES - $tries;
                if ($left <= 0) {
                    // Cancel it: guessing on means sending a new one first
                    $this->db->query("UPDATE users SET two_factor_code = NULL, two_factor_expires = NULL WHERE user_id = :uid")
                             ->bind(':uid', $userId)
                             ->execute();
                    return ['success' => false, 'expired' => true, 'tries_left' => 0,
                            'message' => 'That\'s ' . self::CODE_TRIES . ' wrong codes, so we cancelled it. Send yourself a new one.'];
                }
                return ['success' => false, 'tries_left' => $left,
                        'message' => "That code isn't right. {$left} " . ($left === 1 ? 'try' : 'tries') . ' left.'];
            }

            $this->db->query("UPDATE users SET two_factor_code = NULL, two_factor_expires = NULL WHERE user_id = :uid")
                     ->bind(':uid', $userId)
                     ->execute();
            $this->resetLoginAttempts($user['email']);
            $this->clearTwoFactor();

            if ($trustDevice && $this->mayTrustDevice($user)) {
                $this->trustThisDevice($user);
            }

            $this->session->setUser($user);
            $redirectUrl = $this->getRoleRedirectUrl($user['role_name']);

            return ['success' => true, 'user' => $user, 'redirect' => $redirectUrl];

        } catch (Exception $e) {
            error_log("verifyTwoFactorCode error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Verification failed. Please try again.'];
        }
    }

    // A new code replaces the old one. 'retry_after' = seconds to wait first.
    public function resendTwoFactorCode() {
        if (!$this->twoFactorPending()) {
            return ['success' => false, 'restart' => true, 'message' => 'Your sign-in timed out. Please sign in again.'];
        }
        $userId = $_SESSION['pending_2fa_user_id'];

        $wait = self::CODE_RESEND - (time() - (int)($_SESSION['2fa_last_sent'] ?? 0));
        if ($wait > 0) {
            return ['success' => false, 'retry_after' => $wait, 'message' => "Please wait {$wait} seconds before asking for another code."];
        }
        if ((int)($_SESSION['2fa_sends'] ?? 1) >= self::CODE_SENDS) {
            return ['success' => false, 'message' => "That's a lot of codes. Check your Spam folder, or sign in again in a few minutes."];
        }

        try {
            $user = $this->db->query("SELECT user_id, email, first_name, contact_number FROM users WHERE user_id = :uid")
                             ->bind(':uid', $userId)
                             ->single();
        } catch (Exception $e) {
            $user = null;
        }
        if (!$user) {
            $this->clearTwoFactor();
            return ['success' => false, 'restart' => true, 'message' => 'Your sign-in timed out. Please sign in again.'];
        }

        $maxAttempts = $this->getMaxLoginAttempts();
        if ($this->isLoginLocked($user['email'], $maxAttempts) || $this->isIpLoginLocked($_SERVER['REMOTE_ADDR'] ?? '', $maxAttempts)) {
            return ['success' => false, 'locked' => true, 'message' => 'Too many failed attempts. Please try again in 15 minutes.'];
        }

        if (!$this->sendTwoFactorCodeEmail($user)) {
            return ['success' => false, 'message' => "We couldn't send a new code. Please try again shortly."];
        }

        $_SESSION['2fa_last_sent'] = time();
        $_SESSION['2fa_sends']     = (int)($_SESSION['2fa_sends'] ?? 1) + 1;
        $_SESSION['2fa_tries']     = 0;
        return ['success' => true, 'message' => 'New code sent. It replaces the one before.'];
    }

    // ============================================
    // TRUSTED DEVICES — the 2FA code is asked once per device
    // ============================================
    // Ticking "Trust this device" on the code screen stores a random token in
    // a cookie and only its SHA-256 in trusted_devices
    // (migrations/2026_10_trusted_devices.sql). That browser then skips the
    // code until the trust expires (PM setting trusted_device_days, 0 = always
    // ask) or the password changes (pw_fingerprint — covers every
    // password-change flow). One cookie per account (jctd_<hash of user id>),
    // so a shared front-desk PC can keep several staff accounts trusted.
    // Logging out keeps the trust: it belongs to the device, not the session.
    // No table (migration not run) = the code is simply asked every time.
    // Members follow their own setting (see SIGN-IN CODE above): with 'every'
    // a trusted device doesn't skip it. A member whose address can't receive
    // mail signs in without it — a member imported with no email (they add one
    // on their first-login page, includes/migrated_member.php) or a demo
    // account (@….test): the code would be a dead end for them.
    private function twoFactorNeeded($user) {
        if (($user['role_name'] ?? '') === 'member') {
            if (function_exists('jcIsUndeliverableAddress') && jcIsUndeliverableAddress($user['email'] ?? '')) {
                return false;
            }
            switch (self::memberCodeMode()) {
                case 'every':      return true;
                case 'new_device': return !$this->isTrustedDevice($user);
                default:           return false;
            }
        }
        return is2FARequired() && !$this->isTrustedDevice($user);
    }

    // Whether the code screen offers "Trust this device" to this account
    private function mayTrustDevice($user) {
        if (self::trustedDeviceDays() === 0) {
            return false;
        }
        return ($user['role_name'] ?? '') !== 'member' || self::memberCodeMode() === 'new_device';
    }

    public static function trustedDeviceDays() {
        return max(0, min(365, (int)getSetting('trusted_device_days', 30)));
    }

    private function trustedDeviceCookie($userId) {
        return 'jctd_' . substr(hash('sha256', 'jc-trusted-device|' . $userId), 0, 16);
    }

    private function isTrustedDevice($user) {
        if (self::trustedDeviceDays() === 0) {
            return false;
        }
        $token = $_COOKIE[$this->trustedDeviceCookie($user['user_id'])] ?? '';
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return false;
        }
        try {
            $device = $this->db->query("SELECT device_id, pw_fingerprint FROM trusted_devices
                                        WHERE token_hash = :hash AND user_id = :uid AND expires_at > NOW()")
                               ->bind(':hash', hash('sha256', $token))
                               ->bind(':uid', $user['user_id'])
                               ->single();
            if (!$device || !hash_equals($device['pw_fingerprint'], hash('sha256', (string)$user['password_hash']))) {
                return false;
            }
            $this->db->query("UPDATE trusted_devices SET last_used_at = NOW() WHERE device_id = :id")
                     ->bind(':id', $device['device_id'])
                     ->execute();
            return true;
        } catch (Exception $e) {
            error_log("isTrustedDevice: " . $e->getMessage());
            return false;
        }
    }

    private function trustThisDevice($user) {
        $days = self::trustedDeviceDays();
        if ($days === 0) {
            return;
        }
        $token   = bin2hex(random_bytes(32));
        $expires = time() + $days * 86400;
        try {
            $this->db->query("DELETE FROM trusted_devices WHERE expires_at < NOW()")->execute();
            $this->db->query("INSERT INTO trusted_devices (user_id, token_hash, pw_fingerprint, device_label, ip_address, expires_at)
                              VALUES (:uid, :hash, :fp, :label, :ip, :expires)")
                     ->bind(':uid', $user['user_id'])
                     ->bind(':hash', hash('sha256', $token))
                     ->bind(':fp', hash('sha256', (string)$user['password_hash']))
                     ->bind(':label', $this->deviceLabel($_SERVER['HTTP_USER_AGENT'] ?? ''))
                     ->bind(':ip', $_SERVER['REMOTE_ADDR'] ?? null)
                     ->bind(':expires', date('Y-m-d H:i:s', $expires))
                     ->execute();
        } catch (Exception $e) {
            error_log("trustThisDevice: " . $e->getMessage());
            return;
        }
        setcookie($this->trustedDeviceCookie($user['user_id']), $token, [
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    // "Chrome on Windows" — a readable name for the device list
    private function deviceLabel($ua) {
        $browser = 'Browser';
        foreach (['Edg/' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox/' => 'Firefox', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari'] as $needle => $name) {
            if (stripos($ua, $needle) !== false) { $browser = $name; break; }
        }
        $os = '';
        foreach (['Windows' => 'Windows', 'Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Mac OS' => 'Mac', 'Linux' => 'Linux'] as $needle => $name) {
            if (stripos($ua, $needle) !== false) { $os = $name; break; }
        }
        return $os !== '' ? "{$browser} on {$os}" : $browser;
    }

    // ============================================
    // REGISTRATION EMAIL VERIFICATION (email OTP)
    // ============================================
    // Verifies ownership of a manually-typed registration email BEFORE the
    // account exists, so pre-account state lives in $_SESSION rather than on
    // a `users` row — mirrors the pending_google/pending_2fa_user_id
    // session-flag convention used elsewhere in this class. Google sign-ups
    // skip this entirely; their email is already verified by Google itself
    // (see includes/google_auth.php).
    private const REG_OTP_COOLDOWN_SECONDS = 45;
    private const REG_OTP_EXPIRY_SECONDS   = 600;
    private const REG_OTP_MAX_ATTEMPTS     = 5;

    public function sendRegistrationEmailOtp($email) {
        $email = trim($email);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Please enter a valid email address.'];
        }

        if ($this->isEmailExists($email)) {
            return ['success' => false, 'message' => 'Email already registered'];
        }

        $existing = $_SESSION['reg_email_otp'] ?? null;
        if ($existing && strtolower($existing['email']) === strtolower($email)) {
            $remaining = self::REG_OTP_COOLDOWN_SECONDS - (time() - $existing['last_sent']);
            if ($remaining > 0) {
                return ['success' => false, 'message' => 'Please wait a moment before requesting another code.', 'retry_after' => $remaining];
            }
        }

        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $subject = "Verify Your Email — JC Fitness";
        $body = "<p>Hi there,</p>"
              . "<p>Your JC Fitness email verification code is:</p>"
              . "<p style=\"font-size:24px; font-weight:bold; letter-spacing:4px;\">{$code}</p>"
              . "<p>This code will expire in 10 minutes. If you didn't request this, you can ignore this email.</p>";

        if (!queueEmail($email, $subject, $body, null, [], ['priority' => 'high', 'expires_in' => self::REG_OTP_EXPIRY_SECONDS])) {
            return ['success' => false, 'message' => "We couldn't send your verification code. Please try again shortly."];
        }

        $_SESSION['reg_email_otp'] = [
            'email'     => $email,
            'code_hash' => hash('sha256', $code),
            'expires'   => time() + self::REG_OTP_EXPIRY_SECONDS,
            'attempts'  => 0,
            'last_sent' => time(),
        ];

        if (!empty($_SESSION['verified_registration_email']) && strtolower($_SESSION['verified_registration_email']) !== strtolower($email)) {
            unset($_SESSION['verified_registration_email']);
        }

        return ['success' => true, 'message' => "We sent a 6-digit code to {$email}.", 'cooldown' => self::REG_OTP_COOLDOWN_SECONDS];
    }

    public function verifyRegistrationEmailOtp($email, $code) {
        $otp = $_SESSION['reg_email_otp'] ?? null;
        if (!$otp) {
            return ['success' => false, 'message' => 'Please request a verification code first.'];
        }

        if (strtolower(trim($email)) !== strtolower($otp['email'])) {
            return ['success' => false, 'message' => 'That code was sent to a different email address. Please resend.'];
        }

        if ($otp['attempts'] >= self::REG_OTP_MAX_ATTEMPTS) {
            return ['success' => false, 'message' => 'Too many incorrect attempts. Please request a new code.', 'locked' => true];
        }

        if (time() > $otp['expires']) {
            return ['success' => false, 'message' => 'This code has expired. Please request a new one.', 'expired' => true];
        }

        if (!hash_equals($otp['code_hash'], hash('sha256', trim($code)))) {
            $_SESSION['reg_email_otp']['attempts']++;
            $remaining = self::REG_OTP_MAX_ATTEMPTS - $_SESSION['reg_email_otp']['attempts'];
            return ['success' => false, 'message' => "Incorrect code. {$remaining} attempt(s) remaining.", 'attempts_remaining' => $remaining];
        }

        $_SESSION['verified_registration_email'] = $otp['email'];
        unset($_SESSION['reg_email_otp']);

        return ['success' => true, 'message' => 'Email verified.'];
    }

    // ============================================
    // GOOGLE SIGN-IN / SIGN-UP
    // ============================================
    // $tokenData comes from verifyGoogleIdToken() (includes/google_auth.php) —
    // already verified against Google, so this method trusts it as-is.
    public function loginWithGoogle($tokenData, $intent = 'login') {
        $email    = $tokenData['email'];
        $googleId = $tokenData['google_id'];

        try {
            $user = $this->db->query("SELECT u.*, r.role_name, r.permissions
                                      FROM users u JOIN roles r ON u.role_id = r.role_id
                                      WHERE u.google_id = :gid")
                             ->bind(':gid', $googleId)
                             ->single();

            if (!$user) {
                // Same email already registered locally. Whoever is at the
                // keyboard has only proved they control that Google account —
                // not the existing JC Fitness account. Auto-linking on email
                // match alone would let anyone who ever typed that email into
                // the registration form (without owning it) silently absorb
                // a stranger's later Google sign-in — a classic account
                // pre-hijacking pattern. Require the existing account's
                // password before attaching a new identity to it.
                $existing = $this->db->query("SELECT user_id FROM users WHERE email = :email")
                                     ->bind(':email', $email)
                                     ->single();

                if ($existing) {
                    $_SESSION['pending_google_link'] = [
                        'user_id'   => $existing['user_id'],
                        'google_id' => $googleId,
                        'email'     => $email,
                    ];
                    return ['success' => false, 'link_required' => true, 'email' => $email];
                }
            }

            if (!$user) {
                // Brand-new identity, whichever button triggered this — hand it
                // back so the caller can stash it in session and either drop
                // straight into the registration wizard (register intent) or
                // offer a "no account, want to create one?" prompt first
                // (login intent) — see ajax/google_auth_handler.php.
                return ['success' => false, 'new_signup' => true, 'google_data' => $tokenData];
            }

            if (!$user['is_active']) {
                return ['success' => false, 'message' => $this->getInactiveAccountMessage($user)];
            }

            if ($this->twoFactorNeeded($user)) {
                return $this->beginTwoFactor($user);
            }

            $this->session->setUser($user);
            $redirectUrl = $this->getRoleRedirectUrl($user['role_name']);

            return ['success' => true, 'user' => $user, 'redirect' => $redirectUrl];

        } catch (Exception $e) {
            error_log("loginWithGoogle error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Google sign-in failed. Please try again.'];
        }
    }

    // Second half of the Google-link handshake started in loginWithGoogle():
    // the account's actual password is the proof of ownership that lets us
    // attach $pending['google_id'] to $pending['user_id'].
    public function confirmGoogleLink($pending, $password) {
        $maxAttempts = $this->getMaxLoginAttempts();
        if ($this->isLoginLocked($pending['email'], $maxAttempts)) {
            return ['success' => false, 'message' => 'Too many failed attempts. Please try again in 15 minutes.'];
        }

        try {
            $user = $this->db->query("SELECT u.*, r.role_name, r.permissions
                                      FROM users u JOIN roles r ON u.role_id = r.role_id
                                      WHERE u.user_id = :uid")
                             ->bind(':uid', $pending['user_id'])
                             ->single();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                $this->recordFailedAttempt($pending['email']);
                return ['success' => false, 'message' => 'Incorrect password.'];
            }

            if (!$user['is_active']) {
                return ['success' => false, 'message' => $this->getInactiveAccountMessage($user)];
            }

            $this->db->query("UPDATE users SET google_id = :gid WHERE user_id = :uid")
                     ->bind(':gid', $pending['google_id'])
                     ->bind(':uid', $user['user_id'])
                     ->execute();
            $user['google_id'] = $pending['google_id'];

            unset($_SESSION['pending_google_link']);
            $this->resetLoginAttempts($pending['email']);

            if ($this->twoFactorNeeded($user)) {
                return $this->beginTwoFactor($user);
            }

            $this->session->setUser($user);
            $redirectUrl = $this->getRoleRedirectUrl($user['role_name']);

            return ['success' => true, 'user' => $user, 'redirect' => $redirectUrl];

        } catch (Exception $e) {
            error_log("confirmGoogleLink error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Something went wrong. Please try again.'];
        }
    }

    /**
     * Get max login attempts from settings
     */
    private function getMaxLoginAttempts() {
        try {
            $result = $this->db->query("SELECT setting_value FROM settings WHERE setting_key = 'max_login_attempts'")->single();
            if ($result && $result['setting_value']) {
                return (int)$result['setting_value'];
            }
        } catch (Exception $e) {
            error_log("Failed to load max_login_attempts setting: " . $e->getMessage());
        }
        return 5; // Default
    }
    
    // Get redirect URL based on role
    public function getRoleRedirectUrl($role) {
        $dashboards = [
            'project_manager'  => '/project_manager/dashboard.php',
            'brand_ambassador' => '/brand_ambassador/dashboard.php',
            'trainer'          => '/trainer/dashboard.php',
            'member'           => '/member/dashboard.php'
        ];
        
        return $dashboards[$role] ?? '/index.php';
    }
    
    // ============================================
    // ACCESS CONTROL METHODS
    // ============================================
    
    public function checkAccess() {
        $currentPath = $_SERVER['REQUEST_URI'];
        if (BASE_PATH !== '') $currentPath = str_replace(BASE_PATH, '', $currentPath);
        $currentPath = parse_url($currentPath, PHP_URL_PATH);
        
        foreach ($this->allowedPaths['public'] as $path) {
            if (strpos($currentPath, $path) === 0) {
                return true;
            }
        }
        
        if (!$this->session->isLoggedIn()) {
            $this->session->setFlash('Please login to access this page', 'warning');
            header('Location: ' . APP_URL . '/login.php');
            exit();
        }
        
        $userRole = $this->session->getUserRole();
        
        $hasAccess = false;
        if ($userRole && isset($this->allowedPaths[$userRole])) {
            foreach ($this->allowedPaths[$userRole] as $path) {
                if (strpos($currentPath, $path) === 0) {
                    $hasAccess = true;
                    break;
                }
            }
        }
        
        if (!$hasAccess) {
            $this->session->setFlash('You do not have permission to access this page. Please contact your supervisor.', 'danger');
            $redirectUrl = $this->getRoleRedirectUrl($userRole);
            header('Location: ' . APP_URL . $redirectUrl);
            exit();
        }
        
        return true;
    }
    
    public function requireRole($allowedRoles) {
        if (!$this->session->isLoggedIn()) {
            $this->session->setFlash('Please login to continue', 'warning');
            header('Location: ' . APP_URL . '/login.php');
            exit();
        }

        $this->enforceAccountActive();

        $userRole = $this->session->getUserRole();

        if (!in_array($userRole, $allowedRoles)) {
            $this->session->setFlash('Access denied. You need ' . implode(' or ', $allowedRoles) . ' privileges to access this page.', 'danger');
            $redirectUrl = $this->getRoleRedirectUrl($userRole);
            header('Location: ' . APP_URL . $redirectUrl);
            exit();
        }
    }

    public function requireLogin() {
        if (!$this->session->isLoggedIn()) {
            $this->session->setFlash('Please login to continue', 'warning');
            header('Location: ' . APP_URL . '/login.php');
            exit();
        }

        $this->enforceAccountActive();
    }

    // ============================================
    // LIVE ACCOUNT-STATUS CHECK
    // ============================================
    // is_active is only checked at login time by default, so an account
    // deactivated (e.g. member terminated — see brand_ambassador/members.php)
    // mid-session keeps full access until the session cookie naturally
    // expires (up to SESSION_TIMEOUT). Re-check on every protected request
    // so deactivation takes effect immediately.
    private function enforceAccountActive() {
        $userId = $this->session->getUserId();
        if (!$userId) return;

        try {
            // SELECT * rather than naming password_changed_at: a DB copy that
            // hasn't run migrations/2026_10_password_security.sql yet must
            // still get the is_active check below.
            $user = $this->db->query("SELECT * FROM users WHERE user_id = :uid")
                             ->bind(':uid', $userId)
                             ->single();
        } catch (Exception $e) {
            error_log("enforceAccountActive error: " . $e->getMessage());
            return; // fail open on DB errors — don't lock everyone out over a transient issue
        }

        if (!$user || !$user['is_active']) {
            $this->session->destroy();
            // login.php doesn't read session flash messages — it only checks
            // specific $_GET['message'] codes (see the 'logged_out' handling
            // in logout.php), so pass the reason the same way.
            header('Location: ' . APP_URL . '/login.php?message=deactivated');
            exit();
        }

        // A Project Manager changed this staff account's access (project_manager/staff.php):
        // the session still carries the old role, or for a Branch Manager the old branch.
        // Signing in again puts them in the right portal and branch.
        if ((isset($_SESSION['role_id']) && (int)$user['role_id'] !== (int)$_SESSION['role_id'])
            || ((int)$user['role_id'] === 2 && (int)($user['branch_id'] ?? 0) !== (int)($_SESSION['branch_id'] ?? 0))) {
            $this->session->destroy();
            header('Location: ' . APP_URL . '/login.php?message=access_changed');
            exit();
        }

        // A password change (includes/password_policy.php jcSetPassword())
        // ends every session that signed in before it. Sessions from before
        // auth_since existed fall back to their login time.
        $changedAt = !empty($user['password_changed_at']) ? strtotime($user['password_changed_at']) : 0;
        if ($changedAt && $changedAt > ($_SESSION['auth_since'] ?? $_SESSION['login_time'] ?? 0)) {
            $this->session->destroy();
            header('Location: ' . APP_URL . '/login.php?message=password_changed');
            exit();
        }

        // A member brought in by a data import finishes their first-login steps
        // (temporary password, health declaration, agreement) before anything else.
        if ((int)($user['role_id'] ?? 0) === 4) {
            require_once __DIR__ . '/migrated_member.php';
            jcMigratedMemberGate($user);
        }
    }

    // ============================================
    // REGISTER METHOD (UPDATED WITH PAYMENT)
    // ============================================
    public function register($data) {
        // Never log $data — it holds the plaintext password and personal details.
        try {
            $this->db->beginTransaction();
            
            // Required fields — Google sign-ups skip 'password' (identity already
            // verified via Google; see loginWithGoogle()/includes/google_auth.php)
            $required_fields = ['email', 'first_name', 'last_name', 'contact_number'];
            if (empty($data['google_id'])) {
                $required_fields[] = 'password';
            }
            $missing_fields = [];
            
            foreach ($required_fields as $field) {
                if (!isset($data[$field]) || empty($data[$field])) {
                    $missing_fields[] = $field;
                }
            }
            
            if (!empty($missing_fields)) {
                $this->db->rollback();
                $error_msg = 'Missing required fields: ' . implode(', ', $missing_fields);
                error_log("Missing fields: " . $error_msg);
                return ['success' => false, 'message' => $error_msg];
            }

            if ($this->isEmailExists($data['email'])) {
                $this->db->rollback();
                return ['success' => false, 'message' => 'Email already registered', 'step' => 1];
            }

            // Everything else the form submits: profile fields + enums, date of
            // birth + age rules, guardian (14–17), PARQ, every T&C box, Risk &
            // Release, privacy, typed signature, active branch/plan
            // (includes/registration_rules.php). 'step' tells the form which
            // wizard step to reopen.
            require_once __DIR__ . '/registration_rules.php';
            $check = jcValidateRegistration($data);
            if (!$check['ok']) {
                $this->db->rollback();
                return ['success' => false, 'message' => $check['message'], 'step' => $check['step']];
            }
            $clean = $check['clean'];

            // Both validated above as an active branch / an offered active plan
            $branch_id = (int)$data['branch_id'];
            $plan_id   = (int)$data['plan_id'];
            
            // Google sign-ups get an unusable random password — the column is
            // NOT NULL, but nobody should ever log in to this account with a
            // guessed/blank password; auth_provider/google_id are the real gate.
            $isGoogleSignup = !empty($data['google_id']);

            // Defense in depth: never trust a client-passed "verified" flag —
            // re-derive it from session state, mirroring how google_id/email
            // are only ever trusted from the session for Google sign-ups.
            $manualEmailVerified = !$isGoogleSignup
                && !empty($_SESSION['verified_registration_email'])
                && strtolower(trim($_SESSION['verified_registration_email'])) === strtolower(trim($data['email']));

            if (!$isGoogleSignup && !$manualEmailVerified) {
                $this->db->rollback();
                return ['success' => false, 'message' => 'Please verify your email address before completing registration.'];
            }

            $hashedPassword = $isGoogleSignup
                ? password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT)
                : password_hash($data['password'], PASSWORD_DEFAULT);
            $username = $this->generateUsername($data['first_name'], $data['last_name']);

            // The Terms & Conditions version the member just ticked (checked
            // against the live version in jcValidateRegistration), so this
            // acceptance always resolves to the exact wording shown at signup.
            $termsVersion = $clean['terms_version'];

            // role_id 4 = member
            $this->db->query("INSERT INTO users (
                username, email, password_hash, google_id, auth_provider, first_name, last_name,
                contact_number, role_id, branch_id, is_active, email_verified, terms_accepted_at, terms_version_id
            ) VALUES (
                :username, :email, :password, :google_id, :auth_provider, :first_name, :last_name,
                :contact_number, 4, :branch_id, 0, :email_verified, NOW(), :terms_version_id
            )")
            ->bind(':username', $username)
            ->bind(':email', $data['email'])
            ->bind(':password', $hashedPassword)
            ->bind(':google_id', $data['google_id'] ?? null)
            ->bind(':auth_provider', $isGoogleSignup ? 'google' : 'local')
            ->bind(':first_name', $data['first_name'])
            ->bind(':last_name', $data['last_name'])
            ->bind(':contact_number', $data['contact_number'])
            ->bind(':branch_id', $branch_id)
            ->bind(':email_verified', ($isGoogleSignup || $manualEmailVerified) ? 1 : 0)
            ->bind(':terms_version_id', $termsVersion['version_id'] ?? null)
            ->execute();
            
            $userId = $this->db->lastInsertId();
            
            // Insert member with TEMPORARY member_code 'TEMP' first
            $this->db->query("INSERT INTO members (
                user_id, member_code, emergency_contact_name, emergency_contact_number, emergency_contact_relationship,
                address, birthdate, gender,
                health_conditions, fitness_goals, experience_level, preferred_workout_time,
                referral_source, referral_source_other, membership_plan_id, registered_from,
                height, weight, fitness_level, fitness_goal, workout_days, workout_time
            ) VALUES (
                :user_id, 'TEMP', :emergency_contact, :emergency_phone, :emergency_rel,
                :address, :birthdate, :gender,
                :health_conditions, :fitness_goals, :experience_level, :preferred_time,
                :referral_source, :referral_other, :plan_id, 'online',
                :height, :weight, :fitness_level, :fitness_goal, :workout_days, :workout_time
            )")
            ->bind(':user_id', $userId)
            ->bind(':emergency_contact', $data['emergency_contact'] ?? null)
            ->bind(':emergency_phone', $data['emergency_phone'] ?? null)
            // new contract fields are stored as typed (validated, escaped on output)
            ->bind(':emergency_rel', $clean['emergency_contact_relationship'])
            ->bind(':address', $clean['address'])
            ->bind(':birthdate', $clean['birthdate'])
            ->bind(':gender', $clean['gender'])   // optional — NULL when not given
            ->bind(':health_conditions', $data['health_conditions'] ?? null)
            ->bind(':fitness_goals', $clean['fitness_goals'])   // the member's own goal when they chose "Others", else NULL
            ->bind(':experience_level', $data['experience_level'] ?? 'Beginner')
            ->bind(':preferred_time', $data['preferred_time'] ?? null)
            // "How did you find us?" — a listed answer (+ optional "Other" words), validated above
            ->bind(':referral_source', $clean['referral_source'])
            ->bind(':referral_other', $clean['referral_source_other'])
            ->bind(':plan_id', $plan_id)
            ->bind(':height', $data['height'] ?? null)
            ->bind(':weight', $data['weight'] ?? null)
            ->bind(':fitness_level', $data['fitness_level'] ?? 'beginner')
            ->bind(':fitness_goal', $clean['fitness_goal'])     // validated; "Others" is saved as general_fitness
            ->bind(':workout_days', $data['workout_days'] ?? 3)
            ->bind(':workout_time', $data['workout_time'] ?? 60)
            ->execute();
            
            $memberId = $this->db->lastInsertId();
            
            // Update member_code using the actual member_id
            $memberCode = "MEM-" . date('Y') . "-" . str_pad($memberId, 4, '0', STR_PAD_LEFT);
            
            $this->db->query("UPDATE members SET member_code = :member_code WHERE member_id = :member_id")
                     ->bind(':member_code', $memberCode)
                     ->bind(':member_id', $memberId)
                     ->execute();

            // ── Signed contract parts (same transaction) ──
            // One typed signature (validated to match the member's name) signs
            // the PARQ declaration, the T&C and the Risk & Release.
            $signedAt = date('Y-m-d H:i:s');
            $ip       = $data['ip_address'] ?? null;

            if (!empty($clean['guardian'])) {   // 14–17 only
                $this->db->query("INSERT INTO member_guardians (member_id, guardian_name, guardian_phone, signed_name, signed_at)
                                  VALUES (:mid, :name, :phone, :signed, :at)")
                   ->bind(':mid', $memberId)
                   ->bind(':name', $clean['guardian']['name'])
                   ->bind(':phone', $clean['guardian']['phone'])
                   ->bind(':signed', $clean['guardian']['signed_name'])
                   ->bind(':at', $signedAt)
                   ->execute();
            }

            $p = $clean['parq'];
            $this->db->query("INSERT INTO member_health_declarations
                                (member_id, q1, q2, q3, q4, q5, q6, q7, any_yes, signed_name, signed_at, ip_address, form_version)
                              VALUES (:mid, :q1, :q2, :q3, :q4, :q5, :q6, :q7, :any, :signed, :at, :ip, :ver)")
               ->bind(':mid', $memberId)
               ->bind(':q1', $p[1])->bind(':q2', $p[2])->bind(':q3', $p[3])->bind(':q4', $p[4])
               ->bind(':q5', $p[5])->bind(':q6', $p[6])->bind(':q7', $p[7])
               ->bind(':any', $clean['any_yes'])
               ->bind(':signed', $clean['member_signature'])
               ->bind(':at', $signedAt)
               ->bind(':ip', $ip)
               ->bind(':ver', JC_PARQ_FORM_VERSION)
               ->execute();

            $this->db->query("INSERT INTO member_terms_acceptances (member_id, terms_version_id, signed_name, signed_at, ip_address)
                              VALUES (:mid, :tv, :signed, :at, :ip)")
               ->bind(':mid', $memberId)
               ->bind(':tv', $termsVersion['version_id'])
               ->bind(':signed', $clean['member_signature'])
               ->bind(':at', $signedAt)
               ->bind(':ip', $ip)
               ->execute();

            // ============================================
            // CREATE PAYMENT RECORD IF PAYMENT DATA EXISTS
            // ============================================
            $paymentMethod = $data['payment_method'] ?? null;
            
            // Always GCash / Bank Transfer here (jcValidateRegistration) — every sign-up gets its Pending payment.
            if ($paymentMethod) {
                // Get plan price (+ one-time sign-up fees, when switched on in membership_fees)
                $planPrice = $this->getPlanPrice($plan_id);
                $fees      = jcSignupFees();
                $feeTotal  = jcSignupFeesTotal();
                $payNote   = 'Payment submitted during registration. Awaiting verification.';
                if ($feeTotal > 0) {
                    $payNote .= ' Includes plan ₱' . number_format((float)$planPrice, 2) . ' + '
                              . implode(' + ', array_map(fn($f) => $f['name'] . ' ₱' . number_format($f['amount'], 2), $fees)) . '.';
                }

                // Generate receipt number
                // Random 8 hex chars: the old rand(1, 9999) collided with existing receipts
                // (payments.receipt_number is UNIQUE), which failed the whole sign-up.
                $receiptNumber = 'RCT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));

                // Insert payment record with Pending status (waiting for verification).
                // fee_amount / list_price (the plan price it was sold at) are written once the
                // price-list setup added them (includes/pricing_schema.php), so sign-up keeps
                // working on a database that hasn't got them yet.
                $withCols = jcPricingReady();
                $payQuery = $this->db->query("INSERT INTO payments (
                    member_id, receipt_number, amount, " . ($withCols ? 'fee_amount, list_price, ' : '') . "payment_date, payment_method,
                    payment_status, proof_of_payment, reference_number, plan_id, notes
                ) VALUES (
                    :member_id, :receipt_number, :amount, " . ($withCols ? ':fee_amount, :list_price, ' : '') . "CURDATE(), :payment_method,
                    'Pending', :proof_of_payment, :reference_number, :plan_id, :notes
                )")
                ->bind(':member_id', $memberId)
                ->bind(':receipt_number', $receiptNumber)
                ->bind(':amount', round((float)$planPrice + $feeTotal, 2));
                if ($withCols) $payQuery = $payQuery->bind(':fee_amount', $feeTotal)->bind(':list_price', (float)$planPrice);
                $payQuery
                ->bind(':payment_method', $paymentMethod)
                ->bind(':proof_of_payment', $data['proof_of_payment'] ?? null)
                ->bind(':reference_number', $data['reference_number'] ?? null)
                ->bind(':plan_id', $plan_id)
                ->bind(':notes', $payNote)
                ->execute();
                
                $paymentId = $this->db->lastInsertId();
                error_log("Payment record created: Payment ID {$paymentId}, Amount: ₱" . number_format((float)$planPrice + $feeTotal, 2)
                          . ($feeTotal > 0 ? " (incl. ₱" . number_format($feeTotal, 2) . " sign-up fees)" : ''));
            }
            
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollback();
            // file:line only — a full trace can include (truncated) argument values
            error_log("!!! REGISTRATION ERROR: " . $e->getMessage() . " at " . $e->getFile() . ':' . $e->getLine());
            return ['success' => false, 'message' => 'Registration failed: ' . $e->getMessage()];
        }

        // Only after the commit: notifications and emails can't be undone, so they
        // must never go out for a registration that rolled back. Both helpers
        // catch and log their own failures, so they can't fail the registration.
        error_log("Registration successful! Member ID: {$memberId}, Member Code: {$memberCode}");
        $this->sendWelcomeNotification((int)$memberId, $data['first_name'], $branch_id);
        $this->sendRegistrationEmail((int)$memberId, $data['email'], $data['first_name'], $username, $data['payment_method'] ?? null);

        return ['success' => true, 'message' => 'Registration successful! Your account is pending approval.'];
    }
    
    /**
     * Get plan price by plan ID
     */
    private function getPlanPrice($planId) {
        try {
            $result = $this->db->query("SELECT price FROM membership_plans WHERE plan_id = :plan_id")
                              ->bind(':plan_id', $planId)
                              ->single();
            return $result ? $result['price'] : 0;
        } catch (Exception $e) {
            error_log("getPlanPrice error: " . $e->getMessage());
            return 0;
        }
    }
    
    // ============================================
    // HELPER METHODS
    // ============================================
    
    public function isEmailExists($email) {
        try {
            $result = $this->db->query("SELECT user_id FROM users WHERE email = :email")
                              ->bind(':email', $email)
                              ->single();
            return !empty($result);
        } catch (Exception $e) {
            error_log("isEmailExists error: " . $e->getMessage());
            return false;
        }
    }
    
    // Also used by BA Add Member (brand_ambassador/members.php) — one username rule for every member
    public function generateUsername($first, $last) {
        $base = strtolower(preg_replace('/[^a-z0-9]/i', '', $first . '.' . $last));
        $username = $base;
        $counter = 1;
        
        try {
            while ($this->db->query("SELECT user_id FROM users WHERE username = :username")
                           ->bind(':username', $username)
                           ->single()) {
                $username = $base . $counter;
                $counter++;
            }
        } catch (Exception $e) {
            $username = $base . time();
        }
        
        return $username;
    }
    
    // ============================================
    // LOGIN ATTEMPT TRACKING
    // ============================================
    
    private function isLoginLocked($email, $maxAttempts = 5) {
        try {
            $this->ensureLoginAttemptsTable();
            $result = $this->db->query("SELECT COUNT(*) as attempts FROM login_attempts
                                        WHERE email = :email AND attempt_time > DATE_SUB(NOW(), INTERVAL 15 MINUTE)")
                              ->bind(':email', $email)
                              ->single();
            return ($result['attempts'] ?? 0) >= $maxAttempts;
        } catch (Exception $e) {
            return false;
        }
    }

    // Same 15-minute window as isLoginLocked(), but keyed by source IP
    // instead of the targeted email — catches password-spraying across many
    // different accounts from one IP, which per-email counting alone misses.
    private function isIpLoginLocked($ip, $maxAttempts = 5) {
        if (empty($ip)) return false;
        try {
            $this->ensureLoginAttemptsTable();
            $result = $this->db->query("SELECT COUNT(*) as attempts FROM login_attempts
                                        WHERE ip_address = :ip AND attempt_time > DATE_SUB(NOW(), INTERVAL 15 MINUTE)")
                              ->bind(':ip', $ip)
                              ->single();
            return ($result['attempts'] ?? 0) >= $maxAttempts;
        } catch (Exception $e) {
            return false;
        }
    }

    private function ensureLoginAttemptsTable() {
        // Look before touching the schema, once per request: the DDL below
        // logged a "Duplicate key name" error on every sign-in check, and
        // DDL silently commits any open transaction.
        static $checked = false;
        if ($checked) return;
        $checked = true;
        try {
            $ready = $this->db->query("SELECT COUNT(*) AS n FROM information_schema.STATISTICS
                                       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'login_attempts'
                                         AND INDEX_NAME = 'idx_ip_time'")
                              ->single();
            if (($ready['n'] ?? 0) > 0) return; // table and index both exist
        } catch (Exception $e) {
            // Can't tell — fall through to the idempotent create below
        }

        try {
            $this->db->query("CREATE TABLE IF NOT EXISTS login_attempts (
                attempt_id INT PRIMARY KEY AUTO_INCREMENT,
                email VARCHAR(100) NOT NULL,
                ip_address VARCHAR(45),
                attempt_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_email_time (email, attempt_time),
                INDEX idx_ip_time (ip_address, attempt_time)
            )")->execute();
        } catch (Exception $e) {
            error_log("Error creating login_attempts table: " . $e->getMessage());
        }

        // Installs that already had this table from before the IP-lockout
        // feature won't have idx_ip_time from the CREATE above — add it
        // once here. Safe to call every time: fails silently (caught) once
        // the index already exists.
        try {
            $this->db->query("ALTER TABLE login_attempts ADD INDEX idx_ip_time (ip_address, attempt_time)")->execute();
        } catch (Exception $e) {
            // Index already exists — nothing to do.
        }
    }
    
    private function recordFailedAttempt($email) {
        try {
            $this->ensureLoginAttemptsTable();
            $this->db->query("INSERT INTO login_attempts (email, ip_address) VALUES (:email, :ip)")
                     ->bind(':email', $email)
                     ->bind(':ip', $_SERVER['REMOTE_ADDR'] ?? '')
                     ->execute();
        } catch (Exception $e) {
            error_log("recordFailedAttempt error: " . $e->getMessage());
        }
    }
    
    private function resetLoginAttempts($email) {
        try {
            $this->db->query("DELETE FROM login_attempts WHERE email = :email")
                     ->bind(':email', $email)
                     ->execute();
        } catch (Exception $e) {
            error_log("resetLoginAttempts error: " . $e->getMessage());
        }
    }
    
    // ============================================
    // NOTIFICATION METHODS
    // ============================================
    

    // After a committed sign-up: build the member's 'registration' contract PDF
    // (storage/member_docs/{id}/registration.pdf) and email the account details
    // (never the password) with it attached. Either step failing is logged with
    // the member id only and never affects the registration.
    private function sendRegistrationEmail(int $memberId, $email, $firstName, $username, $paymentMethod) {
        try {
            require_once __DIR__ . '/registration_pdf.php';
            $pdf = jcGenerateMemberPdf($memberId, 'registration', $paymentMethod ? ['payment_method' => $paymentMethod] : []);
            $first = html_entity_decode((string)$firstName, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $body = renderRegistrationReceivedEmail($first, $email, $username, APP_URL . '/login.php', (bool)$pdf);
            if (!$pdf) error_log("Registration email going out WITHOUT the contract PDF: member_id={$memberId} (see jcGenerateMemberPdf above)");
            $sent = queueEmail($email, 'Welcome to JC Fitness — Registration Received (Pending Approval)', $body, null,
                               $pdf ? [['path' => $pdf, 'name' => 'JC-Fitness-Membership-Agreement.pdf']] : []);
            if (!$sent) error_log("Registration email not queued: member_id={$memberId}");
        } catch (Throwable $e) {
            error_log("Registration email/PDF failed: member_id={$memberId} (" . get_class($e) . ')');
        }
    }

    // Tells every active Brand Ambassador of the branch (role 2) — the bell opens Approve Members,
    // where the application and its payment are checked together.
    private function sendWelcomeNotification($memberId, $firstName, $branchId) {
        try {
            $bas = $this->db->query("SELECT user_id FROM users WHERE branch_id = :branch_id AND role_id = 2 AND is_active = 1")
                            ->bind(':branch_id', $branchId)
                            ->resultSet();
            foreach ($bas as $ba) {
                $this->db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id)
                                  VALUES (:user_id, 'In-App', 'New Member Registration',
                                  :message, 'member_registration', :member_id)")
                         ->bind(':user_id', $ba['user_id'])
                         ->bind(':message', "New member {$firstName} signed up online. Check their payment and approve them on Approve Members.")
                         ->bind(':member_id', $memberId)
                         ->execute();
            }
        } catch (Exception $e) {
            error_log("sendWelcomeNotification error: " . $e->getMessage());
        }
    }
    
    public function hasPermission($permission) {
        $role = $this->session->getUserRole();
        
        if ($role === 'project_manager') {
            return true;
        }
        
        $permissions = [
            'brand_ambassador' => [
                'view_members', 'manage_members', 'approve_members',
                'view_payments', 'verify_payments', 'manage_trainers', 'view_reports'
            ],
            'trainer' => [
                'view_members', 'manage_sessions', 'track_progress', 'send_communications'
            ],
            'member' => [
                'view_own_profile', 'view_own_workout', 'book_sessions',
                'view_own_payments', 'view_own_attendance'
            ]
        ];
        
        return in_array($permission, $permissions[$role] ?? []);
    }
    
    public function hasHigherRoleThan($role) {
        $currentRole = $this->session->getUserRole();
        return ($this->roleHierarchy[$currentRole] ?? 0) > ($this->roleHierarchy[$role] ?? 0);
    }
}

// Create global auth instance
$auth = Auth::getInstance();
?>