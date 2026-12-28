<?php
// ============================================
// TRAINER - MY SESSIONS
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/SessionService.php';

$auth->requireRole(['trainer']);

$user_id = $_SESSION['user_id'];
$db      = Database::getInstance();
$sessionService = new SessionService();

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

$message = $error = '';

// -------------------------------------------------------
// Mark session as No-Show
// -------------------------------------------------------
if (isset($_GET['noshow']) && is_numeric($_GET['noshow'])) {
    $sid = (int)$_GET['noshow'];
    $result = $sessionService->markNoShow($sid, ['trainer_id' => $trainer_id]);
    if ($result['success']) {
        $message = $result['message'];
    } else {
        $error = $result['message'];
    }
}

// -------------------------------------------------------
// Cancel session (POST)
// -------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_session'])) {
    $is_cancel_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
                      strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $result = ['success' => false, 'message' => 'Invalid or expired security token. Please refresh the page and try again.'];
    } else {
        $sid    = (int)$_POST['session_id'];
        $reason = sanitize($_POST['cancel_reason'] ?? '');
        $result = $sessionService->cancelSession($sid, ['trainer_id' => $trainer_id], $reason);
    }

    // The form is always submitted via fetch() (see submitCancelForm() below),
    // never as a plain browser POST, so it always sends this header — the
    // $message/$error fallback below only matters if JS is unavailable.
    if ($is_cancel_ajax) {
        header('Content-Type: application/json');
        echo json_encode($result);
        exit();
    }

    if ($result['success']) {
        $message = $result['message'];
    } else {
        $error = $result['message'];
    }
}

// -------------------------------------------------------
// Filters
// -------------------------------------------------------
$date_from     = $_GET['date_from']  ?? date('Y-m-01');
$date_to       = $_GET['date_to']    ?? date('Y-m-t');
$filter_status = $_GET['status']     ?? '';
$member_search = isset($_GET['member']) ? sanitize($_GET['member']) : '';
$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 10;
$offset = ($page - 1) * $limit;

$where  = "WHERE s.trainer_id = :tid AND s.session_date BETWEEN :df AND :dt";
$params = [':tid' => $trainer_id, ':df' => $date_from, ':dt' => $date_to];

if ($filter_status) {
    $where .= " AND s.status = :st";
    $params[':st'] = $filter_status;
}
if ($member_search) {
    // Match full name OR first name OR last name OR member code
    $where .= " AND (CONCAT(u.first_name,' ',u.last_name) LIKE :ms OR u.first_name LIKE :ms2 OR u.last_name LIKE :ms3 OR m.member_code LIKE :ms4)";
    $params[':ms']  = "%$member_search%";
    $params[':ms2'] = "%$member_search%";
    $params[':ms3'] = "%$member_search%";
    $params[':ms4'] = "%$member_search%";
}

