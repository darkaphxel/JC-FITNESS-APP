<?php
// ============================================
// TRAINER - WORKOUT PLANNER (was "Create Routine")
// Plan the workout for a booked session:
//   ?session_id=  the session (the usual way in — every "Plan workout" / "Edit plan" button)
//   ?member_id=   a member: their next session without a plan is picked
//   (nothing)     sessions that still need a plan + every member
// Start from the last workout, a template, the member's own plan day or
// blank; add from the exercise library (photos, muscle filters); one save
// can cover other upcoming sessions too. Saved the way the member side
// reads it (trainer/training_helpers.php trSaveSessionWorkout).
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/SessionService.php';   // + session_alerts.php (jcSessionNotify)
require_once __DIR__ . '/training_helpers.php';

$auth->requireRole(['trainer']);

$db = Database::getInstance();
$user_id = (int)$_SESSION['user_id'];
$trainer = trTrainer($db, $user_id);
if (!$trainer) {
    echo '<div class="alert alert-danger">Trainer not found.</div>';
    exit();
}
$trainer_id = (int)$trainer['trainer_id'];
$today = date('Y-m-d');

// ═══════════════════════════════════════════════════════════
// POST — save the workout (payload JSON: session_id, also[], name, focus, note,
//        items [{eid, sets, target, rest, weight}])
// ═══════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $out = function (array $a) { echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit(); };
    if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'xmlhttprequest' || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $out(['success' => false, 'message' => 'Your session has expired. Please reload the page and try again.']);
    }
    $p = json_decode((string)($_POST['payload'] ?? ''), true);
    if (!is_array($p)) $out(['success' => false, 'message' => 'Nothing to save.']);

    $main = trSessionRow($db, $trainer_id, (int)($p['session_id'] ?? 0));
    if (!$main) $out(['success' => false, 'message' => 'Session not found or not yours.']);
    $member = trMember($db, $trainer_id, (int)$main['member_id']);
    if (!$member) $out(['success' => false, 'message' => 'This member is no longer assigned to you.']);
    if ($member['membership_status'] !== 'Active') {
        $out(['success' => false, 'message' => "This member's membership isn't active, so new workouts can't be planned until it is renewed."]);
    }

    // The sessions to save it for: the one on screen + "also use for" — this member's, still open, not past
    $ids = array_values(array_unique(array_merge([(int)$main['session_id']], array_map('intval', (array)($p['also'] ?? [])))));
    $targets = [];
    foreach (trSessions($db, $trainer_id, ['ids' => array_slice($ids, 0, 12)]) as $row) {
        if ((int)$row['member_id'] !== (int)$member['member_id']) continue;
        if (!in_array($row['status'], TR_OPEN_STATUSES, true) || $row['session_date'] < $today) continue;
        $targets[(int)$row['session_id']] = $row;
    }
    if (!isset($targets[(int)$main['session_id']])) {
        $out(['success' => false, 'message' => 'This session has already passed or closed — record it instead.']);
    }

    // The exercises, in order
    $raw = array_slice(is_array($p['items'] ?? null) ? $p['items'] : [], 0, 30);
    $rows = trExerciseRows($db, array_map(fn($x) => (int)($x['eid'] ?? 0), $raw));
    $items = [];
    foreach ($raw as $x) {
        $eid = (int)($x['eid'] ?? 0);
        if (!isset($rows[$eid])) continue;
        $items[] = ['eid' => $eid, 'mode' => wk_track_mode($rows[$eid]), 'sets' => max(1, min(10, (int)($x['sets'] ?? 3))),
                    'target' => (string)($x['target'] ?? ''), 'rest' => max(0, min(600, (int)($x['rest'] ?? 60))), 'weight' => (string)($x['weight'] ?? '')];
    }
    if (!$items) $out(['success' => false, 'message' => 'Add at least one exercise to the workout.']);
    $meta = ['name' => (string)($p['name'] ?? ''), 'focus' => (string)($p['focus'] ?? ''), 'note' => (string)($p['note'] ?? '')];

    try {
        $db->beginTransaction();
        foreach ($targets as $row) trSaveSessionWorkout($db, $trainer_id, $member, $row, $items, $meta);

        // One notice to the member for the whole save
        $dates = array_map(fn($r) => date('D, M j', strtotime($r['session_date'])), array_values($targets));
        $label = trClean($meta['focus'], 60) ?: trClean($meta['name'], 60);
        $msg = trName($trainer) . ' planned your workout' . ($label !== '' ? " ({$label})" : '') . ' for '
             . (count($dates) === 1 ? $dates[0] : count($dates) . ' sessions: ' . implode(', ', $dates)) . '. You can see it in My Schedule.';
        jcSessionNotify($db, (int)$member['user_id'], 'Workout planned', $msg, (int)$main['session_id']);
        if (function_exists('logActivity')) {
            logActivity('PLAN_WORKOUT', 'sessions', (int)$main['session_id'], null, ['sessions' => array_keys($targets), 'exercises' => count($items)]);
        }
        $db->commit();
        $out(['success' => true, 'saved' => count($targets),
              'message' => 'Workout saved for ' . (count($dates) === 1 ? $dates[0] : count($dates) . ' sessions') . '.']);
    } catch (Exception $e) {
        if ($db->getConnection()->inTransaction()) $db->rollback();
        error_log('Workout planner save: ' . $e->getMessage());
        $out(['success' => false, 'message' => 'The workout could not be saved. Please try again.']);
    }
}

