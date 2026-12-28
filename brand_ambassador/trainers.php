<?php
// ============================================
// BRAND AMBASSADOR - TRAINERS
// The branch's trainer directory: Edit, activate/deactivate. New trainers
// are added only by a Project Manager (project_manager/trainers.php, the
// wizard in includes/trainer_add.php); they show up here once added.
// Every write is POST + CSRF, limited to the BA's own branch, validated
// here (the browser checks are only for speed) and written to audit_logs.
// Working hours: set when the trainer is added, changed afterwards on
// trainer_availability.php (row action "Working hours").
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/trainer_availability_ui.php';
require_once '../includes/trainer_add.php';   // specialization list + field rules, shared with the PM's Add trainer

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

$branch_id  = (int)$session->getBranchId();
$actor_id   = $session->getUserId();
$db         = Database::getInstance();

// ── Helper: write to audit_logs ──────────────────────────────
function writeAudit($db, $actor_id, $action, $table, $record_id, $old = null, $new = null) {
    try {
        $db->query("
            INSERT INTO audit_logs (user_id, action, table_name, record_id, old_data, new_data, ip_address, user_agent)
            VALUES (:uid, :act, :tbl, :rid, :old, :new, :ip, :ua)
        ")
        ->bind(':uid', $actor_id)
        ->bind(':act', $action)
        ->bind(':tbl', $table)
        ->bind(':rid', $record_id)
        ->bind(':old', $old ? json_encode($old) : null)
        ->bind(':new', $new ? json_encode($new) : null)
        ->bind(':ip',  $_SERVER['REMOTE_ADDR'] ?? null)
        ->bind(':ua',  $_SERVER['HTTP_USER_AGENT'] ?? null)
        ->execute();
    } catch (Exception $e) {
        error_log("Audit log write failed: " . $e->getMessage());
    }
}

// ── Field rules for Edit: the same ones the PM's Add trainer uses (includes/trainer_add.php) ──
$TR_NAME_RE  = JC_TRAINER_NAME_RE;    // letters, spaces, . ' -  (up to 50)
$TR_PHONE_RE = JC_TRAINER_PHONE_RE;   // = JC_PHONE_REGEX (registration_rules.php)
/** Clean specialization list from POST, or an error message. */
$trCleanSpecs = function ($names, $levels) use ($db) { return jcTrainerCleanSpecs($db, $names, $levels); };

// ─────────────────────────────────────────────────────────────
// AJAX: Get trainer details for view modal
// ─────────────────────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_trainer' && isset($_GET['id'])) {
    header('Content-Type: application/json');
    $trainer_id = (int)$_GET['id'];

    $trainer = $db->query("
        SELECT t.*, u.first_name, u.last_name, u.email, u.contact_number, u.profile_photo, b.branch_name,
               (SELECT COUNT(*) FROM members WHERE primary_trainer_id = t.trainer_id) as member_count,
               (SELECT COUNT(*) FROM sessions WHERE trainer_id = t.trainer_id AND session_date >= CURDATE() AND status IN ('Scheduled','Confirmed')) as upcoming_sessions,
               (SELECT COUNT(*) FROM sessions WHERE trainer_id = t.trainer_id AND status = 'Completed') as completed_sessions
        FROM trainers t
        JOIN users u ON t.user_id = u.user_id
        LEFT JOIN branches b ON t.branch_id = b.branch_id
        WHERE t.trainer_id = :trainer_id AND t.branch_id = :branch_id
    ")->bind(':trainer_id', $trainer_id)->bind(':branch_id', $branch_id)->single();

    if (!$trainer) { echo json_encode(['success' => false, 'message' => 'Trainer not found']); exit; }

    $specializations = $db->query("
        SELECT specialization_name, proficiency_level
        FROM trainer_specializations
        WHERE trainer_id = :trainer_id
        ORDER BY FIELD(proficiency_level,'Primary','Secondary','Certified'), specialization_name
    ")->bind(':trainer_id', $trainer_id)->resultSet();

    echo json_encode(['success' => true, 'trainer' => $trainer, 'specializations' => $specializations]);
    exit;
}

// ─────────────────────────────────────────────────────────────
// Add trainer moved to the Project Manager. A tab still open on the old
// form gets a clear answer instead of an account being created here.
// ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_trainer'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'step' => 'review',
                      'message' => 'New trainers are now added by a Project Manager. Ask them to add this trainer to your branch.']);
    exit;
}

