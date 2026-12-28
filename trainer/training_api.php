<?php
// ============================================================================
// TRAINER — training flow JSON (Workout Planner + Record Session + library)
//
// GET  action=library  member_id         every exercise (+ what this member has done), categories, equipment
// GET  action=items    member_id, eids, before   ready-to-use rows for exercises being added (+ last time / tips)
// GET  action=start    session_id | member_id, from = last | template | plan_day | session, kind, seed, day_id, src_session
// POST action=add_exercise   name, category_id, equipment_id, difficulty, movement_type   (CSRF)
//
// Every member / session must be this trainer's own (members.primary_trainer_id,
// sessions.trainer_id) — the same boundary as the rest of trainer/.
// ============================================================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once __DIR__ . '/training_helpers.php';

header('Content-Type: application/json');
function trApiOut(array $a): void { echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit(); }

$session = Session::getInstance();
if (!$session->isLoggedIn() || $session->getUserRole() !== 'trainer') {
    http_response_code(401);
    trApiOut(['success' => false, 'message' => 'Please sign in again.']);
}
$db = Database::getInstance();
$trainer = trTrainer($db, (int)$session->getUserId());
if (!$trainer) trApiOut(['success' => false, 'message' => 'Trainer profile not found.']);
$tid = (int)$trainer['trainer_id'];
$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'xmlhttprequest' || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        trApiOut(['success' => false, 'message' => 'Your session has expired. Please reload the page and try again.']);
    }
}

/** Defaults for an exercise added on its own: the member's goal/level rep scheme. */
function trApiAddDefaults(array $row, array $member): array {
    $level  = trLevel($member['fitness_level'] ?? '');
    $goal   = trProgramType($member['fitness_goal'] ?? '');
    $scheme = getRepSchemeFromConfig($goal, $level);
    $mode   = wk_track_mode($row);
    $row['sets'] = $scheme['sets'];
    $row['rest_seconds'] = getRestTimeFromConfig($goal);
    $row['reps'] = $mode === 'time' ? wk_target($row, $level)['text'] . 's' : $scheme['reps'];
    return trItem($row, $level);
}

/** Last time / tips for these items (rows need exercise_id, exercise_name, equipment_name, movement_type, category_name). */
function trApiHints($db, array $member, array $rows, string $before): array {
    return trHints($db, (int)$member['member_id'], $rows, $before, trLevel($member['fitness_level'] ?? ''));
}

