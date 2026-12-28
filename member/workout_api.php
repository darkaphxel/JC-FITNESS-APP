<?php
// ============================================
// WORKOUT API - Handles AJAX requests from workout.php
// ============================================

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once __DIR__ . '/workout_helpers.php';

header('Content-Type: application/json');
if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        // fallback: instantiate if no singleton
        $session = new Session();
    } else {
        $session = null;
    }
}

if (!$session || !$session->isLoggedIn() || $session->getUserRole() !== 'member') {
    http_response_code(401); // session_guard.php sends the tab to login on 401
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit();
}
$user_id = $session->getUserId();
$db = Database::getInstance();

// Get member_id and membership status
$member = $db->query("SELECT m.member_id, m.membership_status, m.membership_end_date FROM members m WHERE m.user_id = :user_id")
             ->bind(':user_id', $user_id)
             ->single();

if (!$member) {
    echo json_encode(['success' => false, 'message' => 'Member not found']);
    exit();
}

$member_id          = $member['member_id'];
$action             = $_GET['action'] ?? $_POST['action'] ?? '';

// Locked members (past the grace period, or not Active) can't use the
// workout API at all; expiring/grace members keep full access.
require_once __DIR__ . '/membership_gate.php';
jcGate('json');

// Writes only come from the portal's own fetch() calls: a form on another site
// can post here with the member's cookie, but it can't add this header.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'xmlhttprequest') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit();
}

const WK_LEVELS = ['beginner', 'intermediate', 'advanced'];

/** "62.5" / "18" / "45" — a record's value as stored in progress_milestones. */
function wk_api_num($v): string {
    return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
}