// Member list for quick-filter pills / dropdown
$member_list = $db->query("
    SELECT m.member_id, CONCAT(u.first_name, ' ', u.last_name) AS full_name, m.member_code
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    WHERE m.primary_trainer_id = :tid
    ORDER BY u.first_name, u.last_name
")->bind(':tid', $trainer_id)->resultSet();

$totalQ = $db->query("SELECT COUNT(*) as c FROM sessions s
    JOIN members m ON s.member_id=m.member_id
    JOIN users u ON m.user_id=u.user_id
    $where");
foreach ($params as $k => $v) $totalQ->bind($k, $v);
$total       = $totalQ->single()['c'];
$total_pages = ceil($total / $limit);

$filter_routine = $_GET['routine'] ?? '';
if ($filter_routine === 'has') {
    $where .= " AND s.workout_day_id IS NOT NULL";
} elseif ($filter_routine === 'none') {
    $where .= " AND s.workout_day_id IS NULL";
}

$sessQ = $db->query("SELECT s.*, CONCAT(u.first_name,' ',u.last_name) as member_name, m.member_code,
    s.workout_day_id, wd.focus_area,
    (SELECT COUNT(*) FROM workout_programs WHERE member_id = s.member_id AND is_active = 1) as has_active_program
    FROM sessions s
    JOIN members m ON s.member_id=m.member_id
    JOIN users u ON m.user_id=u.user_id
    LEFT JOIN workout_days wd ON s.workout_day_id = wd.day_id
    $where
    ORDER BY s.session_date DESC, s.start_time DESC
    LIMIT :off, :lim");
foreach ($params as $k => $v) $sessQ->bind($k, $v);
$sessQ->bind(':off', $offset, PDO::PARAM_INT);
$sessQ->bind(':lim', $limit,  PDO::PARAM_INT);
$sessions = $sessQ->resultSet();

// Monthly summary
$summary = $db->query("SELECT
    COUNT(*) as total,
    COUNT(CASE WHEN status='Completed'                    THEN 1 END) as completed,
    COUNT(CASE WHEN status IN('Scheduled','Confirmed')   THEN 1 END) as upcoming,
    COUNT(CASE WHEN status='Cancelled'                   THEN 1 END) as cancelled,
    COUNT(CASE WHEN status='No-Show'                     THEN 1 END) as noshow
    FROM sessions
    WHERE trainer_id=:tid AND session_date BETWEEN :df AND :dt")
    ->bind(':tid', $trainer_id)
    ->bind(':df',  $date_from)
    ->bind(':dt',  $date_to)
    ->single();

$query_params = http_build_query([
    'date_from' => $date_from, 'date_to' => $date_to,
    'status' => $filter_status, 'member' => $member_search
]);

// Today's sessions — for the quick panel
$today_panel = $db->query("
    SELECT s.session_id, s.start_time, s.end_time, s.status,
           s.workout_day_id, s.member_id,
           CONCAT(u.first_name, ' ', u.last_name) as member_name,
           m.member_code,
           wd.focus_area,
           (SELECT COUNT(*) FROM workout_programs wp
            WHERE wp.member_id = s.member_id AND wp.is_active = 1) as has_active_program
    FROM sessions s
    JOIN members m ON s.member_id = m.member_id
    JOIN users u   ON m.user_id   = u.user_id
    LEFT JOIN workout_days wd ON s.workout_day_id = wd.day_id
    WHERE s.trainer_id = :tid
      AND s.session_date = CURDATE()
      AND s.status NOT IN ('Cancelled')
    ORDER BY s.start_time ASC
")->bind(':tid', $trainer_id)->resultSet();
?>
<!-- Page Title -->
<div class="page-title">
    <h2><i class="fas fa-calendar-check"></i> My Sessions</h2>
    <p>Track and manage your training sessions</p>
</div>

<?php if ($message): ?>
<div class="alert alert-success">
    <i class="fas fa-check-circle"></i><?= htmlspecialchars($message) ?>
</div>
<?php endif; ?>
<?php if ($error): ?>
<div class="alert alert-danger">
    <i class="fas fa-exclamation-circle"></i><?= htmlspecialchars($error) ?>
</div>
<?php endif; ?>

<!-- Summary Stats -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="d-flex justify-content-between align-items-start">
            <div><div class="stat-label">Total</div><div class="stat-value"><?= $summary['total'] ?></div></div>
            <div class="stat-icon"><i class="fas fa-calendar"></i></div>
        </div>
        <div class="stat-footer">In selected range</div>
    </div>
    <div class="stat-card">
        <div class="d-flex justify-content-between align-items-start">
            <div><div class="stat-label">Completed</div><div class="stat-value"><?= $summary['completed'] ?></div></div>
            <div class="stat-icon" style="color:#198754"><i class="fas fa-check-circle"></i></div>
        </div>
        <div class="stat-footer">Done</div>
    </div>
    <div class="stat-card">
        <div class="d-flex justify-content-between align-items-start">
            <div><div class="stat-label">Upcoming</div><div class="stat-value"><?= $summary['upcoming'] ?></div></div>
            <div class="stat-icon" style="color:#0dcaf0"><i class="fas fa-clock"></i></div>
        </div>
        <div class="stat-footer">Scheduled / Confirmed</div>
    </div>
    <div class="stat-card">
        <div class="d-flex justify-content-between align-items-start">
            <div><div class="stat-label">No-Shows</div><div class="stat-value"><?= $summary['noshow'] ?></div></div>
            <div class="stat-icon" style="color:#dc3545"><i class="fas fa-user-slash"></i></div>
        </div>
        <div class="stat-footer">Member didn't attend</div>
    </div>
</div>

<!-- Filters -->
<div class="card mb-4">
    <div class="card-body" style="padding:16px 22px">
        <div class="row g-2 align-items-end">
            <div class="col-md-2">
                <label style="font-size:12px;color:var(--text-muted);font-weight:600">From</label>
                <input type="date" class="form-control" id="f_date_from" value="<?= $date_from ?>"
                       onchange="applySessionFilters()">
            </div>
            <div class="col-md-2">
                <label style="font-size:12px;color:var(--text-muted);font-weight:600">To</label>
                <input type="date" class="form-control" id="f_date_to" value="<?= $date_to ?>"
                       onchange="applySessionFilters()">
            </div>
            <div class="col-md-3">
                <label style="font-size:12px;color:var(--text-muted);font-weight:600">Member</label>
                <div class="input-group">
                    <span class="input-group-text bg-transparent border-end-0">
                        <i class="fas fa-search text-muted"></i>
                    </span>
                    <input type="text" class="form-control border-start-0 ps-0" id="f_member"
                           placeholder="Search name or code…"
                           value="<?= htmlspecialchars($member_search) ?>"
                           autocomplete="off"
                           oninput="debouncedFilter()"
                           onkeydown="if(event.key==='Enter') applySessionFilters()">
                    <?php if ($member_search): ?>
                    <button class="input-group-text bg-transparent border-start-0" onclick="clearMemberFilter()" title="Clear"
                            style="cursor:pointer;color:var(--text-muted);font-size:14px;">×</button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-md-2">
                <label style="font-size:12px;color:var(--text-muted);font-weight:600">Status</label>
                <select class="form-select" id="f_status" onchange="applySessionFilters()">
                    <option value="">All</option>
                    <?php foreach (['Scheduled','Confirmed','Completed','Cancelled','No-Show','Rescheduled'] as $st): ?>
                    <option value="<?= $st ?>" <?= $filter_status === $st ? 'selected' : '' ?>><?= $st ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-1">
                <label style="font-size:12px;color:var(--text-muted);font-weight:600">Routine</label>
                <select class="form-select" id="f_routine" onchange="applySessionFilters()">
                    <option value="" <?= $filter_routine === '' ? 'selected' : '' ?>>All</option>
                    <option value="has" <?= $filter_routine === 'has' ? 'selected' : '' ?>>Has</option>
                    <option value="none" <?= $filter_routine === 'none' ? 'selected' : '' ?>>None</option>
                </select>
            </div>
            <div class="col-auto d-flex gap-2">
                <button class="btn btn-danger" onclick="applySessionFilters()">
                    <i class="fas fa-search me-1"></i>Filter
                </button>
                <button class="btn btn-outline-secondary" onclick="resetSessionFilters()">
                    <i class="fas fa-undo me-1"></i>Reset
                </button>
            </div>
        </div>

        <!-- Quick-filter member pills -->
        <?php if (!empty($member_list)): ?>
        <div class="mt-3" style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
            <span style="font-size:11px;color:var(--text-muted);font-weight:600;text-transform:uppercase;letter-spacing:.04em;white-space:nowrap;">
                Quick filter:
            </span>
            <button onclick="filterByMember('')"
                    style="font-size:11px;padding:3px 12px;border-radius:20px;cursor:pointer;border:1px solid <?= !$member_search ? '#dc3545' : 'var(--border)' ?>;
                           background:<?= !$member_search ? '#dc3545' : 'var(--surface)' ?>;
                           color:<?= !$member_search ? '#fff' : 'var(--text-muted)' ?>;
                           font-weight:<?= !$member_search ? '700' : '500' ?>;">
                All
            </button>
            <?php foreach ($member_list as $ml): ?>
            <?php $isActive = ($member_search === $ml['full_name']); ?>
            <button onclick="filterByMember('<?= addslashes(htmlspecialchars($ml['full_name'])) ?>')"
                    title="<?= htmlspecialchars($ml['member_code']) ?>"
                    style="font-size:11px;padding:3px 12px;border-radius:20px;cursor:pointer;border:1px solid <?= $isActive ? '#dc3545' : 'var(--border)' ?>;
                           background:<?= $isActive ? '#dc3545' : 'var(--surface)' ?>;
                           color:<?= $isActive ? '#fff' : 'var(--text-muted)' ?>;
                           font-weight:<?= $isActive ? '700' : '500' ?>;">
                <?= htmlspecialchars($ml['full_name']) ?>
            </button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($today_panel)): ?>
<!-- Today's Quick Panel -->
<div class="card mb-4" id="todayPanel">
    <div class="card-header">
        <div class="card-header-title">
            <i class="fas fa-bolt text-danger"></i>
            Today's Sessions
            <span style="font-size:11px;font-weight:500;padding:2px 8px;border-radius:20px;background:var(--red-soft);color:var(--red);border:1px solid var(--red-mid);">
                <?= date('l, M j') ?>
            </span>
        </div>
        <button onclick="document.getElementById('todayPanel').style.display='none';"
                style="background:none;border:none;color:var(--text-muted);font-size:12px;cursor:pointer;padding:4px 8px;border-radius:6px;"
                title="Dismiss">
            <i class="fas fa-times"></i> Hide
        </button>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover" style="margin:0">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Member</th>
                        <th>Focus / Routine</th>
                        <th>Status</th>
                        <th>Quick Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($today_panel as $t): ?>
                    <tr>
                        <td style="font-size:12px;font-variant-numeric:tabular-nums;color:var(--text-muted);white-space:nowrap;">
                            <?= date('h:i A', strtotime($t['start_time'])) ?>
                            <span style="color:var(--text-light)">–</span>
                            <?= date('h:i A', strtotime($t['end_time'])) ?>
                        </td>
                        <td>
                            <div style="font-weight:600;font-size:13px"><?= htmlspecialchars($t['member_name']) ?></div>
                            <small style="color:var(--text-muted)"><?= htmlspecialchars($t['member_code']) ?></small>
                        </td>
                        <td style="font-size:12px;">
                            <?php if (!empty($t['workout_day_id'])): ?>
                                <span style="display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;background:#d1fae5;color:#065f46;">
                                    🏋️ <?= htmlspecialchars($t['focus_area'] ?? 'Routine') ?>
                                </span>
                            <?php elseif ($t['has_active_program'] > 0): ?>
                                <span style="display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;background:#fef9c3;color:#854d0e;">
                                    ⚠️ Pick Day
                                </span>
                            <?php else: ?>
                                <span style="font-size:11px;color:var(--text-light);">No Routine</span>
                            <?php endif; ?>
                        </td>
                        <td><?= getStatusBadge($t['status']) ?></td>
                        <td>
                            <?php if (in_array($t['status'], ['Scheduled', 'Confirmed'])): ?>
                                <?php if (!empty($t['workout_day_id'])): ?>
                                    <a href="#"
                                       onclick="loadContent('record_session.php?session_id=<?= $t['session_id'] ?>', 'Record Session'); return false;"
                                       style="display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;font-size:11px;font-weight:600;background:var(--success-soft);color:var(--success);text-decoration:none;border:1px solid #bbf7d0;">
                                        <i class="fas fa-clipboard-list"></i> Record
                                    </a>
                                <?php elseif ($t['has_active_program'] > 0): ?>
                                    <a href="#"
                                       onclick="loadContent('record_session.php?session_id=<?= $t['session_id'] ?>', 'Record Session'); return false;"
                                       style="display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;font-size:11px;font-weight:600;background:var(--warning-soft);color:#92400e;text-decoration:none;border:1px solid #fed7aa;">
                                        <i class="fas fa-clipboard-list"></i> Record (Pick Day)
                                    </a>
                                <?php else: ?>
                                    <a href="#"
                                       onclick="loadContent('create_routine.php?member_id=<?= $t['member_id'] ?>', 'Create Routine'); return false;"
                                       style="display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;font-size:11px;font-weight:600;background:var(--red-soft);color:var(--red);text-decoration:none;border:1px solid var(--red-mid);">
                                        <i class="fas fa-plus"></i> Assign Routine
                                    </a>
                                <?php endif; ?>
                                <a href="#"
                                   onclick="confirmNoShow(<?= $t['session_id'] ?>, '<?= addslashes(htmlspecialchars($t['member_name'])) ?>'); return false;"
                                   class="btn btn-sm btn-outline-secondary"
                                   style="font-size:11px;padding:4px 8px;margin-left:4px;"
                                   title="Mark as No-Show">
                                    <i class="fas fa-user-slash"></i>
                                </a>
                            <?php elseif ($t['status'] === 'Completed'): ?>
                                <span style="font-size:11px;color:var(--success);font-weight:600;">
                                    <i class="fas fa-check-circle"></i> Completed
                                </span>
                            <?php elseif ($t['status'] === 'No-Show'): ?>
                                <span style="font-size:11px;color:var(--text-muted);">
                                    <i class="fas fa-user-slash"></i> No-Show
                                </span>
                            <?php else: ?>
                                <span style="font-size:11px;color:var(--text-muted);">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Sessions Table -->
<div class="card">
    <div class="card-header">
        <div class="card-header-title" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <i class="fas fa-list"></i> Sessions
            <span style="font-size:11px;font-weight:500;padding:2px 9px;border-radius:20px;background:var(--red-soft);color:var(--red);border:1px solid var(--red-mid)">
                <?= $total ?> total
            </span>
            <?php if ($member_search): ?>
            <span style="font-size:11px;font-weight:600;padding:2px 10px;border-radius:20px;background:#dbeafe;color:#1d4ed8;border:1px solid #bfdbfe;display:inline-flex;align-items:center;gap:5px;">
                <i class="fas fa-user" style="font-size:10px;"></i>
                <?= htmlspecialchars($member_search) ?>
                <a href="#" onclick="clearMemberFilter(); return false;"
                   style="color:#1d4ed8;text-decoration:none;font-size:13px;line-height:1;margin-left:2px;"
                   title="Clear filter">×</a>
            </span>
            <?php endif; ?>
        </div>
        <button class="icon-btn" onclick="exportTable()" title="Export to CSV">
            <i class="fas fa-download"></i>
        </button>
    </div>
    <div class="card-body p-0">
        <?php if (count($sessions) > 0): ?>
        <div class="table-responsive">
            <table class="table table-hover" id="sessionsTable">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Time</th>
                        <th>Member</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Notes</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sessions as $s): ?>
                    <tr>
                        <td style="font-size:12px;color:var(--text-muted);white-space:nowrap">
                            <?= date('M d, Y', strtotime($s['session_date'])) ?>
                        </td>
                        <td style="font-size:12px;color:var(--text-muted);font-variant-numeric:tabular-nums;white-space:nowrap">
                            <?= date('h:i A', strtotime($s['start_time'])) ?> –
                            <?= date('h:i A', strtotime($s['end_time'])) ?>
                        </td>
                        <td>
                            <div style="font-weight:600"><?= htmlspecialchars($s['member_name']) ?></div>
                            <small style="color:var(--text-muted)"><?= htmlspecialchars($s['member_code']) ?></small>
                        </td>
                        <td style="font-size:13px;color:var(--text-muted)">
                            <?= htmlspecialchars($s['session_type'] ?? '—') ?>
                            <?php if (!empty($s['workout_day_id'])): ?>
                                <div><span style="font-size:11px;background:#d1fae5;color:#065f46;padding:2px 7px;border-radius:20px;font-weight:600">🏋️ <?= htmlspecialchars($s['focus_area'] ?? 'Routine') ?></span></div>
                            <?php elseif ($s['has_active_program'] > 0): ?>
                                <div><span style="font-size:11px;background:#fef9c3;color:#854d0e;padding:2px 7px;border-radius:20px;font-weight:600">⚠️ Pick Day</span></div>
                            <?php else: ?>
                                <div><span style="font-size:11px;color:var(--text-muted)">No Routine</span></div>
                            <?php endif; ?>
                        </td>
                        <td><?= getStatusBadge($s['status']) ?></td>
                        <td style="font-size:12px;color:var(--text-muted);max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                            <?= htmlspecialchars($s['notes'] ?? '—') ?>
                        </td>
                        <td>
                            <?php if (in_array($s['status'], ['Scheduled', 'Confirmed'])): ?>
                            <div class="d-flex gap-1 flex-wrap align-items-center">

                                <?php if (!empty($s['workout_day_id'])): ?>
                                    <!-- Has a linked workout day: full Record button -->
                                    <a href="#"
                                       onclick="loadContent('record_session.php?session_id=<?= $s['session_id'] ?>', 'Record Session'); return false;"
                                       style="display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:600;background:var(--success-soft);color:var(--success);text-decoration:none;border:1px solid #bbf7d0;"
                                       title="Record this session">
                                        <i class="fas fa-clipboard-list"></i> Record
                                    </a>

                                <?php elseif ($s['has_active_program'] > 0): ?>
                                    <!-- No linked day but member has an active program: trainer must pick a day -->
                                    <a href="#"
                                       onclick="loadContent('record_session.php?session_id=<?= $s['session_id'] ?>', 'Record Session'); return false;"
                                       style="display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:600;background:var(--warning-soft);color:#92400e;text-decoration:none;border:1px solid #fed7aa;"
                                       title="Record — you will need to pick a workout day">
                                        <i class="fas fa-clipboard-list"></i> Record <span style="font-size:10px;">(Pick Day)</span>
                                    </a>

                                <?php else: ?>
                                    <!-- No routine at all: disable Record, show assign-routine shortcut -->
                                    <span class="badge badge-secondary" style="font-size:10px;" title="Member has no active workout routine">No Routine</span>
                                    <a href="#"
                                       onclick="loadContent('create_routine.php?member_id=<?= $s['member_id'] ?>', 'Create Routine'); return false;"
                                       class="btn btn-sm btn-outline-danger"
                                       style="font-size:11px;padding:3px 8px;"
                                       title="Assign a routine to this member first">
                                        <i class="fas fa-plus me-1"></i>Assign Routine
                                    </a>
                                <?php endif; ?>

                                <!-- No-Show -->
                                <a href="#"
                                   onclick="confirmNoShow(<?= $s['session_id'] ?>, '<?= addslashes(htmlspecialchars($s['member_name'])) ?>'); return false;"
                                   class="btn btn-sm btn-outline-secondary"
                                   style="font-size:11px;padding:3px 8px;"
                                   title="Mark as No-Show">
                                    <i class="fas fa-user-slash"></i>
                                </a>

                                <!-- Cancel -->
                                <button class="btn btn-sm btn-outline-danger"
                                        style="font-size:11px;padding:3px 8px;"
                                        title="Cancel Session"
                                        onclick="openCancelModal(<?= $s['session_id'] ?>, '<?= addslashes(htmlspecialchars($s['member_name'])) ?>', '<?= $s['session_date'] ?>')">
                                    <i class="fas fa-times"></i>
                                </button>

                            </div>
                            <?php elseif ($s['status'] === 'Completed'): ?>
                                <span style="font-size:11px;color:#198754"><i class="fas fa-check-circle"></i> Done</span>
                            <?php elseif ($s['status'] === 'No-Show'): ?>
                                <span style="font-size:11px;color:var(--text-muted)"><i class="fas fa-user-slash"></i> No-Show</span>
                            <?php else: ?>
                                <span style="font-size:11px;color:var(--text-muted)">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <?php if ($total_pages > 1): ?>
        <div style="padding:14px 22px;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
            <div style="font-size:12px;color:var(--text-muted)">
                Showing <strong><?= (($page-1)*$limit)+1 ?>–<?= min($page*$limit,$total) ?></strong>
                of <strong><?= $total ?></strong> &nbsp;·&nbsp; Page <?= $page ?> of <?= $total_pages ?>
            </div>
            <nav>
                <ul class="pagination mb-0" style="gap:3px;">
                    <li class="page-item <?= $page<=1?'disabled':'' ?>">
                        <a class="page-link" href="#" onclick="goToPage(1);return false;" title="First"><i class="fas fa-angle-double-left"></i></a>
                    </li>
                    <li class="page-item <?= $page<=1?'disabled':'' ?>">
                        <a class="page-link" href="#" onclick="goToPage(<?= $page-1 ?>);return false;"><i class="fas fa-angle-left"></i></a>
                    </li>
                    <?php
                    $pStart = max(1, $page-2); $pEnd = min($total_pages, $page+2);
                    if ($pStart>1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif;
                    for ($i=$pStart;$i<=$pEnd;$i++): ?>
                    <li class="page-item <?= $i===$page?'active':'' ?>">
                        <a class="page-link" href="#" onclick="goToPage(<?= $i ?>);return false;"
                           style="<?= $i===$page?'font-weight:700;':'' ?>"><?= $i ?></a>
                    </li>
                    <?php endfor;
                    if ($pEnd<$total_pages): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                    <li class="page-item <?= $page>=$total_pages?'disabled':'' ?>">
                        <a class="page-link" href="#" onclick="goToPage(<?= $page+1 ?>);return false;"><i class="fas fa-angle-right"></i></a>
                    </li>
                    <li class="page-item <?= $page>=$total_pages?'disabled':'' ?>">
                        <a class="page-link" href="#" onclick="goToPage(<?= $total_pages ?>);return false;" title="Last"><i class="fas fa-angle-double-right"></i></a>
                    </li>
                </ul>
            </nav>
        </div>
        <?php endif; ?>

        <?php else: ?>
        <div class="empty-state" style="padding:64px 20px">
            <i class="fas fa-calendar-times"></i>
            <p>No sessions found for the selected filters</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Cancel Session Modal -->
<div id="cancelSessionModal" style="display:none;position:fixed;inset:0;z-index:1050;background:rgba(0,0,0,.5);backdrop-filter:blur(2px);align-items:center;justify-content:center;">
    <div style="background:var(--surface);border-radius:12px;width:100%;max-width:420px;margin:auto;overflow:hidden;box-shadow:var(--shadow-md)">
        <div style="padding:16px 20px;background:var(--red-soft);border-bottom:1px solid var(--red-mid);">
            <h5 style="font-size:15px;font-weight:700;color:var(--red);margin:0">
                <i class="fas fa-times-circle me-2"></i>Cancel Session
            </h5>
        </div>
        <form id="cancelForm" onsubmit="event.preventDefault(); submitCancelForm();">
            <div style="padding:20px">
                <input type="hidden" name="session_id" id="cancel_session_id">
                <?= csrf_field() ?>
                <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px" id="cancel_session_info"></p>
                <label style="font-size:12.5px;font-weight:600;color:var(--text-muted)">
                    Reason <span style="color:var(--red)">*</span>
                </label>
                <textarea class="form-control mt-1" name="cancel_reason" id="cancel_reason"
                          rows="3" placeholder="Provide a reason for cancellation…" required></textarea>
            </div>
            <div style="padding:12px 20px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;gap:8px">
                <button type="button" class="btn btn-secondary btn-sm" onclick="closeCancelModal()">Keep Session</button>
                <button type="submit" name="cancel_session" class="btn btn-danger btn-sm">
                    <i class="fas fa-times me-1"></i>Cancel Session
                </button>
            </div>
        </form>
    </div>
</div>

<script>
// ── Live debounce ────────────────────────────────────────────
var _filterTimer = null;
function debouncedFilter() {
    clearTimeout(_filterTimer);
    _filterTimer = setTimeout(applySessionFilters, 420);
}

// ── Build current filter params ──────────────────────────────
function getFilterParams(page) {
    return new URLSearchParams({
        date_from: document.getElementById('f_date_from').value,
        date_to:   document.getElementById('f_date_to').value,
        member:    document.getElementById('f_member').value.trim(),
        status:    document.getElementById('f_status').value,
        routine:   document.getElementById('f_routine').value,
        page:      page || '1'
    });
}

function applySessionFilters() {
    clearTimeout(_filterTimer);
    loadContent('sessions.php?' + getFilterParams(1).toString(), 'My Sessions');
}

function resetSessionFilters() {
    loadContent('sessions.php', 'My Sessions');
}

function goToPage(p) {
    loadContent('sessions.php?' + getFilterParams(p).toString(), 'My Sessions');
}

// Click a quick-filter pill
function filterByMember(name) {
    const inp = document.getElementById('f_member');
    if (inp) inp.value = name;
    applySessionFilters();
}

// Clear the member search field and re-filter
function clearMemberFilter() {
    const inp = document.getElementById('f_member');
    if (inp) inp.value = '';
    applySessionFilters();
}

// ── No-Show confirmation ─────────────────────────────────────
function confirmNoShow(sessionId, memberName) {
    const doIt = () => {
        loadContent('sessions.php?' + getFilterParams(<?= $page ?>).toString() + '&noshow=' + sessionId, 'My Sessions');
    };
    if (typeof Swal !== 'undefined') {
        Swal.fire({
            title: 'Mark as No-Show?',
            text: memberName + ' did not attend this session.',
            icon: 'warning',
            iconHtml: window.JC_CONFIRM_ICON,
            showCancelButton: true,
            confirmButtonColor: '#dc3545',
            cancelButtonColor: '#6c757d',
            confirmButtonText: 'Yes, No-Show'
        }).then(r => { if (r.isConfirmed) doIt(); });
    } else {
        if (confirm('Mark ' + memberName + ' as No-Show?')) doIt();
    }
}

// ── Cancel modal ─────────────────────────────────────────────
function openCancelModal(sessionId, memberName, sessionDate) {
    document.getElementById('cancel_session_id').value = sessionId;
    const d       = new Date(sessionDate + 'T00:00:00');
    const dateStr = d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    document.getElementById('cancel_session_info').innerHTML =
        'Cancelling session with <strong>' + memberName + '</strong> on ' + dateStr + '.';
    document.getElementById('cancelSessionModal').style.display = 'flex';
}

function closeCancelModal() {
    document.getElementById('cancelSessionModal').style.display = 'none';
    document.getElementById('cancel_reason').value = '';
}

function submitCancelForm() {
    const form     = document.getElementById('cancelForm');
    const formData = new FormData(form);
    formData.append('cancel_session', '1');
    fetch('sessions.php', { method: 'POST', body: formData, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                closeCancelModal();
                loadContent('sessions.php?' + getFilterParams(<?= $page ?>).toString(), 'My Sessions');
            } else {
                Swal.fire({ title: 'Could Not Cancel', text: data.message || 'Please try again.', icon: 'error', confirmButtonColor: '#dc3545' });
            }
        })
        .catch(() => Swal.fire({ title: 'Error', text: 'Error cancelling session. Please try again.', icon: 'error', confirmButtonColor: '#dc3545' }));
}

document.getElementById('cancelSessionModal')?.addEventListener('click', function(e) {
    if (e.target === this) closeCancelModal();
});
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeCancelModal(); });

// ── Export CSV ───────────────────────────────────────────────
function exportTable() {
    const rows = document.querySelectorAll('#sessionsTable tbody tr');
    const csv  = [['Date','Time','Member','Member Code','Type','Status','Notes'].join(',')];
    rows.forEach(row => {
        const cols = row.querySelectorAll('td');
        if (cols.length >= 6) {
            csv.push([
                '"' + cols[0].innerText.trim() + '"',
                '"' + cols[1].innerText.trim() + '"',
                '"' + (cols[2].querySelector('div')?.innerText.trim() || '') + '"',
                '"' + (cols[2].querySelector('small')?.innerText.trim() || '') + '"',
                '"' + cols[3].innerText.trim() + '"',
                '"' + cols[4].innerText.trim() + '"',
                '"' + cols[5].innerText.trim() + '"'
            ].join(','));
        }
    });
    const blob = new Blob([csv.join('\n')], { type: 'text/csv' });
    const url  = URL.createObjectURL(blob);
    const a    = document.createElement('a');
    a.href = url; a.download = 'my_sessions_<?= date('Y-m-d') ?>.csv';
    document.body.appendChild(a); a.click();
    document.body.removeChild(a); URL.revokeObjectURL(url);
}
</script>