// ─────────────────────────────────────────────────────────────
// AJAX: Edit Trainer (own branch; the user row comes from the trainer, not the form)
// ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_trainer'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');
    $fail = function ($msg) { echo json_encode(['success' => false, 'message' => $msg]); exit; };

    $trainer_id = (int)($_POST['trainer_id'] ?? 0);
    $old = $db->query("SELECT t.*, u.first_name, u.last_name, u.contact_number FROM trainers t JOIN users u ON t.user_id = u.user_id
                       WHERE t.trainer_id = :tid AND t.branch_id = :bid")->bind(':tid', $trainer_id)->bind(':bid', $branch_id)->single();
    if (!$old) $fail('Trainer not found in your branch.');
    $user_id = (int)$old['user_id'];

    $first = trim(preg_replace('/\s+/u', ' ', (string)($_POST['first_name'] ?? '')));
    $last  = trim(preg_replace('/\s+/u', ' ', (string)($_POST['last_name'] ?? '')));
    $phone = preg_replace('/\D/', '', (string)($_POST['contact_number'] ?? ''));
    $years = $_POST['years_experience'] ?? '0';
    $max   = $_POST['max_sessions_per_day'] ?? '8';
    $rateIn = trim((string)($_POST['hourly_rate'] ?? ''));
    $certs = trim((string)($_POST['certifications'] ?? ''));
    $bio   = trim((string)($_POST['bio'] ?? ''));
    $is_active = ($_POST['is_active'] ?? '1') === '0' ? 0 : 1;
    if (!preg_match($TR_NAME_RE, $first)) $fail('Enter the first name using letters, spaces, hyphens or apostrophes.');
    if (!preg_match($TR_NAME_RE, $last))  $fail('Enter the last name using letters, spaces, hyphens or apostrophes.');
    if ($phone !== '' && !preg_match($TR_PHONE_RE, $phone)) $fail('Enter an 11-digit mobile number starting with 09.');
    if (filter_var($years, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 50]]) === false) $fail('Years of experience must be a whole number from 0 to 50.');
    if (filter_var($max, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) === false) $fail('Max sessions per day must be from 1 to 12.');
    $week = jcAvailWeekly($db, [$trainer_id])[$trainer_id] ?? [];
    $longest = 0;
    foreach ($week as $w) $longest = max($longest, (int)floor(jcAvailHours($w['start'], $w['end'])));
    if ($week && (int)$max > $longest) $fail("Max sessions per day can't be more than $longest — the longest working day is $longest hours. Change the working hours first if needed.");
    $rate = null;
    if ($rateIn !== '') {
        if (!is_numeric($rateIn) || (float)$rateIn < 0 || (float)$rateIn > 10000) $fail('Hourly rate must be between ₱0 and ₱10,000.');
        $rate = round((float)$rateIn, 2);
    }
    if (mb_strlen($certs) > 255) $fail('Certifications: 255 characters at most.');
    if (mb_strlen($bio) > 600)   $fail('Bio: 600 characters at most.');
    $specs = $trCleanSpecs($_POST['specializations'] ?? [], $_POST['prof_levels'] ?? []);
    if (is_string($specs)) $fail($specs);

    try {
        $old_specs = $db->query("SELECT specialization_name, proficiency_level FROM trainer_specializations WHERE trainer_id=:tid")
                        ->bind(':tid', $trainer_id)->resultSet();

        $db->beginTransaction();

        $db->query("UPDATE users SET first_name=:fn, last_name=:ln, contact_number=:cn WHERE user_id=:uid")
           ->bind(':fn', sanitize($first))->bind(':ln', sanitize($last))->bind(':cn', $phone !== '' ? $phone : null)->bind(':uid', $user_id)->execute();

        $db->query("UPDATE trainers SET years_experience=:yr, max_sessions_per_day=:max,
                    hourly_rate=:rate, certifications=:cert, bio=:bio, is_active=:active WHERE trainer_id=:tid AND branch_id=:bid")
           ->bind(':yr', (int)$years)->bind(':max', (int)$max)
           ->bind(':rate', $rate)->bind(':cert', $certs !== '' ? sanitize($certs) : null)->bind(':bio', $bio !== '' ? sanitize($bio) : null)->bind(':active', $is_active)
           ->bind(':tid', $trainer_id)->bind(':bid', $branch_id)->execute();

        // Replace specializations (the form always submits every ticked box)
        $db->query("DELETE FROM trainer_specializations WHERE trainer_id=:tid")->bind(':tid', $trainer_id)->execute();
        foreach ($specs as $sn => $lv) {
            $db->query("INSERT IGNORE INTO trainer_specializations (trainer_id, specialization_name, proficiency_level) VALUES (:tid,:sn,:lv)")
               ->bind(':tid', $trainer_id)->bind(':sn', $sn)->bind(':lv', $lv)->execute();
        }

        $db->commit();

        writeAudit($db, $actor_id, 'EDIT_TRAINER', 'trainers', $trainer_id,
            ['name' => ($old['first_name'] ?? '') . ' ' . ($old['last_name'] ?? ''), 'is_active' => (int)($old['is_active'] ?? 1),
             'max_sessions' => (int)($old['max_sessions_per_day'] ?? 8), 'specializations' => array_column($old_specs, 'proficiency_level', 'specialization_name')],
            ['name' => "$first $last", 'is_active' => $is_active, 'max_sessions' => (int)$max, 'specializations' => $specs]
        );

        echo json_encode(['success' => true, 'message' => 'Trainer updated successfully.']);

    } catch (Exception $e) {
        $db->rollback();
        error_log('edit_trainer error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Failed to update the trainer. Please try again.']);
    }
    exit;
}

