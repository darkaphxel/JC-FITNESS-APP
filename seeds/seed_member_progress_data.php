<?php
declare(strict_types=1);

/**
 * Seed script — workout programs, exercise logs, body-weight logs, and a
 * personal-record milestone for every trainer-assigned member who is
 * currently missing them.
 *
 * Investigation before writing this: of the 313 members with an assigned
 * trainer (members.primary_trainer_id IS NOT NULL), only 4 had ANY
 * exercise_logs, only 1 had a member_weight_logs row, and only 5 had an
 * active workout_programs row. That's why trainer/member_progress.php's
 * Weight Trend chart, Personal Best KPI, Plateau Watch, and Milestones card
 * were empty for almost every member. `sessions` itself is already well
 * populated (304/313 have a session in the last 6 months) and is left alone.
 *
 * Idempotent by construction: for each member this only fills in whichever
 * of {active program, workout days/exercises, exercise_logs, weight_logs}
 * is currently missing. The 4/1/5 members that already had real rows are
 * left completely untouched, same policy as seeds/backfill_attendance_full_history.php.
 *
 * Usage:
 *   php seeds/seed_member_progress_data.php            Preview only. No DB writes.
 *   php seeds/seed_member_progress_data.php --commit    Writes inside one transaction.
 *
 * Note on preview accuracy: row COUNTS in the preview are exact (they only
 * depend on structure — how many days/exercises/log dates a member gets).
 * The actual numeric weights/reps used are only generated at --commit time,
 * since progressive-overload weights are computed per exercise and don't
 * affect the row counts shown here.
 */

$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
ob_start();
require_once __DIR__ . '/../includes/config.php';
ob_end_clean();

$COMMIT = in_array('--commit', $argv, true);
mt_srand(20260925); // fixed seed -> preview output is stable across re-runs

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$TODAY = new DateTime('2026-09-25');

// ---------------------------------------------------------------------
// Reference tables
// ---------------------------------------------------------------------
const PROGRAM_TYPE_MAP = [
    'weight_loss'     => 'weight_loss',
    'muscle_gain'     => 'muscle_gain',
    'strength'        => 'strength',
    'endurance'       => 'endurance',
    'toning'          => 'toning',
    'general_fitness' => 'strength',
    'rehabilitation'  => 'toning',
    'flexibility'     => 'toning',
    'sports_training' => 'endurance',
];

const REPS_BY_TYPE = [
    'weight_loss' => ['reps' => '12-15', 'sets' => 3, 'rest' => 45],
    'muscle_gain' => ['reps' => '8-12',  'sets' => 4, 'rest' => 90],
    'strength'    => ['reps' => '4-6',   'sets' => 4, 'rest' => 120],
    'endurance'   => ['reps' => '15-20', 'sets' => 3, 'rest' => 40],
    'toning'      => ['reps' => '12-15', 'sets' => 3, 'rest' => 60],
];

const FOCUS_BY_FREQ = [
    2 => ['Full Body A', 'Full Body B'],
    3 => ['Push', 'Pull', 'Legs'],
    4 => ['Upper Body', 'Lower Body', 'Push', 'Pull'],
    5 => ['Chest', 'Back', 'Legs', 'Shoulders', 'Arms'],
];

const DOW_BY_FREQ = [
    2 => ['Monday', 'Thursday'],
    3 => ['Monday', 'Wednesday', 'Friday'],
    4 => ['Monday', 'Tuesday', 'Thursday', 'Friday'],
    5 => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
];

function pick(array $a) { return $a[array_rand($a)]; }
function roundStep(float $v, float $step = 2.5): float { return round($v / $step) * $step; }

function baseWeightFor(?string $movement): float {
    switch ($movement) {
        case 'isolation': return roundStep(mt_rand(50, 200) / 10);
        case 'compound':  return roundStep(mt_rand(200, 600) / 10);
        default:          return roundStep(mt_rand(100, 300) / 10);
    }
}

