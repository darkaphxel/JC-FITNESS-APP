<?php
// ============================================
// PROJECT MANAGER - BRANCHES
// Every branch together with its branch manager (the role_id 2 account that
// runs it). A branch is added with its manager; editing a branch also edits,
// replaces or re-invites the manager. This replaced the separate Branch
// Admins page (admins.php now just shows this page).
// Location list, naming rule and schema: includes/branch_helpers.php.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/branch_helpers.php';
require_once '../includes/staff_accounts.php';   // account creation + setup email, shared with Staff accounts

// Ensure $auth is defined (included file may expose an Auth class/instance)
if (!isset($auth)) {
    if (class_exists('Auth') && method_exists('Auth', 'getInstance')) {
        $auth = Auth::getInstance();
    } elseif (class_exists('Auth')) {
        $auth = new Auth();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Authentication service unavailable.');
    }
}

$auth->requireRole(['project_manager']);
// Ensure $session is defined (included file may expose a Session class/instance)
if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        $session = new Session();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Session service unavailable.');
    }
}

$db       = Database::getInstance();
$schemaOk = jcBranchEnsureSchema();

// ── Helpers ───────────────────────────────────────────────────────────────────
/** Stored text as plain text: rows saved through sanitize() are HTML-encoded. */
function bmTxt($s): string { return html_entity_decode((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }
/** Two branch names are "the same" when they match ignoring case, accents and punctuation (same rule as norm() in the JS). */
function bmNameKey(string $s): string { return trim(preg_replace('/[^a-z0-9]+/', ' ', jcPhKey($s))); }

function bmFail(string $msg, string $field = ''): void {
    echo json_encode(['success' => false, 'message' => $msg] + ($field !== '' ? ['field' => $field] : []));
    exit;
}
/** A posted text field: trimmed, tags stripped, at most $max characters. */
function bmIn(string $k, int $max = 255): string {
    return mb_substr(trim(strip_tags((string)($_POST[$k] ?? ''))), 0, $max);
}
/**
 * Branch phone + manager mobile: '' → '', a PH mobile in any common form (spaces, +63) → 09XXXXXXXXX,
 * anything else → null. Same 11-digit rule as every phone in the app (registration_rules.php JC_PHONE_REGEX).
 */
function bmMobile(string $s): ?string { return jcStaffMobile($s); }
/** The posted manager fields, checked. $selfId = the account being edited (its own email is fine). */
function bmManagerInput(Database $db, int $selfId): array {
    $first = preg_replace('/\s+/u', ' ', bmIn('mgr_first', 50));
    $last  = preg_replace('/\s+/u', ' ', bmIn('mgr_last', 50));
    $email = strtolower(bmIn('mgr_email', 100));
    if ($first === '') bmFail("Enter the manager's first name.", 'mgr_first');
    if ($last === '')  bmFail("Enter the manager's last name.", 'mgr_last');
    if ($email === '') bmFail("Enter the manager's email address.", 'mgr_email');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\'"<>&]/', $email)) bmFail('Enter a valid email address, e.g. name@gmail.com.', 'mgr_email');
    if ($db->query("SELECT user_id FROM users WHERE email = :e AND user_id != :id")->bind(':e', $email)->bind(':id', $selfId)->single()) {
        bmFail('This email already has a JC Fitness account. Use another address.', 'mgr_email');
    }
    $mobile = bmMobile(bmIn('mgr_contact', 20));
    if ($mobile === null) bmFail('Enter an 11-digit mobile number starting with 09.', 'mgr_contact');
    return ['first' => $first, 'last' => $last, 'email' => $email, 'mobile' => $mobile];
}
function bmCreateManager(Database $db, array $m, int $branchId, $createdBy): int {
    return jcStaffCreate($db, 2, $branchId, $m, $createdBy);
}
/**
 * Emails a manager the link to set their password (new account, or a re-send).
 * Returns false when it couldn't be sent (e.g. email is off in Settings) — the account itself is fine;
 * Staff accounts › Resend setup email then shows the link to pass on.
 */
function bmSendSetup(Database $db, int $userId, string $email, string $first, string $branchName): bool {
    return jcStaffSendSetup($db, $userId, $email, $first, 2, $branchName)['sent'];
}
function bmAudit(string $action, string $table, int $id): void {
    try { logActivity($action, $table, $id); } catch (Exception $e) { /* the audit log must never break a save */ }
}
/**
 * Managers (role 2) by branch id: active accounts first, the longest-serving one first — that's
 * "the" manager the table and the form show. A branch can have several (Staff accounts adds more);
 * after a Replace, the old account is switched off, so the new one leads.
 */
