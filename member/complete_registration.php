<?php
// ============================================
// MEMBER — FINISH SETTING UP YOUR ACCOUNT (first login of an imported member)
// Every member page sends a member here until they're done
// (includes/migrated_member.php, called from Auth::enforceAccountActive):
//   1 Password   replace the temporary password from the login slip
//   2 Details    contract fields the import didn't have (address, birthdate,
//                emergency contact; a real email for a no-email sign-in address;
//                a parent/guardian for 14–17)
//   3 Health     the PARQ declaration, if none came with the import
//   4 Agreement  Terms & Conditions + Risk & Release + privacy consent, typed signature
// The same rules and wording as sign-up (includes/registration_rules.php,
// registration_content.php). Signing generates the registration form and the
// membership agreement PDFs (includes/registration_pdf.php) and emails the
// agreement to the address on file (not to one typed here — unverified). Both
// PDFs are downloadable from My Profile › Account Details (member/document.php).
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/password_policy.php';
require_once '../includes/password_rules_ui.php';   // the requirements box under the password fields
require_once '../includes/registration_rules.php';
require_once '../includes/privacy_policy.php';
require_once '../includes/migrated_member.php';
require_once '../includes/address_field.php';   // Region → Province → City address picker (same as sign-up)

$auth = Auth::getInstance();
$session = Session::getInstance();
$auth->requireRole(['member']);   // jcMigratedMemberGate() lets this page through

