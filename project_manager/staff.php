<?php
// ============================================
// PROJECT MANAGER - STAFF ACCOUNTS
// Everyone who can sign in to a staff portal: Project Managers (every branch)
// and Branch Managers (one branch each). Several people can share the same
// access, and each one has their own sign-in. Only a Project Manager adds
// staff: here, or a new branch's first manager on branches.php. Trainers are
// added on trainers.php (Add staff › Trainer opens that wizard).
// Rules: nobody changes their own access or switches themselves off, and
// there is always at least one active Project Manager. A changed role or
// branch signs that person out everywhere (Auth::enforceAccountActive), so
// they come back into the right portal. Other PMs get a bell note whenever
// Project Manager access is given or taken away.
// Helpers: includes/staff_accounts.php. Uses existing users columns only.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/staff_accounts.php';

$session = Session::getInstance();
$auth    = Auth::getInstance();
$auth->requireRole(['project_manager']);

$db = Database::getInstance();
$me = (int)$session->getUserId();

// ── Helpers ───────────────────────────────────────────────────────────────────
/** Stored text as plain text: rows saved through sanitize() are HTML-encoded. */
function sfTxt($s): string { return html_entity_decode((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }
function sfFail(string $msg, string $field = ''): void {
    echo json_encode(['success' => false, 'message' => $msg] + ($field !== '' ? ['field' => $field] : []));
    exit;
}
/** A posted text field: tags stripped, single spaces, trimmed, at most $max characters. */
function sfIn(string $k, int $max = 100): string {
    return mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string)($_POST[$k] ?? '')))), 0, $max);
}
function sfBranchName(Database $db, $branchId): string {
    if (!$branchId) return '';
    $b = $db->query("SELECT branch_name FROM branches WHERE branch_id = :b")->bind(':b', (int)$branchId)->single();
    return $b ? sfTxt($b['branch_name']) : '';
}
/** What the audit log keeps about an account (never a password or a token). */
function sfSnap(array $u, string $branchName): array {
    $key = jcStaffAccessKey((int)$u['role_id']);
    return ['name' => trim(sfTxt($u['first_name']) . ' ' . sfTxt($u['last_name'])), 'email' => (string)$u['email'],
            'access' => $key !== '' ? JC_STAFF_ACCESS[$key]['label'] : '', 'branch' => $branchName, 'is_active' => (int)$u['is_active']];
}
function sfAudit(string $action, int $userId, ?array $old, ?array $new): void {
    try { logActivity($action, 'users', $userId, $old, $new); } catch (Exception $e) { /* the audit log must never break a save */ }
}
/** Active Project Managers other than $uid: there must always be at least one. */
function sfOtherActivePms(Database $db, int $uid): int {
    return (int)$db->query("SELECT COUNT(*) AS n FROM users WHERE role_id = 1 AND is_active = 1 AND user_id != :u")->bind(':u', $uid)->single()['n'];
}
/** The success dialog's line about the setup email (or the link to pass on when email is off). */
function sfMailNote(?array $sent, string $email): array {
    $h = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    if (!$sent) return ['', null];
    if ($sent['sent']) return ["We emailed <strong>{$h}</strong> a link to set their password. It works for 72 hours.", null];
    if ($sent['url']) return ["Email is off, so no link was sent. Share this password setup link with them (it works for 72 hours):", $sent['url']];
    return ["The setup email to <strong>{$h}</strong> couldn't be sent. Use <strong>Resend setup email</strong> from the list in a moment.", null];
}