function bmManagersByBranch(Database $db): array {
    $by = [];
    foreach ($db->query("SELECT user_id, branch_id, first_name, last_name, email, contact_number, is_active, last_login
                         FROM users WHERE role_id = 2 AND branch_id IS NOT NULL
                         ORDER BY is_active DESC, created_at ASC, user_id ASC")->resultSet() as $m) {
        $by[(int)$m['branch_id']][] = $m;
    }
    return $by;
}
/** One branch as the page's JS uses it (table, view, edit). Older rows get province/region from their city. */
function bmRowData(array $b, array $mgrs): array {
    $city     = bmTxt($b['city']);
    $province = bmTxt($b['province'] ?? '');
    $region   = bmTxt($b['region'] ?? '');
    if ($region === '' && $city !== '' && ($place = jcPhFindPlace($city, $province))) {
        $province = $place['province'];
        $region   = $place['region'];
    }
    $name = bmTxt($b['branch_name']);
    return [
        'branch_id'      => (int)$b['branch_id'],
        'branch_name'    => $name,
        'branch_code'    => bmTxt($b['branch_code']),
        'area'           => jcBranchArea($name, $city),
        'city'           => $city,
        'province'       => $province,
        'region'         => $region,
        'address'        => bmTxt($b['address']),
        'contact_number' => bmTxt($b['contact_number']),
        'email'          => bmTxt($b['email']),
        'trainers'       => (int)$b['trainers'],
        'members'        => (int)$b['members'],
        'managers'       => array_map(fn($m) => [
            'user_id'          => (int)$m['user_id'],
            'first_name'       => bmTxt($m['first_name']),
            'last_name'        => bmTxt($m['last_name']),
            'email'            => (string)$m['email'],
            'contact_number'   => bmTxt($m['contact_number']),
            'is_active'        => (int)$m['is_active'],
            'last_login'       => $m['last_login'],
            'last_login_label' => $m['last_login'] ? jcDate($m['last_login']) : '',
        ], $mgrs),
    ];
}

// ── Handle AJAX requests ──────────────────────────────────────────────────────
if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    header('Content-Type: application/json');
    requirePostWithCsrf();
    $action = $_POST['action'] ?? '';

    // Is this email free for a manager account? (live check while typing)
    if ($action === 'check_email') {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { echo json_encode(['success' => true, 'available' => null]); exit; }
        $hit = $db->query("SELECT user_id FROM users WHERE email = :e AND user_id != :x")
                  ->bind(':e', $email)->bind(':x', (int)($_POST['exclude'] ?? 0))->single();
        echo json_encode(['success' => true, 'available' => !$hit]); exit;
    }

    // ADD / EDIT — the branch and its manager in one save
    if ($action === 'add_branch' || $action === 'edit_branch') {
        if (!$schemaOk) bmFail('The database needs an update first: run migrations/2026_10_branch_location.sql.');
        $edit      = $action === 'edit_branch';
        $branch_id = $edit ? (int)($_POST['branch_id'] ?? 0) : 0;
        if ($edit && !$db->query("SELECT branch_id FROM branches WHERE branch_id = :id")->bind(':id', $branch_id)->single()) {
            bmFail('This branch no longer exists. Reload the page.');
        }

        // Branch: city from the list → name "JC Fitness <city> [area]"
        $place = jcPhFindPlace(bmIn('city', 100), bmIn('province', 100));
        if (!$place) bmFail('Choose the city or municipality from the list.', 'city');
        $area = preg_replace('/\s+/u', ' ', bmIn('area', 40));
        if ($area !== '' && !preg_match('/^[\p{L}\p{N} .\-&\'()\/#]+$/u', $area)) bmFail("Use letters, numbers, spaces and . - & ' ( ) / # only.", 'area');
        $name = jcBranchName($place['city'], $area);
        if (mb_strlen(sanitize($name)) > 100) bmFail('That name is too long — shorten the area or landmark.', 'area');   // stored encoded, VARCHAR(100)
        foreach ($db->query("SELECT branch_id, branch_name FROM branches")->resultSet() as $o) {
            if ((int)$o['branch_id'] !== $branch_id && bmNameKey(bmTxt($o['branch_name'])) === bmNameKey($name)) {
                bmFail("“{$name}” is already used by another branch. Add an area or landmark to tell them apart.", 'area');
            }
        }
        $code = strtoupper(bmIn('branch_code', 20));
        if (!preg_match('/^[A-Z0-9-]{2,20}$/', $code)) bmFail('Use 2–20 letters, numbers or dashes.', 'branch_code');
        if ($db->query("SELECT branch_id FROM branches WHERE branch_code = :c AND branch_id != :id")->bind(':c', $code)->bind(':id', $branch_id)->single()) {
            bmFail("Code {$code} is already used by another branch.", 'branch_code');
        }
        $address = bmIn('address', 255);
        $phone   = bmMobile(bmIn('contact_number', 20));   // optional; 11 digits starting with 09 when given
        if ($phone === null) bmFail('Enter an 11-digit number starting with 09.', 'contact_number');
        $bEmail  = strtolower(bmIn('email', 100));
        if ($bEmail !== '' && !filter_var($bEmail, FILTER_VALIDATE_EMAIL)) bmFail('Enter a valid email address.', 'email');

        // Manager. Add: always a new one. Edit: keep (edit the current one), replace
        // (new person, the old account is switched off) or new (branch had none — optional).
        $mode = $edit ? (string)($_POST['mgr_mode'] ?? '') : 'new';
        if (!in_array($mode, ['keep', 'replace', 'new'], true)) bmFail('Something went wrong with the manager section. Reload the page.');
        $old = null;
        if ($mode !== 'new') {
            $old = $db->query("SELECT user_id, email, first_name, last_name, is_active, last_login FROM users
                               WHERE user_id = :u AND role_id = 2 AND branch_id = :b")
                      ->bind(':u', (int)($_POST['mgr_id'] ?? 0))->bind(':b', $branch_id)->single();
            if (!$old) bmFail('That manager is no longer on this branch. Reload the page.');
        }
        $anyMgr = false;
        foreach (['mgr_first', 'mgr_last', 'mgr_email', 'mgr_contact'] as $k) $anyMgr = $anyMgr || bmIn($k) !== '';
        $mgr = ($mode !== 'new' || !$edit || $anyMgr) ? bmManagerInput($db, $mode === 'keep' ? (int)$old['user_id'] : 0) : null;
        $active = $mode === 'keep' ? (!empty($_POST['mgr_active']) ? 1 : 0) : 1;

        $invite = null;   // [user_id, email, first name] to email a setup link after the save
        try {
            $db->beginTransaction();
            if ($edit) {
                $db->query("UPDATE branches SET branch_name = :name, branch_code = :code, address = :address, city = :city,
                            province = :province, region = :region, contact_number = :contact, email = :email WHERE branch_id = :id")
                   ->bind(':id', $branch_id);
            } else {
                $db->query("INSERT INTO branches (branch_name, branch_code, address, city, province, region, contact_number, email)
                            VALUES (:name, :code, :address, :city, :province, :region, :contact, :email)");
            }
            $db->bind(':name', sanitize($name))->bind(':code', $code)->bind(':address', sanitize($address))
               ->bind(':city', $place['city'])->bind(':province', $place['province'])->bind(':region', $place['region'])
               ->bind(':contact', $phone)->bind(':email', $bEmail)->execute();
            if (!$edit) $branch_id = (int)$db->lastInsertId();

            if ($mode === 'keep') {
                $db->query("UPDATE users SET first_name = :f, last_name = :l, email = :e, contact_number = :c, is_active = :a WHERE user_id = :u")
                   ->bind(':f', sanitize($mgr['first']))->bind(':l', sanitize($mgr['last']))->bind(':e', $mgr['email'])
                   ->bind(':c', $mgr['mobile'] !== '' ? $mgr['mobile'] : null)->bind(':a', $active)->bind(':u', (int)$old['user_id'])->execute();
                // a fixed email for someone who never got in: the setup link goes to the new address
                if ($active && strcasecmp($mgr['email'], $old['email']) !== 0 && !$old['last_login']) {
                    $invite = [(int)$old['user_id'], $mgr['email'], $mgr['first']];
                }
            } elseif ($mgr) {
                if ($mode === 'replace') {
                    $db->query("UPDATE users SET is_active = 0 WHERE user_id = :u")->bind(':u', (int)$old['user_id'])->execute();
                }
                $invite = [bmCreateManager($db, $mgr, $branch_id, $session->getUserId()), $mgr['email'], $mgr['first']];
            }
            $db->commit();
        } catch (Exception $e) {
            $db->rollback();
            error_log('PM branches save failed: ' . $e->getMessage());
            bmFail('The branch could not be saved. Please try again.');
        }

        // After the commit: email + audit can't undo a save that worked
        $sent = $invite ? bmSendSetup($db, $invite[0], $invite[1], $invite[2], $name) : null;
        bmAudit($edit ? 'EDIT_BRANCH' : 'ADD_BRANCH', 'branches', $branch_id);
        if ($mode === 'replace') bmAudit('REPLACE_BRANCH_MANAGER', 'users', (int)$old['user_id']);

        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $who = $mgr ? '<strong>' . $h($mgr['first'] . ' ' . $mgr['last']) . '</strong> at <strong>' . $h($mgr['email']) . '</strong>' : '';
        $mailNote = $sent === false
            ? "The setup email to {$who} couldn't be sent — open the branch and use <strong>Resend setup email</strong>."
            : "We emailed {$who} a link to set their password. It works for 72 hours.";
        if (!$edit) {
            echo json_encode(['success' => true, 'title' => 'Branch created',
                'message' => '<strong>' . $h($name) . '</strong> is set up.<br><br>' . $mailNote]);
        } elseif ($invite && $mode !== 'keep') {
            $was = $mode === 'replace' ? ' ' . $h(bmTxt($old['first_name']) . ' ' . bmTxt($old['last_name'])) . "'s account is switched off; their history stays." : '';
            echo json_encode(['success' => true, 'title' => 'New manager added',
                'message' => '<strong>' . $h($name) . '</strong> is saved.' . $was . '<br><br>' . $mailNote]);
        } else {
            echo json_encode(['success' => true, 'message' => $name . ' saved.'
                . ($invite ? ($sent ? " The setup link went to {$mgr['email']}." : ' The setup email could not be sent — try Resend setup email.') : '')]);
        }
        exit;
    }

    // RESEND the password setup email to a manager who hasn't signed in
    if ($action === 'resend_setup') {
        $u = $db->query("SELECT u.user_id, u.email, u.first_name, u.is_active, b.branch_name
                         FROM users u JOIN branches b ON b.branch_id = u.branch_id
                         WHERE u.user_id = :u AND u.role_id = 2")->bind(':u', (int)($_POST['user_id'] ?? 0))->single();
        if (!$u) bmFail('That manager account no longer exists. Reload the page.');
        if (!(int)$u['is_active']) bmFail('This account is switched off. Turn it on first, then resend.');
        if (!bmSendSetup($db, (int)$u['user_id'], $u['email'], bmTxt($u['first_name']), bmTxt($u['branch_name']))) {
            bmFail('The email could not be sent. Please try again in a moment.');
        }
        bmAudit('RESEND_MANAGER_SETUP', 'users', (int)$u['user_id']);
        echo json_encode(['success' => true, 'message' => 'Setup email sent to ' . $u['email'] . '.']); exit;
    }

    // DELETE
    if ($action === 'delete_branch') {
        $branch_id = (int)($_POST['branch_id'] ?? 0);
        if (!$branch_id) { echo json_encode(['success' => false, 'message' => 'Invalid branch ID.']); exit; }
        $in_use = $db->query("SELECT COUNT(*) as cnt FROM users WHERE branch_id=:id AND role_id != 2")
                     ->bind(':id', $branch_id)->single();
        if ($in_use['cnt'] > 0) {
            echo json_encode(['success' => false, 'message' => "Cannot delete this branch — it still has {$in_use['cnt']} member(s) or trainer(s) assigned. Please reassign or remove them first."]); exit;
        }
        try {
            $db->beginTransaction();
            $db->query("DELETE FROM users WHERE branch_id=:id AND role_id=2")->bind(':id', $branch_id)->execute();
            $db->query("DELETE FROM branches WHERE branch_id=:id")->bind(':id', $branch_id)->execute();
            $db->commit();
            bmAudit('DELETE_BRANCH', 'branches', $branch_id);
            echo json_encode(['success' => true, 'message' => 'Branch deleted successfully.', 'branch_id' => $branch_id]);
        } catch (Exception $e) {
            $db->rollback();
            echo json_encode(['success' => false, 'message' => 'Failed to delete branch: ' . $e->getMessage()]);
        }
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Unknown action.']); exit;
}

// ── Normal page load ──────────────────────────────────────────────────────────
// "members" is deliberately a subquery against the members table itself,
// not COUNT(DISTINCT CASE WHEN u.role_id=4...) off an is_active=1 users
// join — that variant counted enabled user ACCOUNTS, not actual member
// records, so it silently excluded any member whose account happened to be
// disabled (985 vs. the real 1000) while including Expired/Pending/Inactive
// members whose account was still enabled. This now matches every other
// "Total Members" figure in the app.
$branchRows = $db->query(
    "SELECT b.*,
     (SELECT COUNT(*) FROM users t WHERE t.branch_id = b.branch_id AND t.role_id = 3 AND t.is_active = 1) as trainers,
     (SELECT COUNT(*) FROM members m JOIN users mu ON m.user_id = mu.user_id WHERE mu.branch_id = b.branch_id AND m.membership_status != 'Pending') as members
     FROM branches b ORDER BY b.branch_name"
)->resultSet();
$mgrsBy = bmManagersByBranch($db);
$rows = [];
foreach ($branchRows as $b) $rows[] = bmRowData($b, $mgrsBy[(int)$b['branch_id']] ?? []);

$total_branches = count($rows);
$total_members  = array_sum(array_column($rows, 'members'));
$total_trainers = array_sum(array_column($rows, 'trainers'));
$active_mgrs    = 0;
$uncovered      = 0;   // branches with no active manager
foreach ($rows as $r) {
    $n = count(array_filter($r['managers'], fn($m) => $m['is_active']));
    $active_mgrs += $n;
    if (!$n) $uncovered++;
}
$regions = array_values(array_unique(array_filter(array_column($rows, 'region'))));
sort($regions);

$bmFilters = '';
if (count($regions) > 1) {
    $bmFilters = '<select class="jc-select" data-jc-filter="region" aria-label="Region"><option value="">All regions</option>';
    foreach ($regions as $rg) $bmFilters .= '<option value="' . jcE($rg) . '">' . jcE($rg) . '</option>';
    $bmFilters .= '</select>';
}
$locUrl = '../assets/data/ph_locations.json?v=' . (int)@filemtime(__DIR__ . '/../assets/data/ph_locations.json');
?>
<?php /* Live page (assets/js/jc-ui.js): a save refreshes the stat tiles and the table card in place,
         keeping the table's search, filter, sort and page (reload() below). The table card also
         carries every row's data (data-bm-rows) for the view / edit modals and the name check. */ ?>
<div class="jc-page" data-jc-live="pm-branches" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Branches</h2>
            <p class="jc-page-sub">Gym branches with their managers, trainers and members</p>
        </div>
        <div class="jc-page-actions">
            <button type="button" class="jc-btn jc-btn--primary" id="addBranchBtn" onclick="bmOpenForm(null)"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add branch</button>
        </div>
    </div>

    <?php if (!$schemaOk): ?>
    <div class="jc-alert jc-alert--warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div>The database needs an update before branches can be saved: run <code>migrations/2026_10_branch_location.sql</code>.</div></div>
    <?php endif; ?>

    <div class="jc-stat-grid" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-building', 'label' => 'Branches', 'value' => number_format($total_branches), 'variant' => 'neutral',
                    'sub' => $regions ? 'Across ' . count($regions) . ' region' . (count($regions) === 1 ? '' : 's') : 'All locations']) ?>
        <?= jcStat(['icon' => 'fa-users', 'label' => 'Members', 'value' => number_format($total_members), 'variant' => 'info', 'sub' => 'Approved members']) ?>
        <?= jcStat(['icon' => 'fa-dumbbell', 'label' => 'Trainers', 'value' => number_format($total_trainers), 'variant' => 'neutral', 'sub' => 'Active accounts']) ?>
        <?= jcStat(['icon' => 'fa-user-tie', 'label' => 'Branch managers', 'value' => number_format($active_mgrs), 'variant' => $uncovered ? 'warning' : 'neutral',
                    'sub' => $uncovered ? $uncovered . ' branch' . ($uncovered === 1 ? '' : 'es') . ' without one' : 'Every branch covered']) ?>
    </div>

    <section class="jc-card jc-table-card" data-jc-part="table" data-bm-rows="<?= jcE(json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
        <?= jcTableToolbar(['title' => 'All branches', 'count' => $total_branches, 'noun' => 'branch', 'nouns' => 'branches',
                            'placeholder' => 'Search branch or manager…', 'filters' => $bmFilters]) ?>
        <div class="jc-table-wrap">
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): px = set size, % = share of the rest */ ?>
            <table class="jc-table jc-table--fixed" data-jc-table id="pmBranchesTable" data-empty-title="No branches found" data-empty-icon="fa-building" style="--jc-table-min: 860px">
                <thead><tr>
                    <th style="width:100%">Branch</th>
                    <th style="width:90%">Location</th>
                    <th style="width:110%">Manager</th>
                    <th data-priority="mid" style="width:80%">Contact</th>
                    <th class="jc-num" data-priority="low" style="width:104px">Trainers</th>
                    <th class="jc-num" style="width:104px">Members</th>
                    <th class="jc-col-actions jc-col-actions--3"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody>
                <?php if (!$rows): echo jcEmptyRow(7, 'No branches yet', 'Add a branch to create your first gym location.', 'fa-building');
                else: foreach ($rows as $r):
                    $id  = $r['branch_id'];
                    $mgr = $r['managers'][0] ?? null;
                    $moreMgrs = count(array_filter($r['managers'], fn($m) => $m['is_active'])) - ($mgr && $mgr['is_active'] ? 1 : 0);
                    $where = $r['city'] !== '' ? $r['city'] . ($r['province'] !== '' ? ', ' . $r['province'] : '') : ''; ?>
                    <tr data-region="<?= jcE($r['region'] ?: 'none') ?>">
                        <td><div class="jc-cell-name"><?= jcE($r['branch_name']) ?></div><div class="jc-cell-sub"><?= jcE($r['branch_code']) ?></div></td>
                        <td><div><?= $where !== '' ? jcE($where) : '<span class="jc-text-muted">—</span>' ?></div><?php if ($r['region'] !== ''): ?><div class="jc-cell-sub"><?= jcE($r['region']) ?></div><?php endif; ?></td>
                        <td><?php if (!$mgr): ?>
                            <span class="bm-nomgr"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>No manager</span>
                        <?php else:
                            $state = !$mgr['is_active'] ? 'Inactive' : (!$mgr['last_login'] ? 'Invite pending' : ''); ?>
                            <div class="jc-cell-primary">
                                <span class="jc-avatar"><?= jcE(jcInitials($mgr['first_name'], $mgr['last_name'])) ?></span>
                                <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($mgr['first_name'] . ' ' . $mgr['last_name']) ?><?php if ($moreMgrs > 0): ?><span class="bm-more" title="<?= $moreMgrs ?> more branch manager<?= $moreMgrs === 1 ? '' : 's' ?>">+<?= $moreMgrs ?></span><?php endif; ?></div>
                                <div class="jc-cell-sub"><?php if ($state): ?><span class="<?= $mgr['is_active'] ? 'bm-state-pending' : 'bm-state-off' ?>"><?= jcE($state) ?></span> · <?php endif; ?><?= jcE($mgr['email']) ?></div></div>
                            </div>
                        <?php endif; ?></td>
                        <td data-priority="mid"><div class="jc-nowrap"><?= jcE($r['contact_number'] ?: '—') ?></div><div class="jc-cell-sub"><?= jcE($r['email']) ?></div></td>
                        <td class="jc-num" data-priority="low"><?= $r['trainers'] ?></td>
                        <td class="jc-num"><?= number_format($r['members']) ?></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?= jcIconBtn('fa-eye', 'View branch', 'onclick="bmView(' . $id . ')"') ?>
                            <?= jcIconBtn('fa-pen-to-square', 'Edit branch', 'onclick="bmOpenForm(' . $id . ')"') ?>
                            <?= jcIconBtn('fa-trash-can', 'Delete branch', 'onclick="bmDelete(' . $id . ')"') ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<style>
/* Branches page (bm-*): city picker, branch-name preview, manager panel */
.bm-optional-tag { font-weight: 400; color: var(--jc-muted); }
/* Region → Province → City in one row (stacked on phones) */
.bm-loc { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr) minmax(0, 1fr); gap: 16px; }
@media (max-width: 575.98px) { .bm-loc { grid-template-columns: minmax(0, 1fr); } }
.bm-combo { position: relative; }
.bm-combo > .jc-input { padding-right: 38px; text-overflow: ellipsis; }
.bm-combo-btn {
    position: absolute; top: 0; right: 0; width: 38px; height: 40px; padding: 0;
    display: inline-flex; align-items: center; justify-content: center;
    border: 0; background: none; color: var(--jc-muted); font-size: 12px; cursor: pointer;
}
.bm-combo-btn i { transition: transform var(--jc-ease); }
.bm-combo.is-open .bm-combo-btn i { transform: rotate(180deg); }
/* a list may be wider than its field (names + province · region on one line); the last column's
   list opens leftwards so it stays inside the dialog */
.bm-combo-list {
    position: absolute; z-index: 30; left: 0; right: auto; top: calc(100% + 4px);
    min-width: 100%; width: max-content; max-width: 340px;
    max-height: 288px; overflow-y: auto; margin: 0; padding: 4px; list-style: none;
    background: var(--jc-surface); border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm);
    box-shadow: var(--jc-shadow-float); scrollbar-width: thin;
}
.bm-combo-list[hidden] { display: none; }
#bmPlaceList { left: auto; right: 0; }
.bm-opt {
    display: flex; align-items: center; justify-content: space-between; gap: 12px;
    padding: 8px 10px; border-radius: 6px; cursor: pointer; font-size: var(--jc-fs-body); line-height: 1.35;
}
.bm-opt.is-active { background: var(--jc-surface-2); }
.bm-opt-name { flex: 0 0 auto; white-space: nowrap; color: var(--jc-text); font-weight: 500; }
.bm-opt[aria-selected="true"] .bm-opt-name { color: var(--jc-brand-text); font-weight: 600; }
.bm-opt-meta { flex: 0 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.bm-opt-group {
    padding: 10px 10px 4px; font-size: 11px; font-weight: 600; letter-spacing: .04em;
    text-transform: uppercase; color: var(--jc-faint);
}
.bm-opt-group:first-child { padding-top: 6px; }
.bm-combo-note { padding: 12px 10px; font-size: var(--jc-fs-sm); color: var(--jc-muted); line-height: 1.45; }
.bm-name {
    display: flex; align-items: center; gap: 12px; padding: 12px 14px;
    border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm); background: var(--jc-surface-2);
    transition: border-color var(--jc-ease), background-color var(--jc-ease);
}
.bm-name-icon {
    width: 36px; height: 36px; flex-shrink: 0; border-radius: 50%;
    display: inline-flex; align-items: center; justify-content: center;
    background: var(--jc-brand-tint); color: var(--jc-brand-text); font-size: 15px;
}
.bm-name-text { min-width: 0; }
.bm-name-label { font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.bm-name-value { font-size: 16px; font-weight: 600; line-height: 1.35; color: var(--jc-text); overflow-wrap: anywhere; }
.bm-name-value .is-empty { color: var(--jc-faint); font-weight: 400; font-style: italic; }
.bm-name.is-taken { border-color: var(--jc-warning); background: var(--jc-warning-tint); }
.bm-name.is-taken .bm-name-icon { background: var(--jc-warning-tint); color: var(--jc-warning-text); }
.jc-help.is-warning { color: var(--jc-warning-text); }
.bm-mgr {
    display: flex; align-items: center; gap: 12px; margin-bottom: 16px; padding: 12px 14px;
    border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm);
}
.bm-mgr .jc-avatar { width: 40px; height: 40px; background: var(--jc-brand-tint); color: var(--jc-brand-text); font-size: 13px; }
.bm-mgr-text { flex: 1 1 auto; min-width: 0; }
.bm-mgr-name { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-weight: 600; color: var(--jc-text); }
.bm-mgr-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; }
@media (max-width: 575.98px) {
    .bm-mgr { flex-wrap: wrap; }
    .bm-mgr-actions { width: 100%; justify-content: flex-start; }
}
#bmMgrState .bm-mgr-note { margin: 0 0 16px; }   /* id: outranks the shared .jc-staff .jc-alert margin */
.bm-link { padding: 0; border: 0; background: none; color: var(--jc-brand-text); font: inherit; font-weight: 600; text-decoration: underline; cursor: pointer; }
#bmMgrFields.is-optional .jc-required { display: none; }
#bmMgrActiveRow { margin-top: 16px; }
.bm-nomgr { display: inline-flex; align-items: center; gap: 6px; font-size: var(--jc-fs-sm); font-weight: 500; color: var(--jc-warning-text); }
/* "+2": more branch managers on the same branch (Staff accounts) */
.bm-more {
    display: inline-block; margin-left: 6px; padding: 0 7px; border-radius: 999px; vertical-align: 1px;
    font-size: 11px; font-weight: 600; line-height: 18px; background: var(--jc-surface-2); color: var(--jc-muted);
}
#bmMgrState .bm-mgr-others { margin: -4px 0 16px; }
.bm-state-pending { color: var(--jc-warning-text); }
.bm-state-off { color: var(--jc-faint); }
</style>

