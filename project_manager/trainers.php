<?php
// ============================================
// PROJECT MANAGER - TRAINERS
// Every branch's trainers. New trainers are added only here: the 4-step
// wizard in includes/trainer_add.php (Staff accounts › Add staff › Trainer
// opens it with ?add=1). Each branch's portal edits its own trainers, their
// working hours and status, but doesn't create them.
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/trainer_add.php';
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
$db      = Database::getInstance();
$pdo     = $db->getConnection();   // raw PDO for LIMIT/OFFSET binding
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
$auth->requireRole(['project_manager']);
$db = Database::getInstance();

// ── ADD TRAINER (wizard + server rules: includes/trainer_add.php) ─────────────
if (($_GET['ajax'] ?? '') === 'check_email') jcTrainerEmailCheck($db);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_trainer'])) {
    jcTrainerAddHandle($db, (int)($_POST['branch_id'] ?? 0), (int)$session->getUserId());
}

// ── TOGGLE STATUS ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_trainer'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');
    $trainer_id = (int)($_POST['trainer_id'] ?? 0);
    $old = $db->query("SELECT is_active, trainer_code FROM trainers WHERE trainer_id = :tid")->bind(':tid', $trainer_id)->single();
    if (!$old) { echo json_encode(['success' => false, 'message' => 'That trainer no longer exists. Reload the page.']); exit; }
    $db->query("UPDATE trainers SET is_active = NOT is_active WHERE trainer_id = :tid")->bind(':tid', $trainer_id)->execute();
    try {
        logActivity('TOGGLE_TRAINER', 'trainers', $trainer_id, ['is_active' => (int)$old['is_active'], 'trainer_code' => $old['trainer_code']], ['is_active' => (int)!$old['is_active']]);
    } catch (Exception $e) { /* the audit log must never break a save */ }
    echo json_encode(['success' => true]);
    exit;
}