// ─────────────────────────────────────────────────────────────
// AJAX: Toggle Trainer Status (own branch)
// ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_trainer'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');
    $trainer_id = (int)($_POST['trainer_id'] ?? 0);

    $old = $db->query("SELECT is_active, trainer_code FROM trainers WHERE trainer_id=:tid AND branch_id=:bid")
              ->bind(':tid', $trainer_id)->bind(':bid', $branch_id)->single();
    if (!$old) { echo json_encode(['success' => false, 'message' => 'Trainer not found in your branch.']); exit; }

    $db->query("UPDATE trainers SET is_active = NOT is_active WHERE trainer_id = :tid AND branch_id = :bid")
       ->bind(':tid', $trainer_id)->bind(':bid', $branch_id)->execute();
    $new_status = (int)!$old['is_active'];

    writeAudit($db, $actor_id, 'TOGGLE_TRAINER', 'trainers', $trainer_id,
        ['is_active' => (int)$old['is_active'], 'trainer_code' => $old['trainer_code']],
        ['is_active' => $new_status]
    );

    echo json_encode(['success' => true, 'message' => 'Trainer status updated.']);
    exit;
}

// ─────────────────────────────────────────────────────────────
// Specializations for the Edit picker (same list as the PM's Add trainer)
// ─────────────────────────────────────────────────────────────
$SPECIALIZATION_GROUPS = jcTrainerSpecGroups($db);

// ─────────────────────────────────────────────────────────────
// Main Query — Table data
// ─────────────────────────────────────────────────────────────
$search        = isset($_GET['search']) ? sanitize($_GET['search']) : '';
$status_filter = $_GET['status'] ?? '';

$sql = "SELECT t.*, u.first_name, u.last_name, u.email, u.contact_number, u.profile_photo, b.branch_name,
        (SELECT COUNT(*) FROM members WHERE primary_trainer_id = t.trainer_id) as member_count,
        (SELECT COUNT(*) FROM sessions WHERE trainer_id = t.trainer_id AND session_date >= CURDATE() AND status IN ('Scheduled','Confirmed')) as upcoming_sessions
        FROM trainers t
        JOIN users u ON t.user_id = u.user_id
        LEFT JOIN branches b ON t.branch_id = b.branch_id
        WHERE t.branch_id = :branch_id";
if ($search)                        $sql .= " AND (u.first_name LIKE :search OR u.last_name LIKE :search OR u.email LIKE :search OR t.trainer_code LIKE :search OR EXISTS (SELECT 1 FROM trainer_specializations ts_s WHERE ts_s.trainer_id = t.trainer_id AND ts_s.specialization_name LIKE :search))";
if ($status_filter === 'active')    $sql .= " AND t.is_active = 1";
elseif ($status_filter === 'inactive') $sql .= " AND t.is_active = 0";
$sql .= " ORDER BY u.first_name";

$q = $db->query($sql)->bind(':branch_id', $branch_id);
if ($search) $q->bind(':search', "%$search%");
$trainers = $q->resultSet();

// Load specializations + weekly hours for all trainers in one query each
$trainer_ids = array_column($trainers, 'trainer_id');
$spec_map = [];
if ($trainer_ids) {
    $in  = implode(',', array_map('intval', $trainer_ids));
    $all_specs = $db->query("SELECT trainer_id, specialization_name, proficiency_level FROM trainer_specializations WHERE trainer_id IN ($in) ORDER BY FIELD(proficiency_level,'Primary','Secondary','Certified'), specialization_name")->resultSet();
    foreach ($all_specs as $s) {
        $spec_map[$s['trainer_id']][] = $s;
    }
}
$hours_map = jcAvailWeekly($db, $trainer_ids);

$total_trainers   = count($trainers);
$active_trainers  = array_sum(array_column($trainers, 'is_active'));
$inactive_trainers = $total_trainers - $active_trainers;
$total_upcoming   = array_sum(array_column($trainers, 'upcoming_sessions'));
?>
<?php /* Live page (assets/js/jc-ui.js): after an edit / status change the stats and the table card
         refresh in place (reload() below) — the search, status filter, sort and page are kept. */ ?>