$db  = Database::getInstance();
$uid = (int)$session->getUserId();
$user = $db->query("SELECT * FROM users WHERE user_id = :u")->bind(':u', $uid)->single();
$member = $db->query("SELECT m.*, b.branch_name, mp.plan_name FROM members m JOIN users u ON u.user_id = m.user_id
                      LEFT JOIN branches b ON b.branch_id = u.branch_id LEFT JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
                      WHERE m.user_id = :u")->bind(':u', $uid)->single();
if (!$user || !$member) { header('Location: ../logout.php'); exit; }
$pending = jcMemberSetupPending($user);
if (!$pending['password'] && !$pending['registration']) { header('Location: dashboard.php'); exit; }

$dec      = fn($v) => html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8');
$first    = $dec($user['first_name']);
$last     = $dec($user['last_name']);
$fullName = trim(preg_replace('/\s+/u', ' ', $first . ' ' . $last));
$memberId = (int)$member['member_id'];
$today    = date('Y-m-d');
$noEmail  = jcIsNoEmailAddress($user['email']);
$parqRow  = $db->query("SELECT signed_at FROM member_health_declarations WHERE member_id = :m ORDER BY declaration_id DESC LIMIT 1")->bind(':m', $memberId)->single();
$hasGuardian = (bool)$db->query("SELECT 1 FROM member_guardians WHERE member_id = :m LIMIT 1")->bind(':m', $memberId)->single();
$opts     = jcRegistrationOptions();
$need = [
    'address'   => trim((string)$member['address']) === '',
    'birthdate' => empty($member['birthdate']),
    'ec_phone'  => !preg_match(JC_PHONE_REGEX, (string)$member['emergency_contact_number']),
    'ec_rel'    => !in_array((string)$member['emergency_contact_relationship'], $opts['relationship'], true),
];
$ageOnFile = !empty($member['birthdate']) ? jcAgeOn($member['birthdate'], $today) : null;
$tv = jcActiveTermsVersion();
$content = jcRegistrationContent();

// ─────────────────────────────── POST (fetch → JSON) ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $out = function (array $d, int $code = 200) { http_response_code($code); echo json_encode($d); exit; };
    $fail = fn(string $msg, string $step, ?string $field = null) => $out(['success' => false, 'message' => $msg, 'step' => $step, 'field' => $field]);
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) $out(['success' => false, 'message' => 'Your session expired. Reload the page and try again.'], 403);
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'password') {
        if (!$pending['password']) $out(['success' => true, 'next' => $pending['registration'] ? 'details' : 'done']);
        $pw = (string)($_POST['password'] ?? '');
        $err = jcPasswordError($pw, ['email' => $noEmail ? '' : $user['email'], 'first_name' => $first, 'last_name' => $last, 'current_hash' => $user['password_hash']]);
        if ($err) $fail($err, 'password', 'password');
        if ($pw !== (string)($_POST['password_confirm'] ?? '')) $fail('The two passwords don’t match.', 'password', 'password_confirm');
        jcSetPassword($db, $uid, $pw);          // also clears must_change_password
        $_SESSION['auth_since'] = time();        // this session stays signed in
        logActivity('PASSWORD_CHANGE', 'users', $uid);
        $out(['success' => true, 'next' => $pending['registration'] ? 'details' : 'done', 'redirect' => $pending['registration'] ? null : 'dashboard.php']);
    }

    if ($action === 'complete') {
        if ($pending['password']) $fail('Set your new password first.', 'password');
        if (!$pending['registration']) $out(['success' => true, 'redirect' => 'dashboard.php']);
        $line = fn($k) => trim((string)preg_replace('/\s+/u', ' ', (string)($_POST[$k] ?? '')));
        $digits = fn($k) => (string)preg_replace('/\D/', '', (string)($_POST[$k] ?? ''));
        $upd = [];

        // Details still missing (same rules as sign-up)
        if ($need['address']) {
            $a = $line('address');
            if ($a === '') $fail('Please enter your address.', 'details', 'address');
            if (mb_strlen($a) > 255) $fail('Address is too long (255 characters max).', 'details', 'address');
            $upd['address'] = $a;
        }
        $dob = $member['birthdate'];
        if ($need['birthdate']) {
            $dob = (string)($_POST['birthdate'] ?? '');
            $dt = DateTime::createFromFormat('!Y-m-d', $dob);
            if (!$dt || $dt->format('Y-m-d') !== $dob || $dob > $today) $fail('Please enter a valid date of birth.', 'details', 'birthdate');
            $upd['birthdate'] = $dob;
        }
        $age = $dob ? jcAgeOn($dob, $today) : null;
        if ($age !== null && $age < JC_MIN_AGE) $fail('JC Fitness members must be at least ' . JC_MIN_AGE . ' — please check your date of birth or visit the front desk.', 'details', 'birthdate');
        if ($need['ec_phone']) {
            $p = $digits('emergency_phone');
            if (!preg_match(JC_PHONE_REGEX, $p)) $fail('Please enter your emergency contact’s 11-digit number starting with 09.', 'details', 'emergency_phone');
            $upd['emergency_contact_number'] = $p;
        }
        if ($need['ec_rel']) {
            $rel = (string)($_POST['emergency_relationship'] ?? '');
            if (!in_array($rel, $opts['relationship'], true)) $fail('Please choose your emergency contact’s relationship to you.', 'details', 'emergency_relationship');
            $upd['emergency_contact_relationship'] = $rel;
        }
        $newEmail = null;
        if ($noEmail && trim((string)($_POST['email'] ?? '')) !== '') {
            $newEmail = strtolower(trim((string)$_POST['email']));
            if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 100 || jcIsNoEmailAddress($newEmail)) $fail('Please enter a valid email address.', 'details', 'email');
            if ($db->query("SELECT 1 FROM users WHERE email = :e AND user_id <> :u")->bind(':e', $newEmail)->bind(':u', $uid)->single()) {
                $fail('That email address is already used by another account.', 'details', 'email');
            }
        }
        $guardian = null;
        if ($age !== null && $age < JC_ADULT_AGE && !$hasGuardian) {
            $gName = $line('guardian_name'); $gPhone = $digits('guardian_phone'); $gSign = $line('guardian_signature');
            if ($gName === '' || mb_strlen($gName) > 150) $fail('Members aged 14–17 need a parent or guardian: enter their full name.', 'details', 'guardian_name');
            if (!preg_match(JC_PHONE_REGEX, $gPhone)) $fail('Enter the guardian’s 11-digit mobile number starting with 09.', 'details', 'guardian_phone');
            if ($gSign === '' || jcNormName($gSign) !== jcNormName($gName)) $fail('The guardian’s typed signature must match the guardian’s full name.', 'details', 'guardian_signature');
            $guardian = ['name' => $gName, 'phone' => $gPhone, 'sign' => $gSign];
        }

        // Health declaration, if none came with the import
        $parq = null;
        if (!$parqRow) {
            $parq = [];
            for ($i = 1; $i <= 7; $i++) {
                $a = (string)($_POST['parq_' . $i] ?? '');
                if ($a !== 'yes' && $a !== 'no') $fail('Please answer Yes or No to health question ' . $i . '.', 'health', 'parq_' . $i);
                $parq[$i] = $a === 'yes' ? 1 : 0;
            }
        }

        // Agreement
        if (!$tv || empty($tv['items'])) $fail('The Terms & Conditions are unavailable right now. Please try again later.', 'agreement');
        if ((int)($_POST['terms_version_id'] ?? 0) !== (int)$tv['version_id']) $fail('The Terms & Conditions were updated. Please review and tick them again.', 'agreement');
        foreach (array_keys($tv['items']) as $no) if (empty($_POST['tc_' . $no])) $fail('Please tick Terms & Conditions item ' . $no . ' to confirm you have read it.', 'agreement', 'tc_' . $no);
        if (empty($_POST['risk_release_accepted'])) $fail('Please tick the box to confirm you agree to the Risk and Release.', 'agreement', 'risk_release_accepted');
        if (empty($_POST['terms_accepted'])) $fail('Please tick the Privacy Policy consent.', 'agreement', 'terms_accepted');
        $sig = $line('member_signature');
        if ($sig === '' || jcNormName($sig) !== jcNormName($fullName)) $fail('Type your full name exactly as shown: ' . $fullName . '.', 'agreement', 'member_signature');

        $now = date('Y-m-d H:i:s');
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        try {
            $db->beginTransaction();
            if ($upd) {
                $sets = [];
                foreach ($upd as $col => $v) $sets[] = "`$col` = :c_$col";
                $q = $db->query("UPDATE members SET " . implode(', ', $sets) . " WHERE member_id = :m");
                foreach ($upd as $col => $v) $q->bind(':c_' . $col, $v);
                $q->bind(':m', $memberId)->execute();
            }
            if ($newEmail) $db->query("UPDATE users SET email = :e, email_verified = 0 WHERE user_id = :u")->bind(':e', $newEmail)->bind(':u', $uid)->execute();
            if ($guardian) {
                $db->query("INSERT INTO member_guardians (member_id, guardian_name, guardian_phone, signed_name, signed_at) VALUES (:m, :n, :p, :s, :at)")
                   ->bind(':m', $memberId)->bind(':n', $guardian['name'])->bind(':p', $guardian['phone'])->bind(':s', $guardian['sign'])->bind(':at', $now)->execute();
            }
            if ($parq) {
                $db->query("INSERT INTO member_health_declarations (member_id, q1, q2, q3, q4, q5, q6, q7, any_yes, signed_name, signed_at, ip_address, form_version)
                            VALUES (:m, :q1, :q2, :q3, :q4, :q5, :q6, :q7, :any, :s, :at, :ip, :v)")
                   ->bind(':m', $memberId)->bind(':q1', $parq[1])->bind(':q2', $parq[2])->bind(':q3', $parq[3])->bind(':q4', $parq[4])
                   ->bind(':q5', $parq[5])->bind(':q6', $parq[6])->bind(':q7', $parq[7])->bind(':any', (int)(array_sum($parq) > 0))
                   ->bind(':s', $sig)->bind(':at', $now)->bind(':ip', $ip)->bind(':v', JC_PARQ_FORM_VERSION)->execute();
            }
            $db->query("INSERT INTO member_terms_acceptances (member_id, terms_version_id, signed_name, signed_at, ip_address) VALUES (:m, :tv, :s, :at, :ip)")
               ->bind(':m', $memberId)->bind(':tv', (int)$tv['version_id'])->bind(':s', $sig)->bind(':at', $now)->bind(':ip', $ip)->execute();
            $db->query("UPDATE users SET terms_accepted_at = :at, terms_version_id = :tv WHERE user_id = :u")
               ->bind(':at', $now)->bind(':tv', (int)$tv['version_id'])->bind(':u', $uid)->execute();
            $db->query("UPDATE members SET migration_completed_at = :at WHERE member_id = :m AND migration_completed_at IS NULL")->bind(':at', $now)->bind(':m', $memberId)->execute();
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            error_log('complete_registration member ' . $memberId . ': ' . get_class($e) . ': ' . $e->getMessage());
            $fail('We couldn’t save your registration. Please try again.', 'agreement');
        }

        // The documents, through the normal generator: the registration form and the
        // membership agreement (an imported member was already admitted, so both now).
        require_once '../includes/registration_pdf.php';
        jcGenerateMemberPdf($memberId, 'registration');
        $finalPdf = jcGenerateMemberPdf($memberId, 'final', ['staff_user_id' => (int)($member['approved_by'] ?? 0)]);
        // An active member gets their workout plan, as approval gives one
        if ($member['membership_status'] === 'Active' && function_exists('autoGenerateWorkoutForMember')) {
            try { autoGenerateWorkoutForMember($memberId); } catch (Throwable $e) { error_log('complete_registration workout ' . $memberId . ': ' . get_class($e)); }
        }
        logActivity('MIGRATION_COMPLETED', 'members', $memberId);
        // Their copy by email, as sign-up, BA Add Member and approval send one. Not to a no-email
        // sign-in address, nor to an address typed just now: it isn't verified yet and the
        // agreement holds personal details. It's in My Profile › Account Details either way.
        $emailed = false;
        if ($finalPdf && !$noEmail && !$newEmail) {
            try {
                $emailed = (bool)queueEmail($dec($user['email']), 'Your JC Fitness Membership Agreement',
                    renderAgreementSignedEmail($first, $dec($member['plan_name'] ?? ''), $dec($member['member_code']), APP_URL . '/member/dashboard.php'),
                    null, [['path' => $finalPdf, 'name' => 'JC-Fitness-Membership-Agreement-Final.pdf']]);
                if (!$emailed) error_log("Agreement email not queued: member_id={$memberId}");
            } catch (Throwable $e) {
                error_log("Agreement email failed: member_id={$memberId} (" . get_class($e) . ')');
            }
        }
        $out(['success' => true, 'redirect' => 'dashboard.php', 'email_changed' => (bool)$newEmail, 'emailed' => $emailed]);
    }
    $out(['success' => false, 'message' => 'Unknown action.'], 400);
}