<!-- Add / edit branch (master template; moved to <body> by jcAdoptModals) -->
<div class="modal fade" id="bmFormModal" tabindex="-1" aria-hidden="true" aria-labelledby="bmFormTitle" data-jc-nofocus>
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="bmFormTitle">Add branch</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <form id="bmForm" novalidate autocomplete="off">
        <input type="hidden" name="branch_id" id="bmBranchId">
        <input type="hidden" name="city" id="bmCity">
        <input type="hidden" name="province" id="bmProvince">
        <input type="hidden" name="mgr_mode" id="bmMgrMode">
        <input type="hidden" name="mgr_id" id="bmMgrId">
        <div class="jc-modal-body">
          <div class="jc-section-title">Branch information</div>
          <div class="jc-form-grid">
            <?php /* Region → Province → City / municipality: choosing one opens the next (JS makePicker) */ ?>
            <div class="jc-full-width bm-loc">
              <div class="jc-form-group">
                <label class="jc-label" for="bmRegInput">Region</label>
                <div class="bm-combo" id="bmRegCombo">
                  <input type="text" class="jc-input" id="bmRegInput" role="combobox" aria-autocomplete="list" aria-expanded="false"
                         aria-controls="bmRegList" placeholder="Choose a region" autocomplete="off" spellcheck="false">
                  <button type="button" class="bm-combo-btn" id="bmRegBtn" tabindex="-1" aria-label="Show regions"><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
                  <ul class="bm-combo-list" id="bmRegList" role="listbox" aria-label="Regions" hidden></ul>
                </div>
              </div>
              <div class="jc-form-group">
                <label class="jc-label" for="bmProvInput">Province</label>
                <div class="bm-combo" id="bmProvCombo">
                  <input type="text" class="jc-input" id="bmProvInput" role="combobox" aria-autocomplete="list" aria-expanded="false"
                         aria-controls="bmProvList" placeholder="Choose a province" autocomplete="off" spellcheck="false">
                  <button type="button" class="bm-combo-btn" id="bmProvBtn" tabindex="-1" aria-label="Show provinces"><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
                  <ul class="bm-combo-list" id="bmProvList" role="listbox" aria-label="Provinces" hidden></ul>
                </div>
              </div>
              <div class="jc-form-group">
                <label class="jc-label" for="bmPlaceInput">City / municipality <span class="jc-required">*</span></label>
                <div class="bm-combo" id="bmPlaceCombo">
                  <input type="text" class="jc-input" id="bmPlaceInput" role="combobox" aria-autocomplete="list" aria-expanded="false"
                         aria-controls="bmPlaceList" aria-describedby="bmCityErr" placeholder="Search a city or town" autocomplete="off" spellcheck="false">
                  <button type="button" class="bm-combo-btn" id="bmPlaceBtn" tabindex="-1" aria-label="Show cities and municipalities"><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
                  <ul class="bm-combo-list" id="bmPlaceList" role="listbox" aria-label="Cities and municipalities" hidden></ul>
                </div>
                <p class="jc-field-error" id="bmCityErr" data-bm-err="city" hidden></p>
              </div>
            </div>
            <div class="jc-form-group jc-full-width">
              <div class="bm-name" id="bmNameCard">
                <span class="bm-name-icon" aria-hidden="true"><i class="fa-solid fa-building"></i></span>
                <div class="bm-name-text">
                  <div class="bm-name-label">Branch name</div>
                  <div class="bm-name-value" id="bmNameValue" aria-live="polite"></div>
                </div>
              </div>
              <p class="jc-help" id="bmNameHelp"></p>
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="bmArea">Area or landmark <span class="bm-optional-tag">(optional)</span></label>
              <input type="text" class="jc-input" name="area" id="bmArea" maxlength="40" placeholder="e.g. Salitran, SM City" aria-describedby="bmAreaErr">
              <p class="jc-field-error" id="bmAreaErr" data-bm-err="area" hidden></p>
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="bmCode">Branch code <span class="jc-required">*</span></label>
              <input type="text" class="jc-input" name="branch_code" id="bmCode" maxlength="20" placeholder="e.g. JCF-DAS" autocapitalize="characters" spellcheck="false" aria-describedby="bmCodeHelp bmCodeErr">
              <p class="jc-help" id="bmCodeHelp">Short unique ID, filled in from the city.</p>
              <p class="jc-field-error" id="bmCodeErr" data-bm-err="branch_code" hidden></p>
            </div>
            <div class="jc-form-group jc-full-width">
              <label class="jc-label" for="bmAddress">Street address</label>
              <input type="text" class="jc-input" name="address" id="bmAddress" maxlength="255" placeholder="Building, street, barangay">
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="bmContact">Branch phone</label>
              <input type="tel" class="jc-input" name="contact_number" id="bmContact" inputmode="numeric" autocomplete="off" placeholder="09XXXXXXXXX" aria-describedby="bmContactErr">
              <p class="jc-field-error" id="bmContactErr" data-bm-err="contact_number" hidden></p>
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="bmEmail">Branch email</label>
              <input type="email" class="jc-input" name="email" id="bmEmail" maxlength="100" placeholder="branch@jcfitness.com" spellcheck="false" aria-describedby="bmEmailErr">
              <p class="jc-field-error" id="bmEmailErr" data-bm-err="email" hidden></p>
            </div>
          </div>

          <hr class="jc-divider">
          <div class="jc-section-title">Branch manager</div>
          <div id="bmMgrState"></div>
          <div class="jc-form-grid" id="bmMgrFields">
            <div class="jc-form-group">
              <label class="jc-label" for="bmMgrFirst">First name <span class="jc-required">*</span></label>
              <input type="text" class="jc-input" name="mgr_first" id="bmMgrFirst" maxlength="50" aria-describedby="bmMgrFirstErr">
              <p class="jc-field-error" id="bmMgrFirstErr" data-bm-err="mgr_first" hidden></p>
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="bmMgrLast">Last name <span class="jc-required">*</span></label>
              <input type="text" class="jc-input" name="mgr_last" id="bmMgrLast" maxlength="50" aria-describedby="bmMgrLastErr">
              <p class="jc-field-error" id="bmMgrLastErr" data-bm-err="mgr_last" hidden></p>
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="bmMgrEmail">Email <span class="jc-required">*</span></label>
              <input type="email" class="jc-input" name="mgr_email" id="bmMgrEmail" maxlength="100" placeholder="name@gmail.com" spellcheck="false" aria-describedby="bmMgrEmailHelp bmMgrEmailErr">
              <p class="jc-help" id="bmMgrEmailHelp"></p>
              <p class="jc-field-error" id="bmMgrEmailErr" data-bm-err="mgr_email" hidden></p>
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="bmMgrContact">Mobile number</label>
              <input type="tel" class="jc-input" name="mgr_contact" id="bmMgrContact" inputmode="numeric" autocomplete="off" placeholder="09XXXXXXXXX" aria-describedby="bmMgrContactErr">
              <p class="jc-field-error" id="bmMgrContactErr" data-bm-err="mgr_contact" hidden></p>
            </div>
          </div>
          <label class="jc-check" id="bmMgrActiveRow" hidden><input class="form-check-input" type="checkbox" name="mgr_active" id="bmMgrActive" value="1">
            <span><strong>Account active</strong><br><span class="jc-help">Switched-off managers can't sign in.</span></span></label>
        </div>
        <div class="jc-modal-footer">
          <span class="jc-modal-footer-note" id="bmFootNote"></span>
          <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="jc-btn jc-btn--primary" id="bmFormSubmit">Create branch</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- View branch -->
