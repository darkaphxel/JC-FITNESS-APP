<?php
// ============================================
// ASSIGN PRIMARY TRAINER TO MEMBERS
// Brand Ambassador assigns trainers (not schedules)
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

// Handle trainer assignment
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['assign_trainer'])) {
    $member_id = (int)$_POST['member_id'];
    // FIX: was $_POST['ambassador_id'] — form field renamed to trainer_id to match schema
    $trainer_id = (int)$_POST['trainer_id'];
    $reason = $_POST['reason'] ?? 'Manual assignment';

    if (!isMemberPremium($member_id)) {
        $error = "This member has no personal training. Sell them a PT package first (Payments › Sell PT package) — you pick their trainer in the same step.";
    } else {
        // The dropdown was rendered from a page load that may be stale by now
        // (another assignment could have used up the trainer's capacity since) —
        // re-verify server-side rather than trusting whatever the form posted.
        $week_start = date('Y-m-d', strtotime('monday this week'));
        $trainerCheck = $db->query("SELECT t.is_active,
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

        if (!$trainerCheck || !$trainerCheck['is_active']) {
            $error = "Selected trainer is no longer active.";
        } elseif ($trainerCheck['on_leave'] > 0) {
            $error = "Selected trainer is currently on approved leave.";
        } elseif ($trainerCheck['available_hours'] < 2) {
            $error = "Selected trainer no longer has enough available hours this week — pick another trainer.";
        }
    }

    if (!$error) {
    try {
        $db->beginTransaction();

        // FIX: was 'primary_ambassador_id' — correct column is 'primary_trainer_id'
        $old = $db->query("SELECT primary_trainer_id FROM members WHERE member_id = :member_id")
                  ->bind(':member_id', $member_id)
                  ->single();
        $old_trainer_id = $old['primary_trainer_id'] ?? null;
        
        // FIX: was updating 'primary_ambassador_id' — correct column is 'primary_trainer_id'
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
        
        // FIX: trainer_assignment_log columns were wrong (old/new_ambassador_id don't exist)
        $db->query("INSERT INTO trainer_assignment_log 
                    (member_id, old_trainer_id, new_trainer_id, action_type, reason, performed_by)
                    VALUES (:member_id, :old_trainer, :new_trainer, 'Manual Assign', :reason, :user_id)")
            ->bind(':member_id', $member_id)
            ->bind(':old_trainer', $old_trainer_id)
            ->bind(':new_trainer', $trainer_id)
            ->bind(':reason', $reason)
            ->bind(':user_id', $user_id)
            ->execute();
        
        // Get member info for notification
        $member = $db->query("SELECT u.user_id, u.first_name, u.last_name 
                              FROM members m
                              JOIN users u ON m.user_id = u.user_id
                              WHERE m.member_id = :member_id")
                     ->bind(':member_id', $member_id)
                     ->single();
        
        // FIX: was querying 'trainers.ambassador_id' — correct PK is 'trainers.trainer_id'
        $trainer = $db->query("SELECT u.first_name, u.last_name FROM trainers t
                              JOIN users u ON t.user_id = u.user_id
                              WHERE t.trainer_id = :trainer_id")
                      ->bind(':trainer_id', $trainer_id)
                      ->single();
        
        // Send notification to member
        $db->query("INSERT INTO notifications 
                    (user_id, notification_type, subject, message, reference_type, reference_id)
                    VALUES (:user_id, 'In-App', 'Trainer Assigned', 
                    :message, 'trainer_assignment', :member_id)")
            ->bind(':user_id', $member['user_id'])
            ->bind(':message', "You have been assigned to trainer {$trainer['first_name']} {$trainer['last_name']}. Your trainer will schedule your training sessions with you.")
            ->bind(':member_id', $member_id)
            ->execute();

        $db->commit();
        $message = "Trainer assigned successfully! The trainer was notified to schedule the member's sessions.";
        
    } catch (Exception $e) {
        $db->rollback();
        $error = "Failed to assign trainer: " . $e->getMessage();
    }
    }
}

// Get members needing assignment
// FIX: was filtering on 'primary_ambassador_id' — correct column is 'primary_trainer_id'
$unassigned_members = $db->query("SELECT m.member_id, m.member_code,
    CONCAT(u.first_name, ' ', u.last_name) as member_name,
    u.email, u.contact_number,
    m.fitness_goal,
    m.preferred_workout_time,
    m.workout_days,
    m.workout_time
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    WHERE u.branch_id = :branch_id
    AND m.membership_status = 'Active'
    AND (m.primary_trainer_id IS NULL OR m.assignment_status = 'TBA')
    ORDER BY m.created_at DESC")
    ->bind(':branch_id', $branch_id)
    ->resultSet();

// Get all active trainers with their current load AND proficiency tiers
// Used both for the workload overview and the assignment dropdown.
$trainers = $db->query("SELECT t.trainer_id,
    CONCAT(u.first_name, ' ', u.last_name) as trainer_name,
    (SELECT GROUP_CONCAT(specialization_name ORDER BY FIELD(proficiency_level,'Primary','Secondary','Certified'), specialization_name SEPARATOR ', ')
       FROM trainer_specializations WHERE trainer_id = t.trainer_id) as specialization,
    t.years_experience,
    (SELECT COUNT(*) FROM members WHERE primary_trainer_id = t.trainer_id AND membership_status = 'Active') as current_members,
    (SELECT COUNT(*) FROM trainer_availability WHERE trainer_id = t.trainer_id) as availability_slots,
    (SELECT GROUP_CONCAT(ts2.proficiency_level, ':', ts2.specialization_name ORDER BY FIELD(ts2.proficiency_level,'Primary','Secondary','Certified') SEPARATOR '|')
       FROM trainer_specializations ts2 WHERE ts2.trainer_id = t.trainer_id) as proficiency_summary
    FROM trainers t
    JOIN users u ON t.user_id = u.user_id
    WHERE t.branch_id = :branch_id AND t.is_active = 1
    ORDER BY current_members ASC")
    ->bind(':branch_id', $branch_id)
    ->resultSet();

// Get recently assigned members
// FIX: was joining on 'primary_ambassador_id' / 'ambassador_id' — corrected to 'primary_trainer_id' / 'trainer_id'
$assigned_members = $db->query("SELECT m.member_id, m.member_code,
    CONCAT(u.first_name, ' ', u.last_name) as member_name,
    m.fitness_goal,
    m.preferred_workout_time,
    m.workout_days,
    CONCAT(tu.first_name, ' ', tu.last_name) as trainer_name,
    m.assigned_at,
    au.first_name as assigned_by_first,
    au.last_name as assigned_by_last
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    LEFT JOIN trainers t ON m.primary_trainer_id = t.trainer_id
    LEFT JOIN users tu ON t.user_id = tu.user_id
    LEFT JOIN users au ON m.assigned_by = au.user_id
    WHERE u.branch_id = :branch_id
    AND m.primary_trainer_id IS NOT NULL
    ORDER BY m.assigned_at DESC
    LIMIT 20")
    ->bind(':branch_id', $branch_id)
    ->resultSet();

/**
 * getTrainerRecommendation
 * Returns up to 3 ranked trainer suggestions for a given member goal.
 * Scoring mirrors the stored procedure tier logic:
 *   Primary match   → +60 base
 *   Secondary/Certified match → +20 base
 *   Over-capacity Primary    → −20 penalty
 *   Each matching specialization → +5 bonus
 *   Each active member        → −1 penalty (load balancing)
 */
function getTrainerRecommendation($member_goal, $trainers) {
    $recommendations = [];

    // Goal → required specialization keywords (same as goal_specialization_matrix)
    $goal_spec_map = [
        'weight_loss' => ['weight loss', 'hiit', 'cardio', 'fat burning'],
        'muscle_gain' => ['bodybuilding', 'weight training', 'strength', 'hypertrophy'],
        'strength'    => ['strength', 'powerlifting', 'weight training', 'compound'],
        'endurance'   => ['endurance', 'cardio', 'hiit', 'marathon'],
        'toning'      => ['toning', 'pilates', 'yoga', 'bodyweight', 'sculpt'],
    ];

    $keywords = $goal_spec_map[$member_goal] ?? [];
    if (empty($keywords)) return [];

    foreach ($trainers as $trainer) {
        $prof_summary = $trainer['proficiency_summary'] ?? '';
        $entries      = $prof_summary ? explode('|', $prof_summary) : [];

        $best_tier  = null;
        $match_count = 0;

        foreach ($entries as $entry) {
            [$level, $spec] = explode(':', $entry, 2) + [null, null];
            if (!$spec) continue;

            $spec_lower = strtolower($spec);
            foreach ($keywords as $kw) {
                if (strpos($spec_lower, $kw) !== false) {
                    $match_count++;
                    // Record highest tier found (Primary > Secondary/Certified)
                    if ($level === 'Primary') {
                        $best_tier = 'Primary';
                    } elseif ($best_tier !== 'Primary') {
                        $best_tier = $level; // Secondary or Certified
                    }
                    break;
                }
            }
        }

        if (!$best_tier) continue; // No specialization match at any tier

        $base      = $best_tier === 'Primary' ? 60 : 20;
        $over_cap  = $trainer['current_members'] >= TRAINER_MEMBER_CAP_DISPLAY;
        if ($best_tier === 'Primary' && $over_cap) $base -= 20;

        $score = $base + ($match_count * 5) - $trainer['current_members'];

        $recommendations[] = [
            'trainer_id'        => $trainer['trainer_id'],
            'trainer_name'      => $trainer['trainer_name'],
            'proficiency_level' => $best_tier,
            'over_capacity'     => $over_cap,
            'score'             => $score,
        ];
    }

    usort($recommendations, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($recommendations, 0, 3);
}
$dx   = function ($s) { return jcE(html_entity_decode((string)($s ?? ''), ENT_QUOTES, 'UTF-8')); };
$goal = function ($g) { return $g ? ucfirst(str_replace('_', ' ', $g)) : '—'; };
$cap  = TRAINER_MEMBER_CAP_DISPLAY;
?>
<!DOCTYPE html>
<html lang="en" class="jc-staff">
<head>
    <?php include __DIR__ . '/../includes/ui_head.php'; /* pinned libraries + jc-ui tokens/theme */ ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assign Trainers - JC Fitness</title>
</head>
<body>
<main class="jc-standalone">
<div class="jc-page">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Assign primary trainers</h2>
            <p class="jc-page-sub">Members the auto-assignment could not match, and the latest assignments</p>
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

    <!-- Trainer workload -->
    <section class="jc-card jc-table-card">
        <?= jcTableToolbar(['title' => 'Trainer workload', 'count' => count($trainers), 'noun' => 'active trainer', 'search' => false]) ?>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="atWorkload" data-per-page="10" data-empty-title="No active trainers" data-empty-text="This branch has no active trainers." data-empty-icon="fa-dumbbell">
                <thead><tr><th>Trainer</th><th data-priority="mid">Specialization</th><th class="jc-num">Members</th><th data-nosort>Load</th></tr></thead>
                <tbody>
                <?php foreach ($trainers as $trainer):
                    $load = min(100, ($trainer['current_members'] / $cap) * 100);
                    $v = $trainer['current_members'] >= $cap ? '' : ($trainer['current_members'] >= $cap * 0.8 ? 'is-warning' : 'is-success');
                ?>
                    <tr>
                        <td><?= $dx($trainer['trainer_name']) ?></td>
                        <td data-priority="mid"><div class="jc-clamp-2"><?= $dx($trainer['specialization'] ?? '—') ?></div></td>
                        <td class="jc-num jc-nowrap" data-sort="<?= (int)$trainer['current_members'] ?>"><?= (int)$trainer['current_members'] ?> / <?= (int)$cap ?></td>
                        <td class="jc-col-bar"><div class="jc-progress" title="<?= round($load) ?>% of the <?= (int)$cap ?>-member cap"><span class="<?= $v ?>" style="width:<?= round($load, 1) ?>%"></span></div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <nav class="jc-tabbar" role="tablist" aria-label="Assignments">
        <button type="button" class="jc-tabbar-item active" data-bs-toggle="tab" data-bs-target="#unassigned" role="tab" aria-controls="unassigned" aria-selected="true">Unassigned <span class="jc-tabbar-count"><?= count($unassigned_members) ?></span></button>
        <button type="button" class="jc-tabbar-item" data-bs-toggle="tab" data-bs-target="#assigned" role="tab" aria-controls="assigned" aria-selected="false">Recently assigned <span class="jc-tabbar-count"><?= count($assigned_members) ?></span></button>
    </nav>

    <div class="tab-content">
        <!-- Unassigned members -->
        <div class="tab-pane fade show active" id="unassigned" role="tabpanel">
            <?php if (count($unassigned_members) > 0): ?>
            <div class="jc-stack">
                <div class="jc-alert jc-alert--warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                    <div><strong>These members reached Tier 4 (TBA)</strong> — the auto-assignment found no trainer in this branch with a Primary, Secondary or Certified specialization matching their goal. Coordinate with management to update trainer specializations or the goal matrix, and assign manually below in the meantime.</div>
                </div>
                <div class="jc-grid-2">
                <?php foreach ($unassigned_members as $member):
                    $recommendations = getTrainerRecommendation($member['fitness_goal'], $trainers);
                ?>
                    <section class="jc-card">
                        <div class="jc-card-header">
                            <div class="jc-card-heading"><h3 class="jc-card-title"><?= $dx($member['member_name']) ?></h3><p class="jc-card-sub"><?= jcE($member['member_code']) ?></p></div>
                        </div>
                        <div class="jc-card-body jc-stack">
                            <dl class="jc-kv">
                                <div><dt>Goal</dt><dd><?= jcE($goal($member['fitness_goal'])) ?></dd></div>
                                <div><dt>Preferred time</dt><dd><?= $dx($member['preferred_workout_time'] ?? 'Any') ?></dd></div>
                                <div><dt>Days per week</dt><dd><?= (int)($member['workout_days'] ?? 3) ?></dd></div>
                                <div><dt>Session length</dt><dd><?= (int)($member['workout_time'] ?? 60) ?> min</dd></div>
                            </dl>
                            <?php if (!empty($recommendations)): ?>
                            <div>
                                <p class="jc-help">Recommended trainers</p>
                                <div class="jc-chips">
                                <?php foreach ($recommendations as $rec): ?>
                                    <span class="jc-badge jc-badge--<?= $rec['over_capacity'] ? 'warning' : ($rec['proficiency_level'] === 'Primary' ? 'success' : 'info') ?> jc-badge--nodot"><?= $dx($rec['trainer_name']) ?> · <?= jcE($rec['proficiency_level']) ?><?= $rec['over_capacity'] ? ' · over cap' : '' ?></span>
                                <?php endforeach; ?>
                                </div>
                            </div>
                            <?php endif; ?>
                            <!-- Manual assignment is only for genuine TBA cases (Tier 4); auto-assignment handles the rest -->
                            <form method="POST" class="jc-stack">
                                <input type="hidden" name="member_id" value="<?= (int)$member['member_id'] ?>">
                                <div class="jc-form-grid">
                                    <div class="jc-form-group">
                                        <label class="jc-label" for="at_trainer_<?= (int)$member['member_id'] ?>">Trainer <span class="jc-required">*</span></label>
                                        <select class="jc-input" id="at_trainer_<?= (int)$member['member_id'] ?>" name="trainer_id" required>
                                            <option value="">Select a trainer</option>
                                            <?php foreach ($trainers as $t):
                                                // Best proficiency tier this trainer has (any specialization)
                                                $tier_label = '';
                                                foreach (($t['proficiency_summary'] ? explode('|', $t['proficiency_summary']) : []) as $pe) {
                                                    [$lvl] = explode(':', $pe, 2) + [null, null];
                                                    if ($lvl === 'Primary') { $tier_label = 'Primary'; break; }
                                                    if (in_array($lvl, ['Secondary', 'Certified'])) $tier_label = $lvl;
                                                }
                                            ?>
                                            <option value="<?= (int)$t['trainer_id'] ?>"><?= $dx($t['trainer_name']) ?> (<?= (int)$t['current_members'] ?> members<?= $t['current_members'] >= $cap ? ', over cap' : '' ?>)<?= $tier_label ? ' — ' . $tier_label : '' ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="jc-form-group">
                                        <label class="jc-label" for="at_reason_<?= (int)$member['member_id'] ?>">Reason</label>
                                        <input type="text" class="jc-input" id="at_reason_<?= (int)$member['member_id'] ?>" name="reason" placeholder="Optional">
                                    </div>
                                </div>
                                <div class="jc-form-actions">
                                    <button type="submit" name="assign_trainer" class="jc-btn jc-btn--primary"><i class="fa-solid fa-user-plus" aria-hidden="true"></i>Assign primary trainer</button>
                                </div>
                            </form>
                        </div>
                    </section>
                <?php endforeach; ?>
                </div>
            </div>
            <?php else: ?>
            <section class="jc-card"><?= jcEmpty('All members have trainers', 'No members need a trainer assignment right now.', 'fa-circle-check') ?></section>
            <?php endif; ?>
        </div>

        <!-- Recently assigned -->
        <div class="tab-pane fade" id="assigned" role="tabpanel">
            <section class="jc-card jc-table-card">
                <?= jcTableToolbar(['title' => 'Recently assigned', 'count' => count($assigned_members), 'noun' => 'member', 'placeholder' => 'Search member, trainer or goal…']) ?>
                <div class="jc-table-wrap">
                    <table class="jc-table" data-jc-table id="atAssigned" data-empty-title="No assigned members yet" data-empty-icon="fa-user-check">
                        <thead><tr><th>Member</th><th>Trainer</th><th data-priority="mid">Goal</th><th data-priority="low">Preferred time</th><th data-priority="low">Assigned by</th><th>Assigned</th></tr></thead>
                        <tbody>
                        <?php foreach ($assigned_members as $m): ?>
                            <tr>
                                <td><div class="jc-cell-name"><?= $dx($m['member_name']) ?></div><div class="jc-cell-sub"><?= jcE($m['member_code']) ?></div></td>
                                <td><?= $dx($m['trainer_name'] ?? '—') ?></td>
                                <td data-priority="mid"><?= jcE($goal($m['fitness_goal'])) ?></td>
                                <td data-priority="low"><?= $dx($m['preferred_workout_time'] ?? 'Any') ?></td>
                                <td data-priority="low"><?= $dx(trim(($m['assigned_by_first'] ?? '') . ' ' . ($m['assigned_by_last'] ?? '')) ?: '—') ?></td>
                                <td class="jc-nowrap" data-sort="<?= jcE($m['assigned_at']) ?>"><?= $m['assigned_at'] ? jcE(timeAgo($m['assigned_at'])) : '—' ?></td>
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
</body>
</html>