try {
    switch ($action) {

    case 'library': {
        $mid = (int)($_GET['member_id'] ?? 0);
        if ($mid > 0 && !trMember($db, $tid, $mid)) trApiOut(['success' => false, 'message' => 'Member not found or not assigned to you.']);
        $cats = $db->query("SELECT category_id AS id, category_name AS name FROM exercise_categories ORDER BY category_name")->resultSet();
        $eqs  = $db->query("SELECT equipment_id AS id, equipment_name AS name FROM equipment_types ORDER BY equipment_name")->resultSet();
        trApiOut(['success' => true, 'items' => trLibrary($db, $mid), 'categories' => $cats, 'equipment' => $eqs]);
    }

    case 'items': {
        $member = trMember($db, $tid, (int)($_GET['member_id'] ?? 0));
        if (!$member) trApiOut(['success' => false, 'message' => 'Member not found or not assigned to you.']);
        $ids = array_slice(array_filter(array_map('intval', explode(',', (string)($_GET['eids'] ?? '')))), 0, 30);
        $before = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['before'] ?? '')) ? $_GET['before'] : date('Y-m-d');
        $rows = trExerciseRows($db, $ids);
        if (!$rows) trApiOut(['success' => false, 'message' => 'Exercise not found.']);
        $items = [];
        foreach ($ids as $eid) if (isset($rows[$eid])) $items[] = trApiAddDefaults($rows[$eid], $member);
        trApiOut(['success' => true, 'items' => $items, 'hints' => trApiHints($db, $member, array_values($rows), $before)]);
    }

    case 'start': {
        $sid = (int)($_GET['session_id'] ?? 0);
        $before = date('Y-m-d'); $exclude = 0;
        if ($sid > 0) {
            $s = trSessionRow($db, $tid, $sid);
            if (!$s) trApiOut(['success' => false, 'message' => 'Session not found or not yours.']);
            $member = trMember($db, $tid, (int)$s['member_id']);
            $before = (string)$s['session_date']; $exclude = $sid;
        } else {
            $member = trMember($db, $tid, (int)($_GET['member_id'] ?? 0));
        }
        if (!$member) trApiOut(['success' => false, 'message' => 'Member not found or not assigned to you.']);
        $res = trStartItems($db, $tid, $member, (string)($_GET['from'] ?? ''), [
            'kind' => (string)($_GET['kind'] ?? ''), 'seed' => (int)($_GET['seed'] ?? 0),
            'day_id' => (int)($_GET['day_id'] ?? 0), 'src_session' => (int)($_GET['src_session'] ?? 0), 'exclude' => $exclude,
        ]);
        if (isset($res['error'])) trApiOut(['success' => false, 'message' => $res['error']]);
        $rows = trExerciseRows($db, array_column($res['items'], 'eid'));
        $res['hints'] = trApiHints($db, $member, array_values($rows), $before);
        trApiOut(['success' => true] + $res);
    }

    case 'add_exercise': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') trApiOut(['success' => false, 'message' => 'Invalid request.']);
        $name = trClean($_POST['name'] ?? '', 100);
        if (mb_strlen($name) < 3) trApiOut(['success' => false, 'message' => 'Give the exercise a name (at least 3 letters).']);
        $dup = $db->query("SELECT exercise_id FROM exercises WHERE LOWER(exercise_name) = LOWER(:n) LIMIT 1")->bind(':n', $name)->single();
        if ($dup) trApiOut(['success' => false, 'message' => 'An exercise with this name is already in the library — search for it instead.']);
        $cat = (int)($_POST['category_id'] ?? 0);
        if ($cat && !$db->query("SELECT 1 AS ok FROM exercise_categories WHERE category_id = :c")->bind(':c', $cat)->single()) $cat = 0;
        $eq = (int)($_POST['equipment_id'] ?? 0);
        if ($eq && !$db->query("SELECT 1 AS ok FROM equipment_types WHERE equipment_id = :e")->bind(':e', $eq)->single()) $eq = 0;
        $diff = in_array($_POST['difficulty'] ?? '', ['beginner', 'intermediate', 'advanced'], true) ? $_POST['difficulty'] : 'beginner';
        $move = in_array($_POST['movement_type'] ?? '', ['compound', 'isolation', 'cardio', 'stretch', 'power', 'unilateral'], true) ? $_POST['movement_type'] : 'compound';
        $db->query("INSERT INTO exercises (exercise_name, category_id, equipment_id, difficulty, movement_type, created_at)
                    VALUES (:n, :c, :e, :d, :m, NOW())")
           ->bind(':n', $name)->bind(':c', $cat ?: null)->bind(':e', $eq ?: null)->bind(':d', $diff)->bind(':m', $move)->execute();
        $eid = (int)$db->lastInsertId();
        if (function_exists('logActivity')) logActivity('ADD_EXERCISE', 'exercises', $eid, null, ['name' => $name]);
        $row = trExerciseRows($db, [$eid])[$eid] ?? null;
        if (!$row) trApiOut(['success' => false, 'message' => 'The exercise was not saved. Please try again.']);
        $group = wk_muscle_group($row['category_name'] ?? null, $row['exercise_name']);
        trApiOut(['success' => true, 'item' => [
            'eid' => $eid, 'name' => trDec($row['exercise_name']), 'group' => $group, 'color' => wk_group_color($group),
            'equip' => (string)(wk_equipment($row) ?? ''), 'mode' => wk_track_mode($row), 'move' => (string)$row['movement_type'],
            'diff' => (string)$row['difficulty'], 'thumb' => '', 'used' => 0, 'last' => null,
        ]]);
    }

    default:
        trApiOut(['success' => false, 'message' => 'Unknown action.']);
    }
} catch (Exception $e) {
    error_log('training_api ' . $action . ': ' . $e->getMessage());
    trApiOut(['success' => false, 'message' => 'Something went wrong. Please try again.']);
}