<div class="modal fade" id="bmViewModal" tabindex="-1" aria-hidden="true" aria-labelledby="bmViewTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="bmViewTitle">Branch</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body" id="bmViewBody"></div>
      <div class="jc-modal-footer">
        <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>
        <button type="button" class="jc-btn jc-btn--primary" id="bmViewEdit"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>Edit branch</button>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
'use strict';

var SELF = <?= json_encode($_SERVER['PHP_SELF']) ?>;
var CSRF = <?= json_encode(csrf_token()) ?>;
var LOC_URL = <?= json_encode($locUrl) ?>;
var BRAND = 'JC Fitness';

function $(id) { return document.getElementById(id); }
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
// lower case, no accents, punctuation → space: "Dasmariñas" = "dasmarinas" (PHP bmNameKey does the same)
function norm(s) { return String(s || '').toLowerCase().normalize('NFD').replace(/\p{M}/gu, '').replace(/[^a-z0-9]+/g, ' ').trim(); }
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
function modal(id) { return bootstrap.Modal.getOrCreateInstance($(id)); }
function reload() {
    if (window.jcLiveRefresh && jcLiveRefresh('pm-branches')) return;
    if (typeof loadContent === 'function') loadContent('branches.php', 'Branches');
}
// Server messages carry a little HTML (<strong>, <br>); toasts show plain text.
function plain(html) { var d = document.createElement('div'); d.innerHTML = html || ''; return d.textContent; }
function initials(a, b) {
    var w = (String(a || '') + ' ' + String(b || '')).split(/[^\p{L}\p{N}]+/u).filter(Boolean);
    return ((w[0] || '').charAt(0) + (w.length > 1 ? w[w.length - 1].charAt(0) : '')).toUpperCase() || '?';
}