switch ($action) {
    
    case 'generate':
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $split_key = $input['split_key'] ?? $_POST['split_key'] ?? null;

        error_log("Generate action called for member_id: $member_id, split_key: " . ($split_key ?? '(default)'));

        $program_id = autoGenerateWorkoutForMember($member_id, $split_key);

        if ($program_id) {
            $status = getMemberWorkoutStatus($member_id);
            error_log("Generate successful: program_id=$program_id");
            echo json_encode([
                'success'    => true,
                'program_id' => $program_id,
                'cycle_id'   => $status['current_cycle_id'] ?? null,
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to generate workout. Please try again.']);
        }
        break;
    
    case 'regenerate':
        error_log("Regenerate action called");
        
        $input = json_decode(file_get_contents('php://input'), true);
        $cycle_id = $input['cycle_id'] ?? 0;
        $focus = $input['focus'] ?? null;
        $difficulty = $input['difficulty'] ?? null;
        $split_key = $input['split_key'] ?? null;
        
        if (!in_array($difficulty, ['easier', 'harder'], true)) $difficulty = null;
        // The Adjust plan sheet picks a level outright; "easier"/"harder" stays for older tabs
        if (in_array($input['level'] ?? null, WK_LEVELS, true)) $difficulty = $input['level'];
        $focus = is_string($focus) && trim($focus) !== '' ? mb_substr(trim($focus), 0, 40) : null;

        // No tracking cycle yet (older plans) — reuse this member's latest one;
        // regenerateWorkout() creates a fresh one if there's none at all.
        if (!$cycle_id) {
            $latest_cycle = $db->query("SELECT cycle_id FROM member_workout_cycles
                                        WHERE member_id = :mid ORDER BY cycle_id DESC LIMIT 1")
                               ->bind(':mid', $member_id)->single();
            $cycle_id = (int)($latest_cycle['cycle_id'] ?? 0);
        }

        $result = regenerateWorkout($member_id, $cycle_id, $focus, $difficulty, $split_key);
        echo json_encode($result);
        break;
    
    case 'get_regen_status':
        $quota = getWorkoutRegenQuota($member_id);
        echo json_encode(array_merge(['success' => true, 'limit_hit' => !$quota['allowed']], $quota));
        break;

    case 'get_split_templates':
        echo json_encode([
            'success'   => true,
            'templates' => getWorkoutSplitTemplates(),
        ]);
        break;


    case 'initialize_cycle':
        $input = json_decode(file_get_contents('php://input'), true);
        $program_id = $input['program_id'] ?? 0;
        
        if (!$program_id) {
            echo json_encode(['success' => false, 'message' => 'Program ID required']);
            break;
        }
        
        $program = $db->query("SELECT program_id, member_id, frequency_per_week 
                               FROM workout_programs 
                               WHERE program_id = :pid AND member_id = :mid AND is_active = 1")
                      ->bind(':pid', $program_id)
                      ->bind(':mid', $member_id)
                      ->single();
        
        if (!$program) {
            echo json_encode(['success' => false, 'message' => 'Program not found or not active']);
            break;
        }
        
        $current_week = date('W');
        $current_year = date('Y');
        
        $existing = $db->query("SELECT cycle_id FROM member_workout_cycles 
                                WHERE member_id = :mid AND cycle_week = :week AND cycle_year = :year")
                       ->bind(':mid', $member_id)
                       ->bind(':week', $current_week)
                       ->bind(':year', $current_year)
                       ->single();
        
        if ($existing) {
            echo json_encode(['success' => true, 'cycle_id' => $existing['cycle_id'], 'message' => 'Cycle already exists']);
            break;
        }
        
        $rotation = (($current_week % 4) + 1);
        $db->query("INSERT INTO member_workout_cycles 
                    (member_id, cycle_week, cycle_year, focus_rotation, status, generated_at)
                    VALUES (:mid, :week, :year, :rotation, 'active', NOW())")
           ->bind(':mid', $member_id)
           ->bind(':week', $current_week)
           ->bind(':year', $current_year)
           ->bind(':rotation', $rotation)
           ->execute();
        
        $cycle_id = $db->lastInsertId();
        
        $db->query("INSERT INTO member_workout_status (member_id, current_cycle_id, preferred_workout_days, last_workout_generated)
                    VALUES (:mid, :cid, :days, CURDATE())
                    ON DUPLICATE KEY UPDATE 
                    current_cycle_id = VALUES(current_cycle_id), 
                    last_workout_generated = CURDATE()")
           ->bind(':mid', $member_id)
           ->bind(':cid', $cycle_id)
           ->bind(':days', $program['frequency_per_week'] ?? 4)
           ->execute();
        
        echo json_encode(['success' => true, 'cycle_id' => $cycle_id, 'message' => 'Workout tracking initialized']);
        break;
    
    case 'get_alternative_exercises':
        // Most of the library has no category_id, so matching on it alone
        // returned nothing for ~3 in 4 exercises. Match on the muscle group
        // (category, else inferred from the name), then rank by how close the
        // movement is. Excludes what's already on that day and name duplicates.
        $exercise_id = (int)($_GET['exercise_id'] ?? 0);
        $day_id      = (int)($_GET['day_id'] ?? 0);

        if (!$exercise_id) {
            echo json_encode(['success' => false, 'message' => 'Exercise ID required']);
            break;
        }

        $all = $db->query("SELECT e.exercise_id, e.exercise_name, e.category_id, e.equipment_id, e.difficulty,
                                  e.movement_type, e.gif_url, e.image_url, ec.category_name, eq.equipment_name
                           FROM exercises e
                           LEFT JOIN exercise_categories ec ON ec.category_id = e.category_id
                           LEFT JOIN equipment_types eq ON eq.equipment_id = e.equipment_id")
                  ->resultSet();
        $current = null;
        foreach ($all as $row) {
            if ((int)$row['exercise_id'] === $exercise_id) { $current = $row; break; }
        }
        if (!$current) {
            echo json_encode(['success' => false, 'message' => 'Exercise not found']);
            break;
        }

        $exclude_ids = [$exercise_id => true];
        $exclude_names = [strtolower(trim($current['exercise_name'])) => true];
        if ($day_id) {
            $on_day = $db->query("SELECT e.exercise_id, e.exercise_name
                                  FROM workout_exercises we
                                  JOIN workout_days wd ON wd.day_id = we.day_id
                                  JOIN workout_programs wp ON wp.program_id = wd.program_id
                                  JOIN exercises e ON e.exercise_id = we.exercise_id
                                  WHERE we.day_id = :did AND wp.member_id = :mid")
                         ->bind(':did', $day_id)->bind(':mid', $member_id)->resultSet();
            foreach ($on_day as $r) {
                $exclude_ids[(int)$r['exercise_id']] = true;
                $exclude_names[strtolower(trim($r['exercise_name']))] = true;
            }
        }

        $level = $db->query("SELECT difficulty_level FROM workout_programs
                             WHERE member_id = :mid AND is_active = 1 AND created_by = 'system'
                             ORDER BY created_at DESC LIMIT 1")
                    ->bind(':mid', $member_id)->single()['difficulty_level'] ?? null;

        $group    = wk_muscle_group($current['category_name'], $current['exercise_name']);
        $cur_eq   = wk_equipment($current);
        $scored   = [];
        $seen     = [];
        foreach ($all as $row) {
            $name_key = strtolower(trim($row['exercise_name']));
            if (isset($exclude_ids[(int)$row['exercise_id']]) || isset($exclude_names[$name_key])) continue;
            if (wk_muscle_group($row['category_name'], $row['exercise_name']) !== $group) continue;
            $media = $row['gif_url'] ?: ($row['image_url'] ?: '');
            $score = mt_rand(0, 90) / 100; // shuffle within ties
            if ($current['category_id'] && $row['category_id'] === $current['category_id']) $score += 1;
            if ($row['movement_type'] === $current['movement_type']) $score += 2;
            if ($level && $row['difficulty'] === $level) $score += 1.5;
            if ($cur_eq && wk_equipment($row) === $cur_eq) $score += 1;
            if ($media) $score += 1;
            // The library repeats names (e.g. three "L-sit" rows) — keep the best-scored copy
            if (isset($seen[$name_key]) && $scored[$seen[$name_key]]['score'] >= $score) continue;
            $item = [
                'exercise_id'   => (int)$row['exercise_id'],
                'exercise_name' => $row['exercise_name'],
                'difficulty'    => $row['difficulty'],
                'equipment'     => wk_equipment($row),
                'media'         => $media,
                'score'         => $score,
            ];
            if (isset($seen[$name_key])) { $scored[$seen[$name_key]] = $item; }
            else { $seen[$name_key] = count($scored); $scored[] = $item; }
        }
        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
        $alternatives = array_map(function ($a) { unset($a['score']); return $a; }, array_slice($scored, 0, 8));

        echo json_encode(['success' => true, 'group' => $group, 'exercises' => $alternatives]);
        break;
    
    case 'replace_exercise':
        $input = json_decode(file_get_contents('php://input'), true);
        $workout_exercise_id = $input['workout_exercise_id'] ?? 0;
        $new_exercise_id = $input['new_exercise_id'] ?? 0;
        
        if (!$workout_exercise_id || !$new_exercise_id) {
            echo json_encode(['success' => false, 'message' => 'Missing required data']);
            break;
        }
        
        $result = replaceExercise($member_id, $workout_exercise_id, $new_exercise_id);
        echo json_encode($result);
        break;
    
    case 'log_completion':
        // One exercise's sets for today, saved as the member ticks them off
        // (so the same exercise is written several times in a session).
        //   { workout_exercise_id, sets: [{r, w}] | [{t}], difficulty?, final? }
        // No sets left = the member unticked everything: today's log is removed.
        // "final" marks the exercise as finished — only then is a record
        // stored as a milestone and announced, so a typo corrected a moment
        // later doesn't leave a "new record" notification behind.
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $workout_exercise_id = (int)($input['workout_exercise_id'] ?? 0);

        // The exercise is read from the member's own active plan — the client
        // can't log against someone else's, or name a different exercise.
        $ex = $workout_exercise_id ? $db->query("SELECT we.workout_exercise_id, we.exercise_id, we.sets, we.reps,
                                                        e.exercise_name, e.movement_type, ec.category_name, eq.equipment_name
                                                 FROM workout_exercises we
                                                 JOIN workout_days wd ON wd.day_id = we.day_id
                                                 JOIN workout_programs wp ON wp.program_id = wd.program_id
                                                 JOIN exercises e ON e.exercise_id = we.exercise_id
                                                 LEFT JOIN exercise_categories ec ON ec.category_id = e.category_id
                                                 LEFT JOIN equipment_types eq ON eq.equipment_id = e.equipment_id
                                                 WHERE we.workout_exercise_id = :weid AND wp.member_id = :mid AND wp.is_active = 1")
                                     ->bind(':weid', $workout_exercise_id)->bind(':mid', $member_id)->single() : null;
        if (!$ex) {
            echo json_encode(['success' => false, 'message' => "That exercise isn't in your current plan. Reopen My Workout and try again."]);
            break;
        }

        $exercise_id = (int)$ex['exercise_id'];
        $mode        = wk_track_mode($ex);
        $schema      = wk_schema($db);
        $per_set     = isset($input['sets']) && is_array($input['sets']);
        $final       = $per_set ? !empty($input['final']) : true;
        $difficulty  = in_array($input['difficulty'] ?? null, ['easy', 'moderate', 'hard', 'failed'], true) ? $input['difficulty'] : null;

        if ($per_set) {
            $sets = [];
            foreach (array_slice($input['sets'], 0, 10) as $s) {
                if (!is_array($s)) continue;
                $r = max(0, min(500, (int)($s['r'] ?? 0)));
                $w = max(0.0, min(999.0, round((float)($s['w'] ?? 0), 2)));
                $t = max(0, min(3600, (int)($s['t'] ?? 0)));
                if ($mode === 'time') { if ($t > 0) $sets[] = ['r' => 0, 'w' => 0.0, 't' => $t]; }
                elseif ($r > 0)       { $sets[] = ['r' => $r, 'w' => $w, 't' => 0]; }
            }
            $sets_completed = count($sets);
            $reps_completed = implode(',', array_map(fn($s) => $mode === 'time' ? $s['t'] : $s['r'], $sets));
            $weight_used    = $sets ? max(array_column($sets, 'w')) : 0;
            // Stored compact: only the keys the mode uses
            $set_json = json_encode(array_map(function ($s) use ($mode) {
                if ($mode === 'time') return ['t' => $s['t']];
                return $s['w'] > 0 ? ['r' => $s['r'], 'w' => $s['w']] : ['r' => $s['r']];
            }, $sets));
        } else {
            // A tab opened before the per-set player: sets × a rep range × one weight
            $sets_completed = max(0, min(20, (int)($input['sets_completed'] ?? 0)));
            $reps_completed = mb_substr((string)($input['reps_completed'] ?? ''), 0, 50);
            $weight_used    = max(0.0, min(999.0, (float)($input['weight_used'] ?? 0)));
            $sets     = wk_log_sets(['sets_completed' => $sets_completed, 'reps_completed' => $reps_completed, 'weight_used' => $weight_used], $mode);
            $set_json = null;
        }

        try {
            $today    = $db->query("SELECT CURDATE() AS d")->single()['d'];
            $existing = $db->query("SELECT log_id FROM exercise_logs
                                    WHERE member_id = :mid AND workout_exercise_id = :weid AND log_date = CURDATE()")
                           ->bind(':mid', $member_id)->bind(':weid', $workout_exercise_id)->single();
            $pr_types = "'weight_pr','reps_pr','time_pr'";

            if (!$sets_completed) {
                if ($existing) {
                    $db->query("DELETE FROM exercise_logs WHERE log_id = :id")->bind(':id', $existing['log_id'])->execute();
                    $db->query("DELETE FROM exercise_performance_history
                                WHERE member_id = :mid AND workout_exercise_id = :weid AND completed_date_only = CURDATE()")
                       ->bind(':mid', $member_id)->bind(':weid', $workout_exercise_id)->execute();
                    $db->query("DELETE FROM progress_milestones
                                WHERE member_id = :mid AND exercise_name = :name AND achieved_date = CURDATE()
                                  AND milestone_type IN ($pr_types)")
                       ->bind(':mid', $member_id)->bind(':name', $ex['exercise_name'])->execute();
                }
                echo json_encode(['success' => true, 'removed' => true, 'is_pr' => false, 'pr' => null, 'label' => '']);
                break;
            }

            $stats  = wk_log_stats($sets, $mode);
            $before = wk_best_before($db, $member_id, $ex, $today); // earlier days only, so re-saving today can't flip it
            $is_pr  = $stats['top'] > 0 && $before > 0 && $stats['top'] > $before;

            if ($existing) {
                $q = $db->query("UPDATE exercise_logs
                                 SET sets_completed = :sets, reps_completed = :reps, weight_used = :weight"
                                 . ($schema['sets'] ? ", set_data = :sd" : "") . "
                                 WHERE log_id = :log_id")
                        ->bind(':sets', $sets_completed)->bind(':reps', $reps_completed)
                        ->bind(':weight', $weight_used)->bind(':log_id', $existing['log_id']);
            } else {
                $q = $db->query("INSERT INTO exercise_logs
                                 (workout_exercise_id, member_id, log_date, sets_completed, reps_completed, weight_used, notes"
                                 . ($schema['sets'] ? ", set_data" : "") . ")
                                 VALUES (:weid, :mid, CURDATE(), :sets, :reps, :weight, ''" . ($schema['sets'] ? ", :sd" : "") . ")")
                        ->bind(':weid', $workout_exercise_id)->bind(':mid', $member_id)
                        ->bind(':sets', $sets_completed)->bind(':reps', $reps_completed)->bind(':weight', $weight_used);
            }
            if ($schema['sets']) $q->bind(':sd', $set_json);
            $q->execute();

            // "How did it feel?" arrives with the last set; earlier saves keep whatever is stored
            $db->query("INSERT INTO exercise_performance_history
                        (member_id, exercise_id, workout_exercise_id, completed_date,
                         sets_completed, reps_completed, weight_used, all_sets_completed, perceived_difficulty)
                        VALUES (:mid, :eid, :weid, CURDATE(), :sets, :reps, :weight, :all_sets, :diff)
                        ON DUPLICATE KEY UPDATE
                        sets_completed = VALUES(sets_completed),
                        reps_completed = VALUES(reps_completed),
                        weight_used = VALUES(weight_used),
                        all_sets_completed = VALUES(all_sets_completed),
                        perceived_difficulty = IF(:has_diff = 1, VALUES(perceived_difficulty), perceived_difficulty)")
               ->bind(':mid', $member_id)->bind(':eid', $exercise_id)->bind(':weid', $workout_exercise_id)
               ->bind(':sets', $sets_completed)->bind(':reps', $reps_completed)->bind(':weight', $weight_used)
               ->bind(':all_sets', $sets_completed >= max(1, (int)$ex['sets']) ? 1 : 0)
               ->bind(':diff', $difficulty ?? 'moderate')->bind(':has_diff', $difficulty !== null ? 1 : 0)
               ->execute();

            // Records: kg for loaded lifts, reps for bodyweight moves, seconds for holds
            $type = ['load' => 'weight_pr', 'reps' => 'reps_pr', 'time' => 'time_pr'][$mode];
            if ($final && ($type === 'weight_pr' || $schema['milestones'])) {
                $mine = $db->query("SELECT milestone_id FROM progress_milestones
                                    WHERE member_id = :mid AND exercise_name = :name AND achieved_date = CURDATE()
                                      AND milestone_type IN ($pr_types) LIMIT 1")
                           ->bind(':mid', $member_id)->bind(':name', $ex['exercise_name'])->single();
                if ($is_pr && $mine) {
                    $db->query("UPDATE progress_milestones SET milestone_type = :type, milestone_value = :val WHERE milestone_id = :id")
                       ->bind(':type', $type)->bind(':val', wk_api_num($stats['top']))->bind(':id', $mine['milestone_id'])->execute();
                } elseif ($is_pr) {
                    $db->query("INSERT INTO progress_milestones (member_id, exercise_name, milestone_type, milestone_value, achieved_date)
                                VALUES (:mid, :name, :type, :val, CURDATE())")
                       ->bind(':mid', $member_id)->bind(':name', $ex['exercise_name'])
                       ->bind(':type', $type)->bind(':val', wk_api_num($stats['top']))->execute();
                    createMilestoneNotification($db, $user_id, $type, $ex['exercise_name'], wk_api_num($stats['top']));
                } elseif ($mine) {
                    // Corrected back under the old best — it isn't a record any more
                    $db->query("DELETE FROM progress_milestones WHERE milestone_id = :id")->bind(':id', $mine['milestone_id'])->execute();
                }
            }

            echo json_encode([
                'success' => true,
                'removed' => false,
                'is_pr'   => $is_pr,
                'pr'      => $is_pr ? [
                    'value' => wk_fmt_metric($stats['top'], $mode),
                    'prev'  => wk_fmt_metric($before, $mode),
                    'gain'  => '+' . wk_fmt_metric($stats['top'] - $before, $mode),
                ] : null,
                'label'   => $stats['label'],
            ]);
        } catch (Exception $e) {
            error_log("Log completion error: " . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Could not save this exercise. Please try again.']);
        }
        break;

    case 'complete_day':
        // Finishing a workout. Safe to call again for the same day (reopening
        // a finished session, a retry after a dropped connection): the day is
        // counted once, and only when something was actually logged.
        //   { day_id, elapsed? (seconds with the player open) }
        $input   = json_decode(file_get_contents('php://input'), true) ?: [];
        $day_id  = (int)($input['day_id'] ?? 0);
        $elapsed = max(0, min(4 * 3600, (int)($input['elapsed'] ?? 0)));

        $day = $day_id ? $db->query("SELECT wd.day_id, wd.program_id, wd.day_number, wd.day_name, wd.focus_area
                                     FROM workout_days wd
                                     JOIN workout_programs wp ON wp.program_id = wd.program_id
                                     WHERE wd.day_id = :did AND wp.member_id = :mid AND wp.is_active = 1")
                            ->bind(':did', $day_id)->bind(':mid', $member_id)->single() : null;
        if (!$day) {
            echo json_encode(['success' => false, 'message' => "That workout isn't in your current plan."]);
            break;
        }

        try {
            $schema = wk_schema($db);
            $today  = $db->query("SELECT CURDATE() AS d")->single()['d'];
            $total  = (int)$db->query("SELECT COUNT(*) AS n FROM workout_exercises WHERE day_id = :did")
                              ->bind(':did', $day_id)->single()['n'];
            $rows   = $db->query("SELECT el.sets_completed, el.reps_completed, el.weight_used, " . wk_set_col($db) . ",
                                         we.exercise_id, we.order_number, e.exercise_name, e.movement_type,
                                         ec.category_name, eq.equipment_name
                                  FROM exercise_logs el
                                  JOIN workout_exercises we ON we.workout_exercise_id = el.workout_exercise_id
                                  JOIN exercises e ON e.exercise_id = we.exercise_id
                                  LEFT JOIN exercise_categories ec ON ec.category_id = e.category_id
                                  LEFT JOIN equipment_types eq ON eq.equipment_id = e.equipment_id
                                  WHERE el.member_id = :mid AND el.log_date = CURDATE() AND we.day_id = :did
                                  ORDER BY we.order_number, we.workout_exercise_id")
                         ->bind(':mid', $member_id)->bind(':did', $day_id)->resultSet();
            if (!$rows) {
                echo json_encode(['success' => false, 'empty' => true, 'message' => 'Nothing was logged for this workout yet.']);
                break;
            }

            $sets_done = 0; $reps = 0; $volume = 0.0; $hold = 0;
            $items = []; $prs = []; $groups = [];
            foreach ($rows as $r) {
                $mode = wk_track_mode($r);
                $st   = wk_log_stats(wk_log_sets($r, $mode), $mode);
                $sets_done += $st['sets']; $reps += $st['reps']; $volume += $st['volume']; $hold += $st['secs'];
                $g = wk_muscle_group($r['category_name'], $r['exercise_name']);
                $groups[$g] = ($groups[$g] ?? 0) + $st['sets'];
                $items[] = ['name' => $r['exercise_name'], 'label' => $st['label']];
                $before = wk_best_before($db, $member_id, $r, $today);
                if ($st['top'] > 0 && $before > 0 && $st['top'] > $before) {
                    $prs[] = [
                        'name'  => $r['exercise_name'],
                        'value' => wk_fmt_metric($st['top'], $mode),
                        'gain'  => '+' . wk_fmt_metric($st['top'] - $before, $mode),
                    ];
                }
            }
            arsort($groups);
            $focus = $day['focus_area'] ?: $day['day_name'];

            // First finish of this day today? (the session row when the table exists)
            $prior = null;
            if ($schema['sessions']) {
                $prior = $db->query("SELECT session_log_id, duration_seconds FROM workout_session_logs
                                     WHERE member_id = :mid AND day_id = :did AND log_date = CURDATE()")
                            ->bind(':mid', $member_id)->bind(':did', $day_id)->single() ?: null;
                $first = !$prior;
                $duration = max($elapsed, (int)($prior['duration_seconds'] ?? 0));
                if ($prior) {
                    $db->query("UPDATE workout_session_logs
                                SET finished_at = NOW(), duration_seconds = :dur, exercises_done = :ed, exercises_total = :et,
                                    sets_done = :sd, total_reps = :tr, volume_kg = :vol, pr_count = :prs
                                WHERE session_log_id = :id")
                       ->bind(':dur', $duration)->bind(':ed', count($rows))->bind(':et', $total)
                       ->bind(':sd', $sets_done)->bind(':tr', $reps)->bind(':vol', round($volume, 2))
                       ->bind(':prs', count($prs))->bind(':id', $prior['session_log_id'])->execute();
                } else {
                    $db->query("INSERT INTO workout_session_logs
                                (member_id, program_id, day_id, day_label, log_date, started_at, finished_at, duration_seconds,
                                 exercises_done, exercises_total, sets_done, total_reps, volume_kg, pr_count)
                                VALUES (:mid, :pid, :did, :label, CURDATE(), DATE_SUB(NOW(), INTERVAL :el SECOND), NOW(), :dur,
                                        :ed, :et, :sd, :tr, :vol, :prs)")
                       ->bind(':mid', $member_id)->bind(':pid', (int)$day['program_id'])->bind(':did', $day_id)
                       ->bind(':label', mb_substr((string)$focus, 0, 100))->bind(':el', $duration)->bind(':dur', $duration)
                       ->bind(':ed', count($rows))->bind(':et', $total)->bind(':sd', $sets_done)->bind(':tr', $reps)
                       ->bind(':vol', round($volume, 2))->bind(':prs', count($prs))->execute();
                }
            } else {
                $last  = $db->query("SELECT last_workout_date FROM members WHERE member_id = :mid")
                            ->bind(':mid', $member_id)->single()['last_workout_date'] ?? null;
                $first = !$last || $last < $today;
                $duration = $elapsed;
            }

            if ($first) {
                // last_workout_date is assigned last: MySQL evaluates SET left to
                // right, and the streak has to compare against the old date.
                $db->query("UPDATE members
                            SET current_streak = CASE
                                    WHEN last_workout_date = CURDATE() THEN GREATEST(COALESCE(current_streak, 0), 1)
                                    WHEN last_workout_date = DATE_SUB(CURDATE(), INTERVAL 1 DAY) THEN COALESCE(current_streak, 0) + 1
                                    ELSE 1
                                END,
                                longest_streak = GREATEST(COALESCE(longest_streak, 0), current_streak),
                                total_workouts_completed = COALESCE(total_workouts_completed, 0) + 1,
                                last_workout_date = CURDATE()
                            WHERE member_id = :mid")
                   ->bind(':mid', $member_id)->execute();

                $db->query("UPDATE member_workout_status
                            SET last_workout_completed = CURDATE(),
                                total_workouts_completed = total_workouts_completed + 1
                            WHERE member_id = :mid")
                   ->bind(':mid', $member_id)->execute();
            }

            // Where that leaves the week
            $m_row = $db->query("SELECT workout_days FROM members WHERE member_id = :mid")->bind(':mid', $member_id)->single();
            $goal  = max(1, min(7, (int)($m_row['workout_days'] ?? 0) ?: 3));
            $plan  = wk_load_plan($db, (int)$member_id);
            $week  = $plan ? wk_week_state($db, (int)$member_id, $plan['days'], $goal) : null;
            $next  = null;
            if ($week && $week['up_next']) {
                foreach ($plan['days'] as $d) {
                    if ((int)$d['day_id'] === (int)$week['up_next']) {
                        $next = ['day' => (int)$d['day_number'], 'focus' => $d['focus_area'] ?: $d['day_name']];
                    }
                }
            }
            $streak = wk_streaks(wk_trained_dates($db, (int)$member_id, '2000-01-01', $today), $goal);

            echo json_encode([
                'success' => true,
                'message' => 'Workout completed successfully!',
                'summary' => [
                    'title'           => $focus,
                    'duration'        => $duration,
                    'exercises_done'  => count($rows),
                    'exercises_total' => $total,
                    'sets'            => $sets_done,
                    'reps'            => $reps,
                    'volume'          => (int)round($volume),
                    'hold_secs'       => $hold,
                    'items'           => $items,
                    'prs'             => $prs,
                    'groups'          => array_keys(array_slice($groups, 0, 4, true)),
                    'week'            => ['trained' => $week['trained'] ?? 1, 'goal' => $goal],
                    'streak'          => $streak['current'],
                    'next'            => $next,
                    'first'           => $first,
                ],
            ]);
        } catch (Exception $e) {
            error_log("Complete day error: " . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Could not finish the workout. Please try again.']);
        }
        break;

    case 'log_body_weight':
        // A member's own weigh-in (My Progress > Body). One reading per day;
        // a trainer's reading for the same day is never overwritten.
        $input  = json_decode(file_get_contents('php://input'), true) ?: [];
        $weight = round((float)($input['weight'] ?? 0), 2);
        if (!is_numeric($input['weight'] ?? null) || $weight < 20 || $weight > 300) {
            echo json_encode(['success' => false, 'message' => 'Weight must be between 20 and 300 kg.']);
            break;
        }
        try {
            $mine = $db->query("SELECT log_id, recorded_by FROM member_weight_logs
                                WHERE member_id = :mid AND log_date = CURDATE()")
                       ->bind(':mid', $member_id)->single();
            if ($mine && (int)$mine['recorded_by'] !== (int)$user_id) {
                echo json_encode(['success' => false, 'message' => 'Your trainer already recorded your weight today.']);
                break;
            }
            if ($mine) {
                $db->query("UPDATE member_weight_logs SET body_weight = :w WHERE log_id = :id")
                   ->bind(':w', $weight)->bind(':id', $mine['log_id'])->execute();
            } else {
                $db->query("INSERT INTO member_weight_logs (member_id, recorded_by, log_date, body_weight, notes)
                            VALUES (:mid, :uid, CURDATE(), :w, 'Logged by member')")
                   ->bind(':mid', $member_id)->bind(':uid', (int)$user_id)->bind(':w', $weight)->execute();
            }
            // Same field the profile edits (members.weight feeds the BMI card)
            $db->query("UPDATE members SET weight = :w WHERE member_id = :mid")
               ->bind(':w', $weight)->bind(':mid', $member_id)->execute();
            echo json_encode([
                'success' => true,
                'date'    => $db->query("SELECT CURDATE() AS d")->single()['d'],
                'weight'  => $weight,
            ]);
        } catch (Exception $e) {
            error_log("Log body weight error: " . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Could not save your weight. Please try again.']);
        }
        break;

    case 'set_weekly_goal':
        // Training days per week (members.workout_days) — the same field the
        // profile edits. Changes the week ring and which plan days are "extra";
        // it doesn't rebuild the plan or use a refresh.
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $days  = (int)($input['days'] ?? 0);
        if ($days < 1 || $days > 7) {
            echo json_encode(['success' => false, 'message' => 'Pick between 1 and 7 days a week.']);
            break;
        }
        $db->query("UPDATE members SET workout_days = :d WHERE member_id = :mid")
           ->bind(':d', $days)->bind(':mid', $member_id)->execute();
        echo json_encode(['success' => true, 'days' => $days, 'quota' => getWorkoutRegenQuota($member_id)]);
        break;

    case 'check_day_completed':
        $day_id = $_GET['day_id'] ?? 0;
        
        if (!$day_id) {
            echo json_encode(['success' => false, 'completed' => false]);
            break;
        }
        
        $result = $db->query("SELECT COUNT(DISTINCT el.log_id) as cnt
                              FROM exercise_logs el
                              JOIN workout_exercises we ON el.workout_exercise_id = we.workout_exercise_id
                              JOIN workout_days wd ON we.day_id = wd.day_id
                              WHERE wd.day_id = :day_id 
                              AND el.member_id = :member_id
                              AND el.log_date = CURDATE()")
                     ->bind(':day_id', $day_id)
                     ->bind(':member_id', $member_id)
                     ->single();
        
        echo json_encode([
            'success' => true,
            'completed' => ($result['cnt'] ?? 0) > 0,
            'completed_date' => date('Y-m-d')
        ]);
        break;

    case 'check_new_week':
        // Never auto-generate here — generation is always explicit (generate/regenerate actions).
        // Just report whether an active program exists so JS can react without triggering a reload.
        $active_program = $db->query("SELECT program_id FROM workout_programs
                                      WHERE member_id = :mid AND is_active = 1 AND created_by = 'system'
                                      LIMIT 1")
                             ->bind(':mid', $member_id)
                             ->single();
        echo json_encode([
            'success'     => true,
            'generated'   => false,
            'has_program' => (bool)$active_program,
            'message'     => $active_program ? 'Active program exists' : 'No active program'
        ]);
        break;

    case 'complete_week':
        $input = json_decode(file_get_contents('php://input'), true);
        $cycle_id = $input['cycle_id'] ?? 0;
        
        if (!$cycle_id) {
            echo json_encode(['success' => false, 'message' => 'Cycle ID required']);
            break;
        }
        
        completeWeeklyWorkout($member_id, $cycle_id);
        echo json_encode(['success' => true, 'message' => 'Week completed!']);
        break;
    
    case 'check_status':
        $needs_new = needsNewWorkout($member_id);
        $status = getMemberWorkoutStatus($member_id);
        
        echo json_encode([
            'success' => true,
            'needs_new_workout' => $needs_new,
            'status' => $status
        ]);
        break;
    
    case 'save_preferences':
        $input = json_decode(file_get_contents('php://input'), true);
        $preferences = [
            'preferred_focus' => $input['preferred_focus'] ?? null,
            'avoid_exercises' => $input['avoid_exercises'] ?? [],
            'prefer_equipment' => $input['prefer_equipment'] ?? [],
            'injury_concerns' => $input['injury_concerns'] ?? null
        ];
        
        saveWorkoutPreferences($member_id, $preferences);
        echo json_encode(['success' => true, 'message' => 'Preferences saved']);
        break;
    
    case 'get_focus_areas':
        echo json_encode([
            'success' => true,
            'focus_areas' => getAvailableFocusAreas()
        ]);
        break;
    
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
        break;
}
?>