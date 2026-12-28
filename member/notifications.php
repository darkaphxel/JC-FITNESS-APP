<?php
// ============================================
// NOTIFICATIONS - SPA COMPATIBLE with SweetAlert2
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['member']);

$user_id = $session->getUserId();
$db = Database::getInstance();

// Check if this is an AJAX request
$is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
// Fragment only — a direct visit (bookmark, email link) opens it inside the portal shell.
if (!$is_ajax) {
    header('Location: dashboard.php?page=notifications');
    exit();
}

// Get member details
$member = $db->query("SELECT m.*, u.first_name, u.last_name
                      FROM members m
                      JOIN users u ON m.user_id = u.user_id
                      WHERE m.user_id = :user_id")
             ->bind(':user_id', $user_id)
             ->single();

// Handle AJAX actions
if ($is_ajax && isset($_GET['action'])) {
    header('Content-Type: application/json');

    // Bulk actions POST {"ids": [...]}; every query below is also scoped to
    // this user, so foreign ids simply match nothing.
    $posted_ids = function () {
        $payload = json_decode(file_get_contents('php://input'), true);
        $ids = isset($payload['ids']) && is_array($payload['ids']) ? $payload['ids'] : [];
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    };
    $bind_ids = function ($sql_prefix, $ids) use ($db, $user_id) {
        $query = $db->query($sql_prefix . " AND notification_id IN (" .
            implode(',', array_map(function($i) { return ":id{$i}"; }, array_keys($ids))) . ")");
        $query->bind(':user_id', $user_id);
        foreach ($ids as $i => $id) {
            $query->bind(":id{$i}", $id);
        }
        return $query;
    };

    switch ($_GET['action']) {
        case 'mark_read':
            if (isset($_GET['id'])) {
                $db->query("UPDATE notifications SET status = 'Read', read_at = NOW()
                            WHERE notification_id = :id AND user_id = :user_id")
                    ->bind(':id', $_GET['id'])
                    ->bind(':user_id', $user_id)
                    ->execute();
                echo json_encode(['success' => true]);
            }
            break;

        case 'mark_all_read':
            // In-App only: an Email/SMS row's status records delivery, not
            // reading (see getUnreadCount), so leave it alone.
            $db->query("UPDATE notifications SET status = 'Read', read_at = NOW()
                        WHERE user_id = :user_id AND notification_type = 'In-App' AND status != 'Read'")
                ->bind(':user_id', $user_id)
                ->execute();
            echo json_encode(['success' => true]);
            break;

        case 'mark_selected_read':
            $ids = $posted_ids();
            if (empty($ids)) {
                echo json_encode(['success' => false, 'message' => 'No notifications selected']);
                break;
            }
            $bind_ids("UPDATE notifications SET status = 'Read', read_at = NOW()
                       WHERE user_id = :user_id AND notification_type = 'In-App' AND status != 'Read'", $ids)
                ->execute();
            echo json_encode(['success' => true]);
            break;

        case 'delete':
            if (isset($_GET['id'])) {
                $db->query("DELETE FROM notifications
                            WHERE notification_id = :id AND user_id = :user_id")
                    ->bind(':id', $_GET['id'])
                    ->bind(':user_id', $user_id)
                    ->execute();
                echo json_encode(['success' => true]);
            }
            break;

        case 'delete_all':
            $db->query("DELETE FROM notifications WHERE user_id = :user_id")
                ->bind(':user_id', $user_id)
                ->execute();
            echo json_encode(['success' => true]);
            break;

        case 'delete_selected':
            $ids = $posted_ids();
            if (empty($ids)) {
                echo json_encode(['success' => false, 'message' => 'No notifications selected']);
                break;
            }
            $bind_ids("DELETE FROM notifications WHERE user_id = :user_id", $ids)->execute();
            echo json_encode(['success' => true, 'deleted' => count($ids)]);
            break;

        case 'get_count':
            $count = getUnreadCount($user_id);
            echo json_encode(['success' => true, 'count' => (int)$count]);
            break;

        default:
            echo json_encode(['success' => false]);
    }
    exit();
}

// Get all notifications
$notifications = $db->query("SELECT notification_id, notification_type, subject, message, status,
                                    reference_type, reference_id, created_at
                             FROM notifications
                             WHERE user_id = :user_id
                             ORDER BY created_at DESC, notification_id DESC")
                     ->bind(':user_id', $user_id)
                     ->resultSet();

// Get unread count
$unread_count = getUnreadCount($user_id);

function h($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

// ── Categories ──────────────────────────────────────────────────────
// Drive the filter tiles, the "By type" grouping and each row's colour.
// Order here is the order they appear in.
$nt_categories = [
    'membership'    => ['label' => 'Membership',    'icon' => 'fa-id-card',        'tone' => 'red'],
    'training'      => ['label' => 'Training',      'icon' => 'fa-calendar-check', 'tone' => 'blue'],
    'workouts'      => ['label' => 'Workouts',      'icon' => 'fa-dumbbell',       'tone' => 'orange'],
    'payments'      => ['label' => 'Payments',      'icon' => 'fa-receipt',        'tone' => 'green'],
    'announcements' => ['label' => 'Announcements', 'icon' => 'fa-bullhorn',       'tone' => 'purple'],
    'messages'      => ['label' => 'Messages',      'icon' => 'fa-comment-dots',   'tone' => 'teal'],
    'other'         => ['label' => 'Other',         'icon' => 'fa-bell',           'tone' => 'gray'],
];

// Pages a notification's action button can open (dashboard loadContent url + title).
$nt_pages = [
    'payments' => ['payments.php',        'My Payments'],
    'renew'    => ['payments.php?renew=1', 'My Payments'],
    'schedule' => ['my_schedule.php',     'My Schedule'],
    'workout'  => ['workout.php',         'My Workout'],
    'progress' => ['workout_summary.php', 'My Progress'],
    'messages' => ['messages.php',        'Messages'],
];

// reference_type => [category, icon, action button [label, page] or null]
$nt_ref_map = [
    'registration'       => ['membership',    'fa-user-plus',            null],
    'approval'           => ['membership',    'fa-circle-check',         null],
    'rejection'          => ['membership',    'fa-circle-xmark',         null],
    'reactivation'       => ['membership',    'fa-rotate-right',         ['View payments', 'payments']],
    'renewal'            => ['membership',    'fa-arrows-rotate',        ['View payments', 'payments']],
    // cron/membership_expiry_notices.php: last week / tomorrow / grace period and lock
    'expiry_warning'     => ['membership',    'fa-hourglass-half',       ['Renew now', 'renew']],
    'expiry_urgent'      => ['membership',    'fa-hourglass-end',        ['Renew now', 'renew']],
    'expiry'             => ['membership',    'fa-triangle-exclamation', ['Renew now', 'renew']],
    'renewal_reminder'   => ['membership',    'fa-arrows-rotate',        ['Renew now', 'renew']], // renewal_helpers.php
    'payment'            => ['payments',      'fa-receipt',              ['View payments', 'payments']],
    'payment_reminder'   => ['payments',      'fa-money-bill-wave',      ['Pay now', 'payments']],
    'session'            => ['training',      'fa-calendar-check',       ['View schedule', 'schedule']],
    'session_rating'     => ['training',      'fa-star',                 null], // opens the rating modal instead
    'trainer_assignment' => ['training',      'fa-user-tie',             ['View schedule', 'schedule']],
    'workout'            => ['workouts',      'fa-dumbbell',             ['Open workout', 'workout']],
    'workout_week'       => ['workouts',      'fa-medal',                ['See progress', 'progress']],
    'announcement'       => ['announcements', 'fa-bullhorn',             null],
    'promo'              => ['announcements', 'fa-tags',                 null],
    'chat_message'       => ['messages',      'fa-comment-dots',         ['Open chat', 'messages']],
    // includes/gym_feedback.php: the gym answered a weekly check-in ("View reply" opens the conversation sheet)
    'gym_feedback'       => ['messages',      'fa-comments',             null],
];

$nt_today     = date('Y-m-d');
$nt_yesterday = date('Y-m-d', strtotime('-1 day'));
$nt_items     = [];
$nt_merge_at  = []; // merge key => index in $nt_items

foreach ($notifications as $notif) {
    $id      = (int)$notif['notification_id'];
    $ts      = strtotime($notif['created_at']);
    $ref     = strtolower(trim((string)($notif['reference_type'] ?? '')));
    $channel = $notif['notification_type'];
    $in_app  = $channel === 'In-App';

    // Many subjects lead with an emoji, and some were stored as a bare "?"
    // by a non-utf8mb4 connection. The category icon already says it.
    $raw_subject = trim(strip_tags((string)$notif['subject']));
    $subject     = preg_replace('/^[^\p{L}\p{N}]+/u', '', $raw_subject);
    if ($subject === null) $subject = $raw_subject; // invalid UTF-8
    if ($subject === '')   $subject = 'Notification';
    $message = trim(strip_tags((string)$notif['message']));

    // One alert fanned out over In-App/Email/SMS in the same minute is shown
    // as a single row tagged with its channels.
    $key = $ref . '|' . $notif['reference_id'] . '|' . strtolower($subject) . '|' . date('Y-m-d H:i', $ts);
    if (isset($nt_merge_at[$key]) && !in_array($channel, $nt_items[$nt_merge_at[$key]]['channels'], true)) {
        $item = &$nt_items[$nt_merge_at[$key]];
        $item['ids'][]      = $id;
        $item['channels'][] = $channel;
        if ($in_app) {
            $item['inapp'][] = $id;
            $item['unread']  = $item['unread'] || $notif['status'] !== 'Read';
        }
        if (strlen($message) > strlen($item['message'])) $item['message'] = $message;
        unset($item);
        continue;
    }

    if (isset($nt_ref_map[$ref])) {
        [$cat, $icon, $link] = $nt_ref_map[$ref];
    } elseif (preg_match('/streak/i', $subject)) {          // createMilestoneNotification()
        [$cat, $icon, $link] = ['workouts', 'fa-fire', ['See progress', 'progress']];
    } elseif (preg_match('/record/i', $subject)) {
        [$cat, $icon, $link] = ['workouts', 'fa-trophy', ['See progress', 'progress']];
    } else {
        [$cat, $icon, $link] = ['other', 'fa-bell', null];
    }

    $cta = null;
    if ($ref === 'session_rating' && !empty($notif['reference_id'])) {
        $cta = ['label' => 'Rate session', 'icon' => 'fa-star', 'rate' => (int)$notif['reference_id']];
    } elseif ($ref === 'gym_feedback' && !empty($notif['reference_id'])) {
        $cta = ['label' => 'View reply', 'icon' => 'fa-comments', 'thread' => (int)$notif['reference_id']];   // gym_feedback_widget.php
    } elseif ($link) {
        [$page, $title] = $nt_pages[$link[1]];
        $cta = ['label' => $link[0], 'icon' => 'fa-arrow-right', 'page' => $page, 'title' => $title];
    }

    $nt_items[] = [
        'k'        => $id,
        'ids'      => [$id],
        'inapp'    => $in_app ? [$id] : [],
        // Unread only means something for In-App rows (matches the bell badge).
        'unread'   => $in_app && $notif['status'] !== 'Read',
        'channels' => [$channel],
        'cat'      => $cat,
        'icon'     => $icon,
        'subject'  => $subject,
        'message'  => $message,
        'ts'       => $ts,
        'day'      => date('Y-m-d', $ts),
        'date'     => date(date('Y', $ts) === date('Y') ? 'M j' : 'M j, Y', $ts),
        'when'     => date('D, M j, Y · g:i A', $ts),
        'cta'      => $cta,
    ];
    $nt_merge_at[$key] = count($nt_items) - 1;
}

$nt_json = json_encode([
    'items'     => $nt_items,
    'cats'      => $nt_categories,
    'now'       => time(),
    'today'     => $nt_today,
    'yesterday' => $nt_yesterday,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

// If AJAX request, only return content area
if ($is_ajax) {
?>
<div class="nt" id="ntRoot">
    <header class="nt-head">
        <div class="nt-head-text">
            <div class="nt-head-ico">
                <i class="fas fa-bell"></i>
                <span class="nt-head-badge" id="ntHeadBadge" hidden></span>
            </div>
            <div>
                <h2 class="nt-title">Notifications</h2>
                <p class="nt-sub" id="ntSub">&nbsp;</p>
            </div>
        </div>
        <div class="nt-head-acts">
            <button type="button" class="nt-btn" data-act="mark-all"><i class="fas fa-check-double"></i><span>Mark all read</span></button>
            <button type="button" class="nt-btn" data-act="select-mode" aria-pressed="false"><i class="far fa-square-check"></i><span>Select</span></button>
        </div>
    </header>

    <div class="nt-cats" id="ntCats" role="group" aria-label="Filter notifications"></div>

    <section class="nt-panel" aria-label="Notification list">
        <div class="nt-bar">
            <label class="nt-search">
                <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" id="ntSearch" placeholder="Search notifications" autocomplete="off" aria-label="Search notifications">
            </label>
            <div class="nt-seg" role="group" aria-label="Sort notifications">
                <button type="button" data-sort="new" aria-pressed="true"><i class="fas fa-arrow-down-wide-short"></i>Newest</button>
                <button type="button" data-sort="old" aria-pressed="false"><i class="fas fa-arrow-up-wide-short"></i>Oldest</button>
                <button type="button" data-sort="type" aria-pressed="false"><i class="fas fa-layer-group"></i>By type</button>
            </div>
        </div>
        <div class="nt-selbar">
            <label class="nt-selall">
                <input type="checkbox" id="ntSelAll" aria-label="Select all shown">
                <span id="ntSelCount">Select notifications</span>
            </label>
            <div class="nt-selbar-acts">
                <button type="button" class="nt-btn nt-btn-sm" data-act="sel-read" aria-label="Mark selected as read"><i class="fas fa-check"></i><span>Mark read</span></button>
                <button type="button" class="nt-btn nt-btn-sm is-danger" data-act="sel-del" aria-label="Delete selected"><i class="fas fa-trash-can"></i><span>Delete</span></button>
                <button type="button" class="nt-btn nt-btn-sm is-ghost" data-act="sel-done">Done</button>
            </div>
        </div>
        <div class="nt-list" id="ntList"></div>
    </section>
</div>

<style>
.nt {
    --nt-red: var(--red, #dc3545);        --nt-red-bg: var(--red-soft, #fff1f0);
    --nt-blue: #1c7ed6;                   --nt-blue-bg: #e7f5ff;
    --nt-orange: #e8590c;                 --nt-orange-bg: #fff4e6;
    --nt-green: #2f9e44;                  --nt-green-bg: #ebfbee;
    --nt-purple: #6741d9;                 --nt-purple-bg: #f3f0ff;
    --nt-teal: #0c8599;                   --nt-teal-bg: #e3fafc;
    --nt-track: rgba(16,24,40,.07);
    padding-bottom: 64px; /* clear the floating chat button */
}
[data-theme="dark"] .nt {
    --nt-red: #ff6b6b;    --nt-red-bg: rgba(255,107,107,.13);
    --nt-blue: #74c0fc;   --nt-blue-bg: rgba(116,192,252,.13);
    --nt-orange: #ffa94d; --nt-orange-bg: rgba(255,169,77,.13);
    --nt-green: #69db7c;  --nt-green-bg: rgba(105,219,124,.13);
    --nt-purple: #b197fc; --nt-purple-bg: rgba(177,151,252,.15);
    --nt-teal: #66d9e8;   --nt-teal-bg: rgba(102,217,232,.13);
    --nt-track: rgba(255,255,255,.09);
}
.nt [data-tone="ink"]    { --tone: var(--text);       --tone-bg: var(--surface-2); }
.nt [data-tone="red"]    { --tone: var(--nt-red);     --tone-bg: var(--nt-red-bg); }
.nt [data-tone="blue"]   { --tone: var(--nt-blue);    --tone-bg: var(--nt-blue-bg); }
.nt [data-tone="orange"] { --tone: var(--nt-orange);  --tone-bg: var(--nt-orange-bg); }
.nt [data-tone="green"]  { --tone: var(--nt-green);   --tone-bg: var(--nt-green-bg); }
.nt [data-tone="purple"] { --tone: var(--nt-purple);  --tone-bg: var(--nt-purple-bg); }
.nt [data-tone="teal"]   { --tone: var(--nt-teal);    --tone-bg: var(--nt-teal-bg); }
.nt [data-tone="gray"]   { --tone: var(--text-muted); --tone-bg: var(--surface-2); }

/* ── Header ── */
.nt-head {
    display: flex; align-items: center; justify-content: space-between;
    gap: var(--jc-space-4); flex-wrap: wrap; margin-bottom: var(--jc-space-5);
}
.nt-head-text { display: flex; align-items: center; gap: 14px; min-width: 0; }
.nt-head-ico {
    position: relative; width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--nt-red-bg); color: var(--nt-red); font-size: 18px;
}
.nt-head-badge {
    position: absolute; top: -6px; right: -7px;
    min-width: 20px; height: 20px; padding: 0 5px; border-radius: 10px;
    display: flex; align-items: center; justify-content: center;
    background: var(--nt-red); color: #fff; border: 2px solid var(--bg);
    font-size: 10.5px; font-weight: 700; font-variant-numeric: tabular-nums;
}
.nt-head-badge[hidden] { display: none; }
.nt-sr {
    position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px;
    overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; border: 0;
}
.nt-title { font-size: var(--jc-fs-h2); font-weight: 700; color: var(--text); line-height: 1.2; margin: 0 0 2px; }
.nt-sub { font-size: 13px; color: var(--text-muted); margin: 0; }
.nt-sub b { color: var(--text); font-weight: 600; }
.nt-sub .nt-sub-new { color: var(--nt-red); font-weight: 600; }
.nt-head-acts { display: flex; gap: var(--jc-space-2); }

.nt-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    height: 38px; padding: 0 14px; border-radius: 10px;
    border: 1px solid var(--border); background: var(--surface); color: var(--text);
    font: inherit; font-size: 13px; font-weight: 600; white-space: nowrap; cursor: pointer;
    transition: background .15s ease, border-color .15s ease, color .15s ease, opacity .15s ease;
}
.nt-btn i { font-size: 12.5px; color: var(--text-muted); transition: color .15s ease; }
.nt-btn:hover:not(:disabled) { background: var(--surface-2); border-color: var(--border-strong, var(--border)); }
.nt-btn:disabled { opacity: .45; cursor: default; }
.nt-btn[aria-pressed="true"] { background: var(--text); border-color: var(--text); color: var(--surface); }
.nt-btn[aria-pressed="true"] i { color: inherit; }
.nt-btn-sm { height: 34px; padding: 0 12px; font-size: 12.5px; }
.nt-btn.is-danger:not(:disabled) { background: var(--nt-red); border-color: var(--nt-red); color: #fff; }
.nt-btn.is-danger:not(:disabled) i { color: inherit; }
.nt-btn.is-danger:hover:not(:disabled) { background: var(--red-dark, #c82333); border-color: var(--red-dark, #c82333); }
.nt-btn.is-ghost { border-color: transparent; background: transparent; }
.nt-btn:focus-visible, .nt-cat:focus-visible, .nt-seg button:focus-visible,
.nt-ibtn:focus-visible, .nt-cta:focus-visible { outline: 2px solid var(--nt-red); outline-offset: 2px; }

/* ── Category tiles (filters) ── */
.nt-cats {
    display: grid; grid-template-columns: repeat(auto-fit, minmax(132px, 1fr));
    gap: 10px; margin-bottom: var(--jc-space-4);
}
.nt-cat {
    position: relative; min-width: 0;
    display: flex; flex-direction: column; align-items: flex-start; gap: 10px;
    padding: 12px 14px; border-radius: 14px;
    border: 1px solid var(--border); background: var(--surface); color: var(--text);
    font: inherit; text-align: left; cursor: pointer;
    transition: border-color .15s ease, background .15s ease, box-shadow .15s ease, transform .15s ease;
}
.nt-cat:hover { transform: translateY(-1px); box-shadow: var(--shadow-sm); }
.nt-cat-ico {
    width: 32px; height: 32px; border-radius: 9px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--tone-bg); color: var(--tone); font-size: 13px;
    transition: background .15s ease, color .15s ease;
}
.nt-cat-txt { display: flex; flex-direction: column; gap: 2px; min-width: 0; max-width: 100%; line-height: 1.15; }
.nt-cat-txt b { font-size: 20px; font-weight: 700; font-variant-numeric: tabular-nums; }
.nt-cat-txt small { font-size: 12px; font-weight: 500; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.nt-cat-new {
    position: absolute; top: 12px; right: 12px;
    height: 20px; padding: 0 8px; border-radius: 10px;
    display: flex; align-items: center;
    background: var(--nt-red); color: #fff; font-size: 10.5px; font-weight: 700; white-space: nowrap;
}
.nt-cat[aria-pressed="true"] { border-color: var(--tone); background: var(--tone-bg); box-shadow: 0 0 0 1px var(--tone) inset; }
.nt-cat[aria-pressed="true"] .nt-cat-ico { background: var(--tone); color: var(--surface); }
.nt-cat[data-tone="ink"][aria-pressed="true"] { box-shadow: none; }
.nt-cat-bar {
    display: flex; gap: 2px; width: 100%; height: 5px; margin-top: 2px;
    border-radius: 3px; overflow: hidden; background: var(--nt-track);
}
.nt-cat-bar i { display: block; height: 100%; border-radius: 3px; background: var(--tone); transition: width .3s ease; }
.nt-cat-bar.is-stack i { flex: 1 1 0; min-width: 5px; }

/* ── Panel + toolbar ── */
.nt-panel { background: var(--surface); border: 1px solid var(--border); border-radius: 16px; box-shadow: var(--shadow-sm); }
.nt-bar, .nt-selbar {
    display: flex; align-items: center; gap: var(--jc-space-3);
    padding: 12px; border-bottom: 1px solid var(--border);
}
.nt-search {
    flex: 1; min-width: 0; display: flex; align-items: center; gap: 10px;
    height: 40px; padding: 0 14px; margin: 0; border-radius: 10px;
    background: var(--surface-2); border: 1px solid transparent; cursor: text;
    transition: border-color .15s ease, background .15s ease, box-shadow .15s ease;
}
.nt-search:focus-within { background: var(--surface); border-color: var(--nt-red); box-shadow: 0 0 0 3px var(--nt-red-bg); }
.nt-search i { font-size: 13px; color: var(--text-light); }
.nt-search input {
    flex: 1; min-width: 0; border: 0; outline: 0; background: transparent; padding: 0;
    font: inherit; font-size: 13.5px; color: var(--text);
}
.nt-search input::placeholder { color: var(--text-light); }
.nt-seg { display: inline-flex; gap: 2px; padding: 3px; border-radius: 10px; background: var(--surface-2); flex-shrink: 0; }
.nt-seg button {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    height: 34px; padding: 0 12px; border: 0; border-radius: 8px; background: transparent;
    font: inherit; font-size: 12.5px; font-weight: 600; color: var(--text-muted); white-space: nowrap; cursor: pointer;
    transition: background .15s ease, color .15s ease, box-shadow .15s ease;
}
.nt-seg button i { font-size: 11.5px; }
.nt-seg button:hover { color: var(--text); }
.nt-seg button[aria-pressed="true"] { background: var(--surface); color: var(--text); box-shadow: 0 1px 2px rgba(16,24,40,.08), 0 1px 3px rgba(16,24,40,.06); }

.nt-selbar {
    display: none; justify-content: space-between;
    position: sticky; top: 0; z-index: 5;
    background: var(--surface); border-radius: 16px 16px 0 0;
}
.nt.is-selecting .nt-bar { display: none; }
.nt.is-selecting .nt-selbar { display: flex; }
.nt-selall { display: flex; align-items: center; gap: 10px; margin: 0; padding-left: 6px; font-size: 13.5px; font-weight: 600; color: var(--text); cursor: pointer; font-variant-numeric: tabular-nums; }
.nt-selall input, .nt-check input { width: 18px; height: 18px; margin: 0; accent-color: var(--nt-red); cursor: pointer; }
.nt-selbar-acts { display: flex; gap: var(--jc-space-2); }

/* ── List ── */
.nt-list { border-radius: 0 0 16px 16px; overflow: hidden; }
.nt-group-h {
    display: flex; align-items: center; gap: 8px; margin: 0;
    padding: 16px 18px 6px;
    font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted);
}
.nt-group-h span { font-weight: 600; letter-spacing: 0; color: var(--text-light); font-variant-numeric: tabular-nums; }

.nt-row {
    position: relative; display: flex; align-items: flex-start; gap: 14px;
    padding: 14px 18px; cursor: pointer;
    transition: background .15s ease, opacity .2s ease, transform .2s ease;
}
.nt-row + .nt-row::before {
    content: ''; position: absolute; top: 0; left: 72px; right: 18px;
    height: 1px; background: var(--border);
}
.nt.is-selecting .nt-row + .nt-row::before { left: 104px; }
.nt-row:hover { background: var(--surface-2); }
.nt-row.is-unread { background: linear-gradient(90deg, var(--nt-red-bg), transparent 45%); }
.nt-row.is-unread:hover { background: var(--nt-red-bg); }
.nt-row.is-unread::after {
    content: ''; position: absolute; left: 0; top: 14px; bottom: 14px;
    width: 3px; border-radius: 0 3px 3px 0; background: var(--nt-red);
}
.nt-row.is-sel { background: var(--nt-red-bg); }
.nt-row.is-leaving { opacity: 0; transform: translateX(24px); }

.nt-check { display: none; align-items: center; height: 40px; margin: 0; flex-shrink: 0; cursor: pointer; }
.nt.is-selecting .nt-check { display: flex; }
.nt-ico {
    width: 40px; height: 40px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--tone-bg); color: var(--tone); font-size: 15px;
}
.nt-body { flex: 1; min-width: 0; }
.nt-main {
    display: block; width: 100%; padding: 0; margin: 0; border: 0; background: none;
    font: inherit; color: inherit; text-align: left; cursor: pointer;
}
.nt-main:focus-visible { outline: 2px solid var(--nt-red); outline-offset: 4px; border-radius: 6px; }
.nt-line { display: flex; align-items: baseline; gap: 12px; }
.nt-subj {
    flex: 1; min-width: 0; font-size: 14px; font-weight: 600; color: var(--text);
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.nt-row.is-unread .nt-subj { font-weight: 700; }
.nt-time { flex-shrink: 0; font-size: 12px; color: var(--text-light); font-variant-numeric: tabular-nums; }
.nt-row.is-unread .nt-time { color: var(--nt-red); font-weight: 600; }
.nt-msg {
    display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
    margin-top: 3px; font-size: 13px; line-height: 1.5; color: var(--text-muted);
    overflow-wrap: anywhere;
}
.nt-row.is-open .nt-subj { white-space: normal; }
.nt-row.is-open .nt-msg { display: block; white-space: pre-line; color: var(--text-2, var(--text)); }
.nt-meta { display: flex; align-items: center; flex-wrap: wrap; gap: 6px 10px; margin-top: 8px; }
.nt-tag {
    display: inline-flex; align-items: center; height: 22px; padding: 0 9px; border-radius: 20px;
    background: var(--tone-bg); color: var(--tone); font-size: 11.5px; font-weight: 600;
}
.nt-note { display: inline-flex; align-items: center; gap: 5px; font-size: 11.5px; color: var(--text-muted); }
.nt-note i { font-size: 10px; color: var(--text-light); }
.nt-cta {
    display: inline-flex; align-items: center; gap: 6px; margin-left: auto;
    height: 28px; padding: 0 12px; border-radius: 8px;
    border: 1px solid var(--tone); background: transparent; color: var(--tone);
    font: inherit; font-size: 12px; font-weight: 600; white-space: nowrap; cursor: pointer;
    transition: background .15s ease, color .15s ease;
}
.nt-cta i { font-size: 10.5px; }
.nt-cta:hover { background: var(--tone); color: var(--surface); }

/* Floating mini-toolbar over the timestamp, so rows stay aligned. */
.nt-acts {
    position: absolute; top: 9px; right: 12px; z-index: 1;
    display: flex; gap: 2px; padding: 2px; border-radius: 10px;
    background: var(--surface); border: 1px solid var(--border); box-shadow: var(--shadow-sm);
    opacity: 0; pointer-events: none; transition: opacity .15s ease;
}
.nt-row:hover .nt-acts, .nt-row:focus-within .nt-acts, .nt-row.is-open .nt-acts { opacity: 1; pointer-events: auto; }
.nt-row:hover .nt-time, .nt-row:focus-within .nt-time, .nt-row.is-open .nt-time { visibility: hidden; }
.nt.is-selecting .nt-row .nt-time { visibility: visible; }
.nt.is-selecting .nt-acts { display: none; }
.nt-ibtn {
    width: 32px; height: 32px; border-radius: 8px; border: 1px solid transparent;
    display: flex; align-items: center; justify-content: center;
    background: transparent; color: var(--text-muted); font-size: 12.5px; cursor: pointer;
    transition: background .15s ease, color .15s ease, border-color .15s ease;
}
.nt-ibtn:hover { background: var(--surface-2); color: var(--text); }
.nt-ibtn.is-danger:hover { color: var(--nt-red); }

.nt-foot {
    display: flex; align-items: center; justify-content: center; gap: 6px;
    padding: 12px 18px 14px; border-top: 1px solid var(--border);
    font-size: 12.5px; color: var(--text-muted);
}
.nt-foot b { color: var(--text); }
.nt-link { border: 0; background: none; padding: 0; font: inherit; font-weight: 600; color: var(--nt-red); cursor: pointer; }
.nt-link:hover { text-decoration: underline; }

.nt-empty { text-align: center; padding: 56px 20px 60px; }
.nt-empty-ico {
    width: 64px; height: 64px; margin: 0 auto 14px; border-radius: 20px;
    display: flex; align-items: center; justify-content: center;
    background: var(--nt-red-bg); color: var(--nt-red); font-size: 24px;
}
.nt-empty h4 { font-size: 16px; font-weight: 700; color: var(--text); margin: 0 0 4px; }
.nt-empty p { font-size: 13px; color: var(--text-muted); margin: 0 auto; max-width: 340px; }
.nt-empty .nt-btn { margin-top: 16px; }

@media (max-width: 640px) {
    .nt-head { margin-bottom: var(--jc-space-4); }
    .nt-head-acts { width: 100%; }
    .nt-head-acts .nt-btn { flex: 1; }
    .nt-cats { display: flex; overflow-x: auto; padding-top: 6px; margin-top: -6px; scrollbar-width: none; }
    .nt-cats::-webkit-scrollbar { display: none; }
    .nt-cat { flex: 0 0 auto; flex-direction: row; align-items: center; padding: 7px 12px 7px 7px; border-radius: 12px; gap: 8px; }
    .nt-cat:hover { transform: none; }
    .nt-cat-ico { width: 28px; height: 28px; border-radius: 8px; font-size: 12px; }
    .nt-cat-txt { flex-direction: row-reverse; align-items: baseline; gap: 6px; }
    .nt-cat-txt b { font-size: 14px; }
    .nt-cat-txt small { font-size: 13px; font-weight: 600; color: var(--text); }
    .nt-cat-new { top: -6px; right: -4px; height: 18px; padding: 0 6px; }
    .nt-cat-new-l { display: none; }
    .nt-cat-bar { display: none; }
    .nt-bar { flex-direction: column; align-items: stretch; }
    .nt-seg { display: flex; }
    .nt-seg button { flex: 1; padding: 0 8px; }
    .nt-selbar .nt-btn span { display: none; }
    .nt-selbar .nt-btn { width: 34px; padding: 0; }
    .nt-selbar .nt-btn.is-ghost { width: auto; padding: 0 10px; }
    .nt-group-h { padding: 14px 14px 6px; }
    .nt-row { padding: 12px 14px; gap: 12px; }
    .nt-row + .nt-row::before { left: 62px; right: 14px; }
    .nt.is-selecting .nt-row + .nt-row::before { left: 92px; }
    .nt-ico { width: 36px; height: 36px; border-radius: 10px; font-size: 14px; }
    .nt-check { height: 36px; }
    .nt-acts { display: none; }
    .nt-row.is-open .nt-acts { display: flex; }
    .nt-cta { margin-left: 0; }
}
@media (prefers-reduced-motion: reduce) {
    .nt-row, .nt-cat { transition: none; }
    .nt-cat:hover { transform: none; }
}
</style>

<script>
(function () {
    var root = document.getElementById('ntRoot');
    if (!root) return;

    var DATA  = <?= $nt_json ?>;
    var CATS  = DATA.cats;
    var items = DATA.items;
    var skew  = Date.now() - DATA.now * 1000;   // client clock minus server clock
    var SORT_KEY = 'jcf-notif-sort';

    var state = {
        filter: 'all',     // 'all' | 'unread' | a category key
        sort: 'new',       // 'new' | 'old' | 'type'
        q: '',
        selecting: false,
        selected: {},      // k => true
        open: {}           // k => true
    };
    try {
        var saved = localStorage.getItem(SORT_KEY);
        if (saved === 'new' || saved === 'old' || saved === 'type') state.sort = saved;
    } catch (e) {}

    var els = {
        sub:     root.querySelector('#ntSub'),
        badge:   root.querySelector('#ntHeadBadge'),
        cats:    root.querySelector('#ntCats'),
        list:    root.querySelector('#ntList'),
        search:  root.querySelector('#ntSearch'),
        markAll: root.querySelector('[data-act="mark-all"]'),
        select:  root.querySelector('[data-act="select-mode"]'),
        selAll:  root.querySelector('#ntSelAll'),
        selCount:root.querySelector('#ntSelCount'),
        selRead: root.querySelector('[data-act="sel-read"]'),
        selDel:  root.querySelector('[data-act="sel-del"]')
    };

    // ── helpers ────────────────────────────────────────────────────
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function plural(n, word) { return n + ' ' + word + (n === 1 ? '' : 's'); }
    function nowSec() { return (Date.now() - skew) / 1000; }
    function byK(k) { for (var i = 0; i < items.length; i++) if (items[i].k === k) return items[i]; return null; }
    function unreadCount() { return items.filter(function (n) { return n.unread; }).length; }
    function selectedItems() { return items.filter(function (n) { return state.selected[n.k]; }); }
    function idsOf(list, field) { return list.reduce(function (a, n) { return a.concat(n[field]); }, []); }

    function relTime(n) {
        var s = Math.max(0, nowSec() - n.ts);
        if (s < 60)     return 'Just now';
        if (s < 3600)   return Math.floor(s / 60) + 'm ago';
        if (s < 86400)  return Math.floor(s / 3600) + 'h ago';
        if (s < 604800) return Math.floor(s / 86400) + 'd ago';
        return n.date;
    }
    function period(n) {
        if (n.day === DATA.today)     return 'Today';
        if (n.day === DATA.yesterday) return 'Yesterday';
        if (nowSec() - n.ts < 604800) return 'This week';
        return 'Earlier';
    }

    function request(action, ids) {
        var opts = { headers: { 'X-Requested-With': 'XMLHttpRequest' } };
        if (ids) {
            opts.method = 'POST';
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify({ ids: ids });
        }
        return fetch('notifications.php?action=' + action, opts).then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        }).then(function (d) {
            if (!d.success) throw new Error(d.message || 'Request failed');
            return d;
        });
    }

    function toast(message, isError) {
        if (!window.Swal) return;
        Swal.fire({
            toast: true, position: 'top-end', icon: isError ? 'error' : 'success', title: message,
            showConfirmButton: false, timer: 2200, timerProgressBar: true,
            background: 'var(--surface)', color: 'var(--text)'
        });
    }
    function confirmDanger(title, text, confirmText) {
        if (!window.Swal) return Promise.resolve(window.confirm(text));
        return Swal.fire({
            title: title, text: text, icon: 'question', iconHtml: window.JC_CONFIRM_ICON,
            showCancelButton: true, confirmButtonColor: '#dc3545', cancelButtonColor: '#6c757d',
            confirmButtonText: confirmText, cancelButtonText: 'Cancel',
            background: 'var(--surface)', color: 'var(--text)'
        }).then(function (r) { return r.isConfirmed; });
    }

    // Keep the header bell, its dropdown and the sidebar badge in step.
    function syncShell(readIds, deletedIds) {
        if (typeof window.syncNotifState !== 'function') return;
        var rows = items.reduce(function (a, n) { return a + (n.unread ? n.inapp.length : 0); }, 0);
        window.syncNotifState(rows, readIds, deletedIds);
    }

    function go(page, title) {
        if (typeof window.loadContent === 'function' && document.getElementById('content-area')) {
            window.loadContent(page, title);
        } else {
            window.location.href = page;
        }
    }

    // RS-1: hands the session to my_schedule.php, which auto-opens the rating
    // modal from this sessionStorage key (or the locked view if already rated).
    window.jcRateFromNotif = function (sessionId) {
        try { sessionStorage.setItem('jc_rate_session', String(sessionId)); } catch (e) {}
        go('my_schedule.php', 'My Schedule');
    };

    // ── filtering / grouping ───────────────────────────────────────
    function visible() {
        var q = state.q.trim().toLowerCase();
        return items.filter(function (n) {
            if (state.filter === 'unread' && !n.unread) return false;
            if (state.filter !== 'all' && state.filter !== 'unread' && n.cat !== state.filter) return false;
            if (q && (n.subject + ' ' + n.message + ' ' + CATS[n.cat].label).toLowerCase().indexOf(q) === -1) return false;
            return true;
        });
    }

    function grouped(list) {
        var sorted = list.slice().sort(function (a, b) {
            return state.sort === 'old' ? a.ts - b.ts || a.k - b.k : b.ts - a.ts || b.k - a.k;
        });
        var groups = [], at = {};
        sorted.forEach(function (n) {
            var key = state.sort === 'type' ? n.cat : period(n);
            if (!(key in at)) {
                at[key] = groups.length;
                groups.push({ key: key, label: state.sort === 'type' ? CATS[key].label : key, items: [] });
            }
            groups[at[key]].items.push(n);
        });
        if (state.sort === 'type') {
            var order = Object.keys(CATS);
            groups.sort(function (a, b) { return order.indexOf(a.key) - order.indexOf(b.key); });
        }
        return groups;
    }

    // ── rendering ──────────────────────────────────────────────────
    function renderHead() {
        var total = items.length, unread = unreadCount();
        els.sub.innerHTML = total === 0
            ? 'Nothing here yet'
            : '<b>' + plural(total, 'notification') + '</b> &middot; ' +
              (unread ? '<span class="nt-sub-new">' + unread + ' unread</span>' : 'all caught up');
        els.badge.textContent = unread > 99 ? '99+' : unread;
        els.badge.hidden = unread === 0;
        els.markAll.disabled = unread === 0;
        els.select.disabled = total === 0;
        els.select.setAttribute('aria-pressed', state.selecting ? 'true' : 'false');
        root.classList.toggle('is-selecting', state.selecting);
    }

    function renderCats() {
        var count = {}, fresh = {};
        items.forEach(function (n) {
            count[n.cat] = (count[n.cat] || 0) + 1;
            if (n.unread) fresh[n.cat] = (fresh[n.cat] || 0) + 1;
        });
        var tiles = [
            { key: 'all',    label: 'All',    icon: 'fa-inbox',    tone: 'ink', count: items.length },
            { key: 'unread', label: 'Unread', icon: 'fa-envelope', tone: 'red', count: unreadCount() }
        ];
        Object.keys(CATS).forEach(function (c) {
            if (count[c]) tiles.push({ key: c, label: CATS[c].label, icon: CATS[c].icon, tone: CATS[c].tone, count: count[c], fresh: fresh[c] || 0 });
        });
        // A category whose last item was just deleted falls back to All.
        if (!tiles.some(function (t) { return t.key === state.filter; })) state.filter = 'all';

        // Each tile carries a share-of-inbox bar; the All tile's bar is the
        // category mix, stacked in category colours.
        var total = items.length;
        var present = Object.keys(CATS).filter(function (c) { return count[c]; });
        function barHtml(t) {
            if (t.key === 'all') {
                return '<span class="nt-cat-bar is-stack" aria-hidden="true">' + present.map(function (c) {
                    return '<i data-tone="' + CATS[c].tone + '" style="flex-grow:' + count[c] + '"></i>';
                }).join('') + '</span>';
            }
            var pct = total ? t.count / total * 100 : 0;
            return '<span class="nt-cat-bar" aria-hidden="true"><i style="width:' + (t.count ? Math.max(pct, 4) : 0) + '%"></i></span>';
        }
        function tipOf(t) {
            if (t.key === 'all') {
                return plural(total, 'notification') + (present.length ? ': ' + present.map(function (c) { return count[c] + ' ' + CATS[c].label; }).join(', ') : '');
            }
            var pct = total ? Math.round(t.count / total * 100) : 0;
            return t.key === 'unread'
                ? t.count + ' of ' + total + ' unread (' + pct + '%)'
                : t.count + ' of ' + plural(total, 'notification') + ' (' + pct + '%)';
        }

        els.cats.innerHTML = tiles.map(function (t) {
            return '<button type="button" class="nt-cat" data-cat="' + t.key + '" data-tone="' + t.tone + '" aria-pressed="' + (t.key === state.filter) + '"' +
                    ' title="' + esc(tipOf(t)) + '">' +
                '<span class="nt-cat-ico"><i class="fas ' + t.icon + '"></i></span>' +
                '<span class="nt-cat-txt"><b>' + t.count + '</b><small>' + esc(t.label) + '</small></span>' +
                barHtml(t) +
                (t.fresh ? '<span class="nt-cat-new" title="' + plural(t.fresh, 'unread notification') + '">' + t.fresh + '<span class="nt-cat-new-l">&nbsp;new</span></span>' : '') +
            '</button>';
        }).join('');
    }

    function rowHtml(n) {
        var cat  = CATS[n.cat];
        var open = !!state.open[n.k], sel = !!state.selected[n.k];
        var via  = n.channels.filter(function (c) { return c !== 'In-App'; });
        var meta = '<span class="nt-tag">' + esc(cat.label) + '</span>';
        if (via.length) meta += '<span class="nt-note"><i class="fas fa-paper-plane"></i>Sent via ' + esc(via.join(' & ')) + '</span>';
        if (open)       meta += '<span class="nt-note"><i class="far fa-clock"></i>' + esc(n.when) + '</span>';
        if (n.cta)      meta += '<button type="button" class="nt-cta" data-cta><i class="fas ' + n.cta.icon + '"></i>' + esc(n.cta.label) + '</button>';

        return '<article class="nt-row' + (n.unread ? ' is-unread' : '') + (open ? ' is-open' : '') + (sel ? ' is-sel' : '') + '"' +
                ' data-k="' + n.k + '" data-tone="' + cat.tone + '">' +
            '<label class="nt-check"><input type="checkbox"' + (sel ? ' checked' : '') + ' aria-label="Select: ' + esc(n.subject) + '"></label>' +
            '<div class="nt-ico" aria-hidden="true"><i class="fas ' + n.icon + '"></i></div>' +
            '<div class="nt-body">' +
                '<button type="button" class="nt-main" aria-expanded="' + open + '">' +
                    '<span class="nt-line">' +
                        '<span class="nt-subj">' + (n.unread ? '<span class="nt-sr">Unread: </span>' : '') + esc(n.subject) + '</span>' +
                        '<time class="nt-time" title="' + esc(n.when) + '">' + esc(relTime(n)) + '</time>' +
                    '</span>' +
                    '<span class="nt-msg">' + esc(n.message) + '</span>' +
                '</button>' +
                '<div class="nt-meta">' + meta + '</div>' +
            '</div>' +
            '<div class="nt-acts">' +
                (n.unread ? '<button type="button" class="nt-ibtn" data-act="read" title="Mark as read" aria-label="Mark as read"><i class="fas fa-check"></i></button>' : '') +
                '<button type="button" class="nt-ibtn is-danger" data-act="del" title="Delete" aria-label="Delete"><i class="fas fa-trash-can"></i></button>' +
            '</div>' +
        '</article>';
    }

    function emptyHtml(icon, title, text, withReset) {
        return '<div class="nt-empty">' +
            '<div class="nt-empty-ico"><i class="fas ' + icon + '"></i></div>' +
            '<h4>' + title + '</h4><p>' + text + '</p>' +
            (withReset ? '<button type="button" class="nt-btn" data-act="reset"><i class="fas fa-inbox"></i>Show all notifications</button>' : '') +
        '</div>';
    }

    function renderList() {
        var list = visible();
        var shown = {};
        list.forEach(function (n) { shown[n.k] = true; });
        Object.keys(state.selected).forEach(function (k) { if (!shown[k]) delete state.selected[k]; });

        if (!items.length) {
            els.list.innerHTML = emptyHtml('fa-bell-slash', 'No notifications yet',
                'Updates about your membership, sessions and payments will show up here.', false);
        } else if (!list.length) {
            els.list.innerHTML = state.filter === 'unread' && !state.q.trim()
                ? emptyHtml('fa-circle-check', 'You’re all caught up', 'No unread notifications right now.', true)
                : emptyHtml('fa-magnifying-glass', 'No matches', 'Nothing fits that search or category.', true);
        } else {
            els.list.innerHTML = grouped(list).map(function (g) {
                return '<section class="nt-group">' +
                    '<h3 class="nt-group-h">' + esc(g.label) + '<span>' + g.items.length + '</span></h3>' +
                    g.items.map(rowHtml).join('') +
                '</section>';
            }).join('') +
            (list.length < items.length
                ? '<div class="nt-foot">Showing <b>' + list.length + '</b> of ' + items.length + ' &middot; <button type="button" class="nt-link" data-act="reset">Show all</button></div>'
                : '');
        }
        renderSelBar(list);
    }

    function renderSelBar(list) {
        list = list || visible();
        var sel = selectedItems();
        els.selCount.textContent = sel.length ? sel.length + ' selected' : 'Select all';
        els.selAll.checked = list.length > 0 && sel.length === list.length;
        els.selAll.indeterminate = sel.length > 0 && sel.length < list.length;
        els.selRead.disabled = !sel.some(function (n) { return n.unread; });
        els.selDel.disabled = sel.length === 0;
    }

    function renderSort() {
        root.querySelectorAll('[data-sort]').forEach(function (b) {
            b.setAttribute('aria-pressed', b.dataset.sort === state.sort ? 'true' : 'false');
        });
    }

    function render() { renderCats(); renderHead(); renderList(); }

    function focusRow(k) {
        var btn = els.list.querySelector('.nt-row[data-k="' + k + '"] .nt-main');
        if (btn) btn.focus({ preventScroll: true });
    }

    // ── actions ────────────────────────────────────────────────────
    function markRead(list) {
        list = list.filter(function (n) { return n.unread; });
        if (!list.length) return;
        var ids = idsOf(list, 'inapp');
        list.forEach(function (n) { n.unread = false; });
        render();
        syncShell(ids, []);
        request('mark_selected_read', ids).catch(function () {
            list.forEach(function (n) { n.unread = true; });
            render();
            syncShell([], []);
            toast('Couldn’t update notifications', true);
        });
    }

    function markAll() {
        request('mark_all_read').then(function () {
            var list = items.filter(function (n) { return n.unread; });
            list.forEach(function (n) { n.unread = false; });
            render();
            syncShell(idsOf(list, 'inapp'), []);
            toast('All caught up');
        }).catch(function () { toast('Couldn’t mark notifications as read', true); });
    }

    function remove(list) {
        var ids = idsOf(list, 'ids');
        return request('delete_selected', ids).then(function () {
            var gone = {};
            list.forEach(function (n) {
                gone[n.k] = true;
                delete state.selected[n.k];
                delete state.open[n.k];
                var row = els.list.querySelector('.nt-row[data-k="' + n.k + '"]');
                if (row) row.classList.add('is-leaving');
            });
            return new Promise(function (resolve) {
                setTimeout(function () {
                    items = items.filter(function (n) { return !gone[n.k]; });
                    if (!items.length || !Object.keys(state.selected).length) state.selecting = false;
                    render();
                    syncShell([], ids);
                    resolve(list.length);
                }, 200);
            });
        });
    }

    // Re-rendering drops focus; hand it back for keyboard users only.
    function toggleOpen(n, fromKeyboard) {
        if (state.open[n.k]) {
            delete state.open[n.k];
            renderList();
        } else {
            state.open[n.k] = true;
            if (n.unread) markRead([n]); else renderList();
        }
        if (fromKeyboard) focusRow(n.k);
    }

    function setSelected(n, on) {
        if (on) state.selected[n.k] = true; else delete state.selected[n.k];
        var row = els.list.querySelector('.nt-row[data-k="' + n.k + '"]');
        if (row) {
            row.classList.toggle('is-sel', on);
            row.querySelector('.nt-check input').checked = on;
        }
        renderSelBar();
    }

    function runAction(act, n) {
        switch (act) {
            case 'read':
                if (n) markRead([n]);
                break;
            case 'del':
                if (n) remove([n]).then(function () { toast('Notification deleted'); })
                                  .catch(function () { toast('Couldn’t delete that notification', true); });
                break;
            case 'mark-all':
                markAll();
                break;
            case 'select-mode':
            case 'sel-done':
                state.selecting = act === 'select-mode' ? !state.selecting : false;
                state.selected = {};
                render();
                if (!state.selecting) els.select.focus();
                break;
            case 'sel-read':
                markRead(selectedItems());
                break;
            case 'sel-del':
                var sel = selectedItems();
                if (!sel.length) return;
                confirmDanger('Delete ' + plural(sel.length, 'notification') + '?', 'This can’t be undone.', 'Yes, delete')
                    .then(function (ok) {
                        if (!ok) return;
                        remove(sel).then(function (c) { toast(plural(c, 'notification') + ' deleted'); })
                                   .catch(function () { toast('Couldn’t delete notifications', true); });
                    });
                break;
            case 'reset':
                state.filter = 'all';
                state.q = '';
                els.search.value = '';
                render();
                break;
        }
    }

    // ── events (delegated: the fragment is re-rendered on every visit) ──
    root.addEventListener('click', function (e) {
        var t = e.target;

        var cat = t.closest('[data-cat]');
        if (cat) { state.filter = cat.dataset.cat; render(); return; }

        var sort = t.closest('[data-sort]');
        if (sort) {
            state.sort = sort.dataset.sort;
            try { localStorage.setItem(SORT_KEY, state.sort); } catch (err) {}
            renderSort();
            renderList();
            return;
        }

        var rowEl = t.closest('.nt-row');
        var n = rowEl ? byK(+rowEl.dataset.k) : null;

        var act = t.closest('[data-act]');
        if (act) { runAction(act.dataset.act, n); return; }

        if (!n || t.closest('.nt-check')) return;
        if (t.closest('[data-cta]')) {
            markRead([n]);
            if (n.cta.rate) window.jcRateFromNotif(n.cta.rate);
            else if (n.cta.thread) { if (typeof window.jcFeedbackThread === 'function') window.jcFeedbackThread(n.cta.thread); }
            else go(n.cta.page, n.cta.title);
            return;
        }
        if (state.selecting) { setSelected(n, !state.selected[n.k]); return; }
        if (String(window.getSelection ? window.getSelection() : '').length) return; // selecting text
        toggleOpen(n, e.detail === 0); // detail 0 = Enter/Space on the button
    });

    root.addEventListener('change', function (e) {
        var t = e.target;
        if (t === els.selAll) {
            visible().forEach(function (n) {
                if (t.checked) state.selected[n.k] = true; else delete state.selected[n.k];
            });
            renderList();
            return;
        }
        var rowEl = t.closest('.nt-check') && t.closest('.nt-row');
        if (rowEl) setSelected(byK(+rowEl.dataset.k), t.checked);
    });

    els.search.addEventListener('input', function () { state.q = this.value; renderList(); });
    els.search.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && this.value) { this.value = ''; state.q = ''; renderList(); }
    });

    renderSort();
    render();
})();
</script>

<?php
    exit();
}