/* ── Branch rows: carried by the live table card, so they're fresh after every save ── */
function rows() {
    var el = document.querySelector('[data-jc-live="pm-branches"] [data-bm-rows]');
    try { return JSON.parse(el.getAttribute('data-bm-rows')) || []; } catch (e) { return []; }
}
function row(id) { return rows().filter(function (r) { return r.branch_id === +id; })[0] || null; }

/* ── Location list (assets/data/ph_locations.json, PSGC), loaded once per tab ──
   list:      [{ i, n: name, p: province, r: region index, c: is a city, k / pk: search keys }]
   provinces: [{ key: 'name|region', name, r, k }] — keyed with the region because Basilan is in
              two (Isabela City is Region IX, the rest of the island is BARMM) */
var LOC_KEY = LOC_URL + '#provinces';
function places() {
    if (window.__jcPhLoc && window.__jcPhLoc.key === LOC_KEY) return Promise.resolve(window.__jcPhLoc);
    if (!window.__jcPhLocP || window.__jcPhLocP.key !== LOC_KEY) {
        var p = fetch(LOC_URL, { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
            .then(function (d) {
                var list = d.places.map(function (x, i) {
                    return { i: i, n: x[0], p: x[1], r: x[2], c: x[3] === 1, k: norm(x[0]), pk: norm(x[1]) };
                });
                var byKey = {}, provinces = [];
                list.forEach(function (pl) {
                    var key = pl.p + '|' + pl.r;
                    if (!byKey[key]) provinces.push(byKey[key] = { key: key, name: pl.p, r: pl.r, k: pl.pk });
                });
                provinces.sort(function (a, b) { return a.r - b.r || (a.k < b.k ? -1 : a.k > b.k ? 1 : 0); });
                return (window.__jcPhLoc = { key: LOC_KEY, regions: d.regions, list: list, provinces: provinces, byKey: byKey });
            })
            .catch(function (e) { window.__jcPhLocP = null; throw e; });
        p.key = LOC_KEY;
        window.__jcPhLocP = p;
    }
    return window.__jcPhLocP;
}
// 100 same · 80 starts with · 60 a word starts with · 40 contains · −1 no match
function score(k, q) { return k === q ? 100 : k.indexOf(q) === 0 ? 80 : (' ' + k).indexOf(' ' + q) > -1 ? 60 : k.indexOf(q) > -1 ? 40 : -1; }
function rankBy(list, scoreFn) {
    var hits = [];
    list.forEach(function (it) { var s = scoreFn(it); if (s >= 0) hits.push({ it: it, s: s }); });
    hits.sort(function (a, b) { return b.s - a.s || (a.it.k < b.it.k ? -1 : a.it.k > b.it.k ? 1 : 0); });
    return hits.map(function (h) { return h.it; });
}

/* ── Form state ── */
var S = { edit: null, region: -1, prov: null, place: null, codeAuto: true, mgr: null, mode: 'new', emailTaken: false, emailTimer: 0 };
var FORM = $('bmForm');
// phones: the next list opens without focusing its input, so the keyboard doesn't jump up
var COARSE = !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches);

/* ── Pickers (Region → Province → City): an input + list (role=combobox). Type to filter,
   ↑ ↓ Enter, Esc. Closing without a pick puts the chosen value back, or clears it when the
   text was emptied. Picking a region opens its provinces; a province opens its cities. ── */
function liNote(html) { return '<li class="bm-combo-note" role="presentation">' + html + '</li>'; }
function makePicker(id, cfg) {
    var P = { open: false, opts: [], active: -1, input: $(id + 'Input'), list: $(id + 'List'), wrap: $(id + 'Combo') };
    P.text = function () { return window.__jcPhLoc ? cfg.text(window.__jcPhLoc) : ''; };
    P.show = function (on) {
        P.open = on;
        P.list.hidden = !on;
        P.wrap.classList.toggle('is-open', on);
        P.input.setAttribute('aria-expanded', on ? 'true' : 'false');
        if (!on) { P.active = -1; P.input.removeAttribute('aria-activedescendant'); }
    };
    P.setActive = function (j, fromMouse) {
        var prev = P.list.querySelector('.bm-opt.is-active'); if (prev) prev.classList.remove('is-active');
        P.active = j;
        var li = j > -1 ? $(id + 'Opt' + j) : null;
        if (!li) { P.input.removeAttribute('aria-activedescendant'); return; }
        li.classList.add('is-active');
        P.input.setAttribute('aria-activedescendant', li.id);
        if (fromMouse) return;
        // keep it in view inside the list only (scrollIntoView would also scroll the dialog behind it)
        var top = li.offsetTop, bottom = top + li.offsetHeight;
        if (top < P.list.scrollTop) P.list.scrollTop = top - 4;
        else if (bottom > P.list.scrollTop + P.list.clientHeight) P.list.scrollTop = bottom - P.list.clientHeight + 4;
    };
    P.render = function () {
        if (!P.list.innerHTML) P.list.innerHTML = liNote('Loading…');
        P.show(true);
        places().then(function (D) {
            if (!P.open) return;
            // showing the chosen value = browsing (it's highlighted); anything else = a search
            var typed = P.input.value.trim(), search = typed !== P.text();
            var res = cfg.rows(D, search ? norm(typed) : '', esc(typed));   // { rows: [{ item, name, meta, group, on }], note }
            var html = res.note ? liNote(res.note) : '', group = '', sel = -1;
            P.opts = res.rows.map(function (r) { return r.item; });
            res.rows.forEach(function (r, j) {
                if (r.group && r.group !== group) { group = r.group; html += '<li class="bm-opt-group" role="presentation">' + esc(group) + '</li>'; }
                if (r.on && sel < 0) sel = j;
                html += '<li class="bm-opt" role="option" id="' + id + 'Opt' + j + '" data-j="' + j + '" aria-selected="' + (r.on ? 'true' : 'false') + '">'
                      + '<span class="bm-opt-name">' + esc(r.name) + '</span>' + (r.meta ? '<span class="bm-opt-meta">' + esc(r.meta) + '</span>' : '') + '</li>';
            });
            P.list.innerHTML = html;
            P.setActive(sel > -1 ? sel : (search && P.opts.length ? 0 : -1));
            if (sel < 0) P.list.scrollTop = 0;
        }, function () {
            P.list.innerHTML = liNote('The list could not be loaded. Check your connection, then try again.');
        });
    };
    P.choose = function (item, advance) { P.show(false); cfg.pick(item, advance); };
    P.close = function () {
        if (!P.open) return;
        P.show(false);
        if (!P.input.value.trim() && cfg.has()) cfg.pick(null, false);
        P.input.value = P.text();
    };
    // the next step opens by itself
    P.next = function () {
        if (!COARSE) P.input.focus({ preventScroll: true });
        P.render();
        P.wrap.scrollIntoView({ block: 'nearest' });
    };
    P.input.addEventListener('input', function () { if (cfg.typing) cfg.typing(); P.render(); });
    P.input.addEventListener('click', function () { if (!P.open) P.render(); });
    P.input.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (!P.open) { P.render(); return; }
            if (P.opts.length) P.setActive(Math.max(0, Math.min(P.opts.length - 1, P.active + (e.key === 'ArrowDown' ? 1 : -1))));
        } else if (e.key === 'Enter') {
            if (!P.open) return;
            e.preventDefault();
            if (P.opts[P.active] !== undefined) P.choose(P.opts[P.active], true);
        } else if (e.key === 'Tab' && P.open) {
            // typed "dasma" + Tab takes the highlighted match; Tab itself moves on
            var typed = P.input.value.trim();
            if (typed && typed !== P.text() && P.opts[P.active] !== undefined) P.choose(P.opts[P.active], false);
            else P.close();
        }
    });
    P.input.addEventListener('blur', function () { setTimeout(function () { if (document.activeElement !== P.input) P.close(); }, 150); });
    var btn = $(id + 'Btn');
    btn.addEventListener('mousedown', function (e) { e.preventDefault(); });
    btn.addEventListener('click', function () { if (P.open) P.close(); else { if (!COARSE) P.input.focus(); P.render(); } });
    P.list.addEventListener('mousedown', function (e) { e.preventDefault(); });   // keep focus in the input
    P.list.addEventListener('click', function (e) {
        var li = e.target.closest('.bm-opt'); if (li) P.choose(P.opts[+li.getAttribute('data-j')], true);
    });
    P.list.addEventListener('mousemove', function (e) {
        var li = e.target.closest('.bm-opt'); if (li && +li.getAttribute('data-j') !== P.active) P.setActive(+li.getAttribute('data-j'), true);
    });
    return P;
}

