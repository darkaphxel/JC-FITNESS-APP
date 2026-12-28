<?php
// ============================================
// NOTIFICATION API
// For mobile app and SMS gateway integration
// ============================================

header('Content-Type: application/json');
require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';

// Check authentication for user-specific endpoints
// (requireLogin()/Auth::getUserId() are built for HTML page flows — on
// failure they redirect to login.php, which breaks JSON/mobile/SMS-gateway
// callers. Use the session directly and return JSON instead, like api/payments.php does.)
$session = Session::getInstance();

$action = $_GET['action'] ?? '';
$response = ['success' => false, 'message' => 'Invalid action'];

switch ($action) {
    case 'get_unread':
        // Get unread count for user
        if (!$session->isLoggedIn()) {
            $response = ['success' => false, 'message' => 'Not logged in'];
            break;
        }
        $user_id = $session->getUserId();
        $count = getUnreadCount($user_id);
        $response = ['success' => true, 'unread_count' => $count];
        break;

    case 'get_notifications':
        // Get user notifications
        if (!$session->isLoggedIn()) {
            $response = ['success' => false, 'message' => 'Not logged in'];
            break;
        }
        $user_id = $session->getUserId();
        $limit = $_GET['limit'] ?? 10;
        $notifications = getUserNotifications($user_id, $limit);
        $response = ['success' => true, 'notifications' => $notifications];
        break;

    case 'mark_read':
        // Mark notification as read
        if (!$session->isLoggedIn()) {
            $response = ['success' => false, 'message' => 'Not logged in'];
            break;
        }
        $notification_id = $_POST['notification_id'] ?? 0;
        if ($notification_id) {
            markNotificationRead($notification_id, $session->getUserId());
            $response = ['success' => true];
        }
        break;
        
    case 'send_sms':
        // Send SMS (called by cron job)
        $api_key = (string)($_POST['api_key'] ?? '');
        // An unset key must not match an empty one (SMS_API_KEY defaults to '').
        if (SMS_API_KEY === '' || !hash_equals(SMS_API_KEY, $api_key)) {
            $response = ['success' => false, 'message' => 'Unauthorized'];
            break;
        }

        // Process pending SMS notifications — actually send via sendSMS()
        // (includes/functions.php) instead of just marking Sent, mirroring
        // how the send_email action above calls sendEmail().
        $db = Database::getInstance();
        $pending = $db->query("SELECT n.*, u.contact_number
                               FROM notifications n
                               JOIN users u ON u.user_id = n.user_id
                               WHERE n.notification_type = 'SMS' AND n.status = 'Pending'
                               LIMIT 10")->resultSet();

        $sentCount = 0;
        foreach ($pending as $notif) {
            $sent = sendSMS($notif['contact_number'], $notif['message']);

            $db->query("UPDATE notifications SET status = :status, sent_at = :sent_at
                        WHERE notification_id = :id")
               ->bind(':status', $sent ? 'Sent' : 'Failed')
               ->bind(':sent_at', $sent ? date('Y-m-d H:i:s') : null)
               ->bind(':id', $notif['notification_id'])
               ->execute();

            if ($sent) $sentCount++;
        }

        $response = ['success' => true, 'processed' => count($pending), 'sent' => $sentCount];
        break;
        
    case 'send_email':
        // Send email (called by cron job)
        $api_key = (string)($_POST['api_key'] ?? '');
        if (SMTP_PASS === '' || !hash_equals(SMTP_PASS, $api_key)) {
            $response = ['success' => false, 'message' => 'Unauthorized'];
            break;
        }
        
        // Process pending email notifications — actually send via PHPMailer
        // (sendEmail(), includes/mailer.php) instead of just marking Sent.
        $db = Database::getInstance();
        $pending = $db->query("SELECT n.*, u.email, u.first_name
                               FROM notifications n
                               JOIN users u ON u.user_id = n.user_id
                               WHERE n.notification_type = 'Email' AND n.status = 'Pending'
                               LIMIT 10")->resultSet();

        $sentCount = 0;
        foreach ($pending as $notif) {
            $body = '<p>Hi ' . htmlspecialchars($notif['first_name'] ?: 'there', ENT_QUOTES, 'UTF-8') . ',</p>'
                  . '<p>' . nl2br(htmlspecialchars($notif['message'], ENT_QUOTES, 'UTF-8')) . '</p>';
            $sent = sendEmail($notif['email'], $notif['subject'], $body);

            $db->query("UPDATE notifications SET status = :status, sent_at = :sent_at
                        WHERE notification_id = :id")
               ->bind(':status', $sent ? 'Sent' : 'Failed')
               ->bind(':sent_at', $sent ? date('Y-m-d H:i:s') : null)
               ->bind(':id', $notif['notification_id'])
               ->execute();

            if ($sent) $sentCount++;
        }

        $response = ['success' => true, 'processed' => count($pending), 'sent' => $sentCount];
        break;
}

echo json_encode($response);
?>