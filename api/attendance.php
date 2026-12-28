<?php
// ============================================
// RFID ATTENDANCE API
// Called by RFID hardware to log entries/exits
// ============================================

header('Content-Type: application/json');
require_once '../includes/database.php';
require_once '../includes/functions.php';

// Initialize response
$response = ['success' => false, 'message' => 'Invalid request'];

// Check if it's an API request
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    
    // If not JSON, try POST data
    if (!$input) {
        $input = $_POST;
    }
    
    $rfid = $input['rfid'] ?? '';
    $branch_id = $input['branch_id'] ?? 1; // Default branch
    $gate = $input['gate'] ?? 'Main Entrance';
    
    if (empty($rfid)) {
        $response = ['success' => false, 'message' => 'RFID tag required'];
    } else {
        // Sync attendance
        $result = syncRFIDAttendance($rfid, $branch_id, $gate);
        
        if ($result['status'] == 'Granted') {
            $response = [
                'success' => true,
                'message' => 'Access granted',
                'access_type' => $result['access_type'],
                'timestamp' => $result['timestamp'],
                'member_name' => getMemberNameByRFID($rfid)
            ];
        } else {
            $response = [
                'success' => false,
                'message' => $result['reason'] ?? 'Access denied',
                'status' => $result['status']
            ];
        }
    }
}

echo json_encode($response);

function getMemberNameByRFID($rfid) {
    $db = Database::getInstance();
    $result = $db->query("SELECT CONCAT(u.first_name, ' ', u.last_name) as name 
                          FROM members m
                          JOIN users u ON m.user_id = u.user_id
                          WHERE m.rfid_tag = :rfid")
                 ->bind(':rfid', $rfid)
                 ->single();
    return $result ? $result['name'] : 'Unknown';
}
?>