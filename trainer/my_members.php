<?php
// ============================================
// TRAINER - MY MEMBERS
// The shared .jc-table in server mode (includes/ui.php) on a live page
// (assets/js/jc-ui.js): search filters as you type, the filters / sort /
// page / rows swap the table in place — the same table PM and BA use.
// GET: q, level, routine (has|none), ending (7|30), sort, dir, page, per_page;
//      export=csv downloads every row that matches the filters.
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once __DIR__ . '/training_helpers.php';   // next session + its one next step

$auth->requireRole(['trainer']);

$user_id = $_SESSION['user_id'];
$db      = Database::getInstance();

$trainer = $db->query("SELECT t.trainer_id, t.trainer_code, b.branch_name
    FROM trainers t
    LEFT JOIN branches b ON t.branch_id = b.branch_id
    WHERE t.user_id = :uid")
    ->bind(':uid', $user_id)->single();

if (!$trainer) {
    echo '<div class="alert alert-danger">Trainer not found</div>';
    exit();
}
$trainer_id = $trainer['trainer_id'];

// ── Filters, sorting & pagination (server mode) ──
$p = jcTableParams([
    'member' => 'u.first_name', 'code' => 'm.member_code', 'level' => 'm.fitness_level',
    'membership' => 'm.membership_end_date', 'last' => 'last_session', 'assigned' => 'm.assigned_at',
], 'assigned', 'desc', 10);
$search  = $p['q'];
$levels  = ['beginner' => 'Beginner', 'intermediate' => 'Intermediate', 'advanced' => 'Advanced'];
$level   = isset($levels[$_GET['level'] ?? '']) ? $_GET['level'] : '';
// "Next session" filter: booked · booked but no plan yet · nothing booked (old links used has/none)
$routine = $_GET['routine'] ?? '';
$routine = ['has' => 'booked', 'none' => 'needs_plan'][$routine] ?? $routine;
$routine = in_array($routine, ['booked', 'needs_plan', 'unbooked'], true) ? $routine : '';
$ending  = in_array($_GET['ending'] ?? '', ['7', '30'], true) ? (int)$_GET['ending'] : 0;

// Pending members haven't been approved/activated yet (that review is a
// Brand Ambassador task) and lapsed ones have already left the active
// roster — neither belongs in a trainer's day-to-day member list, so both
// are excluded unconditionally.
//
// Lapsed members are excluded by membership_end_date directly rather than
// by membership_status = 'Expired' — that flag is only flipped by the daily
// auto_expire_memberships() cron, so a member whose end date already passed
// but hasn't been caught by that run yet would otherwise still show up here
// as "Active" with a negative days-left count.
$where  = "WHERE m.primary_trainer_id = :tid AND m.membership_status != 'Pending'
           AND (m.membership_end_date IS NULL OR m.membership_end_date >= CURDATE())";
$params = [':tid' => $trainer_id];
if ($search !== '') {
    $where .= " AND (CONCAT(u.first_name, ' ', u.last_name) LIKE :s1 OR m.member_code LIKE :s2 OR u.email LIKE :s3)";
    $params[':s1'] = $params[':s2'] = $params[':s3'] = '%' . $search . '%';
}
if ($level !== '') { $where .= " AND m.fitness_level = :lvl"; $params[':lvl'] = $level; }
$tidInt = (int)$trainer_id;   // inlined (int) in the subqueries so the count and list queries share one set of params
$upcomingSql = "EXISTS (SELECT 1 FROM sessions s WHERE s.member_id = m.member_id AND s.trainer_id = $tidInt
                 AND s.status IN ('Scheduled','Confirmed') AND s.session_date >= CURDATE())";
$needPlanSql = "EXISTS (SELECT 1 FROM sessions s LEFT JOIN workout_days wd ON wd.day_id = s.workout_day_id
                 LEFT JOIN workout_programs wp ON wp.program_id = wd.program_id
                 WHERE s.member_id = m.member_id AND s.trainer_id = $tidInt AND s.status IN ('Scheduled','Confirmed')
                 AND s.session_date >= CURDATE() AND (wp.created_by IS NULL OR wp.created_by <> 'trainer'))";