var REG = makePicker('bmReg', {
    text: function (D) { return S.region > -1 ? D.regions[S.region].name : ''; },
    has: function () { return S.region > -1; },
    rows: function (D, q, typed) {
        var rows = [];
        D.regions.forEach(function (rg, i) {
            if (q && score(norm(rg.name + ' ' + rg.code), q) < 0) return;
            rows.push({ item: i, name: rg.name, meta: rg.name.indexOf(rg.code) > -1 ? '' : rg.code, on: i === S.region });
        });
        return { rows: rows, note: rows.length ? '' : 'No region matches “' + typed + '”.' };
    },
    pick: function (i, advance) { setRegion(i, advance); }
});

var PROV = makePicker('bmProv', {
    text: function () { return S.prov ? S.prov.name : ''; },
    has: function () { return !!S.prov; },
    rows: function (D, q, typed) {
        var mine = D.provinces.filter(function (pv) { return S.region < 0 || pv.r === S.region; }), rows = [], note = '';
        if (!q) {   // browse: the region's provinces, or every province under its region
            mine.forEach(function (pv) { rows.push({ item: pv, name: pv.name, group: S.region < 0 ? D.regions[pv.r].name : '', on: S.prov === pv }); });
            return { rows: rows, note: '' };
        }
        var fn = function (pv) { return score(pv.k, q); }, hits = rankBy(mine, fn), away = false;
        if (!hits.length && S.region > -1) {   // not in this region: look everywhere
            hits = rankBy(D.provinces, fn); away = true;
            if (hits.length) note = 'Not in ' + esc(D.regions[S.region].name) + ' — elsewhere:';
        }
        if (!hits.length) note = 'No province matches “' + typed + '”.';
        hits.forEach(function (pv) { rows.push({ item: pv, name: pv.name, meta: S.region < 0 || away ? D.regions[pv.r].name : '', on: S.prov === pv }); });
        return { rows: rows, note: note };
    },
    pick: function (pv, advance) { setProvince(pv, advance); }
});

var PLACE = makePicker('bmPlace', {
    text: function () { return S.place ? S.place.n : ''; },
    has: function () { return !!S.place; },
    typing: function () { fieldErr('city', ''); },
    rows: function (D, q, typed) {
        var inScope = function (p) { return S.prov ? p.p === S.prov.name && p.r === S.prov.r : S.region < 0 || p.r === S.region; };
        var scope = S.prov ? S.prov.name : S.region > -1 ? D.regions[S.region].name : '', rows = [], note = '';
        if (!q) {   // browse: the province's places, or the region's grouped by province
            if (!scope) return { rows: [], note: 'Type a city or municipality — or choose a region and province first.' };
            D.list.forEach(function (p) {
                if (inScope(p)) rows.push({ item: p, name: p.n, meta: p.c ? 'City' : '', group: S.prov ? '' : p.p, on: S.place === p });
            });
            return { rows: rows, note: '' };
        }
        var fn = function (p) {
            var s = score(p.k, q);
            if (s < 0 && (' ' + p.pk).indexOf(' ' + q) > -1) s = 20;   // "cavite" → every place in Cavite
            return s < 0 ? -1 : s + (p.c ? 5 : 0);
        };
        var hits = rankBy(D.list.filter(inScope), fn), away = false;
        if (!hits.length && scope) {   // not in this province / region: look everywhere
            hits = rankBy(D.list, fn); away = true;
            if (hits.length) note = 'Not in ' + esc(scope) + ' — elsewhere:';
        }
        if (!hits.length) note = 'No match for “' + typed + '”. Check the spelling.';
        hits.slice(0, 60).forEach(function (p) {
            // say whatever tells same-named places apart
            var meta = away || !scope ? p.p + ' · ' + D.regions[p.r].name : S.prov ? (p.c ? 'City' : '') : p.p;
            rows.push({ item: p, name: p.n, meta: meta, on: S.place === p });
        });
        return { rows: rows, note: note };
    },
    pick: function (p) { setPlace(p); }
});

// Each level resets what's below it when it changes; a pick below fills in what's above it.
function setRegion(i, advance) {
    S.region = i == null ? -1 : i;
    REG.input.value = REG.text();
    if (S.prov && S.prov.r !== S.region) setProvince(null, false);
    if (advance && S.region > -1) {
        var provs = window.__jcPhLoc.provinces.filter(function (pv) { return pv.r === S.region; });
        if (provs.length === 1) setProvince(provs[0], true);   // NCR: Metro Manila → straight to its cities
        else PROV.next();
    }
}
function setProvince(pv, advance) {
    S.prov = pv || null;
    if (pv && S.region !== pv.r) { S.region = pv.r; REG.input.value = REG.text(); }
    PROV.input.value = PROV.text();
    if (S.place && (!pv || S.place.p !== pv.name || S.place.r !== pv.r)) setPlace(null);
    if (advance && pv) PLACE.next();
}
function setPlace(p) {
    S.place = p || null;
    $('bmCity').value = p ? p.n : '';
    $('bmProvince').value = p ? p.p : '';
    if (p) {
        S.prov = window.__jcPhLoc.byKey[p.p + '|' + p.r]; S.region = p.r;
        REG.input.value = REG.text(); PROV.input.value = PROV.text();
    }
    PLACE.input.value = PLACE.text();
    fieldErr('city', '');
    syncName();
}
var PICKERS = [REG, PROV, PLACE];
window.__bmPickers = PICKERS;
if (!window.__bmPickersBound) {
    window.__bmPickersBound = true;
    // Escape closes an open list without closing the modal (jc-ui's modal Escape runs at document capture)
    window.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        (window.__bmPickers || []).forEach(function (P) { if (P.open && e.target === P.input) { e.preventDefault(); e.stopPropagation(); P.close(); } });
    }, true);
    // a click / tap outside closes an open list (on phones the list may be open without its input focused)
    window.addEventListener('pointerdown', function (e) {
        (window.__bmPickers || []).forEach(function (P) { if (P.open && !P.wrap.contains(e.target)) P.close(); });
    }, true);
}

/* ── Branch name "JC Fitness <city> [area]" + code suggestion ── */
function area() { return $('bmArea').value.trim().replace(/\s+/g, ' '); }
function builtName() { return S.place ? BRAND + ' ' + S.place.n + (area() ? ' ' + area() : '') : ''; }
function nameTaken(name) {
    var k = norm(name), id = S.edit ? S.edit.branch_id : 0;
    return !!name && rows().some(function (r) { return r.branch_id !== id && norm(r.branch_name) === k; });
}
function abbr(s, len) {
    var w = norm(s).toUpperCase().split(' ').filter(function (x) { return x && x !== 'CITY' && x !== 'OF'; });
    if (!w.length) return '';
    if (w.length === 1) return w[0].slice(0, len);
    var a = w.map(function (x) { return x.charAt(0); }).join('').slice(0, len + 1);
    return a.length >= len ? a : a + w[w.length - 1].slice(1, 1 + len - a.length);
}
function suggestCode() {
    if (!S.place) return '';
    var base = ('JCF-' + abbr(S.place.n, 3) + (area() ? '-' + abbr(area(), 3) : '')).slice(0, 18), code = base, n = 2;
    var used = rows().map(function (r) { return String(r.branch_code).toUpperCase(); });
    while (used.indexOf(code) > -1) code = base + n++;
    return code;
}
function syncName() {
    var name = builtName(), taken = nameTaken(name), help = $('bmNameHelp');
    $('bmNameValue').innerHTML = S.place
        ? esc(name)
        : esc(BRAND) + ' <span class="is-empty">+ choose a city</span>';
    $('bmNameCard').classList.toggle('is-taken', taken);
    help.classList.toggle('is-warning', taken);
    if (taken) help.textContent = 'Another branch already has this name — add an area or landmark to tell them apart.';
    else if (S.edit && S.place && name !== S.edit.branch_name) help.textContent = 'Renames “' + S.edit.branch_name + '” when you save.';
    else help.textContent = 'Set from the city. Add an area or landmark only when the city has more than one branch.';
    if (!taken && $('bmAreaErr').textContent.indexOf('already') > -1) fieldErr('area', '');
    if (S.codeAuto) $('bmCode').value = suggestCode();
}
$('bmArea').addEventListener('input', function () { fieldErr('area', ''); syncName(); });
$('bmCode').addEventListener('input', function () {
    S.codeAuto = this.value.trim() === '';
    var at = this.selectionStart; this.value = this.value.toUpperCase(); try { this.setSelectionRange(at, at); } catch (e) {}
    fieldErr('branch_code', '');
});

/* ── Inline field errors ── */
var FIELD_INPUT = { city: 'bmPlaceInput', area: 'bmArea', branch_code: 'bmCode', contact_number: 'bmContact', email: 'bmEmail',
                    mgr_first: 'bmMgrFirst', mgr_last: 'bmMgrLast', mgr_email: 'bmMgrEmail', mgr_contact: 'bmMgrContact' };
