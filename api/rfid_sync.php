<?php
// ============================================
// RFID HARDWARE SYNC API
// For syncing member data to RFID hardware
// ============================================

header('Content-Type: application/json');
require_once '../includes/database.php';
require_once '../includes/functions.php';

// Simple API key authentication for hardware
$api_key = $_GET['api_key'] ?? '';
if ($api_key !== 'jc-fitness-hardware-key-2025') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

$action = $_GET['action'] ?? 'get_active_members';

switch ($action) {
    case 'get_active_members':
        // Get all active members with RFID tags
        $db = Database::getInstance();
        $members = $db->query("SELECT m.rfid_tag, CONCAT(u.first_name, ' ', u.last_name) as name,
                               m.membership_end_date
                               FROM members m
                               JOIN users u ON m.user_id = u.user_id
                               WHERE m.membership_status = 'Active' 
                               AND m.payment_status = 'Paid'
                               AND m.rfid_tag IS NOT NULL")
                      ->resultSet();
        
        echo json_encode([
            'success' => true,
            'count' => count($members),
            'members' => $members,
            'sync_time' => date('Y-m-d H:i:s')
        ]);
        break;
        
    case 'get_updates':
        // Get members updated since last sync
        $last_sync = $_GET['last_sync'] ?? date('Y-m-d H:i:s', strtotime('-1 day'));
        
        $db = Database::getInstance();
        $members = $db->query("SELECT m.rfid_tag, CONCAT(u.first_name, ' ', u.last_name) as name,
                               m.membership_status, m.payment_status, m.updated_at
                               FROM members m
                               JOIN users u ON m.user_id = u.user_id
                               WHERE m.updated_at > :last_sync
                               AND m.rfid_tag IS NOT NULL")
                      ->bind(':last_sync', $last_sync)
                      ->resultSet();
        
        echo json_encode([
            'success' => true,
            'updates' => count($members),
            'members' => $members
        ]);
        break;
        
    case 'log_access':
        // Hardware logs access attempt
        $data = json_decode(file_get_contents('php://input'), true);
        
        $rfid = $data['rfid'] ?? '';
        $branch_id = $data['branch_id'] ?? 1;
        $gate = $data['gate'] ?? 'Main';
        $access_type = $data['access_type'] ?? 'Entry';
        
        if ($rfid) {
            $result = syncRFIDAttendance($rfid, $branch_id, $gate);
            echo json_encode($result);
        } else {
            echo json_encode(['success' => false, 'message' => 'RFID required']);
        }
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}
?>