if ($routine === 'booked')     $where .= " AND $upcomingSql";
if ($routine === 'needs_plan') $where .= " AND $needPlanSql";
if ($routine === 'unbooked')   $where .= " AND NOT $upcomingSql";
if ($ending) $where .= " AND m.membership_end_date <= CURDATE() + INTERVAL $ending DAY"; // $ending whitelisted above

// PT sessions left (active packages, includes/pt_packages.php); NULL before the price-list schema exists
require_once '../includes/pt_packages.php';
$ptLeftSql = jcPricingReady()
    ? "(SELECT COALESCE(SUM(ta.sessions_total - ta.sessions_used), 0) FROM member_pt_packages ta WHERE ta.member_id = m.member_id AND " . jcPtActiveSql('ta') . ")"
    : "NULL";
$select = "SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number, u.profile_photo,
           mp.plan_name, mp.features AS plan_features, $ptLeftSql AS pt_left,
           DATEDIFF(m.membership_end_date, CURDATE()) as days_left,
           (SELECT s.session_id FROM sessions s WHERE s.member_id = m.member_id AND s.trainer_id = $tidInt
             AND s.status IN ('Scheduled','Confirmed') AND s.session_date >= CURDATE()
             ORDER BY s.session_date, s.start_time LIMIT 1) AS next_sid,
           (SELECT COUNT(*) FROM sessions s
            WHERE s.member_id = m.member_id AND s.status = 'Completed') as sessions_completed,
           (SELECT MAX(session_date) FROM sessions WHERE member_id = m.member_id AND status = 'Completed') as last_session
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
    $where
    ORDER BY {$p['order_sql']}, m.member_id DESC";

$goalLabel  = fn($g) => $g ? ucwords(str_replace('_', ' ', $g)) : '';
$levelLabel = fn($l) => $levels[$l ?? ''] ?? 'Beginner';

// ── CSV export: every row that matches the filters, not just this page ──
if (($_GET['export'] ?? '') === 'csv') {
    $q = $db->query($select);
    foreach ($params as $k => $v) $q->bind($k, $v);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="my_members_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Code', 'Name', 'Email', 'Plan', 'PT sessions left', 'Goal', 'Level', 'Membership ends', 'Days left', 'Next session', 'Next workout', 'Last session', 'Sessions done']);
    $all = $q->resultSet();
    $nx_all = [];
    foreach (trSessions($db, (int)$trainer_id, ['ids' => array_filter(array_map(fn($m) => (int)$m['next_sid'], $all))]) as $r) $nx_all[(int)$r['session_id']] = $r;
    foreach ($all as $m) {
        $nx = $nx_all[(int)$m['next_sid']] ?? null;
        fputcsv($out, [$m['member_code'], trName($m), $m['email'], $m['plan_name'] ?? '', $m['pt_left'] ?? '', $goalLabel($m['fitness_goal']),
                       $levelLabel($m['fitness_level']), $m['membership_end_date'] ?? '', $m['days_left'] ?? '',
                       $nx ? $nx['session_date'] . ' ' . date('g:i A', strtotime($nx['start_time'])) : '', $nx ? (trHasPlan($nx) ? trPlanLabel($nx) : 'No plan yet') : '',
                       $m['last_session'] ?? '', (int)$m['sessions_completed']]);
    }
    fclose($out);
    exit();
}

$totalQ = $db->query("SELECT COUNT(*) as c FROM members m JOIN users u ON m.user_id = u.user_id $where");
foreach ($params as $k => $v) $totalQ->bind($k, $v);
$total = (int)$totalQ->single()['c'];
jcTableClamp($p, $total);

$membQ = $db->query("$select LIMIT :offset, :limit");
foreach ($params as $k => $v) $membQ->bind($k, $v);
$membQ->bind(':offset', $p['offset'], PDO::PARAM_INT);
$membQ->bind(':limit',  $p['per_page'], PDO::PARAM_INT);
$members = $membQ->resultSet();
$next_rows = [];
foreach (trSessions($db, (int)$trainer_id, ['ids' => array_filter(array_map(fn($m) => (int)$m['next_sid'], $members))]) as $r) $next_rows[(int)$r['session_id']] = $r;
$today = date('Y-m-d');