function buildFreshDayDefs(int $freq, string $programType, array $exerciseIds, int $durationMinutes): array {
    $freq = max(2, min(5, $freq));
    $focuses = FOCUS_BY_FREQ[$freq];
    $dows    = DOW_BY_FREQ[$freq];
    $rt      = REPS_BY_TYPE[$programType] ?? REPS_BY_TYPE['strength'];

    $days = [];
    for ($d = 0; $d < $freq; $d++) {
        $pool = $exerciseIds;
        shuffle($pool);
        $chosen = array_slice($pool, 0, min(5, count($pool)));

        $exercises = [];
        foreach ($chosen as $idx => $eid) {
            $exercises[] = [
                'exercise_id'  => $eid,
                'sets'         => max(2, $rt['sets'] + mt_rand(-1, 1)),
                'reps'         => $rt['reps'],
                'rest_seconds' => $rt['rest'],
                'order_number' => $idx + 1,
            ];
        }

        $focus = $focuses[$d];
        $days[] = [
            'day_number'       => $d + 1,
            'day_name'         => 'Day ' . ($d + 1) . ': ' . $focus,
            'focus_area'       => $focus,
            'scheduled_dow'    => $dows[$d] ?? null,
            'duration_minutes' => $durationMinutes,
            'exercises'        => $exercises,
        ];
    }
    return $days;
}

/** Exact row count exercise_logs will produce for a plan, without inserting. */
function countLogRows(array $plan): int {
    if (!$plan['do_logs']) return 0;
    $groups = $plan['needs_days'] ? $plan['day_defs'] : $plan['existing_day_groups'];
    $numDays = count($groups);
    if ($numDays === 0) return 0;
    $total = 0;
    foreach ($plan['log_plan']['dates'] as $i => $date) {
        $day = $groups[$i % $numDays];
        $total += count($plan['needs_days'] ? $day['exercises'] : $day);
    }
    return $total;
}

// ---------------------------------------------------------------------
// Load reference + current-state data
// ---------------------------------------------------------------------
$exerciseRows = $pdo->query("SELECT exercise_id, movement_type, exercise_name FROM exercises")->fetchAll();
$exerciseIds = [];
$exerciseMovement = [];
$exerciseNameMap = [];
foreach ($exerciseRows as $er) {
    $eid = (int)$er['exercise_id'];
    $exerciseIds[] = $eid;
    $exerciseMovement[$eid] = $er['movement_type'];
    $exerciseNameMap[$eid]  = $er['exercise_name'];
}

