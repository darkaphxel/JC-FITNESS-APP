<?php
// ============================================
// MANUAL TRAINER ASSIGNMENT
// For Brand Ambassador
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

$branch_id = $session->getBranchId();
$user_id = $session->getUserId();
$db = Database::getInstance();

$message = '';
$error = '';

// Shared eligibility re-check — the trainer dropdown is rendered from a page
// load that may be stale by the time this form is submitted (capacity/leave
// can change in the meantime), so re-verify server-side instead of trusting
// whatever the form posted.
function assignableTrainerOrError($db, $trainer_id) {
    $week_start = date('Y-m-d', strtotime('monday this week'));
    $trainer = $db->query("SELECT t.trainer_id, t.is_active,
            COALESCE(tc.max_hours_per_week, 40) - COALESCE(tc.current_booked_hours, 0) AS available_hours,
            (SELECT COUNT(*) FROM trainer_leaves
              WHERE trainer_id = t.trainer_id AND status = 'Approved'
                AND CURDATE() BETWEEN start_date AND end_date)
            + (SELECT COUNT(*) FROM trainer_timeoff_requests   -- the table the time-off UI writes
              WHERE trainer_id = t.trainer_id AND status = 'Approved'
                AND CURDATE() BETWEEN start_date AND end_date) AS on_leave
        FROM trainers t
        LEFT JOIN trainer_capacity tc ON tc.trainer_id = t.trainer_id AND tc.week_start_date = :week_start
        WHERE t.trainer_id = :trainer_id")
        ->bind(':trainer_id', $trainer_id)
        ->bind(':week_start', $week_start)
        ->single();

    if (!$trainer || !$trainer['is_active']) {
        return 'Selected trainer is no longer active.';
    }
    if ($trainer['on_leave'] > 0) {
        return 'Selected trainer is currently on approved leave.';
    }
    if ($trainer['available_hours'] < 2) {
        return 'Selected trainer no longer has enough available hours this week — pick another trainer.';
    }
    return null;
}

// A member whose payment/registration was never approved (membership_status
// still 'Pending') must not get a trainer — that let members accumulate real
// training history while permanently stuck on Pending, because assignment
// and approval were tracked independently.
function memberIsActiveOrError($db, $member_id) {
    $m = $db->query("SELECT membership_status FROM members WHERE member_id = :member_id")
        ->bind(':member_id', $member_id)->single();
    if (!$m || $m['membership_status'] !== 'Active') {
        return "This member's membership is not Active yet — approve their payment before assigning a trainer.";
    }
    return null;
}

// Handle manual assignment / reassignment (the Reassign modal posts to this
// same handler)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['assign'])) {
    $member_id = (int)$_POST['member_id'];
    $trainer_id = (int)$_POST['trainer_id'];
    $reason = $_POST['reason'] ?? 'Manual assignment';
    $notify_member = !empty($_POST['notify_member']);

    if (!isMemberPremium($member_id)) {
        $error = "This member has no personal training. Sell them a PT package first (Payments › Sell PT package) — you pick their trainer in the same step.";
    } elseif ($membership_error = memberIsActiveOrError($db, $member_id)) {
        $error = $membership_error;
    } else {
        $eligibility_error = assignableTrainerOrError($db, $trainer_id);
        if ($eligibility_error) {
            $error = $eligibility_error;
        }
    }

    if (!$error) {
    try {
        $db->beginTransaction();

        $old = $db->query("SELECT primary_trainer_id FROM members WHERE member_id = :member_id")
                  ->bind(':member_id', $member_id)
                  ->single();
        $old_trainer_id = $old['primary_trainer_id'] ?? null;
        $action_type = $old_trainer_id ? 'Reassign' : 'Manual Assign';

        // Update member with assigned trainer — the after_trainer_assignment
        // trigger picks this UPDATE up: it cancels the member's upcoming
        // sessions with the old trainer (if any, giving their capacity back)
        // and tells the new trainer to schedule the member. No sessions are
        // booked here — the trainer books every one.
        $db->query("UPDATE members SET
                    primary_trainer_id = :trainer_id,
                    assigned_by = :user_id,
                    assigned_at = NOW(),
                    last_assignment_note = :reason,
                    assignment_status = 'Assigned'
                    WHERE member_id = :member_id")
           ->bind(':trainer_id', $trainer_id)
           ->bind(':user_id', $user_id)
           ->bind(':reason', $reason)
           ->bind(':member_id', $member_id)
           ->execute();

        // Get member info for notification
        $member = $db->query("SELECT u.user_id, u.first_name, u.last_name
                              FROM members m
                              JOIN users u ON m.user_id = u.user_id
                              WHERE m.member_id = :member_id")
                     ->bind(':member_id', $member_id)
                     ->single();

        // Get trainer info
        $trainer = $db->query("SELECT u.first_name, u.last_name FROM trainers t
                              JOIN users u ON t.user_id = u.user_id
                              WHERE t.trainer_id = :trainer_id")
                      ->bind(':trainer_id', $trainer_id)
                      ->single();

        // Send notification to member (skipped if the BA unchecked "Notify member")
        if ($notify_member) {
            $verb = $action_type === 'Reassign' ? 'reassigned to' : 'assigned to';
            $db->query("INSERT INTO notifications
                        (user_id, notification_type, subject, message, reference_type, reference_id)
                        VALUES (:user_id, 'In-App', 'Trainer Assigned',
                        :message, 'trainer_assignment', :member_id)")
                ->bind(':user_id', $member['user_id'])
                ->bind(':message', "You have been {$verb} trainer {$trainer['first_name']} {$trainer['last_name']}.")
                ->bind(':member_id', $member_id)
                ->execute();
        }

        // Log assignment — old_trainer_id + the correct action_type keep the
        // Assignment History tab able to tell a reassignment from a first assign.
        $db->query("INSERT INTO trainer_assignment_log
                    (member_id, old_trainer_id, new_trainer_id, action_type, reason, performed_by)
                    VALUES (:member_id, :old_trainer_id, :trainer_id, :action_type, :reason, :user_id)")
            ->bind(':member_id', $member_id)
            ->bind(':old_trainer_id', $old_trainer_id)
            ->bind(':trainer_id', $trainer_id)
            ->bind(':action_type', $action_type)
            ->bind(':reason', $reason)
            ->bind(':user_id', $user_id)
            ->execute();

        $db->commit();
        $message = $action_type === 'Reassign' ? "Trainer reassigned successfully!" : "Trainer assigned successfully!";

    } catch (Exception $e) {
        $db->rollback();
        $error = "Failed to assign trainer: " . $e->getMessage();
    }
    }
}

// Handle bulk assignment — previously a dead button: the form posted
// bulk_trainer_id/member_ids[] but nothing on the server ever read them.
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['bulk_assign'])) {
    $bulk_trainer_id = (int)($_POST['bulk_trainer_id'] ?? 0);
    $bulk_reason = $_POST['bulk_reason'] ?? 'Bulk assignment';
    $member_ids = array_map('intval', $_POST['member_ids'] ?? []);

    if (empty($member_ids)) {
        $error = "Select at least one member to bulk-assign.";
    } elseif (!$bulk_trainer_id) {
        $error = "Choose a trainer for the bulk assignment.";
    } else {
        $assigned_count = 0;
        $skipped = [];

        foreach ($member_ids as $member_id) {
            if (!isMemberPremium($member_id)) {
                $skipped[] = "#$member_id (no PT package)";
                continue;
            }
            if ($membership_error = memberIsActiveOrError($db, $member_id)) {
                $skipped[] = "#$member_id (membership not Active)";
                continue;
            }
            // Re-check capacity for every member in the batch, not just once
            // up front — each assignment the loop commits consumes some of the
            // trainer's remaining hours, so a batch that looked fine at the
            // start can still run the trainer out of capacity partway through.
            $eligibility_error = assignableTrainerOrError($db, $bulk_trainer_id);
            if ($eligibility_error) {
                $skipped[] = "#$member_id ($eligibility_error)";
                continue;
            }

            try {
                $db->beginTransaction();

                $old = $db->query("SELECT primary_trainer_id FROM members WHERE member_id = :member_id")
                          ->bind(':member_id', $member_id)
                          ->single();
                $old_trainer_id = $old['primary_trainer_id'] ?? null;
                $action_type = $old_trainer_id ? 'Reassign' : 'Manual Assign';

                $db->query("UPDATE members SET
                            primary_trainer_id = :trainer_id,
                            assigned_by = :user_id,
                            assigned_at = NOW(),
                            last_assignment_note = :reason,
                            assignment_status = 'Assigned'
                            WHERE member_id = :member_id")
                   ->bind(':trainer_id', $bulk_trainer_id)
                   ->bind(':user_id', $user_id)
                   ->bind(':reason', $bulk_reason)
                   ->bind(':member_id', $member_id)
                   ->execute();

                $member = $db->query("SELECT u.user_id FROM members m
                                      JOIN users u ON m.user_id = u.user_id
                                      WHERE m.member_id = :member_id")
                             ->bind(':member_id', $member_id)
                             ->single();

                $trainer = $db->query("SELECT u.first_name, u.last_name FROM trainers t
                                      JOIN users u ON t.user_id = u.user_id
                                      WHERE t.trainer_id = :trainer_id")
                              ->bind(':trainer_id', $bulk_trainer_id)
                              ->single();

                $db->query("INSERT INTO notifications
                            (user_id, notification_type, subject, message, reference_type, reference_id)
                            VALUES (:user_id, 'In-App', 'Trainer Assigned',
                            :message, 'trainer_assignment', :member_id)")
                    ->bind(':user_id', $member['user_id'])
                    ->bind(':message', "You have been assigned to trainer {$trainer['first_name']} {$trainer['last_name']}.")
                    ->bind(':member_id', $member_id)
                    ->execute();

                $db->query("INSERT INTO trainer_assignment_log
                            (member_id, old_trainer_id, new_trainer_id, action_type, reason, performed_by)
                            VALUES (:member_id, :old_trainer_id, :trainer_id, :action_type, :reason, :user_id)")
                    ->bind(':member_id', $member_id)
                    ->bind(':old_trainer_id', $old_trainer_id)
                    ->bind(':trainer_id', $bulk_trainer_id)
                    ->bind(':action_type', $action_type)
                    ->bind(':reason', $bulk_reason)
                    ->bind(':user_id', $user_id)
                    ->execute();

                $db->commit();
                $assigned_count++;
            } catch (Exception $e) {
                $db->rollback();
                $skipped[] = "#$member_id (error: " . $e->getMessage() . ")";
            }
        }

        if ($assigned_count > 0) {
            $message = "Bulk assignment complete: $assigned_count member(s) assigned.";
        }
        if (!empty($skipped)) {
            $error = "Skipped: " . implode(', ', $skipped);
        }
    }
}

// Get members needing assignment
// fitness_goals: their own words (the sign-up's "Others" goal), else the notes an import brought
$tba_members = $db->query("SELECT m.member_id, m.member_code,
    CONCAT(u.first_name, ' ', u.last_name) as member_name,
    u.email, u.contact_number,
    m.fitness_goal, COALESCE(NULLIF(TRIM(m.fitness_goals), ''), m.notes) AS fitness_goals,
    m.assignment_status,
    m.preferred_workout_time,
    b.branch_name
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    JOIN branches b ON u.branch_id = b.branch_id
    WHERE (m.assignment_status IN ('TBA', 'Needs Reassignment') OR m.primary_trainer_id IS NULL)
    AND m.membership_status = 'Active'
    AND u.branch_id = :branch_id
    ORDER BY m.created_at DESC")
    ->bind(':branch_id', $branch_id)
    ->resultSet();

// Get all active trainers
$week_start = date('Y-m-d', strtotime('monday this week'));
$trainers = $db->query("SELECT t.trainer_id,
    CONCAT(u.first_name, ' ', u.last_name) as trainer_name,
    (SELECT GROUP_CONCAT(specialization_name ORDER BY FIELD(proficiency_level,'Primary','Secondary','Certified'), specialization_name SEPARATOR ', ')
       FROM trainer_specializations WHERE trainer_id = t.trainer_id) as specialization,
    t.years_experience,
    t.certifications,
    (SELECT COUNT(*) FROM members WHERE primary_trainer_id = t.trainer_id AND membership_status = 'Active') as member_count,
    COALESCE(tc.current_booked_hours, 0) as current_hours,
    COALESCE(tc.max_hours_per_week, 40) as max_hours,
    (COALESCE(tc.max_hours_per_week, 40) - COALESCE(tc.current_booked_hours, 0)) as available_hours
    FROM trainers t
    JOIN users u ON t.user_id = u.user_id
    LEFT JOIN trainer_capacity tc ON tc.trainer_id = t.trainer_id AND tc.week_start_date = :week_start
    WHERE t.branch_id = :branch_id AND t.is_active = 1
    ORDER BY member_count ASC, trainer_name")
    ->bind(':branch_id', $branch_id)
    ->bind(':week_start', $week_start)
    ->resultSet();

// Get assignment history
$history = $db->query("SELECT l.*, 
    CONCAT(mu.first_name, ' ', mu.last_name) as member_name,
    CONCAT(otu.first_name, ' ', otu.last_name) as old_trainer_name,
    CONCAT(ntu.first_name, ' ', ntu.last_name) as new_trainer_name,
    CONCAT(pu.first_name, ' ', pu.last_name) as performed_by_name
    FROM trainer_assignment_log l
    JOIN members m ON l.member_id = m.member_id
    JOIN users mu ON m.user_id = mu.user_id
    LEFT JOIN trainers ot ON l.old_trainer_id = ot.trainer_id
    LEFT JOIN users otu ON ot.user_id = otu.user_id
    LEFT JOIN trainers nt ON l.new_trainer_id = nt.trainer_id
    LEFT JOIN users ntu ON nt.user_id = ntu.user_id
    LEFT JOIN users pu ON l.performed_by = pu.user_id
    WHERE mu.branch_id = :branch_id
    ORDER BY l.performed_at DESC
    LIMIT 20")
    ->bind(':branch_id', $branch_id)
    ->resultSet();

// Get assigned members
$assigned_members = $db->query("SELECT m.member_id, m.member_code,
    CONCAT(u.first_name, ' ', u.last_name) as member_name,
    u.email,
    m.fitness_goal,
    CONCAT(tu.first_name, ' ', tu.last_name) as trainer_name,
    t.trainer_id,
    m.assignment_status,
    m.assigned_at
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    LEFT JOIN trainers t ON m.primary_trainer_id = t.trainer_id
    LEFT JOIN users tu ON t.user_id = tu.user_id
    WHERE u.branch_id = :branch_id
    AND m.primary_trainer_id IS NOT NULL
    ORDER BY m.assigned_at DESC
    LIMIT 50")
    ->bind(':branch_id', $branch_id)
    ->resultSet();
$dx   = function ($s) { return jcE(html_entity_decode((string)($s ?? ''), ENT_QUOTES, 'UTF-8')); };
$goal = function ($g) { return $g ? ucfirst(str_replace('_', ' ', $g)) : '—'; };
$trainerOptions = function () use ($trainers, $dx) {
    $h = '';
    foreach ($trainers as $t) $h .= '<option value="' . (int)$t['trainer_id'] . '">' . $dx($t['trainer_name']) . ' (' . jcE($t['available_hours']) . ' hrs available)</option>';
    return $h;
};
$actionBadge = [
    'Auto Assign'   => ['info', 'Auto-assigned'],
    'Manual Assign' => ['success', 'Manually assigned'],
    'Reassign'      => ['warning', 'Reassigned'],
    'TBA'           => ['danger', 'Marked TBA'],
];
?>
<!DOCTYPE html>
<html lang="en" class="jc-staff">
<head>
    <?php include __DIR__ . '/../includes/ui_head.php'; /* pinned libraries + jc-ui tokens/theme */ ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manual Trainer Assignment - JC Fitness</title>
</head>
<body>
<main class="jc-standalone">
<div class="jc-page">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Manual trainer assignment</h2>
            <p class="jc-page-sub">Assign and reassign trainers to members · <?= $dx($session->getUserName()) ?>, Club Admin</p>
        </div>
        <div class="jc-page-actions">
            <a href="dashboard.php" class="jc-btn jc-btn--secondary">Back to dashboard</a>
        </div>
    </div>

    <?php if ($message): ?>
    <div class="jc-alert jc-alert--success" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><div><?= jcE($message) ?></div></div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="jc-alert jc-alert--danger" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div><?= jcE($error) ?></div></div>
    <?php endif; ?>

    <!-- Trainer capacity -->
    <section class="jc-card jc-table-card">
        <?= jcTableToolbar(['title' => 'Trainer capacity this week', 'count' => count($trainers), 'noun' => 'active trainer', 'search' => false]) ?>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="maCapacity" data-per-page="10" data-empty-title="No active trainers" data-empty-text="This branch has no active trainers." data-empty-icon="fa-dumbbell">
                <thead><tr><th>Trainer</th><th data-priority="mid">Specialization</th><th class="jc-num">Members</th><th>Hours booked</th><th class="jc-num">Available</th></tr></thead>
                <tbody>
                <?php foreach ($trainers as $trainer):
                    $pct = $trainer['max_hours'] > 0 ? ($trainer['current_hours'] / $trainer['max_hours']) * 100 : 0;
                    $v = $pct < 50 ? 'is-success' : ($pct < 80 ? 'is-warning' : '');
                ?>
                    <tr>
                        <td><?= $dx($trainer['trainer_name']) ?></td>
                        <td data-priority="mid"><div class="jc-clamp-2"><?= $dx($trainer['specialization'] ?? '—') ?></div></td>
                        <td class="jc-num"><?= (int)$trainer['member_count'] ?></td>
                        <td class="jc-col-bar" data-sort="<?= round($pct, 1) ?>">
                            <div class="jc-cell-sub"><?= jcE($trainer['current_hours']) ?> / <?= jcE($trainer['max_hours']) ?> hrs</div>
                            <div class="jc-progress"><span class="<?= $v ?>" style="width:<?= round(min(100, $pct), 1) ?>%"></span></div>
                        </td>
                        <td class="jc-num jc-nowrap"><?= jcE($trainer['available_hours']) ?> hrs</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <nav class="jc-tabbar" role="tablist" aria-label="Assignments">
        <button type="button" class="jc-tabbar-item active" data-bs-toggle="tab" data-bs-target="#tba" role="tab" aria-controls="tba" aria-selected="true">Needs assignment <span class="jc-tabbar-count"><?= count($tba_members) ?></span></button>
        <button type="button" class="jc-tabbar-item" data-bs-toggle="tab" data-bs-target="#assigned" role="tab" aria-controls="assigned" aria-selected="false">Assigned <span class="jc-tabbar-count"><?= count($assigned_members) ?></span></button>
        <button type="button" class="jc-tabbar-item" data-bs-toggle="tab" data-bs-target="#bulk" role="tab" aria-controls="bulk" aria-selected="false">Bulk assignment</button>
        <button type="button" class="jc-tabbar-item" data-bs-toggle="tab" data-bs-target="#history" role="tab" aria-controls="history" aria-selected="false">History</button>
    </nav>

    <div class="tab-content">
        <!-- Needs assignment -->
        <div class="tab-pane fade show active" id="tba" role="tabpanel">
            <?php if (count($tba_members) > 0): ?>
            <div class="jc-grid-2">
            <?php foreach ($tba_members as $member):
                // Simple recommendation based on goal (unchanged rule)
                $g = $member['fitness_goal'];
                $recommended = array_filter($trainers, function ($t) use ($g) {
                    $spec = strtolower($t['specialization'] ?? '');
                    if ($g == 'weight_loss' && strpos($spec, 'weight') !== false) return true;
                    if ($g == 'muscle_gain' && (strpos($spec, 'muscle') !== false || strpos($spec, 'bodybuilding') !== false)) return true;
                    if ($g == 'strength' && strpos($spec, 'strength') !== false) return true;
                    if ($g == 'endurance' && strpos($spec, 'cardio') !== false) return true;
                    if ($g == 'toning' && (strpos($spec, 'tone') !== false || strpos($spec, 'yoga') !== false)) return true;
                    return false;
                });
                $recommended = array_slice($recommended, 0, 3);
                $isTba = $member['assignment_status'] === 'TBA';
            ?>
                <section class="jc-card">
                    <div class="jc-card-header">
                        <div class="jc-card-heading"><h3 class="jc-card-title"><?= $dx($member['member_name']) ?></h3><p class="jc-card-sub"><?= jcE($member['member_code']) ?> · <?= $dx($member['branch_name']) ?></p></div>
                        <div class="jc-card-actions"><span class="jc-badge jc-badge--<?= $isTba ? 'danger' : 'warning' ?>"><?= jcE($member['assignment_status'] ?: 'Unassigned') ?></span></div>
                    </div>
                    <div class="jc-card-body jc-stack">
                        <dl class="jc-kv">
                            <div><dt>Goal</dt><dd><?= jcE($goal($member['fitness_goal'])) ?></dd></div>
                            <div><dt>Phone</dt><dd><?= $dx($member['contact_number'] ?: '—') ?></dd></div>
                        </dl>
                        <?php if (!empty($member['fitness_goals'])): ?>
                        <p class="jc-help jc-clamp-2">“<?= $dx(mb_substr(html_entity_decode((string)$member['fitness_goals'], ENT_QUOTES, 'UTF-8'), 0, 100)) ?>”</p>
                        <?php endif; ?>
                        <?php if ($recommended): ?>
                        <div>
                            <p class="jc-help">Recommended for this goal</p>
                            <div class="jc-chips"><?php foreach ($recommended as $rec): ?><span class="jc-badge jc-badge--success jc-badge--nodot"><?= $dx($rec['trainer_name']) ?></span><?php endforeach; ?></div>
                        </div>
                        <?php endif; ?>
                        <form method="POST" class="jc-stack">
                            <input type="hidden" name="member_id" value="<?= (int)$member['member_id'] ?>">
                            <input type="hidden" name="notify_member" value="1">
                            <div class="jc-form-grid">
                                <div class="jc-form-group">
                                    <label class="jc-label" for="ma_trainer_<?= (int)$member['member_id'] ?>">Trainer <span class="jc-required">*</span></label>
                                    <select class="jc-input" id="ma_trainer_<?= (int)$member['member_id'] ?>" name="trainer_id" required>
                                        <option value="">Select a trainer</option>
                                        <?= $trainerOptions() ?>
                                    </select>
                                </div>
                                <div class="jc-form-group">
                                    <label class="jc-label" for="ma_reason_<?= (int)$member['member_id'] ?>">Reason</label>
                                    <input type="text" class="jc-input" id="ma_reason_<?= (int)$member['member_id'] ?>" name="reason" placeholder="Optional">
                                </div>
                            </div>
                            <div class="jc-form-actions">
                                <button type="submit" name="assign" class="jc-btn jc-btn--primary"><i class="fa-solid fa-user-plus" aria-hidden="true"></i>Assign trainer</button>
                            </div>
                        </form>
                    </div>
                </section>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <section class="jc-card"><?= jcEmpty('All members have trainers', 'No members need an assignment right now.', 'fa-circle-check') ?></section>
            <?php endif; ?>
        </div>

        <!-- Assigned members -->
        <div class="tab-pane fade" id="assigned" role="tabpanel">
            <section class="jc-card jc-table-card">
                <?= jcTableToolbar(['title' => 'Assigned members', 'count' => count($assigned_members), 'noun' => 'member', 'placeholder' => 'Search member, trainer or goal…']) ?>
                <div class="jc-table-wrap">
                    <table class="jc-table" data-jc-table id="maAssigned" data-empty-title="No assigned members found" data-empty-icon="fa-user-check">
                        <thead><tr><th>Member</th><th>Current trainer</th><th data-priority="mid">Goal</th><th data-priority="low">Assigned</th><th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($assigned_members as $member): ?>
                            <tr>
                                <td><div class="jc-cell-name"><?= $dx($member['member_name']) ?></div><div class="jc-cell-sub"><?= jcE($member['member_code']) ?></div></td>
                                <td><?= $dx($member['trainer_name'] ?? 'Not assigned') ?></td>
                                <td data-priority="mid"><?= jcE($goal($member['fitness_goal'])) ?></td>
                                <td data-priority="low" class="jc-nowrap" data-sort="<?= jcE($member['assigned_at']) ?>"><?= $member['assigned_at'] ? jcE(timeAgo($member['assigned_at'])) : '—' ?></td>
                                <td class="jc-col-actions"><div class="jc-row-actions">
                                    <button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-bs-toggle="modal" data-bs-target="#reassignModal"
                                            data-member-id="<?= (int)$member['member_id'] ?>"
                                            data-member-name="<?= $dx($member['member_name']) ?>"
                                            data-current-trainer="<?= $dx($member['trainer_name']) ?>"><i class="fa-solid fa-rotate" aria-hidden="true"></i>Reassign</button>
                                </div></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <!-- Bulk assignment -->
        <div class="tab-pane fade" id="bulk" role="tabpanel">
            <form method="POST" id="bulkForm" class="jc-card jc-table-card">
                <input type="hidden" name="bulk_assign" value="1">
                <div class="jc-card-header">
                    <div class="jc-card-heading"><h3 class="jc-card-title">Bulk assign members to a trainer</h3><p class="jc-card-sub">Tick the members, pick one trainer, then assign</p></div>
                </div>
                <div class="jc-card-body">
                    <div class="jc-form-grid">
                        <div class="jc-form-group">
                            <label class="jc-label" for="bulk_trainer_id">Trainer <span class="jc-required">*</span></label>
                            <select class="jc-input" id="bulk_trainer_id" name="bulk_trainer_id" required>
                                <option value="">Choose a trainer</option>
                                <?= $trainerOptions() ?>
                            </select>
                        </div>
                        <div class="jc-form-group">
                            <label class="jc-label" for="bulk_reason">Reason</label>
                            <input type="text" class="jc-input" id="bulk_reason" name="bulk_reason" placeholder="e.g. New batch assignment">
                        </div>
                    </div>
                </div>
                <div class="jc-table-wrap">
                    <table class="jc-table" data-jc-table id="maBulk" data-no-sort data-no-footer data-per-page="500" data-empty-title="No members need assignment" data-empty-icon="fa-circle-check">
                        <thead><tr>
                            <th class="jc-col-check"><input type="checkbox" class="form-check-input" id="selectAll" aria-label="Select all members"></th>
                            <th>Member</th><th data-priority="mid">Contact</th><th>Goal</th><th>Status</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($tba_members as $member): ?>
                            <tr>
                                <td class="jc-col-check"><input type="checkbox" class="form-check-input member-checkbox" name="member_ids[]" value="<?= (int)$member['member_id'] ?>" aria-label="Select <?= $dx($member['member_name']) ?>"></td>
                                <td><div class="jc-cell-name"><?= $dx($member['member_name']) ?></div><div class="jc-cell-sub"><?= jcE($member['member_code']) ?></div></td>
                                <td data-priority="mid"><?= $dx($member['contact_number'] ?: '—') ?></td>
                                <td><?= jcE($goal($member['fitness_goal'])) ?></td>
                                <td><span class="jc-badge jc-badge--<?= $member['assignment_status'] === 'TBA' ? 'danger' : 'warning' ?>"><?= jcE($member['assignment_status'] ?: 'Unassigned') ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="jc-card-footer jc-card-footer--split">
                    <span class="jc-help" id="bulkCount">0 selected</span>
                    <button type="submit" class="jc-btn jc-btn--primary" id="bulkSubmit"><i class="fa-solid fa-users" aria-hidden="true"></i>Assign selected members</button>
                </div>
            </form>
        </div>

        <!-- History -->
        <div class="tab-pane fade" id="history" role="tabpanel">
            <section class="jc-card jc-table-card">
                <?= jcTableToolbar(['title' => 'Assignment history', 'count' => count($history), 'noun' => 'entry', 'nouns' => 'entries', 'placeholder' => 'Search member, trainer or reason…']) ?>
                <div class="jc-table-wrap">
                    <table class="jc-table" data-jc-table id="maHistory" data-empty-title="No assignment history found" data-empty-icon="fa-clock-rotate-left">
                        <thead><tr><th>Member</th><th>Action</th><th>Change</th><th data-priority="low">Reason</th><th data-priority="mid">By</th><th>When</th></tr></thead>
                        <tbody>
                        <?php foreach ($history as $h): $ab = $actionBadge[$h['action_type']] ?? ['neutral', $h['action_type']]; ?>
                            <tr>
                                <td><?= $dx($h['member_name']) ?></td>
                                <td><span class="jc-badge jc-badge--<?= $ab[0] ?>"><?= jcE($ab[1]) ?></span></td>
                                <td><?php if ($h['old_trainer_name']): ?><span class="jc-text-muted"><?= $dx($h['old_trainer_name']) ?></span> <i class="fa-solid fa-arrow-right jc-text-muted" aria-label="to"></i> <?php endif; ?><?= $dx($h['new_trainer_name'] ?: '—') ?></td>
                                <td data-priority="low"><?= $h['reason'] ? '<div class="jc-clamp-2">' . $dx($h['reason']) . '</div>' : '—' ?></td>
                                <td data-priority="mid"><?= $dx($h['performed_by_name'] ?? 'System') ?></td>
                                <td class="jc-nowrap" data-sort="<?= jcE($h['performed_at']) ?>"><?= jcE(timeAgo($h['performed_at'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</div>
</main>

<!-- Reassign -->
<div class="modal fade" id="reassignModal" tabindex="-1" aria-hidden="true" aria-labelledby="reassignTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="reassignTitle">Reassign trainer</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form method="POST">
                <div class="jc-modal-body jc-stack">
                    <input type="hidden" name="member_id" id="reassign_member_id">
                    <dl class="jc-kv">
                        <div><dt>Member</dt><dd id="reassign_member_name"></dd></div>
                        <div><dt>Current trainer</dt><dd id="reassign_current_trainer"></dd></div>
                    </dl>
                    <div class="jc-form-group">
                        <label class="jc-label" for="reassign_trainer">New trainer <span class="jc-required">*</span></label>
                        <select class="jc-input" id="reassign_trainer" name="trainer_id" required>
                            <option value="">Choose a trainer</option>
                            <?= $trainerOptions() ?>
                        </select>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="reassign_reason">Reason <span class="jc-required">*</span></label>
                        <textarea class="jc-input" id="reassign_reason" name="reason" rows="2" required></textarea>
                    </div>
                    <label class="jc-check"><input type="checkbox" class="form-check-input" name="notify_member" id="notifyMember" checked><span>Notify the member about the reassignment</span></label>
                </div>
                <div class="jc-modal-footer">
                    <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="assign" class="jc-btn jc-btn--primary">Reassign trainer</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var all = document.getElementById('selectAll');
    var boxes = document.querySelectorAll('.member-checkbox');
    function syncCount() {
        var n = Array.prototype.filter.call(boxes, function (cb) { return cb.checked; }).length;
        document.getElementById('bulkCount').textContent = n + ' selected';
        if (all) { all.checked = n > 0 && n === boxes.length; all.indeterminate = n > 0 && n < boxes.length; }
    }
    if (all) all.addEventListener('change', function () { boxes.forEach(function (cb) { cb.checked = all.checked; }); syncCount(); });
    boxes.forEach(function (cb) { cb.addEventListener('change', syncCount); });

    // Bulk assign asks first (was a native confirm())
    var bulk = document.getElementById('bulkForm');
    if (bulk) bulk.addEventListener('submit', function (e) {
        if (bulk._confirmed) return;
        e.preventDefault();
        var n = Array.prototype.filter.call(boxes, function (cb) { return cb.checked; }).length;
        var sel = document.getElementById('bulk_trainer_id');
        var trainer = sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].text.replace(/\s*\(.*\)$/, '') : '';
        jcConfirm({ title: 'Assign selected members?', text: n + ' member' + (n === 1 ? '' : 's') + ' will be assigned to ' + trainer + '.', confirmText: 'Assign', variant: 'info' })
            .then(function (ok) {
                if (!ok) return;
                bulk._confirmed = true;
                jcBtnLoading(document.getElementById('bulkSubmit'), true);
                bulk.submit();
            });
    });

    // Reassign modal data
    var modal = document.getElementById('reassignModal');
    if (modal) modal.addEventListener('show.bs.modal', function (event) {
        var button = event.relatedTarget;
        if (!button) return;
        document.getElementById('reassign_member_id').value = button.getAttribute('data-member-id');
        document.getElementById('reassign_member_name').textContent = button.getAttribute('data-member-name');
        document.getElementById('reassign_current_trainer').textContent = button.getAttribute('data-current-trainer') || 'Not assigned';
    });
}());
</script>
</body>
</html>