// ═══════════════════════════════════════════════════════════
// GET
// ═══════════════════════════════════════════════════════════
$session_id = (int)($_GET['session_id'] ?? 0);
$member_id  = (int)($_GET['member_id'] ?? 0);
$sel = $session_id ? trSessionRow($db, $trainer_id, $session_id) : null;
if ($sel) $member_id = (int)$sel['member_id'];
$member = $member_id ? trMember($db, $trainer_id, $member_id) : null;
$upcoming = $member ? trSessions($db, $trainer_id, ['member_id' => $member_id, 'from' => $today, 'statuses' => TR_OPEN_STATUSES, 'limit' => 10]) : [];
if (!$sel && $member && $upcoming) {
    foreach ($upcoming as $u) if (!trHasPlan($u)) { $sel = $u; break; }
    if (!$sel) $sel = $upcoming[0];
}
$sel_state = $sel ? trSessionState($sel, $today) : '';
$saved_n = (int)($_GET['saved'] ?? 0);
?>
<div class="tr-page jc-staff" id="tpRoot">

<div class="tr-head">
    <div>
        <button type="button" class="tr-link" onclick="TR.go('schedule_calendar.php', 'Sessions')"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Sessions</button>
        <h2 class="tr-title" style="margin-top:4px"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i>Workout Planner</h2>
        <p class="tr-sub">Plan what each session will cover — the member sees it in My Schedule.</p>
    </div>
</div>

