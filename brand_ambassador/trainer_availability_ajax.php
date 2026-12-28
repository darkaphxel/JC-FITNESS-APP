<?php
// ============================================
// BRAND AMBASSADOR – TRAINER AVAILABILITY: JSON API
// Used by trainer_availability.php (calendar + editors). Same pattern as
// sessions_ajax.php: a plain session check that always answers JSON (the
// page guard would redirect an expired session into fetch()).
//
//   GET  ajax=range&from&to[&trainer]   calendar data for a date range
//   GET  ajax=week&trainer_id           one trainer's weekly hours (editor)
//   GET  ajax=summary                   headline tiles
//   POST action=save_week               replace weekly hours   (csrf)
//   POST action=save_date               set/clear one date     (csrf)
//
// Rules and reads: includes/trainer_availability.php. Every write is limited
// to trainers of the BA's own branch, re-validated here, checked against
// booked sessions (needs confirm=1 when it would leave some outside the new
// hours, plus resolve=keep|cancel for what happens to them — see
// includes/session_alerts.php), audited, and announced to the trainer in-app.
// ============================================

header('Content-Type: application/json');

require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/trainer_availability.php';
require_once '../includes/session_alerts.php';

$session = Session::getInstance();
if (!$session->isLoggedIn() || $session->getUserRole() !== 'brand_ambassador') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Session expired. Please log in again.']);
    exit;
}

$branch_id = (int)$session->getBranchId();
$actor_id  = (int)$session->getUserId();
$db        = Database::getInstance();

function avOut(array $data) { echo json_encode($data); exit; }
function avFail(string $msg, int $code = 200) { http_response_code($code); avOut(['success' => false, 'message' => $msg]); }
function avValidDate($d): bool { $dt = DateTime::createFromFormat('!Y-m-d', (string)$d); return $dt && $dt->format('Y-m-d') === $d; }
function avDec($s): string { return html_entity_decode(trim((string)$s), ENT_QUOTES, 'UTF-8'); }

if ($branch_id <= 0) avFail('Your account is not assigned to a branch.', 403);

