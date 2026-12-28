<?php

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/database.php';
require_once '../includes/ui_header.php';   // jcHeaderClockHtml() — the top bar's date and time
require_once __DIR__ . '/training_helpers.php';   // session rows + the one-next-step rule (Sessions, Planner, Record)

$auth = new Auth();
$auth->requireRole(['trainer']);

if (!isset($session) || !$session) {
    header('Location: ../logout.php');
    exit();
}

$user_id   = $session->getUserId();
$db        = Database::getInstance();

$trainer = $db->query("SELECT t.*, b.branch_name, u.first_name, u.last_name, u.profile_photo
    FROM trainers t
    LEFT JOIN users u ON u.user_id = t.user_id
    LEFT JOIN branches b ON t.branch_id = b.branch_id
    WHERE t.user_id = :user_id")
    ->bind(':user_id', $user_id)->single();

if (!$trainer) {
    header('Location: ../logout.php');
    exit();
}
$trainer_id = $trainer['trainer_id'];

// Sidebar profile card (who is signed in shows there; the top bar shows the date and time).
// Names saved through the legacy sanitize() are HTML-encoded: decode once, escape on output.
$t_first = trim(html_entity_decode((string)($trainer['first_name'] ?? ''), ENT_QUOTES, 'UTF-8'));
$t_last  = trim(html_entity_decode((string)($trainer['last_name'] ?? ''), ENT_QUOTES, 'UTF-8'));
$trainer_name = trim($t_first . ' ' . $t_last) ?: trim($session->getUserName());
$trainer_initials = mb_strtoupper(mb_substr($t_first ?: $trainer_name, 0, 1) . mb_substr($t_last, 0, 1)) ?: 'T';
$trainer_photo_url = '';
if (!empty($trainer['profile_photo']) && is_file(__DIR__ . '/../' . $trainer['profile_photo'])) {
    $trainer_photo_url = '../' . $trainer['profile_photo'] . '?v=' . filemtime(__DIR__ . '/../' . $trainer['profile_photo']);
}

// Stats
$total_members = $db->query("SELECT COUNT(*) as c FROM members WHERE primary_trainer_id = :tid AND membership_status = 'Active'")
    ->bind(':tid', $trainer_id)->single()['c'];

// Today, the next 7 days, and what needs doing (same rows + buttons as Sessions)
$today_date = date('Y-m-d');
$today_rows = trSessions($db, (int)$trainer_id, ['from' => $today_date, 'to' => $today_date, 'not_statuses' => ['Cancelled']]);
$week_rows  = trSessions($db, (int)$trainer_id, ['from' => date('Y-m-d', strtotime('+1 day')), 'to' => date('Y-m-d', strtotime('+7 days')), 'statuses' => TR_OPEN_STATUSES]);
$today_sessions = count($today_rows);
$today_open = count(array_filter($today_rows, fn($r) => in_array($r['status'], TR_OPEN_STATUSES, true)));
$need_plan  = count(array_filter($week_rows, fn($r) => !trHasPlan($r)))
            + count(array_filter($today_rows, fn($r) => in_array($r['status'], TR_OPEN_STATUSES, true) && !trHasPlan($r)));
$to_record  = (int)$db->query("SELECT COUNT(*) AS c FROM sessions WHERE trainer_id = :tid AND status IN ('Scheduled','Confirmed')
                               AND session_date < CURDATE() AND session_date >= CURDATE() - INTERVAL 14 DAY")
                      ->bind(':tid', $trainer_id)->single()['c'];

$completed_month = $db->query("SELECT COUNT(*) as c FROM sessions WHERE trainer_id = :tid AND status = 'Completed' AND MONTH(session_date)=MONTH(CURDATE()) AND YEAR(session_date)=YEAR(CURDATE())")
    ->bind(':tid', $trainer_id)->single()['c'];

$hours_month_mins = $db->query("SELECT COALESCE(SUM(TIMESTAMPDIFF(MINUTE, start_time, end_time)),0) as mins FROM sessions
    WHERE trainer_id = :tid AND status = 'Completed' AND MONTH(session_date)=MONTH(CURDATE()) AND YEAR(session_date)=YEAR(CURDATE())")
    ->bind(':tid', $trainer_id)->single()['mins'];
$hours_month = round($hours_month_mins / 60, 1);

// My active members (latest 8) with their next session
$members = $db->query("SELECT m.member_id, m.member_code, m.membership_status,
    m.fitness_goal, m.fitness_level,
    u.first_name, u.last_name, u.email, u.profile_photo,
    mp.plan_name,
    (SELECT s.session_id FROM sessions s WHERE s.member_id = m.member_id AND s.trainer_id = :tid AND s.status IN ('Scheduled','Confirmed')
       AND s.session_date >= CURDATE() ORDER BY s.session_date, s.start_time LIMIT 1) AS next_sid
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
    WHERE m.primary_trainer_id = :tid2 AND m.membership_status = 'Active'
    ORDER BY m.assigned_at DESC LIMIT 8")
    ->bind(':tid', $trainer_id)->bind(':tid2', $trainer_id)->resultSet();
$member_next = [];
foreach (trSessions($db, (int)$trainer_id, ['ids' => array_filter(array_map(fn($m) => (int)$m['next_sid'], $members))]) as $r) $member_next[(int)$r['session_id']] = $r;

// Availability reminder — check if trainer has set any availability
$has_availability = $db->query("SELECT COUNT(*) as c FROM trainer_availability WHERE trainer_id = :tid AND is_available = 1")
    ->bind(':tid', $trainer_id)->single()['c'];

// Booked sessions that need a new time — time off, a date the branch marked
// unavailable, or an hours change after booking (includes/session_alerts.php)
require_once __DIR__ . '/../includes/session_alerts.php';
$session_alerts = jcSessionAlerts($db, ['trainer_id' => (int)$trainer_id]);

// ── Notification bell data ──────────────────────────────────
// The dropdown lists the newest few, built by the same helper as the
// Notifications page so both read, look and link alike; the bell's script
// renders them and keeps them live (see NOTIFICATION BELL below).
require_once __DIR__ . '/notification_helpers.php';
$notif_unread_count = 0;
$notif_bell_json    = 'null';
try {
    $bell_pulse         = jcTrainerNotifPulse($db, $user_id);
    $notif_unread_count = $bell_pulse['unread'];
    $notif_bell_json    = json_encode([
        'items'     => jcTrainerInbox($db, $user_id, 12),
        'cats'      => jcTrainerNotifCategories(),
        'unread'    => $bell_pulse['unread'],
        'latest_id' => $bell_pulse['latest'],
        'now'       => time(),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Exception $e) { /* bell falls back to empty; its poll retries */ }
$announcement_count = $notif_unread_count; // sidebar badge

// ── Messages (chat with assigned members) unread count ───────
$msg_unread_count = 0;
try {
    require_once __DIR__ . '/../includes/pt_packages.php';
    $msg_access = jcTrainerAccessSql('m', 'mp');   // members with personal training (same rule as messages.php)
    $mc = $db->query("
        SELECT COUNT(*) AS c FROM chat_messages cm
        JOIN conversations c ON c.conversation_id = cm.conversation_id
        JOIN members m ON m.member_id = c.member_id
        JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
             AND $msg_access
        WHERE c.trainer_id = :tid AND cm.sender_user_id != :uid AND cm.is_read = 0
    ")->bind(':tid', $trainer_id)->bind(':uid', $user_id)->single();
    $msg_unread_count = (int)($mc['c'] ?? 0);
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <?php include __DIR__ . '/../includes/ui_head.php'; /* pinned libraries + jc-ui tokens/theme */ ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Trainer Dashboard - JC Fitness</title>
    <link rel="icon" type="image/png" href="../assets/images/logo3.png">
    <script src="../assets/js/confirm-modal.js"></script>
    <script src="../assets/js/jc-pie-percent.js?v=<?= filemtime(__DIR__ . '/../assets/js/jc-pie-percent.js') ?>"></script>
    <link rel="stylesheet" href="../assets/css/jc-modal.css">
    <!-- Training flow: Sessions, Workout Planner, Record Session, the session drawer, Book / Move -->
    <link rel="stylesheet" href="training.css?v=<?= filemtime(__DIR__ . '/training.css') ?>">
    <script>window.TR_CSRF = <?= json_encode(csrf_token()) ?>;</script>
    <script src="training.js?v=<?= filemtime(__DIR__ . '/training.js') ?>"></script>
    <script src="book_session.js?v=<?= filemtime(__DIR__ . '/book_session.js') ?>"></script>

<style>
/* ═══════════════════════════════════════════════════════
   CSS VARIABLES
═══════════════════════════════════════════════════════ */
:root {
    color-scheme: light;
    --red:          var(--jc-brand);
    --red-dark:     var(--jc-brand-hover);
    --red-soft:     var(--jc-brand-soft);
    --red-mid:      var(--jc-brand-mid);

    --bg:           var(--jc-bg);
    --surface:      var(--jc-surface);
    --surface-2:    var(--jc-surface-2);
    --border:       var(--jc-border);
    --text:         var(--jc-text);
    --text-muted:   var(--jc-muted);
    --text-light:   var(--jc-faint);

    --sb-bg:        var(--jc-surface);
    --sb-border:    var(--jc-border);
    --sb-text:      var(--jc-muted);
    --sb-hover-bg:  var(--jc-brand-soft);
    --sb-hover-text:var(--jc-brand-text);
    --sb-active-bg: var(--jc-brand-soft);
    --sb-active-text:var(--jc-brand-text);

    --success:      var(--jc-success);
    --success-soft: var(--jc-success-soft);
    --warning:      var(--jc-warning);
    --warning-soft: var(--jc-warning-soft);
    --info:         var(--jc-info);
    --info-soft:    var(--jc-info-soft);

    --shadow-xs:    0 1px 2px rgba(0,0,0,.05);
    --shadow-sm:    0 1px 4px rgba(0,0,0,.08), 0 1px 2px rgba(0,0,0,.04);
    --shadow-md:    0 4px 16px rgba(0,0,0,.10);
    --shadow-red:   0 4px 16px rgba(220,53,69,.18);

    --radius:       12px;
    --radius-sm:    8px;
    --radius-xs:    5px;

    --sb-w:         280px;
    --sb-rail-w:    68px;
    --header-h:     66px;

    --transition:   .18s ease;
}

[data-theme="dark"] {
    color-scheme: dark;
    --bg:           var(--jc-bg);
    --surface:      var(--jc-surface);
    --surface-2:    var(--jc-surface-2);
    --border:       var(--jc-border);
    --text:         var(--jc-text);
    --text-muted:   var(--jc-muted);
    --text-light:   var(--jc-faint);

    --red-soft:     var(--jc-brand-soft);
    --red-mid:      var(--jc-brand-mid);

    --sb-bg:        var(--jc-surface);
    --sb-border:    var(--jc-border);
    --sb-text:      var(--jc-muted);
    --sb-hover-bg:  var(--jc-brand-soft);
    --sb-hover-text:var(--jc-brand-text);
    --sb-active-bg: var(--jc-brand-soft);
    --sb-active-text:var(--jc-brand-text);

    --success-soft: var(--jc-success-soft);
    --warning-soft: var(--jc-warning-soft);
    --info-soft:    var(--jc-info-soft);

    --shadow-xs:    0 1px 2px rgba(0,0,0,.3);
    --shadow-sm:    0 1px 4px rgba(0,0,0,.4);
    --shadow-md:    0 4px 20px rgba(0,0,0,.5);
    --shadow-red:   0 4px 20px rgba(220,53,69,.3);
}

/* Loaded page fragments lean on raw Bootstrap utility classes/components
   (.bg-white, .bg-light, .text-muted, .table, .table-light, .border*) which
   are hardcoded to Bootstrap's own light-mode colors (some via CSS variables
   like --bs-table-bg, some via !important utility rules) and never picked up
   this app's dark theme. Re-pointing them at our own tokens fixes every such
   card/table across every page loaded into #content-area at once. */
[data-theme="dark"] #content-area .bg-white,
[data-theme="dark"] #content-area .bg-light,
[data-theme="dark"] #content-area thead.bg-light,
[data-theme="dark"] #content-area .table thead { background-color: var(--surface-2) !important; }
[data-theme="dark"] #content-area .text-muted,
[data-theme="dark"] #content-area .small.text-muted { color: var(--text-muted) !important; }
[data-theme="dark"] #content-area .border,
[data-theme="dark"] #content-area .border-top,
[data-theme="dark"] #content-area .border-bottom,
[data-theme="dark"] #content-area .border-start,
[data-theme="dark"] #content-area .border-end { border-color: var(--border) !important; }
[data-theme="dark"] #content-area .form-control,
[data-theme="dark"] #content-area .form-select { background-color: var(--surface-2); border-color: var(--border); color: var(--text); }
[data-theme="dark"] #content-area .form-control:focus,
[data-theme="dark"] #content-area .form-select:focus { background-color: var(--surface-2); color: var(--text); }
[data-theme="dark"] #content-area .table-hover>tbody>tr:hover>* { background-color: var(--surface-2); color: var(--text); }
[data-theme="dark"] #content-area .table {
    --bs-table-bg: transparent;
    --bs-table-color: var(--text);
    --bs-table-striped-bg: rgba(255,255,255,.03);
    --bs-table-striped-color: var(--text);
    --bs-table-active-bg: rgba(255,255,255,.06);
    --bs-table-active-color: var(--text);
    --bs-table-hover-bg: rgba(255,255,255,.04);
    --bs-table-hover-color: var(--text);
    --bs-table-border-color: var(--border);
    color: var(--text);
}
[data-theme="dark"] #content-area .table-light {
    --bs-table-bg: var(--surface-2);
    --bs-table-color: var(--text-muted);
    --bs-table-border-color: var(--border);
}
[data-theme="dark"] #content-area .table-dark {
    --bs-table-bg: #171a1d;
    --bs-table-color: var(--text);
    --bs-table-border-color: var(--border);
}

/* ═══════════════════════════════════════════════════════
   BASE
═══════════════════════════════════════════════════════ */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { scroll-behavior: smooth; }
body {
    font-family: 'Inter', system-ui, sans-serif;
    font-size: 14px;
    line-height: 1.6;
    background: var(--bg);
    color: var(--text);
    transition: background var(--transition), color var(--transition);
    overflow-x: hidden;
}

/* ═══════════════════════════════════════════════════════
   TOP LOADER BAR
═══════════════════════════════════════════════════════ */
#page-loader {
    position: fixed; top: 0; left: 0;
    width: 0%; height: 3px;
    background: linear-gradient(90deg, var(--red), #ff6b7a);
    z-index: 9999;
    transition: width .3s ease, opacity .3s ease;
    border-radius: 0 2px 2px 0;
}
#page-loader.loading { width: 75%; }
#page-loader.done    { width: 100%; opacity: 0; }

/* ═══════════════════════════════════════════════════════
   APP SHELL
═══════════════════════════════════════════════════════ */
.app-shell { display: flex; min-height: 100vh; }

/* ═══════════════════════════════════════════════════════
   SIDEBAR
═══════════════════════════════════════════════════════ */
.sidebar {
    width: var(--sb-w);
    background: var(--sb-bg);
    border-right: 1px solid var(--sb-border);
    display: flex;
    flex-direction: column;
    position: fixed;
    top: 0; left: 0; bottom: 0;
    z-index: 500;
    overflow: hidden;
    transition: transform .28s cubic-bezier(.4,0,.2,1),
                width .28s cubic-bezier(.4,0,.2,1),
                background var(--transition), border-color var(--transition);
}

.sb-logo {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 16px 20px;
    border-bottom: 1px solid var(--sb-border);
    flex-shrink: 0;
    min-height: var(--header-h);
}

.sb-logo .sidebar-logo {
    display: block;
    max-height: 58px;
    width: auto;
    object-fit: contain;
}
.sb-logo .logo-dark { display: none; }
[data-theme="dark"] .sb-logo .logo-light { display: none; }
[data-theme="dark"] .sb-logo .logo-dark { display: block; }
.sb-logo-fallback { display: flex; align-items: center; gap: 10px; }
.sb-logo-icon {
    width: 36px; height: 36px;
    background: var(--red);
    border-radius: var(--radius-sm);
    display: flex; align-items: center; justify-content: center;
    color: #fff; font-size: 15px; flex-shrink: 0;
    box-shadow: var(--shadow-red);
}
.sb-logo-text { display: flex; flex-direction: column; line-height: 1.15; }
.sb-logo-name { font-size: 14px; font-weight: 700; color: var(--text); letter-spacing: .02em; }
.sb-logo-role { font-size: 11px; font-weight: 400; color: var(--text-muted); }

.sb-nav {
    flex: 1;
    padding: 10px 0 8px;
    overflow-y: auto;
    scrollbar-width: none;
}
.sb-nav::-webkit-scrollbar { display: none; }

.sb-section-label {
    font-size: 10px; font-weight: 700;
    letter-spacing: .1em; text-transform: uppercase;
    color: var(--text-light);
    padding: 10px 22px 4px;
    margin-top: 2px;
}

.sb-link {
    display: flex; align-items: center; gap: 12px;
    padding: 10px 22px;
    margin: 1px 10px;
    border-radius: var(--radius-sm);
    color: var(--sb-text);
    text-decoration: none;
    font-size: 13.5px; font-weight: 400;
    cursor: pointer;
    border: none; background: transparent;
    width: calc(100% - 20px);
    text-align: left;
    transition: background var(--transition), color var(--transition),
                transform var(--transition), border-left-color var(--transition);
    border-left: 3px solid transparent;
    position: relative;
}
.sb-link:hover { background: var(--sb-hover-bg); color: var(--sb-hover-text); transform: translateX(5px); }
.sb-link.active {
    background: var(--sb-active-bg); color: var(--sb-active-text);
    font-weight: 600; border-left-color: var(--red); transform: translateX(0);
}
.sb-link .sb-icon { width: 18px; text-align: center; font-size: 13px; flex-shrink: 0; transition: color var(--transition); }
.sb-link:hover  .sb-icon,
.sb-link.active .sb-icon { color: var(--red); }

.sb-badge {
    margin-left: auto;
    background: var(--red); color: #fff;
    font-size: 10px; font-weight: 700;
    padding: 1px 7px; border-radius: 20px; line-height: 1.7;
    flex-shrink: 0;
    animation: pulse-badge 2s ease infinite;
}
@keyframes pulse-badge {
    0%, 100% { box-shadow: 0 0 0 0 rgba(220,53,69,.4); }
    50%       { box-shadow: 0 0 0 5px rgba(220,53,69,0); }
}

.sb-footer {
    padding: 10px;
    border-top: 1px solid var(--sb-border);
    flex-shrink: 0;
}
.sb-link.logout:hover { background: #fff1f0; color: var(--red); }

/* ═══════════════════════════════════════════════════════
   SIDEBAR OVERLAY (mobile)
═══════════════════════════════════════════════════════ */
.sb-overlay {
    display: none; position: fixed; inset: 0;
    background: rgba(0,0,0,.45); z-index: 499;
    backdrop-filter: blur(2px);
}
.sb-overlay.visible { display: block; }

/* ═══════════════════════════════════════════════════════
   MAIN COLUMN
═══════════════════════════════════════════════════════ */
.main-col {
    margin-left: var(--sb-w);
    flex: 1; display: flex; flex-direction: column;
    min-width: 0;
    transition: margin-left var(--transition);
}

/* ═══════════════════════════════════════════════════════
   TOPBAR
═══════════════════════════════════════════════════════ */
.topbar {
    height: var(--header-h);
    background: var(--surface);
    border-bottom: 1px solid var(--border);
    display: flex; align-items: center;
    justify-content: space-between;
    padding: 0 28px;
    position: sticky; top: 0; z-index: 100; gap: 16px;
    transition: background var(--transition), border-color var(--transition);
}
.topbar-left { display: flex; align-items: center; gap: 14px; min-width: 0; }
/* Mobile-only — below 992px the sidebar hides off-screen, so a way to
   open it from outside is required. */
.hamburger {
    display: none; background: none;
    border: 1px solid var(--border);
    border-radius: var(--radius-xs);
    color: var(--text-muted);
    width: 34px; height: 34px;
    cursor: pointer; font-size: 15px; flex-shrink: 0;
    align-items: center; justify-content: center;
    transition: background var(--transition), color var(--transition);
}
.hamburger:hover { background: var(--red-soft); color: var(--red); border-color: var(--red-mid); }
.topbar-title { line-height: 1.2; min-width: 0; }   /* a long title ends in "…" instead of running under the buttons */
.topbar-title h6 {
    font-size: 15px; font-weight: 700; color: var(--text);
    margin: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.topbar-title small { display: block; font-size: 11.5px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.topbar-right { display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
@media (max-width: 576px) { .topbar-title h6 { font-size: 13px; } }

.icon-btn {
    width: 36px; height: 36px;
    border-radius: var(--radius-sm);
    border: 1px solid var(--border);
    background: var(--surface); color: var(--text-muted);
    font-size: 14px; cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    transition: background var(--transition), color var(--transition),
                border-color var(--transition), box-shadow var(--transition);
    flex-shrink: 0;
}
.icon-btn:hover { background: var(--red-soft); color: var(--red); border-color: var(--red-mid); }

/* ── Notification Bell ─────────────────────────────── */
.notif-bell-wrap { position: relative; }
.notif-bell-wrap .notif-badge {
    position: absolute; top: -4px; right: -4px;
    min-width: 17px; height: 17px;
    background: #dc3545; color: #fff;
    font-size: 9.5px; font-weight: 800;
    border-radius: 20px;
    display: flex; align-items: center; justify-content: center;
    padding: 0 3px;
    border: 2px solid var(--surface);
    pointer-events: none;
    animation: pulse-badge 2s ease infinite;
}
@keyframes pulse-badge {
    0%,100% { transform: scale(1); }
    50%      { transform: scale(1.15); }
}
.notif-dropdown {
    display: none;
    position: absolute; top: calc(100% + 8px); right: 0;
    width: 380px;
    max-width: calc(100vw - 24px);
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 14px;
    box-shadow: 0 8px 32px rgba(0,0,0,.14);
    z-index: 9999; overflow: hidden;
    animation: fadeSlideIn .18s ease;
    /* category tones — same palette as the Notifications page (.tn) */
    --nd-purple: #6741d9; --nd-purple-bg: #f3f0ff;
    --nd-green:  #2f9e44; --nd-green-bg:  #ebfbee;
    --nd-blue:   #1c7ed6; --nd-blue-bg:   #e7f5ff;
    --nd-teal:   #0c8599; --nd-teal-bg:   #e3fafc;
    --nd-orange: #e8590c; --nd-orange-bg: #fff4e6;
}
[data-theme="dark"] .notif-dropdown {
    --nd-purple: #b197fc; --nd-purple-bg: rgba(177,151,252,.15);
    --nd-green:  #69db7c; --nd-green-bg:  rgba(105,219,124,.13);
    --nd-blue:   #74c0fc; --nd-blue-bg:   rgba(116,192,252,.13);
    --nd-teal:   #66d9e8; --nd-teal-bg:   rgba(102,217,232,.13);
    --nd-orange: #ffa94d; --nd-orange-bg: rgba(255,169,77,.13);
}
.notif-dropdown.open { display: block; }
@media (max-width: 640px) {
    /* Anchored to the bell, the 380px panel runs off the left edge on phones
       (the avatar sits to its right), so pin it to the viewport's gutters. */
    .notif-dropdown { position: fixed; top: calc(var(--header-h) + 6px); left: 12px; right: 12px; width: auto; max-width: none; }
}
@keyframes fadeSlideIn {
    from { opacity:0; transform:translateY(-6px); }
    to   { opacity:1; transform:translateY(0); }
}
.notif-dd-header {
    display:flex; align-items:center; justify-content:space-between;
    padding:.85rem 1.1rem .7rem;
    border-bottom: 1px solid var(--border);
}
.notif-dd-title { font-size:.85rem; font-weight:700; color:var(--text); display:flex; align-items:center; gap:.45rem; }
.notif-dd-title i { color:var(--red); }
.notif-dd-new { font-size:.68rem; font-weight:700; background:var(--red); color:#fff; padding:1px 7px; border-radius:20px; font-variant-numeric:tabular-nums; }
.notif-dd-markall { font-size:.72rem; font-weight:600; color:var(--red); background:none; border:none; cursor:pointer; padding:0; }
.notif-dd-markall:hover { text-decoration:underline; }
.notif-dd-list { max-height:360px; overflow-y:auto; scrollbar-width:thin; }
.notif-dd-item {
    position:relative; display:flex; align-items:flex-start; gap:.75rem;
    padding:.8rem 1.1rem;
    cursor:pointer; transition:background .12s;
}
.notif-dd-item + .notif-dd-item { border-top:1px solid var(--border); }
.notif-dd-item:hover { background:var(--surface-2); }
.notif-dd-item.unread { background:linear-gradient(90deg, var(--red-soft), transparent 70%); }
.notif-dd-item.unread:hover { background:var(--red-soft); }
.notif-dd-item.unread::before {
    content:''; position:absolute; left:0; top:.8rem; bottom:.8rem;
    width:3px; border-radius:0 3px 3px 0; background:var(--red);
}
.notif-dd-item:focus-visible { outline: 2px solid var(--red); outline-offset: -2px; }
.notif-dd-item[data-tone="purple"] { --tone: var(--nd-purple); --tone-bg: var(--nd-purple-bg); }
.notif-dd-item[data-tone="green"]  { --tone: var(--nd-green);  --tone-bg: var(--nd-green-bg); }
.notif-dd-item[data-tone="blue"]   { --tone: var(--nd-blue);   --tone-bg: var(--nd-blue-bg); }
.notif-dd-item[data-tone="teal"]   { --tone: var(--nd-teal);   --tone-bg: var(--nd-teal-bg); }
.notif-dd-icon {
    width:36px; height:36px; border-radius:10px; flex-shrink:0;
    display:flex; align-items:center; justify-content:center; font-size:.9rem;
    background:var(--tone-bg, var(--surface-2)); color:var(--tone, var(--text-muted));
}
.notif-dd-body { flex:1; min-width:0; }
.notif-dd-subject { display:flex; align-items:center; gap:6px; font-size:.8rem; font-weight:600; color:var(--text); margin-bottom:2px; }
.notif-dd-item.unread .notif-dd-subject { font-weight:700; }
.notif-dd-subject-text { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; min-width:0; }
.notif-dd-prio {
    flex-shrink:0; display:inline-flex; align-items:center; gap:3px;
    font-size:.58rem; font-weight:800; letter-spacing:.03em; text-transform:uppercase;
    padding:1.5px 7px; border-radius:20px; line-height:1.5;
}
.notif-dd-prio i { font-size:.55rem; }
.notif-dd-prio--urgent    { background:var(--red); color:#fff; }
.notif-dd-prio--important { background:var(--nd-orange-bg); color:var(--nd-orange); }
.notif-dd-msg {
    font-size:.73rem; color:var(--text-muted); line-height:1.45;
    display:-webkit-box; -webkit-line-clamp:2; line-clamp:2; -webkit-box-orient:vertical; overflow:hidden;
    overflow-wrap:anywhere;
}
.notif-dd-time   { font-size:.68rem; color:var(--text-light); margin-top:4px; white-space:nowrap; font-variant-numeric:tabular-nums; }
.notif-dd-item.unread .notif-dd-time { color:var(--red); font-weight:600; }
.notif-dd-empty  { padding:2.5rem 1rem; text-align:center; color:var(--text-muted); font-size:.82rem; }
.notif-dd-empty i { font-size:1.8rem; display:block; margin-bottom:.5rem; opacity:.4; }
.notif-dd-footer { padding:.7rem 1.1rem; border-top:1px solid var(--border); text-align:center; }
.notif-dd-footer a { font-size:.78rem; font-weight:600; color:var(--red); text-decoration:none; }
.notif-dd-footer a:hover { text-decoration:underline; }
/* ── End Notification Bell ─────────────────────────────────── */

/* ── Sidebar profile card (who is signed in; opens My Profile) — same card as the member portal ── */
.sb-profile-card {
    display: flex; align-items: center; gap: 11px;
    padding: 14px 16px; margin: 14px 12px 6px;
    background: var(--surface-2); border: 1px solid var(--border); border-radius: var(--radius);
    color: var(--text); text-decoration: none; cursor: pointer; flex-shrink: 0;
    transition: background var(--transition), border-color var(--transition), transform var(--transition), box-shadow var(--transition);
}
.sb-profile-card:hover { background: var(--red-soft); border-color: var(--red-mid); color: var(--text); transform: translateY(-1px); box-shadow: var(--shadow-sm); }
.sb-profile-card:focus-visible { outline: 2px solid var(--red); outline-offset: 2px; }
.sb-profile-avatar {
    width: 40px; height: 40px; border-radius: 50%; flex-shrink: 0; overflow: hidden;
    display: flex; align-items: center; justify-content: center;
    background: linear-gradient(135deg, var(--red), #ff6b7a);
    color: #fff; font-size: 15px; font-weight: 700; letter-spacing: .02em;
}
.sb-profile-avatar img { width: 100%; height: 100%; object-fit: cover; display: block; }
.sb-profile-info { flex: 1; min-width: 0; }
.sb-profile-name {
    display: block; margin-bottom: 3px;
    font-size: 13px; font-weight: 600; line-height: 1.3; color: var(--text);
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.sb-role-pill {
    display: inline-flex; align-items: center; gap: 4px; max-width: 100%;
    padding: 2px 8px; border-radius: 20px;
    background: var(--red-soft); color: var(--jc-brand-text);
    font-size: 10px; font-weight: 600; line-height: 1.6;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
/* initials circle — Record Session (record_session.php) shows the member with it */
.user-avatar {
    width: 30px; height: 30px;
    border-radius: 50%;
    background: linear-gradient(135deg, var(--red), #ff6b7a);
    color: #fff; font-size: 12px; font-weight: 700;
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0; box-shadow: var(--shadow-red); letter-spacing: .02em;
}

/* ═══════════════════════════════════════════════════════
   CONTENT AREA
═══════════════════════════════════════════════════════ */
/* The window scrolls, not this box. overflow-x: clip (not auto) keeps wide content from
   spilling sideways without making this a scroll container — so position: sticky
   (the Workout Planner's library, the action bars) sticks to the screen. */
.content-area { flex: 1; padding: var(--jc-space-7); overflow-x: clip; min-width: 0; }
.content-area::-webkit-scrollbar { width: 5px; }
.content-area::-webkit-scrollbar-track { background: transparent; }
.content-area::-webkit-scrollbar-thumb { background: var(--border); border-radius: 10px; }
.content-area::-webkit-scrollbar-thumb:hover { background: var(--red-mid); }

.content-loader {
    display: none; flex-direction: column;
    align-items: center; justify-content: center;
    padding: 80px 20px; color: var(--text-muted); gap: 14px; font-size: 13px;
}
.content-loader.visible { display: flex; }
.spin-ring {
    width: 36px; height: 36px;
    border: 3px solid var(--border);
    border-top-color: var(--red);
    border-radius: 50%;
    animation: spin .7s linear infinite;
}
@keyframes spin { to { transform: rotate(360deg); } }

/* ═══════════════════════════════════════════════════════
   PAGE TITLE
═══════════════════════════════════════════════════════ */
.page-title { margin-bottom: var(--jc-space-6); }
.page-title h2 {
    font-size: var(--jc-fs-h2); font-weight: 700; color: var(--text);
    margin-bottom: 3px; display: flex; align-items: center; gap: var(--jc-space-3);
}
.page-title h2 i { color: var(--red); font-size: 18px; }
.page-title p { font-size: 13px; color: var(--text-muted); margin: 0; }

/* ═══════════════════════════════════════════════════════
   STATS GRID
═══════════════════════════════════════════════════════ */
.stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(188px, 1fr));
    gap: var(--jc-space-5); margin-bottom: var(--jc-space-7);
}
.stat-card {
    background: var(--surface); border: 1px solid var(--border);
    border-radius: var(--radius); padding: var(--jc-space-5) var(--jc-space-6) var(--jc-space-4);
    /* was var(--shadow-sm) — a scoped, lighter shadow just for this
       component rather than touching the shared token (used elsewhere) */
    box-shadow: 0 1px 4px rgba(0,0,0,.04);
    transition: box-shadow .15s ease, transform .15s ease,
                background var(--transition), border-color var(--transition);
    position: relative; overflow: hidden;
    /* flex column so the footer always pins to the bottom edge, independent
       of whether this card's grid row got stretched by a taller sibling */
    display: flex; flex-direction: column;
}
.stat-card::before {
    content: '';
    position: absolute; top: 0; left: 0; right: 0; height: 3px;
    background: linear-gradient(90deg, var(--red), transparent);
    opacity: 0; transition: opacity .22s ease;
}
.stat-card:hover { box-shadow: 0 4px 14px rgba(220,53,69,.08); transform: translateY(-1px); }
.stat-card:hover::before { opacity: 1; }
.stat-card-head { display: flex; justify-content: space-between; align-items: flex-start; }
.stat-label {
    font-size: var(--jc-fs-meta); font-weight: 600; color: var(--text-muted);
    text-transform: uppercase; letter-spacing: .06em; margin-bottom: var(--jc-space-2);
    /* reserves room for up to two wrapped lines (e.g. "COMPLETED THIS MONTH")
       so stat-value starts at the same vertical offset in every card,
       regardless of whether this card's own label happens to wrap */
    line-height: 1.3; min-height: 2.6em;
    display: flex; align-items: flex-start;
}
.stat-value {
    font-size: var(--jc-fs-hero); font-weight: 700; color: var(--text);
    line-height: 1; margin-bottom: 4px; letter-spacing: -.02em;
    font-variant-numeric: tabular-nums;
}
.stat-icon { font-size: 20px; color: var(--red); opacity: .85; flex-shrink: 0; margin-left: var(--jc-space-2); }
.stat-footer {
    font-size: var(--jc-fs-meta); color: var(--text-light);
    margin-top: auto; padding-top: var(--jc-space-3); border-top: 1px solid var(--border);
}
.stat-footer.warn { color: var(--warning); font-weight: 600; }

/* ── Switchable stat (e.g. Sessions ⇄ Hours) ──────────────────── */
.stat-switch {
    display: flex; gap: 3px; background: var(--surface-2);
    border: 1px solid var(--border); border-radius: 20px; padding: 2px;
}
.stat-switch-btn {
    border: none; background: transparent; cursor: pointer;
    font-size: 10px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase;
    color: var(--text-muted); padding: 4px 9px; border-radius: 16px; line-height: 1.4;
    transition: background .15s ease, color .15s ease;
}
.stat-switch-btn:hover:not(.active) { color: var(--red); }
.stat-switch-btn.active { background: var(--red); color: #fff; box-shadow: 0 1px 4px rgba(220,53,69,.3); }

/* ═══════════════════════════════════════════════════════
   ALERT
═══════════════════════════════════════════════════════ */
.alert {
    display: flex; align-items: center; gap: var(--jc-space-3);
    padding: var(--jc-space-3) var(--jc-space-4); border-radius: var(--radius-sm);
    font-size: 13.5px; margin-bottom: var(--jc-space-6); border: 1px solid transparent;
}
.alert-warning  { background: var(--warning-soft); border-color: #fcd9a0; color: #92400e; }
.alert-success  { background: var(--success-soft); border-color: #bbf7d0; color: #15803d; }
.alert-danger   { background: #fff1f0;             border-color: #fecdd3; color: var(--red); }
.alert-info     { background: var(--info-soft);    border-color: #a5f3fc; color: #0891b2; }

[data-theme="dark"] .alert-warning { border-color: #78350f; color: #fbbf24; }
[data-theme="dark"] .alert-info    { border-color: #164e63; color: #22d3ee; }

.alert .btn {
    margin-left: auto; padding: 6px 14px;
    font-size: 12px; border-radius: var(--radius-xs); border: none;
    cursor: pointer; font-weight: 600; text-decoration: none;
    display: inline-flex; align-items: center; gap: 5px;
    transition: opacity .15s, box-shadow .15s; white-space: nowrap;
}
.alert .btn:hover { opacity: .88; }
.alert .btn-warning { background: var(--warning); color: #fff; box-shadow: 0 2px 8px rgba(253,126,20,.35); }
.alert .btn-info    { background: var(--info);    color: #fff; }

/* ═══════════════════════════════════════════════════════
   CARD
═══════════════════════════════════════════════════════ */
.card {
    background: var(--surface); color: var(--text); border: 1px solid var(--border);
    border-radius: var(--radius); box-shadow: var(--shadow-sm); overflow: hidden;
    transition: background var(--transition), border-color var(--transition), box-shadow var(--transition);
}
.card-header {
    padding: var(--jc-space-4) var(--jc-space-6); border-bottom: 1px solid var(--border);
    background: var(--surface);
    display: flex; align-items: center; justify-content: space-between; gap: var(--jc-space-2);
    transition: background var(--transition), border-color var(--transition);
}
.card-header-title {
    display: flex; align-items: center; gap: var(--jc-space-2);
    font-size: var(--jc-fs-meta); font-weight: 600; color: var(--text);
}
.card-header-title i { color: var(--red); font-size: 13px; }
.card-header-action {
    font-size: 12px; color: var(--red); text-decoration: none; font-weight: 500;
    display: flex; align-items: center; gap: 4px;
    padding: 4px var(--jc-space-3); border-radius: var(--radius-xs);
    transition: background var(--transition);
    cursor: pointer; border: none; background: transparent;
}
.card-header-action:hover { background: var(--red-soft); }
.card-body { padding: var(--jc-space-6); }
.card-body.p-0 { padding: 0; }

/* ═══════════════════════════════════════════════════════
   TABLE
═══════════════════════════════════════════════════════ */
.table { width: 100%; border-collapse: collapse; font-size: 13px; color: var(--text); font-variant-numeric: tabular-nums; }
.table thead th {
    font-size: var(--jc-fs-meta); font-weight: 700;
    text-transform: uppercase; letter-spacing: .08em; color: var(--text-muted);
    padding: var(--jc-space-3) var(--jc-space-5); border-bottom: 1px solid var(--border);
    background: var(--surface-2); white-space: nowrap;
    transition: background var(--transition);
}
.table tbody tr { border-bottom: 1px solid var(--border); transition: background .12s ease; }
.table tbody tr:last-child { border-bottom: none; }
.table-hover tbody tr:hover { background: rgba(220,53,69,.02); }
[data-theme="dark"] .table-hover tbody tr:hover { background: rgba(220,53,69,.05); }
.table tbody td { padding: var(--jc-space-3) var(--jc-space-5); vertical-align: middle; }

/* ═══════════════════════════════════════════════════════
   BADGES
═══════════════════════════════════════════════════════ */
.badge {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 3px var(--jc-space-3); border-radius: 20px;
    font-size: var(--jc-fs-meta); font-weight: 600; line-height: 1.4; white-space: nowrap;
}
.badge-success  { background: var(--success-soft); color: #15803d; border: 1px solid #bbf7d0; }
.badge-warning  { background: var(--warning-soft); color: #c2410c; border: 1px solid #fed7aa; }
.badge-danger   { background: #fff1f0;             color: var(--red); border: 1px solid var(--red-mid); }
.badge-info     { background: var(--info-soft);    color: #0891b2; border: 1px solid #a5f3fc; }
.badge-primary  { background: #eff6ff;             color: #1e40af; border: 1px solid #bfdbfe; }
.badge-secondary{ background: var(--surface-2);   color: var(--text-muted); border: 1px solid var(--border); }
.badge-neutral  { background: var(--surface-2);   color: var(--text-muted); border: 1px solid var(--border); }

/* ═══════════════════════════════════════════════════════
   BUTTONS
═══════════════════════════════════════════════════════ */
.btn-sm {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 5px 11px; font-size: 12px; font-weight: 500;
    border-radius: var(--radius-xs); border: none; cursor: pointer;
    text-decoration: none;
    transition: opacity .15s, box-shadow .15s, transform .12s; white-space: nowrap;
}
.btn-sm:hover { opacity: .88; transform: translateY(-1px); }
.btn-info-sm    { background: #eff8ff; color: #0369a1; }
.btn-success-sm { background: var(--success-soft); color: var(--success); }
.btn-red-sm     { background: var(--red-soft); color: var(--red); }

/* ═══════════════════════════════════════════════════════
   EMPTY STATE
═══════════════════════════════════════════════════════ */
.empty-state { text-align: center; padding: 36px var(--jc-space-5); color: var(--text-muted); }
.empty-state i { font-size: 32px; color: var(--text-light); display: block; margin-bottom: 10px; opacity: .6; }
.empty-state p { font-size: 13px; margin: 0; }

/* JC Modal System — moved to assets/css/jc-modal.css (shared across the app).
   Note: the shared system is intentionally light-only (per exact hex spec),
   so modals no longer follow this page's dark-mode toggle. */

/* ═══════════════════════════════════════════════════════
   RESPONSIVE
═══════════════════════════════════════════════════════ */
@media (max-width: 991px) {
    .sidebar { transform: translateX(calc(-1 * var(--sb-w))); }
    .sidebar.open { transform: translateX(0); box-shadow: var(--shadow-md); }
    .main-col { margin-left: 0; }
    .hamburger { display: flex; }
    .topbar { padding: 0 18px; }
    .content-area { padding: var(--jc-space-4); }
}
@media (max-width: 576px) {
    .stats-grid { grid-template-columns: repeat(2, 1fr); gap: var(--jc-space-3); }
    /* Intentionally smaller than --jc-fs-hero on the narrowest screens —
       a 2-up grid here, not a downscale worth forcing back to the tier. */
    .stat-value { font-size: 22px; }
    .content-area { padding: var(--jc-space-3); }
}

/* ═══════════════════════════════════════════════════════
   ENTRY ANIMATION
═══════════════════════════════════════════════════════ */
@keyframes fadeUp {
    from { opacity: 0; transform: translateY(12px); }
    to   { opacity: 1; transform: translateY(0); }
}
/* Booked sessions that need a new time (includes/session_alerts.php) */
.trn-alert-card { border-color: var(--warning); border-left: 4px solid var(--warning); }
.trn-alert-sub { margin: 0; padding: 10px 20px; font-size: 12.5px; color: var(--text-muted); background: var(--warning-soft); }
.trn-alert-list { list-style: none; margin: 0; padding: 0; }
.trn-alert-list li { display: grid; grid-template-columns: 140px minmax(0, 1fr) auto; gap: 6px 14px; align-items: center; padding: 10px 20px; border-top: 1px solid var(--border); }
.trn-alert-list li:nth-child(n+6) { display: none; } /* first five; the rest are a click away */
.trn-alert-when { font-weight: 700; font-size: 13px; color: var(--text); font-variant-numeric: tabular-nums; }
.trn-alert-when small { display: block; font-weight: 500; font-size: 11.5px; color: var(--text-muted); }
.trn-alert-who { min-width: 0; font-size: 13px; }
.trn-alert-who strong { display: block; color: var(--text); }
.trn-alert-who span { display: block; font-size: 12px; color: var(--text-muted); }
.trn-alert-more { display: block; padding: 10px 20px; border-top: 1px solid var(--border); font-size: 12.5px; font-weight: 600; color: var(--red); }
@media (max-width: 575.98px) { .trn-alert-list li { grid-template-columns: minmax(0, 1fr) auto; } .trn-alert-when { grid-column: 1 / -1; } }
#dashboard-default > * { animation: fadeUp .35s ease both; }
#dashboard-default .stats-grid .stat-card:nth-child(1) { animation-delay: .04s; }
#dashboard-default .stats-grid .stat-card:nth-child(2) { animation-delay: .08s; }
#dashboard-default .stats-grid .stat-card:nth-child(3) { animation-delay: .12s; }
#dashboard-default .stats-grid .stat-card:nth-child(4) { animation-delay: .16s; }
</style>
</head>
<!-- data-jc-chart-palette: every jcChart on the trainer side is drawn in the brand red (assets/js/jc-ui.js) -->
<body data-jc-chart-palette="red">

<div id="page-loader"></div>

<div class="app-shell">

    <!-- ══════════════════════════════════════
         SIDEBAR
    ══════════════════════════════════════ -->
    <aside class="sidebar" id="sidebar" role="navigation" aria-label="Main navigation">

        <div class="sb-logo">
            <img src="../logo.png" alt="JC Fitness" class="sidebar-logo logo-light"
                 onerror="this.style.display='none'; this.closest('.sb-logo').querySelector('.sb-logo-fallback').style.display='flex';">
            <img src="../assets/images/logo2.png" alt="JC Fitness" class="sidebar-logo logo-dark"
                 onerror="this.style.display='none'; this.closest('.sb-logo').querySelector('.logo-light').style.display='block';">
            <div class="sb-logo-fallback" style="display:none;">
                <div class="sb-logo-icon"><i class="fas fa-dumbbell"></i></div>
                <div class="sb-logo-text">
                    <span class="sb-logo-name">JC FITNESS</span>
                    <span class="sb-logo-role">Trainer Portal</span>
                </div>
            </div>
        </div>

        <!-- Profile (opens My Profile) -->
        <a class="sb-profile-card" id="sidebarProfileCard" href="#" title="My Profile"
           onclick="loadContent('my_profile.php', 'My Profile'); return false;">
            <span class="sb-profile-avatar" id="sidebarProfileAvatar">
                <?php if ($trainer_photo_url): ?>
                    <img src="<?= htmlspecialchars($trainer_photo_url) ?>" alt="" data-initials="<?= htmlspecialchars($trainer_initials) ?>" onerror="jcAvatarFallback(this)">
                <?php else: ?>
                    <span><?= htmlspecialchars($trainer_initials) ?></span>
                <?php endif; ?>
            </span>
            <span class="sb-profile-info">
                <span class="sb-profile-name"><?= htmlspecialchars($trainer_name) ?></span>
                <span class="sb-role-pill"><i class="fas fa-dumbbell" aria-hidden="true"></i> Trainer &middot; <?= htmlspecialchars($trainer['trainer_code'] ?? 'N/A') ?></span>
            </span>
        </a>

        <nav class="sb-nav">

            <div class="sb-section-label">Overview</div>

            <a class="sb-link active" href="#"
               data-url="dashboard.php" data-page="dashboard"
               onclick="showDashboard(); return false;">
                <i class="fas fa-chart-pie sb-icon"></i>
                <span>Dashboard</span>
            </a>

            <div class="sb-section-label">Members</div>

            <a class="sb-link" href="#"
               data-url="my_members.php" data-page="my_members"
               onclick="loadContent('my_members.php', 'My Members'); return false;">
                <i class="fas fa-users sb-icon"></i>
                <span>My Members</span>
                <?php if ($total_members > 0): ?>
                    <span class="sb-badge"><?= $total_members ?></span>
                <?php endif; ?>
            </a>

            <div class="sb-section-label">Training</div>

            <a class="sb-link" href="#"
               data-url="schedule_calendar.php" data-page="schedule_calendar"
               title="Today, what needs a plan, the calendar and every session"
               onclick="loadContent('schedule_calendar.php', 'Sessions'); return false;">
                <i class="fas fa-calendar-check sb-icon"></i>
                <span>Sessions</span>
                <?php if ($today_open > 0): ?>
                    <span class="sb-badge" title="<?= $today_open ?> still to do today"><?= $today_open ?></span>
                <?php endif; ?>
            </a>

            <a class="sb-link" href="#"
               data-url="create_routine.php" data-page="create_routine"
               title="Plan the workout for each booked session"
               onclick="loadContent('create_routine.php', 'Workout Planner'); return false;">
                <i class="fas fa-dumbbell sb-icon"></i>
                <span>Workout Planner</span>
                <?php if ($need_plan > 0): ?>
                    <span class="sb-badge" title="<?= $need_plan ?> session<?= $need_plan === 1 ? '' : 's' ?> this week without a plan"><?= $need_plan ?></span>
                <?php endif; ?>
            </a>
            <a class="sb-link" href="#"
               data-url="availability.php" data-page="availability"
               onclick="loadContent('availability.php', 'My Availability'); return false;">
                <i class="fas fa-clock sb-icon"></i>
                <span>My Availability</span>
                <?php if (!$has_availability): ?>
                    <span class="sb-badge">!</span>
                <?php endif; ?>
            </a>
            <div class="sb-section-label">Performance</div>

            <a class="sb-link" href="#"
               data-url="feedback_dashboard.php" data-page="feedback_dashboard"
               onclick="loadContent('feedback_dashboard.php', 'My Feedback Dashboard'); return false;">
                <i class="fas fa-star-half-alt sb-icon"></i>
                <span>My Feedback</span>
            </a>

            <div class="sb-section-label">Account</div>

            <a class="sb-link" href="#"
               data-url="my_profile.php" data-page="my_profile"
               onclick="loadContent('my_profile.php', 'My Profile'); return false;">
                <i class="fas fa-user-circle sb-icon"></i>
                <span>My Profile</span>
            </a>

            <div class="sb-section-label">Communication</div>
            <a class="sb-link" href="#"
               data-url="messages.php" data-page="messages"
               onclick="loadContent('messages.php', 'Messages'); return false;">
                <i class="fas fa-comments sb-icon"></i>
                <span>Messages</span>
                <?php if ($msg_unread_count > 0): ?>
                    <span class="sb-badge" id="sbMsgBadge"><?= $msg_unread_count > 9 ? '9+' : $msg_unread_count ?></span>
                <?php else: ?>
                    <span class="sb-badge" id="sbMsgBadge" style="display:none;">0</span>
                <?php endif; ?>
            </a>
            <a class="sb-link" href="#"
               data-url="notifications.php" data-page="notifications"
               onclick="loadContent('notifications.php', 'Notifications'); return false;">
                <i class="fas fa-bell sb-icon"></i>
                <span>Notifications</span>
                <?php /* always rendered so syncNotifState() can bring it back */ ?>
                <span class="sb-badge" id="sbNotifBadge"<?= $announcement_count > 0 ? '' : ' style="display:none;"' ?>><?= $announcement_count > 9 ? '9+' : $announcement_count ?></span>
            </a>

        </nav>

        <div class="sb-footer">
            <a class="sb-link logout" href="#"
               onclick="event.preventDefault(); confirmLogout();">
                <i class="fas fa-sign-out-alt sb-icon"></i>
                <span>Logout</span>
            </a>
        </div>

    </aside>

    <!-- Mobile overlay -->
    <div class="sb-overlay" id="sbOverlay" onclick="closeSidebar()"></div>

    <!-- ══════════════════════════════════════
         MAIN COLUMN
    ══════════════════════════════════════ -->
    <div class="main-col">

        <header class="topbar">
            <div class="topbar-left">
                <button class="hamburger" id="hamburgerBtn" aria-label="Open navigation" onclick="openSidebar()">
                    <i class="fas fa-bars"></i>
                </button>
                <div class="topbar-title">
                    <h6 id="headerTitle">JC Fitness Gym Management Information System</h6>
                    <small id="headerSubtitle"><?= htmlspecialchars($trainer['branch_name'] ?? 'JC Fitness') ?></small>
                </div>
            </div>

            <div class="topbar-right">
                <button class="icon-btn" id="themeToggle" aria-label="Toggle theme" title="Toggle dark mode">
                    <i class="fas fa-moon" id="themeIcon"></i>
                </button>

                <!-- ── Notification Bell ── -->
                <div class="notif-bell-wrap" id="notifBellWrap">
                    <button class="icon-btn" id="notifBellBtn"
                            aria-label="<?= $notif_unread_count > 0 ? $notif_unread_count.' unread notifications' : 'Notifications' ?>"
                            title="Notifications" aria-haspopup="true" aria-expanded="false"
                            onclick="toggleNotifDropdown(event)">
                        <i class="fas fa-bell"></i>
                        <?php if ($notif_unread_count > 0): ?>
                        <span class="notif-badge" id="notifBadge"><?= $notif_unread_count > 9 ? '9+' : $notif_unread_count ?></span>
                        <?php else: ?>
                        <span class="notif-badge" id="notifBadge" style="display:none;">0</span>
                        <?php endif; ?>
                    </button>

                    <div class="notif-dropdown" id="notifDropdown" role="menu" aria-label="Notifications">
                        <div class="notif-dd-header">
                            <div class="notif-dd-title">
                                <i class="fas fa-bell"></i> Notifications
                                <span class="notif-dd-new" id="notifDdNew"<?= $notif_unread_count > 0 ? '' : ' style="display:none;"' ?>><?= $notif_unread_count ?> new</span>
                            </div>
                            <button class="notif-dd-markall" onclick="markAllNotifsRead(event)"<?= $notif_unread_count > 0 ? '' : ' style="display:none;"' ?>>Mark all read</button>
                        </div>

                        <?php /* rows are rendered by the NOTIFICATION BELL script from $notif_bell_json */ ?>
                        <div class="notif-dd-list" id="notifDdList"></div>

                        <div class="notif-dd-footer">
                            <a href="#" onclick="closeNotifDropdown(); loadContent('notifications.php','Notifications'); return false;">
                                View all notifications <i class="fas fa-arrow-right"></i>
                            </a>
                        </div>
                    </div>
                </div>
                <!-- ── End Notification Bell ── -->

                <?= jcHeaderClockHtml() /* today's date and time — who is signed in shows in the sidebar */ ?>
            </div>
        </header>

        <!-- ══════════════════════════════════════
             DYNAMIC CONTENT AREA
        ══════════════════════════════════════ -->
        <main class="content-area" id="content-area">

            <div class="content-loader" id="contentLoader">
                <div class="spin-ring"></div>
                <span>Loading…</span>
            </div>

            <!-- ─────────────────────────────────────────────────
                 DEFAULT DASHBOARD VIEW
            ───────────────────────────────────────────────── -->
            <div id="dashboard-default"<?= !empty($_GET['p']) && $_GET['p'] !== 'dashboard.php' ? ' style="display:none"' : '' ?>>

                <div class="page-title">
                    <h2>
                        <i class="fas fa-chart-pie"></i>
                        Trainer Dashboard
                    </h2>
                    <p><?= htmlspecialchars($trainer['branch_name'] ?? 'JC Fitness') ?> &mdash;
                       Welcome back, <?= htmlspecialchars($session ? $session->getUserName() : 'User') ?></p>
                </div>

                <?php if ($session_alerts): $n_alerts = count($session_alerts); ?>
                <!-- Booked sessions that need a new time (Move opens the shared picker right here) -->
                <div class="card mb-4 trn-alert-card" data-alert-card data-alert-count="<?= $n_alerts ?>">
                    <div class="card-header">
                        <div class="card-header-title">
                            <i class="fas fa-calendar-xmark" style="color:var(--warning)"></i>
                            <span data-alert-title><?= $n_alerts ?> booked session<?= $n_alerts === 1 ? ' needs' : 's need' ?> a new time</span>
                        </div>
                        <a href="#" class="card-header-action"
                           onclick="loadContent('schedule_calendar.php', 'Sessions'); return false;">
                            Open Sessions <i class="fas fa-arrow-right"></i>
                        </a>
                    </div>
                    <div class="card-body p-0">
                        <p class="trn-alert-sub">You're not available for <?= $n_alerts === 1 ? 'it' : 'these' ?> any more, and your member<?= $n_alerts === 1 ? ' sees' : 's see' ?> this alert too. Move each one to a time inside your hours, or cancel it.</p>
                        <ul class="trn-alert-list">
                            <?php foreach ($session_alerts as $a): ?>
                            <li data-alert-sid="<?= (int)$a['session_id'] ?>">
                                <div class="trn-alert-when"><?= htmlspecialchars(date('D, M j', strtotime($a['date']))) ?><small><?= htmlspecialchars(jcAvailRangeLabel($a['start'], $a['end'])) ?></small></div>
                                <div class="trn-alert-who"><strong><?= htmlspecialchars($a['member_name']) ?></strong><span><?= htmlspecialchars(jcSessionAlertWhy($a, 'trainer')) ?></span></div>
                                <a href="#" class="btn btn-danger btn-sm"
                                   onclick="TR.move(<?= (int)$a['session_id'] ?>); return false;">
                                    <i class="fas fa-calendar-day"></i> Move
                                </a>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                        <?php if ($n_alerts > 5): ?>
                        <a href="#" class="trn-alert-more" onclick="loadContent('schedule_calendar.php', 'Sessions'); return false;">See all in Sessions <i class="fas fa-arrow-right"></i></a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Availability reminder -->
                <?php if (!$has_availability): ?>
                <div class="alert alert-info">
                    <i class="fas fa-clock"></i>
                    <div>
                        <strong>Set your weekly availability</strong> so smart scheduling works correctly.
                        Members can only be booked during your available hours.
                    </div>
                    <a href="#" class="btn btn-info"
                       onclick="loadContent('availability.php', 'My Availability'); return false;">
                        <i class="fas fa-clock"></i> Set Availability
                    </a>
                </div>
                <?php endif; ?>

                <!-- Needs attention: sessions still to record, sessions this week without a plan -->
                <?php if ($to_record > 0 || $need_plan > 0): ?>
                <div class="tr-attn jc-staff" style="margin-bottom:var(--jc-space-6)" role="list" aria-label="Needs attention">
                    <?php if ($to_record > 0): ?>
                    <a href="#" class="tr-attn-chip tr-attn-chip--warn" role="listitem" onclick="loadContent('schedule_calendar.php', 'Sessions'); return false;">
                        <i class="fas fa-clipboard-check" aria-hidden="true"></i><b><?= $to_record ?></b> past session<?= $to_record === 1 ? '' : 's' ?> to record
                    </a>
                    <?php endif; ?>
                    <?php if ($need_plan > 0): ?>
                    <a href="#" class="tr-attn-chip tr-attn-chip--warn" role="listitem" onclick="loadContent('create_routine.php', 'Workout Planner'); return false;">
                        <i class="fas fa-dumbbell" aria-hidden="true"></i><b><?= $need_plan ?></b> session<?= $need_plan === 1 ? '' : 's' ?> this week without a plan
                    </a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <!-- Stats Grid -->
                <div class="stats-grid">
                    <div class="stat-card">
                        <div class="stat-card-head">
                            <div>
                                <div class="stat-label">Active Members</div>
                                <div class="stat-value"><?= $total_members ?></div>
                            </div>
                            <div class="stat-icon"><i class="fas fa-users"></i></div>
                        </div>
                        <div class="stat-footer">Assigned to you</div>
                    </div>

                    <div class="stat-card">
                        <div class="stat-card-head">
                            <div>
                                <div class="stat-label">Today's Sessions</div>
                                <div class="stat-value"><?= $today_sessions ?></div>
                            </div>
                            <div class="stat-icon" style="color:#0dcaf0"><i class="fas fa-calendar-day"></i></div>
                        </div>
                        <div class="stat-footer">Scheduled for today</div>
                    </div>

                    <div class="stat-card" id="statSwitchCard">
                        <div class="stat-card-head">
                            <div>
                                <div class="stat-label">
                                    <div class="stat-switch" role="tablist" aria-label="Choose stat to display">
                                        <button type="button" class="stat-switch-btn active" data-metric="sessions" onclick="switchTrainerStat('sessions')">Sessions</button>
                                        <button type="button" class="stat-switch-btn" data-metric="hours" onclick="switchTrainerStat('hours')">Hours</button>
                                    </div>
                                </div>
                                <div class="stat-value" id="statSwitchValue"
                                     data-sessions="<?= $completed_month ?>" data-sessions-footer="Sessions completed"
                                     data-hours="<?= $hours_month ?>" data-hours-footer="Hours trained this month"
                                ><?= $completed_month ?></div>
                            </div>
                            <div class="stat-icon" id="statSwitchIcon" style="color:#198754"><i class="fas fa-check-circle"></i></div>
                        </div>
                        <div class="stat-footer" id="statSwitchFooter">Sessions completed</div>
                    </div>

                    <div class="stat-card" style="cursor:pointer" onclick="loadContent('create_routine.php', 'Workout Planner')" title="Open the Workout Planner">
                        <div class="stat-card-head">
                            <div>
                                <div class="stat-label">Need a Plan</div>
                                <div class="stat-value"><?= $need_plan ?></div>
                            </div>
                            <div class="stat-icon" style="color:var(--warning)"><i class="fas fa-dumbbell"></i></div>
                        </div>
                        <?php if ($need_plan > 0): ?>
                        <div class="stat-footer warn">
                            <i class="fas fa-exclamation-circle me-1"></i>Sessions this week without a workout
                        </div>
                        <?php else: ?>
                        <div class="stat-footer">Every session this week is planned</div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Today + the next 7 days: the same rows and next-step buttons as Sessions -->
                <div class="jc-grid-2 jc-grid-2--xxl jc-staff" style="margin-bottom:var(--jc-space-7);align-items:start">
                    <section class="tr-card" aria-labelledby="homeTodayTitle">
                        <div class="tr-card-head">
                            <h3 class="tr-card-title" id="homeTodayTitle"><i class="fa-solid fa-sun" aria-hidden="true"></i>Today · <?= htmlspecialchars(date('l, M j')) ?></h3>
                            <a href="#" class="tr-link" onclick="loadContent('schedule_calendar.php', 'Sessions'); return false;">Open Sessions <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
                        </div>
                        <?php if ($today_rows): $home_marks = trNowMarks($today_rows); ?>
                        <div class="tr-rows"><?php foreach ($today_rows as $r) echo trRowHtml($r, ['today' => $today_date, 'now' => $home_marks[(int)$r['session_id']] ?? null]); ?></div>
                        <?php else: ?>
                        <div class="tr-empty"><i class="fa-solid fa-mug-hot"></i><b>No sessions today</b><p>Plan the week ahead, or book someone in.</p>
                            <button type="button" class="jc-btn jc-btn--secondary" onclick="TR.book({})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Book a session</button></div>
                        <?php endif; ?>
                    </section>

                    <section class="tr-card" aria-labelledby="homeNextTitle">
                        <div class="tr-card-head">
                            <h3 class="tr-card-title" id="homeNextTitle"><i class="fa-solid fa-calendar-week" aria-hidden="true"></i>Next 7 days</h3>
                            <span class="tr-card-count"><?= count($week_rows) ?> booked<?= $week_rows ? ' · ' . count(array_filter($week_rows, fn($r) => !trHasPlan($r))) . ' without a plan' : '' ?></span>
                        </div>
                        <?php if ($week_rows): ?>
                        <div class="tr-rows"><?php foreach (array_slice($week_rows, 0, 6) as $r) echo trRowHtml($r, ['today' => $today_date, 'show_date' => true]); ?></div>
                        <?php if (count($week_rows) > 6): ?>
                        <div style="padding:10px 20px;border-top:1px solid var(--jc-border)"><a href="#" class="tr-link" onclick="loadContent('schedule_calendar.php', 'Sessions'); return false;">See all <?= count($week_rows) ?> in Sessions <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a></div>
                        <?php endif; ?>
                        <?php else: ?>
                        <div class="tr-empty"><i class="fa-regular fa-calendar"></i><b>Nothing booked for the next 7 days</b><p>Book your members in — then plan each workout.</p>
                            <button type="button" class="jc-btn jc-btn--primary" onclick="TR.book({})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Book a session</button></div>
                        <?php endif; ?>
                    </section>
                </div>

                <!-- My Active Members -->
                <div class="card">
                    <div class="card-header">
                        <div class="card-header-title">
                            <i class="fas fa-users"></i>
                            My Active Members
                        </div>
                        <a href="#" class="card-header-action"
                           onclick="loadContent('my_members.php', 'My Members'); return false;">
                            View all <i class="fas fa-arrow-right"></i>
                        </a>
                    </div>
                    <?php if (count($members) > 0): ?>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Code</th>
                                        <th>Member</th>
                                        <th>Goal</th>
                                        <th>Level</th>
                                        <th>Plan</th>
                                        <th>Next session</th>
                                        <th><span class="visually-hidden">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($members as $m): ?>
                                    <tr>
                                        <td>
                                            <code style="font-size:12px;color:var(--text-muted);background:var(--surface-2);padding:2px 6px;border-radius:4px;border:1px solid var(--border)">
                                                <?= htmlspecialchars($m['member_code']) ?>
                                            </code>
                                        </td>
                                        <td>
                                            <div style="font-weight:600"><?= htmlspecialchars($m['first_name'].' '.$m['last_name']) ?></div>
                                            <small style="color:var(--text-muted)"><?= htmlspecialchars($m['email']) ?></small>
                                        </td>
                                        <td style="font-size:13px;color:var(--text-muted)">
                                            <?= ucfirst(str_replace('_',' ',$m['fitness_goal'] ?? '—')) ?>
                                        </td>
                                        <td>
                                            <span class="badge badge-neutral"><?= ucfirst($m['fitness_level'] ?? 'Beginner') ?></span>
                                        </td>
                                        <td style="font-size:13px;color:var(--text-muted)">
                                            <?= htmlspecialchars($m['plan_name'] ?? 'No Plan') ?>
                                        </td>
                                        <?php $nx = $member_next[(int)$m['next_sid']] ?? null; ?>
                                        <td style="font-size:13px">
                                            <?php if ($nx): ?>
                                                <div style="font-weight:600"><?= htmlspecialchars(trDayLabel($nx['session_date'], $today_date)) ?> · <?= date('g:i A', strtotime($nx['start_time'])) ?></div>
                                                <?php if (trHasPlan($nx)): ?>
                                                <span class="badge badge-success"><i class="fas fa-dumbbell me-1"></i><?= htmlspecialchars(trDec($nx['plan_focus'] ?: $nx['plan_name']) ?: 'Planned') ?></span>
                                                <?php else: ?>
                                                <span class="badge badge-warning">No plan yet</span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span style="color:var(--text-muted)">Nothing booked</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="jc-staff" style="white-space:nowrap;text-align:right">
                                            <?php if ($nx): $na = trNextAction($nx); ?>
                                                <?= trActionButton($nx, $na) ?>
                                            <?php else: ?>
                                                <button type="button" class="jc-btn jc-btn--sm jc-btn--secondary" onclick="TR.book({member_id: <?= (int)$m['member_id'] ?>})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Book</button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="card-body">
                        <div class="empty-state">
                            <i class="fas fa-users"></i>
                            <p>No members assigned yet</p>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

            </div><!-- /#dashboard-default -->
        </main>

    </div><!-- /.main-col -->
</div><!-- /.app-shell -->

<script>
/* ═══════════════════════════════════════════════════════
   DYNAMIC CONTENT LOADER
═══════════════════════════════════════════════════════ */
/* Pages that sit under a sidebar item (the item stays highlighted) and their tab titles */
const TR_PARENT = { record_session: 'schedule_calendar', sessions: 'schedule_calendar', member_progress: 'my_members' };
const TR_TITLES = {
    schedule_calendar: 'Sessions', create_routine: 'Workout Planner', record_session: 'Record Session',
    my_members: 'My Members', member_progress: 'Member Progress', availability: 'My Availability',
    feedback_dashboard: 'My Feedback', my_profile: 'My Profile', messages: 'Messages', notifications: 'Notifications'
};
let trLoadSeq = 0;
window.trCurrentUrl = null;

function trPageKey(url) { return String(url || '').split('?')[0].split('#')[0].split('/').pop().replace('.php', ''); }

function trSetActive(url) {
    const key = trPageKey(url);
    const want = TR_PARENT[key] || key;
    document.querySelectorAll('.sb-link').forEach(link => {
        link.classList.toggle('active', link.getAttribute('data-page') === want);
    });
}

/* Leaving the page now? A page with unsaved work (the Workout Planner) sets window.trLeaveGuard. */
function trCanLeave() {
    if (typeof window.trLeaveGuard !== 'function') return Promise.resolve(true);
    const msg = window.trLeaveGuard();
    if (!msg) return Promise.resolve(true);
    if (window.TR) return TR.confirm({ title: 'Leave this page?', text: msg, confirmText: 'Leave without saving', cancelText: 'Stay', variant: 'warning' });
    return Promise.resolve(window.confirm(msg));
}

/* Everything one page leaves behind goes when the next one opens. */
function trSpaCleanup() {
    document.querySelectorAll('[data-spa-temp]').forEach(n => n.remove());
    document.body.classList.remove('tr-has-foot');
    if (document.body.style.overflow === 'hidden' && !document.getElementById('sidebar').classList.contains('open')) document.body.style.overflow = '';
    window.trAfterChange = null;
    window.trLeaveGuard = null;
    if (window.jcDropdownClose) window.jcDropdownClose();
}

/**
 * Load a page into the content area.
 * opts.fromPop: called from Back/Forward (don't add a history entry) · opts.replace: replace the entry ·
 * opts.force: skip the unsaved-work check
 */
function loadContent(url, pageTitle, opts) {
    opts = opts || {};
    if (!url) return;
    if (url === 'dashboard.php') { showDashboard(opts); return; }
    if (!opts.force) {
        trCanLeave().then(ok => { if (ok) loadContent(url, pageTitle, Object.assign({}, opts, { force: true })); else if (opts.fromPop) trPushState(window.trCurrentUrl, true); });
        return;
    }

    const contentArea = document.getElementById('content-area');
    const defaultView = document.getElementById('dashboard-default');
    const loader      = document.getElementById('contentLoader');
    const topLoader   = document.getElementById('page-loader');
    const seq = ++trLoadSeq;   // only the newest request may fill the page (no stacked pages on quick clicks)

    trSpaCleanup();
    topLoader.className = 'loading';
    loader.classList.add('visible');
    if (defaultView) defaultView.style.display = 'none';
    const prev = document.getElementById('dynamic-content');
    if (prev) prev.remove();

    window.trCurrentUrl = url;
    trSetActive(url);
    const key = trPageKey(url);
    document.title = (TR_TITLES[key] || pageTitle || 'Trainer') + ' · JC Fitness';
    if (!opts.fromPop) trPushState(url, !!opts.replace);
    closeSidebar();
    window.scrollTo({ top: 0, behavior: 'instant' });

    fetch(url, { credentials: 'same-origin' })
        .then(r => {
            // a dead session lands on the sign-in page: go there instead of drawing it inside the shell
            if (r.redirected && /login|logout/i.test(r.url)) { window.location.href = r.url; throw new Error('redirected'); }
            if (!r.ok) throw new Error(`HTTP ${r.status}`);
            return r.text();
        })
        .then(html => {
            if (seq !== trLoadSeq) return;
            loader.classList.remove('visible');
            topLoader.className = 'done';
            setTimeout(() => { topLoader.className = ''; }, 400);

            const wrapper = document.createElement('div');
            wrapper.id = 'dynamic-content';
            wrapper.style.animation = 'fadeUp .3s ease both';
            // fill-mode "both" keeps the end-keyframe's transform applied forever,
            // which makes this wrapper a containing block for any position:fixed
            // modal inside the loaded content (traps it/its backdrop to this box
            // instead of the viewport — the "gray screen" bug). Clear it once the
            // entrance animation finishes.
            wrapper.addEventListener('animationend', () => { wrapper.style.animation = ''; }, { once: true });
            wrapper.innerHTML = html;
            contentArea.appendChild(wrapper);

            // Re-execute injected <script> tags
            wrapper.querySelectorAll('script').forEach(old => {
                const s = document.createElement('script');
                if (old.src) { s.src = old.src; s.async = false; }
                else { s.textContent = old.textContent; }
                document.head.appendChild(s);
                setTimeout(() => s.remove(), 0);
            });
        })
        .catch(err => {
            if (seq !== trLoadSeq || err.message === 'redirected') return;
            loader.classList.remove('visible');
            topLoader.className = 'done';
            setTimeout(() => { topLoader.className = ''; }, 400);

            const wrapper = document.createElement('div');
            wrapper.id = 'dynamic-content';
            wrapper.innerHTML = `
                <div style="text-align:center;padding:64px 20px;color:var(--text-muted);">
                    <i class="fas fa-exclamation-circle"
                       style="font-size:36px;color:var(--red);display:block;margin-bottom:14px;opacity:.7;"></i>
                    <p style="font-size:14px;font-weight:500;margin-bottom:6px;">Failed to load content</p>
                    <small style="font-size:12px;color:var(--text-light);">${err.message}</small>
                    <div style="margin-top:14px"><button type="button" class="btn btn-sm btn-outline-secondary" onclick="trReload()">Try again</button></div>
                </div>`;
            contentArea.appendChild(wrapper);
        });
}

/* Reload the page on screen (after a change, or "Try again") */
window.trReload = function () {
    if (window.trCurrentUrl) loadContent(window.trCurrentUrl, '', { replace: true, force: true });
    else { trHomeAt = 0; showDashboard({ replace: true, force: true }); }
};

/* Browser history: ?p=<page> per page, so Back/Forward and refresh land where you were */
function trPushState(url, replace) {
    const target = url ? '?p=' + encodeURIComponent(url) : location.pathname;
    const state = { trUrl: url || null };
    try {
        if (replace) history.replaceState(state, '', target);
        else if (!history.state || history.state.trUrl !== state.trUrl) history.pushState(state, '', target);
    } catch (e) { /* file:// or a sandbox: navigation still works without history */ }
}
window.addEventListener('popstate', e => {
    const url = e.state && e.state.trUrl;
    if (url) loadContent(url, '', { fromPop: true });
    else showDashboard({ fromPop: true });
});
window.addEventListener('beforeunload', e => {
    const msg = typeof window.trLeaveGuard === 'function' ? window.trLeaveGuard() : null;
    if (msg) { e.preventDefault(); e.returnValue = msg; return msg; }
});

/* ═══════════════════════════════════════════════════════
   SWITCHABLE STAT CARD (Sessions ⇄ Hours)
═══════════════════════════════════════════════════════ */
function switchTrainerStat(metric) {
    const card = document.getElementById('statSwitchCard');
    if (!card) return;

    card.querySelectorAll('.stat-switch-btn').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.metric === metric);
    });

    const valueEl  = document.getElementById('statSwitchValue');
    const footerEl = document.getElementById('statSwitchFooter');
    const iconEl   = document.getElementById('statSwitchIcon');

    valueEl.textContent  = valueEl.dataset[metric];
    footerEl.textContent = valueEl.dataset[metric + 'Footer'];

    if (metric === 'hours') {
        iconEl.style.color = '#0dcaf0';
        iconEl.innerHTML = '<i class="fas fa-clock"></i>';
    } else {
        iconEl.style.color = '#198754';
        iconEl.innerHTML = '<i class="fas fa-check-circle"></i>';
    }
}

function showDashboard(opts) {
    opts = opts || {};
    if (!opts.force) {
        trCanLeave().then(ok => { if (ok) showDashboard(Object.assign({}, opts, { force: true })); else if (opts.fromPop) trPushState(window.trCurrentUrl, true); });
        return;
    }
    trLoadSeq++;   // a page still loading must not land on top of the home
    trSpaCleanup();
    const defaultView = document.getElementById('dashboard-default');
    const prev = document.getElementById('dynamic-content');
    if (prev) prev.remove();
    document.getElementById('contentLoader').classList.remove('visible');
    if (defaultView) defaultView.style.display = '';

    window.trCurrentUrl = null;
    trSetActive('dashboard.php');
    document.title = 'Trainer Dashboard · JC Fitness';
    if (!opts.fromPop) trPushState(null, !!opts.replace);
    closeSidebar();
    window.scrollTo({ top: 0, behavior: 'instant' });
    trRefreshHome();
}

/* The home is drawn with the shell; coming back to it fetches it again in the
   background, so today's rows, counts and badges follow what was just done. */
let trHomeAt = Date.now();
function trRefreshHome() {
    if (Date.now() - trHomeAt < 4000) return;
    trHomeAt = Date.now();
    fetch('dashboard.php?_t=' + Date.now(), { credentials: 'same-origin' })
        .then(r => (r.ok && !r.redirected) ? r.text() : Promise.reject())
        .then(html => {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const fresh = doc.getElementById('dashboard-default');
            const cur = document.getElementById('dashboard-default');
            if (fresh && cur && !window.trCurrentUrl) cur.innerHTML = fresh.innerHTML;
            // sidebar badges (Sessions / Workout Planner) follow too
            ['schedule_calendar', 'create_routine'].forEach(page => {
                const a = document.querySelector('.sb-link[data-page="' + page + '"]');
                const b = doc.querySelector('.sb-link[data-page="' + page + '"]');
                if (a && b) {
                    const ob = a.querySelector('.sb-badge'), nb = b.querySelector('.sb-badge');
                    if (ob) ob.remove();
                    if (nb) a.appendChild(nb);
                }
            });
        })
        .catch(() => {});
}
/* After a no-show / cancel / booking made from the home itself */
window.trHomeChanged = function () { trHomeAt = 0; if (!window.trCurrentUrl) trRefreshHome(); };

/* ═══════════════════════════════════════════════════════
   SIDEBAR MOBILE TOGGLE
═══════════════════════════════════════════════════════ */
function openSidebar() {
    document.getElementById('sidebar').classList.add('open');
    document.getElementById('sbOverlay').classList.add('visible');
    document.body.style.overflow = 'hidden';
}
function closeSidebar() {
    document.getElementById('sidebar').classList.remove('open');
    document.getElementById('sbOverlay').classList.remove('visible');
    document.body.style.overflow = '';
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSidebar(); });

/* ═══════════════════════════════════════════════════════
   DARK MODE
═══════════════════════════════════════════════════════ */
/* Handled by assets/js/jc-ui.js (one "jcf-theme" key, #themeToggle). */

/* ═══════════════════════════════════════════════════════
   LOGOUT CONFIRMATION
═══════════════════════════════════════════════════════ */
function confirmLogout() {
    Swal.fire({
        title: 'Ready to Leave?',
        text: 'Are you sure you want to logout?',
        icon: 'question',
        iconHtml: window.JC_CONFIRM_ICON,
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Yes, logout',
        cancelButtonText: 'Cancel',
        background: 'var(--surface)',
        color: 'var(--text)'
    }).then(result => {
        if (result.isConfirmed) window.location.href = '../logout.php';
    });
}

/* ═══════════════════════════════════════════════════════
   NOTIFICATION BELL
═══════════════════════════════════════════════════════ */
(function() {
    var badge       = document.getElementById('notifBadge');
    var dropdown    = document.getElementById('notifDropdown');
    var bellBtn     = document.getElementById('notifBellBtn');
    var list        = document.getElementById('notifDdList');
    // Rows come from notification_helpers.php (same shape as the page's).
    var BELL        = <?= $notif_bell_json ?> || { items: [], cats: {}, unread: 0, latest_id: 0, now: Math.floor(Date.now() / 1000) };
    var BELL_MAX    = 12;
    var CATS        = BELL.cats;
    var items       = BELL.items;
    var unreadCount = BELL.unread;
    var latestId    = BELL.latest_id;
    var skew        = Date.now() - BELL.now * 1000;   // client clock minus server clock

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function relTime(n) {
        var s = Math.max(0, (Date.now() - skew) / 1000 - n.ts);
        if (s < 60)     return 'Just now';
        if (s < 3600)   return Math.floor(s / 60) + 'm ago';
        if (s < 86400)  return Math.floor(s / 3600) + 'h ago';
        if (s < 604800) return Math.floor(s / 86400) + 'd ago';
        return n.date;
    }
    function byId(id) { for (var i = 0; i < items.length; i++) if (items[i].k === id) return items[i]; return null; }

    function renderList() {
        if (!items.length) {
            list.innerHTML = '<div class="notif-dd-empty"><i class="fas fa-bell-slash"></i>You\'re all caught up!</div>';
            return;
        }
        list.innerHTML = items.map(function(n) {
            var cat  = CATS[n.cat] || { label: 'Other', tone: 'gray' };
            var prio = n.prio ? '<span class="notif-dd-prio notif-dd-prio--' + n.prio.toLowerCase() + '">' +
                                (n.prio === 'Urgent' ? '<i class="fas fa-bolt"></i>' : '') + esc(n.prio) + '</span>' : '';
            return '<div class="notif-dd-item' + (n.unread ? ' unread' : '') + '" data-id="' + n.k + '" data-tone="' + cat.tone + '"' +
                        ' role="menuitem" tabindex="0" aria-label="' + esc((n.unread ? 'Unread: ' : '') + n.subject) + '">' +
                '<div class="notif-dd-icon"><i class="fas ' + n.icon + '"></i></div>' +
                '<div class="notif-dd-body">' +
                    '<div class="notif-dd-subject"><span class="notif-dd-subject-text">' + esc(n.subject) + '</span>' + prio + '</div>' +
                    '<div class="notif-dd-msg">' + esc(n.message.length > 220 ? n.message.slice(0, 220) + '…' : n.message) + '</div>' +
                    '<div class="notif-dd-time" title="' + esc(n.when) + '">' + esc(relTime(n)) + ' · ' + esc(cat.label) + '</div>' +
                '</div>' +
            '</div>';
        }).join('');
    }
    function render() { renderList(); updateBadge(); }

    function post(fields) {
        var fd = new FormData();
        Object.keys(fields).forEach(function(k) { fd.append(k, fields[k]); });
        return fetch('notifications.php', { method: 'POST', body: fd }).catch(function(){});
    }

    function toggleNotifDropdown(e) {
        e.stopPropagation();
        var isOpen = dropdown.classList.toggle('open');
        if (bellBtn) bellBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        if (isOpen) {
            renderList(); // fresh "5m ago" labels
            var first = dropdown.querySelector('.notif-dd-item');
            if (first) first.focus();
        }
    }
    function closeNotifDropdown() {
        dropdown.classList.remove('open');
        if (bellBtn) bellBtn.setAttribute('aria-expanded', 'false');
    }
    document.addEventListener('click', function(e) {
        if (!document.getElementById('notifBellWrap')?.contains(e.target)) {
            closeNotifDropdown();
        }
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && dropdown.classList.contains('open')) {
            closeNotifDropdown();
            bellBtn?.focus();
        }
    });

    function updateBadge() {
        if (!badge) return;
        if (unreadCount <= 0) {
            badge.style.display = 'none';
        } else {
            badge.style.display = 'flex';
            badge.textContent = unreadCount > 9 ? '9+' : unreadCount;
        }
        if (bellBtn) bellBtn.setAttribute('aria-label', unreadCount > 0 ? (unreadCount + ' unread notifications') : 'Notifications');
        // Sync sidebar badge
        var sbBadge = document.getElementById('sbNotifBadge');
        if (sbBadge) {
            if (unreadCount <= 0) sbBadge.style.display = 'none';
            else { sbBadge.style.display = ''; sbBadge.textContent = unreadCount > 9 ? '9+' : unreadCount; }
        }
        // Dropdown header: "N new" chip + "Mark all read"
        var ddNew = document.getElementById('notifDdNew');
        if (ddNew) { ddNew.textContent = unreadCount + ' new'; ddNew.style.display = unreadCount > 0 ? '' : 'none'; }
        var ddMarkAll = document.querySelector('.notif-dd-markall');
        if (ddMarkAll) ddMarkAll.style.display = unreadCount > 0 ? '' : 'none';
    }

    // Called by notifications.php after it reads/deletes rows, so the bell,
    // its dropdown and the sidebar badge don't wait for a reload to catch up.
    window.syncNotifState = function(count, readIds, deletedIds) {
        unreadCount = Math.max(0, parseInt(count) || 0);
        (readIds || []).forEach(function(id) { var n = byId(+id); if (n) n.unread = false; });
        var gone = {};
        (deletedIds || []).forEach(function(id) { gone[+id] = true; });
        items = items.filter(function(n) { return !gone[n.k]; });
        render();
        if ((deletedIds || []).length) window.refreshNotifBadge(); // refill the list
    };

    // A feed payload (notifications.php?action=feed) — from our own poll, or
    // handed over by the open Notifications page so it isn't fetched twice.
    window.jcBellFeed = function(d) {
        if (!d || !d.success) return;
        var grew = d.latest_id > latestId || d.unread > unreadCount;
        items       = d.items.slice(0, BELL_MAX).map(function(n) { return Object.assign({}, n); });
        unreadCount = d.unread;
        latestId    = d.latest_id;
        skew        = Date.now() - d.now * 1000;
        render();
        if (grew && bellBtn) {
            bellBtn.style.color = 'var(--red)';
            setTimeout(function(){ bellBtn.style.color = ''; }, 2500);
        }
    };
    window.refreshNotifBadge = function() {
        return fetch('notifications.php?action=feed&limit=' + BELL_MAX)
            .then(function(r){ return r.json(); })
            .then(window.jcBellFeed)
            .catch(function(){});
    };

    // Click an item → mark it read, then open it: a chat opens its thread,
    // anything else opens on the Notifications page (expanded, in place if
    // that page is already showing).
    function handleNotifClick(n) {
        closeNotifDropdown();
        if (n.unread) {
            n.unread = false;
            unreadCount = Math.max(0, unreadCount - 1);
            render();
            post({ action: 'mark_notif_read', ids: n.k });
        }
        if (n.cat === 'messages' && n.cta) {
            loadContent(n.cta.page, n.cta.title);
        } else if (!(typeof window.jcNotifPageSync === 'function' && window.jcNotifPageSync({ focus: n.k }))) {
            window.jcNotifFocus = n.k;
            loadContent('notifications.php', 'Notifications');
        }
    }
    list.addEventListener('click', function(e) {
        var el = e.target.closest('.notif-dd-item');
        var n  = el ? byId(+el.dataset.id) : null;
        if (n) handleNotifClick(n);
    });
    list.addEventListener('keydown', function(e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        var el = e.target.closest('.notif-dd-item');
        var n  = el ? byId(+el.dataset.id) : null;
        if (n) { e.preventDefault(); handleNotifClick(n); }
    });

    function markAllNotifsRead(e) {
        e.stopPropagation();
        items.forEach(function(n) { n.unread = false; });
        unreadCount = 0;
        render();
        post({ action: 'mark_notif_read', all: '1' });
        if (typeof window.jcNotifPageSync === 'function') window.jcNotifPageSync({ readAll: true });
    }

    // Expose for inline onclick handlers
    window.toggleNotifDropdown = toggleNotifDropdown;
    window.closeNotifDropdown  = closeNotifDropdown;
    window.markAllNotifsRead   = markAllNotifsRead;

    // Every 60s: a cheap unread-count + newest-id check, and a fresh list only
    // when something changed. The Notifications page polls for both while
    // it's open, so stand down then.
    setInterval(function() {
        if (document.hidden || document.getElementById('tnRoot')) return;
        fetch('notifications.php?action=poll_unread')
        .then(function(r){ return r.json(); })
        .then(function(data) {
            if (!data || !data.success) return;
            if (data.unread_count !== unreadCount || data.latest_id !== latestId) window.refreshNotifBadge();
        }).catch(function(){});
    }, 60000);

    render();
}());

// Note: the sidebar's #sbMsgBadge is kept in sync by chat_widget.php's own
// poll loop (included below) — no separate poller needed here.

/* First load: a refresh or a saved link (?p=page.php…) reopens that page, and
   Back from there returns to the home instead of leaving the app. */
(function () {
    const p = new URLSearchParams(location.search).get('p');
    if (p && /^[a-z_]+\.php(\?[^#]*)?$/i.test(p) && p !== 'dashboard.php') loadContent(p, '', { replace: true, force: true });
    else trPushState(null, true);
})();
</script>
<?php
// chat_widget.php — floating Messenger-style bubble for chatting with
// assigned members (conversation list + thread), included exactly like
// member/chat_widget.php.
include __DIR__ . '/chat_widget.php';
?>
</body>
</html>