<?php if (!$member): // ══ Landing: what needs a plan + pick a member ══
    $need = array_values(array_filter(
        trSessions($db, $trainer_id, ['from' => $today, 'to' => date('Y-m-d', strtotime('+14 days')), 'statuses' => TR_OPEN_STATUSES]),
        fn($r) => !trHasPlan($r)));
    $members = $db->query("SELECT m.member_id, m.member_code, m.fitness_goal, m.fitness_level, u.first_name, u.last_name, u.profile_photo,
                                  (SELECT MIN(CONCAT(s.session_date, ' ', s.start_time)) FROM sessions s
                                    WHERE s.member_id = m.member_id AND s.trainer_id = :tid2 AND s.status IN ('Scheduled','Confirmed') AND s.session_date >= CURDATE()) AS next_at
                           FROM members m JOIN users u ON u.user_id = m.user_id
                           WHERE m.primary_trainer_id = :tid AND m.membership_status = 'Active'
                           ORDER BY u.first_name, u.last_name")
                  ->bind(':tid2', $trainer_id)->bind(':tid', $trainer_id)->resultSet();
?>
    <?php if ($session_id): ?>
    <div class="jc-alert jc-alert--warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div>That session wasn't found, or its member is no longer assigned to you.</div></div>
    <?php endif; ?>
    <section class="tr-card">
        <div class="tr-card-head"><h3 class="tr-card-title"><i class="fa-solid fa-list-check" aria-hidden="true"></i>Sessions that still need a plan</h3><span class="tr-card-count">next 14 days · <?= count($need) ?></span></div>
        <?php if ($need): ?>
        <div class="tr-rows"><?php foreach ($need as $r) echo trRowHtml($r, ['today' => $today, 'show_date' => true]); ?></div>
        <?php else: ?>
        <div class="tr-empty"><i class="fa-solid fa-circle-check" style="color:var(--jc-success)"></i><b>Every session in the next two weeks has a plan</b><p>Book more sessions, or open a member below to plan ahead.</p></div>
        <?php endif; ?>
    </section>

    <section class="tr-card" id="tpMembers">
        <div class="tr-card-head">
            <h3 class="tr-card-title"><i class="fa-solid fa-users" aria-hidden="true"></i>Plan for a member</h3>
            <label class="jc-search" style="width:260px"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" placeholder="Search members…" aria-label="Search members" data-tp-msearch autocomplete="off"></label>
        </div>
        <?php if ($members): ?>
        <div class="tr-rows" data-tp-mlist>
            <?php foreach ($members as $m): $nm = trName($m); ?>
            <div class="tr-row" data-name="<?= jcE(mb_strtolower($nm . ' ' . $m['member_code'])) ?>">
                <div class="tr-row-time"><?= $m['next_at'] ? jcE(date('M j', strtotime($m['next_at']))) . '<small>' . jcE(date('g:i A', strtotime($m['next_at']))) . '</small>' : '<small>Nothing booked</small>' ?></div>
                <div class="tr-row-who"><?= trAvatar($m, 40) ?><div class="tr-row-text"><span class="tr-row-name" style="cursor:default"><?= jcE($nm) ?></span>
                    <div class="tr-row-meta"><span><?= jcE($m['member_code']) ?></span><span><?= jcE(trim(trGoalLabel($m['fitness_goal']) . ' · ' . ucfirst(trLevel($m['fitness_level'])), ' ·')) ?></span></div></div></div>
                <div class="tr-row-acts">
                    <?php if ($m['next_at']): ?>
                    <button type="button" class="jc-btn jc-btn--sm jc-btn--secondary" onclick="TR.go('create_routine.php?member_id=<?= (int)$m['member_id'] ?>', 'Workout Planner')"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i>Plan</button>
                    <?php else: ?>
                    <button type="button" class="jc-btn jc-btn--sm jc-btn--secondary" onclick="TR.book({member_id: <?= (int)$m['member_id'] ?>})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Book first</button>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="tr-empty" data-tp-mnone hidden><i class="fa-solid fa-magnifying-glass"></i><b>No member matches</b></div>
        <?php else: ?>
        <div class="tr-empty"><i class="fa-solid fa-users"></i><b>No members assigned yet</b><p>Members show up here once they're assigned to you.</p></div>
        <?php endif; ?>
    </section>
    <script>
    (function () {
        var box = document.querySelector('#tpRoot [data-tp-msearch]'); if (!box) return;
        box.addEventListener('input', function () {
            var q = box.value.trim().toLowerCase(), shown = 0;
            document.querySelectorAll('#tpRoot [data-tp-mlist] .tr-row').forEach(function (r) {
                var on = !q || r.getAttribute('data-name').indexOf(q) > -1; r.hidden = !on; if (on) shown++;
            });
            var none = document.querySelector('#tpRoot [data-tp-mnone]'); if (none) none.hidden = shown > 0;
        });
    })();
    </script>

<?php else: // ══ A member (and their session) ══
    $level  = trLevel($member['fitness_level'] ?? '');
    $health = trDec($member['health_conditions'] ?? '');
    if (in_array(strtolower($health), ['none', 'n/a', 'na', 'no'], true)) $health = '';
    $first  = trFirst($member);
?>
    <section class="tr-card">
        <div class="tp-ctx">
            <?= trAvatar($member, 52) ?>
            <div class="tp-ctx-main">
                <h3 class="tp-ctx-name"><?= jcE(trName($member)) ?></h3>
                <div class="tp-ctx-tags">
                    <span class="jc-badge jc-badge--neutral jc-badge--nodot"><?= jcE($member['member_code']) ?></span>
                    <?php if ($member['fitness_goal']): ?><span class="jc-badge jc-badge--accent jc-badge--nodot"><i class="fa-solid fa-bullseye" aria-hidden="true"></i><?= jcE(trGoalLabel($member['fitness_goal'])) ?></span><?php endif; ?>
                    <span class="jc-badge jc-badge--info jc-badge--nodot"><i class="fa-solid fa-signal" aria-hidden="true"></i><?= jcE(ucfirst($level)) ?></span>
                    <?php if ($health !== ''): ?><span class="jc-badge jc-badge--warning jc-badge--nodot" title="<?= jcE($health) ?>"><i class="fa-solid fa-heart-pulse" aria-hidden="true"></i>Health: <?= jcE(mb_strimwidth($health, 0, 60, '…')) ?></span><?php endif; ?>
                    <?php if ($member['membership_status'] !== 'Active'): ?><span class="jc-badge jc-badge--danger">Membership <?= jcE(strtolower($member['membership_status'])) ?></span><?php endif; ?>
                </div>
            </div>
            <div class="tp-ctx-links">
                <button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" onclick="TR.go('member_progress.php?id=<?= (int)$member['member_id'] ?>', 'Member Progress')"><i class="fa-solid fa-chart-line" aria-hidden="true"></i>Progress</button>
                <button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" onclick="TR.go('messages.php?member_id=<?= (int)$member['member_id'] ?>', 'Messages')"><i class="fa-solid fa-comment" aria-hidden="true"></i>Message</button>
            </div>
        </div>
        <div class="tp-sessions" role="list" aria-label="Upcoming sessions">
            <?php foreach ($upcoming as $u): $on = $sel && (int)$u['session_id'] === (int)$sel['session_id']; $hp = trHasPlan($u); ?>
            <button type="button" role="listitem" class="tp-sess<?= $on ? ' is-active' : '' ?>" data-tp-go="<?= (int)$u['session_id'] ?>" <?= $on ? 'aria-current="true"' : '' ?>>
                <span class="tp-sess-day"><?= jcE(trDayLabel($u['session_date'], $today)) ?></span>
                <span class="tp-sess-time"><?= jcE(trTimeRange($u['start_time'], $u['end_time'])) ?></span>
                <span class="tp-sess-state <?= $hp ? 'is-ok' : 'is-need' ?>"><i class="fa-solid <?= $hp ? 'fa-circle-check' : 'fa-circle-exclamation' ?>" aria-hidden="true"></i><?= $hp ? 'Planned' : 'No plan yet' ?></span>
            </button>
            <?php endforeach; ?>
            <button type="button" class="tp-sess tp-sess--book" onclick="TR.book({member_id: <?= (int)$member['member_id'] ?>})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i><span class="tp-sess-time" style="color:inherit;font-weight:600">Book a session</span></button>
        </div>
    </section>

    <?php if ($saved_n && $sel && trHasPlan($sel)):
        $next_need = null;
        foreach ($upcoming as $u) if (!trHasPlan($u) && (int)$u['session_id'] !== (int)$sel['session_id']) { $next_need = $u; break; } ?>
    <div class="jc-alert jc-alert--success">
        <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
        <div style="flex:1">
            <b>Workout saved<?= $saved_n > 1 ? ' for ' . $saved_n . ' sessions' : '' ?>.</b> <?= jcE($first) ?> can see it in My Schedule.
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
                <?php if ($next_need): ?>
                <button type="button" class="jc-btn jc-btn--primary jc-btn--sm" onclick="TR.go('create_routine.php?session_id=<?= (int)$next_need['session_id'] ?>&src=<?= (int)$sel['session_id'] ?>', 'Workout Planner')"><i class="fa-solid fa-forward" aria-hidden="true"></i>Plan next: <?= jcE(trDayLabel($next_need['session_date'], $today)) ?></button>
                <?php endif; ?>
                <?php if ($sel_state === 'today'): ?>
                <button type="button" class="jc-btn jc-btn--<?= $next_need ? 'secondary' : 'primary' ?> jc-btn--sm" onclick="TR.go('record_session.php?session_id=<?= (int)$sel['session_id'] ?>', 'Record Session')"><i class="fa-solid fa-play" aria-hidden="true"></i>Start session</button>
                <?php endif; ?>
                <button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" onclick="TR.go('schedule_calendar.php', 'Sessions')"><i class="fa-solid fa-calendar-days" aria-hidden="true"></i>Back to Sessions</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$sel): ?>
    <section class="tr-card">
        <div class="tr-empty">
            <i class="fa-regular fa-calendar-plus"></i>
            <b>No upcoming sessions with <?= jcE($first) ?></b>
            <p>Book one first — then plan its workout here.</p>
            <button type="button" class="jc-btn jc-btn--primary" onclick="TR.book({member_id: <?= (int)$member['member_id'] ?>})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Book a session</button>
        </div>
    </section>
    <script>window.trAfterChange = function (kind) { if (kind === 'book') { TR.go('create_routine.php?member_id=<?= (int)$member['member_id'] ?>', 'Workout Planner'); return true; } return false; };</script>

    <?php elseif (!in_array($sel_state, ['needs_plan', 'planned', 'today'], true)): ?>
    <section class="tr-card">
        <div class="tr-empty">
            <i class="fa-regular fa-clock"></i>
            <b>This session is <?= $sel_state === 'overdue' ? 'in the past' : jcE(strtolower(trStateBadge($sel_state, $sel)[0])) ?></b>
            <p><?= $sel_state === 'overdue' ? 'Record what was done instead — you can add exercises while recording.' : 'Its workout can no longer be changed.' ?></p>
            <?= trActionButton($sel, trNextAction($sel, $sel_state), '') ?>
        </div>
    </section>

    <?php else: // ══ The builder ══
        $items = [];
        if (trHasPlan($sel)) {
            $plan_rows = trPlanItems($db, (int)$sel['plan_day_id']);
            $hints = trHints($db, (int)$member['member_id'], $plan_rows, $today, $level);
            foreach ($plan_rows as $r) { $it = trItem($r, $level); $it['hint'] = $hints[(int)$r['exercise_id']] ?? null; $items[] = $it; }
        }
        $plan_meta = ['name' => '', 'focus' => '', 'note' => ''];
        if (trHasPlan($sel)) {
            $pm = $db->query("SELECT wp.program_name, wp.notes, wd.focus_area FROM workout_days wd JOIN workout_programs wp ON wp.program_id = wd.program_id WHERE wd.day_id = :d")
                     ->bind(':d', (int)$sel['plan_day_id'])->single();
            if ($pm) $plan_meta = ['name' => trDec($pm['program_name']), 'focus' => trDec($pm['focus_area'] ?? ''), 'note' => trDec($pm['notes'] ?? '')];
        }
        $src = (int)($_GET['src'] ?? 0);
        $last = trLastWorkout($db, (int)$member['member_id'], (int)$sel['session_id']);
        $plan_days = trMemberPlanDays($db, (int)$member['member_id']);
        $kinds = [];
        foreach (trTemplateKinds() as $k => [$label, $icon]) $kinds[] = ['key' => $k, 'label' => $label, 'icon' => $icon];
        $also = [];
        foreach ($upcoming as $u) {
            if ((int)$u['session_id'] === (int)$sel['session_id']) continue;
            $also[] = ['id' => (int)$u['session_id'], 'label' => date('D j', strtotime($u['session_date'])) . ' · ' . date('g:i A', strtotime($u['start_time'])), 'planned' => trHasPlan($u)];
        }
        $goal = trProgramType($member['fitness_goal'] ?? '');
        $data = [
            'session' => ['id' => (int)$sel['session_id'], 'date' => (string)$sel['session_date'], 'state' => $sel_state, 'has_plan' => trHasPlan($sel),
                          'label' => trDayLabel($sel['session_date'], $today) . ', ' . date('M j', strtotime($sel['session_date'])) . ' · ' . trTimeRange($sel['start_time'], $sel['end_time'])],
            'member'  => ['id' => (int)$member['member_id'], 'first' => $first, 'active' => $member['membership_status'] === 'Active'],
            'items'   => $items,
            'meta'    => $plan_meta,
            'start'   => ['last' => $last ? ['label' => $last['label']] : null, 'days' => $plan_days, 'kinds' => $kinds, 'src' => $src],
            'also'    => $also,
            'scheme'  => getRepSchemeFromConfig($goal, $level) + ['rest' => getRestTimeFromConfig($goal)],
        ];
?>
    <div hidden data-tp-data data-json="<?= jcE(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"></div>
    <?php if ($member['membership_status'] !== 'Active'): ?>
    <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-lock" aria-hidden="true"></i><div><b><?= jcE($first) ?>'s membership isn't active.</b> New workouts can't be saved until it is renewed.</div></div>
    <?php endif; ?>

    <div class="tp-grid">
        <div class="tr-stack" style="display:flex;flex-direction:column;gap:16px;min-width:0">
            <section class="tr-card">
                <div class="tr-card-head">
                    <h3 class="tr-card-title"><i class="fa-regular fa-calendar" aria-hidden="true"></i>Workout for <?= jcE($data['session']['label']) ?></h3>
                    <span class="jc-badge jc-badge--<?= trHasPlan($sel) ? 'success' : 'warning' ?>"><?= trHasPlan($sel) ? 'Planned — editing' : 'No plan yet' ?></span>
                </div>
                <div class="tr-card-body">
                    <div class="tp-meta">
                        <div><label class="tr-label" for="tpName">Workout name</label><input id="tpName" class="jc-input" maxlength="100" placeholder="e.g. Upper body strength" data-tp-name></div>
                        <div><label class="tr-label" for="tpFocus">Focus</label><input id="tpFocus" class="jc-input" maxlength="100" placeholder="Filled in from the exercises" data-tp-focus></div>
                        <div class="full"><label class="tr-label" for="tpNote">Note for <?= jcE($first) ?> <span class="tr-muted" style="font-weight:400">(optional — shown with the workout)</span></label>
                            <input id="tpNote" class="jc-input" maxlength="300" placeholder="e.g. Bring your lifting belt; we'll test your squat." data-tp-note></div>
                    </div>
                </div>
            </section>

            <section class="tr-card" data-tp-start hidden>
                <div class="tr-card-head"><h3 class="tr-card-title"><i class="fa-solid fa-route" aria-hidden="true"></i>Where do you want to start?</h3><span class="tr-card-count">Everything can be changed after</span></div>
                <div class="tr-card-body"><div class="tr-start" data-tp-start-cards></div></div>
            </section>

            <section class="tr-card" data-tp-work hidden>
                <div class="tr-card-head">
                    <h3 class="tr-card-title"><i class="fa-solid fa-list-ol" aria-hidden="true"></i>Exercises <span class="tr-card-count" data-tp-count></span></h3>
                    <div class="tr-actions">
                        <button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" data-tp-restart><i class="fa-solid fa-rotate" aria-hidden="true"></i>Start over</button>
                        <button type="button" class="jc-btn jc-btn--secondary jc-btn--sm tp-add-mobile" data-tp-add><i class="fa-solid fa-plus" aria-hidden="true"></i>Add exercises</button>
                    </div>
                </div>
                <div class="tr-card-body">
                    <div class="tp-summary" style="margin-bottom:12px" data-tp-summary></div>
                    <div class="tp-list" data-tp-list></div>
                    <div data-tp-undo></div>
                </div>
            </section>
        </div>
        <aside class="tr-card tp-lib" data-tp-lib aria-label="Exercise library"></aside>
    </div>

    <div class="tr-footbar" data-tp-foot>
        <div class="tr-footbar-info">
            <div data-tp-foot-text>Add exercises to build the workout.</div>
            <?php if ($also): ?>
            <div class="tr-also" style="margin-top:6px" role="group" aria-label="Also use this workout for">
                <span>Also use for:</span>
                <?php foreach ($also as $a): ?>
                <button type="button" class="jc-chip" data-tp-also="<?= $a['id'] ?>" aria-pressed="false" title="<?= $a['planned'] ? 'Replaces the workout already planned there' : 'No plan yet' ?>"><?= jcE($a['label']) ?><?= $a['planned'] ? ' <i class="fa-solid fa-rotate" aria-hidden="true"></i>' : '' ?></button>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="tr-footbar-acts">
            <button type="button" class="jc-btn jc-btn--secondary" onclick="TR.go('schedule_calendar.php', 'Sessions')">Cancel</button>
            <button type="button" class="jc-btn jc-btn--primary" data-tp-save <?= $member['membership_status'] !== 'Active' ? 'disabled' : '' ?>><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save workout</button>
        </div>
    </div>

<script>
(function () {
    var root = document.getElementById('tpRoot');
    var dataEl = root && root.querySelector('[data-tp-data]');
    if (!dataEl || !window.TR) return;
    var D = JSON.parse(dataEl.getAttribute('data-json'));
    var S = D.session, M = D.member, esc = TR.esc;
    var st = { items: [], name: D.meta.name || '', focus: D.meta.focus || '', note: D.meta.note || '', focusTouched: !!D.meta.focus, started: S.has_plan, also: {}, dirty: false, removed: null };
    var seq = 0, dragK = null, undoTimer = null;
    var $ = function (s) { return root.querySelector(s); };
    var listEl = $('[data-tp-list]');
    document.body.classList.add('tr-has-foot');

    function key() { return 'p' + (++seq); }
    function fromServer(x, hint) {
        var it = { k: key(), eid: x.eid, name: x.name, group: x.group, color: x.color, equip: x.equip, mode: x.mode, thumb: x.thumb,
                   sets: +x.sets || 3, target: x.target || '', rest: +x.rest || 0, weight: x.weight || '', hint: hint || x.hint || null };
        if (it.mode === 'load' && !it.weight && it.hint && it.hint.suggest) it.weight = it.hint.suggest;
        return it;
    }
    function dirty() { st.dirty = true; }
    window.trLeaveGuard = function () { return st.dirty ? 'You have unsaved changes in this workout. Leave without saving?' : null; };
    // A session booked from here shows up in the chips above — without losing unsaved edits
    window.trAfterChange = function (kind) {
        if (kind !== 'book') return false;
        if (st.dirty) { TR.toast('Session booked. Save this workout first — the new session then shows in the list above.', 'info'); return true; }
        TR.go('create_routine.php?session_id=' + S.id, 'Workout Planner');
        return true;
    };

    // ── rendering ──
    var RESTS = [0, 15, 30, 45, 60, 75, 90, 120, 150, 180, 240];
    function restOpts(v) {
        var has = RESTS.indexOf(+v) > -1, list = has ? RESTS : RESTS.concat([+v]).sort(function (a, b) { return a - b; });
        return list.map(function (r) { return '<option value="' + r + '"' + (+v === r ? ' selected' : '') + '>' + (r ? (r < 60 ? r + 's' : (r % 60 ? Math.floor(r / 60) + 'm ' + r % 60 + 's' : r / 60 + ' min')) : 'None') + '</option>'; }).join('');
    }
    function hintChip(it) {
        var h = it.hint;
        if (!h || it.mode !== 'load') {
            if (h && h.last) return '<span class="tp-hint"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>Last: ' + esc(h.last) + '</span>';
            return '';
        }
        var bits = '';
        if (h.suggest) bits += '<button type="button" class="tp-hint" data-act="useLast" title="Use this weight"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>Last ' + esc(h.suggest) + ' kg</button> ';
        if (h.hint && h.hint.tip) bits += '<span class="tp-hint' + (/try|add/i.test(h.hint.tip) ? ' tp-hint--up' : '') + '"><i class="fa-solid fa-lightbulb" aria-hidden="true"></i>' + esc(h.hint.tip) + '</span>';
        else if (!h.suggest && h.hint && h.hint.kind === 'est') bits += '<span class="tp-hint"><i class="fa-solid fa-star" aria-hidden="true"></i>Start around ' + esc(h.hint.value) + '</span>';
        return bits;
    }
    function card(it, i) {
        var unit = it.mode === 'time' ? 'Seconds' : 'Reps';
        return '<div class="tp-ex" data-k="' + it.k + '" draggable="true">' +
            '<span class="tp-ex-grip" aria-hidden="true" title="Drag to reorder"><i class="fa-solid fa-grip-vertical"></i></span>' +
            '<span class="tp-ex-thumb" style="--g:' + esc(it.color) + '">' + (it.thumb ? '<img src="' + esc(it.thumb) + '" alt="" loading="lazy" onerror="this.remove()">' : '<i class="fa-solid fa-dumbbell" aria-hidden="true"></i>') + '</span>' +
            '<div class="tp-ex-main">' +
              '<div class="tp-ex-name">' + (i + 1) + '. ' + esc(it.name) + '</div>' +
              '<div class="tp-ex-sub"><span class="tr-dot" style="background:' + esc(it.color) + '"></span>' + esc(it.group) + (it.equip ? ' · ' + esc(it.equip) : '') + ' · ' + esc(TR.MODE[it.mode] || it.mode) + '</div>' +
              '<div class="tp-fields">' +
                '<label class="tp-field"><span>Sets</span><span class="tp-step"><button type="button" data-act="setsDown" aria-label="Fewer sets">−</button><output>' + it.sets + '</output><button type="button" data-act="setsUp" aria-label="More sets">+</button></span></label>' +
                '<label class="tp-field tp-field--target"><span>' + unit + '</span><input data-f="target" value="' + esc(it.target) + '" maxlength="20" placeholder="' + (it.mode === 'time' ? '30-45' : '8-12') + '" inputmode="numeric"></label>' +
                (it.mode === 'load' ? '<label class="tp-field tp-field--kg"><span>kg</span><input data-f="weight" value="' + esc(it.weight) + '" maxlength="10" placeholder="—" inputmode="decimal"></label>' : '') +
                '<label class="tp-field tp-field--rest"><span>Rest</span><select data-f="rest">' + restOpts(it.rest) + '</select></label>' +
              '</div>' +
              '<div>' + hintChip(it) + '</div>' +
            '</div>' +
            '<div class="tp-ex-side">' +
              '<button type="button" class="jc-btn jc-btn--icon" data-act="up" aria-label="Move up"' + (i === 0 ? ' disabled' : '') + '><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>' +
              '<button type="button" class="jc-btn jc-btn--icon" data-act="down" aria-label="Move down"' + (i === st.items.length - 1 ? ' disabled' : '') + '><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>' +
              '<button type="button" class="jc-btn jc-btn--icon" data-act="remove" aria-label="Remove ' + esc(it.name) + '"><i class="fa-solid fa-trash-can" aria-hidden="true"></i></button>' +
            '</div></div>';
    }
    function estMinutes() {
        var sec = 600;
        st.items.forEach(function (it) { sec += Math.max(1, it.sets) * (40 + Math.max(0, it.rest)); });
        return Math.max(10, Math.round(sec / 60 / 5) * 5);
    }
    function groupsByVolume() {
        var g = {};
        st.items.forEach(function (it) { g[it.group] = (g[it.group] || 0) + it.sets; });
        return Object.keys(g).sort(function (a, b) { return g[b] - g[a]; }).map(function (k) { return [k, g[k]]; });
    }
    function autoFocus() {
        if (st.focusTouched) return;
        var g = groupsByVolume().filter(function (x) { return ['Other', 'Mobility'].indexOf(x[0]) < 0; }).slice(0, 2).map(function (x) { return x[0]; });
        st.focus = g.length ? g.join(' & ') : '';
        $('[data-tp-focus]').value = st.focus;
    }
    function render() {
        var empty = !st.items.length;
        $('[data-tp-start]').hidden = !(empty && !st.started) && !(empty && st.started === 'restart');
        $('[data-tp-work]').hidden = empty && st.started !== true;
        if ($('[data-tp-start]').hidden === false) startCards();
        listEl.innerHTML = empty
            ? '<div class="tp-dropzone"><i class="fa-solid fa-hand-pointer" aria-hidden="true"></i> Pick exercises from the library' + (window.innerWidth < 992 ? ' (Add exercises)' : ' on the right') + '.</div>'
            : st.items.map(card).join('');
        var sets = st.items.reduce(function (a, it) { return a + it.sets; }, 0);
        $('[data-tp-count]').textContent = st.items.length ? '· ' + st.items.length : '';
        $('[data-tp-summary]').innerHTML = st.items.length
            ? '<span><b>' + st.items.length + '</b> exercises</span><span><b>' + sets + '</b> sets</span><span>about <b>' + estMinutes() + '</b> min</span>' +
              '<span class="tp-muscles">' + groupsByVolume().map(function (g) { return '<span class="tp-muscle"><span class="tr-dot" style="background:' + TR.groupColor(g[0]) + '"></span>' + esc(g[0]) + ' · ' + g[1] + '</span>'; }).join('') + '</span>'
            : '';
        var alsoN = Object.keys(st.also).filter(function (k) { return st.also[k]; }).length;
        $('[data-tp-foot-text]').innerHTML = st.items.length
            ? '<b>' + st.items.length + '</b> exercises · <b>' + sets + '</b> sets · ~<b>' + estMinutes() + '</b> min' + (alsoN ? ' · saving for <b>' + (alsoN + 1) + '</b> sessions' : '')
            : 'Add exercises to build the workout.';
        if (lib) lib.refresh();
    }
    function startCards() {
        var h = '';
        h += '<button type="button" class="tr-start-card" data-start="last"' + (D.start.last ? '' : ' disabled') + '><span class="tr-start-icon"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i></span>' +
             '<span class="tr-start-title">Repeat last workout</span><span class="tr-start-sub">' + (D.start.last ? esc(D.start.last.label) : 'No earlier workout yet') + '</span></button>';
        h += '<div class="tr-start-card" style="cursor:default"><span class="tr-start-icon"><i class="fa-solid fa-table-cells-large" aria-hidden="true"></i></span><span class="tr-start-title">Template</span>' +
             '<span class="tr-start-sub">Picked for ' + esc(M.first) + '’s level, from moves they know first</span>' +
             '<div class="tr-start-pick">' + D.start.kinds.map(function (k) { return '<button type="button" class="jc-chip" data-start="template" data-kind="' + esc(k.key) + '">' + esc(k.label) + '</button>'; }).join('') + '</div></div>';
        if (D.start.days.length) {
            h += '<div class="tr-start-card" style="cursor:default"><span class="tr-start-icon"><i class="fa-solid fa-list-ol" aria-hidden="true"></i></span><span class="tr-start-title">' + esc(M.first) + '’s own plan</span>' +
                 '<span class="tr-start-sub">Copy a day of the plan they follow on their own</span>' +
                 '<div class="tr-start-pick">' + D.start.days.map(function (d) { return '<button type="button" class="jc-chip" data-start="plan_day" data-day="' + d.day_id + '">' + esc(d.label) + '</button>'; }).join('') + '</div></div>';
        }
        h += '<button type="button" class="tr-start-card" data-start="blank"><span class="tr-start-icon"><i class="fa-solid fa-plus" aria-hidden="true"></i></span><span class="tr-start-title">Start blank</span><span class="tr-start-sub">Pick each exercise from the library</span></button>';
        $('[data-tp-start-cards]').innerHTML = h;
    }

    // ── library (panel on wide screens, sheet on phones) ──
    var lib = null;
    function libOpts() {
        return {
            memberId: M.id, memberFirst: M.first, title: 'Exercise library',
            isAdded: function (eid) { return st.items.some(function (x) { return x.eid === eid; }); },
            onAdd: function (x) {
                return TR.get('training_api.php?action=items&member_id=' + M.id + '&eids=' + x.eid + '&before=' + S.date).then(function (d) {
                    if (!d.success || !d.items || !d.items.length) throw new Error(d.message || 'Could not add that exercise.');
                    st.items.push(fromServer(d.items[0], (d.hints || {})[x.eid]));
                    st.started = true; dirty(); autoFocus(); render();
                    var last = listEl.lastElementChild; if (last && last.scrollIntoView && window.innerWidth >= 992) last.scrollIntoView({ block: 'nearest' });
                    return true;
                });
            }
        };
    }
    var panel = $('[data-tp-lib]');
    if (panel && window.innerWidth >= 992) lib = TR.library(panel, libOpts());

    // ── start from ──
    function startFrom(btn, from, extra) {
        if (from === 'blank') { st.started = true; render(); if (lib) lib.focus(); else TR.librarySheet(libOpts()); return; }
        if (window.jcBtnLoading) window.jcBtnLoading(btn, true);
        TR.get('training_api.php?action=start&session_id=' + S.id + '&from=' + from + (extra || '')).then(function (d) {
            if (!d.success) throw new Error(d.message || 'Could not load that workout.');
            st.items = (d.items || []).map(function (x) { return fromServer(x, (d.hints || {})[x.eid]); });
            st.started = true; dirty();
            if (!st.name && d.name) { st.name = d.name; $('[data-tp-name]').value = st.name; }
            autoFocus(); render();
            if (!st.items.length) TR.toast('No exercises found for that — try another starting point.', 'warning');
        }).catch(function (e) { if (window.jcBtnLoading) window.jcBtnLoading(btn, false); TR.toast(e.message, 'error'); });
    }

    // ── events ──
    root.addEventListener('click', function (e) {
        var b;
        if ((b = e.target.closest('[data-tp-go]'))) {
            var sid = b.getAttribute('data-tp-go');
            if (+sid === S.id) return;
            var go = function () { st.dirty = false; TR.go('create_routine.php?session_id=' + sid, 'Workout Planner'); };
            if (!st.dirty) { go(); return; }
            TR.confirm({ title: 'Switch session?', text: 'Your changes to this workout aren\'t saved yet.', confirmText: 'Discard and switch', variant: 'warning' }).then(function (ok) { if (ok) go(); });
            return;
        }
        if ((b = e.target.closest('[data-start]')) && !b.disabled) {
            var from = b.getAttribute('data-start');
            startFrom(b, from, from === 'plan_day' ? '&day_id=' + b.getAttribute('data-day') : (from === 'template' ? '&kind=' + b.getAttribute('data-kind') + '&seed=' + Math.floor(Math.random() * 1e6) : ''));
            return;
        }
        if (e.target.closest('[data-tp-add]')) { TR.librarySheet(libOpts()); return; }
        if (e.target.closest('[data-tp-restart]')) {
            var restart = function () { st.items = []; st.started = 'restart'; dirty(); render(); };
            if (!st.items.length) { restart(); return; }
            TR.confirm({ title: 'Start over?', text: 'This clears the exercises on screen (nothing is saved until you press Save).', confirmText: 'Clear exercises', variant: 'warning' }).then(function (ok) { if (ok) restart(); });
            return;
        }
        if ((b = e.target.closest('[data-tp-also]'))) {
            var id = b.getAttribute('data-tp-also'); st.also[id] = !st.also[id];
            b.setAttribute('aria-pressed', st.also[id] ? 'true' : 'false'); dirty(); render(); return;
        }
        if ((b = e.target.closest('[data-tp-save]'))) { save(b); return; }
        if (e.target.closest('[data-tp-undo-btn]')) {
            if (st.removed) { st.items.splice(st.removed.i, 0, st.removed.it); st.removed = null; render(); }
            $('[data-tp-undo]').innerHTML = ''; return;
        }
        var cardEl = e.target.closest('.tp-ex'); if (!cardEl) return;
        var k = cardEl.getAttribute('data-k'), i = st.items.findIndex(function (x) { return x.k === k; }), it = st.items[i];
        if (!it || !(b = e.target.closest('[data-act]'))) return;
        switch (b.getAttribute('data-act')) {
            case 'setsUp':   it.sets = Math.min(10, it.sets + 1); break;
            case 'setsDown': it.sets = Math.max(1, it.sets - 1); break;
            case 'useLast':  it.weight = it.hint.suggest; break;
            case 'up':       if (i > 0) st.items.splice(i - 1, 0, st.items.splice(i, 1)[0]); break;
            case 'down':     if (i < st.items.length - 1) st.items.splice(i + 1, 0, st.items.splice(i, 1)[0]); break;
            case 'remove':
                st.removed = { i: i, it: st.items.splice(i, 1)[0] };
                clearTimeout(undoTimer);
                $('[data-tp-undo]').innerHTML = '<div class="tp-undo" style="margin-top:10px"><span>Removed <b>' + esc(it.name) + '</b></span><button type="button" class="tr-link" data-tp-undo-btn>Undo</button></div>';
                undoTimer = setTimeout(function () { var u = $('[data-tp-undo]'); if (u) u.innerHTML = ''; st.removed = null; }, 6000);
                autoFocus(); break;
            default: return;
        }
        dirty(); render();
        var again = listEl.querySelector('[data-k="' + k + '"] [data-act="' + b.getAttribute('data-act') + '"]');
        if (again && !again.disabled) again.focus({ preventScroll: true });
    });
    root.addEventListener('input', function (e) {
        var t = e.target;
        if (t.matches('[data-tp-name]')) { st.name = t.value; dirty(); return; }
        if (t.matches('[data-tp-focus]')) { st.focus = t.value; st.focusTouched = t.value.trim() !== ''; dirty(); return; }
        if (t.matches('[data-tp-note]')) { st.note = t.value; dirty(); return; }
        var cardEl = t.closest('.tp-ex'); if (!cardEl || !t.getAttribute('data-f')) return;
        var it = st.items.filter(function (x) { return x.k === cardEl.getAttribute('data-k'); })[0]; if (!it) return;
        it[t.getAttribute('data-f')] = t.getAttribute('data-f') === 'rest' ? +t.value : t.value;
        dirty();
        if (t.getAttribute('data-f') === 'rest') render();
    });
    root.addEventListener('change', function (e) { if (e.target.matches('.tp-ex select[data-f="rest"]')) { var c = e.target.closest('.tp-ex'), it = st.items.filter(function (x) { return x.k === c.getAttribute('data-k'); })[0]; if (it) { it.rest = +e.target.value; dirty(); render(); } } });

    // drag to reorder (mouse); the arrows do the same by keyboard / touch
    listEl.addEventListener('dragstart', function (e) { var c = e.target.closest('.tp-ex'); if (!c) return; dragK = c.getAttribute('data-k'); c.classList.add('is-dragging'); e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', dragK); } catch (x) {} });
    listEl.addEventListener('dragend', function () { dragK = null; listEl.querySelectorAll('.is-dragging, .is-over').forEach(function (n) { n.classList.remove('is-dragging', 'is-over'); }); });
    listEl.addEventListener('dragover', function (e) { var c = e.target.closest('.tp-ex'); if (!c || !dragK) return; e.preventDefault(); listEl.querySelectorAll('.is-over').forEach(function (n) { if (n !== c) n.classList.remove('is-over'); }); if (c.getAttribute('data-k') !== dragK) c.classList.add('is-over'); });
    listEl.addEventListener('drop', function (e) {
        var c = e.target.closest('.tp-ex'); if (!c || !dragK) return; e.preventDefault();
        var from = st.items.findIndex(function (x) { return x.k === dragK; }), to = st.items.findIndex(function (x) { return x.k === c.getAttribute('data-k'); });
        if (from < 0 || to < 0 || from === to) return;
        var moved = st.items.splice(from, 1)[0];
        st.items.splice(to, 0, moved);
        dirty(); render();
    });

    // ── save ──
    function save(btn) {
        if (!st.items.length) { TR.toast('Add at least one exercise first.', 'warning'); return; }
        var bad = st.items.filter(function (it) { return !String(it.target).trim(); });
        if (bad.length) { TR.toast('Give "' + bad[0].name + '" a target (' + (bad[0].mode === 'time' ? 'seconds' : 'reps') + ').', 'warning'); return; }
        if (window.jcBtnLoading) window.jcBtnLoading(btn, true);
        var also = Object.keys(st.also).filter(function (k) { return st.also[k]; }).map(Number);
        TR.post('create_routine.php', { payload: {
            session_id: S.id, also: also, name: st.name.trim(), focus: st.focus.trim(), note: st.note.trim(),
            items: st.items.map(function (it) { return { eid: it.eid, sets: it.sets, target: String(it.target).trim(), rest: it.rest, weight: it.mode === 'load' ? String(it.weight).trim() : '' }; })
        } }).then(function (d) {
            if (!d.success) throw new Error(d.message || 'The workout could not be saved.');
            st.dirty = false;
            TR.toast(d.message);
            TR.go('create_routine.php?session_id=' + S.id + '&saved=' + (d.saved || 1), 'Workout Planner');
        }).catch(function (e) { if (window.jcBtnLoading) window.jcBtnLoading(btn, false); TR.toast(e.message, 'error'); });
    }

    // ── start ──
    $('[data-tp-name]').value = st.name;
    $('[data-tp-focus]').value = st.focus;
    $('[data-tp-note]').value = st.note;
    st.items = (D.items || []).map(function (x) { return fromServer(x, x.hint); });
    render();
    // "Plan next" from a saved workout: start from that one
    if (!S.has_plan && D.start.src) {
        TR.get('training_api.php?action=start&session_id=' + S.id + '&from=session&src_session=' + D.start.src).then(function (d) {
            if (!d.success || !d.items || !d.items.length) return;
            st.items = d.items.map(function (x) { return fromServer(x, (d.hints || {})[x.eid]); });
            st.started = true; if (!st.name && d.name) { st.name = d.name; $('[data-tp-name]').value = st.name; }
            dirty(); autoFocus(); render();
            TR.toast('Started from the last workout — change anything you like, then save.', 'info');
        });
    }
})();
</script>
    <?php endif; ?>
<?php endif; ?>
</div>