function fieldErr(field, msg) {
    var p = FORM.querySelector('[data-bm-err="' + field + '"]'), inp = $(FIELD_INPUT[field]);
    if (p) { p.innerHTML = msg ? '<i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>' + esc(msg) : ''; p.hidden = !msg; }
    if (inp) { inp.classList.toggle('is-invalid', !!msg); if (msg) inp.setAttribute('aria-invalid', 'true'); else inp.removeAttribute('aria-invalid'); }
}
function clearErrs() { Object.keys(FIELD_INPUT).forEach(function (f) { fieldErr(f, ''); }); }
['bmContact', 'bmEmail', 'bmMgrFirst', 'bmMgrLast', 'bmMgrContact'].forEach(function (id) {
    $(id).addEventListener('input', function () { for (var f in FIELD_INPUT) if (FIELD_INPUT[f] === id) fieldErr(f, ''); });
});

/* ── Phone fields (branch phone, manager mobile): digits only, at most 11 — 09XXXXXXXXX like every
   phone in the app. No maxlength on purpose: a pasted "0917 123 4567" or "+63 917 123 4567" would be
   cut before the spaces come out; here it becomes 09171234567. ── */
var PHONE_RE = /^09\d{9}$/;
function phoneDigits(v) {
    var d = String(v || '').replace(/\D/g, '');
    if (/^639\d{9}$/.test(d)) d = '0' + d.slice(2);
    return d.slice(0, 11);
}
['bmContact', 'bmMgrContact'].forEach(function (id) {
    var el = $(id), prev = '';
    el.addEventListener('focus', function () { prev = el.value; });
    el.addEventListener('input', function () {
        var raw = el.value.replace(/\D/g, ''), at;
        if (raw.length > 11 && prev.length === 11 && !/^639\d{9}$/.test(raw)) {
            // already full: the extra digit is ignored, like a maxlength field (nothing is pushed out)
            at = Math.max(0, Math.min((el.selectionStart || 0) - (el.value.length - prev.length), prev.length));
            el.value = prev;
            try { el.setSelectionRange(at, at); } catch (e) {}
            return;
        }
        var v = phoneDigits(el.value);
        if (v !== el.value) {
            // keep the cursor after the same digit it followed
            at = Math.min(el.value.slice(0, el.selectionStart || 0).replace(/\D/g, '').length, v.length);
            el.value = v;
            try { el.setSelectionRange(at, at); } catch (e) {}
        }
        prev = el.value;
    });
});

/* ── Branch manager: add (new branch) · keep / replace (has one) · new (has none, optional) ── */
var EMAIL_RE = /^[^\s@'"<>&]+@[^\s@'"<>&]+\.[^\s@'"<>&]{2,}$/;
function mgrName(m) { return (m.first_name + ' ' + m.last_name).trim(); }
function mgrFill(m) {
    $('bmMgrFirst').value = m ? m.first_name : '';
    $('bmMgrLast').value = m ? m.last_name : '';
    $('bmMgrEmail').value = m ? m.email : '';
    $('bmMgrContact').value = m ? phoneDigits(m.contact_number) : '';
    $('bmMgrActive').checked = !m || +m.is_active === 1;
    S.emailTaken = false;
    ['mgr_first', 'mgr_last', 'mgr_email', 'mgr_contact'].forEach(function (f) { fieldErr(f, ''); });
}
function mgrRender() {
    var m = S.mgr, mode = S.mode, st = $('bmMgrState');
    $('bmMgrMode').value = mode;
    $('bmMgrId').value = m ? m.user_id : '';
    $('bmMgrActiveRow').hidden = mode !== 'keep';
    $('bmMgrFields').classList.toggle('is-optional', !!S.edit && mode === 'new');
    if (!S.edit) {
        st.innerHTML = '';
    } else if (mode === 'keep') {
        var on = +m.is_active === 1, pending = on && !m.last_login;
        st.innerHTML = '<div class="bm-mgr">'
            + '<span class="jc-avatar" aria-hidden="true">' + esc(initials(m.first_name, m.last_name)) + '</span>'
            + '<div class="bm-mgr-text"><div class="bm-mgr-name">' + esc(mgrName(m)) + ' '
            + (on ? (pending ? jcStatusBadge('pending', 'Invite pending') : jcStatusBadge('active', 'Active')) : jcStatusBadge('inactive', 'Inactive')) + '</div>'
            + '<div class="jc-cell-sub">' + esc(m.last_login ? 'Last signed in ' + m.last_login_label : 'Hasn’t set a password yet') + '</div></div>'
            + '<div class="bm-mgr-actions">'
            + (pending ? '<button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" id="bmResend"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Resend setup email</button>' : '')
            + '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" id="bmReplace"><i class="fa-solid fa-user-pen" aria-hidden="true"></i>Replace manager</button>'
            + '</div></div>';
        // more than one person can manage a branch: the others are looked after in Staff accounts
        var others = S.edit.managers.filter(function (x) { return x !== m && +x.is_active === 1; }).map(mgrName);
        st.innerHTML += '<p class="jc-help bm-mgr-others">' + (others.length
            ? 'Also managing this branch: ' + esc(others.join(', ')) + '. Add or change them in '
            : 'Need more than one manager here? Add them in ')
            + '<button type="button" class="bm-link" id="bmToStaff">Staff accounts</button>.</p>';
    } else if (mode === 'replace') {
        st.innerHTML = '<div class="jc-alert jc-alert--warning bm-mgr-note"><i class="fa-solid fa-user-xmark" aria-hidden="true"></i><div>'
            + 'Enter the new manager below. When you save, ' + esc(mgrName(m)) + '’s account is switched off — their history stays. '
            + '<button type="button" class="bm-link" id="bmKeep">Keep ' + esc(m.first_name) + '</button></div></div>';
    } else {
        st.innerHTML = '<div class="jc-alert bm-mgr-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>'
            + 'This branch has no manager yet. Add one now, or leave this empty for later.</div></div>';
    }
    mgrEmailHelp();
    $('bmFootNote').textContent = (!S.edit || mode !== 'keep') ? 'The manager gets an email to set their own password.' : '';
}
function mgrEmailHelp() {
    var h = $('bmMgrEmailHelp'), v = $('bmMgrEmail').value.trim().toLowerCase(), m = S.mgr;
    if (S.mode === 'keep' && v && v !== String(m.email).toLowerCase()) {
        h.textContent = m.last_login ? 'They’ll sign in with this new email from now on.' : 'We’ll send the setup link to this new address.';
    } else if (S.mode === 'keep') {
        h.textContent = 'They sign in with this email.';
    } else {
        h.textContent = 'Use their own email, like their Gmail — they’ll sign in with it.';
    }
}
/** Close a modal (asking first when the form has unsaved changes), then open Staff accounts. */
function toStaff(modalId) {
    var m = $(modalId);
    var go = function () {
        m._jcDirty = false;
        m.addEventListener('hidden.bs.modal', function done() {
            m.removeEventListener('hidden.bs.modal', done);
            if (typeof loadContent === 'function') loadContent('staff.php', 'Staff Accounts');
        });
        modal(modalId).hide();
    };
    if (m._jcDirty && !m._jcSubmitted) {
        jcConfirm({ title: 'Discard changes?', text: 'You have unsaved changes in this form.', confirmText: 'Discard changes', cancelText: 'Keep editing', variant: 'warning' })
            .then(function (ok) { if (ok) go(); });
    } else go();
}
$('bmMgrState').addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return;
    if (b.id === 'bmToStaff') { toStaff('bmFormModal'); return; }
    if (b.id === 'bmReplace') { S.mode = 'replace'; mgrFill(null); mgrRender(); $('bmMgrFirst').focus(); }
    else if (b.id === 'bmKeep') { S.mode = 'keep'; mgrFill(S.mgr); mgrRender(); }
    else if (b.id === 'bmResend') {
        jcBtnLoading(b, true);
        ajax({ action: 'resend_setup', user_id: S.mgr.user_id }, function (r) {
            jcBtnLoading(b, false);
            jcToast(plain(r.message), r.success ? 'success' : 'error');
        });
    }
});
// Live "already has an account" check while the email is typed
function mgrEmailCheck() {
    var v = $('bmMgrEmail').value.trim();
    clearTimeout(S.emailTimer);
    S.emailTaken = false;
    if (!EMAIL_RE.test(v)) return;
    var self = S.mode === 'keep' && S.mgr ? S.mgr.user_id : 0;
    S.emailTimer = setTimeout(function () {
        ajax({ action: 'check_email', email: v, exclude: self }, function (r) {
            if ($('bmMgrEmail').value.trim() !== v || !r.success) return;
            S.emailTaken = r.available === false;
            if (S.emailTaken) fieldErr('mgr_email', 'This email already has a JC Fitness account. Use another address.');
        });
    }, 450);
}
$('bmMgrEmail').addEventListener('input', function () { fieldErr('mgr_email', ''); mgrEmailHelp(); mgrEmailCheck(); });

