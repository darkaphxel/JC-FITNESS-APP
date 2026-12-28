<?php
// ============================================
// PROJECT MANAGER — NOTIFICATIONS API (JSON)
// Header bell (dashboard.php) + Communications › Inbox.
//   GET  ?action=panel        → bell HTML + unread/latest
//   GET  ?action=poll         → unread/latest only (cheap, every 60s)
//   POST action=mark_read     → notification_id | all=1        (csrf)
//   POST action=mark_unread   → notification_id                (csrf)
//   POST action=delete        → notification_id | ids=1,2,3    (csrf)
// Answers 401 JSON (never a login redirect) when the session has ended,
// so callers can show the session-expired notice instead of parsing HTML.
// ============================================

require_once '../includes/session.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/ui_header.php';
require_once __DIR__ . '/notification_helpers.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$session = Session::getInstance();
if (!$session->isLoggedIn() || $session->getUserRole() !== 'project_manager') {
    http_response_code(401);
    echo json_encode(['success' => false, 'expired' => true, 'message' => 'Your session has ended. Please log in again.']);
    exit;
}

$uid    = (int)$session->getUserId();
$db     = Database::getInstance();
$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : (string)($_GET['action'] ?? '');

function pmNotifIds(): array {
    $raw = isset($_POST['ids']) ? explode(',', (string)$_POST['ids']) : [$_POST['notification_id'] ?? 0];
    return array_slice(array_values(array_unique(array_filter(array_map('intval', $raw), function ($i) { return $i > 0; }))), 0, 500);
}

try {
    switch ($action) {
        case 'poll':
            echo json_encode(['success' => true] + pmNotifPulse($uid));
            break;

        case 'panel':
            $pulse = pmNotifPulse($uid);
            echo json_encode(['success' => true, 'html' => pmBellPanel(pmNotifRows($uid, 12), $pulse['unread'])] + $pulse);
            break;

        case 'mark_read':
        case 'mark_unread':
        case 'delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'This page is out of date. Please reload and try again.']);
                break;
            }
            if ($action === 'mark_read' && !empty($_POST['all'])) {
                $db->query("UPDATE notifications SET status = 'Read', read_at = NOW()
                            WHERE user_id = :uid AND notification_type = 'In-App' AND (status IS NULL OR status <> 'Read')")
                   ->bind(':uid', $uid)->execute();
            } else {
                $ids = pmNotifIds();
                if (!$ids) { echo json_encode(['success' => false, 'message' => 'Nothing selected.']); break; }
                $ph = implode(',', array_map(function ($i) { return ':n' . $i; }, array_keys($ids)));
                $sql = [
                    'mark_read'   => "UPDATE notifications SET status = 'Read', read_at = NOW()",
                    'mark_unread' => "UPDATE notifications SET status = 'Pending', read_at = NULL",
                    'delete'      => "DELETE FROM notifications",
                ][$action] . " WHERE user_id = :uid AND notification_type = 'In-App' AND notification_id IN ($ph)";
                $q = $db->query($sql)->bind(':uid', $uid);
                foreach ($ids as $i => $id) $q->bind(':n' . $i, $id);
                $q->execute();
            }
            echo json_encode(['success' => true] + pmNotifPulse($uid));
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Unknown action.']);
    }
} catch (Throwable $e) {
    error_log('PM notifications_api: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Something went wrong. Please try again.']);
}
