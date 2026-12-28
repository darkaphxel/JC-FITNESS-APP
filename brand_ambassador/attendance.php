<?php
// ============================================
// BRAND AMBASSADOR - ATTENDANCE
// Two views under one period bar (the bar scopes the tiles AND the tables):
//   Members   RFID entries and exits at the BA's branch
//   Trainers  PT session attendance — trainers have no RFID taps, so a trainer's
//             attendance is the sessions they held: per day, attended (completed),
//             member no-shows, cancelled, and past sessions still not recorded, with
//             the member's gate check-in that day. A trainer with no sessions in the
//             period simply isn't listed.
// Live page (data-jc-live, assets/js/jc-ui.js): every view, filter, page and period
// change swaps the data-jc-part sections in place. Export to Excel = the view on screen.
// GET: view=members|trainers; range=today|this_week|last_week|this_month|last_month|all, or
//      range=custom + date_from/date_to; q, page, per_page;
//      members: status, access_type · trainers: trainer, show=noshow|unrecorded, sort, dir;
//      export=xlsx; ajax=day&trainer=&date= (one trainer's sessions that day, JSON).
//      Older links with date_from/date_to only open the matching preset or Custom.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/report_functions.php'; // rptDateRangeLabel()

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

$branch_id = (int)$session->getBranchId();
$db = Database::getInstance();
$view = ($_GET['view'] ?? '') === 'trainers' ? 'trainers' : 'members';
$dx    = fn($s) => jcE(html_entity_decode((string)($s ?? ''), ENT_QUOTES, 'UTF-8'));
$plain = fn($s) => html_entity_decode((string)($s ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$hm    = fn($t) => $t ? date('g:i A', strtotime((string)$t)) : '';
/** A session that should have happened already (its end time has passed). */
const ATT_PAST_SQL = "(s.session_date < CURDATE() OR (s.session_date = CURDATE() AND s.end_time <= CURTIME()))";
/** The member's first granted gate entry on the session's day (NULL = didn't tap in). */
const ATT_GATE_IN_SQL = "(SELECT MIN(a.access_time) FROM attendance_logs a WHERE a.member_id = s.member_id AND a.access_type = 'Entry' AND a.status = 'Granted'
                            AND a.access_time >= s.session_date AND a.access_time < DATE_ADD(s.session_date, INTERVAL 1 DAY))";
/** What happened to a session, in words: Attended · Member no-show · Cancelled · Not recorded · Rescheduled · Upcoming. */
function attResult(string $status, bool $past): string {
    if ($status === 'Completed') return 'Attended';
    if ($status === 'No-Show')   return 'Member no-show';
    if ($status === 'Cancelled') return 'Cancelled';
    if ($past)                   return 'Not recorded';
    return $status === 'Rescheduled' ? 'Rescheduled' : 'Upcoming';
}
const ATT_RESULT_BADGE = ['Attended' => 'success', 'Member no-show' => 'warning', 'Cancelled' => 'neutral', 'Not recorded' => 'danger', 'Rescheduled' => 'info', 'Upcoming' => 'info'];

// ── One trainer's sessions on one day (the "View sessions" dialog) ─────────────
if (($_GET['ajax'] ?? '') === 'day') {
    header('Content-Type: application/json');
    $tid = (int)($_GET['trainer'] ?? 0);
    $day = (string)($_GET['date'] ?? '');
    $d = DateTime::createFromFormat('!Y-m-d', $day);
    if ($tid <= 0 || !$d || $d->format('Y-m-d') !== $day) { echo json_encode(['success' => false, 'message' => 'Choose a trainer and a day.']); exit; }
    $t = $db->query("SELECT t.trainer_id, CONCAT(u.first_name, ' ', u.last_name) AS name FROM trainers t JOIN users u ON u.user_id = t.user_id
                     WHERE t.trainer_id = :t AND t.branch_id = :b")->bind(':t', $tid)->bind(':b', $branch_id)->single();
    if (!$t) { echo json_encode(['success' => false, 'message' => 'That trainer is not in your branch.']); exit; }
    $rows = $db->query("SELECT s.session_id, s.start_time, s.end_time, s.status, s.session_type, s.cancellation_reason,
                               CONCAT(mu.first_name, ' ', mu.last_name) AS member_name, m.member_code, " . ATT_PAST_SQL . " AS is_past,
                               " . ATT_GATE_IN_SQL . " AS gate_in,
                               (SELECT MAX(a.access_time) FROM attendance_logs a WHERE a.member_id = s.member_id AND a.access_type = 'Exit'
                                  AND a.access_time >= s.session_date AND a.access_time < DATE_ADD(s.session_date, INTERVAL 1 DAY)) AS gate_out
                        FROM sessions s
                        JOIN members m ON m.member_id = s.member_id
                        JOIN users mu ON mu.user_id = m.user_id
                        WHERE s.trainer_id = :t AND s.session_date = :d
                        ORDER BY s.start_time, s.session_id")->bind(':t', $tid)->bind(':d', $day)->resultSet();
    echo json_encode(['success' => true, 'trainer' => $plain($t['name']), 'date' => $day, 'sessions' => array_map(function ($r) use ($plain, $hm) {
        $res = attResult((string)$r['status'], (int)$r['is_past'] === 1);
        return ['member' => $plain($r['member_name']), 'code' => $r['member_code'], 'start' => $hm($r['start_time']), 'end' => $hm($r['end_time']),
                'result' => $res, 'badge' => ATT_RESULT_BADGE[$res] ?? 'neutral', 'type' => $plain($r['session_type']), 'why' => $plain($r['cancellation_reason']),
                'gateIn' => $r['gate_in'] ? date('g:i A', strtotime($r['gate_in'])) : null, 'gateOut' => $r['gate_out'] ? date('g:i A', strtotime($r['gate_out'])) : null];
    }, $rows)]);
    exit;
}

// ── Period ────────────────────────────────────────────────────────────────
$today = date('Y-m-d');
$dow   = (int)date('N');   // 1 = Mon … 7 = Sun
$first = $view === 'trainers'
    ? ($db->query("SELECT MIN(s.session_date) AS d FROM sessions s JOIN trainers t ON t.trainer_id = s.trainer_id WHERE t.branch_id = :b")->bind(':b', $branch_id)->single()['d'] ?? null)
    : ($db->query("SELECT MIN(DATE(access_time)) AS d FROM attendance_logs WHERE branch_id = :b")->bind(':b', $branch_id)->single()['d'] ?? null);
$RANGES = [   // key => [pill label, from, to]
    'today'      => ['Today',      $today, $today],
    'this_week'  => ['This week',  date('Y-m-d', strtotime('-' . ($dow - 1) . ' days')), $today],
    'last_week'  => ['Last week',  date('Y-m-d', strtotime('-' . ($dow - 1 + 7) . ' days')), date('Y-m-d', strtotime('-' . $dow . ' days'))],
    'this_month' => ['This month', date('Y-m-01'), $today],
    'last_month' => ['Last month', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'all'        => ['All time',   min($first ?: $today, $today), $today],
];
$ymd = fn($d) => is_string($d) && ($t = DateTime::createFromFormat('!Y-m-d', $d)) && $t->format('Y-m-d') === $d ? $d : '';
$range = (string)($_GET['range'] ?? '');
if (isset($RANGES[$range])) {
    [, $date_from, $date_to] = $RANGES[$range];
} elseif ($range === 'custom' || isset($_GET['date_from']) || isset($_GET['date_to'])) {
    $date_from = $ymd($_GET['date_from'] ?? '') ?: $today;
    $date_to   = $ymd($_GET['date_to'] ?? '') ?: $date_from;
    if ($date_from > $date_to) [$date_from, $date_to] = [$date_to, $date_from];
    $range = 'custom';
    foreach ($RANGES as $k => $r) { if ($r[1] === $date_from && $r[2] === $date_to) { $range = $k; break; } }
} else {
    $range = 'today';
    [, $date_from, $date_to] = $RANGES[$range];
}
$rangeLabel = rptDateRangeLabel($date_from, $date_to);
$branchName = getBranchName($branch_id);
$export = ($_GET['export'] ?? '') === 'xlsx';

if ($view === 'members') {
    // ── Members: the gate's taps ──────────────────────────────────────────────
    $attP = jcTableParams([], '', 'desc', 50, [25, 50, 100]);
    $member_search = trim((string)($attP['q'] !== '' ? $attP['q'] : ($_GET['member_search'] ?? '')));
    $status      = in_array($_GET['status'] ?? '', ['Granted', 'Denied'], true) ? $_GET['status'] : '';
    $access_type = in_array($_GET['access_type'] ?? '', ['Entry', 'Exit'], true) ? $_GET['access_type'] : '';

    $base = "FROM attendance_logs a
             LEFT JOIN members m ON a.member_id = m.member_id
             LEFT JOIN users u   ON m.user_id   = u.user_id
             WHERE a.branch_id = :branch_id
               AND a.access_time >= :df AND a.access_time < DATE_ADD(:dt, INTERVAL 1 DAY)";
    $where = '';
    if ($member_search !== '') $where .= " AND (u.first_name LIKE :s1 OR u.last_name LIKE :s2 OR u.email LIKE :s3 OR m.member_code LIKE :s4 OR a.rfid_used LIKE :s5)";
    if ($status !== '')        $where .= " AND a.status = :status";
    if ($access_type !== '')   $where .= " AND a.access_type = :access_type";
    $bindAll = function ($q, bool $filters = true) use ($branch_id, $date_from, $date_to, $member_search, $status, $access_type) {
        $q->bind(':branch_id', $branch_id)->bind(':df', $date_from)->bind(':dt', $date_to);
        if (!$filters) return $q;
        if ($member_search !== '') foreach ([':s1', ':s2', ':s3', ':s4', ':s5'] as $k) $q->bind($k, "%$member_search%");
        if ($status !== '')        $q->bind(':status', $status);
        if ($access_type !== '')   $q->bind(':access_type', $access_type);
        return $q;
    };
    $total_logs = (int)$bindAll($db->query("SELECT COUNT(*) AS total $base $where"))->single()['total'];
    // Period summary (the tiles follow the period, not the table filters)
    $sum = $bindAll($db->query("SELECT COUNT(*) AS taps,
            COALESCE(SUM(a.access_type = 'Entry' AND a.status = 'Granted'), 0) AS entries,
            COALESCE(SUM(a.access_type = 'Exit'), 0) AS exits,
            COALESCE(SUM(a.status = 'Denied'), 0) AS denied,
            COUNT(DISTINCT CASE WHEN a.access_type = 'Entry' AND a.status = 'Granted' THEN a.member_id END) AS uniq
            $base"), false)->single();
    $top = $bindAll($db->query("SELECT CONCAT(u.first_name, ' ', u.last_name) AS member_name, COUNT(*) AS visits
            $base AND a.access_type = 'Entry' AND a.status = 'Granted' AND a.member_id IS NOT NULL
            GROUP BY a.member_id ORDER BY visits DESC, member_name LIMIT 1"), false)->single();
    if (!$export) {
        jcTableClamp($attP, $total_logs);
        $attendance = $bindAll($db->query("SELECT a.*, CONCAT(u.first_name, ' ', u.last_name) AS member_name, m.member_code
                                            $base $where ORDER BY a.access_time DESC, a.log_id DESC LIMIT :lim OFFSET :off"))
            ->bind(':lim', $attP['per_page'], PDO::PARAM_INT)->bind(':off', $attP['offset'], PDO::PARAM_INT)->resultSet();
    }
    $filtered = $member_search !== '' || $status !== '' || $access_type !== '';
    $stateExtra = ['q' => $member_search, 'status' => $status, 'access_type' => $access_type, 'per_page' => $attP['per_page'] !== 50 ? $attP['per_page'] : ''];
} else {
    // ── Trainers: PT session attendance from `sessions` ──────────────────────
    $attP = jcTableParams(['date' => 's.session_date', 'trainer' => 'trainer_name', 'sessions' => 'total'], 'date', 'desc', 25, [25, 50, 100]);
    $q = $attP['q'];
    $trainers = $db->query("SELECT t.trainer_id, CONCAT(u.first_name, ' ', u.last_name) AS name, t.is_active
                            FROM trainers t JOIN users u ON u.user_id = t.user_id WHERE t.branch_id = :b ORDER BY t.is_active DESC, u.first_name, u.last_name")
                   ->bind(':b', $branch_id)->resultSet();
    $tid = (int)($_GET['trainer'] ?? 0);
    if ($tid && !in_array($tid, array_map('intval', array_column($trainers, 'trainer_id')), true)) $tid = 0;
    $show = in_array($_GET['show'] ?? '', ['noshow', 'unrecorded'], true) ? $_GET['show'] : '';
    $tFrom = "FROM sessions s
              JOIN trainers t ON t.trainer_id = s.trainer_id
              JOIN users tu ON tu.user_id = t.user_id
              WHERE t.branch_id = :b AND s.session_date BETWEEN :df AND :dt";
    $tWhere = ($tid ? ' AND s.trainer_id = :tid' : '') . ($q !== '' ? " AND CONCAT(tu.first_name, ' ', tu.last_name) LIKE :q" : '');
    $tBind = function ($stmt) use ($branch_id, $date_from, $date_to, $tid, $q) {
        $stmt->bind(':b', $branch_id)->bind(':df', $date_from)->bind(':dt', $date_to);
        if ($tid) $stmt->bind(':tid', $tid);
        if ($q !== '') $stmt->bind(':q', "%$q%");
        return $stmt;
    };
    $counts = "COUNT(*) AS total,
               COALESCE(SUM(s.status = 'Completed'), 0) AS attended,
               COALESCE(SUM(s.status = 'No-Show'), 0) AS no_show,
               COALESCE(SUM(s.status = 'Cancelled'), 0) AS cancelled,
               COALESCE(SUM(s.status IN ('Scheduled','Confirmed','Rescheduled') AND " . ATT_PAST_SQL . "), 0) AS unrecorded,
               COALESCE(SUM(s.status IN ('Scheduled','Confirmed','Rescheduled') AND NOT " . ATT_PAST_SQL . "), 0) AS upcoming,
               MIN(CASE WHEN s.status <> 'Cancelled' THEN s.start_time END) AS first_start,
               MAX(CASE WHEN s.status <> 'Cancelled' THEN s.end_time END) AS last_end,
               COUNT(DISTINCT CASE WHEN s.status <> 'Cancelled' THEN s.member_id END) AS members";
    // tiles: the period (and the trainer / search), never the "show" filter
    $sum = $tBind($db->query("SELECT $counts, COUNT(DISTINCT CASE WHEN s.status = 'Completed' THEN s.trainer_id END) AS on_duty,
                                     COUNT(DISTINCT CASE WHEN s.status = 'Completed' THEN CONCAT(s.trainer_id, '|', s.session_date) END) AS duty_days
                              $tFrom $tWhere"))->single();
    // per trainer, for the period
    $byTrainer = $tBind($db->query("SELECT s.trainer_id, CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name, t.is_active,
                                           COUNT(DISTINCT CASE WHEN s.status = 'Completed' THEN s.session_date END) AS days, $counts
                                    $tFrom $tWhere GROUP BY s.trainer_id, trainer_name, t.is_active ORDER BY attended DESC, trainer_name"))->resultSet();
    // per trainer per day (the table)
    $having = $show === 'noshow' ? ' HAVING no_show > 0' : ($show === 'unrecorded' ? ' HAVING unrecorded > 0' : '');
    $daySql = "SELECT s.session_date, s.trainer_id, CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name, $counts
               $tFrom $tWhere GROUP BY s.session_date, s.trainer_id, trainer_name$having";
    $total_logs = (int)$tBind($db->query("SELECT COUNT(*) AS n FROM ($daySql) x"))->single()['n'];
    $dayOrder = ($attP['order_sql'] !== '' ? $attP['order_sql'] : 's.session_date DESC') . ', trainer_name';
    if (!$export) {
        jcTableClamp($attP, $total_logs);
        $days = $tBind($db->query("$daySql ORDER BY $dayOrder LIMIT :lim OFFSET :off"))
            ->bind(':lim', $attP['per_page'], PDO::PARAM_INT)->bind(':off', $attP['offset'], PDO::PARAM_INT)->resultSet();
    }
    $filtered = $tid || $q !== '' || $show !== '';
    $stateExtra = ['q' => $q, 'trainer' => $tid ?: '', 'show' => $show, 'sort' => $attP['sort'] !== 'date' ? $attP['sort'] : '',
                   'dir' => $attP['sort'] !== 'date' || $attP['dir'] !== 'desc' ? $attP['dir'] : '', 'per_page' => $attP['per_page'] !== 25 ? $attP['per_page'] : ''];
}

// ── URLs ──────────────────────────────────────────────────────────────────
$keepV = fn($v) => $v !== '' && $v !== null;
$state = array_filter(['view' => $view === 'trainers' ? 'trainers' : '', 'range' => $range] + $stateExtra, $keepV)
       + ($range === 'custom' ? ['date_from' => $date_from, 'date_to' => $date_to] : []);
$viewUrl = fn(array $over = []) => 'attendance.php?' . http_build_query(array_filter(array_merge($state, $over), $keepV));
// switching views keeps the period only (each view has its own filters)
$tabUrl = fn(string $v) => 'attendance.php?' . http_build_query(array_filter(['view' => $v === 'trainers' ? 'trainers' : '', 'range' => $range], $keepV)
                                                                + ($range === 'custom' ? ['date_from' => $date_from, 'date_to' => $date_to] : []));
$exportUrl = $viewUrl(['export' => 'xlsx', 'page' => null]);

// ═══ EXCEL — the view on screen, "Report sheet + lists" (includes/jc_report_xlsx.php) ═══
if ($export) {
    require_once '../includes/jc_report_xlsx.php';
    $LIST_CAP = 10000;   // a list sheet stops here — narrow the period for the rest
    $R = new JcReportXlsx($view === 'trainers' ? 'Trainer Attendance' : 'Member Attendance', $plain($branchName) . ' · ' . $rangeLabel,
                          ['by' => trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''))]);
    $C = JcReportXlsx::C; $ser = [JcReportXlsx::class, 'ser']; $cat = [JcReportXlsx::class, 'cat'];
    $frac = fn($a, $b) => $b > 0 ? $a / $b : null;
    $peak = fn(array $vals) => array_map(fn($v) => $v === max($vals ?: [0]) && $v > 0 ? $C['brand'] : 'CED4DA', $vals);
    $n = fn($v) => number_format((int)$v);
    if ($view === 'members') {
        $R->summary([
            ['label' => 'Check-ins', 'value' => (int)$sum['entries'], 'fmt' => 'int', 'note' => 'Granted entries', 'tone' => 'info'],
            ['label' => 'Members who came', 'value' => (int)$sum['uniq'], 'fmt' => 'int', 'note' => $top && $top['member_name'] ? 'Most visits: ' . $plain($top['member_name']) . ' (' . (int)$top['visits'] . ')' : 'No check-ins', 'tone' => 'success'],
            ['label' => 'Exits', 'value' => (int)$sum['exits'], 'fmt' => 'int', 'note' => 'Tapped out', 'tone' => 'neutral'],
            ['label' => 'Denied', 'value' => (int)$sum['denied'], 'fmt' => 'int', 'note' => 'Refused at the gate', 'tone' => (int)$sum['denied'] ? 'brand' : 'neutral'],
        ]);
        $grant = "FROM attendance_logs a JOIN members m ON m.member_id = a.member_id JOIN users u ON u.user_id = m.user_id
                  WHERE a.branch_id = :b AND a.access_type = 'Entry' AND a.status = 'Granted' AND a.access_time >= :df AND a.access_time < DATE_ADD(:dt, INTERVAL 1 DAY)";
        $bind3 = fn($stmt) => $stmt->bind(':b', $branch_id)->bind(':df', $date_from)->bind(':dt', $date_to);
        $dowN = array_column($bind3($db->query("SELECT WEEKDAY(a.access_time) AS d, COUNT(DISTINCT a.member_id, DATE(a.access_time)) AS n $grant GROUP BY d"))->resultSet(), 'n', 'd');
        $DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $dowRows = array_map(fn($i) => [$DAYS[$i], (int)($dowN[$i] ?? 0)], range(0, 6));
        $dowTotal = array_sum(array_column($dowRows, 1));
        $R->section('Check-ins by day of week', 'Members who checked in, counted once a day. The busiest day is red.',
            [['label' => 'Day', 'total' => 'label'], ['label' => 'Check-ins', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['brand'], 'barMax' => 1, 'total' => $dowTotal ? 1 : null]],
            array_map(fn($r) => [$r[0], $r[1], $frac($r[1], $dowTotal)], $dowRows),
            $dowTotal ? fn($sh, $t) => ['type' => 'col', 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'gap' => 45, 'series' => [$ser($sh, $t, 1, ['pointColors' => $peak(array_column($dowRows, 1)), 'labels' => 1, 'labelFmt' => '#,##0'])]] : null);
        $hourN = array_column($bind3($db->query("SELECT HOUR(a.access_time) AS h, COUNT(*) AS n $grant GROUP BY h ORDER BY h"))->resultSet(), 'n', 'h');
        $hourRows = [];
        if ($hourN) foreach (range((int)min(array_keys($hourN)), (int)max(array_keys($hourN))) as $h) $hourRows[] = [date('g A', mktime($h, 0)), (int)($hourN[$h] ?? 0)];
        $hourTotal = array_sum(array_column($hourRows, 1));
        $R->section('Entries by hour', 'Granted entries by the hour they happened. The peak hour is red.',
            [['label' => 'Hour', 'total' => 'label'], ['label' => 'Entries', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['brand'], 'barMax' => 1, 'total' => $hourTotal ? 1 : null]],
            array_map(fn($r) => [$r[0], $r[1], $frac($r[1], $hourTotal)], $hourRows),
            $hourTotal ? fn($sh, $t) => ['type' => 'col', 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'gap' => 35, 'series' => [$ser($sh, $t, 1, ['pointColors' => $peak(array_column($hourRows, 1))])]] : null,
            ['empty' => 'No check-ins in this period']);
        $visitors = $bind3($db->query("SELECT CONCAT(u.first_name, ' ', u.last_name) AS name, m.member_code, COUNT(DISTINCT DATE(a.access_time)) AS days
                                       $grant GROUP BY a.member_id, name, m.member_code ORDER BY days DESC, name LIMIT 15"))->resultSet();
        $R->section('Members who came the most', 'Days with a check-in in the period — the top 15.',
            [['label' => 'Member'], ['label' => 'Member code'], ['label' => 'Days', 'fmt' => 'int']],
            array_map(fn($r) => [$plain($r['name']), $r['member_code'], (int)$r['days']], $visitors),
            $visitors ? fn($sh, $t) => ['type' => 'bar', 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'series' => [$ser($sh, $t, 2, ['labels' => 1, 'labelFmt' => '#,##0', 'color' => $C['info']])]] : null,
            ['empty' => 'No check-ins in this period']);
        $list = $bindAll($db->query("SELECT a.*, CONCAT(u.first_name, ' ', u.last_name) AS member_name, m.member_code
                                     $base $where ORDER BY a.access_time DESC, a.log_id DESC LIMIT " . (int)$LIST_CAP))->resultSet();
        $R->listSheet('Check-ins', 'Every tap at the gate', ($total_logs > $LIST_CAP ? 'The newest ' . $n($LIST_CAP) . ' of ' . $n($total_logs) . ' taps — choose a shorter period for the rest. ' : 'Every tap in the view, newest first. ')
            . ($filtered ? 'Filters on the page applied.' : ''),
            [['label' => 'Date', 'fmt' => 'date', 'w' => 13], ['label' => 'Time', 'w' => 10], ['label' => 'Member', 'w' => 26], ['label' => 'Member code', 'w' => 16],
             ['label' => 'Type', 'w' => 9], ['label' => 'Status', 'w' => 10, 'color' => fn($row) => $row[5] === 'Denied' ? 'B91C1C' : null], ['label' => 'RFID', 'w' => 20], ['label' => 'Reason', 'w' => 30]],
            array_map(fn($r) => [substr((string)$r['access_time'], 0, 10), date('g:i A', strtotime($r['access_time'])), $r['member_name'] ? $plain($r['member_name']) : 'Unknown card',
                                 $r['member_code'] ?: '—', $r['access_type'], $r['status'], $r['rfid_used'] ?: '—', $r['reason_denied'] ?: null], $list),
            ['empty' => 'No taps in this period']);
        $hl = [(int)$sum['entries'] ? $n($sum['entries']) . ' check-ins by ' . $n($sum['uniq']) . ' members in ' . $rangeLabel . '.' : 'No check-ins in ' . $rangeLabel . '.'];
        if ($dowTotal) { $bi = array_search(max(array_column($dowRows, 1)), array_column($dowRows, 1), true); $hl[] = 'Busiest day: ' . $dowRows[$bi][0] . ' (' . $n($dowRows[$bi][1]) . ').'; }
        if ((int)$sum['denied']) $hl[] = $n($sum['denied']) . ' taps were refused at the gate (see the Reason column on the Check-ins sheet).';
        $R->notes($hl, ['Check-ins = granted entries at this branch\'s gate. Members who came = different members with at least one granted entry.',
                        'Sheets: Summary · Check-ins (' . $n(min($total_logs, $LIST_CAP)) . ' rows).']);
    } else {
        $R->summary([
            ['label' => 'Sessions', 'value' => (int)$sum['total'], 'fmt' => 'int', 'note' => $n($sum['on_duty']) . ' trainers · ' . $n($sum['duty_days']) . ' days on duty (an attended session)', 'tone' => 'info'],
            ['label' => 'Attended', 'value' => (int)$sum['attended'], 'fmt' => 'int', 'note' => 'Trainer and member both there (completed)', 'tone' => 'success'],
            ['label' => 'Member no-shows', 'value' => (int)$sum['no_show'], 'fmt' => 'int', 'note' => 'The member didn\'t come', 'tone' => (int)$sum['no_show'] ? 'warning' : 'neutral'],
            ['label' => 'Not recorded', 'value' => (int)$sum['unrecorded'], 'fmt' => 'int', 'note' => 'Past sessions the trainer hasn\'t closed', 'tone' => (int)$sum['unrecorded'] ? 'brand' : 'neutral'],
        ]);
        $R->section('By trainer', 'Sessions dated in the period. Days on duty = days with at least one attended session.',
            [['label' => 'Trainer', 'total' => 'label'], ['label' => 'Days on duty', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Attended', 'fmt' => 'int', 'total' => 'sum'],
             ['label' => 'No-shows', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Cancelled', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Not recorded', 'fmt' => 'int', 'total' => 'sum']],
            array_map(fn($r) => [$plain($r['trainer_name']) . ((int)$r['is_active'] ? '' : ' (inactive)'), (int)$r['days'], (int)$r['attended'], (int)$r['no_show'], (int)$r['cancelled'], (int)$r['unrecorded']], $byTrainer),
            $byTrainer ? fn($sh, $t) => ['type' => 'bar', 'stacked' => true, 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'gap' => 45,
                                         'series' => [$ser($sh, $t, 2, ['color' => $C['success']]), $ser($sh, $t, 3, ['color' => $C['warning']]), $ser($sh, $t, 4, ['color' => 'CED4DA'])]] : null,
            ['empty' => 'No trainer had sessions in this period']);
        $allDays = $tBind($db->query("$daySql ORDER BY $dayOrder"))->resultSet();
        $R->listSheet('Trainer Days', 'Trainer attendance by day', 'One row per trainer per day with sessions. On duty = the first session\'s start to the last session\'s end.' . ($show ? ' Only days ' . ($show === 'noshow' ? 'with a member no-show.' : 'with sessions not recorded yet.') : ''),
            [['label' => 'Date', 'fmt' => 'date', 'w' => 13, 'total' => 'label'], ['label' => 'Trainer', 'w' => 26], ['label' => 'First session', 'w' => 13], ['label' => 'Last session ends', 'w' => 15],
             ['label' => 'Sessions', 'fmt' => 'int', 'w' => 10, 'total' => 'sum'], ['label' => 'Attended', 'fmt' => 'int', 'w' => 10, 'total' => 'sum'], ['label' => 'No-shows', 'fmt' => 'int', 'w' => 10, 'total' => 'sum'],
             ['label' => 'Cancelled', 'fmt' => 'int', 'w' => 10, 'total' => 'sum'], ['label' => 'Not recorded', 'fmt' => 'int', 'w' => 12, 'total' => 'sum'], ['label' => 'Upcoming', 'fmt' => 'int', 'w' => 10, 'total' => 'sum'],
             ['label' => 'Members', 'fmt' => 'int', 'w' => 10]],
            array_map(fn($r) => [$r['session_date'], $plain($r['trainer_name']), $hm($r['first_start']) ?: '—', $hm($r['last_end']) ?: '—', (int)$r['total'], (int)$r['attended'],
                                 (int)$r['no_show'], (int)$r['cancelled'], (int)$r['unrecorded'], (int)$r['upcoming'], (int)$r['members']], $allDays),
            ['empty' => 'No sessions in this period', 'totalLabel' => 'Total']);
        $sesRows = $tBind($db->query("SELECT s.session_date, s.start_time, s.end_time, s.status, s.session_type, CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name,
                                             CONCAT(mu.first_name, ' ', mu.last_name) AS member_name, m.member_code, " . ATT_PAST_SQL . " AS is_past, " . ATT_GATE_IN_SQL . " AS gate_in
                                      FROM sessions s JOIN trainers t ON t.trainer_id = s.trainer_id JOIN users tu ON tu.user_id = t.user_id
                                      JOIN members m ON m.member_id = s.member_id JOIN users mu ON mu.user_id = m.user_id
                                      WHERE t.branch_id = :b AND s.session_date BETWEEN :df AND :dt $tWhere
                                      ORDER BY s.session_date DESC, trainer_name, s.start_time LIMIT " . (int)$LIST_CAP))->resultSet();
        $R->listSheet('Sessions', 'Every session', 'Each session in the period with what happened and whether the member tapped in at the gate that day. Not recorded = past, still scheduled.',
            [['label' => 'Date', 'fmt' => 'date', 'w' => 13], ['label' => 'Trainer', 'w' => 24], ['label' => 'Member', 'w' => 24], ['label' => 'Member code', 'w' => 16],
             ['label' => 'Start', 'w' => 10], ['label' => 'End', 'w' => 10],
             ['label' => 'Result', 'w' => 16, 'color' => fn($row) => ['Attended' => '15803D', 'Member no-show' => 'B45309', 'Not recorded' => 'B91C1C'][$row[6]] ?? null],
             ['label' => 'Member at the gate', 'w' => 18], ['label' => 'Type', 'w' => 18]],
            array_map(fn($r) => [$r['session_date'], $plain($r['trainer_name']), $plain($r['member_name']), $r['member_code'], $hm($r['start_time']), $hm($r['end_time']),
                                 attResult((string)$r['status'], (int)$r['is_past'] === 1), $r['gate_in'] ? 'In at ' . date('g:i A', strtotime($r['gate_in'])) : 'No check-in',
                                 $plain($r['session_type']) ?: '—'], $sesRows),
            ['empty' => 'No sessions in this period']);
        $hl = [(int)$sum['total'] ? $n($sum['attended']) . ' of ' . $n($sum['total']) . ' sessions were attended in ' . $rangeLabel . ', by ' . $n($sum['on_duty']) . ' trainers.' : 'No sessions in ' . $rangeLabel . '.'];
        if ((int)$sum['no_show']) $hl[] = $n($sum['no_show']) . ' member no-shows.';
        if ((int)$sum['unrecorded']) $hl[] = $n($sum['unrecorded']) . ' past sessions are still not recorded — remind the trainers to close them.';
        if ($byTrainer) $hl[] = 'Most attended sessions: ' . $plain($byTrainer[0]['trainer_name']) . ' (' . $n($byTrainer[0]['attended']) . ' on ' . $n($byTrainer[0]['days']) . ' days).';
        $R->notes($hl, ['A trainer\'s attendance comes from their PT sessions (trainers don\'t tap the gate): attended = completed, no-show = the member didn\'t come, not recorded = the session time passed but it is still open.',
                        'Member at the gate = the member\'s first granted entry that day, from the gate\'s taps.',
                        'Sheets: Summary · Trainer Days (' . $n(count($allDays)) . ' days with sessions, attended or not) · Sessions (' . $n(count($sesRows)) . (count($sesRows) >= $LIST_CAP ? ', the first ' . $n($LIST_CAP) : '') . ').']);
    }
    $file = 'JC_Fitness_' . ($view === 'trainers' ? 'Trainer' : 'Member') . '_Attendance_' . (preg_replace('/[^A-Za-z0-9]+/', '', $plain($branchName)) ?: 'Branch') . '_' . $date_from . '_to_' . $date_to . '.xlsx';
    if (PHP_SAPI === 'cli' && ($savePath = getenv('ATT_XLSX_SAVE'))) { $R->saveAs($savePath); return; }
    $R->download($file);
    exit;
}

// ── Page ──────────────────────────────────────────────────────────────────
$periodBar = '<div class="jc-toolbar-row rp-no-print" data-jc-part="filters">'
    . jcPeriodPills(array_map(fn($r) => $r[0], $RANGES) + ['custom' => 'Custom'], $range,
                    fn($k) => $viewUrl(['range' => $k, 'date_from' => null, 'date_to' => null, 'page' => null]),
                    ['from' => $date_from, 'to' => $date_to, 'param_from' => 'date_from', 'param_to' => 'date_to', 'action' => 'attendance.php',
                     'hidden' => ['range' => 'custom'] + array_diff_key($state, ['range' => 1, 'date_from' => 1, 'date_to' => 1])], 'Date range')
    . '</div>';
if ($view === 'members') {
    $tableFilters = '<select class="jc-select" name="status" aria-label="Status"><option value="">All statuses</option>'
        . '<option value="Granted"' . ($status === 'Granted' ? ' selected' : '') . '>Granted</option>'
        . '<option value="Denied"' . ($status === 'Denied' ? ' selected' : '') . '>Denied</option></select>'
        . '<select class="jc-select" name="access_type" aria-label="Type"><option value="">All types</option>'
        . '<option value="Entry"' . ($access_type === 'Entry' ? ' selected' : '') . '>Entry</option>'
        . '<option value="Exit"' . ($access_type === 'Exit' ? ' selected' : '') . '>Exit</option></select>';
} else {
    $tableFilters = '<select class="jc-select" name="trainer" aria-label="Trainer"><option value="">All trainers</option>';
    foreach ($trainers as $t) $tableFilters .= '<option value="' . (int)$t['trainer_id'] . '"' . ((int)$t['trainer_id'] === $tid ? ' selected' : '') . '>' . $dx($t['name']) . ((int)$t['is_active'] ? '' : ' (inactive)') . '</option>';
    $tableFilters .= '</select><select class="jc-select" name="show" aria-label="Show"><option value="">All days</option>'
        . '<option value="noshow"' . ($show === 'noshow' ? ' selected' : '') . '>Days with a no-show</option>'
        . '<option value="unrecorded"' . ($show === 'unrecorded' ? ' selected' : '') . '>Days not recorded yet</option></select>';
}
?>
<div class="rpt-shared jc-page" id="attRoot" data-jc-live="ba-attendance" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="rp-print-header" data-jc-part="print-head">
        <div>
            <div class="rp-print-brand">JC FITNESS</div>
            <div class="rp-print-title"><?= $view === 'trainers' ? 'Trainer attendance' : 'Member attendance' ?> — <?= jcE($branchName) ?> · <?= jcE($rangeLabel) ?></div>
        </div>
        <div class="rp-print-meta">Generated <?= jcE(date('M j, Y g:i A')) ?></div>
    </div>

    <div class="jc-page-head rp-screen-head">
        <div>
            <h2 class="jc-page-title">Attendance</h2>
            <p class="jc-page-sub" data-jc-part="sub"><?= $view === 'trainers' ? 'Trainers — the PT sessions they held' : 'Members — RFID entries and exits' ?> · <?= jcE($branchName) ?> · <?= jcE($rangeLabel) ?></p>
        </div>
        <div class="jc-page-actions">
            <a class="jc-btn jc-btn--secondary" data-jc-part="export" href="<?= jcE($exportUrl) ?>" title="Download this view as an Excel workbook — a summary with charts, and every row behind it"><i class="fa-solid fa-file-excel" aria-hidden="true"></i>Export to Excel</a>
            <button type="button" class="jc-btn jc-btn--secondary" onclick="window.print()"><i class="fa-solid fa-print" aria-hidden="true"></i>Print</button>
            <a class="jc-btn jc-btn--primary" href="upload_attendance.php" data-jc-nav><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload CSV</a>
        </div>
    </div>

    <nav class="jc-tabbar rp-no-print" role="tablist" aria-label="Whose attendance" data-jc-part="tabs">
        <a class="jc-tabbar-item" role="tab" href="<?= jcE($tabUrl('members')) ?>" data-jc-nav aria-selected="<?= $view === 'members' ? 'true' : 'false' ?>"><i class="fa-solid fa-users" aria-hidden="true"></i> Members</a>
        <a class="jc-tabbar-item" role="tab" href="<?= jcE($tabUrl('trainers')) ?>" data-jc-nav aria-selected="<?= $view === 'trainers' ? 'true' : 'false' ?>"><i class="fa-solid fa-user-tie" aria-hidden="true"></i> Trainers</a>
    </nav>

    <?= $periodBar ?>

    <div class="jc-stat-grid jc-stat-grid--5 rp-no-print" data-jc-part="stats">
    <?php if ($view === 'members'): ?>
        <?= jcStat(['icon' => 'fa-clipboard-check', 'label' => 'Total taps', 'value' => number_format((int)$sum['taps']), 'variant' => 'neutral', 'sub' => 'Entries and exits']) ?>
        <?= jcStat(['icon' => 'fa-right-to-bracket', 'label' => 'Check-ins', 'value' => number_format((int)$sum['entries']), 'variant' => 'info', 'sub' => 'Granted entries',
                    'href' => $viewUrl(['access_type' => 'Entry', 'status' => 'Granted', 'q' => null, 'page' => null]), 'attrs' => 'data-jc-nav']) ?>
        <?= jcStat(['icon' => 'fa-users', 'label' => 'Unique members', 'value' => number_format((int)$sum['uniq']), 'variant' => 'success',
                    'sub' => $top && $top['member_name'] ? 'Most active: ' . $plain($top['member_name']) . ' · ' . (int)$top['visits'] . ' visit' . ((int)$top['visits'] === 1 ? '' : 's') : 'No check-ins in this period']) ?>
        <?= jcStat(['icon' => 'fa-right-from-bracket', 'label' => 'Exits', 'value' => number_format((int)$sum['exits']), 'variant' => 'neutral', 'sub' => 'Tapped out',
                    'href' => $viewUrl(['access_type' => 'Exit', 'status' => null, 'q' => null, 'page' => null]), 'attrs' => 'data-jc-nav']) ?>
        <?= jcStat(['icon' => 'fa-circle-xmark', 'label' => 'Denied', 'value' => number_format((int)$sum['denied']), 'variant' => (int)$sum['denied'] > 0 ? 'brand' : 'neutral', 'sub' => 'Refused at the gate',
                    'href' => $viewUrl(['status' => 'Denied', 'access_type' => null, 'q' => null, 'page' => null]), 'attrs' => 'data-jc-nav']) ?>
    <?php else: ?>
        <?= jcStat(['icon' => 'fa-calendar-check', 'label' => 'Sessions', 'value' => number_format((int)$sum['total']), 'variant' => 'info',
                    'sub' => number_format((int)$sum['on_duty']) . ' trainer' . ((int)$sum['on_duty'] === 1 ? '' : 's') . ' on duty' . ((int)$sum['upcoming'] ? ' · ' . number_format((int)$sum['upcoming']) . ' upcoming' : '')]) ?>
        <?= jcStat(['icon' => 'fa-circle-check', 'label' => 'Attended', 'value' => number_format((int)$sum['attended']), 'variant' => 'success', 'sub' => 'Trainer and member both there']) ?>
        <?= jcStat(['icon' => 'fa-user-xmark', 'label' => 'Member no-shows', 'value' => number_format((int)$sum['no_show']), 'variant' => (int)$sum['no_show'] ? 'warning' : 'neutral', 'sub' => 'The member didn\'t come',
                    'href' => $viewUrl(['show' => 'noshow', 'page' => null]), 'attrs' => 'data-jc-nav']) ?>
        <?= jcStat(['icon' => 'fa-ban', 'label' => 'Cancelled', 'value' => number_format((int)$sum['cancelled']), 'variant' => 'neutral', 'sub' => 'Called off before the time']) ?>
        <?= jcStat(['icon' => 'fa-clock-rotate-left', 'label' => 'Not recorded', 'value' => number_format((int)$sum['unrecorded']), 'variant' => (int)$sum['unrecorded'] ? 'brand' : 'neutral',
                    'sub' => (int)$sum['unrecorded'] ? 'Past sessions still open' : 'Every past session is closed', 'href' => $viewUrl(['show' => 'unrecorded', 'page' => null]), 'attrs' => 'data-jc-nav']) ?>
    <?php endif; ?>
    </div>

    <div data-jc-part="summary"><?php if ($view === 'trainers' && $byTrainer): ?>
    <section class="jc-card jc-table-card att-by-trainer">
        <div class="jc-table-toolbar"><div class="jc-table-heading"><h3 class="jc-table-title">By trainer</h3><span class="jc-table-count"><?= number_format(count($byTrainer)) ?> trainer<?= count($byTrainer) === 1 ? '' : 's' ?></span></div></div>
        <div class="jc-table-wrap">
            <table class="jc-table jc-table--fixed" style="--jc-table-min: 840px">
                <thead><tr>
                    <th style="width:100%">Trainer</th><th class="jc-num" style="width:120px">Days on duty</th><th class="jc-num" style="width:100px">Sessions</th>
                    <th class="jc-num" style="width:104px">Attended</th><th class="jc-num" style="width:104px">No-shows</th><th class="jc-num" style="width:108px">Cancelled</th>
                    <th class="jc-num" style="width:128px">Not recorded</th><th data-priority="mid" style="width:160px">Earliest – latest</th>
                </tr></thead>
                <tbody>
                <?php foreach ($byTrainer as $r): ?>
                    <tr>
                        <td><a class="jc-cell-name att-link" href="<?= jcE($viewUrl(['trainer' => (int)$r['trainer_id'], 'page' => null])) ?>" data-jc-nav title="Show only <?= $dx($r['trainer_name']) ?>'s days"><?= $dx($r['trainer_name']) ?></a><?= (int)$r['is_active'] ? '' : ' <span class="jc-text-muted">(inactive)</span>' ?></td>
                        <td class="jc-num"><?= number_format((int)$r['days']) ?></td>
                        <td class="jc-num"><?= number_format((int)$r['total']) ?></td>
                        <td class="jc-num"><strong><?= number_format((int)$r['attended']) ?></strong></td>
                        <td class="jc-num"><?= (int)$r['no_show'] ? '<span class="att-warn">' . number_format((int)$r['no_show']) . '</span>' : '0' ?></td>
                        <td class="jc-num"><?= number_format((int)$r['cancelled']) ?></td>
                        <td class="jc-num"><?= (int)$r['unrecorded'] ? '<span class="att-bad">' . number_format((int)$r['unrecorded']) . '</span>' : '0' ?></td>
                        <td data-priority="mid"><?= $r['first_start'] ? jcE($hm($r['first_start']) . ' – ' . $hm($r['last_end'])) : '<span class="jc-text-muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?></div>

    <section class="jc-card jc-table-card">
        <?php if ($view === 'members'): ?>
        <?= jcTableToolbar(['title' => 'Attendance records', 'count' => $total_logs, 'noun' => 'record', 'server' => true, 'q' => $member_search, 'view' => 'members',
                            'placeholder' => 'Name, code or RFID…', 'filters' => $tableFilters, 'keep' => ['range', 'date_from', 'date_to']]) ?>
        <?php else: ?>
        <?= jcTableToolbar(['title' => 'Trainer attendance by day', 'count' => $total_logs, 'noun' => 'day', 'server' => true, 'q' => $q, 'view' => 'trainers',
                            'placeholder' => 'Trainer name…', 'filters' => $tableFilters, 'keep' => ['view', 'range', 'date_from', 'date_to']]) ?>
        <?php endif; ?>
        <div class="jc-table-wrap" data-jc-part="table">
        <?php if ($view === 'members'): ?>
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): px = set size, % = share of the rest */ ?>
            <table class="jc-table jc-table--fixed" style="--jc-table-min: 820px">
                <thead><tr>
                    <th class="jc-col-date">Date &amp; time</th><th style="width:100%">Member</th><th style="width:96px">Type</th><th style="width:116px">Status</th>
                    <th data-priority="mid" style="width:200px">RFID</th><th style="width:70%">Reason</th>
                </tr></thead>
                <tbody>
                <?php if (!$attendance):
                    echo jcEmptyRow(6, 'No records found', $filtered ? 'Try a different search or filter.' : 'No RFID taps in ' . $rangeLabel . '.', 'fa-clipboard-check',
                        $filtered ? '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' . jcE($viewUrl(['q' => null, 'status' => null, 'access_type' => null, 'page' => null])) . '" data-jc-nav>Clear filters</a>'
                                  : ($range !== 'all' ? '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' . jcE($viewUrl(['range' => 'all', 'date_from' => null, 'date_to' => null, 'page' => null])) . '" data-jc-nav>Show all time</a>' : ''));
                else: foreach ($attendance as $log): ?>
                    <tr>
                        <td><div><?= jcE(jcDate($log['access_time'])) ?></div><div class="jc-cell-sub"><?= jcE(jcTime($log['access_time'])) ?></div></td>
                        <td><?php if ($log['member_name']): ?><div class="jc-cell-primary"><span class="jc-avatar"><?= jcE(jcInitials($log['member_name'])) ?></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= $dx($log['member_name']) ?></div><div class="jc-cell-sub"><?= jcE($log['member_code'] ?: '—') ?></div></div></div>
                            <?php else: ?><div class="jc-cell-text"><div class="jc-text-muted">Unknown card</div><div class="jc-cell-sub">Not linked to a member</div></div><?php endif; ?></td>
                        <td><span class="jc-badge jc-badge--<?= $log['access_type'] === 'Entry' ? 'info' : 'neutral' ?> jc-badge--nodot"><?= jcE($log['access_type']) ?></span></td>
                        <td><?= jcStatusBadge($log['status']) ?></td>
                        <td data-priority="mid"><?= !empty($log['rfid_used']) ? jcE($log['rfid_used']) : '<span class="jc-text-muted">—</span>' ?></td>
                        <td><?= $log['reason_denied'] ? '<span title="' . jcE($log['reason_denied']) . '">' . jcE($log['reason_denied']) . '</span>' : '<span class="jc-text-muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        <?php else: ?>
            <table class="jc-table jc-table--fixed" style="--jc-table-min: 960px">
                <thead><tr>
                    <?= jcSortTh('Date', 'date', $attP, 'jc-col-date') ?>
                    <?= jcSortTh('Trainer', 'trainer', $attP, '', 'style="width:100%"') ?>
                    <th style="width:170px">On duty</th>
                    <?= jcSortTh('Sessions', 'sessions', $attP, '', 'style="width:150px"') ?>
                    <th class="jc-num" style="width:104px">No-shows</th><th class="jc-num" data-priority="mid" style="width:108px">Cancelled</th>
                    <th class="jc-num" style="width:128px">Not recorded</th><th class="jc-num" data-priority="low" style="width:104px">Members</th>
                    <th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody>
                <?php if (!$days):
                    echo jcEmptyRow(9, $filtered ? 'No days match' : 'No sessions in this period', $filtered ? 'Try another trainer or filter.' : 'Trainers who held PT sessions in ' . $rangeLabel . ' show here.', 'fa-user-tie',
                        $filtered ? '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' . jcE($viewUrl(['q' => null, 'trainer' => null, 'show' => null, 'page' => null])) . '" data-jc-nav>Clear filters</a>'
                                  : ($range !== 'all' ? '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' . jcE($viewUrl(['range' => 'all', 'date_from' => null, 'date_to' => null, 'page' => null])) . '" data-jc-nav>Show all time</a>' : ''));
                else: foreach ($days as $r):
                    $tot = (int)$r['total']; $att = (int)$r['attended']; ?>
                    <tr>
                        <td><div><?= jcE(jcDate($r['session_date'])) ?></div><div class="jc-cell-sub"><?= jcE(date('l', strtotime($r['session_date']))) ?></div></td>
                        <td><div class="jc-cell-primary"><span class="jc-avatar"><?= jcE(jcInitials($plain($r['trainer_name']))) ?></span><div class="jc-cell-text"><div class="jc-cell-name"><?= $dx($r['trainer_name']) ?></div>
                            <div class="jc-cell-sub"><?= number_format((int)$r['members']) ?> member<?= (int)$r['members'] === 1 ? '' : 's' ?></div></div></div></td>
                        <td><?= $r['first_start'] ? jcE($hm($r['first_start']) . ' – ' . $hm($r['last_end'])) : '<span class="jc-text-muted">All cancelled</span>' ?></td>
                        <td><div class="att-ratio"><strong><?= $att ?></strong> attended <span class="jc-text-muted">of <?= $tot ?></span></div>
                            <?php if ((int)$r['upcoming']): ?><div class="jc-cell-sub"><?= (int)$r['upcoming'] ?> still to come</div><?php endif; ?></td>
                        <td class="jc-num"><?= (int)$r['no_show'] ? '<span class="att-warn">' . (int)$r['no_show'] . '</span>' : '0' ?></td>
                        <td class="jc-num" data-priority="mid"><?= (int)$r['cancelled'] ?></td>
                        <td class="jc-num"><?= (int)$r['unrecorded'] ? '<span class="att-bad" title="The session time passed but the trainer hasn\'t recorded it">' . (int)$r['unrecorded'] . '</span>' : '0' ?></td>
                        <td class="jc-num" data-priority="low"><?= (int)$r['members'] ?></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?= jcIconBtn('fa-list-check', 'View sessions', 'data-att-day="' . jcE($r['session_date']) . '" data-att-trainer="' . (int)$r['trainer_id'] . '" data-att-name="' . $dx($r['trainer_name']) . '"') ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        <?php endif; ?>
        </div>
        <?= jcPagination($total_logs, $attP, 'data-jc-part="footer"') ?>
    </section>
</div>

<style>
#attRoot .att-by-trainer { margin-bottom: 0; }
#attRoot .att-link { color: var(--jc-text); text-decoration: none; }
#attRoot .att-link:hover { color: var(--jc-brand-text); text-decoration: underline; }
#attRoot .att-warn { color: var(--jc-warning-text); font-weight: 700; }
#attRoot .att-bad { color: var(--jc-brand-text); font-weight: 700; }
#attRoot .att-ratio { font-variant-numeric: tabular-nums; }
.att-day-table td, .att-day-table th { vertical-align: middle; }
.att-day-gate { display: inline-flex; align-items: center; gap: 6px; font-size: var(--jc-fs-sm); }
.att-day-gate.is-none { color: var(--jc-muted); }
</style>
<script>
// "View sessions": one trainer's sessions that day, with whether each member tapped in at the gate.
// Delegated on the page root (live swaps keep it); the dialog is built once and reused.
(function () {
    var root = document.getElementById('attRoot');
    if (!root || root._attBound) return;
    root._attBound = true;
    function dialog() {
        var el = document.getElementById('attDayModal');
        if (el) return el;
        el = document.createElement('div');
        el.className = 'modal fade'; el.id = 'attDayModal'; el.tabIndex = -1;
        el.setAttribute('aria-hidden', 'true'); el.setAttribute('aria-labelledby', 'attDayTitle');
        el.innerHTML = '<div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable"><div class="modal-content jc-modal">'
            + '<div class="jc-modal-header"><h2 class="jc-modal-title" id="attDayTitle">Sessions</h2>'
            + '<button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>'
            + '<div class="jc-modal-body" id="attDayBody"></div>'
            + '<div class="jc-modal-footer"><button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button></div></div></div>';
        document.body.appendChild(el);
        return el;
    }
    function rows(d) {
        if (!d.sessions.length) return '<p class="jc-text-muted">No sessions that day.</p>';
        var done = d.sessions.filter(function (s) { return s.result === 'Attended'; }).length;
        return '<p class="jc-help" style="margin:0 0 12px">' + done + ' of ' + d.sessions.length + ' attended · "At the gate" = the member\'s first check-in that day.</p>'
            + '<div class="jc-table-wrap"><table class="jc-table att-day-table"><thead><tr><th>Time</th><th>Member</th><th>Result</th><th>At the gate</th></tr></thead><tbody>'
            + d.sessions.map(function (s) {
                var gate = s.gateIn ? '<span class="att-day-gate"><i class="fa-solid fa-door-open" aria-hidden="true"></i>In ' + jcEsc(s.gateIn) + (s.gateOut ? ' · out ' + jcEsc(s.gateOut) : '') + '</span>'
                                    : '<span class="att-day-gate is-none"><i class="fa-solid fa-minus" aria-hidden="true"></i>No check-in</span>';
                return '<tr><td><strong>' + jcEsc(s.start) + '</strong><div class="jc-cell-sub">to ' + jcEsc(s.end) + '</div></td>'
                     + '<td><div class="jc-cell-name">' + jcEsc(s.member) + '</div><div class="jc-cell-sub">' + jcEsc(s.code || '') + (s.type ? ' · ' + jcEsc(s.type) : '') + '</div></td>'
                     + '<td><span class="jc-badge jc-badge--' + jcEsc(s.badge) + '">' + jcEsc(s.result) + '</span>' + (s.why ? '<div class="jc-cell-sub">' + jcEsc(s.why) + '</div>' : '') + '</td>'
                     + '<td>' + gate + '</td></tr>';
            }).join('') + '</tbody></table></div>';
    }
    root.addEventListener('click', function (e) {
        var b = e.target.closest('[data-att-day]'); if (!b) return;
        var el = dialog(), body = el.querySelector('#attDayBody'), day = b.getAttribute('data-att-day');
        el.querySelector('#attDayTitle').textContent = b.getAttribute('data-att-name') + ' · ' + (window.jcFormat ? jcFormat.date(day) : day);
        body.innerHTML = '<div class="jc-loading jc-loading--block"><span class="jc-spinner" aria-hidden="true"></span>Loading sessions…</div>';
        bootstrap.Modal.getOrCreateInstance(el).show();
        fetch('attendance.php?ajax=day&trainer=' + encodeURIComponent(b.getAttribute('data-att-trainer')) + '&date=' + encodeURIComponent(day), { credentials: 'same-origin' })
            .then(function (r) { if (r.redirected) { if (window.jcSessionExpired) jcSessionExpired(r.url); throw new Error('expired'); } return r.json(); })
            .then(function (d) { body.innerHTML = d.success ? rows(d) : '<p class="jc-text-muted">' + jcEsc(d.message || 'Could not load the sessions.') + '</p>'; })
            .catch(function (err) { if (err.message !== 'expired') body.innerHTML = '<p class="jc-text-muted">Could not load the sessions. Check your connection.</p>'; });
    });
})();
</script>