// ─────────────────────────────── page ───────────────────────────────
$steps = [];
if ($pending['password']) $steps['password'] = 'Password';
if ($pending['registration']) {
    $steps['details'] = 'Your details';
    if (!$parqRow) $steps['health'] = 'Health';
    $steps['agreement'] = 'Agreement';
}
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$detailsOnFile = [
    'Name' => $fullName, 'Member code' => $dec($member['member_code']), 'Branch' => $dec($member['branch_name'] ?? ''),
    'Plan' => $dec($member['plan_name'] ?? '') ?: 'Not set', 'Mobile' => (string)$user['contact_number'] ?: '—',
];
if (!$need['address']) $detailsOnFile['Address'] = (string)$member['address'];
if (!$need['birthdate']) $detailsOnFile['Date of birth'] = date('M j, Y', strtotime($member['birthdate']));
if (!$need['ec_phone']) $detailsOnFile['Emergency contact'] = trim($dec($member['emergency_contact_name']) . ' ' . $member['emergency_contact_number']
                                                                 . (!$need['ec_rel'] ? ' (' . $member['emergency_contact_relationship'] . ')' : ''));
?>
<!DOCTYPE html>
<html lang="en" class="jc-staff" data-theme="light">
<head>
    <?php include __DIR__ . '/../includes/ui_head.php'; ?>
    <?php include __DIR__ . '/session_guard.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Finish setting up your account — JC Fitness</title>
    <style>
        body { background: var(--jc-bg); color: var(--jc-text); font-family: var(--jc-font); min-height: 100vh; margin: 0; }
        .cr-wrap { max-width: 760px; margin: 0 auto; padding: 32px 16px 64px; }
        .cr-top { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 20px; }
        .cr-top img { height: 40px; }
        .cr-top .jc-logo-dark { display: none; }
        [data-theme="dark"] .cr-top .jc-logo-light { display: none; }
        [data-theme="dark"] .cr-top .jc-logo-dark { display: block; }
        .cr-hero { position: relative; overflow: hidden; padding: 24px; border-radius: var(--jc-radius); color: #fff; margin-bottom: 16px;
                   background: linear-gradient(135deg, var(--jc-brand) 0%, var(--jc-brand-hover) 60%, #7a1420 100%); }
        .cr-hero::after { content: ''; position: absolute; right: -40px; top: -40px; width: 180px; height: 180px; border-radius: 50%; background: rgba(255,255,255,.08); }
        .cr-hero h1 { font-size: 22px; font-weight: 700; margin: 0 0 6px; }
        .cr-hero p { margin: 0; font-size: 14px; opacity: .9; line-height: 1.5; max-width: 560px; }
        .cr-hero .cr-badge { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; margin-bottom: 10px; border-radius: 999px; background: rgba(255,255,255,.16); font-size: 12px; font-weight: 600; }
        .cr-steps { display: flex; gap: 6px; margin: 0 0 16px; padding: 0; list-style: none; }
        .cr-steps li { flex: 1; display: flex; flex-direction: column; gap: 6px; font-size: 12px; color: var(--jc-muted); }
        .cr-steps li::before { content: ''; height: 4px; border-radius: 999px; background: var(--jc-surface-2); }
        .cr-steps li.is-done::before { background: var(--jc-success); }
        .cr-steps li.is-active::before { background: var(--jc-brand); }
        .cr-steps li.is-active { color: var(--jc-text); font-weight: 600; }
        .cr-card { background: var(--jc-surface); border: 1px solid var(--jc-border); border-radius: var(--jc-radius); }
        .cr-body { padding: 24px; }
        .cr-body h2 { font-size: 18px; font-weight: 600; margin: 0 0 4px; }
        .cr-lead { color: var(--jc-muted); font-size: 14px; margin: 0 0 20px; line-height: 1.5; }
        .cr-foot { display: flex; justify-content: space-between; gap: 8px; padding: 16px 24px; border-top: 1px solid var(--jc-border); }
        .cr-foot .jc-btn--primary { margin-left: auto; }
        .cr-onfile { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 16px; margin: 0 0 20px; padding: 14px 16px; border-radius: var(--jc-radius-sm); background: var(--jc-surface-2); }
        .cr-onfile dt { font-size: 12px; color: var(--jc-muted); font-weight: 500; }
        .cr-onfile dd { margin: 0; font-size: 14px; overflow-wrap: anywhere; }
        .cr-error { margin-bottom: 16px; }
        .cr-sign { font-family: 'Segoe Script', 'Brush Script MT', cursive; font-size: 18px; }
        .cr-sign-hint.is-match { color: var(--jc-success-text); }
        .cr-done { text-align: center; padding: 40px 24px; }
        .cr-done i { font-size: 44px; color: var(--jc-success-text); margin-bottom: 12px; }
        .jc-form-group + .jc-form-group { margin-top: 0; }
        @media (max-width: 575.98px) { .cr-onfile { grid-template-columns: minmax(0, 1fr); } .cr-body { padding: 18px; } .cr-steps span { display: none; } .cr-hero { padding: 20px; } }
    </style>
</head>
<body>
<div class="cr-wrap">
    <div class="cr-top">
        <img src="../logo.png" alt="JC Fitness" class="jc-logo-light"><img src="../assets/images/logo2.png" alt="JC Fitness" class="jc-logo-dark">
        <a class="jc-btn jc-btn--ghost jc-btn--sm" href="../logout.php"><i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>Sign out</a>
    </div>

    <div class="cr-hero">
        <span class="cr-badge"><i class="fa-solid fa-id-card" aria-hidden="true"></i><?= $h($dec($member['member_code'])) ?></span>
        <h1>Welcome to JC Fitness online, <?= $h($first) ?>!</h1>
        <p><?= $pending['registration']
            ? 'Your membership was moved over from our old records. Before you start, set your own password and sign your membership agreement — it takes about 3 minutes.'
            : 'Set your own password to finish signing in.' ?></p>
    </div>

    <ol class="cr-steps" aria-label="Steps">
        <?php $i = 0; foreach ($steps as $k => $label): ?>
        <li data-cr-step="<?= $k ?>"<?= $i++ === 0 ? ' class="is-active"' : '' ?>><span><?= $h($label) ?></span></li>
        <?php endforeach; ?>
    </ol>

    <form class="cr-card" id="crForm" novalidate onsubmit="return false;">
        <?= csrf_field() ?>
        <input type="hidden" name="terms_version_id" value="<?= (int)($tv['version_id'] ?? 0) ?>">
        <div class="jc-alert jc-alert--danger cr-error" data-cr-error hidden style="margin:24px 24px 0"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div data-cr-error-text></div></div>

        <?php if ($pending['password']): ?>
        <section class="cr-body" data-cr-panel="password">
            <h2>Choose your own password</h2>
            <p class="cr-lead">You signed in with a temporary password from the front desk. Pick a new one only you know.</p>
            <div class="jc-form-grid jc-form-grid--1 jc-form-narrow">
                <div class="jc-form-group">
                    <label class="jc-label" for="crPw">New password <span class="jc-required">*</span></label>
                    <input class="jc-input" type="password" id="crPw" name="password" autocomplete="new-password" maxlength="72">
                </div>
                <div class="jc-form-group">
                    <label class="jc-label" for="crPw2">Confirm new password <span class="jc-required">*</span></label>
                    <input class="jc-input" type="password" id="crPw2" name="password_confirm" autocomplete="new-password" maxlength="72">
                </div>
            </div>
            <?= jcPasswordRulesBox('crPw', 'crPw2') ?>
        </section>
        <?php endif; ?>

        <?php if ($pending['registration']): ?>
        <section class="cr-body" data-cr-panel="details" hidden>
            <h2>Check your details</h2>
            <p class="cr-lead">This is what we have on file. <?= array_filter($need) || $noEmail ? 'Fill in what’s missing — it goes on your membership agreement.' : 'Everything we need is here.' ?></p>
            <dl class="cr-onfile">
                <?php foreach ($detailsOnFile as $k => $v): ?><div><dt><?= $h($k) ?></dt><dd><?= $h($v) ?></dd></div><?php endforeach; ?>
            </dl>
            <div class="jc-form-grid">
                <?php if ($noEmail): ?>
                <div class="jc-form-group jc-full-width">
                    <label class="jc-label" for="crEmail">Your email address</label>
                    <input class="jc-input" type="email" id="crEmail" name="email" maxlength="100" autocomplete="email" placeholder="name@example.com">
                    <p class="jc-help">You signed in with <strong><?= $h($user['email']) ?></strong>. Add your own email to sign in with it next time and to get receipts and reminders. Optional.</p>
                </div>
                <?php endif; ?>
                <?php if ($need['address']): ?>
                <div class="jc-form-group jc-full-width"><label class="jc-label" for="crAddressRegion">Home address <span class="jc-required">*</span></label>
                    <?= jcAddressField(['id' => 'crAddress', 'class' => 'jc-input']) ?></div>
                <?php endif; ?>
                <?php if ($need['birthdate']): ?>
                <div class="jc-form-group"><label class="jc-label" for="crDob">Date of birth <span class="jc-required">*</span></label>
                    <input class="jc-input" type="date" id="crDob" name="birthdate" max="<?= $today ?>"></div>
                <?php endif; ?>
                <?php if ($need['ec_phone']): ?>
                <div class="jc-form-group"><label class="jc-label" for="crEcPhone">Emergency contact number <span class="jc-required">*</span></label>
                    <input class="jc-input" type="tel" id="crEcPhone" name="emergency_phone" maxlength="11" inputmode="numeric" placeholder="09XXXXXXXXX"></div>
                <?php endif; ?>
                <?php if ($need['ec_rel']): ?>
                <div class="jc-form-group"><label class="jc-label" for="crEcRel">Emergency contact is your… <span class="jc-required">*</span></label>
                    <select class="jc-input" id="crEcRel" name="emergency_relationship"><option value="">Choose…</option>
                        <?php foreach ($opts['relationship'] as $rel): ?><option><?= $h($rel) ?></option><?php endforeach; ?></select></div>
                <?php endif; ?>
            </div>
            <?php if (!$hasGuardian): ?>
            <div data-cr-guardian <?= ($ageOnFile !== null && $ageOnFile < JC_ADULT_AGE) ? '' : 'hidden' ?>>
                <div class="jc-alert jc-alert--info" style="margin-top:16px"><i class="fa-solid fa-user-shield" aria-hidden="true"></i>
                    <div><strong><?= $h($content['consent_title']) ?></strong> — members aged 14–17 need a parent or guardian’s consent.</div></div>
                <div class="jc-form-grid" style="margin-top:12px">
                    <div class="jc-form-group"><label class="jc-label" for="crGName">Parent / guardian full name <span class="jc-required">*</span></label><input class="jc-input" id="crGName" name="guardian_name" maxlength="150"></div>
                    <div class="jc-form-group"><label class="jc-label" for="crGPhone">Their mobile number <span class="jc-required">*</span></label><input class="jc-input" type="tel" id="crGPhone" name="guardian_phone" maxlength="11" inputmode="numeric" placeholder="09XXXXXXXXX"></div>
                    <div class="jc-form-group jc-full-width"><label class="jc-label" for="crGSign">Parent / guardian signature (type their full name) <span class="jc-required">*</span></label><input class="jc-input cr-sign" id="crGSign" name="guardian_signature" maxlength="150"></div>
                </div>
            </div>
            <?php endif; ?>
        </section>

        <?php if (!$parqRow): ?>
        <section class="cr-body" data-cr-panel="health" hidden>
            <h2>Health declaration (PAR-Q)</h2>
            <p class="cr-lead"><?= $h($content['parq_intro']) ?></p>
            <ol class="am-parq">
                <?php foreach ($content['parq_questions'] as $i => $q): $n = $i + 1; ?>
                <li class="am-parq-q" data-cr-parq="<?= $n ?>"><span class="am-parq-text"><span class="am-parq-no"><?= $n ?>.</span><?= $h($q) ?></span>
                    <span class="jc-pills am-seg" role="radiogroup" aria-label="Question <?= $n ?>">
                        <label class="jc-pill"><input type="radio" name="parq_<?= $n ?>" value="yes">Yes</label>
                        <label class="jc-pill"><input type="radio" name="parq_<?= $n ?>" value="no">No</label>
                    </span></li>
                <?php endforeach; ?>
            </ol>
            <div class="jc-alert jc-alert--warning" data-cr-parq-yes hidden><i class="fa-solid fa-heart-pulse" aria-hidden="true"></i><div><?= $h($content['parq_yes_notice']) ?></div></div>
            <p class="jc-help"><?= $h($content['parq_declaration']) ?></p>
        </section>
        <?php endif; ?>

        <section class="cr-body" data-cr-panel="agreement" hidden>
            <h2>Your membership agreement</h2>
            <p class="cr-lead">Read and tick each item (or Mark all), then type your name to sign. You’ll find the signed PDF in My Profile › Account Details afterwards.<?= $parqRow ? ' Your health declaration from your paper form (' . $h(date('M j, Y', strtotime($parqRow['signed_at']))) . ') is already on file.' : '' ?></p>
            <?php if ($tv && !empty($tv['items'])): ?>
            <div class="jc-section-title">Terms &amp; Conditions <span class="am-count" data-cr-tc-count></span></div>
            <div class="am-legal-box" data-cr-tc>
                <!-- Ticks / clears every item (syncTc); unnamed, so only the tc_N boxes are posted -->
                <label class="jc-check am-tc-item"><input type="checkbox" class="form-check-input" data-cr-tc-all><span><strong>Mark all</strong> — I have read all <?= count($tv['items']) ?> terms below</span></label>
                <?php foreach ($tv['items'] as $no => $text): ?>
                <label class="jc-check am-tc-item"><input type="checkbox" class="form-check-input" name="tc_<?= (int)$no ?>" value="1"><span><strong><?= (int)$no ?>.</strong> <?= $h($text) ?></span></label>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div>The Terms &amp; Conditions are unavailable right now. Please try again later.</div></div>
            <?php endif; ?>
            <div class="jc-section-title" style="margin-top:16px"><?= $h(ucwords(strtolower($content['risk_title']))) ?></div>
            <div class="am-legal-box am-legal-box--text"><?php foreach ($content['risk_paragraphs'] as $p): ?><p><?= $h($p) ?></p><?php endforeach; ?></div>
            <details class="am-privacy"><summary>Privacy Policy</summary><div class="am-legal-box am-legal-box--text"><?= jcPrivacyPolicyHtml() ?></div></details>
            <div class="am-checks">
                <label class="jc-check"><input type="checkbox" class="form-check-input" name="risk_release_accepted" value="1"><span>I have read and agree to the JC Fitness Risk and Release. <span class="jc-required">*</span></span></label>
                <label class="jc-check"><input type="checkbox" class="form-check-input" name="terms_accepted" value="1"><span>I have read the Privacy Policy and consent to JC Fitness collecting and processing my health declaration (PARQ) answers for safety purposes. <span class="jc-required">*</span></span></label>
            </div>
            <div class="jc-form-group" style="margin-top:16px">
                <label class="jc-label" for="crSign">Signature — type your full name <span class="jc-required">*</span></label>
                <input class="jc-input cr-sign" id="crSign" name="member_signature" maxlength="150" autocomplete="off" placeholder="Type your full name" data-full-name="<?= $h($fullName) ?>">
                <p class="jc-help cr-sign-hint" data-cr-sign-hint>Type it exactly as: <strong><?= $h($fullName) ?></strong></p>
            </div>
        </section>
        <?php endif; ?>

        <section class="cr-done" data-cr-panel="done" hidden>
            <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
            <h2>You’re all set!</h2>
            <p class="cr-lead" data-cr-done-text>Your membership agreement is signed. Taking you to your dashboard…</p>
        </section>

        <div class="cr-foot" data-cr-foot>
            <button type="button" class="jc-btn jc-btn--secondary" data-cr-back hidden><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back</button>
            <button type="button" class="jc-btn jc-btn--primary" data-cr-next>Continue<i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
        </div>
    </form>
</div>

<script>
(function () {
    var form = document.getElementById('crForm');
    var STEPS = <?= json_encode(array_keys($steps)) ?>;
    var ALL = STEPS.slice();   // the progress bar keeps every step, also once the password step is done
    var FULL = <?= json_encode($fullName) ?>;
    var ADULT = <?= JC_ADULT_AGE ?>;
    var at = 0;
    var q = function (s) { return form.querySelector(s); };
    var qa = function (s) { return Array.prototype.slice.call(form.querySelectorAll(s)); };
    var norm = function (s) { return String(s || '').trim().replace(/\s+/g, ' ').toLowerCase(); };
    var next = q('[data-cr-next]'), back = q('[data-cr-back]');

    function show(step) {
        at = STEPS.indexOf(step);
        qa('[data-cr-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-cr-panel') !== step; });
        var pos = ALL.indexOf(step);
        document.querySelectorAll('[data-cr-step]').forEach(function (li, i) {
            li.classList.toggle('is-active', i === pos); li.classList.toggle('is-done', i < pos || step === 'done');
        });
        back.hidden = at <= 0 || step === 'done';
        q('[data-cr-foot]').hidden = step === 'done';
        var last = at === STEPS.length - 1;
        next.innerHTML = step === 'password' ? 'Save password<i class="fa-solid fa-arrow-right" aria-hidden="true"></i>'
                       : (last ? '<i class="fa-solid fa-signature" aria-hidden="true"></i>Sign and finish' : 'Continue<i class="fa-solid fa-arrow-right" aria-hidden="true"></i>');
        error(null);
        window.scrollTo({ top: 0, behavior: 'instant' });
    }
    function error(msg, field) {
        var box = q('[data-cr-error]');
        box.hidden = !msg;
        if (msg) q('[data-cr-error-text]').textContent = msg;
        qa('.is-invalid').forEach(function (el) { el.classList.remove('is-invalid'); });
        if (field) {
            var el = form.querySelector('[name="' + field + '"]');
            if (el) {
                var row = el.closest('.am-parq-q, .am-tc-item, .jc-check') || el;
                row.classList.add('is-invalid');
                if (el.focus && el.type !== 'radio' && el.type !== 'checkbox') el.focus();
                else row.scrollIntoView({ block: 'center' });
            }
        }
    }
    function send(action) {
        var fd = new FormData(form);
        fd.append('action', action);
        jcBtnLoading(next, true);
        return fetch('complete_registration.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (res) { jcBtnLoading(next, false); return res; })
            .catch(function () { jcBtnLoading(next, false); return { success: false, message: 'Connection error. Please try again.' }; });
    }
    function age(dob) { if (!dob) return null; var d = new Date(dob + 'T00:00:00'), n = new Date(); var a = n.getFullYear() - d.getFullYear(); if (n.getMonth() < d.getMonth() || (n.getMonth() === d.getMonth() && n.getDate() < d.getDate())) a--; return a; }

    // client checks per step (the server checks everything again)
    function check(step) {
        if (step === 'password' && window.jcPasswordRules) {
            var pwMiss = jcPasswordRules.check(form);   // also outlines what's missing in the box
            if (pwMiss) { error(pwMiss, pwMiss.indexOf('match') > -1 ? 'password_confirm' : 'password'); return false; }
        }
        if (step === 'details') {
            // Address picker (includes/address_field.php): say what's missing and go to that part
            var addrMiss = window.jcAddress && q('[data-jc-addr]') ? jcAddress.problem(form) : '';
            if (addrMiss) { var part = q('[data-jc-addr] .is-invalid'); error(addrMiss); if (part) { part.classList.add('is-invalid'); part.focus(); } return false; }
            var req = [['email', function (v) { return !v || /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v); }, 'Please enter a valid email address, or leave it blank.'],
                       ['address', function (v) { return v.trim() !== ''; }, 'Please enter your address.'],
                       ['birthdate', function (v) { return !!v; }, 'Please enter your date of birth.'],
                       ['emergency_phone', function (v) { return /^09\d{9}$/.test(v.replace(/\D/g, '')); }, 'Enter your emergency contact’s 11-digit number starting with 09.'],
                       ['emergency_relationship', function (v) { return !!v; }, 'Choose your emergency contact’s relationship to you.']];
            for (var i = 0; i < req.length; i++) {
                var el = form.querySelector('[name="' + req[i][0] + '"]');
                if (el && !req[i][1](el.value)) { error(req[i][2], req[i][0]); return false; }
            }
            var g = q('[data-cr-guardian]');
            if (g && !g.hidden) {
                var gn = q('[name="guardian_name"]').value, gs = q('[name="guardian_signature"]').value;
                if (!gn.trim()) { error('Enter your parent or guardian’s full name.', 'guardian_name'); return false; }
                if (!/^09\d{9}$/.test(q('[name="guardian_phone"]').value.replace(/\D/g, ''))) { error('Enter the guardian’s 11-digit mobile number starting with 09.', 'guardian_phone'); return false; }
                if (norm(gs) !== norm(gn)) { error('The guardian’s typed signature must match their full name.', 'guardian_signature'); return false; }
            }
        }
        if (step === 'health') {
            for (var n = 1; n <= 7; n++) if (!form.querySelector('[name="parq_' + n + '"]:checked')) { error('Please answer Yes or No to question ' + n + '.', 'parq_' + n); return false; }
        }
        if (step === 'agreement') {
            var open = qa(CR_TC).filter(function (c) { return !c.checked; });
            if (open.length) { error(open.length + ' Terms & Conditions item' + (open.length > 1 ? 's are' : ' is') + ' not ticked yet.', open[0].name); return false; }
            if (!q('[name="risk_release_accepted"]').checked) { error('Tick the Risk and Release.', 'risk_release_accepted'); return false; }
            if (!q('[name="terms_accepted"]').checked) { error('Tick the Privacy Policy consent.', 'terms_accepted'); return false; }
            if (norm(q('[name="member_signature"]').value) !== norm(FULL)) { error('Type your full name exactly as: ' + FULL, 'member_signature'); return false; }
        }
        return true;
    }

    next.addEventListener('click', function () {
        var step = STEPS[at];
        if (!check(step)) return;
        if (step === 'password') {
            send('password').then(function (res) {
                if (!res.success) { error(res.message, res.field); return; }
                if (res.redirect) { done('Your new password is saved. Taking you to your dashboard…', res.redirect); return; }
                STEPS.shift(); show(STEPS[0]);
                jcToast('Password saved.', 'success');
            });
            return;
        }
        if (at < STEPS.length - 1) { show(STEPS[at + 1]); return; }
        send('complete').then(function (res) {
            if (!res.success) { if (res.step && STEPS.indexOf(res.step) !== -1) show(res.step); error(res.message, res.field); return; }
            done(res.email_changed ? 'All signed. Next time, sign in with your new email address. Your agreement is in My Profile › Account Details. Taking you to your dashboard…'
                 : res.emailed ? 'All signed — a copy of your agreement is on its way to your email. Taking you to your dashboard…' : null, res.redirect);
        });
    });
    back.addEventListener('click', function () { if (at > 0) show(STEPS[at - 1]); });
    function done(text, url) {
        if (text) q('[data-cr-done-text]').textContent = text;
        STEPS.push('done'); show('done');
        setTimeout(function () { window.location.href = url || 'dashboard.php'; }, 1800);
    }

    // password checklist: the requirements box under the fields (includes/password_rules_ui.php)
    // guardian block follows the date of birth (14–17)
    var dob = q('[name="birthdate"]'), guard = q('[data-cr-guardian]');
    if (dob && guard) dob.addEventListener('change', function () { var a = age(this.value); guard.hidden = !(a !== null && a < ADULT); });
    // PARQ: any Yes shows the doctor notice
    form.addEventListener('change', function (e) {
        if (/^parq_\d$/.test(e.target.name || '')) {
            e.target.closest('.am-parq-q').classList.remove('is-invalid');
            var yes = qa('input[name^="parq_"][value="yes"]:checked').length > 0, box = q('[data-cr-parq-yes]');
            if (box) box.hidden = !yes;
        }
        if (/^tc_\d+$/.test(e.target.name || '')) syncTc();
        if (e.target.hasAttribute && e.target.hasAttribute('data-cr-tc-all')) {   // Mark all: tick / clear every item
            var on = e.target.checked;
            qa(CR_TC).forEach(function (x) { x.checked = on; if (on) x.closest('.am-tc-item').classList.remove('is-invalid'); });
            syncTc();
        }
    });
    // T&C count + "Mark all" (ticked when every item is, a dash when some are)
    var CR_TC = '[data-cr-tc] input[name^="tc_"]';
    function syncTc() {
        var all = qa(CR_TC), c = all.filter(function (x) { return x.checked; }).length, el = q('[data-cr-tc-count]'), m = q('[data-cr-tc-all]');
        if (el) { el.textContent = c + ' of ' + all.length; el.classList.toggle('is-complete', c === all.length); }
        if (m) { m.checked = all.length > 0 && c === all.length; m.indeterminate = c > 0 && c < all.length; }
    }
    syncTc();
    var sign = q('[name="member_signature"]');
    if (sign) sign.addEventListener('input', function () { q('[data-cr-sign-hint]').classList.toggle('is-match', norm(this.value) === norm(FULL)); });
    show(STEPS[0]);
})();
</script>
</body>
</html>