$isFiltered = $search !== '' || $level !== '' || $routine !== '' || $ending > 0;
$opt = fn($v, $label, $cur) => '<option value="' . jcE($v) . '"' . ((string)$cur === (string)$v ? ' selected' : '') . '>' . jcE($label) . '</option>';
$filters = '<select class="jc-select" name="level" aria-label="Level">' . $opt('', 'All levels', $level);
foreach ($levels as $k => $l) $filters .= $opt($k, $l, $level);
$filters .= '</select><select class="jc-select" name="routine" aria-label="Next session">' . $opt('', 'Any next session', $routine)
          . $opt('booked', 'Session booked', $routine) . $opt('needs_plan', 'Booked, no plan yet', $routine) . $opt('unbooked', 'Nothing booked', $routine) . '</select>'
          . '<select class="jc-select" name="ending" aria-label="Membership">' . $opt('', 'Any membership', $ending ?: '')
          . $opt('7', 'Ends within 7 days', $ending ?: '') . $opt('30', 'Ends within 30 days', $ending ?: '') . '</select>';
$exportUrl = jcUrl(['export' => 'csv', 'page' => null, 'per_page' => null]);
?>
<style>
/* My Members: the shared .jc-table on the trainer shell */
.tmm-root .jc-table-card { margin-top: 0; }
.tmm-root .jc-badge i { font-size: 10px; }
.tmm-root a.jc-badge { text-decoration: none; }
.tmm-root a.jc-badge:hover { filter: brightness(.96); }
.tmm-code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; color: var(--jc-muted); }
</style>

<!-- Page Title -->
<div class="page-title mb-4">
    <h2><i class="fas fa-users text-danger"></i> My Members</h2>
    <p>Manage and track your assigned members</p>
</div>