/** Trainer of this branch, or null. */
function avTrainer($db, int $branch_id, int $trainer_id) {
    if ($trainer_id <= 0) return null;
    return $db->query("SELECT t.trainer_id, t.trainer_code, t.is_active, t.max_sessions_per_day, u.first_name, u.last_name, u.profile_photo
                       FROM trainers t JOIN users u ON u.user_id = t.user_id
                       WHERE t.trainer_id = :tid AND t.branch_id = :bid")
              ->bind(':tid', $trainer_id)->bind(':bid', $branch_id)->single() ?: null;
}
function avTrainerJson(array $t): array {
    $fn = avDec($t['first_name']); $ln = avDec($t['last_name']);
    return [
        'id' => (int)$t['trainer_id'], 'name' => trim("$fn $ln"), 'code' => (string)$t['trainer_code'],
        'initials' => mb_strtoupper(mb_substr($fn, 0, 1) . mb_substr($ln, 0, 1)) ?: '?',
        'photo' => !empty($t['profile_photo']) ? BASE_PATH . '/' . ltrim($t['profile_photo'], '/') : '',
        'active' => (int)$t['is_active'] === 1, 'max' => (int)($t['max_sessions_per_day'] ?: 8),
    ];
}

// ─────────────────────────────────────────────────────────────
// GET: calendar range
// ─────────────────────────────────────────────────────────────
if (($_GET['ajax'] ?? '') === 'range') {
    $from = (string)($_GET['from'] ?? ''); $to = (string)($_GET['to'] ?? '');
    if (!avValidDate($from) || !avValidDate($to) || $to < $from) avFail('Invalid date range.');
    if ((strtotime($to) - strtotime($from)) / 86400 > 45) avFail('Date range too long.');
    $only = (int)($_GET['trainer'] ?? 0);

    $rows = $db->query("SELECT t.trainer_id, t.trainer_code, t.is_active, t.max_sessions_per_day, u.first_name, u.last_name, u.profile_photo
                        FROM trainers t JOIN users u ON u.user_id = t.user_id
                        WHERE t.branch_id = :bid AND (t.is_active = 1 OR t.trainer_id = :only)
                        ORDER BY u.first_name, u.last_name")
               ->bind(':bid', $branch_id)->bind(':only', $only)->resultSet();
    if ($only) $rows = array_values(array_filter($rows, function ($r) use ($only) { return (int)$r['trainer_id'] === $only; }));
    $ids = array_map('intval', array_column($rows, 'trainer_id'));

    $week = jcAvailWeekly($db, $ids);
    $ovs  = jcAvailOverrides($db, $ids, $from, $to);
    $tos  = jcAvailTimeOff($db, $ids, $from, $to);

    // Booked sessions (not cancelled). Details only for week/day ranges.
    $withDetail = (strtotime($to) - strtotime($from)) / 86400 <= 7;
    $sessRows = $ids ? $db->query("SELECT s.trainer_id, s.session_date, s.start_time, s.end_time, s.status,
                                          CONCAT(u.first_name, ' ', u.last_name) AS member_name
                                   FROM sessions s
                                   LEFT JOIN members m ON m.member_id = s.member_id
                                   LEFT JOIN users u ON u.user_id = m.user_id
                                   WHERE s.trainer_id IN (" . jcAvailIdList($ids) . ")
                                     AND s.session_date BETWEEN :f AND :t AND s.status <> 'Cancelled'
                                   ORDER BY s.start_time")
                          ->bind(':f', $from)->bind(':t', $to)->resultSet() : [];
    $sess = [];
    foreach ($sessRows as $s) $sess[(int)$s['trainer_id']][$s['session_date']][] = $s;

    $trainers = [];
    foreach ($rows as $r) {
        $tid = (int)$r['trainer_id'];
        $tj = avTrainerJson($r);
        $tj['week'] = (object)($week[$tid] ?? []);
        $tj['week_hours'] = jcAvailWeekSummary($week[$tid] ?? [])['hours'];
        $trainers[] = $tj;
    }

    $days = [];
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        $cells = [];
        foreach ($ids as $tid) {
            $res = jcAvailResolve($week[$tid] ?? [], $ovs[$tid][$d] ?? null, $tos[$tid] ?? [], $d);
            $list = $sess[$tid][$d] ?? [];
            $n = 0; $out = 0; $det = [];
            foreach ($list as $s) {
                $open = in_array($s['status'], ['Scheduled', 'Confirmed'], true);
                $isOut = $open && !jcAvailFits($res, $s['start_time'], $s['end_time']);
                $n++; if ($isOut) $out++;
                if ($withDetail) $det[] = ['s' => substr($s['start_time'], 0, 5), 'e' => $s['end_time'] ? substr($s['end_time'], 0, 5) : null,
                                           'm' => avDec($s['member_name']) ?: 'Member', 'st' => $s['status'], 'out' => $isOut];
            }
            $cell = ['state' => $res['state'], 'start' => $res['start'], 'end' => $res['end'], 'reason' => $res['reason'],
                     'pending' => $res['pending'], 'n' => $n, 'out' => $out];
            if (isset($ovs[$tid][$d])) $cell['by'] = $ovs[$tid][$d]['by'];
            if ($withDetail) $cell['sess'] = $det;
            $cells[$tid] = $cell;
        }
        $days[$d] = (object)$cells;
    }

    avOut(['success' => true, 'today' => date('Y-m-d'), 'from' => $from, 'to' => $to, 'trainers' => $trainers, 'days' => (object)$days]);
}

// ─────────────────────────────────────────────────────────────
// GET: one trainer's weekly hours
// ─────────────────────────────────────────────────────────────
if (($_GET['ajax'] ?? '') === 'week') {
    $t = avTrainer($db, $branch_id, (int)($_GET['trainer_id'] ?? 0));
    if (!$t) avFail('Trainer not found in your branch.');
    $tid = (int)$t['trainer_id'];
    $week = jcAvailWeekly($db, [$tid])[$tid] ?? [];
    $last = $db->query("SELECT a.created_at, CONCAT(u.first_name, ' ', u.last_name) AS by_name
                        FROM trainer_availability a LEFT JOIN users u ON u.user_id = a.updated_by
                        WHERE a.trainer_id = :tid ORDER BY a.created_at DESC LIMIT 1")->bind(':tid', $tid)->single();
    avOut(['success' => true, 'trainer' => avTrainerJson($t), 'week' => (object)$week,
           'updated' => $last ? ['at' => $last['created_at'], 'by' => avDec($last['by_name'])] : null]);
}

// ─────────────────────────────────────────────────────────────
// GET: headline tiles
// ─────────────────────────────────────────────────────────────
if (($_GET['ajax'] ?? '') === 'summary') {
    avOut(['success' => true, 'summary' => jcAvailBranchSummary($db, $branch_id)]);
}

// ─────────────────────────────────────────────────────────────
// POST: writes (CSRF + own branch)
// ─────────────────────────────────────────────────────────────
$action = (string)($_POST['action'] ?? '');
if ($action === 'save_week' || $action === 'save_date') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        avFail('Your session has expired or the request was not valid. Please reload the page and try again.', 403);
    }
    $t = avTrainer($db, $branch_id, (int)($_POST['trainer_id'] ?? 0));
    if (!$t) avFail('Trainer not found in your branch.');
    $tid     = (int)$t['trainer_id'];
    $tName   = trim(avDec($t['first_name']) . ' ' . avDec($t['last_name']));
    $confirm = ($_POST['confirm'] ?? '') === '1';
    // what happens to booked sessions the change leaves outside the hours
    // (includes/session_alerts.php): keep = flag + alert members and trainer,
    // cancel = cancel them and tell the members why
    $resolve = ($_POST['resolve'] ?? '') === 'cancel' ? 'cancel' : 'keep';
    $affectedOut = function (array $aff) {
        return array_map(function ($a) {
            return ['date' => $a['date'], 'label' => date('D, M j', strtotime($a['date'])) . ' · ' . jcAvailLabel($a['start']), 'member' => $a['member']];
        }, $aff);
    };
    $handledText = function (int $n) use ($resolve) {
        if (!$n) return '';
        $s = $n === 1 ? ' booked session' : ' booked sessions';
        return $resolve === 'cancel' ? " {$n}{$s} cancelled; the members were told why."
                                     : " {$n}{$s} need" . ($n === 1 ? 's' : '') . ' a new time; the trainer and members were alerted.';
    };

    // ── Weekly hours ──
    if ($action === 'save_week') {
        $parsed = jcAvailParseWeek($_POST['days'] ?? [], (int)$t['is_active'] === 1);
        if (!$parsed['ok']) avFail($parsed['message']);
        $new = $parsed['days'];
        $old = jcAvailWeekly($db, [$tid])[$tid] ?? [];
        $diff = jcAvailDiff($old, $new);
        if (!$diff) avOut(['success' => true, 'unchanged' => true, 'message' => 'No changes to save.']);

        $affected = jcAvailAffectedSessions($db, $tid, $new, null);
        if ($affected && !$confirm) {
            avOut(['success' => false, 'needs_confirm' => true, 'affected' => $affectedOut($affected),
                   'message' => count($affected) . ' booked session' . (count($affected) === 1 ? '' : 's') . ' would fall outside the new hours.']);
        }

        try {
            $db->beginTransaction();
            jcAvailSaveWeek($db, $tid, $new, $actor_id);
            jcAvailNotifyTrainer($db, $tid, $old ? 'Working hours updated' : 'Working hours set',
                ($old ? 'Branch management updated your weekly hours. ' . implode('; ', $diff)
                      : 'Branch management set your weekly hours: ' . implode('; ', jcAvailWeekText($new))) . '.');
            $handled = jcSessionResolveAffected($db, array_column($affected, 'session_id'), $resolve, 'Branch management changed your weekly hours');
            logActivity('UPDATE_TRAINER_AVAILABILITY', 'trainer_availability', $tid, ['week' => $old],
                        ['week' => $new, 'affected_sessions' => array_column($affected, 'session_id'), 'sessions' => $affected ? $resolve : null]);
            $db->commit();
        } catch (Exception $e) {
            $db->rollback();
            error_log('save_week error: ' . $e->getMessage());
            avFail('Could not save the hours. Please try again.');
        }
        $sum = jcAvailWeekSummary($new);
        avOut(['success' => true, 'message' => "Hours saved for $tName." . $handledText($handled), 'summary' => $sum, 'affected' => $handled]);
    }

    // ── One date ──
    $date   = (string)($_POST['date'] ?? '');
    $mode   = (string)($_POST['mode'] ?? '');
    $reason = trim(strip_tags((string)($_POST['reason'] ?? '')));
    if (!avValidDate($date)) avFail('Choose a valid date.');
    if ($date < date('Y-m-d')) avFail('Past dates can\'t be changed.');
    if ($date > date('Y-m-d', strtotime('+1 year'))) avFail('Choose a date within the next 12 months.');
    if (!in_array($mode, ['regular', 'custom', 'off'], true)) avFail('Choose regular hours, different hours or unavailable.');
    if (mb_strlen($reason) > 200) avFail('Keep the note under 200 characters.');
    if ($mode === 'off' && $reason === '') avFail('Add a short reason so the trainer knows why.');

    $weekDays = jcAvailWeekly($db, [$tid])[$tid] ?? [];
    $dayName  = date('l', strtotime($date));
    $prettyDate = date('D, M j, Y', strtotime($date));
    $start = $end = null;
    if ($mode === 'custom') {
        $start = (string)($_POST['start'] ?? ''); $end = (string)($_POST['end'] ?? '');
        if ($err = jcAvailValidateWindow($start, $end)) avFail(ucfirst($err));
        $start = jcAvailHHMM(jcAvailMinutes($start)); $end = jcAvailHHMM(jcAvailMinutes($end));
        // Same as the weekly hours → that's just "regular"
        if (isset($weekDays[$dayName]) && $weekDays[$dayName]['start'] === $start && $weekDays[$dayName]['end'] === $end) $mode = 'regular';
    }
    $tos = jcAvailTimeOff($db, [$tid], $date, $date)[$tid] ?? [];
    $onLeave = array_filter($tos, function ($x) { return $x['status'] === 'Approved'; });
    if ($onLeave && $mode !== 'regular') avFail("$tName is on approved time off that day. Change the time-off request in Sessions instead.");

    $oldOv = jcAvailOverrides($db, [$tid], $date, $date)[$tid][$date] ?? null;
    if ($mode === 'regular' && $oldOv === null) avOut(['success' => true, 'unchanged' => true, 'message' => 'No changes to save.']);
    $newOv = $mode === 'regular' ? null : ['available' => $mode === 'custom', 'start' => $start, 'end' => $end, 'reason' => $reason, 'by' => ''];

    $affected = jcAvailAffectedSessions($db, $tid, null, [$date => $newOv]);
    if ($affected && !$confirm) {
        avOut(['success' => false, 'needs_confirm' => true, 'affected' => $affectedOut($affected),
               'message' => count($affected) . ' booked session' . (count($affected) === 1 ? '' : 's') . ' on this date would fall outside the new hours.']);
    }

    $what = $mode === 'regular' ? ('back to your regular hours' . (isset($weekDays[$dayName]) ? ' (' . jcAvailRangeLabel($weekDays[$dayName]['start'], $weekDays[$dayName]['end']) . ')' : ' (day off)'))
          : ($mode === 'custom' ? 'working ' . jcAvailRangeLabel($start, $end) : 'not available');
    try {
        $db->beginTransaction();
        jcAvailSaveOverride($db, $tid, $date, $mode, $start, $end, $reason, $actor_id);
        jcAvailNotifyTrainer($db, $tid, 'Schedule change for ' . date('M j', strtotime($date)),
            "Branch management set $prettyDate: $what." . ($reason !== '' ? " Note: $reason" : ''));
        $handled = jcSessionResolveAffected($db, array_column($affected, 'session_id'), $resolve,
            'Branch management ' . ($mode === 'off' ? 'marked you unavailable' : 'changed your hours') . ' on ' . date('D, M j', strtotime($date)));
        logActivity('UPDATE_TRAINER_DATE_HOURS', 'trainer_special_hours', $tid, ['date' => $date, 'override' => $oldOv],
                    ['date' => $date, 'mode' => $mode, 'start' => $start, 'end' => $end, 'reason' => $reason,
                     'affected_sessions' => array_column($affected, 'session_id'), 'sessions' => $affected ? $resolve : null]);
        $db->commit();
    } catch (Exception $e) {
        $db->rollback();
        error_log('save_date error: ' . $e->getMessage());
        avFail('Could not save this date. Please try again.');
    }
    avOut(['success' => true, 'message' => ($mode === 'regular' ? "$prettyDate is back to regular hours." : "$prettyDate updated for $tName.") . $handledText($handled), 'affected' => $handled]);
}

avFail('Unknown action.');