// ── FETCH TRAINERS ────────────────────────────────────────────────────────────
// spec_list: the trainer's specializations, Primary first (trainer_specializations)
$trainers = $db->query("SELECT t.*, u.first_name, u.last_name, u.email,
                        COALESCE(u.contact_number,'') as contact_number,
                        COALESCE(u.profile_photo,'') as profile_photo,
                        COALESCE(b.branch_name,'Unassigned') as branch_name,
                        (SELECT GROUP_CONCAT(ts.specialization_name ORDER BY FIELD(ts.proficiency_level,'Primary','Secondary','Certified'), ts.specialization_name SEPARATOR ',')
                           FROM trainer_specializations ts WHERE ts.trainer_id = t.trainer_id) as spec_list,
                        (SELECT COUNT(*) FROM members WHERE primary_trainer_id=t.trainer_id) as member_count,
                        (SELECT COUNT(*) FROM sessions WHERE trainer_id=t.trainer_id AND session_date>=CURDATE()) as upcoming_sessions,
                        tr.avg_star_rating, tr.total_reviews, tr.composite_score, tr.last_calculated
                        FROM trainers t
                        JOIN users u ON t.user_id=u.user_id
                        LEFT JOIN branches b ON t.branch_id=b.branch_id
                        LEFT JOIN trainer_ratings tr ON tr.trainer_id=t.trainer_id
                        ORDER BY b.branch_name, u.first_name")->resultSet();

function getTrainerPhotoUrl($photo_path) {
    if (empty($photo_path)) return '';
    $full = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $photo_path;
    if (file_exists($full)) {
        return BASE_PATH . '/' . $photo_path . '?v=' . filemtime($full);
    }
    return '';
}

$total_trainers    = count($trainers);
$active_trainers   = array_sum(array_column($trainers,'is_active'));
$inactive_trainers = $total_trainers - $active_trainers;
$total_upcoming    = array_sum(array_column($trainers,'upcoming_sessions'));

$branches = $db->query("SELECT branch_id,branch_name FROM branches ORDER BY branch_name")->resultSet();

$trFilters = '<select class="jc-select" data-jc-filter="branch" aria-label="Branch"><option value="">All branches</option>';
foreach (array_unique(array_column($trainers, 'branch_name')) as $bn) $trFilters .= '<option value="' . jcE($bn) . '">' . jcE($bn) . '</option>';
$trFilters .= '</select><select class="jc-select" data-jc-filter="status" aria-label="Status"><option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option></select>';
?>
<?php /* Live page (assets/js/jc-ui.js): adding, activating or deactivating refreshes the stat tiles and
         the table card in place, keeping the table's search, filters, sort and page. ?add=1 (Staff
         accounts › Add staff › Trainer) opens the Add trainer wizard; the live URL leaves it out. */ ?>
<div class="jc-page" id="pmTrPage" data-jc-live="pm-trainers" data-jc-url="<?= jcE(jcUrl(['add' => null])) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Trainers</h2>
            <p class="jc-page-sub">Fitness trainers across all branches</p>
        </div>
        <div class="jc-page-actions">
            <button type="button" class="jc-btn jc-btn--primary" onclick="jcTrainerAddOpen()"<?= $branches ? '' : ' disabled title="Add a branch first"' ?>><i class="fa-solid fa-plus" aria-hidden="true"></i>Add trainer</button>
        </div>
    </div>

    <div class="jc-stat-grid" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-dumbbell', 'label' => 'Total trainers', 'value' => number_format($total_trainers), 'variant' => 'neutral', 'sub' => 'All branches']) ?>
        <?= jcStat(['icon' => 'fa-circle-check', 'label' => 'Active', 'value' => number_format($active_trainers), 'variant' => 'success', 'sub' => 'Available for scheduling']) ?>
        <?= jcStat(['icon' => 'fa-ban', 'label' => 'Inactive', 'value' => number_format($inactive_trainers), 'variant' => 'neutral', 'sub' => 'Hidden from scheduling']) ?>
        <?= jcStat(['icon' => 'fa-calendar-check', 'label' => 'Upcoming sessions', 'value' => number_format($total_upcoming), 'variant' => 'info', 'sub' => 'From today on']) ?>
    </div>

    <section class="jc-card jc-table-card" data-jc-part="table">
        <?= jcTableToolbar(['title' => 'All trainers', 'count' => $total_trainers, 'noun' => 'trainer',
                            'placeholder' => 'Search name, email, branch or specialization…', 'filters' => $trFilters]) ?>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="pmTrainersTable" data-empty-title="No trainers found" data-empty-icon="fa-dumbbell">
                <thead><tr>
                    <th>Trainer</th>
                    <th data-priority="mid">Code</th>
                    <th>Branch</th>
                    <th data-priority="mid">Specialization</th>
                    <th class="jc-num" data-priority="mid">Experience</th>
                    <th data-priority="mid">Contact</th>
                    <th class="jc-num">Members</th>
                    <th class="jc-num" data-priority="low">Upcoming</th>
                    <th>Rating</th>
                    <th>Status</th>
                    <th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody>
                <?php if (!$trainers): echo jcEmptyRow(11, 'No trainers yet', 'Use Add trainer to add the first one.', 'fa-dumbbell');
                else: foreach ($trainers as $t):
                    $contact  = $t['contact_number'] ?: 'N/A';
                    // Legacy rows can hold a comma-joined list next to the same skills listed one by one: split + de-dupe
                    $specList = array_values(array_unique(array_filter(array_map('trim', explode(',', (string)($t['spec_list'] ?? ''))))));
                    $spec     = $specList ? implode(', ', $specList) : 'General Fitness';
                    $specShort = $specList ? $specList[0] . (count($specList) > 1 ? ' +' . (count($specList) - 1) : '') : 'General Fitness';
                    $yrs      = isset($t['years_experience']) ? $t['years_experience'] : 0;
                    $isActive = (int)$t['is_active'];
                    $photoUrl = getTrainerPhotoUrl($t['profile_photo'] ?? '');
                    $initials = jcInitials($t['first_name'], $t['last_name']);
                    $first_name_formatted = ucfirst(strtolower($t['first_name']));
                    $last_name_formatted  = ucfirst(strtolower($t['last_name']));
                    $hasRating = !empty($t['total_reviews']) && $t['avg_star_rating'] !== null;
                    $viewJson = json_encode(["trainer_id"=>$t["trainer_id"],"trainer_code"=>$t["trainer_code"],"first_name"=>$first_name_formatted,"last_name"=>$last_name_formatted,"email"=>$t["email"],"contact_number"=>$contact,"branch_name"=>$t["branch_name"],"branch_id"=>$t["branch_id"],"specialization"=>$spec,"years_experience"=>$yrs,"is_active"=>$t["is_active"],"member_count"=>$t["member_count"],"upcoming_sessions"=>$t["upcoming_sessions"],"user_id"=>$t["user_id"],"photo_url"=>$photoUrl], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP);
                    $schJson  = json_encode(["trainer_id"=>$t["trainer_id"],"first_name"=>$first_name_formatted,"last_name"=>$last_name_formatted], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP);
                ?>
                    <tr data-branch="<?= jcE($t['branch_name']) ?>" data-status="<?= $isActive ? 'active' : 'inactive' ?>">
                        <td><div class="jc-cell-primary">
                            <span class="jc-avatar"><?php if ($photoUrl): ?><img src="<?= jcE($photoUrl) ?>" alt="" data-initials="<?= jcE($initials) ?>" onerror="jcAvatarFallback(this)"><?php else: ?><?= jcE($initials) ?><?php endif; ?></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($first_name_formatted . ' ' . $last_name_formatted) ?></div><div class="jc-cell-sub jc-truncate" title="<?= jcE($t['email']) ?>"><?= jcE($t['email']) ?></div></div>
                        </div></td>
                        <td data-priority="mid" class="jc-nowrap"><?= jcE($t['trainer_code']) ?></td>
                        <td><?= jcE($t['branch_name']) ?></td>
                        <td data-priority="mid" title="<?= jcE($spec) ?>"><?= jcE($specShort) ?><span class="jc-sr-only"> (<?= jcE($spec) ?>)</span></td>
                        <td class="jc-num jc-nowrap" data-priority="mid" data-sort="<?= (int)$yrs ?>"><?= (int)$yrs ?> yr<?= $yrs != 1 ? 's' : '' ?></td>
                        <td data-priority="mid" class="jc-nowrap"><?= jcE($contact) ?></td>
                        <td class="jc-num"><?= (int)$t['member_count'] ?></td>
                        <td class="jc-num" data-priority="low"><?= (int)$t['upcoming_sessions'] ?></td>
                        <td data-sort="<?= $hasRating ? number_format((float)$t['avg_star_rating'], 2, '.', '') : '-1' ?>"><?php // RS-5 — real member ratings from the trainer_ratings cache
                            if ($hasRating): ?>
                            <div class="jc-nowrap" title="<?= (int)$t['total_reviews'] ?> member review(s)<?= $t['composite_score'] !== null ? ' · performance score ' . number_format((float)$t['composite_score'], 1) : '' ?>"><?= jcStars($t['avg_star_rating']) ?></div>
                            <div class="jc-cell-sub jc-nowrap"<?php if ($t['last_calculated']): ?> title="as of <?= jcE(timeAgo($t['last_calculated'])) ?>"<?php endif; ?>><?= number_format((int)$t['total_reviews']) ?> review<?= (int)$t['total_reviews'] !== 1 ? 's' : '' ?></div>
                        <?php else: ?><span class="jc-text-muted">—</span><?php endif; ?></td>
                        <td><?= jcStatusBadge($isActive ? 'Active' : 'Inactive') ?></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?= jcIconBtn('fa-eye', 'View trainer', "onclick='openViewTrainer(" . $viewJson . ")'") ?>
                            <?= jcIconBtn('fa-calendar-days', 'View schedule', "onclick='openSchedule(" . $schJson . ")'") ?>
                            <?= $isActive
                                ? jcIconBtn('fa-ban', 'Deactivate trainer', 'onclick="toggleTrainer(' . (int)$t['trainer_id'] . ', \'Deactivate\')"')
                                : jcIconBtn('fa-check', 'Activate trainer', 'onclick="toggleTrainer(' . (int)$t['trainer_id'] . ', \'Activate\')"') ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?= jcTrainerAddModalHtml(['groups' => jcTrainerSpecGroups($db), 'week' => jcTrainerDefaultWeek(), 'branches' => $branches]) ?>
</div>

<?= jcAvailEditorScript() ?>
<?= jcTrainerAddScript(['root' => 'pmTrPage', 'url' => 'trainers.php', 'live' => 'pm-trainers', 'page' => 'trainers.php', 'title' => 'Trainers']) ?>
<script>
// View / schedule use the shared modals in the shell (includes/ui_modals/trainer_view.php).
window.openViewTrainer = function (t) { jcOpenTrainerView(t); };
window.openSchedule = function (t) { jcOpenTrainerSchedule(t.trainer_id, ((t.first_name || '') + ' ' + (t.last_name || '')).trim()); };
<?php if (!empty($_GET['add']) && $branches): ?>
// Arrived from Staff accounts › Add staff › Trainer: open the wizard straight away
setTimeout(function () { if (window.jcTrainerAddOpen) jcTrainerAddOpen(<?= (int)($_GET['branch'] ?? 0) ?: '' ?>); }, 60);
<?php endif; ?>

window.toggleTrainer = function (id, action) {
    var isDeact = action === 'Deactivate';
    jcConfirm({
        title: isDeact ? 'Deactivate trainer?' : 'Activate trainer?',
        text: isDeact
            ? 'This trainer will be marked inactive and hidden from scheduling.'
            : 'This trainer will be restored and available for scheduling.',
        confirmText: isDeact ? 'Deactivate' : 'Activate',
        variant: isDeact ? 'danger' : 'info',
        icon: isDeact ? 'fa-ban' : 'fa-check'
    }).then(function (ok) {
        if (!ok) return;
        var data = new FormData();
        data.append('trainer_id', id);
        data.append('toggle_trainer', '1');
        data.append('csrf_token', <?= json_encode(csrf_token()) ?>);
        fetch('trainers.php', { method: 'POST', body: data })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d.success) { jcToast(d.message || 'Could not update trainer status. Please try again.', 'error'); return; }
                jcToast(isDeact ? 'Trainer deactivated.' : 'Trainer activated.', 'success');
                if (!(window.jcLiveRefresh && jcLiveRefresh('pm-trainers')) && typeof loadContent === 'function') loadContent('trainers.php', 'Trainers');
            })
            .catch(function () { jcToast('Could not update trainer status. Please try again.', 'error'); });
    });
};
</script>