<div class="tmm-root" data-jc-live="tr-members" data-jc-url="<?= jcE(jcUrl()) ?>">
    <section class="jc-card jc-table-card jc-staff">
        <?= jcTableToolbar(['title' => 'Member list', 'count' => $total, 'noun' => 'member', 'server' => true, 'q' => $search,
                            'placeholder' => 'Search members…', 'searchLabel' => 'Search name, code or email', 'filters' => $filters,
                            'actions' => '<a class="jc-btn jc-btn--icon" href="' . jcE($exportUrl) . '" download title="Export to CSV" data-jc-part="export"><i class="fa-solid fa-download" aria-hidden="true"></i></a>']) ?>
        <div class="jc-table-wrap">
            <table class="jc-table" id="membersTable" style="--jc-table-min: 980px">
                <thead data-jc-part="thead"><tr>
                    <?= jcSortTh('Member', 'member', $p) ?>
                    <?= jcSortTh('Code', 'code', $p) ?>
                    <th>Plan / Goal</th>
                    <?= jcSortTh('Level', 'level', $p) ?>
                    <?= jcSortTh('Membership', 'membership', $p) ?>
                    <th>Next session</th>
                    <?= jcSortTh('Last session', 'last', $p) ?>
                    <th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody data-jc-part="rows">
                <?php if (!$members):
                    echo jcEmptyRow(8, $isFiltered ? 'No members found' : 'No members yet',
                        $isFiltered ? 'Try a different search or filter.' : 'Members will appear here once they are assigned to you.', 'fa-users',
                        $isFiltered ? '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="my_members.php" data-jc-nav>Clear filters</a>' : '');
                else: foreach ($members as $member):
                    $mid   = (int)$member['member_id'];
                    $name  = $member['first_name'] . ' ' . $member['last_name'];
                    $photo = !empty($member['profile_photo']) ? BASE_PATH . '/' . $member['profile_photo'] : '';
                    $days  = $member['days_left'] === null ? null : (int)$member['days_left'];
                ?>
                    <tr>
                        <td><div class="jc-cell-primary">
                            <span class="jc-avatar"><?php if ($photo): ?><img src="<?= jcE($photo) ?>" alt="" data-initials="<?= jcE(jcInitials($member['first_name'], $member['last_name'])) ?>" onerror="jcAvatarFallback(this)"><?php else: ?><?= jcE(jcInitials($member['first_name'], $member['last_name'])) ?><?php endif; ?></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($name) ?></div><div class="jc-cell-sub jc-truncate" title="<?= jcE($member['email']) ?>"><?= jcE($member['email']) ?></div></div>
                        </div></td>
                        <td class="jc-nowrap"><span class="tmm-code"><?= jcE($member['member_code']) ?></span></td>
                        <td><div><?= jcE($member['plan_name'] ?? '—') ?></div><?php if ($member['fitness_goal']): ?><div class="jc-cell-sub"><?= jcE($goalLabel($member['fitness_goal'])) ?></div><?php endif; ?>
                            <?php if ($member['pt_left'] !== null):
                                $ptl    = (int)$member['pt_left'];   // each booked session needs one left
                                $legacy = $ptl === 0 && (int)(jcPlanJson($member['plan_features'] ?? null)['trainer_sessions'] ?? 0) > 0; ?>
                                <span class="jc-badge <?= $ptl > 2 || $legacy ? 'jc-badge--info' : ($ptl > 0 ? 'jc-badge--warning' : 'jc-badge--neutral') ?> jc-badge--nodot" title="PT sessions left on their packages"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i><?= $ptl > 0 ? 'PT · ' . $ptl . ' left' : ($legacy ? 'Plan includes PT' : 'No PT sessions') ?></span>
                            <?php endif; ?></td>
                        <td><span class="jc-badge jc-badge--neutral jc-badge--nodot"><?= jcE($levelLabel($member['fitness_level'])) ?></span></td>
                        <td class="jc-nowrap"><?php
                            if ($days === null) echo '<span class="jc-text-muted">—</span>';
                            elseif ($days <= 7)  echo '<span class="jc-badge jc-badge--danger">' . ($days === 0 ? 'Ends today' : $days . ($days === 1 ? ' day left' : ' days left')) . '</span>';
                            elseif ($days <= 30) echo '<span class="jc-badge jc-badge--warning">' . $days . ' days left</span>';
                            else echo '<span class="jc-badge jc-badge--success">' . $days . ' days left</span>';
                        ?></td>
                        <td class="jc-nowrap"><?php $nx = $next_rows[(int)$member['next_sid']] ?? null; if ($nx): ?>
                            <div><?= jcE(trDayLabel($nx['session_date'], $today)) ?> · <?= jcE(date('g:i A', strtotime($nx['start_time']))) ?></div>
                            <?php if (trHasPlan($nx)): ?><span class="jc-badge jc-badge--success jc-badge--nodot"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i><?= jcE(trDec($nx['plan_focus'] ?: $nx['plan_name']) ?: 'Planned') ?></span>
                            <?php else: ?><span class="jc-badge jc-badge--warning">No plan yet</span><?php endif; ?>
                        <?php else: ?><span class="jc-text-muted">Nothing booked</span><?php endif; ?></td>
                        <td class="jc-nowrap"><?php if ($member['last_session']): ?>
                            <div><?= jcE(jcDate($member['last_session'])) ?></div>
                            <div class="jc-cell-sub"><?= (int)$member['sessions_completed'] ?> session<?= (int)$member['sessions_completed'] === 1 ? '' : 's' ?> done</div>
                        <?php else: ?><span class="jc-text-muted">No sessions yet</span><?php endif; ?></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?php if ($nx): ?>
                                <?= trActionButton($nx, trNextAction($nx)) ?>
                            <?php else: ?>
                                <button type="button" class="jc-btn jc-btn--sm jc-btn--secondary" onclick="TR.book({member_id: <?= $mid ?>})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Book</button>
                            <?php endif; ?>
                            <?php if ($nx): ?><?= jcIconBtn('fa-calendar-plus', 'Book another session', "onclick=\"TR.book({member_id: {$mid}})\"") ?><?php endif; ?>
                            <?= jcIconBtn('fa-chart-line', 'View progress', "onclick=\"loadContent('member_progress.php?id={$mid}', 'Member Progress')\"") ?>
                            <?= jcIconBtn('fa-comment', 'Message', "onclick=\"loadContent('messages.php?member_id={$mid}', 'Messages')\"") ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= jcPagination($total, $p, 'data-jc-part="footer"') ?>
    </section>
</div>
