<?php
// ============================================================
// JC Fitness — first login of a member brought in by a data import
//
// An imported member (members.is_migrated = 1) has an account but no
// registration documents. Until they finish member/complete_registration.php
// (members.migration_completed_at), every member page sends them there:
//   1. change the temporary password (users.must_change_password)
//   2. fill in contract details still missing (address, birthdate, emergency contact)
//   3. answer the health declaration (PARQ) if none came with the import
//   4. accept the Terms & Conditions, Risk & Release and privacy consent with a
//      typed signature — which generates their registration form and membership
//      agreement PDFs through the normal flow (includes/registration_pdf.php)
// Auth::enforceAccountActive() calls jcMigratedMemberGate() on every member request.
// ============================================================

/** What a member still has to do: ['password' => bool, 'registration' => bool]. */
function jcMemberSetupPending(array $user): array {
    $out = ['password' => !empty($user['must_change_password']), 'registration' => false];
    try {
        $m = Database::getInstance()->query("SELECT is_migrated, migration_completed_at FROM members WHERE user_id = :u")
                                    ->bind(':u', (int)$user['user_id'])->single();
        $out['registration'] = $m && (int)$m['is_migrated'] === 1 && empty($m['migration_completed_at']);
    } catch (Exception $e) {
        // the data-import migration hasn't run on this DB: nobody is migrated
    }
    return $out;
}

/**
 * Sends a member with first-login steps left to member/complete_registration.php
 * (JSON callers get 403 + redirect). $user = the users row.
 */
function jcMigratedMemberGate(array $user): void {
    if ((int)($user['role_id'] ?? 0) !== 4) return;
    $p = jcMemberSetupPending($user);
    if (!$p['password'] && !$p['registration']) return;
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (preg_match('#/member/complete_registration\.php$#', $script)) return;
    $url = APP_URL . '/member/complete_registration.php';
    $json = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false
         || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
         || ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    if ($json) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'setup_required' => true, 'redirect' => $url,
                          'message' => 'Please finish setting up your account first.']);
        exit;
    }
    header('Location: ' . $url);
    exit;
}
