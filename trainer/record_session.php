<?php
// ============================================
// TRAINER - RECORD SESSION (logbook)
// One page to run and record a session: check-in (present / partial /
// no-show + weigh-in) → every exercise with its sets in its own unit
// (kg × reps, reps, or seconds) → "+ Add exercise" for anything done that
// wasn't planned → a note and how it felt per exercise → a note for the
// member → Finish. Entries are kept on this device until finished.
// A completed session opens on its summary with the next steps.
// Data rules: trainer/training_helpers.php (trSaveSessionWorkout,
// trAppendExercises, trLogExercise); status/streak/rating notice:
// includes/SessionService.php completeSessionEffects().
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/SessionService.php';
require_once __DIR__ . '/training_helpers.php';

$auth->requireRole(['trainer']);

$user_id = (int)$_SESSION['user_id'];
$db = Database::getInstance();
$trainer = trTrainer($db, $user_id);
if (!$trainer) {
    echo '<div class="alert alert-danger">Trainer not found</div>';
    exit();
}
$trainer_id = (int)$trainer['trainer_id'];
$is_ajax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';

// ═══════════════════════════════════════════════════════════
// POST — finish the session (or mark it a no-show)
// payload (JSON): session_id, attendance (present|partial|no_show), body_weight,
//   member_note, name, focus, items: [{weid, eid, added, feel, note, plan{sets,target,rest,weight}, sets:[{r,w,t,done}]}]
// ═══════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $out = function (array $a) { echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit(); };
    if (!$is_ajax || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $out(['success' => false, 'message' => 'Your session has expired. Please reload the page and try again.']);
    }
    $p = json_decode((string)($_POST['payload'] ?? ''), true);
    if (!is_array($p)) $out(['success' => false, 'message' => 'Nothing to save.']);

    $session_id = (int)($p['session_id'] ?? 0);
    $attendance = in_array($p['attendance'] ?? '', ['present', 'partial', 'no_show'], true) ? $p['attendance'] : 'present';
    $sessionService = new SessionService();

    try {
        $db->beginTransaction();

        // This trainer's own session, locked so a double-click or a retry can't record it twice
        $info = $db->query("SELECT session_id, member_id, trainer_id, workout_day_id, session_date, start_time, end_time, status
                            FROM sessions WHERE session_id = :sid AND trainer_id = :tid FOR UPDATE")
                   ->bind(':sid', $session_id)->bind(':tid', $trainer_id)->single();
        if (!$info) throw new Exception('Session not found or not assigned to you.');
        if (!in_array($info['status'], ['Scheduled', 'Confirmed', 'Rescheduled'], true)) {
            $db->rollback();
            $out(['success' => true, 'already' => true, 'message' => "This session is already {$info['status']}."]);
        }
        if ($info['session_date'] > date('Y-m-d')) {
            throw new Exception('This session is on ' . date('D, M j', strtotime($info['session_date'])) . '. You can record it on the day.');
        }

        $member = $db->query("SELECT m.member_id, m.user_id, m.membership_status, m.fitness_goal, m.fitness_level, u.first_name, u.last_name
                              FROM members m JOIN users u ON u.user_id = m.user_id WHERE m.member_id = :mid")
                     ->bind(':mid', (int)$info['member_id'])->single();
        if (!$member) throw new Exception('Member not found.');
        $info['member_user_id'] = (int)$member['user_id'];

        // ── Did not come (allowed even when the membership has lapsed: nothing is logged) ──
        if ($attendance === 'no_show') {
            $sessionService->noShowEffects($info);
            if (function_exists('logActivity')) logActivity('SESSION_NO_SHOW', 'sessions', $session_id, ['status' => $info['status']], ['status' => 'No-Show']);
            $db->commit();
            $out(['success' => true, 'message' => 'Marked as no-show.']);
        }

        // A lapsed membership stops new records (past ones stay)
        if ($member['membership_status'] === 'Expired') {
            throw new Exception("This member's membership has ended. Sessions can't be recorded until it is renewed.");
        }

        // ── The session's own trainer workout, if it has one ──
        $day_id = 0; $planned = [];
        if (!empty($info['workout_day_id'])) {
            $own = $db->query("SELECT wd.day_id FROM workout_days wd JOIN workout_programs wp ON wp.program_id = wd.program_id
                               WHERE wd.day_id = :d AND wp.member_id = :mid AND wp.created_by = 'trainer'")
                      ->bind(':d', (int)$info['workout_day_id'])->bind(':mid', (int)$info['member_id'])->single();
            if ($own) {
                $day_id = (int)$own['day_id'];
                foreach (trPlanItems($db, $day_id) as $r) $planned[(int)$r['workout_exercise_id']] = $r;
            }
        }

        // ── What was done: only ticked sets count ──
        $todo = []; $new_ids = [];
        foreach (array_slice(is_array($p['items'] ?? null) ? $p['items'] : [], 0, 40) as $it) {
            if (!is_array($it)) continue;
            $sets = array_values(array_filter((array)($it['sets'] ?? []), fn($s) => is_array($s) && !empty($s['done'])));
            if (!$sets) continue;
            $feel = in_array($it['feel'] ?? null, ['easy', 'moderate', 'hard'], true) ? $it['feel'] : null;
            $note = (string)($it['note'] ?? '');
            $weid = (int)($it['weid'] ?? 0);
            if ($weid && isset($planned[$weid])) {
                $todo[] = ['weid' => $weid, 'row' => $planned[$weid], 'sets' => $sets, 'feel' => $feel, 'note' => $note];
                continue;
            }
            $eid = (int)($it['eid'] ?? 0);
            if ($eid <= 0) continue;
            $plan = is_array($it['plan'] ?? null) ? $it['plan'] : [];
            $todo[] = ['weid' => 0, 'eid' => $eid, 'sets' => $sets, 'feel' => $feel, 'note' => $note,
                       'plan' => ['sets' => (int)($plan['sets'] ?? count($sets)), 'target' => (string)($plan['target'] ?? ''),
                                  'rest' => (int)($plan['rest'] ?? 60), 'weight' => (string)($plan['weight'] ?? '')]];
            $new_ids[] = $eid;
        }
        if (!$todo) throw new Exception('Tick (✓) at least one set before finishing — or choose No-show at the top.');

        // Exercises that weren't on the plan go on the session's workout, so they
        // show in the member's history and progress like everything else
        $rows = trExerciseRows($db, $new_ids);
        $new = [];
        foreach ($todo as $i => $t) {
            if ($t['weid']) continue;
            if (!isset($rows[$t['eid']])) { unset($todo[$i]); continue; }
            $new[$i] = ['eid' => $t['eid'], 'mode' => wk_track_mode($rows[$t['eid']]), 'sets' => max(1, $t['plan']['sets']),
                        'target' => $t['plan']['target'], 'rest' => $t['plan']['rest'], 'weight' => $t['plan']['weight']];
        }
        if ($new) {
            if ($day_id) {
                $map = trAppendExercises($db, $day_id, $new);
            } else {
                // No workout was planned: what was done becomes this session's workout
                $saved = trSaveSessionWorkout($db, $trainer_id, $member, $info, $new, [
                    'name' => (string)($p['name'] ?? ''), 'focus' => (string)($p['focus'] ?? ''), 'note' => '',
                ]);
                $day_id = $saved['day_id']; $map = $saved['map'];
            }
            foreach ($map as $i => $weid) {
                $todo[$i]['weid'] = $weid;
                $todo[$i]['row']  = $rows[$todo[$i]['eid']] + ['workout_exercise_id' => $weid, 'sets' => $new[$i]['sets']];
            }
        }

        // ── Log each exercise (dated to the session) ──
        $ctx = ['member_id' => (int)$info['member_id'], 'member_user_id' => (int)$member['user_id'],
                'session_date' => (string)$info['session_date'], 'session_dt' => $info['session_date'] . ' ' . substr((string)$info['start_time'], 0, 8)];
        $lines = [];
        foreach ($todo as $t) {
            if (empty($t['row'])) continue;
            $raw = array_map(fn($s) => ['r' => $s['r'] ?? 0, 'w' => $s['w'] ?? 0, 't' => $s['t'] ?? 0], $t['sets']);
            $line = trLogExercise($db, $ctx, $t['row'], $raw, $t['feel'], $t['note']);
            if ($line) $lines[] = $line;
        }
        if (!$lines) throw new Exception('Enter the reps (or seconds) for the sets you ticked.');

        // ── Weigh-in ──
        $bw = round((float)($p['body_weight'] ?? 0), 1);
        if ($bw > 0) {
            if ($bw < 20 || $bw > 300) throw new Exception('Body weight should be between 20 and 300 kg.');
            $db->query("INSERT INTO member_weight_logs (member_id, recorded_by, log_date, body_weight)
                        VALUES (:mid, :uid, :d, :w)
                        ON DUPLICATE KEY UPDATE body_weight = VALUES(body_weight), recorded_by = VALUES(recorded_by)")
               ->bind(':mid', (int)$info['member_id'])->bind(':uid', $user_id)->bind(':d', $info['session_date'])->bind(':w', $bw)->execute();
            // the profile weight follows the newest weigh-in only
            $db->query("UPDATE members SET weight = :w WHERE member_id = :mid
                        AND NOT EXISTS (SELECT 1 FROM member_weight_logs l WHERE l.member_id = :mid2 AND l.log_date > :d)")
               ->bind(':w', $bw)->bind(':mid', (int)$info['member_id'])->bind(':mid2', (int)$info['member_id'])->bind(':d', $info['session_date'])->execute();
        }

        // ── Close the session: status, streak, rating request (shared with every completion path) ──
        $member_note = trClean($p['member_note'] ?? '', 1000, true);
        $suffix = "\nSession recorded on " . date('M j, Y', strtotime($info['session_date'])) . ($attendance === 'partial' ? ' (partial session)' : '')
                . ($member_note !== '' ? "\nNote for member: " . $member_note : '');
        $complete = $sessionService->completeSessionEffects($info, $suffix);
        if (!$complete['workout_schedule_synced'] && $day_id > 0) {
            $db->query("UPDATE workout_schedule SET status = 'Completed', completed_at = NOW()
                        WHERE member_id = :mid AND workout_day_id = :day AND scheduled_date = :d AND status = 'Scheduled'")
               ->bind(':mid', (int)$info['member_id'])->bind(':day', $day_id)->bind(':d', $info['session_date'])->execute();
        }

        $db->query("UPDATE trainers SET total_sessions_completed = total_sessions_completed + 1, last_session_date = :d WHERE trainer_id = :tid")
           ->bind(':d', $info['session_date'])->bind(':tid', $trainer_id)->execute();

        // Weekly cycle (unchanged): every workout scheduled this week done → week complete
        $cycle = $db->query("SELECT cycle_id FROM member_workout_cycles WHERE member_id = :mid AND status = 'active' ORDER BY cycle_id DESC LIMIT 1")
                    ->bind(':mid', (int)$info['member_id'])->single();
        if ($cycle) {
            $sd = new DateTime($info['session_date']);
            $wk_s = (clone $sd)->modify('monday this week')->format('Y-m-d');
            $wk_e = (clone $sd)->modify('sunday this week')->format('Y-m-d');
            $done_n = (int)$db->query("SELECT COUNT(DISTINCT schedule_id) AS c FROM workout_schedule WHERE member_id = :mid AND scheduled_date BETWEEN :s AND :e AND status = 'Completed'")
                              ->bind(':mid', (int)$info['member_id'])->bind(':s', $wk_s)->bind(':e', $wk_e)->single()['c'];
            $all_n  = (int)$db->query("SELECT COUNT(*) AS c FROM workout_schedule WHERE member_id = :mid AND scheduled_date BETWEEN :s AND :e")
                              ->bind(':mid', (int)$info['member_id'])->bind(':s', $wk_s)->bind(':e', $wk_e)->single()['c'];
            if ($all_n > 0 && $done_n >= $all_n) {
                $db->query("UPDATE member_workout_cycles SET status = 'completed', completed_at = NOW() WHERE cycle_id = :cid")->bind(':cid', $cycle['cycle_id'])->execute();
                $db->query("UPDATE member_workout_status SET current_streak_weeks = current_streak_weeks + 1, total_workouts_completed = total_workouts_completed + 1 WHERE member_id = :mid")
                   ->bind(':mid', (int)$info['member_id'])->execute();
                $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status)
                            VALUES (:uid, 'In-App', '🎉 Week Complete!', :msg, 'workout_week', :mid, 'Pending')")
                   ->bind(':uid', (int)$member['user_id'])->bind(':msg', "Congratulations! You completed all {$all_n} workouts this week! Keep up the great work!")
                   ->bind(':mid', (int)$info['member_id'])->execute();
            }
        }

        // The member's own copy of the note (member pages don't show session notes)
        if ($member_note !== '') {
            jcSessionNotify($db, (int)$member['user_id'], 'A note from your trainer',
                trName($trainer) . ' on your session ' . date('M j', strtotime($info['session_date'])) . ': ' . $member_note, $session_id);
        }

        if (function_exists('logActivity')) {
            logActivity('RECORD_SESSION', 'sessions', $session_id, ['status' => $info['status']],
                        ['status' => 'Completed', 'attendance' => $attendance, 'exercises' => count($lines)]);
        }
        $db->commit();

        $prs = array_values(array_filter($lines, fn($l) => $l['is_pr']));
        $out(['success' => true, 'message' => 'Session saved — ' . count($lines) . ' exercise' . (count($lines) === 1 ? '' : 's') . ' logged.',
              'records' => count($prs)]);
    } catch (Exception $e) {
        if ($db->getConnection()->inTransaction()) $db->rollback();
        error_log('Record session error: ' . $e->getMessage());
        $out(['success' => false, 'message' => $e->getMessage()]);
    }
}

// ═══════════════════════════════════════════════════════════
// GET
// ═══════════════════════════════════════════════════════════
$today = date('Y-m-d');
$session_id = (int)($_GET['session_id'] ?? 0);
$s = $session_id ? trSessionRow($db, $trainer_id, $session_id) : null;
$state = $s ? trSessionState($s, $today) : '';
$just_done = !empty($_GET['done']);
?>
<div class="tr-page jc-staff" id="tlRoot">

<div class="tr-head">
    <div>
        <button type="button" class="tr-link" onclick="TR.go('schedule_calendar.php', 'Sessions')"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Sessions</button>
        <h2 class="tr-title" style="margin-top:4px"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i><?= $state === 'done' || $state === 'no_show' || $state === 'cancelled' ? 'Session summary' : 'Record session' ?></h2>
    </div>
</div>

<?php if (!$s): // ── No session picked (or not this trainer's): sessions to record ──
    $pick = array_merge(
        trSessions($db, $trainer_id, ['from' => $today, 'to' => $today, 'statuses' => TR_OPEN_STATUSES]),
        trSessions($db, $trainer_id, ['from' => date('Y-m-d', strtotime('-14 days')), 'to' => date('Y-m-d', strtotime('-1 day')), 'statuses' => TR_OPEN_STATUSES, 'order' => 'desc'])
    );
?>
    <?php if ($session_id): ?>
    <div class="jc-alert jc-alert--warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div>That session wasn't found, or it isn't one of yours.</div></div>
    <?php endif; ?>
    <section class="tr-card">
        <div class="tr-card-head"><h3 class="tr-card-title"><i class="fa-solid fa-list-check" aria-hidden="true"></i>Which session are you recording?</h3><span class="tr-card-count"><?= count($pick) ?> open</span></div>
        <?php if ($pick): ?>
        <div class="tr-rows"><?php foreach ($pick as $row) echo trRowHtml($row, ['today' => $today, 'show_date' => true]); ?></div>
        <?php else: ?>
        <div class="tr-empty"><i class="fa-solid fa-mug-hot"></i><b>Nothing to record right now</b><p>Today's sessions and any you haven't recorded yet show up here.</p>
            <button type="button" class="jc-btn jc-btn--secondary" onclick="TR.go('schedule_calendar.php', 'Sessions')"><i class="fa-solid fa-calendar-days" aria-hidden="true"></i>Open Sessions</button></div>
        <?php endif; ?>
    </section>

<?php elseif (in_array($state, ['needs_plan', 'planned'], true)): // ── Booked for a later day ──
    $act = trNextAction($s, $state); ?>
    <section class="tr-card">
        <div class="tl-hero">
            <?= trAvatar($s, 56) ?>
            <div class="tl-hero-main">
                <h3 class="tl-hero-name"><?= jcE(trName($s)) ?></h3>
                <div class="tl-hero-meta"><span><i class="fa-regular fa-calendar" aria-hidden="true"></i><?= jcE(date('l, M j', strtotime($s['session_date']))) ?></span><span><i class="fa-regular fa-clock" aria-hidden="true"></i><?= jcE(trTimeRange($s['start_time'], $s['end_time'])) ?></span></div>
            </div>
        </div>
        <div class="tr-card-body" style="border-top:1px solid var(--jc-border)">
            <div class="tr-empty" style="padding:12px">
                <i class="fa-regular fa-calendar-check"></i>
                <b>This session is <?= jcE(trDayLabel($s['session_date'], $today) === 'Tomorrow' ? 'tomorrow' : 'on ' . date('D, M j', strtotime($s['session_date']))) ?></b>
                <p>You can record it on the day. <?= $state === 'planned' ? 'Its workout is ready: ' . jcE(trPlanLabel($s)) . '.' : 'Plan the workout now so you\'re ready.' ?></p>
                <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:center">
                    <?= trActionButton($s, $act, '') ?>
                    <button type="button" class="jc-btn jc-btn--secondary" onclick="TR.go('schedule_calendar.php', 'Sessions')">Back to Sessions</button>
                </div>
            </div>
        </div>
    </section>

<?php elseif (in_array($state, ['done', 'no_show', 'cancelled'], true)): // ── Summary ──
    $log = $state === 'done' ? trSessionLog($db, $s) : [];
    $items = $log['items'] ?? [];
    $sets_n = array_sum(array_column($items, 'sets'));
    $volume = array_sum(array_column($items, 'volume'));
    $prs = [];
    if ($state === 'done' && $items) {
        $names = array_map(fn($x) => $x['name'], $items);
        $rows_pr = $db->query("SELECT exercise_name, milestone_type, milestone_value FROM progress_milestones
                               WHERE member_id = :mid AND achieved_date = :d AND milestone_type IN ('weight_pr','reps_pr','time_pr')")
                      ->bind(':mid', (int)$s['member_id'])->bind(':d', $log['date'])->resultSet();
        foreach ($rows_pr as $r) if (in_array(trDec($r['exercise_name']), $names, true)) $prs[trDec($r['exercise_name'])] = $r;
    }
    $weigh = $db->query("SELECT body_weight FROM member_weight_logs WHERE member_id = :mid AND log_date = :d")
                ->bind(':mid', (int)$s['member_id'])->bind(':d', $s['session_date'])->single();
    $next = trSessions($db, $trainer_id, ['member_id' => (int)$s['member_id'], 'from' => $today, 'statuses' => TR_OPEN_STATUSES, 'limit' => 1]);
    $next = $next[0] ?? null;
    $notes = trim(trDec($s['notes'] ?? ''));
    $hero = [
        'done'      => ['fa-check', '', $just_done ? 'Session saved — nice work!' : 'Session completed'],
        'no_show'   => ['fa-user-slash', ' is-noshow', 'Marked as a no-show'],
        'cancelled' => ['fa-xmark', ' is-cancel', 'This session was cancelled'],
    ][$state];
?>
    <section class="tr-card">
        <div class="ts-hero">
            <div class="ts-hero-icon<?= $hero[1] ?>"><i class="fa-solid <?= $hero[0] ?>" aria-hidden="true"></i></div>
            <div style="min-width:0;flex:1">
                <h2><?= jcE($hero[2]) ?></h2>
                <p><?= jcE(trName($s)) ?> · <?= jcE(date('D, M j', strtotime($s['session_date']))) ?> · <?= jcE(trTimeRange($s['start_time'], $s['end_time'])) ?><?= trHasPlan($s) ? ' · ' . jcE(trDec($s['plan_focus'] ?: $s['plan_name'])) : '' ?></p>
            </div>
            <?= trAvatar($s, 48) ?>
        </div>
        <?php if ($state === 'done'): ?>
        <div class="ts-tiles">
            <div class="tl-stat"><b><?= count($items) ?></b><span>Exercises</span></div>
            <div class="tl-stat"><b><?= (int)$sets_n ?></b><span>Sets</span></div>
            <div class="tl-stat"><b><?= $volume > 0 ? number_format($volume) . ' kg' : '—' ?></b><span>Volume lifted</span></div>
            <div class="tl-stat"><b><?= count($prs) ?: '—' ?></b><span>New records</span></div>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($state === 'done'): ?>
    <section class="tr-card">
        <div class="tr-card-head"><h3 class="tr-card-title"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i>What was done</h3>
            <?php if ($weigh): ?><span class="tr-card-count"><i class="fa-solid fa-weight-scale" aria-hidden="true"></i> Weigh-in <?= jcE(trNum($weigh['body_weight'])) ?> kg</span><?php endif; ?></div>
        <?php if ($items): ?>
        <ul class="ts-items">
            <?php foreach ($items as $x): $pr = $prs[$x['name']] ?? null; ?>
            <li class="ts-item">
                <span class="trl-thumb" style="--g:<?= jcE($x['color']) ?>"><?php if ($x['thumb']): ?><img src="<?= jcE($x['thumb']) ?>" alt="" loading="lazy" onerror="this.remove()"><?php else: ?><i class="fa-solid fa-dumbbell" aria-hidden="true"></i><?php endif; ?></span>
                <div style="min-width:0">
                    <div class="ts-item-name"><?= jcE($x['name']) ?> <?php if ($pr): ?><span class="ts-pr"><i class="fa-solid fa-trophy" aria-hidden="true"></i>Record</span><?php endif; ?></div>
                    <div class="ts-item-sub"><?= jcE($x['group']) ?><?= $x['feel'] ? ' · felt ' . jcE(['easy' => 'easy', 'moderate' => 'good', 'hard' => 'hard', 'failed' => 'too hard'][$x['feel']] ?? $x['feel']) : '' ?><?= $x['note'] !== '' ? ' · “' . jcE($x['note']) . '”' : '' ?></div>
                </div>
                <div class="ts-item-val"><?= jcE($x['label']) ?></div>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php else: ?>
        <div class="tr-empty"><i class="fa-regular fa-clipboard"></i><b>No exercise details</b><p>This session was completed without exercises logged on the session day.</p></div>
        <?php endif; ?>
        <?php if ($notes !== ''): ?>
        <div class="tr-card-body" style="border-top:1px solid var(--jc-border)"><p class="tr-section-label">Notes</p><p style="margin:0;font-size:13px;white-space:pre-wrap;overflow-wrap:anywhere"><?= jcE($notes) ?></p></div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="tr-card">
        <div class="tr-card-head"><h3 class="tr-card-title"><i class="fa-solid fa-forward" aria-hidden="true"></i>What's next</h3></div>
        <div class="tr-card-body">
            <div class="ts-next">
                <?php if ($next): $na = trNextAction($next); ?>
                <button type="button" class="ts-next-btn" <?= trActionAttr($na, (int)$next['session_id']) ?>><i class="fa-solid <?= jcE($na['icon']) ?>" aria-hidden="true"></i><div><b><?= jcE($na['label']) ?></b><span>Next session · <?= jcE(trDayLabel($next['session_date'], $today)) ?>, <?= jcE(date('g:i A', strtotime($next['start_time']))) ?></span></div></button>
                <?php else: ?>
                <button type="button" class="ts-next-btn" onclick="TR.book({member_id: <?= (int)$s['member_id'] ?>})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i><div><b>Book the next session</b><span>Nothing booked with <?= jcE(trFirst($s)) ?> yet</span></div></button>
                <?php endif; ?>
                <?php if ($next): ?>
                <button type="button" class="ts-next-btn" onclick="TR.book({member_id: <?= (int)$s['member_id'] ?>})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i><div><b>Book another session</b><span>Pick a free time</span></div></button>
                <?php endif; ?>
                <button type="button" class="ts-next-btn" onclick="TR.go('messages.php?member_id=<?= (int)$s['member_id'] ?>', 'Messages')"><i class="fa-solid fa-comment" aria-hidden="true"></i><div><b>Message <?= jcE(trFirst($s)) ?></b><span>Send a quick follow-up</span></div></button>
                <button type="button" class="ts-next-btn" onclick="TR.go('member_progress.php?id=<?= (int)$s['member_id'] ?>', 'Member Progress')"><i class="fa-solid fa-chart-line" aria-hidden="true"></i><div><b>See progress</b><span>History, records and weight</span></div></button>
                <button type="button" class="ts-next-btn" onclick="TR.go('schedule_calendar.php', 'Sessions')"><i class="fa-solid fa-calendar-days" aria-hidden="true"></i><div><b>Back to Sessions</b><span>Today and what's coming up</span></div></button>
            </div>
        </div>
    </section>

<?php else: // ── The logbook (today, or a past session still open) ──
    $level = trLevel($s['fitness_level'] ?? '');
    $has_plan = trHasPlan($s);
    $items = [];
    if ($has_plan) {
        $plan_rows = trPlanItems($db, (int)$s['plan_day_id']);
        $hints = trHints($db, (int)$s['member_id'], $plan_rows, (string)$s['session_date'], $level);
        foreach ($plan_rows as $r) {
            $it = trItem($r, $level);
            $it['hint'] = $hints[(int)$r['exercise_id']] ?? null;
            $items[] = $it;
        }
    }
    $last = $has_plan ? null : trLastWorkout($db, (int)$s['member_id'], (int)$s['session_id']);
    $plan_days = $has_plan ? [] : trMemberPlanDays($db, (int)$s['member_id']);
    $linked = null;
    if (!$has_plan && !empty($s['plan_day_id']) && ($s['plan_source'] ?? '') === 'system') {
        foreach ($plan_days as $pd) if ($pd['day_id'] === (int)$s['plan_day_id']) $linked = $pd;
    }
    $wlog = $db->query("SELECT body_weight, log_date FROM member_weight_logs WHERE member_id = :mid AND log_date <= :d ORDER BY log_date DESC LIMIT 1")
               ->bind(':mid', (int)$s['member_id'])->bind(':d', $s['session_date'])->single();
    $mrow = $db->query("SELECT weight, membership_status FROM members WHERE member_id = :mid")->bind(':mid', (int)$s['member_id'])->single();
    $kinds = [];
    foreach (trTemplateKinds() as $k => [$label, $icon]) $kinds[] = ['key' => $k, 'label' => $label, 'icon' => $icon];
    $data = [
        'trainer_id' => $trainer_id,
        'today'      => $today,
        'session'    => ['id' => (int)$s['session_id'], 'date' => (string)$s['session_date'], 'has_plan' => $has_plan,
                         'plan' => $has_plan ? trDec($s['plan_focus'] ?: $s['plan_name']) : ''],
        'member'     => ['id' => (int)$s['member_id'], 'first' => trFirst($s), 'name' => trName($s)],
        'items'      => $items,
        'start'      => ['last' => $last ? ['label' => $last['label']] : null, 'days' => $plan_days, 'kinds' => $kinds,
                         'linked' => $linked],
        'weight'     => ['last' => $wlog ? (float)$wlog['body_weight'] : null,
                         'last_date' => $wlog ? date('M j', strtotime($wlog['log_date'])) : null,
                         'profile' => !empty($mrow['weight']) ? (float)$mrow['weight'] : null],
        'expired'    => ($mrow['membership_status'] ?? '') === 'Expired',
    ];
    $health = trDec($s['health_conditions'] ?? '');
    if (in_array(strtolower($health), ['none', 'n/a', 'na', 'no'], true)) $health = '';
?>
    <div hidden data-tl-data data-json="<?= jcE(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"></div>

    <?php if ($data['expired']): ?>
    <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-lock" aria-hidden="true"></i><div><b><?= jcE(trFirst($s)) ?>'s membership has ended.</b> Sessions can't be recorded until it is renewed — you can still mark this one as a no-show.</div></div>
    <?php endif; ?>
    <?php if ($state === 'overdue'): ?>
    <div class="jc-alert jc-alert--warning"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i><div>This session was on <b><?= jcE(date('l, M j', strtotime($s['session_date']))) ?></b> and hasn't been recorded yet. Everything you log is dated to that day.</div></div>
    <?php endif; ?>

    <section class="tr-card">
        <div class="tl-hero">
            <?= trAvatar($s, 56) ?>
            <div class="tl-hero-main">
                <h3 class="tl-hero-name"><?= jcE(trName($s)) ?></h3>
                <div class="tl-hero-meta">
                    <span><i class="fa-regular fa-calendar" aria-hidden="true"></i><?= jcE(trDayLabel($s['session_date'], $today)) ?></span>
                    <span><i class="fa-regular fa-clock" aria-hidden="true"></i><?= jcE(trTimeRange($s['start_time'], $s['end_time'])) ?></span>
                    <span><i class="fa-solid fa-dumbbell" aria-hidden="true"></i><?= $has_plan ? jcE(trPlanLabel($s)) : 'No plan — build it as you go' ?></span>
                    <span><i class="fa-solid fa-bullseye" aria-hidden="true"></i><?= jcE(trim(trGoalLabel($s['fitness_goal']) . ' · ' . ucfirst($level), ' ·')) ?></span>
                </div>
                <?php if ($health !== ''): ?>
                <div class="tl-hero-meta" style="margin-top:6px"><span class="tr-health"><i class="fa-solid fa-heart-pulse" aria-hidden="true"></i>Health note: <?= jcE($health) ?></span></div>
                <?php endif; ?>
            </div>
            <div class="tl-ring" data-tl-ring style="--p:0" title="Exercises logged"><span data-tl-ring-text>0/<?= count($items) ?></span></div>
        </div>
        <div class="tl-checkin">
            <div>
                <span class="tr-label">Did <?= jcE(trFirst($s)) ?> show up?</span>
                <div class="tl-seg" role="group" aria-label="Attendance" data-tl-att>
                    <button type="button" data-att="present" aria-pressed="true"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Present</button>
                    <button type="button" data-att="partial" aria-pressed="false"><i class="fa-solid fa-circle-half-stroke" aria-hidden="true"></i>Partly</button>
                    <button type="button" data-att="no_show" aria-pressed="false"><i class="fa-solid fa-user-slash" aria-hidden="true"></i>No-show</button>
                </div>
            </div>
            <div data-tl-weigh-wrap>
                <label class="tr-label" for="tlWeight">Weigh-in <span class="tr-muted" style="font-weight:400">(optional)</span></label>
                <div class="tl-weigh">
                    <span class="tl-unit"><input type="number" id="tlWeight" inputmode="decimal" step="0.1" min="20" max="300" placeholder="<?= $data['weight']['last'] ? jcE(trNum($data['weight']['last'])) : 'kg' ?>" data-tl-weight><em>kg</em></span>
                    <span class="tl-weigh-last" data-tl-weigh-last>
                        <?php if ($data['weight']['last']): ?>Last: <b><?= jcE(trNum($data['weight']['last'])) ?> kg</b> · <?= jcE($data['weight']['last_date']) ?>
                        <?php elseif ($data['weight']['profile']): ?>Profile: <b><?= jcE(trNum($data['weight']['profile'])) ?> kg</b>
                        <?php else: ?>No weigh-in yet<?php endif; ?>
                    </span>
                </div>
            </div>
        </div>
    </section>

    <div data-tl-noshow hidden>
        <div class="tl-noshow">
            <i class="fa-solid fa-user-slash" aria-hidden="true"></i>
            <p><b><?= jcE(trFirst($s)) ?> didn't come.</b> The session is closed as a no-show — it won't count as a workout, and nothing is logged.</p>
            <button type="button" class="jc-btn jc-btn--primary" data-tl-noshow-save><i class="fa-solid fa-user-slash" aria-hidden="true"></i>Mark as no-show</button>
        </div>
    </div>

    <div data-tl-work>
        <section class="tr-card" data-tl-start hidden>
            <div class="tr-card-head">
                <h3 class="tr-card-title"><i class="fa-solid fa-route" aria-hidden="true"></i>No workout was planned — where do you want to start?</h3>
                <span class="tr-card-count">You can add or skip anything as you go</span>
            </div>
            <div class="tr-card-body"><div class="tr-start" data-tl-start-cards></div></div>
        </section>

        <div class="tl-list" data-tl-list></div>

        <div style="margin-top:12px" data-tl-add-wrap hidden>
            <button type="button" class="tl-add" data-tl-add><i class="fa-solid fa-plus" aria-hidden="true"></i>Add exercise <small>— anything you did that isn't listed</small></button>
        </div>

        <section class="tr-card" style="margin-top:4px" data-tl-wrapup hidden>
            <div class="tr-card-head"><h3 class="tr-card-title"><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i>Wrap-up</h3></div>
            <div class="tr-card-body">
                <div class="tl-wrap">
                    <div>
                        <label class="tr-label" for="tlNote">Note for <?= jcE(trFirst($s)) ?> <span class="tr-muted" style="font-weight:400">(optional — they get it as a notification)</span></label>
                        <textarea id="tlNote" class="jc-input" maxlength="1000" placeholder="Great work today! Next time we'll go up on the squat…" data-tl-note></textarea>
                    </div>
                    <div class="tl-stats" data-tl-stats></div>
                </div>
            </div>
        </section>
    </div>

    <div class="tr-footbar" data-tl-foot>
        <div class="tr-footbar-info">
            <div data-tl-foot-text>Tick (✓) each set as it's done.</div>
            <div class="jc-progress"><span data-tl-foot-bar style="width:0%"></span></div>
        </div>
        <div class="tr-footbar-acts">
            <button type="button" class="jc-btn jc-btn--secondary" data-tl-add2><i class="fa-solid fa-plus" aria-hidden="true"></i>Add exercise</button>
            <button type="button" class="jc-btn jc-btn--primary" data-tl-finish <?= $data['expired'] ? 'disabled' : '' ?>><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i>Finish session</button>
        </div>
    </div>

<script>
(function () {
    var root = document.getElementById('tlRoot');
    var dataEl = root && root.querySelector('[data-tl-data]');
    if (!dataEl || !window.TR) return;
    var D = JSON.parse(dataEl.getAttribute('data-json'));
    var S = D.session, M = D.member, esc = TR.esc;
    var KEY = 'jct-rs:' + D.trainer_id + ':' + S.id;
    var st = { att: 'present', weight: '', note: '', items: [], started: S.has_plan, name: S.plan || '', focus: S.plan || '' };
    var seq = 0, saveTimer = null;
    var $ = function (sel) { return root.querySelector(sel); };
    var listEl = $('[data-tl-list]');
    document.body.classList.add('tr-has-foot');

    function newKey() { return 'k' + (++seq); }
    function buildSets(it) {
        var n = Math.max(1, Math.min(10, +it.plan.sets || 3)), low = TR.low(it.plan.target);
        var last = (it.hint && it.hint.last_sets) || [];
        var planW = parseFloat(String(it.plan.weight || '').replace(/[^0-9.]/g, '')) || 0;
        var out = [];
        for (var i = 0; i < n; i++) {
            var l = last[i] || last[last.length - 1] || {};
            if (it.mode === 'time') out.push({ t: low || l.t || '', done: false });
            else if (it.mode === 'load') out.push({ r: low || l.r || '', w: l.w || planW || '', done: false });
            else out.push({ r: low || l.r || '', done: false });
        }
        return out;
    }
    function fromServer(x, hint, added) {
        var it = { k: newKey(), weid: x.weid || 0, eid: x.eid, name: x.name, group: x.group, color: x.color, equip: x.equip, mode: x.mode,
                   thumb: x.thumb, media: x.media, how: x.how || '', hint: hint || x.hint || null, feel: null, note: '', showNote: false, added: !!added,
                   plan: { sets: x.sets, target: x.target, rest: x.rest, weight: x.weight || '' } };
        it.sets = buildSets(it);
        return it;
    }

    // ── draft (this device) ──
    function save() {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(function () {
            try { localStorage.setItem(KEY, JSON.stringify({ v: 2, at: Date.now(), att: st.att, weight: st.weight, note: st.note, started: st.started, name: st.name, focus: st.focus, items: st.items })); } catch (e) {}
        }, 250);
    }
    function clearDraft() { try { localStorage.removeItem(KEY); } catch (e) {} }
    function restore() {
        var d = null;
        try { d = JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) { d = null; }
        if (!d || d.v !== 2 || !Array.isArray(d.items)) return false;
        st.att = d.att || 'present'; st.weight = d.weight || ''; st.note = d.note || '';
        st.started = !!d.started || S.has_plan; st.name = d.name || st.name; st.focus = d.focus || st.focus;
        st.items = d.items.map(function (it) { it.k = newKey(); return it; });
        return true;
    }

    // ── rendering ──
    function setRow(it, s, j) {
        var nokg = it.mode !== 'load';
        var unit = it.mode === 'time' ? 'seconds' : 'reps';
        return '<div class="tl-set' + (nokg ? ' tl-set--nokg' : '') + (s.done ? ' is-done' : '') + '" data-j="' + j + '">' +
               '<span class="tl-set-n">' + (j + 1) + '</span>' +
               '<span class="tl-set-target">' + esc(it.plan.target || '—') + (it.mode === 'time' ? 's' : '') + '</span>' +
               (nokg ? '' : '<input type="number" inputmode="decimal" step="0.5" min="0" max="999" data-f="w" value="' + esc(s.w) + '" placeholder="kg" aria-label="Set ' + (j + 1) + ' kilograms">') +
               '<input type="number" inputmode="numeric" step="1" min="0" max="' + (it.mode === 'time' ? 3600 : 500) + '" data-f="' + (it.mode === 'time' ? 't' : 'r') + '" value="' + esc(it.mode === 'time' ? s.t : s.r) + '" placeholder="' + unit + '" aria-label="Set ' + (j + 1) + ' ' + unit + '">' +
               '<button type="button" class="tl-tick" data-act="tick" aria-pressed="' + (s.done ? 'true' : 'false') + '" aria-label="Set ' + (j + 1) + ' done"><i class="fa-solid fa-check" aria-hidden="true"></i></button>' +
               '</div>';
    }
    function card(it, i) {
        var done = it.sets.filter(function (s) { return s.done; }).length, total = it.sets.length;
        var cls = 'tl-ex' + (done && done === total ? ' is-done' : (done ? ' is-part' : ''));
        var sub = ['<span><span class="tr-dot" style="display:inline-block;background:' + esc(it.color) + '"></span> ' + esc(it.group) + '</span>'];
        if (it.equip) sub.push('<span>' + esc(it.equip) + '</span>');
        sub.push('<span>' + esc(TR.MODE[it.mode] || it.mode) + '</span>');
        if (it.hint && it.hint.last) sub.push('<span>Last: <b>' + esc(it.hint.last) + '</b>' + (it.hint.last_date ? ' · ' + esc(fmtDate(it.hint.last_date)) : '') + '</span>');
        if (it.hint && it.hint.hint && it.hint.hint.tip) sub.push('<span class="tl-tip' + (/stay|match/i.test(it.hint.hint.tip) ? ' tl-tip--hold' : '') + '"><i class="fa-solid fa-lightbulb" aria-hidden="true"></i>' + esc(it.hint.hint.tip) + '</span>');
        var badge = done ? '<span class="jc-badge jc-badge--' + (done === total ? 'success' : 'warning') + '">' + done + '/' + total + ' sets</span>'
                         : '<span class="jc-badge jc-badge--neutral">' + total + ' set' + (total === 1 ? '' : 's') + '</span>';
        var head = '<div class="tl-set tl-set--head' + (it.mode !== 'load' ? ' tl-set--nokg' : '') + '"><span>Set</span><span>Target</span>' + (it.mode === 'load' ? '<span>kg</span>' : '') +
                   '<span>' + (it.mode === 'time' ? 'Seconds' : 'Reps') + '</span><span class="jc-sr-only">Done</span></div>';
        var feel = '<div class="tl-feel" role="group" aria-label="How it felt"><span>Felt</span>' +
                   [['easy', 'Easy'], ['moderate', 'Good'], ['hard', 'Hard']].map(function (f) {
                       return '<button type="button" data-feel="' + f[0] + '" aria-pressed="' + (it.feel === f[0] ? 'true' : 'false') + '">' + f[1] + '</button>';
                   }).join('') + '</div>';
        return '<article class="' + cls + '" data-k="' + it.k + '">' +
               '<div class="tl-ex-head">' +
                 '<button type="button" class="tl-ex-thumb" style="--g:' + esc(it.color) + '" data-act="media" aria-label="Show ' + esc(it.name) + '">' +
                 (it.thumb ? '<img src="' + esc(it.thumb) + '" alt="" loading="lazy" onerror="this.remove()">' : '<i class="fa-solid fa-dumbbell" aria-hidden="true"></i>') + '</button>' +
                 '<div style="min-width:0"><h3 class="tl-ex-name">' + (i + 1) + '. ' + esc(it.name) + '</h3><div class="tl-ex-sub">' + sub.join('') + '</div></div>' +
                 '<div class="tl-ex-state">' + (it.added ? '<span class="jc-badge jc-badge--nodot tl-added"><i class="fa-solid fa-plus" aria-hidden="true"></i>Added</span>' : '') + badge +
                 (it.added || !S.has_plan ? '<button type="button" class="jc-btn jc-btn--icon" data-act="remove" aria-label="Remove ' + esc(it.name) + '" data-jc-tip="Remove"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>' : '') + '</div>' +
               '</div>' +
               '<div class="tl-sets">' + head + it.sets.map(function (s, j) { return setRow(it, s, j); }).join('') + '</div>' +
               '<div class="tl-ex-foot">' +
                 '<button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" data-act="all"><i class="fa-solid fa-check-double" aria-hidden="true"></i>' + (done === total ? 'Untick all' : 'All done as planned') + '</button>' +
                 '<button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" data-act="note" aria-expanded="' + (it.showNote || it.note ? 'true' : 'false') + '"><i class="fa-regular fa-pen-to-square" aria-hidden="true"></i>' + (it.note ? 'Edit note' : 'Note') + '</button>' +
                 feel +
               '</div>' +
               ((it.showNote || it.note) ? '<div class="tl-note"><textarea data-f="note" maxlength="500" placeholder="Form cues, pain, what to change next time…" aria-label="Note for ' + esc(it.name) + '">' + esc(it.note) + '</textarea></div>' : '') +
               '</article>';
    }
    function fmtDate(d) { var t = new Date(d + 'T00:00:00'); return isNaN(t) ? d : t.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }); }

    function renderList() {
        listEl.innerHTML = st.items.map(card).join('');
        if (window.jcInit) window.jcInit(listEl);
        progress();
    }
    function renderCard(k, focusSel) {
        var i = st.items.findIndex(function (x) { return x.k === k; });
        var el = listEl.querySelector('[data-k="' + k + '"]');
        if (i < 0 || !el) return renderList();
        var tmp = document.createElement('div');
        tmp.innerHTML = card(st.items[i], i);
        el.replaceWith(tmp.firstChild);
        if (focusSel) { var f = listEl.querySelector('[data-k="' + k + '"] ' + focusSel); if (f) f.focus({ preventScroll: true }); }
        progress();
    }
    function startCards() {
        var c = $('[data-tl-start-cards]'), h = '';
        h += '<button type="button" class="tr-start-card" data-start="last"' + (D.start.last ? '' : ' disabled') + '><span class="tr-start-icon"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i></span>' +
             '<span class="tr-start-title">Repeat last workout</span><span class="tr-start-sub">' + (D.start.last ? esc(D.start.last.label) : 'No earlier workout yet') + '</span></button>';
        if (D.start.days.length) {
            h += '<div class="tr-start-card" style="cursor:default"><span class="tr-start-icon"><i class="fa-solid fa-list-ol" aria-hidden="true"></i></span><span class="tr-start-title">' + esc(M.first) + '’s own plan</span>' +
                 '<div class="tr-start-pick">' + D.start.days.map(function (d) {
                     var linked = D.start.linked && D.start.linked.day_id === d.day_id;
                     return '<button type="button" class="jc-chip' + (linked ? ' is-active' : '') + '" data-start="plan_day" data-day="' + d.day_id + '">' + (linked ? '<i class="fa-solid fa-link" aria-hidden="true"></i>' : '') + esc(d.label) + '</button>';
                 }).join('') + '</div></div>';
        }
        h += '<div class="tr-start-card" style="cursor:default"><span class="tr-start-icon"><i class="fa-solid fa-table-cells-large" aria-hidden="true"></i></span><span class="tr-start-title">Template</span>' +
             '<div class="tr-start-pick">' + D.start.kinds.map(function (k) { return '<button type="button" class="jc-chip" data-start="template" data-kind="' + esc(k.key) + '">' + esc(k.label) + '</button>'; }).join('') + '</div></div>';
        h += '<button type="button" class="tr-start-card" data-start="blank"><span class="tr-start-icon"><i class="fa-solid fa-plus" aria-hidden="true"></i></span><span class="tr-start-title">Start empty</span><span class="tr-start-sub">Add each exercise as you go</span></button>';
        c.innerHTML = h;
    }
    function layout() {
        var noShow = st.att === 'no_show';
        root.querySelectorAll('[data-tl-att] [data-att]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-att') === st.att ? 'true' : 'false'); });
        $('[data-tl-noshow]').hidden = !noShow;
        $('[data-tl-work]').hidden = noShow;
        $('[data-tl-weigh-wrap]').style.visibility = noShow ? 'hidden' : '';
        $('[data-tl-foot]').hidden = noShow;
        document.body.classList.toggle('tr-has-foot', !noShow);
        var needStart = !st.started && !st.items.length;
        $('[data-tl-start]').hidden = !needStart;
        $('[data-tl-add-wrap]').hidden = needStart;
        $('[data-tl-wrapup]').hidden = needStart;
        $('[data-tl-add2]').hidden = needStart;
        if (needStart) startCards();
    }
    function progress() {
        var total = st.items.length, logged = 0, sets = 0, vol = 0, skipped = 0;
        st.items.forEach(function (it) {
            var d = it.sets.filter(function (s) { return s.done; });
            if (d.length) logged++; else skipped++;
            sets += d.length;
            if (it.mode === 'load') d.forEach(function (s) { vol += (+s.r || 0) * (+s.w || 0); });
        });
        var pct = total ? Math.round(logged / total * 100) : 0;
        var ring = $('[data-tl-ring]'); ring.style.setProperty('--p', pct);
        $('[data-tl-ring-text]').textContent = logged + '/' + total;
        $('[data-tl-foot-bar]').style.width = pct + '%';
        $('[data-tl-foot-text]').innerHTML = total
            ? '<b>' + logged + '</b> of <b>' + total + '</b> exercises logged · <b>' + sets + '</b> set' + (sets === 1 ? '' : 's') + (vol ? ' · <b>' + Math.round(vol).toLocaleString() + '</b> kg lifted' : '')
            : 'Add the first exercise to start logging.';
        var stats = $('[data-tl-stats]');
        if (stats) stats.innerHTML =
            '<div class="tl-stat"><b>' + logged + '/' + total + '</b><span>Exercises logged</span></div>' +
            '<div class="tl-stat"><b>' + sets + '</b><span>Sets done</span></div>' +
            '<div class="tl-stat"><b>' + (vol ? Math.round(vol).toLocaleString() + ' kg' : '—') + '</b><span>Volume</span></div>' +
            '<div class="tl-stat"><b>' + (skipped || '—') + '</b><span>Skipped</span></div>';
    }
    function weighHint() {
        var el = $('[data-tl-weigh-last]'), last = D.weight.last, v = parseFloat(st.weight);
        if (!el) return;
        var base = last ? 'Last: <b>' + TR.fmtKg(last) + ' kg</b> · ' + esc(D.weight.last_date) : (D.weight.profile ? 'Profile: <b>' + TR.fmtKg(D.weight.profile) + ' kg</b>' : 'No weigh-in yet');
        var ref = last || D.weight.profile;
        if (v && ref) {
            var dlt = Math.round((v - ref) * 10) / 10;
            base += dlt ? ' · <span class="tl-delta ' + (dlt < 0 ? 'is-down' : 'is-up') + '">' + (dlt > 0 ? '+' : '') + dlt + ' kg</span>' : ' · <span class="tl-delta">no change</span>';
        }
        el.innerHTML = base;
    }

    // ── start from ──
    function startFrom(btn, from, extra) {
        if (from === 'blank') {
            st.started = true; st.name = st.name || 'Session workout'; st.focus = st.focus || '';
            layout(); renderList(); save(); openLibrary(); return;
        }
        var url = 'training_api.php?action=start&session_id=' + S.id + '&from=' + from + (extra || '');
        if (window.jcBtnLoading) window.jcBtnLoading(btn, true);
        TR.get(url).then(function (d) {
            if (!d.success) throw new Error(d.message || 'Could not load that workout.');
            st.items = (d.items || []).map(function (x) { return fromServer(x, (d.hints || {})[x.eid], false); });
            st.started = true; st.name = d.name || st.name; st.focus = d.focus || st.focus;
            layout(); renderList(); save();
            TR.toast(st.items.length + ' exercises ready — tick each set as it\'s done.');
        }).catch(function (e) { if (window.jcBtnLoading) window.jcBtnLoading(btn, false); TR.toast(e.message, 'error'); });
    }

    // ── add exercise ──
    function openLibrary() {
        TR.librarySheet({
            memberId: M.id, memberFirst: M.first, title: 'Add an exercise',
            isAdded: function (eid) { return st.items.some(function (x) { return x.eid === eid; }); },
            onAdd: function (x) {
                return TR.get('training_api.php?action=items&member_id=' + M.id + '&eids=' + x.eid + '&before=' + S.date).then(function (d) {
                    if (!d.success || !d.items || !d.items.length) throw new Error(d.message || 'Could not add that exercise.');
                    // "Added" marks what wasn't on the plan; without a plan everything is the session's workout
                    var it = fromServer(d.items[0], (d.hints || {})[x.eid], S.has_plan);
                    st.items.push(it); st.started = true;
                    layout(); renderList(); save();
                    TR.toast(it.name + ' added.');
                    return true;
                });
            }
        });
    }

    // ── events ──
    root.addEventListener('click', function (e) {
        var b;
        if ((b = e.target.closest('[data-tl-att] [data-att]'))) {
            st.att = b.getAttribute('data-att'); layout(); save(); return;
        }
        if ((b = e.target.closest('[data-start]')) && !b.disabled) {
            var from = b.getAttribute('data-start');
            startFrom(b, from, from === 'plan_day' ? '&day_id=' + b.getAttribute('data-day') : (from === 'template' ? '&kind=' + b.getAttribute('data-kind') + '&seed=' + Math.floor(Math.random() * 1e6) : ''));
            return;
        }
        if (e.target.closest('[data-tl-add], [data-tl-add2]')) { openLibrary(); return; }
        if ((b = e.target.closest('[data-tl-finish]'))) { finish(b); return; }
        if ((b = e.target.closest('[data-tl-noshow-save]'))) { noShow(b); return; }
        var cardEl = e.target.closest('[data-k]'); if (!cardEl) return;
        var k = cardEl.getAttribute('data-k');
        var it = st.items.filter(function (x) { return x.k === k; })[0]; if (!it) return;
        if ((b = e.target.closest('[data-act="tick"]'))) {
            var j = +b.closest('[data-j]').getAttribute('data-j'), s = it.sets[j];
            s.done = !s.done;
            if (s.done) {   // a ticked set with nothing typed takes the target
                var low = TR.low(it.plan.target);
                if (it.mode === 'time') { if (!(+s.t)) s.t = low || ''; }
                else if (!(+s.r)) s.r = low || '';
            }
            renderCard(k, '[data-j="' + j + '"] [data-act="tick"]'); save(); return;
        }
        if ((b = e.target.closest('[data-act="all"]'))) {
            var allDone = it.sets.every(function (s) { return s.done; });
            it.sets.forEach(function (s) {
                s.done = !allDone;
                if (s.done) { var low = TR.low(it.plan.target); if (it.mode === 'time') { if (!(+s.t)) s.t = low || ''; } else if (!(+s.r)) s.r = low || ''; }
            });
            renderCard(k, '[data-act="all"]'); save(); return;
        }
        if ((b = e.target.closest('[data-feel]'))) {
            var f = b.getAttribute('data-feel'); it.feel = it.feel === f ? null : f;
            renderCard(k, '[data-feel="' + f + '"]'); save(); return;
        }
        if (e.target.closest('[data-act="note"]')) {
            it.showNote = !(it.showNote || it.note) || !!it.note; renderCard(k, 'textarea[data-f="note"]'); return;
        }
        if (e.target.closest('[data-act="remove"]')) {
            var ticked = it.sets.some(function (s) { return s.done; });
            var go = function () { st.items = st.items.filter(function (x) { return x.k !== k; }); renderList(); layout(); save(); };
            if (!ticked) { go(); return; }
            TR.confirm({ title: 'Remove ' + it.name + '?', text: 'The sets you ticked for it won\'t be saved.', confirmText: 'Remove', variant: 'danger' }).then(function (ok) { if (ok) go(); });
            return;
        }
        if (e.target.closest('[data-act="media"]')) {
            TR.modal({ title: it.name, size: 'lg', body: (it.media ? '<img class="tl-media" src="' + esc(it.media) + '" alt="' + esc(it.name) + '">' : '') +
                       (it.how ? '<p class="tr-section-label" style="margin-top:14px">How to</p><p style="margin:0;font-size:13.5px;line-height:1.6;white-space:pre-wrap">' + esc(it.how) + '</p>' : (it.media ? '' : '<p class="tr-muted" style="margin:0">No picture or instructions for this exercise yet.</p>')) });
        }
    });
    root.addEventListener('input', function (e) {
        var t = e.target;
        if (t.matches('[data-tl-weight]')) { st.weight = t.value; weighHint(); save(); return; }
        if (t.matches('[data-tl-note]')) { st.note = t.value; save(); return; }
        var cardEl = t.closest('[data-k]'); if (!cardEl || !t.getAttribute('data-f')) return;
        var it = st.items.filter(function (x) { return x.k === cardEl.getAttribute('data-k'); })[0]; if (!it) return;
        var f = t.getAttribute('data-f');
        if (f === 'note') { it.note = t.value; save(); return; }
        var j = +t.closest('[data-j]').getAttribute('data-j');
        it.sets[j][f] = t.value;
        save(); progress();
    });

    // ── finish ──
    function payload() {
        return {
            session_id: S.id, attendance: st.att, body_weight: st.weight ? +st.weight : null, member_note: st.note, name: st.name, focus: st.focus,
            items: st.items.map(function (it) {
                return { weid: it.weid, eid: it.eid, added: it.added, feel: it.feel, note: it.note, mode: it.mode, plan: it.plan,
                         sets: it.sets.map(function (s) { return { r: +s.r || 0, w: +s.w || 0, t: +s.t || 0, done: !!s.done }; }) };
            })
        };
    }
    function send(btn) {
        if (window.jcBtnLoading) window.jcBtnLoading(btn, true);
        return TR.post('record_session.php', { payload: payload() }).then(function (d) {
            if (!d.success) throw new Error(d.message || 'Could not save the session.');
            clearDraft(); TR.libraryReset();
            TR.toast(d.message + (d.records ? ' 🏆 ' + d.records + ' new record' + (d.records === 1 ? '' : 's') + '!' : ''));
            TR.go('record_session.php?session_id=' + S.id + '&done=1', 'Record Session');
        }).catch(function (e) { if (window.jcBtnLoading) window.jcBtnLoading(btn, false); TR.toast(e.message, 'error'); });
    }
    function finish(btn) {
        var logged = st.items.filter(function (it) { return it.sets.some(function (s) { return s.done; }); });
        if (!logged.length) { TR.toast('Tick (✓) at least one set first — or choose No-show at the top.', 'warning'); return; }
        var sets = 0; logged.forEach(function (it) { sets += it.sets.filter(function (s) { return s.done; }).length; });
        var skipped = st.items.length - logged.length;
        TR.confirm({ title: 'Finish this session?', variant: 'success', icon: 'fa-flag-checkered', confirmText: 'Finish session', cancelText: 'Keep logging',
                     text: logged.length + ' exercise' + (logged.length === 1 ? '' : 's') + ' and ' + sets + ' set' + (sets === 1 ? '' : 's') + ' go into ' + M.first + '’s history.' +
                           (skipped ? ' ' + skipped + ' exercise' + (skipped === 1 ? ' has' : 's have') + ' nothing ticked and count' + (skipped === 1 ? 's' : '') + ' as skipped.' : '') })
            .then(function (ok) { if (ok) send(btn); });
    }
    function noShow(btn) {
        TR.confirm({ title: 'Mark as no-show?', text: M.first + ' didn\'t come to this session. It closes without a workout.', confirmText: 'Mark no-show', variant: 'warning', icon: 'fa-user-slash' })
            .then(function (ok) { if (ok) send(btn); });
    }

    // ── start ──
    var restored = restore();
    if (!restored && S.has_plan) st.items = D.items.map(function (x) { return fromServer(x, x.hint, false); });
    var w = $('[data-tl-weight]'); if (w) w.value = st.weight;
    var n = $('[data-tl-note]'); if (n) n.value = st.note;
    layout(); renderList(); weighHint();
    if (restored) TR.toast('Picked up where you left off — your entries were kept on this device.', 'info');
})();
</script>
<?php endif; ?>
</div>