/* ── Open the form (null = add) ── */
window.bmOpenForm = function (id) {
    var b = id ? row(id) : null;
    if (id && !b) { jcToast('That branch is no longer on the list. Refreshing…', 'error'); reload(); return; }
    FORM.reset();
    clearErrs();
    PICKERS.forEach(function (P) { P.show(false); P.list.innerHTML = ''; });
    S.edit = b; S.region = -1; S.prov = null; S.place = null; S.codeAuto = !b;
    S.mgr = b && b.managers.length ? b.managers[0] : null;
    S.mode = !b ? 'new' : (S.mgr ? 'keep' : 'new');
    $('bmFormTitle').textContent = b ? 'Edit ' + b.branch_name : 'Add branch';
    $('bmFormSubmit').textContent = b ? 'Save changes' : 'Create branch';
    $('bmCodeHelp').textContent = b ? 'Short unique ID for this branch.' : 'Short unique ID, filled in from the city.';
    $('bmBranchId').value = b ? b.branch_id : '';
    $('bmCity').value = ''; $('bmProvince').value = '';
    PICKERS.forEach(function (P) { P.input.value = ''; });
    if (b) {
        $('bmArea').value = b.area || '';
        $('bmCode').value = b.branch_code || '';
        $('bmAddress').value = b.address || '';
        $('bmContact').value = phoneDigits(b.contact_number);
        $('bmEmail').value = b.email || '';
        PLACE.input.value = b.city || '';
    }
    mgrFill(S.mgr && S.mode === 'keep' ? S.mgr : null);
    mgrRender();
    syncName();
    if (b && b.city) {
        // find the saved city in the list (province first; older rows only have a unique city name) —
        // that fills in its province and region too
        places().then(function (D) {
            if (S.edit !== b) return;
            var k = norm(b.city), pk = norm(b.province);
            var hits = D.list.filter(function (p) { return p.k === k && (!pk || p.pk === pk); });
            if (hits.length === 1) setPlace(hits[0]);
            else fieldErr('city', 'Choose “' + b.city + '” from the list to confirm the location.');
        }, function () {});
    }
    places().catch(function () {});   // start loading the list while the modal opens
    modal('bmFormModal').show();
};
// Add starts at Region (no list yet — it opens on click, typing or ↓); edit leaves focus on the dialog itself
$('bmFormModal').addEventListener('shown.bs.modal', function () { if (!S.edit && !COARSE) REG.input.focus({ preventScroll: true }); });
$('bmFormModal').addEventListener('hide.bs.modal', function () { PICKERS.forEach(function (P) { P.show(false); }); clearTimeout(S.emailTimer); });
// A reopened form starts at the top. The body keeps its scroll while the dialog is hidden and can only
// be reset once Bootstrap has displayed it (a frame later, still invisible while it fades in).
$('bmFormModal').addEventListener('show.bs.modal', function () {
    var body = FORM.querySelector('.jc-modal-body'), n = 0;
    (function toTop() { if (body.offsetParent || ++n > 60) body.scrollTop = 0; else requestAnimationFrame(toTop); })();
});

/* ── Save ── */
function validate() {
    var e = [];
    if (!S.place) e.push(['city', 'Choose the city or municipality from the list.']);
    else if (nameTaken(builtName())) e.push(['area', 'Add an area or landmark — another branch is already called “' + builtName() + '”.']);
    var code = $('bmCode').value.trim().toUpperCase();
    if (!code) { if (S.place || !S.codeAuto) e.push(['branch_code', 'Enter a branch code.']); }   // no city yet: it fills in from the city
    else if (!/^[A-Z0-9-]{2,20}$/.test(code)) e.push(['branch_code', 'Use 2–20 letters, numbers or dashes.']);
    else if (rows().some(function (r) { return String(r.branch_code).toUpperCase() === code && (!S.edit || r.branch_id !== S.edit.branch_id); })) e.push(['branch_code', 'Code ' + code + ' is already used by another branch.']);
    var phone = $('bmContact').value.trim();
    if (phone && !PHONE_RE.test(phone)) e.push(['contact_number', 'Enter an 11-digit number starting with 09.']);
    var bEmail = $('bmEmail').value.trim();
    if (bEmail && !EMAIL_RE.test(bEmail)) e.push(['email', 'Enter a valid email address.']);
    var f = $('bmMgrFirst').value.trim(), l = $('bmMgrLast').value.trim(), m = $('bmMgrEmail').value.trim(), c = $('bmMgrContact').value.trim();
    var need = !S.edit || S.mode !== 'new' || !!(f || l || m || c);
    if (need) {
        if (!f) e.push(['mgr_first', 'Enter the manager’s first name.']);
        if (!l) e.push(['mgr_last', 'Enter the manager’s last name.']);
        if (!m) e.push(['mgr_email', 'Enter the manager’s email address.']);
        else if (!EMAIL_RE.test(m)) e.push(['mgr_email', 'Enter a valid email address, e.g. name@gmail.com.']);
        else if (S.emailTaken) e.push(['mgr_email', 'This email already has a JC Fitness account. Use another address.']);
        if (c && !PHONE_RE.test(c)) e.push(['mgr_contact', 'Enter an 11-digit mobile number starting with 09.']);
    }
    return e;
}
FORM.addEventListener('submit', function (ev) {
    ev.preventDefault();
    var m = $('bmFormModal');
    clearErrs();
    var errs = validate();
    if (errs.length) {
        errs.forEach(function (x) { fieldErr(x[0], x[1]); });
        $(FIELD_INPUT[errs[0][0]]).focus();
        m._jcSubmitted = false;   // still editing: closing should still ask before discarding
        return;
    }
    var d = {
        action: S.edit ? 'edit_branch' : 'add_branch',
        city: $('bmCity').value, province: $('bmProvince').value, area: area(),
        branch_code: $('bmCode').value.trim().toUpperCase(), address: $('bmAddress').value.trim(),
        contact_number: $('bmContact').value.trim(), email: $('bmEmail').value.trim(),
        mgr_first: $('bmMgrFirst').value.trim(), mgr_last: $('bmMgrLast').value.trim(),
        mgr_email: $('bmMgrEmail').value.trim(), mgr_contact: $('bmMgrContact').value.trim()
    };
    if (S.edit) {
        d.branch_id = S.edit.branch_id; d.mgr_mode = S.mode; d.mgr_id = $('bmMgrId').value;
        if ($('bmMgrActive').checked) d.mgr_active = 1;
    }
    var btn = $('bmFormSubmit');
    jcBtnLoading(btn, true);
    ajax(d, function (r) {
        jcBtnLoading(btn, false);
        if (!r.success) {
            m._jcSubmitted = false;
            if (r.field && FIELD_INPUT[r.field]) { fieldErr(r.field, plain(r.message)); $(FIELD_INPUT[r.field]).focus(); }
            else jcToast(plain(r.message), 'error');
            return;
        }
        m._jcDirty = false;
        modal('bmFormModal').hide();
        if (r.title) jcAlert({ title: r.title, html: r.message, variant: 'success' });
        else jcToast(plain(r.message), 'success');
        reload();
    });
});

/* ── View ── */
function mgrBadge(m) {
    if (+m.is_active !== 1) return jcStatusBadge('inactive', 'Inactive');
    return m.last_login ? jcStatusBadge('active', 'Active') : jcStatusBadge('pending', 'Invite pending');
}
window.bmView = function (id) {
    var b = row(id), D = window.jcDetail;
    if (!b) { reload(); return; }
    var mgrs = b.managers.map(function (m) {
        return '<div class="jc-detail-list-item"><span class="jc-avatar" aria-hidden="true">' + esc(initials(m.first_name, m.last_name)) + '</span>'
             + '<div class="jc-cell-text"><div class="jc-cell-name">' + esc(mgrName(m)) + '</div>'
             + '<div class="jc-cell-sub">' + esc(m.email + (m.contact_number ? ' · ' + m.contact_number : '')) + '</div>'
             + '<div class="jc-cell-sub">' + esc(m.last_login ? 'Last signed in ' + m.last_login_label : 'Hasn’t signed in yet') + '</div></div>'
             + mgrBadge(m) + '</div>';
    });
    $('bmViewTitle').textContent = b.branch_name;
    $('bmViewBody').innerHTML =
        D.head({ initials: initials(b.branch_name.replace(/^JC Fitness[\s\-–]*/i, '') || b.branch_name), name: b.branch_name, code: b.branch_code }) +
        D.section('Location', 'fa-location-dot', D.grid([
            { label: 'City / municipality', value: b.city },
            { label: 'Province', value: b.province },
            { label: 'Region', value: b.region, full: true },
            { label: 'Street address', value: b.address, full: true, wrap: true }
        ])) +
        D.section('Contact', 'fa-phone', D.grid([
            { label: 'Phone', value: b.contact_number },
            { label: 'Email', value: b.email }
        ])) +
        D.section(mgrs.length > 1 ? 'Branch managers' : 'Branch manager', 'fa-user-tie', (mgrs.length ? D.list(mgrs)
            : '<p class="jc-detail-note">No manager yet — use Edit branch to add one.</p>')
            + '<p class="jc-detail-note">Several people can manage a branch, each with their own sign-in: <button type="button" class="bm-link" id="bmViewStaff">Staff accounts</button>.</p>') +
        D.section('People', 'fa-users', D.metrics([
            { label: 'Trainers', value: b.trainers || 0 },
            { label: 'Members', value: b.members || 0 }
        ]));
    $('bmViewStaff').onclick = function () { toStaff('bmViewModal'); };
    $('bmViewEdit').onclick = function () {
        var v = $('bmViewModal');
        v.addEventListener('hidden.bs.modal', function go() { v.removeEventListener('hidden.bs.modal', go); bmOpenForm(b.branch_id); });
        modal('bmViewModal').hide();
    };
    modal('bmViewModal').show();
};

/* ── Delete ── */
window.bmDelete = function (id) {
    var b = row(id); if (!b) { reload(); return; }
    jcConfirm({
        title: 'Delete branch?',
        text: 'You are about to delete ' + b.branch_name + (b.managers.length ? ' and its ' + (b.managers.length > 1 ? b.managers.length + ' branch manager accounts' : 'branch manager account') : '') + '. This cannot be undone. Branches with assigned members or trainers cannot be deleted.',
        confirmText: 'Delete', variant: 'danger'
    }).then(function (ok) {
        if (!ok) return;
        ajax({ action: 'delete_branch', branch_id: id }, function (r) {
            if (!r.success) { jcAlert({ title: 'Not deleted', text: plain(r.message), variant: 'warning' }); return; }
            jcToast(plain(r.message), 'success');
            reload();
        });
    });
};
})();
</script>