// ── AJAX ──────────────────────────────────────────────────────────────────────
if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    header('Content-Type: application/json');
    requirePostWithCsrf();
    $action = $_POST['action'] ?? '';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $actor = trim(sfTxt($_SESSION['first_name'] ?? '') . ' ' . sfTxt($_SESSION['last_name'] ?? '')) ?: 'A Project Manager';

    // Is this email free? (live check while typing)
    if ($action === 'check_email') {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { echo json_encode(['success' => true, 'available' => null]); exit; }
        $hit = $db->query("SELECT user_id FROM users WHERE email = :e AND user_id != :x")
                  ->bind(':e', $email)->bind(':x', (int)($_POST['exclude'] ?? 0))->single();
        echo json_encode(['success' => true, 'available' => !$hit]); exit;
    }

    // ADD / EDIT one staff account
    if ($action === 'save_staff') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $old = null;
        if ($uid) {
            $old = $db->query("SELECT user_id, role_id, branch_id, first_name, last_name, email, contact_number, is_active, last_login
                               FROM users WHERE user_id = :u AND role_id IN (1, 2)")->bind(':u', $uid)->single();
            if (!$old) sfFail('That account is no longer on the list. Reload the page.');
        }
        $self = $old && (int)$old['user_id'] === $me;

        $access = (string)($_POST['access'] ?? '');
        if (!isset(JC_STAFF_ACCESS[$access])) sfFail('Choose what they can open.', 'access');
        $roleId = JC_STAFF_ACCESS[$access]['role'];
        $branchId = null;
        $branchName = '';
        if ($roleId === 2) {
            $b = $db->query("SELECT branch_id, branch_name FROM branches WHERE branch_id = :b")->bind(':b', (int)($_POST['branch_id'] ?? 0))->single();
            if (!$b) sfFail('Choose the branch they manage.', 'branch_id');
            $branchId   = (int)$b['branch_id'];
            $branchName = sfTxt($b['branch_name']);
        }

        $first = sfIn('first_name', 50);
        $last  = sfIn('last_name', 50);
        $email = strtolower(sfIn('email', 100));
        if ($first === '') sfFail('Enter their first name.', 'first_name');
        if (!preg_match(JC_STAFF_NAME_RE, $first)) sfFail('Use letters, spaces, hyphens or apostrophes only.', 'first_name');
        if ($last === '') sfFail('Enter their last name.', 'last_name');
        if (!preg_match(JC_STAFF_NAME_RE, $last)) sfFail('Use letters, spaces, hyphens or apostrophes only.', 'last_name');
        if ($email === '') sfFail('Enter their email address.', 'email');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\'"<>&]/', $email)) sfFail('Enter a valid email address, e.g. name@gmail.com.', 'email');
        if ($db->query("SELECT user_id FROM users WHERE email = :e AND user_id != :id")->bind(':e', $email)->bind(':id', $uid)->single()) {
            sfFail('This email already has a JC Fitness account. Use another address.', 'email');
        }
        $mobile = jcStaffMobile(sfIn('mobile', 20));
        if ($mobile === null) sfFail('Enter an 11-digit mobile number starting with 09.', 'mobile');
        $active = $old ? (!empty($_POST['active']) ? 1 : 0) : 1;

        if ($self && ($roleId !== (int)$old['role_id'] || !$active)) {
            sfFail("You can't change your own access or switch off your own account. Another Project Manager can do that.");
        }
        $wasPm   = $old && (int)$old['role_id'] === 1 && (int)$old['is_active'] === 1;
        $staysPm = $roleId === 1 && $active === 1;
        if ($wasPm && !$staysPm && sfOtherActivePms($db, $uid) < 1) {
            sfFail('This is the only active Project Manager. Add another one before changing this account.');
        }

        $invite = false;   // email a setup link after the save
        try {
            $db->beginTransaction();
            if ($old) {
                $db->query("UPDATE users SET first_name = :f, last_name = :l, email = :e, contact_number = :c,
                            role_id = :r, branch_id = :b, is_active = :a WHERE user_id = :u")
                   ->bind(':f', sanitize($first))->bind(':l', sanitize($last))->bind(':e', $email)
                   ->bind(':c', $mobile !== '' ? $mobile : null)->bind(':r', $roleId)->bind(':b', $branchId)
                   ->bind(':a', $active)->bind(':u', $uid)->execute();
                // a fixed email for someone who never got in: the setup link goes to the new address
                $invite = $active && strcasecmp($email, (string)$old['email']) !== 0 && !$old['last_login'];
            } else {
                $uid = jcStaffCreate($db, $roleId, $branchId, ['first' => $first, 'last' => $last, 'email' => $email, 'mobile' => $mobile], $me);
                $invite = true;
            }
            $db->commit();
        } catch (Exception $e) {
            $db->rollback();
            error_log('PM staff save failed: ' . $e->getMessage());
            sfFail('The account could not be saved. Please try again.');
        }

        // After the commit: email, audit and notes can't undo a save that worked
        $sent = $invite ? jcStaffSendSetup($db, $uid, $email, $first, $roleId, $branchName) : null;
        [$mailNote, $setupUrl] = sfMailNote($sent, $email);
        $name  = "$first $last";
        $new   = ['first_name' => $first, 'last_name' => $last, 'email' => $email, 'role_id' => $roleId, 'branch_id' => $branchId, 'is_active' => $active];
        $where = $roleId === 1 ? 'the <strong>Project Manager</strong> portal (every branch)' : 'the <strong>' . $h($branchName) . '</strong> branch portal';

        if (!$old) {
            sfAudit('STAFF_ADD', $uid, null, sfSnap($new, $branchName));
            if ($roleId === 1) jcStaffNotifyPms($db, $me, 'New Project Manager', "{$actor} gave {$name} ({$email}) Project Manager access.", $uid);
            echo json_encode(['success' => true, 'title' => 'Staff account added', 'setup_url' => $setupUrl,
                'message' => '<strong>' . $h($name) . '</strong> can now sign in to ' . $where . '.<br><br>' . $mailNote]);
            exit;
        }

        $oldBranch     = sfBranchName($db, $old['branch_id']);
        $accessChanged = $roleId !== (int)$old['role_id'] || ($roleId === 2 && $branchId !== (int)$old['branch_id']);
        $switchedOff   = (int)$old['is_active'] === 1 && !$active;
        $switchedOn    = (int)$old['is_active'] === 0 && $active;
        sfAudit($switchedOff ? 'STAFF_DEACTIVATE' : ($accessChanged ? 'STAFF_ACCESS_CHANGE' : ($switchedOn ? 'STAFF_ACTIVATE' : 'STAFF_EDIT')),
                $uid, sfSnap($old, $oldBranch), sfSnap($new, $branchName));
        if ($wasPm && !$staysPm) {
            jcStaffNotifyPms($db, $me, 'Project Manager access removed', $switchedOff
                ? "{$actor} switched off {$name}'s Project Manager account."
                : "{$actor} changed {$name} from Project Manager to Branch Manager of {$branchName}.", $uid);
        } elseif (!$wasPm && $staysPm) {
            jcStaffNotifyPms($db, $me, 'New Project Manager', "{$actor} gave {$name} ({$email}) Project Manager access.", $uid);
        }
        if ($self) {   // the sidebar shows the signed-in name from the session
            $_SESSION['first_name'] = sanitize($first);
            $_SESSION['last_name']  = sanitize($last);
            $_SESSION['email']      = $email;
        }

        if ($switchedOff) {
            echo json_encode(['success' => true, 'message' => $h($name) . "’s account is switched off. They can’t sign in and were signed out."]);
        } elseif ($accessChanged && $active) {
            echo json_encode(['success' => true, 'title' => 'Access changed', 'setup_url' => $setupUrl,
                'message' => '<strong>' . $h($name) . '</strong> now signs in to ' . $where . '. If they were signed in, they were signed out and will sign in again.'
                           . ($mailNote !== '' ? '<br><br>' . $mailNote : '')]);
        } elseif ($invite) {
            echo json_encode(['success' => true, 'title' => 'Saved', 'setup_url' => $setupUrl,
                'message' => '<strong>' . $h($name) . '</strong> is saved.<br><br>' . $mailNote]);
        } else {
            echo json_encode(['success' => true, 'message' => $h($name) . ' saved.']);
        }
        exit;
    }

    // RESEND the password setup email to someone who hasn't signed in yet
    if ($action === 'resend_setup') {
        $u = $db->query("SELECT user_id, email, first_name, role_id, branch_id, is_active, last_login FROM users
                         WHERE user_id = :u AND role_id IN (1, 2)")->bind(':u', (int)($_POST['user_id'] ?? 0))->single();
        if (!$u) sfFail('That account is no longer on the list. Reload the page.');
        if (!(int)$u['is_active']) sfFail('This account is switched off. Switch it on first, then resend.');
        if ($u['last_login']) sfFail('They have already signed in. If they forgot their password, they can use Forgot password on the sign-in page.');
        $branchName = sfBranchName($db, $u['branch_id']);
        $sent = jcStaffSendSetup($db, (int)$u['user_id'], (string)$u['email'], sfTxt($u['first_name']), (int)$u['role_id'], $branchName);
        sfAudit('STAFF_RESEND_SETUP', (int)$u['user_id'], null, ['email' => $u['email'], 'sent' => $sent['sent']]);
        if ($sent['sent']) { echo json_encode(['success' => true, 'message' => 'Setup email sent to ' . $h($u['email']) . '.']); exit; }
        if ($sent['url'])  { echo json_encode(['success' => true, 'title' => 'Email is off', 'setup_url' => $sent['url'], 'message' => 'No email was sent. Share this password setup link with them (it works for 72 hours):']); exit; }
        sfFail('The email could not be sent. Please try again in a moment.');
    }

    // SWITCH an account off / on (row menu)
    if ($action === 'set_active') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $on  = !empty($_POST['active']) ? 1 : 0;
        $u = $db->query("SELECT user_id, role_id, branch_id, first_name, last_name, email, is_active FROM users
                         WHERE user_id = :u AND role_id IN (1, 2)")->bind(':u', $uid)->single();
        if (!$u) sfFail('That account is no longer on the list. Reload the page.');
        if ($uid === $me) sfFail("You can't switch off your own account. Another Project Manager can do that.");
        if ((int)$u['is_active'] === $on) { echo json_encode(['success' => true, 'message' => 'Nothing to change.']); exit; }
        if (!$on && (int)$u['role_id'] === 1 && sfOtherActivePms($db, $uid) < 1) sfFail('This is the only active Project Manager. Add another one first.');
        $db->query("UPDATE users SET is_active = :a WHERE user_id = :u")->bind(':a', $on)->bind(':u', $uid)->execute();

        $name = trim(sfTxt($u['first_name']) . ' ' . sfTxt($u['last_name']));
        $branchName = sfBranchName($db, $u['branch_id']);
        sfAudit($on ? 'STAFF_ACTIVATE' : 'STAFF_DEACTIVATE', $uid, sfSnap($u, $branchName), sfSnap(['is_active' => $on] + $u, $branchName));
        if ((int)$u['role_id'] === 1) {
            jcStaffNotifyPms($db, $me, $on ? 'Project Manager account switched on' : 'Project Manager access removed',
                $on ? "{$actor} switched {$name}'s Project Manager account back on." : "{$actor} switched off {$name}'s Project Manager account.", $uid);
        }
        echo json_encode(['success' => true, 'message' => $h($name) . ($on ? ' can sign in again.' : '’s account is switched off. They can’t sign in and were signed out.')]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Unknown action.']); exit;
}

// ── Normal page load ──────────────────────────────────────────────────────────
$branchRows = $db->query("SELECT branch_id, branch_name FROM branches ORDER BY branch_name")->resultSet();
$branches = [];
foreach ($branchRows as $b) $branches[(int)$b['branch_id']] = sfTxt($b['branch_name']);

$rows = [];
foreach ($db->query("SELECT u.user_id, u.first_name, u.last_name, u.email, u.contact_number, u.role_id, u.branch_id,
                            u.is_active, u.last_login, u.created_at, cb.first_name AS by_first, cb.last_name AS by_last
                     FROM users u
                     LEFT JOIN branches b ON b.branch_id = u.branch_id
                     LEFT JOIN users cb ON cb.user_id = u.created_by
                     WHERE u.role_id IN (1, 2)
                     ORDER BY u.role_id, b.branch_name, u.is_active DESC, u.first_name, u.last_name")->resultSet() as $u) {
    $access = jcStaffAccessKey((int)$u['role_id']);
    $bid    = $access === 'branch' && $u['branch_id'] && isset($branches[(int)$u['branch_id']]) ? (int)$u['branch_id'] : null;
    $rows[] = [
        'user_id'          => (int)$u['user_id'],
        'first_name'       => sfTxt($u['first_name']),
        'last_name'        => sfTxt($u['last_name']),
        'email'            => (string)$u['email'],
        'contact_number'   => sfTxt($u['contact_number']),
        'access'           => $access,
        'branch_id'        => $bid,
        'branch_name'      => $bid ? $branches[$bid] : '',
        'is_active'        => (int)$u['is_active'],
        'state'            => !(int)$u['is_active'] ? 'off' : (!$u['last_login'] ? 'pending' : 'active'),
        'last_login'       => $u['last_login'],
        'last_login_label' => $u['last_login'] ? jcDate($u['last_login']) : '',
        'added_label'      => jcDate($u['created_at']),
        'added_by'         => trim(sfTxt($u['by_first']) . ' ' . sfTxt($u['by_last'])),
        'self'             => (int)$u['user_id'] === $me,
    ];
}

$pmActive = $baActive = $pending = $off = 0;
$covered = [];
foreach ($rows as $r) {
    if ($r['is_active'] && $r['access'] === 'pm') $pmActive++;
    if ($r['is_active'] && $r['access'] === 'branch') { $baActive++; if ($r['branch_id']) $covered[$r['branch_id']] = true; }
    if ($r['state'] === 'pending') $pending++;
    if ($r['state'] === 'off') $off++;
}
$uncovered = count($branches) - count($covered);

$sfFilters = '<select class="jc-select" data-jc-filter="access" aria-label="Access"><option value="">All access</option>'
           . '<option value="pm">Project Managers</option><option value="branch">Branch Managers</option></select>';
if ($branches) {
    $sfFilters .= '<select class="jc-select" data-jc-filter="branch" aria-label="Branch"><option value="">All branches</option>';
    foreach ($branches as $id => $bn) $sfFilters .= '<option value="' . $id . '">' . jcE($bn) . '</option>';
    $sfFilters .= '</select>';
}
$sfFilters .= '<select class="jc-select" data-jc-filter="status" aria-label="Status"><option value="">All statuses</option>'
            . '<option value="active">Active</option><option value="pending">Invite pending</option><option value="off">Switched off</option></select>';
?>
<?php /* Live page (assets/js/jc-ui.js): a save refreshes the stat tiles and the table card in place,
         keeping the table's search, filters, sort and page (reload() below). The table card also
         carries every row's data (data-sf-rows) for the form. */ ?>
<div class="jc-page" id="pmStaffPage" data-jc-live="pm-staff" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Staff accounts</h2>
            <p class="jc-page-sub">Who can sign in to the PM and branch portals. Everyone has their own sign-in.</p>
        </div>
        <div class="jc-page-actions">
            <button type="button" class="jc-btn jc-btn--primary" onclick="sfOpenForm(null)"><i class="fa-solid fa-user-plus" aria-hidden="true"></i>Add staff</button>
        </div>
    </div>

    <div class="jc-stat-grid" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-user-shield', 'label' => 'Project Managers', 'value' => number_format($pmActive), 'variant' => 'neutral', 'sub' => 'Every branch']) ?>
        <?= jcStat(['icon' => 'fa-building-user', 'label' => 'Branch Managers', 'value' => number_format($baActive), 'variant' => $uncovered > 0 ? 'warning' : 'neutral',
                    'sub' => $uncovered > 0 ? $uncovered . ' branch' . ($uncovered === 1 ? '' : 'es') . ' without one' : ($branches ? 'Every branch covered' : 'No branches yet')]) ?>
        <?= jcStat(['icon' => 'fa-envelope-open-text', 'label' => 'Invites pending', 'value' => number_format($pending), 'variant' => $pending ? 'info' : 'neutral',
                    'sub' => $pending ? 'Haven’t set a password yet' : 'Everyone has signed in']) ?>
        <?= jcStat(['icon' => 'fa-user-slash', 'label' => 'Switched off', 'value' => number_format($off), 'variant' => 'neutral', 'sub' => 'Can’t sign in']) ?>
    </div>

    <section class="jc-card jc-table-card" data-jc-part="table" data-sf-rows="<?= jcE(json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
        <?= jcTableToolbar(['title' => 'All staff', 'count' => count($rows), 'noun' => 'account', 'placeholder' => 'Search name, email or branch…', 'filters' => $sfFilters]) ?>
        <div class="jc-table-wrap">
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): px = set size, % = share of the rest */ ?>
            <table class="jc-table jc-table--fixed" data-jc-table id="pmStaffTable" data-empty-title="No accounts found" data-empty-icon="fa-id-badge" style="--jc-table-min: 820px">
                <thead><tr>
                    <th style="width:120%">Person</th>
                    <th style="width:100%">Access</th>
                    <th data-priority="mid" style="width:56%">Mobile</th>
                    <th data-priority="mid" style="width:96%">Last sign-in</th>
                    <th class="jc-col-status" style="width:156px">Status</th>
                    <th class="jc-col-actions" style="width:100px"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody>
                <?php if (!$rows): echo jcEmptyRow(6, 'No staff accounts yet', 'Use Add staff to give someone access.', 'fa-id-badge');
                else: foreach ($rows as $r):
                    $id   = $r['user_id'];
                    $name = $r['first_name'] . ' ' . $r['last_name'];
                    $badge = $r['state'] === 'off' ? jcStatusBadge('inactive', 'Switched off') : ($r['state'] === 'pending' ? jcStatusBadge('pending', 'Invite pending') : jcStatusBadge('active', 'Active'));
                    $menu = [];
                    if ($r['state'] === 'pending') $menu[] = ['label' => 'Resend setup email', 'icon' => 'fa-paper-plane', 'attrs' => 'onclick="sfResend(' . $id . ')"'];
                    if (!$r['self']) {
                        if ($menu) $menu[] = 'divider';
                        $menu[] = $r['is_active']
                            ? ['label' => 'Switch off account', 'icon' => 'fa-user-slash', 'danger' => true, 'attrs' => 'onclick="sfSetActive(' . $id . ', 0)"']
                            : ['label' => 'Switch on account', 'icon' => 'fa-user-check', 'attrs' => 'onclick="sfSetActive(' . $id . ', 1)"'];
                    } ?>
                    <tr data-access="<?= $r['access'] ?>" data-branch="<?= $r['branch_id'] ?: 'none' ?>" data-status="<?= $r['state'] ?>">
                        <td><div class="jc-cell-primary">
                            <span class="jc-avatar"><?= jcE(jcInitials($r['first_name'], $r['last_name'])) ?></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($name) ?><?php if ($r['self']): ?><span class="sf-you">You</span><?php endif; ?></div>
                            <div class="jc-cell-sub"><?= jcE($r['email']) ?></div></div>
                        </div></td>
                        <td><?php if ($r['access'] === 'pm'): ?>
                            <div>Project Manager</div><div class="jc-cell-sub">Every branch</div>
                        <?php else: ?>
                            <div>Branch Manager</div><div class="jc-cell-sub"><?= $r['branch_id'] ? jcE($r['branch_name']) : '<span class="sf-warn">No branch, edit to choose one</span>' ?></div>
                        <?php endif; ?></td>
                        <td data-priority="mid" class="jc-nowrap"><?= $r['contact_number'] !== '' ? jcE($r['contact_number']) : '<span class="jc-text-muted">—</span>' ?></td>
                        <td data-priority="mid" data-sort="<?= $r['last_login'] ? strtotime($r['last_login']) : 0 ?>">
                            <div><?= $r['last_login'] ? jcE($r['last_login_label']) : '<span class="jc-text-muted">Never</span>' ?></div>
                            <div class="jc-cell-sub">Added <?= jcE($r['added_label']) ?><?= $r['added_by'] !== '' ? ' by ' . jcE($r['added_by']) : '' ?></div>
                        </td>
                        <td><?= $badge ?></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?= jcIconBtn('fa-pen-to-square', $r['self'] ? 'Edit your details' : 'Edit account', 'onclick="sfOpenForm(' . $id . ')"') ?>
                            <?= $menu ? jcRowMenu($menu) : '<span class="sf-menu-gap" aria-hidden="true"></span>' ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

<style>
/* Staff accounts page (sf-*) */
.sf-you {
    display: inline-block; margin-left: 8px; padding: 1px 8px; border-radius: 999px; vertical-align: 1px;
    font-size: 11px; font-weight: 600; line-height: 18px; background: var(--jc-surface-2); color: var(--jc-muted);
}
.sf-warn { color: var(--jc-warning-text); }
.sf-menu-gap { display: inline-block; width: 32px; flex-shrink: 0; }   /* keeps Edit in line on rows without a menu (your own) */
#sfAccess { grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); }
#sfBranchRow { margin-top: 16px; }
#sfAccessNote, #sfTrainerNote { margin: 16px 0 0; }   /* id: outranks the shared .jc-staff .jc-alert margin */
#sfSelfNote { margin: 0 0 16px; }
#sfActiveRow { margin-top: 16px; }
</style>

<!-- Add / edit staff (moved to <body> by jcAdoptModals) -->
<div class="modal fade" id="sfFormModal" tabindex="-1" aria-hidden="true" aria-labelledby="sfFormTitle">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="sfFormTitle">Add staff</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <form id="sfForm" novalidate autocomplete="off">
        <input type="hidden" name="user_id" id="sfUserId">
        <div class="jc-modal-body">
          <div class="jc-alert" id="sfSelfNote" hidden><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>This is your account. You can update your details here. Only another Project Manager can change your access or switch it off.</div></div>

          <div class="jc-section-title">Access</div>
          <div class="jc-choices" id="sfAccess" role="radiogroup" aria-label="Access">
            <label class="jc-choice"><input type="radio" name="access" value="pm">
              <span class="jc-choice-icon"><i class="fa-solid fa-user-shield" aria-hidden="true"></i></span>
              <span class="jc-choice-text"><span class="jc-choice-title">Project Manager</span><span class="jc-choice-sub"><?= jcE(JC_STAFF_ACCESS['pm']['scope']) ?></span></span></label>
            <label class="jc-choice"><input type="radio" name="access" value="branch">
              <span class="jc-choice-icon"><i class="fa-solid fa-building-user" aria-hidden="true"></i></span>
              <span class="jc-choice-text"><span class="jc-choice-title">Branch Manager</span><span class="jc-choice-sub"><?= jcE(JC_STAFF_ACCESS['branch']['scope']) ?></span></span></label>
            <label class="jc-choice" id="sfTrainerChoice"><input type="radio" name="access" value="trainer">
              <span class="jc-choice-icon"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i></span>
              <span class="jc-choice-text"><span class="jc-choice-title">Trainer</span><span class="jc-choice-sub">Coaches members · has their own app</span></span></label>
          </div>
          <p class="jc-field-error" data-sf-err="access" hidden></p>

          <div class="jc-form-group" id="sfBranchRow" hidden>
            <label class="jc-label" for="sfBranch">Branch <span class="jc-required">*</span></label>
            <select class="jc-input" name="branch_id" id="sfBranch" aria-describedby="sfBranchHelp sfBranchErr">
              <option value="">Choose a branch</option>
              <?php foreach ($branches as $bid => $bn): ?><option value="<?= $bid ?>"><?= jcE($bn) ?></option><?php endforeach; ?>
            </select>
            <p class="jc-help" id="sfBranchHelp"></p>
            <p class="jc-field-error" id="sfBranchErr" data-sf-err="branch_id" hidden></p>
          </div>
          <div class="jc-alert jc-alert--warning" id="sfAccessNote" hidden><i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i><div></div></div>
          <div class="jc-alert" id="sfTrainerNote" hidden><i class="fa-solid fa-dumbbell" aria-hidden="true"></i><div>Trainers have their own form for their expertise and working hours. Continue to open it on the Trainers page.</div></div>

          <div id="sfPerson">
            <hr class="jc-divider">
            <div class="jc-section-title">Person</div>
            <div class="jc-form-grid">
              <div class="jc-form-group">
                <label class="jc-label" for="sfFirst">First name <span class="jc-required">*</span></label>
                <input type="text" class="jc-input" name="first_name" id="sfFirst" maxlength="50" aria-describedby="sfFirstErr">
                <p class="jc-field-error" id="sfFirstErr" data-sf-err="first_name" hidden></p>
              </div>
              <div class="jc-form-group">
                <label class="jc-label" for="sfLast">Last name <span class="jc-required">*</span></label>
                <input type="text" class="jc-input" name="last_name" id="sfLast" maxlength="50" aria-describedby="sfLastErr">
                <p class="jc-field-error" id="sfLastErr" data-sf-err="last_name" hidden></p>
              </div>
              <div class="jc-form-group">
                <label class="jc-label" for="sfEmail">Email <span class="jc-required">*</span></label>
                <input type="email" class="jc-input" name="email" id="sfEmail" maxlength="100" placeholder="name@gmail.com" spellcheck="false" aria-describedby="sfEmailHelp sfEmailErr">
                <p class="jc-help" id="sfEmailHelp"></p>
                <p class="jc-field-error" id="sfEmailErr" data-sf-err="email" hidden></p>
              </div>
              <div class="jc-form-group">
                <label class="jc-label" for="sfMobile">Mobile number</label>
                <input type="tel" class="jc-input" name="mobile" id="sfMobile" inputmode="numeric" autocomplete="off" placeholder="09XXXXXXXXX" aria-describedby="sfMobileErr">
                <p class="jc-field-error" id="sfMobileErr" data-sf-err="mobile" hidden></p>
              </div>
            </div>
            <label class="jc-check" id="sfActiveRow" hidden><input class="form-check-input" type="checkbox" name="active" id="sfActive" value="1">
              <span><strong>Account active</strong><br><span class="jc-help">Switched-off accounts can't sign in.</span></span></label>
          </div>
        </div>
        <div class="jc-modal-footer">
          <span class="jc-modal-footer-note" id="sfFootNote"></span>
          <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="jc-btn jc-btn--primary" id="sfSubmit">Add staff</button>
        </div>
      </form>
    </div>
  </div>
</div>
</div>

<script>
(function () {
'use strict';

var SELF = <?= json_encode($_SERVER['PHP_SELF']) ?>;
var CSRF = <?= json_encode(csrf_token()) ?>;
var page = document.getElementById('pmStaffPage');
var M = page && page.querySelector('#sfFormModal');
if (!M) return;
// This visit's modal; a copy an earlier visit left in <body> is dropped (jcAdoptModals moves this one there next).
Array.prototype.forEach.call(document.querySelectorAll('[id="sfFormModal"]'), function (x) { if (x !== M && !x.classList.contains('show')) x.remove(); });

function q(id) { return M.querySelector('#' + id); }
var esc = jcEsc;
var FORM = q('sfForm');
function ajax(data, cb) {
    var xhr = new XMLHttpRequest();
    xhr.open('POST', SELF);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onload = function () { try { cb(JSON.parse(xhr.responseText)); } catch (e) { cb({ success: false, message: 'Server error. Please try again.' }); } };
    xhr.onerror = function () { cb({ success: false, message: 'Network error. Please try again.' }); };
    var fd = new FormData();
    fd.append('csrf_token', CSRF);
    for (var k in data) fd.append(k, data[k]);
    xhr.send(fd);
}
function reload() {
    if (window.jcLiveRefresh && jcLiveRefresh('pm-staff')) return;
    if (typeof loadContent === 'function') loadContent('staff.php', 'Staff Accounts');
}
// Server messages carry a little HTML (<strong>, <br>); toasts show plain text.
function plain(html) { var d = document.createElement('div'); d.innerHTML = html || ''; return d.textContent; }
/** Success dialog; a setup link (email is off) comes as a field to copy. */
function done(r) {
    var link = r.setup_url ? '<input type="text" class="jc-input" readonly value="' + esc(r.setup_url) + '" onclick="this.select()" style="margin-top:8px">' : '';
    if (r.title) jcAlert({ title: r.title, html: '<p class="jc-dialog-text">' + r.message + '</p>' + link, variant: r.setup_url ? 'warning' : 'success' });
    else jcToast(plain(r.message), 'success');
}

/* ── Rows: carried by the live table card, so they're fresh after every save ── */
function rows() {
    var el = page.querySelector('[data-sf-rows]');
    try { return JSON.parse(el.getAttribute('data-sf-rows')) || []; } catch (e) { return []; }
}
function row(id) { return rows().filter(function (r) { return r.user_id === +id; })[0] || null; }
function fullName(r) { return (r.first_name + ' ' + r.last_name).trim(); }

/* ── Form state ── */
var S = { edit: null, emailTaken: false, emailTimer: 0 };
var FIELD_INPUT = { first_name: 'sfFirst', last_name: 'sfLast', email: 'sfEmail', mobile: 'sfMobile', branch_id: 'sfBranch' };
function fieldErr(field, msg) {
    var p = M.querySelector('[data-sf-err="' + field + '"]'), inp = FIELD_INPUT[field] ? q(FIELD_INPUT[field]) : null;
    if (p) { p.innerHTML = msg ? '<i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>' + esc(msg) : ''; p.hidden = !msg; }
    if (inp) { inp.classList.toggle('is-invalid', !!msg); if (msg) inp.setAttribute('aria-invalid', 'true'); else inp.removeAttribute('aria-invalid'); }
}
function clearErrs() { ['access', 'branch_id', 'first_name', 'last_name', 'email', 'mobile'].forEach(function (f) { fieldErr(f, ''); }); }
['sfFirst', 'sfLast', 'sfMobile'].forEach(function (id) {
    q(id).addEventListener('input', function () { for (var f in FIELD_INPUT) if (FIELD_INPUT[f] === id) fieldErr(f, ''); });
});
function access() { var c = M.querySelector('input[name="access"]:checked'); return c ? c.value : ''; }

/* ── Access: what shows for each choice ── */
function syncAccess() {
    var a = access(), e = S.edit, trainer = a === 'trainer';
    q('sfBranchRow').hidden = a !== 'branch';
    q('sfTrainerNote').hidden = !trainer;
    q('sfPerson').hidden = trainer;
    q('sfSubmit').textContent = trainer ? 'Continue to trainer form' : e ? 'Save changes' : 'Add staff';
    q('sfFootNote').textContent = trainer || e ? '' : 'They get an email to set their own password.';
    fieldErr('access', '');
    branchHelp();
    // changing someone's portal or branch signs them out (Auth::enforceAccountActive)
    var note = q('sfAccessNote'), b = +q('sfBranch').value || null, moved = false;
    if (e && !e.self && a) moved = a !== e.access || (a === 'branch' && b !== e.branch_id && !!b);
    note.hidden = !moved;
    if (moved) note.querySelector('div').textContent = 'Saving changes what ' + e.first_name + ' can open. If they’re signed in, they’re signed out and sign in again into the new portal.';
}
function branchHelp() {
    var h = q('sfBranchHelp'), b = +q('sfBranch').value, self = S.edit ? S.edit.user_id : 0;
    if (!b) { h.textContent = 'They’ll see this branch’s members, payments, sessions and reports.'; return; }
    var team = rows().filter(function (r) { return r.access === 'branch' && r.branch_id === b && r.is_active && r.user_id !== self; }).map(fullName);
    h.textContent = team.length ? 'Also managing this branch: ' + team.join(', ') + '.' : 'No one else manages this branch yet.';
}
M.addEventListener('change', function (e) {
    if (e.target.name === 'access') syncAccess();
    if (e.target.id === 'sfBranch') { fieldErr('branch_id', ''); syncAccess(); }
});

/* ── Mobile: digits only, at most 11 (09XXXXXXXXX); a pasted "+63 917 123 4567" becomes 09171234567 ── */
var PHONE_RE = /^09\d{9}$/;
function phoneDigits(v) {
    var d = String(v || '').replace(/\D/g, '');
    if (/^639\d{9}$/.test(d)) d = '0' + d.slice(2);
    return d.slice(0, 11);
}
q('sfMobile').addEventListener('input', function () {
    var el = this, v = phoneDigits(el.value);
    if (v !== el.value) el.value = v;
});

/* ── Email: format + live "already has an account" check ── */
var EMAIL_RE = /^[^\s@'"<>&]+@[^\s@'"<>&]+\.[^\s@'"<>&]{2,}$/;
function emailHelp() {
    var h = q('sfEmailHelp'), v = q('sfEmail').value.trim().toLowerCase(), e = S.edit;
    if (e && v && v !== String(e.email).toLowerCase()) {
        h.textContent = e.last_login ? 'They’ll sign in with this new email from now on.' : 'We’ll send the setup link to this new address.';
    } else if (e) {
        h.textContent = 'They sign in with this email.';
    } else {
        h.textContent = 'Use their own email, like their Gmail. They’ll sign in with it.';
    }
}
function emailCheck() {
    var v = q('sfEmail').value.trim();
    clearTimeout(S.emailTimer);
    S.emailTaken = false;
    if (!EMAIL_RE.test(v)) return;
    var exclude = S.edit ? S.edit.user_id : 0;
    S.emailTimer = setTimeout(function () {
        ajax({ action: 'check_email', email: v, exclude: exclude }, function (r) {
            if (q('sfEmail').value.trim() !== v || !r.success) return;
            S.emailTaken = r.available === false;
            if (S.emailTaken) fieldErr('email', 'This email already has a JC Fitness account. Use another address.');
        });
    }, 450);
}
q('sfEmail').addEventListener('input', function () { fieldErr('email', ''); emailHelp(); emailCheck(); });

/* ── Open the form (null = add) ── */
window.sfOpenForm = function (id) {
    var r = id ? row(id) : null;
    if (id && !r) { jcToast('That account is no longer on the list. Refreshing…', 'error'); reload(); return; }
    FORM.reset();
    clearErrs();
    clearTimeout(S.emailTimer);
    S.edit = r; S.emailTaken = false;
    q('sfFormTitle').textContent = r ? (r.self ? 'Your account' : 'Edit ' + fullName(r)) : 'Add staff';
    q('sfUserId').value = r ? r.user_id : '';
    q('sfTrainerChoice').hidden = !!r;   // trainers are edited by their branch
    M.querySelectorAll('input[name="access"]').forEach(function (x) { x.disabled = !!(r && r.self); x.checked = !!r && x.value === r.access; });
    q('sfBranch').value = r && r.branch_id ? String(r.branch_id) : '';
    q('sfFirst').value = r ? r.first_name : '';
    q('sfLast').value = r ? r.last_name : '';
    q('sfEmail').value = r ? r.email : '';
    q('sfMobile').value = r ? phoneDigits(r.contact_number) : '';
    q('sfActive').checked = !r || !!r.is_active;
    q('sfActiveRow').hidden = !r || r.self;
    q('sfSelfNote').hidden = !(r && r.self);
    emailHelp();
    syncAccess();
    M._jcDirty = false; M._jcSubmitted = false;
    bootstrap.Modal.getOrCreateInstance(M).show();
};
M.addEventListener('hide.bs.modal', function () { clearTimeout(S.emailTimer); });

/* ── Save ── */
var NAME_RE = /^\p{L}[\p{L}\p{M} .'\-]{0,49}$/u;
function validate() {
    var e = [], a = access();
    if (!a) e.push(['access', 'Choose what they can open.']);
    if (a === 'branch' && !q('sfBranch').value) e.push(['branch_id', 'Choose the branch they manage.']);
    var f = q('sfFirst').value.trim(), l = q('sfLast').value.trim(), m = q('sfEmail').value.trim(), c = q('sfMobile').value.trim();
    if (!f) e.push(['first_name', 'Enter their first name.']); else if (!NAME_RE.test(f)) e.push(['first_name', 'Use letters, spaces, hyphens or apostrophes only.']);
    if (!l) e.push(['last_name', 'Enter their last name.']); else if (!NAME_RE.test(l)) e.push(['last_name', 'Use letters, spaces, hyphens or apostrophes only.']);
    if (!m) e.push(['email', 'Enter their email address.']);
    else if (!EMAIL_RE.test(m)) e.push(['email', 'Enter a valid email address, e.g. name@gmail.com.']);
    else if (S.emailTaken) e.push(['email', 'This email already has a JC Fitness account. Use another address.']);
    if (c && !PHONE_RE.test(c)) e.push(['mobile', 'Enter an 11-digit mobile number starting with 09.']);
    return e;
}
FORM.addEventListener('submit', function (ev) {
    ev.preventDefault();
    clearErrs();
    if (access() === 'trainer') {   // the trainer wizard lives on the Trainers page
        M._jcDirty = false;
        M.addEventListener('hidden.bs.modal', function go() {
            M.removeEventListener('hidden.bs.modal', go);
            if (typeof loadContent === 'function') loadContent('trainers.php?add=1', 'Trainers');
        });
        bootstrap.Modal.getOrCreateInstance(M).hide();
        return;
    }
    var errs = validate();
    if (errs.length) {
        errs.forEach(function (x) { fieldErr(x[0], x[1]); });
        var first = FIELD_INPUT[errs[0][0]] ? q(FIELD_INPUT[errs[0][0]]) : M.querySelector('input[name="access"]');
        if (first) first.focus();
        M._jcSubmitted = false;   // still editing: closing should still ask before discarding
        return;
    }
    var d = {
        action: 'save_staff', user_id: q('sfUserId').value, access: access(), branch_id: q('sfBranch').value,
        first_name: q('sfFirst').value.trim(), last_name: q('sfLast').value.trim(),
        email: q('sfEmail').value.trim(), mobile: q('sfMobile').value.trim()
    };
    if (S.edit && (S.edit.self || q('sfActive').checked)) d.active = 1;
    var btn = q('sfSubmit');
    jcBtnLoading(btn, true);
    ajax(d, function (r) {
        jcBtnLoading(btn, false);
        if (!r.success) {
            M._jcSubmitted = false;
            if (r.field && (FIELD_INPUT[r.field] || r.field === 'access')) { fieldErr(r.field, plain(r.message)); if (FIELD_INPUT[r.field]) q(FIELD_INPUT[r.field]).focus(); }
            else jcAlert({ title: 'Not saved', text: plain(r.message), variant: 'warning' });
            return;
        }
        M._jcDirty = false;
        bootstrap.Modal.getOrCreateInstance(M).hide();
        done(r);
        reload();
    });
});

/* ── Row menu: resend the setup email · switch an account off / on ── */
window.sfResend = function (id) {
    var r = row(id); if (!r) { reload(); return; }
    ajax({ action: 'resend_setup', user_id: id }, function (res) {
        if (!res.success) { jcAlert({ title: 'Not sent', text: plain(res.message), variant: 'warning' }); return; }
        done(res);
    });
};
window.sfSetActive = function (id, on) {
    var r = row(id); if (!r) { reload(); return; }
    var pm = r.access === 'pm';
    jcConfirm(on ? {
        title: 'Switch on ' + fullName(r) + '’s account?',
        text: 'They can sign in again with their email and password' + (pm ? ', with Project Manager access to every branch.' : (r.branch_name ? ' to the ' + r.branch_name + ' portal.' : '.')),
        confirmText: 'Switch on', variant: 'info', icon: 'fa-user-check'
    } : {
        title: 'Switch off ' + fullName(r) + '’s account?',
        text: 'They are signed out and can’t sign in until the account is switched back on. Their history stays.',
        confirmText: 'Switch off', variant: 'danger', icon: 'fa-user-slash'
    }).then(function (ok) {
        if (!ok) return;
        ajax({ action: 'set_active', user_id: id, active: on ? 1 : '' }, function (res) {
            if (!res.success) { jcAlert({ title: 'Not changed', text: plain(res.message), variant: 'warning' }); return; }
            jcToast(plain(res.message), 'success');
            reload();
        });
    });
};
})();
</script>
