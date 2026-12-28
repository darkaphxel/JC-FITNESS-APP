<?php
// ============================================
// BRAND AMBASSADOR - ANNOUNCEMENTS
// The Project Manager's Communications page (includes/comms_page.php) limited
// to this BA's branch: Compose (everyone at the branch, its members by status,
// its staff, or chosen people there — in-app + email) and History (the
// branch's announcements + the ones sent to this BA; only what a brand
// ambassador of the branch sent can be pinned, deleted or resent).
//
// Kept here for the shell: the header bell's endpoints (brand_ambassador/
// dashboard.php — mark read, delete, poll, list) and the old
// ?tab=inquiries link, which opens inquiries.php.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

// Website inquiries have their own page now; old links to the tab (?tab=inquiries) open it
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['tab'] ?? '') === 'inquiries' && !isset($_GET['action'])) {
    require __DIR__ . '/inquiries.php';
    exit;
}

$user_id = (int)$session->getUserId();
$db      = Database::getInstance();

// ── Bell: mark notification(s) read ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_notif_read') {
    header('Content-Type: application/json');
    try {
        if (!empty($_POST['all'])) {
            $db->query("UPDATE notifications SET status = 'Read', read_at = NOW() WHERE user_id = :uid AND notification_type = 'In-App' AND status != 'Read'")
               ->bind(':uid', $user_id)->execute();
        } else {
            $notif_id = (int)($_POST['notification_id'] ?? 0);
            if ($notif_id > 0) {
                $db->query("UPDATE notifications SET status = 'Read', read_at = NOW() WHERE notification_id = :nid AND user_id = :uid")
                   ->bind(':nid', $notif_id)->bind(':uid', $user_id)->execute();
            }
        }
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── Bell: delete notification(s) ─────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_notif') {
    header('Content-Type: application/json');
    try {
        if (!empty($_POST['ids'])) {
            $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $_POST['ids'])))));
            if (!empty($ids)) {
                $q = $db->query("DELETE FROM notifications WHERE user_id = :uid AND notification_type = 'In-App' AND notification_id IN (" .
                    implode(',', array_map(function ($i) { return ":id{$i}"; }, array_keys($ids))) . ")");
                $q->bind(':uid', $user_id);
                foreach ($ids as $i => $id) { $q->bind(":id{$i}", $id); }
                $q->execute();
            }
        } else {
            $notif_id = (int)($_POST['notification_id'] ?? 0);
            if ($notif_id > 0) {
                $db->query("DELETE FROM notifications WHERE notification_id = :nid AND user_id = :uid")
                   ->bind(':nid', $notif_id)->bind(':uid', $user_id)->execute();
            }
        }
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── Bell: unread count (polled) ──────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'poll_unread') {
    header('Content-Type: application/json');
    try {
        $row = $db->query("SELECT COUNT(*) as cnt FROM notifications WHERE user_id = :uid AND notification_type = 'In-App' AND status != 'Read'")
                  ->bind(':uid', $user_id)->single();
        echo json_encode(['unread_count' => (int)($row['cnt'] ?? 0)]);
    } catch (Exception $e) {
        echo json_encode(['unread_count' => 0]);
    }
    exit;
}

// ── Bell: recent notifications ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'list_notifs') {
    header('Content-Type: application/json');
    try {
        $notifs = $db->query("
            SELECT notification_id, subject, message, status, created_at, reference_type, reference_id
            FROM notifications
            WHERE user_id = :uid AND notification_type = 'In-App'
            ORDER BY created_at DESC
            LIMIT 20
        ")->bind(':uid', $user_id)->resultSet();
        echo json_encode(['notifications' => $notifs ?: []]);
    } catch (Exception $e) {
        echo json_encode(['notifications' => []]);
    }
    exit;
}

$cmRole  = 'ba';
$cmSelf  = 'notifications.php';
$cmTitle = 'Announcements';
require __DIR__ . '/../includes/comms_page.php';