$members = $pdo->query("
    SELECT m.member_id, m.primary_trainer_id, m.fitness_goal, m.fitness_level,
           m.workout_days, m.workout_time, m.weight,
           t.user_id AS trainer_user_id, u.first_name
    FROM members m
    JOIN trainers t ON t.trainer_id = m.primary_trainer_id
    JOIN users u ON u.user_id = m.user_id
    WHERE m.primary_trainer_id IS NOT NULL
    ORDER BY m.member_id
")->fetchAll();

$activeProgramByMember = [];
foreach ($pdo->query("SELECT member_id, MIN(program_id) AS pid FROM workout_programs WHERE is_active = 1 GROUP BY member_id") as $row) {
    $activeProgramByMember[(int)$row['member_id']] = (int)$row['pid'];
}

$dayGroupsByProgram = [];
if (!empty($activeProgramByMember)) {
    $programIds = array_values($activeProgramByMember);
    $in = implode(',', array_map('intval', $programIds));

    $daysByProgram = [];
    foreach ($pdo->query("SELECT day_id, program_id, day_number FROM workout_days WHERE program_id IN ($in) ORDER BY program_id, day_number") as $row) {
        $daysByProgram[(int)$row['program_id']][] = (int)$row['day_id'];
    }

    $exByDay = [];
    if (!empty($daysByProgram)) {
        $allDayIds = array_merge(...array_values($daysByProgram));
        $inDays = implode(',', array_map('intval', $allDayIds));
        foreach ($pdo->query("SELECT workout_exercise_id, day_id, exercise_id, sets, reps FROM workout_exercises WHERE day_id IN ($inDays) ORDER BY day_id, order_number") as $row) {
            $exByDay[(int)$row['day_id']][] = [
                'workout_exercise_id' => (int)$row['workout_exercise_id'],
                'exercise_id'         => (int)$row['exercise_id'],
                'sets'                => (int)$row['sets'],
                'reps'                => $row['reps'],
            ];
        }
    }

    foreach ($daysByProgram as $programId => $dayIds) {
        $groups = [];
        foreach ($dayIds as $dayId) {
            if (!empty($exByDay[$dayId])) $groups[] = $exByDay[$dayId];
        }
        $dayGroupsByProgram[$programId] = $groups;
    }
}

$membersWithLogsSet = [];
foreach ($pdo->query("SELECT DISTINCT member_id FROM exercise_logs") as $row) {
    $membersWithLogsSet[(int)$row['member_id']] = true;
}

$membersWithWeightSet = [];
foreach ($pdo->query("SELECT DISTINCT member_id FROM member_weight_logs") as $row) {
    $membersWithWeightSet[(int)$row['member_id']] = true;
}

// ---------------------------------------------------------------------
// Build a plan per member (structure + dates only — no row values yet)
// ---------------------------------------------------------------------
$plans = [];
foreach ($members as $m) {
    $mid = (int)$m['member_id'];
    $hasActiveProgram   = isset($activeProgramByMember[$mid]);
    $existingProgramId  = $activeProgramByMember[$mid] ?? null;
    $existingDayGroups  = $hasActiveProgram ? ($dayGroupsByProgram[$existingProgramId] ?? []) : [];
    $needsDays          = !$hasActiveProgram || empty($existingDayGroups);
    $needsProgram       = !$hasActiveProgram;
    $doLogs             = !isset($membersWithLogsSet[$mid]);
    $doWeight           = !isset($membersWithWeightSet[$mid]);

    if (!$needsProgram && !$needsDays && !$doLogs && !$doWeight) continue; // already fully covered

    $freq = max(2, min(5, (int)($m['workout_days'] ?: 3)));
    $goal = $m['fitness_goal'] ?: 'general_fitness';
    $programType = PROGRAM_TYPE_MAP[$goal] ?? 'strength';
    $difficulty  = in_array($m['fitness_level'], ['beginner', 'intermediate', 'advanced'], true) ? $m['fitness_level'] : 'beginner';
    $durationMinutes = (int)($m['workout_time'] ?: 60);

    $dayDefs = $needsDays ? buildFreshDayDefs($freq, $programType, $exerciseIds, $durationMinutes) : [];
    $numDaysForLogs = $needsDays ? count($dayDefs) : count($existingDayGroups);

    $logPlan = null;
    if ($doLogs && $numDaysForLogs > 0) {
        $n = max(8, min(20, $freq * mt_rand(3, 5)));
        $dates = [];
        $cursor = (clone $TODAY)->modify('-' . mt_rand(80, 95) . ' days');
        $spacing = max(3, (int)floor(80 / $n));
        for ($i = 0; $i < $n; $i++) {
            if ($cursor > $TODAY) break;
            $dates[] = $cursor->format('Y-m-d');
            $cursor = (clone $cursor)->modify('+' . ($spacing + mt_rand(0, 2)) . ' days');
        }
        if (!empty($dates)) $logPlan = ['dates' => $dates];
    }

    $weightPlan = null;
    if ($doWeight) {
        $nw = mt_rand(8, 12);
        $dates = [];
        $cursor = (clone $TODAY)->modify('-' . mt_rand(85, 100) . ' days');
        for ($i = 0; $i < $nw; $i++) {
            if ($cursor > $TODAY) break;
            $dates[] = $cursor->format('Y-m-d');
            $cursor = (clone $cursor)->modify('+' . mt_rand(7, 10) . ' days');
        }
        if (!empty($dates)) {
            if ($m['weight'] && $m['weight'] > 30 && $m['weight'] < 200) {
                $startWeight = (float)$m['weight'];
            } else {
                $startWeight = match ($goal) {
                    'weight_loss' => mt_rand(700, 1000) / 10,
                    'muscle_gain' => mt_rand(550, 750) / 10,
                    default       => mt_rand(600, 850) / 10,
                };
            }
            $weightPlan = ['dates' => $dates, 'start' => $startWeight, 'goal' => $goal];
        }
    }

    $plans[] = [
        'member_id'           => $mid,
        'trainer_id'          => (int)$m['primary_trainer_id'],
        'trainer_user_id'     => (int)$m['trainer_user_id'],
        'first_name'          => $m['first_name'],
        'program_type'        => $programType,
        'difficulty'          => $difficulty,
        'freq'                => $freq,
        'needs_program'       => $needsProgram,
        'existing_program_id' => $existingProgramId,
        'needs_days'          => $needsDays,
        'day_defs'            => $dayDefs,
        'existing_day_groups' => $existingDayGroups,
        'do_logs'             => $logPlan !== null,
        'log_plan'            => $logPlan,
        'do_weight'           => $weightPlan !== null,
        'weight_plan'         => $weightPlan,
    ];
}

// ---------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------
$newPrograms = 0; $newDays = 0; $newWorkoutExercises = 0; $logRows = 0; $weightRows = 0; $milestoneRows = 0;
foreach ($plans as $p) {
    if ($p['needs_program']) $newPrograms++;
    if ($p['needs_days']) {
        $newDays += count($p['day_defs']);
        foreach ($p['day_defs'] as $d) $newWorkoutExercises += count($d['exercises']);
    }
    $logRows += countLogRows($p);
    if ($p['do_logs'] && countLogRows($p) > 0) $milestoneRows++;
    if ($p['do_weight']) $weightRows += count($p['weight_plan']['dates']);
}

echo "==================================================================\n";
echo ($COMMIT ? "COMMIT MODE — writing to jc_fitness_db\n" : "PREVIEW MODE — no database writes (pass --commit to apply)\n");
echo "==================================================================\n";
echo "Assigned members considered: " . count($members) . "\n";
echo "Members needing at least one thing filled in: " . count($plans) . "\n";
echo "------------------------------------------------------------------\n";
echo "New workout_programs: $newPrograms\n";
echo "New workout_days: $newDays\n";
echo "New workout_exercises: $newWorkoutExercises\n";
echo "New exercise_logs rows: $logRows\n";
echo "New member_weight_logs rows: $weightRows\n";
echo "New progress_milestones rows: $milestoneRows\n";
echo "------------------------------------------------------------------\n";

if (!$COMMIT) {
    echo "Preview only. Re-run with --commit to write these rows.\n";
    exit(0);
}

// ---------------------------------------------------------------------
// Commit
// ---------------------------------------------------------------------
$pdo->beginTransaction();
try {
    $insProgram = $pdo->prepare("
        INSERT INTO workout_programs
            (member_id, trainer_id, program_name, program_type, difficulty_level,
             duration_weeks, frequency_per_week, is_active, start_date, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, 'trainer')
    ");
    $insDay = $pdo->prepare("
        INSERT INTO workout_days (program_id, day_number, day_name, focus_area, scheduled_dow, duration_minutes)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $insWE = $pdo->prepare("
        INSERT INTO workout_exercises (day_id, exercise_id, sets, reps, rest_seconds, order_number)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    // ON DUPLICATE KEY UPDATE matches trainer/record_session.php's own handling
    // of these two tables' unique keys — belt-and-suspenders in case a
    // member's generated log dates ever land on an existing row.
    //
    // exercise_logs has a BEFORE INSERT/UPDATE trigger
    // (exercise_logs_before_insert/_update) that forcibly overwrites
    // log_date with DATE(created_at) — passing log_date alone is silently
    // ignored by the DB. created_at must be set explicitly to the intended
    // historical date/time for backdated seed rows to stick.
    $insLog = $pdo->prepare("
        INSERT INTO exercise_logs (workout_exercise_id, member_id, log_date, sets_completed, reps_completed, weight_used, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE sets_completed = VALUES(sets_completed),
            reps_completed = VALUES(reps_completed), weight_used = VALUES(weight_used),
            created_at = VALUES(created_at)
    ");
    $insWeight = $pdo->prepare("
        INSERT INTO member_weight_logs (member_id, recorded_by, log_date, body_weight)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE body_weight = VALUES(body_weight)
    ");
    $updWeight = $pdo->prepare("UPDATE members SET weight = ? WHERE member_id = ?");
    $insMilestone = $pdo->prepare("
        INSERT INTO progress_milestones (member_id, exercise_name, milestone_type, milestone_value, achieved_date)
        VALUES (?, ?, 'weight_pr', ?, ?)
    ");

    $startDate = (clone $TODAY)->modify('-90 days')->format('Y-m-d');
    $done = 0;

    foreach ($plans as $p) {
        $mid = $p['member_id'];

        // 1) Resolve program id
        if ($p['needs_program']) {
            $programName = $p['first_name'] . "'s Workout";
            $insProgram->execute([
                $mid, $p['trainer_id'], $programName, $p['program_type'], $p['difficulty'],
                mt_rand(8, 12), $p['freq'], $startDate,
            ]);
            $programId = (int)$pdo->lastInsertId();
        } else {
            $programId = $p['existing_program_id'];
        }

        // 2) Resolve day groups (each: list of {workout_exercise_id, exercise_id, sets, reps})
        if ($p['needs_days']) {
            $resolvedGroups = [];
            foreach ($p['day_defs'] as $dayDef) {
                $insDay->execute([
                    $programId, $dayDef['day_number'], $dayDef['day_name'],
                    $dayDef['focus_area'], $dayDef['scheduled_dow'], $dayDef['duration_minutes'],
                ]);
                $dayId = (int)$pdo->lastInsertId();

                $group = [];
                foreach ($dayDef['exercises'] as $ex) {
                    $insWE->execute([
                        $dayId, $ex['exercise_id'], $ex['sets'], $ex['reps'],
                        $ex['rest_seconds'], $ex['order_number'],
                    ]);
                    $group[] = [
                        'workout_exercise_id' => (int)$pdo->lastInsertId(),
                        'exercise_id'         => $ex['exercise_id'],
                        'sets'                => $ex['sets'],
                        'reps'                => $ex['reps'],
                    ];
                }
                $resolvedGroups[] = $group;
            }
        } else {
            $resolvedGroups = $p['existing_day_groups'];
        }

        // 3) Exercise logs (progressive overload per exercise) + PR milestone
        if ($p['do_logs'] && !empty($resolvedGroups)) {
            $numDays = count($resolvedGroups);
            $dates = $p['log_plan']['dates'];
            $n = count($dates);

            $occurrenceTotals = array_fill(0, $numDays, 0);
            foreach (range(0, $n - 1) as $i) $occurrenceTotals[$i % $numDays]++;

            $meta = []; // "dayIdx:exIdx" => ['base'=>, 'progress'=>]
            foreach ($resolvedGroups as $dayIdx => $group) {
                foreach ($group as $exIdx => $ex) {
                    $meta["$dayIdx:$exIdx"] = [
                        'base'     => baseWeightFor($exerciseMovement[$ex['exercise_id']] ?? 'compound'),
                        'progress' => mt_rand(8, 30) / 100,
                    ];
                }
            }

            $occurrenceCounter = array_fill(0, $numDays, 0);
            $best = ['weight' => -1.0, 'exercise_id' => null, 'date' => null];

            foreach ($dates as $i => $date) {
                $dayIdx = $i % $numDays;
                $group  = $resolvedGroups[$dayIdx];
                $occIdx = $occurrenceCounter[$dayIdx]++;
                $occTotal = $occurrenceTotals[$dayIdx];
                $fraction = $occTotal > 1 ? $occIdx / ($occTotal - 1) : 1;

                foreach ($group as $exIdx => $ex) {
                    $m = $meta["$dayIdx:$exIdx"];
                    $noise = mt_rand(-5, 5) / 100;
                    $weight = max(5, roundStep($m['base'] * (1 + $m['progress'] * $fraction + $noise)));
                    $setsCompleted = mt_rand(1, 100) <= 20 ? max(1, $ex['sets'] - 1) : $ex['sets'];
                    $createdAt = $date . ' ' . sprintf('%02d:%02d:00', mt_rand(6, 20), mt_rand(0, 59));

                    $insLog->execute([$ex['workout_exercise_id'], $mid, $date, $setsCompleted, $ex['reps'], $weight, $createdAt]);

                    if ($weight > $best['weight']) {
                        $best = ['weight' => $weight, 'exercise_id' => $ex['exercise_id'], 'date' => $date];
                    }
                }
            }

            if ($best['exercise_id'] !== null) {
                $insMilestone->execute([
                    $mid,
                    $exerciseNameMap[$best['exercise_id']] ?? 'Exercise',
                    number_format($best['weight'], 1) . ' kg',
                    $best['date'],
                ]);
            }
        }

        // 4) Body-weight logs (trend toward goal) + sync members.weight
        if ($p['do_weight']) {
            $w = $p['weight_plan']['start'];
            $goal = $p['weight_plan']['goal'];
            $lastDate = null;
            foreach ($p['weight_plan']['dates'] as $date) {
                $delta = match ($goal) {
                    'weight_loss' => -mt_rand(20, 60) / 100,
                    'muscle_gain' => mt_rand(15, 40) / 100,
                    default       => mt_rand(-15, 15) / 100,
                };
                $w = max(40, min(150, $w + $delta));
                $wRounded = round($w, 1);
                $insWeight->execute([$mid, $p['trainer_user_id'], $date, $wRounded]);
                $lastDate = $wRounded;
            }
            if ($lastDate !== null) $updWeight->execute([$lastDate, $mid]);
        }

        $done++;
        if ($done % 50 === 0) echo "  ...processed $done/" . count($plans) . " members\n";
    }

    $pdo->commit();
    echo "Committed successfully. Processed " . count($plans) . " members.\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "FAILED — transaction rolled back, nothing was written.\n" . $e->getMessage() . "\n");
    exit(1);
}
