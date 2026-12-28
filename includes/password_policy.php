<?php
// ============================================
// PASSWORD POLICY — one rule set for every place a password is chosen
// ============================================
// Sign-up (login.php), forgot-password / account setup (reset_password.php)
// and the member change-password flow (member/profile.php) all validate
// through jcPasswordError(), so no path accepts a weaker password than the
// others. jcPasswordClientRules() hands the same rules to each page's live
// checklist (includes/password_rules_ui.php). Those five visible rules are the
// whole policy — what else goes in the password is the member's choice (no
// hidden common-word or name/email blocks, user's rule 2026-10-16). The only
// server-side extras are technical (72-byte bcrypt limit, no control
// characters) and, when changing a password, that it differs from the current one.

const JC_PW_MIN_LENGTH = 8;
const JC_PW_MAX_BYTES  = 72;   // bcrypt (PASSWORD_DEFAULT) silently ignores everything past 72 bytes

// key => [checklist label, error message, pattern]. Patterns are written to
// mean the same in PCRE and JS RegExp — the client compiles them as-is.
function jcPasswordRules(): array {
    return [
        'length' => ['At least ' . JC_PW_MIN_LENGTH . ' characters', 'Password must be at least ' . JC_PW_MIN_LENGTH . ' characters.', null],
        'upper'  => ['An uppercase letter',  'Password must include an uppercase letter.', '[A-Z]'],
        'lower'  => ['A lowercase letter',   'Password must include a lowercase letter.',  '[a-z]'],
        'number' => ['A number',             'Password must include a number.',            '[0-9]'],
        'symbol' => ['A symbol (! @ # ? …)', 'Password must include a symbol, like ! @ # or ?.', '[^A-Za-z0-9\s]'],
    ];
}

function jcPasswordHint(): string {
    return 'Use ' . JC_PW_MIN_LENGTH . '+ characters with upper- and lowercase letters, a number and a symbol.';
}

// For the page scripts: echo json_encode(jcPasswordClientRules()) into JS.
function jcPasswordClientRules(): array {
    $rules = [];
    foreach (jcPasswordRules() as $key => [$label, $message, $pattern]) {
        $rules[] = ['key' => $key, 'label' => $label, 'message' => $message, 're' => $pattern];
    }
    return ['min' => JC_PW_MIN_LENGTH, 'maxBytes' => JC_PW_MAX_BYTES, 'rules' => $rules];
}

// First problem with $password, or null when it's acceptable: the five rules
// above (what every page's checklist shows) plus the technical limits.
// $ctx (all optional): current_hash — when changing a password, the new one
// must differ from it. (email / first_name / last_name are still accepted from
// callers but no longer restrict anything.)
function jcPasswordError($password, array $ctx = []): ?string {
    if (!is_string($password) || $password === '') return 'Please enter a password.';
    if (strlen($password) > JC_PW_MAX_BYTES) return 'Password is too long — use ' . JC_PW_MAX_BYTES . ' characters or fewer.';
    if (preg_match('/[\x00-\x1F\x7F]/', $password)) return "Password can't contain tabs, line breaks or other control characters.";

    foreach (jcPasswordRules() as [, $message, $pattern]) {
        $ok = $pattern === null
            ? mb_strlen($password, 'UTF-8') >= JC_PW_MIN_LENGTH
            : preg_match('~' . $pattern . '~', $password) === 1;
        if (!$ok) return $message;
    }

    if (!empty($ctx['current_hash']) && password_verify($password, $ctx['current_hash'])) {
        return 'Your new password must be different from your current one.';
    }
    return null;
}

// Saves a new password and makes it the only way in: stamps
// password_changed_at — Auth::enforceAccountActive() signs out every session
// that logged in before it — and voids any unused reset link or login code.
// The caller re-stamps its own session ($_SESSION['auth_since']) if it
// should stay signed in.
function jcSetPassword(Database $db, int $userId, string $password): void {
    jcEnsurePasswordChangedAtColumn($db);
    $db->query("UPDATE users SET password_hash = :hash, password_changed_at = :changed,
                       password_reset_token = NULL, password_reset_expires = NULL,
                       two_factor_code = NULL, two_factor_expires = NULL
                WHERE user_id = :uid")
       ->bind(':hash', password_hash($password, PASSWORD_DEFAULT))
       ->bind(':changed', date('Y-m-d H:i:s'))   // PHP clock, compared against PHP time() on read
       ->bind(':uid', $userId)
       ->execute();
    // A chosen password replaces an imported member's temporary one (migrations/2026_10_data_import.sql)
    static $hasFlag = null;
    if ($hasFlag === null) $hasFlag = (bool)$db->query("SHOW COLUMNS FROM users LIKE 'must_change_password'")->single();
    if ($hasFlag) $db->query("UPDATE users SET must_change_password = 0 WHERE user_id = :uid AND must_change_password = 1")->bind(':uid', $userId)->execute();
}

// "Chrome on Windows" from a user agent, for security notices.
function jcDeviceLabel(string $ua): string {
    $browser = str_contains($ua, 'Edg/') ? 'Microsoft Edge'
             : (str_contains($ua, 'OPR/') ? 'Opera'
             : (str_contains($ua, 'Chrome/') ? 'Chrome'
             : (str_contains($ua, 'Firefox/') ? 'Firefox'
             : (str_contains($ua, 'Safari/') ? 'Safari' : 'Unknown browser'))));
    $os = str_contains($ua, 'Windows') ? 'Windows'
        : (str_contains($ua, 'Android') ? 'Android'
        : (str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') ? 'iOS'
        : (str_contains($ua, 'Mac OS X') ? 'Mac'
        : (str_contains($ua, 'Linux') ? 'Linux' : ''))));
    return $os ? "{$browser} on {$os}" : $browser;
}

// migrations/2026_10_password_security.sql adds the column; this covers a
// DB copy that hasn't run it yet, so changing a password never fails on it.
function jcEnsurePasswordChangedAtColumn(Database $db): void {
    static $checked = false;
    if ($checked) return;
    if (!$db->query("SHOW COLUMNS FROM users LIKE 'password_changed_at'")->single()) {
        $db->query("ALTER TABLE users ADD COLUMN password_changed_at DATETIME NULL DEFAULT NULL AFTER password_hash")->execute();
    }
    $checked = true;
}
