<?php
require_once '../includes/session.php';
require_once '../includes/auth.php';

header('Content-Type: application/json');
if (!$session->isLoggedIn() || $session->getUserRole() !== 'trainer') {
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit();
}

$day_id    = (int)$_GET['day_id'];
$member_id = (int)($_GET['member_id'] ?? 0);
$db = Database::getInstance();

$trainer = $db->query("SELECT trainer_id FROM trainers WHERE user_id = :uid")
    ->bind(':uid', $_SESSION['user_id'])->single();
if (!$trainer) {
    echo json_encode(['success' => false, 'message' => 'Trainer profile not found']);
    exit();
}

// Verify the member is actually assigned to the requesting trainer, and that
// the workout day belongs to a program for that same member — without this,
// any trainer could pass an arbitrary day_id/member_id to view another
// trainer's member's exercise/weight history. Checked via primary_trainer_id
// (the same ownership boundary every other trainer page uses), not
// workout_programs.trainer_id — a member's active program can legitimately
// have been created by a prior trainer before reassignment, and
// record_session.php already allows recording against it.
$owns_day = $db->query("
    SELECT 1 FROM workout_days wd
    JOIN workout_programs wp ON wd.program_id = wp.program_id
    JOIN members m ON wp.member_id = m.member_id
    WHERE wd.day_id = :did AND wp.member_id = :mid AND m.primary_trainer_id = :tid
")->bind(':did', $day_id)->bind(':mid', $member_id)->bind(':tid', $trainer['trainer_id'])->single();

if (!$owns_day) {
    echo json_encode(['success' => false, 'message' => 'Workout day not found or not assigned to you']);
    exit();
}

$exercises = $db->query("
    SELECT we.*, e.exercise_name, e.instructions, e.difficulty, e.exercise_id,
           (SELECT el.weight_used
            FROM exercise_logs el
            WHERE el.workout_exercise_id = we.workout_exercise_id
              AND el.member_id = :member_id
            ORDER BY el.log_date DESC
            LIMIT 1) AS last_weight,
           (SELECT el.log_date
            FROM exercise_logs el
            WHERE el.workout_exercise_id = we.workout_exercise_id
              AND el.member_id = :member_id2
            ORDER BY el.log_date DESC
            LIMIT 1) AS last_used_date
    FROM workout_exercises we
    JOIN exercises e ON we.exercise_id = e.exercise_id
    WHERE we.day_id = :day_id
    ORDER BY we.order_number
")->bind(':day_id', $day_id)
  ->bind(':member_id', $member_id)
  ->bind(':member_id2', $member_id)
  ->resultSet();

if (empty($exercises)) {
    echo json_encode(['success' => false, 'message' => 'No exercises found']);
    exit();
}

$difficulty_defaults = ['beginner' => 10, 'intermediate' => 20, 'advanced' => 35];

$html = '';
foreach ($exercises as $ex) {
    $last_weight = $ex['last_weight'] ?? 0;
    $last_date   = $ex['last_used_date'] ?? null;

    if ($last_weight > 0) {
        $weight_hint  = 'Last used: ' . $last_weight . ' kg on ' . $last_date;
        $input_value  = $last_weight;
        $badge_class  = 'badge-success';
        $badge_label  = 'Last: ' . $last_weight . ' kg';
    } else {
        $input_value  = $difficulty_defaults[$ex['difficulty'] ?? 'beginner'] ?? 10;
        $weight_hint  = 'No history — suggested: ~' . $input_value . ' kg';
        $badge_class  = 'badge-warning';
        $badge_label  = 'Suggested';
    }

    $html .= '<div class="exercise-item border rounded-3 mb-3" style="padding:16px; border-left:3px solid var(--red,#dc3545) !important;">
        <div class="row align-items-center">
            <div class="col-md-4">
                <div class="form-check">
                    <input class="form-check-input exercise-checkbox" type="checkbox"
                           name="exercises[' . $ex['workout_exercise_id'] . '][completed]" value="1"
                           id="ex_' . $ex['workout_exercise_id'] . '" checked>
                    <label class="form-check-label fw-semibold" for="ex_' . $ex['workout_exercise_id'] . '">
                        ' . htmlspecialchars($ex['exercise_name']) . '
                    </label>
                    <div class="small text-muted">
                        Target: ' . $ex['sets'] . ' sets x ' . $ex['reps'] . ' reps
                    </div>
                </div>
                <input type="hidden"
                       name="exercises[' . $ex['workout_exercise_id'] . '][exercise_id]"
                       value="' . $ex['exercise_id'] . '">
            </div>
            <div class="col-md-8">
                <div class="row g-2">
                    <div class="col-sm-4 col-6">
                        <label style="font-size:0.8rem;font-weight:600;color:var(--text-muted);" class="d-block">Sets</label>
                        <input type="number" class="form-control form-control-sm"
                               name="exercises[' . $ex['workout_exercise_id'] . '][sets]" value="' . $ex['sets'] . '" min="0">
                    </div>
                    <div class="col-sm-4 col-6">
                        <label style="font-size:0.8rem;font-weight:600;color:var(--text-muted);" class="d-block">Reps</label>
                        <input type="text" class="form-control form-control-sm"
                               name="exercises[' . $ex['workout_exercise_id'] . '][reps]" value="' . $ex['reps'] . '">
                    </div>
                    <div class="col-sm-4 col-12">
                        <label style="font-size:0.8rem;font-weight:600;color:var(--text-muted);" class="d-block">
                            Weight (kg)
                            <span class="badge ' . $badge_class . ' ms-1" style="font-size:9px;">' . $badge_label . '</span>
                        </label>
                        <input type="number" class="form-control form-control-sm" step="2.5"
                               name="exercises[' . $ex['workout_exercise_id'] . '][weight]"
                               value="' . $input_value . '">
                        <div class="small text-muted mt-1">' . $weight_hint . '</div>
                    </div>
                </div>
            </div>
        </div>
    </div>';
}

// ── Fetch last body weight log for this member ───────────────
$last_wlog = $db->query("
    SELECT body_weight, log_date
    FROM member_weight_logs
    WHERE member_id = :mid
    ORDER BY log_date DESC
    LIMIT 1
")->bind(':mid', $member_id)->single();

echo json_encode([
    'success'          => true,
    'html'             => $html,
    'last_body_weight' => $last_wlog['body_weight'] ?? null,
    'last_weight_date' => $last_wlog ? date('M j, Y', strtotime($last_wlog['log_date'])) : null,
]);