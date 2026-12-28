<?php
// ============================================================
// Staff accounts: who can sign in to the two staff portals.
//   Project Manager (role 1): the PM portal, every branch
//   Branch Manager  (role 2): one branch's portal (brand_ambassador/)
//
// Several people can hold the same access. Each person gets their own
// account (own email + password), so sign-ins, the audit trail and
// switching one person off stay separate. Only a Project Manager adds
// staff: project_manager/staff.php for anyone, project_manager/branches.php
// for a new branch's first manager. Trainers are added on
// project_manager/trainers.php (includes/trainer_add.php).
//
// Everything lives in existing users columns, so there is no migration.
// A role or branch change ends that person's open sessions
// (Auth::enforceAccountActive), so they sign in again into the right portal.
// ============================================================

/** Access a PM can give: key => role_id, label and what it opens. */
const JC_STAFF_ACCESS = [
    'pm'     => ['role' => 1, 'label' => 'Project Manager', 'scope' => 'Every branch · the full PM portal'],
    'branch' => ['role' => 2, 'label' => 'Branch Manager',  'scope' => 'One branch · that branch’s portal'],
];

/** First / last name: letters, spaces, . ' - (up to 50). Same rule as trainers' names. */
const JC_STAFF_NAME_RE = "/^\\p{L}[\\p{L}\\p{M} .'\\-]{0,49}$/u";

/** 'pm' | 'branch' for a role_id, '' for anyone else. */
function jcStaffAccessKey(int $roleId): string {
    foreach (JC_STAFF_ACCESS as $k => $a) if ($a['role'] === $roleId) return $k;
    return '';
}

/**
 * Mobile number: '' → '', a PH mobile in any common form (spaces, +63) → 09XXXXXXXXX,
 * anything else → null. Same 11-digit rule as every phone in the app (JC_PHONE_REGEX).
 */
function jcStaffMobile(string $s): ?string {
    $d = preg_replace('/\D/', '', $s);
    if ($d === '') return '';
    if (strlen($d) === 12 && strpos($d, '639') === 0) $d = '0' . substr($d, 2);
    if (strlen($d) === 10 && $d[0] === '9') $d = '0' . $d;
    return preg_match('/^09\d{9}$/', $d) ? $d : null;
}

/**
 * A new staff account with no usable password: the person sets their own through
 * the emailed setup link (jcStaffSendSetup). $p = first, last, email, mobile ('' = none).
 * Returns the new user_id.
 */
function jcStaffCreate(Database $db, int $roleId, ?int $branchId, array $p, $createdBy): int {
    $base = substr(preg_replace('/[^a-z0-9._]/', '', (string)strstr($p['email'], '@', true)) ?: 'staff', 0, 40);
    $username = $base;
    for ($n = 2; $db->query("SELECT user_id FROM users WHERE username = :u")->bind(':u', $username)->single(); $n++) $username = $base . $n;
    $db->query("INSERT INTO users (username, email, password_hash, first_name, last_name,
                contact_number, role_id, branch_id, is_active, email_verified, created_by, created_at)
                VALUES (:username, :email, :password, :first, :last, :contact, :role, :branch, 1, 1, :by, NOW())")
       ->bind(':username', $username)->bind(':email', $p['email'])
       ->bind(':password', password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT))
       ->bind(':first', sanitize($p['first']))->bind(':last', sanitize($p['last']))
       ->bind(':contact', $p['mobile'] !== '' ? $p['mobile'] : null)
       ->bind(':role', $roleId)->bind(':branch', $branchId)->bind(':by', $createdBy)->execute();
    return (int)$db->lastInsertId();
}

/**
 * Emails the link to set a password (new account or a resend; valid 72 hours) and logs it
 * in notifications without the link, because the link is a live password token.
 * Returns ['sent' => bool, 'url' => setup link when it could not be emailed (email is off
 * in Settings) so the PM can pass it on, else null]. The account itself is fine either way.
 */
function jcStaffSendSetup(Database $db, int $userId, string $email, string $first, int $roleId, string $branchName = ''): array {
    $url = null;
    try {
        $url = APP_URL . '/reset_password.php?token=' . issueAccountSetupToken($db, $userId);
        $p = 'margin:0 0 16px;color:#444444;font-size:14.5px;line-height:1.6;';
        if ($roleId === 1) {
            $label   = 'Project Manager';
            $subject = 'Set up your JC Fitness Project Manager account';
            $extra   = '<p style="' . $p . '">You\'ll have Project Manager access to <strong>every branch</strong>.</p>';
            $ref     = 'staff_account';
            $logMsg  = "Your Project Manager account is ready. A link to set your password was emailed to {$email}.";
        } else {
            $label   = 'Branch Manager';
            $subject = 'Set up your JC Fitness branch manager account';
            $extra   = '<p style="' . $p . '">You\'ll manage the <strong>' . htmlspecialchars($branchName, ENT_QUOTES, 'UTF-8') . '</strong> branch.</p>';
            $ref     = 'branch_creation';
            $logMsg  = "Your branch manager account for {$branchName} is ready. A link to set your password was emailed to {$email}.";
        }
        if (!queueEmail($email, $subject, renderAccountSetupEmail($first, $label, $email, $url, $extra))) {
            return ['sent' => false, 'url' => $url];
        }
        $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                    SELECT :uid, 'Email', :subj, :msg, :ref, branch_id, 'Sent', NOW() FROM users WHERE user_id = :uid2")
           ->bind(':uid', $userId)->bind(':uid2', $userId)
           ->bind(':subj', "Welcome to JC Fitness - {$label} Account")->bind(':msg', $logMsg)->bind(':ref', $ref)
           ->execute();
        return ['sent' => true, 'url' => null];
    } catch (Exception $e) {
        error_log("jcStaffSendSetup failed (user_id={$userId}): " . $e->getMessage());
        return ['sent' => false, 'url' => $url];
    }
}

/**
 * In-app note to every other active Project Manager when PM access is given, changed or
 * taken away, so a new PM account never appears unnoticed. Never breaks the save.
 */
function jcStaffNotifyPms(Database $db, int $exceptUserId, string $subject, string $message, int $refUserId): void {
    try {
        $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                    SELECT user_id, 'In-App', :subj, :msg, 'staff_account', :ref, 'Pending', NOW()
                    FROM users WHERE role_id = 1 AND is_active = 1 AND user_id != :me")
           ->bind(':subj', $subject)->bind(':msg', $message)->bind(':ref', $refUserId)->bind(':me', $exceptUserId)
           ->execute();
    } catch (Exception $e) {
        error_log('jcStaffNotifyPms: ' . $e->getMessage());
    }
}