<div class="jc-page" id="trPage" data-jc-live="ba-trainers" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Trainers</h2>
            <p class="jc-page-sub">Fitness trainers · <?= jcE(getBranchName($branch_id)) ?> · New trainers are added by a Project Manager</p>
        </div>
        <div class="jc-page-actions">
            <a class="jc-btn jc-btn--secondary" href="trainer_availability.php" data-jc-nav><i class="fa-solid fa-calendar-week" aria-hidden="true"></i>Availability</a>
        </div>
    </div>

    <div class="jc-stat-grid" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-dumbbell', 'label' => 'Total trainers', 'value' => number_format($total_trainers), 'variant' => 'neutral', 'sub' => 'All trainers in the branch']) ?>
        <?= jcStat(['icon' => 'fa-circle-check', 'label' => 'Active', 'value' => number_format($active_trainers), 'variant' => 'success', 'sub' => 'Available for scheduling']) ?>
        <?= jcStat(['icon' => 'fa-ban', 'label' => 'Inactive', 'value' => number_format($inactive_trainers), 'variant' => 'neutral', 'sub' => 'Not currently active']) ?>
        <?= jcStat(['icon' => 'fa-calendar-check', 'label' => 'Upcoming sessions', 'value' => number_format($total_upcoming), 'variant' => 'info', 'sub' => 'Scheduled or confirmed']) ?>
    </div>

    <section class="jc-card jc-table-card" data-jc-part="table">
        <?= jcTableToolbar(['title' => 'Trainers', 'count' => $total_trainers, 'noun' => 'trainer', 'placeholder' => 'Search name, code or specialization…',
                            'filters' => '<select class="jc-select" data-jc-filter="status" aria-label="Status"><option value="">All statuses</option><option value="active"' . ($status_filter === 'active' ? ' selected' : '') . '>Active</option><option value="inactive"' . ($status_filter === 'inactive' ? ' selected' : '') . '>Inactive</option></select>']) ?>
        <div class="jc-table-wrap">
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): px = set size, % = share of the rest */ ?>
            <table class="jc-table jc-table--fixed" data-jc-table id="trainerTable" data-empty-title="No trainers found" data-empty-text="A Project Manager adds new trainers to this branch." data-empty-icon="fa-dumbbell" style="--jc-table-min: 900px">
                <thead><tr>
                    <th style="width:100%">Trainer</th>
                    <th data-priority="low" style="width:92%">Specializations</th>
                    <th style="width:124px">Weekly hours</th>
                    <th class="jc-num" style="width:100px">Members</th>
                    <th class="jc-num" style="width:104px">Upcoming</th>
                    <th class="jc-col-status">Status</th>
                    <th class="jc-col-actions jc-col-actions--3"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody id="trainerBody">
                <?php foreach ($trainers as $trainer):
                    $tid      = (int)$trainer['trainer_id'];
                    $isActive = (int)$trainer['is_active'];
                    $specs    = $spec_map[$tid] ?? [];
                    $tName    = html_entity_decode($trainer['first_name'] . ' ' . $trainer['last_name'], ENT_QUOTES, 'UTF-8');
                    $tPhoto   = !empty($trainer['profile_photo']) ? BASE_PATH . '/' . $trainer['profile_photo'] : '';
                    $wk       = $hours_map[$tid] ?? [];
                    $wkSum    = jcAvailWeekSummary($wk);
                    // Legacy rows can store a comma-joined list in one specialization_name alongside the
                    // same skills listed individually — split + de-dupe so each skill shows once.
                    $seen = []; $tags = [];
                    foreach ($specs as $sp) {
                        foreach (explode(',', $sp['specialization_name']) as $name) {
                            $name = trim($name);
                            if ($name === '') continue;
                            $key = strtolower($name) . '|' . $sp['proficiency_level'];
                            if (isset($seen[$key])) continue;
                            $seen[$key] = true;
                            $tags[] = ['name' => $name, 'level' => $sp['proficiency_level']];
                        }
                    }
                    // One line of whole chips: as many as fit ~24 characters (at least one), then "+N"
                    $visibleTags = []; $chars = 0;
                    foreach ($tags as $tag) {
                        $len = mb_strlen($tag['name']) + 3;
                        if ($visibleTags && $chars + $len > 24) break;
                        $visibleTags[] = $tag; $chars += $len;
                    }
                    $hiddenTags = array_slice($tags, count($visibleTags));
                    $yrs = (int)($trainer['years_experience'] ?? 0);
                    $editJson = json_encode($trainer, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                ?>
                    <tr data-status="<?= $isActive ? 'active' : 'inactive' ?>">
                        <td><div class="jc-cell-primary">
                            <span class="jc-avatar"><?php if ($tPhoto): ?><img src="<?= jcE($tPhoto) ?>" alt="" data-initials="<?= jcE(jcInitials($trainer['first_name'], $trainer['last_name'])) ?>" onerror="jcAvatarFallback(this)"><?php else: ?><?= jcE(jcInitials($trainer['first_name'], $trainer['last_name'])) ?><?php endif; ?></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($tName) ?></div><div class="jc-cell-sub" title="<?= jcE($trainer['email']) ?>"><?= jcE(($trainer['trainer_code'] ?? '—') . ' · ' . $yrs . ' yr' . ($yrs === 1 ? '' : 's')) ?></div></div>
                        </div></td>
                        <td data-priority="low"><?php if ($tags): ?><span class="jc-chips jc-chips--line">
                            <?php foreach ($visibleTags as $tag): $v = ['Primary' => 'success', 'Secondary' => 'info', 'Certified' => 'warning'][$tag['level']] ?? 'info'; ?>
                            <span class="jc-badge jc-badge--<?= $v ?> jc-badge--nodot" title="<?= jcE($tag['name'] . ' · ' . $tag['level']) ?>"><?= jcE($tag['name']) ?></span>
                            <?php endforeach; ?>
                            <?php if ($hiddenTags): ?><span class="jc-badge jc-badge--neutral jc-badge--nodot jc-badge--more" title="<?= jcE(implode(', ', array_map(fn($t) => $t['name'] . ' (' . $t['level'] . ')', $hiddenTags))) ?>">+<?= count($hiddenTags) ?></span><?php endif; ?>
                            </span>
                        <?php else: ?><span class="jc-text-muted"><?= jcE($trainer['specialization'] ?? 'General Fitness') ?></span><?php endif; ?></td>
                        <td data-sort="<?= jcE($wkSum['hours']) ?>"><?php if ($wk): ?>
                            <div title="<?= jcE(implode(' · ', jcAvailWeekText($wk))) ?>"><?= jcE(rtrim(rtrim(number_format($wkSum['hours'], 1), '0'), '.')) ?> h</div><div class="jc-cell-sub"><?= $wkSum['days'] ?> day<?= $wkSum['days'] === 1 ? '' : 's' ?> a week</div>
                        <?php else: ?><span class="jc-badge jc-badge--warning">Not set</span><?php endif; ?></td>
                        <td class="jc-num"><?= (int)$trainer['member_count'] ?></td>
                        <td class="jc-num"><?= (int)$trainer['upcoming_sessions'] ?></td>
                        <td><?= jcStatusBadge($isActive ? 'Active' : 'Inactive') ?></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?= jcIconBtn('fa-eye', 'View trainer', 'onclick="openViewTrainerModal(' . $tid . ')"') ?>
                            <?= jcIconBtn('fa-pen-to-square', 'Edit trainer', "onclick='openEditTrainerModal(" . $editJson . ")'") ?>
                            <?= jcRowMenu([
                                ['label' => 'Working hours', 'icon' => 'fa-clock', 'attrs' => 'onclick="openTrainerHours(' . $tid . ')"'],
                                ['label' => 'View schedule', 'icon' => 'fa-calendar-days', 'attrs' => 'onclick="openTrainerSchedule(' . $tid . ')"'],
                                'divider',
                                $isActive
                                    ? ['label' => 'Deactivate trainer', 'icon' => 'fa-ban', 'danger' => true, 'attrs' => 'onclick="toggleTrainerStatus(' . $tid . ', \'Deactivate\')"']
                                    : ['label' => 'Activate trainer', 'icon' => 'fa-check', 'attrs' => 'onclick="toggleTrainerStatus(' . $tid . ', \'Activate\')"'],
                            ]) ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

<?php
/** Specialization picker for Edit (includes/trainer_add.php): a checkbox per skill, proficiency select once ticked (behaviour: delegated in the script). */
$specPicker = function (string $prefix, string $itemPrefix, string $profPrefix, string $checkClass) use ($SPECIALIZATION_GROUPS) {
    return jcTrainerSpecPickerHtml($SPECIALIZATION_GROUPS, $prefix, $itemPrefix, $profPrefix, $checkClass);
};
?>

<!-- ═══ EDIT TRAINER ═══ -->
<div class="modal fade" id="editTrainerModal" tabindex="-1" aria-hidden="true" aria-labelledby="editTrainerTitle">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="editTrainerTitle">Edit trainer</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="editTrainerForm" novalidate onsubmit="return false;">
                <input type="hidden" name="trainer_id" id="edit_trainer_id">
                <div class="jc-modal-body">
                    <div class="jc-alert-banner jc-alert-banner--error" data-et-banner hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div></div></div>
                    <div class="jc-section-title">Personal details</div>
                    <div class="jc-form-grid">
                        <div class="jc-form-group"><label class="jc-label" for="edit_first_name">First name <span class="jc-required">*</span></label><input type="text" class="jc-input" name="first_name" id="edit_first_name" maxlength="50"></div>
                        <div class="jc-form-group"><label class="jc-label" for="edit_last_name">Last name <span class="jc-required">*</span></label><input type="text" class="jc-input" name="last_name" id="edit_last_name" maxlength="50"></div>
                        <div class="jc-form-group"><label class="jc-label" for="edit_contact_number">Mobile number</label><input type="tel" class="jc-input" name="contact_number" id="edit_contact_number" maxlength="11" inputmode="numeric" placeholder="09XXXXXXXXX"></div>
                        <div class="jc-form-group"><label class="jc-label" for="edit_is_active">Status</label>
                            <select class="jc-input" name="is_active" id="edit_is_active">
                                <option value="1">Active</option>
                                <option value="0">Inactive</option>
                            </select>
                        </div>
                    </div>
                    <hr class="jc-divider">
                    <div class="jc-section-title">Professional details</div>
                    <div class="jc-form-grid">
                        <div class="jc-form-group"><label class="jc-label" for="edit_years_experience">Years of experience</label><input type="number" class="jc-input" name="years_experience" id="edit_years_experience" min="0" max="50" step="1"></div>
                        <div class="jc-form-group"><label class="jc-label" for="edit_max_sessions">Max sessions per day</label><input type="number" class="jc-input" name="max_sessions_per_day" id="edit_max_sessions" min="1" max="12" step="1"></div>
                        <div class="jc-form-group"><label class="jc-label" for="edit_hourly_rate">Hourly rate (₱)</label><input type="number" class="jc-input" name="hourly_rate" id="edit_hourly_rate" min="0" max="10000" step="0.01"></div>
                        <div class="jc-form-group"><span class="jc-label">Working hours</span><button type="button" class="jc-btn jc-btn--secondary" data-et-hours><i class="fa-solid fa-clock" aria-hidden="true"></i>Change working hours</button></div>
                        <div class="jc-form-group jc-full-width"><label class="jc-label" for="edit_certifications">Certifications</label><input type="text" class="jc-input" name="certifications" id="edit_certifications" maxlength="255" placeholder="e.g. NSCA-CPT, CrossFit L2"><p class="jc-help">Separate with commas</p></div>
                        <div class="jc-form-group jc-full-width"><label class="jc-label" for="edit_bio">Bio</label><textarea class="jc-input" name="bio" id="edit_bio" rows="3" maxlength="600" placeholder="Short public bio shown on the homepage's Elite Coaches section (optional)"></textarea></div>
                    </div>
                    <hr class="jc-divider">
                    <div class="jc-section-title">Specializations <span class="jc-required">*</span></div>
                    <div class="jc-spec-container" id="editSpecContainer"><?= $specPicker('espec_', 'eitem_', 'eprof_', 'edit-spec-check') ?></div>
                    <p id="editSpecError" class="jc-field-error" hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>Select at least one specialization.</p>
                </div>
                <div class="jc-modal-footer">
                    <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="jc-btn jc-btn--primary" data-et-save>Save changes</button>
                </div>
            </form>
        </div>
    </div>
</div>
</div>

<!-- View trainer + schedule: shared partial in the shell (includes/ui_modals/trainer_view.php) -->
<script>
(function () {
if (window._pageInit_trainers) return;
window._pageInit_trainers = true;

var CSRF = <?= json_encode(csrf_token()) ?>;
var esc = jcEsc;
var page = document.getElementById('trPage');
var NAME_RE = /^\p{L}[\p{L}\p{M} .'\-]{0,49}$/u, PHONE_RE = /^09\d{9}$/;

// This visit's modals; copies left in <body> by an earlier visit are dropped.
function ownModal(id) {
    var m = page.querySelector('#' + id);
    Array.prototype.forEach.call(document.querySelectorAll('[id="' + id + '"]'), function (x) { if (x !== m && !x.classList.contains('show')) x.remove(); });
    return m;
}
var editM = ownModal('editTrainerModal');
// a copy of the retired Add trainer form an earlier visit left in <body>
Array.prototype.forEach.call(document.querySelectorAll('[id="addTrainerModal"]'), function (x) { if (!x.classList.contains('show')) x.remove(); });
function show(m) { bootstrap.Modal.getOrCreateInstance(m).show(); }
function hide(m) { m._jcSubmitted = true; bootstrap.Modal.getOrCreateInstance(m).hide(); }
// After a save: stats + table refresh in place (live page) — search, filter, sort and page are kept
function reload() {
    if (window.jcLiveRefresh && jcLiveRefresh('ba-trainers')) return;
    typeof window.loadContent === 'function' ? window.loadContent('trainers.php', 'Trainers') : location.reload();
}
function bannerIn(m, sel, html) {
    var b = m.querySelector(sel); b.hidden = !html; b.querySelector('div').innerHTML = html || '';
    if (html) m.querySelector('.jc-modal-body').scrollTop = 0;
}
function errorList(errs) { return errs.length === 1 ? esc(errs[0]) : '<strong>Please fix the following:</strong><ul>' + errs.map(function (e) { return '<li>' + esc(e) + '</li>'; }).join('') + '</ul>'; }
/** Inline error under a field (null clears). Returns true when valid. */
function fieldErr(el, msg) {
    if (!el) return !msg;
    var g = el.closest('.jc-form-group') || el.parentNode;
    var p = g.querySelector('.jc-field-error[data-for="' + el.id + '"]');
    if (!p && msg) {
        p = document.createElement('p'); p.className = 'jc-field-error'; p.setAttribute('data-for', el.id);
        p.innerHTML = '<i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><span></span>';
        var help = g.querySelector('.jc-help'); g.insertBefore(p, help || null);
    }
    if (p) { p.hidden = !msg; p.querySelector('span').textContent = msg || ''; }
    el.classList.toggle('is-invalid', !!msg);
    if (msg) el.setAttribute('aria-invalid', 'true'); else el.removeAttribute('aria-invalid');
    return !msg;
}

// ── Specialization picker: show the proficiency once ticked; the first pick is Primary ──
function syncSpec(cb) {
    var item = document.getElementById(cb.getAttribute('data-item')), prof = document.getElementById(cb.getAttribute('data-prof'));
    if (item) item.classList.toggle('selected', cb.checked);
    if (prof) prof.hidden = !cb.checked;
}
editM.addEventListener('change', function (e) {
    var cb = e.target.closest('.jc-spec-check'); if (!cb) return;
    syncSpec(cb);
    if (cb.checked) {
        var anyPrimary = Array.prototype.some.call(editM.querySelectorAll('.jc-spec-check:checked'), function (x) {
            var p = document.getElementById(x.getAttribute('data-prof')); return x !== cb && p && p.querySelector('select').value === 'Primary';
        });
        var sel = document.getElementById(cb.getAttribute('data-prof')).querySelector('select');
        sel.value = anyPrimary ? 'Secondary' : 'Primary';
    }
    if (editM.querySelector('.jc-spec-check:checked')) editM.querySelector('#editSpecError').hidden = true;
});

// ══════════════ EDIT TRAINER ══════════════
var editForm = editM.querySelector('#editTrainerForm'), editTid = 0;
function ef(name) { return editForm.elements[name]; }
ef('contact_number').addEventListener('input', function () { var v = this.value.replace(/\D/g, '').slice(0, 11); if (v !== this.value) this.value = v; });
editM.querySelector('[data-et-hours]').addEventListener('click', function () { var id = editTid; hide(editM); setTimeout(function () { window.openTrainerHours(id); }, 200); });
function openEditTrainerModal(trainer) {
    var dec = window.jcDecode || function (s) { return s; };
    editTid = trainer.trainer_id;
    ef('trainer_id').value       = trainer.trainer_id;
    ef('first_name').value       = dec(trainer.first_name || '');
    ef('last_name').value        = dec(trainer.last_name || '');
    ef('contact_number').value   = (trainer.contact_number || '').replace(/\D/g, '').slice(0, 11);
    ef('years_experience').value = trainer.years_experience || 0;
    ef('max_sessions_per_day').value = trainer.max_sessions_per_day || 8;
    ef('hourly_rate').value      = trainer.hourly_rate || '';
    ef('certifications').value   = dec(trainer.certifications || '');
    ef('bio').value              = dec(trainer.bio || '');
    ef('is_active').value        = trainer.is_active == 1 ? '1' : '0';
    bannerIn(editM, '[data-et-banner]', '');
    editM.querySelectorAll('.is-invalid').forEach(function (el) { fieldErr(el, null); });
    // Reset all specialization checkboxes, then tick the trainer's (AJAX)
    editM.querySelectorAll('.edit-spec-check').forEach(function (cb) { cb.checked = false; syncSpec(cb); });
    editM.querySelector('#editSpecError').hidden = true;
    show(editM);
    fetch('trainers.php?ajax=get_trainer&id=' + encodeURIComponent(trainer.trainer_id))
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) return;
            (data.specializations || []).forEach(function (s) {
                var cb = document.getElementById('espec_' + s.specialization_name.replace(/\W/g, '_'));
                if (!cb) return;
                cb.checked = true; syncSpec(cb);
                var sel = document.getElementById(cb.getAttribute('data-prof')).querySelector('select'); if (sel) sel.value = s.proficiency_level || 'Primary';
            });
            editM._jcDirty = false;
        })
        .catch(function () {});
}
editForm.addEventListener('submit', function () {
    var errs = [];
    function chk(el, msg) { if (!fieldErr(el, msg) && msg) errs.push(msg); }
    var fn = ef('first_name').value.trim(), ln = ef('last_name').value.trim(), ph = ef('contact_number').value.trim(), mx = ef('max_sessions_per_day').value, yr = ef('years_experience').value, rate = ef('hourly_rate').value.trim();
    chk(ef('first_name'), !fn ? 'First name is required.' : !NAME_RE.test(fn) ? 'First name: letters, spaces, hyphens or apostrophes only.' : null);
    chk(ef('last_name'), !ln ? 'Last name is required.' : !NAME_RE.test(ln) ? 'Last name: letters, spaces, hyphens or apostrophes only.' : null);
    chk(ef('contact_number'), ph && !PHONE_RE.test(ph) ? 'Enter an 11-digit mobile number starting with 09.' : null);
    chk(ef('years_experience'), !/^\d{1,2}$/.test(yr) || +yr > 50 ? 'Years of experience: a whole number from 0 to 50.' : null);
    chk(ef('max_sessions_per_day'), !/^\d{1,2}$/.test(mx) || +mx < 1 || +mx > 12 ? 'Max sessions per day: 1 to 12.' : null);
    chk(ef('hourly_rate'), rate !== '' && (isNaN(+rate) || +rate < 0 || +rate > 10000) ? 'Hourly rate must be between ₱0 and ₱10,000.' : null);
    var none = !editM.querySelector('.edit-spec-check:checked');
    editM.querySelector('#editSpecError').hidden = !none;
    if (none) errs.push('Select at least one specialization.');
    if (errs.length) { bannerIn(editM, '[data-et-banner]', errorList(errs)); return; }
    bannerIn(editM, '[data-et-banner]', '');
    var btn = editM.querySelector('[data-et-save]'), fd = new FormData(editForm);
    fd.append('edit_trainer', '1'); fd.append('csrf_token', CSRF);
    jcBtnLoading(btn, true);
    fetch('trainers.php', { method: 'POST', body: fd }).then(function (r) { return r.json(); }).then(function (d) {
        jcBtnLoading(btn, false);
        if (!d.success) { bannerIn(editM, '[data-et-banner]', esc(d.message || 'Not saved.')); return; }
        hide(editM);
        jcToast(d.message || 'Trainer updated.', 'success');
        reload();
    }).catch(function () { jcBtnLoading(btn, false); bannerIn(editM, '[data-et-banner]', 'Network error. Please try again.'); });
});

// ── View: shared modal (trainers.php?ajax=get_trainer) ──
function openViewTrainerModal(trainerId) { jcOpenTrainerView(trainerId); }
// Schedule: the weekly schedule page (the shared modal needs get_trainer_schedule.php, which does not exist)
function openTrainerSchedule(trainerId) { if (typeof loadContent === 'function') loadContent('trainer_schedule.php?id=' + encodeURIComponent(trainerId), 'Trainer Schedule'); }
// Working hours: the availability calendar, filtered to this trainer, weekly editor open
function openTrainerHours(trainerId) { if (typeof loadContent === 'function') loadContent('trainer_availability.php?trainer=' + encodeURIComponent(trainerId) + '&edit=1', 'Trainer Availability'); }

// ── Activate / deactivate ──
function toggleTrainerStatus(trainerId, action) {
    var deact = action !== 'Activate';
    jcConfirm({ title: action + ' trainer?', text: deact ? 'They will be hidden from scheduling and auto-assignment.' : 'They will be available for scheduling again.',
                confirmText: action, variant: deact ? 'danger' : 'info', icon: deact ? 'fa-ban' : 'fa-check' })
        .then(function (ok) {
            if (!ok) return;
            var fd = new FormData(); fd.append('toggle_trainer', '1'); fd.append('trainer_id', trainerId); fd.append('csrf_token', CSRF);
            fetch('trainers.php', { method: 'POST', body: fd }).then(function (r) { return r.json(); }).then(function (d) {
                if (!d.success) { jcAlert({ title: 'Not changed', text: d.message, variant: 'warning' }); return; }
                jcToast(d.message || 'Trainer updated.', 'success');
                reload();
            }).catch(function () { jcToast('Network error.', 'error'); });
        });
}

// Expose
window.openViewTrainerModal  = openViewTrainerModal;
window.openEditTrainerModal  = openEditTrainerModal;
window.openTrainerSchedule   = openTrainerSchedule;
window.openTrainerHours      = openTrainerHours;
window.toggleTrainerStatus   = toggleTrainerStatus;
})();
</script>
