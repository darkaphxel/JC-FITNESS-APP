<?php
// ============================================
// PAYMENT CONFIGURATION API
// RESTful endpoints for payment management
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/page_builder_functions.php';
require_once '../includes/plan_sync.php';   // membership_plans + homepage tier sync, plan metadata rules

header('Content-Type: application/json');

// Same-origin only: this API is used by Settings › Payment plans with the PM's session
// cookie, so a write from another site's page is refused (the old "Allow-Origin: *" is gone).
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Cross-site request refused.']);
        exit();
    }
}

$db = Database::getInstance();
$session = Session::getInstance();
$auth = new Auth();

// Helper: Standardized response
function apiResponse($success, $data = null, $message = '', $statusCode = 200) {
    http_response_code($statusCode);
    echo json_encode([
        'success' => $success,
        'data' => $data,
        'message' => $message,
        'timestamp' => date('Y-m-d H:i:s')
    ]);
    exit();
}

// Helper: Validate database connection
function validateDBConnection($db) {
    try {
        $db->getConnection()->query('SELECT 1');
        return true;
    } catch (Exception $e) {
        error_log("DB Connection failed: " . $e->getMessage());
        return false;
    }
}

// Helper: Get current user role from session
function getCurrentUserRole() {
    global $session;
    return $session->getUserRole();
}

// Helper: Get current user ID from session
function getCurrentUserId() {
    global $session;
    return $session->getUserId();
}

// Helper: Check if logged in
function isLoggedIn() {
    global $session;
    return $session->isLoggedIn();
}

// Plan sync (homepage tier + membership_plans row) lives in includes/plan_sync.php:
// jcSyncPricingTier() / jcSyncMembershipPlan(). Plan metadata is normalised by
// jcPlanMetaNormalize() (includes/plan_pricing.php): billing, contract length, free months.

// ============================================
// GET /api/payments
// Get all payment configurations (PM only)
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['active'])) {
    // Check authentication (PM role required)
    if (!isLoggedIn() || getCurrentUserRole() !== 'project_manager') {
        apiResponse(false, null, 'Unauthorized access', 401);
    }
    
    try {
        // sold = completed payments for the plan, all time (the Special offer column shows it)
        $stmt = $db->getConnection()->prepare("
            SELECT pc.*,
                   CONCAT(u.first_name, ' ', u.last_name) AS creator_name,
                   (SELECT COUNT(*) FROM payments p
                     WHERE p.plan_id = pc.linked_plan_id AND p.payment_status = 'Completed') AS sold
            FROM payment_configurations pc
            LEFT JOIN users u ON pc.created_by = u.user_id
            ORDER BY pc.display_order ASC, pc.created_at DESC
        ");
        $stmt->execute();
        $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        apiResponse(true, $payments, 'Payment configurations retrieved successfully');
    } catch (Exception $e) {
        error_log("GET payments error: " . $e->getMessage());
        apiResponse(false, null, 'Database error: ' . $e->getMessage(), 500);
    }
}

// ============================================
// GET /api/payments/active
// Get active payments (for Registration & BA)
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['active'])) {
    try {
        $stmt = $db->getConnection()->prepare("
            SELECT id, uuid, name, description, amount, currency, 
                   payment_type, metadata, is_promo, promo_end_date,
                   linked_plan_id
            FROM payment_configurations
            WHERE is_active = 1
              AND linked_plan_id IS NOT NULL
              AND (is_promo = 0 OR (is_promo = 1 AND (promo_end_date IS NULL OR promo_end_date >= CURDATE())))
            ORDER BY display_order ASC, amount ASC
        ");
        $stmt->execute();
        $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        apiResponse(true, $payments, 'Active payment configurations retrieved');
    } catch (Exception $e) {
        error_log("GET active payments error: " . $e->getMessage());
        apiResponse(false, null, 'Database error: ' . $e->getMessage(), 500);
    }
}

// ============================================
// GET /api/payments/{id}
// Get single payment configuration
// ============================================
// Parse request URI to get ID
// PATH_INFO is appended after the real "payments.php" filename (e.g.
// /api/payments.php/5/toggle), so the pattern must include the ".php" —
// without it these never matched and edit/delete/toggle silently 404'd.
$request_uri = strtok($_SERVER['REQUEST_URI'], '?');
if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match('/\/api\/payments\.php\/(\d+)$/', $request_uri, $matches)) {
    $id = $matches[1];
    
    // Check authentication
    if (!isLoggedIn() || getCurrentUserRole() !== 'project_manager') {
        apiResponse(false, null, 'Unauthorized access', 401);
    }
    
    try {
        $stmt = $db->getConnection()->prepare("
            SELECT * FROM payment_configurations WHERE id = :id
        ");
        $stmt->execute([':id' => $id]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$payment) {
            apiResponse(false, null, 'Payment configuration not found', 404);
        }
        
        apiResponse(true, $payment, 'Payment configuration retrieved');
    } catch (Exception $e) {
        error_log("GET payment error: " . $e->getMessage());
        apiResponse(false, null, 'Database error: ' . $e->getMessage(), 500);
    }
}

// ============================================
// POST /api/payments
// Create new payment configuration (PM only)
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Check authentication and role
    if (!isLoggedIn()) {
        apiResponse(false, null, 'Authentication required', 401);
    }
    
    $userRole = getCurrentUserRole();
    if ($userRole !== 'project_manager') {
        apiResponse(false, null, 'Only Project Managers can create payment configurations', 403);
    }
    
    // Validate DB connection before write operation
    if (!validateDBConnection($db)) {
        apiResponse(false, null, 'Database connection failed. Please try again.', 503);
    }
    
    $input = json_decode(file_get_contents('php://input'), true);
    
    // Validate required fields
    $errors = [];
    if (empty($input['name'])) $errors[] = 'Payment name is required';
    if (!isset($input['amount']) || $input['amount'] <= 0) $errors[] = 'Valid amount (>0) is required';
    if (empty($input['payment_type'])) $errors[] = 'Payment type is required';
    
    if (!empty($errors)) {
        apiResponse(false, null, implode(', ', $errors), 400);
    }
    
    try {
        $db->beginTransaction();
        
        $uuid = uniqid() . '_' . bin2hex(random_bytes(16));
        $userId = getCurrentUserId();
        
        // Normalise metadata: billing (monthly contract / paid in full), contract length, free
        // months, duration and the old Premium flag — one rule (includes/plan_pricing.php)
        $metadata = jcPlanMetaNormalize($input['metadata'] ?? []);

        $linked_plan_id = isset($input['linked_plan_id']) && $input['linked_plan_id'] ? (int)$input['linked_plan_id'] : null;

$stmt = $db->getConnection()->prepare("
    INSERT INTO payment_configurations 
    (name, description, amount, currency, payment_type, 
     is_active, display_order, metadata, is_promo, promo_end_date,
     linked_plan_id, created_by)
    VALUES 
    (:name, :desc, :amount, :currency, :type, 
     :active, :order, :metadata, :is_promo, :promo_end_date,
     :linked_plan_id, :user_id)
");

$stmt->execute([
    ':name'           => $input['name'],
    ':desc'           => $input['description'] ?? null,
    ':amount'         => $input['amount'],
    ':currency'       => $input['currency'] ?? 'PHP',
    ':type'           => $input['payment_type'] ?? 'membership',
    ':active'         => $input['is_active'] ?? true,
    ':order'          => $input['display_order'] ?? 0,
    ':metadata'       => json_encode($metadata),
    ':is_promo'       => $input['is_promo'] ?? 0,
    ':promo_end_date' => ($input['promo_end_date'] ?? '') !== '' ? $input['promo_end_date'] : null,
    ':linked_plan_id' => $linked_plan_id,
    ':user_id'        => $userId
]);
        
        $paymentId = $db->lastInsertId();
        
        // Audit log
        $auditStmt = $db->getConnection()->prepare("
            INSERT INTO payment_audit_logs 
            (payment_config_id, action, new_data, changed_by, ip_address, user_agent)
            VALUES 
            (:pid, 'CREATE', :data, :user_id, :ip, :ua)
        ");
        
        $auditStmt->execute([
            ':pid' => $paymentId,
            ':data' => json_encode($input),
            ':user_id' => $userId,
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ':ua' => $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
        
        $db->commit();
    } catch (Exception $e) {
        $db->rollback();
        error_log("POST payment error: " . $e->getMessage());
        apiResponse(false, null, 'Failed to create payment: ' . $e->getMessage(), 500);
    }

    // Post-commit: audit-trail log and tier/plan sync. (No email to members
    // for a new special offer — offers are for new sign-ups only.)
    // Deliberately outside the try/catch above — the payment_configurations
    // row already committed, so a failure in any of these must not call
    // $db->rollback() on an already-committed transaction and crash a
    // request that actually succeeded.
    try {
        if (function_exists('logActivity')) {
            logActivity('CREATE_PAYMENT_CONFIG', 'payment_configurations', $paymentId);
        }

        jcSyncPricingTier([
            'id'        => $paymentId,
            'name'      => $input['name'],
            'amount'    => $input['amount'],
            'is_active' => $input['is_active'] ?? true,
            'is_promo'  => $input['is_promo'] ?? 0,
            'metadata'  => $metadata,
            'user_id'   => $userId,
        ]);

        jcSyncMembershipPlan([
            'id'              => $paymentId,
            'name'            => $input['name'],
            'description'     => $input['description'] ?? null,
            'amount'          => $input['amount'],
            'metadata'        => $metadata,
            'linked_plan_id'  => $linked_plan_id,
        ]);
    } catch (Exception $e) {
        error_log("Post-commit step failed after CREATE_PAYMENT_CONFIG (id={$paymentId}): " . $e->getMessage());
    }

    apiResponse(true, ['id' => $paymentId, 'uuid' => $uuid], 'Payment configuration created successfully', 201);
}

// ============================================
// PUT /api/payments/{id}
// Update payment configuration (PM only)
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'PUT' && preg_match('/\/api\/payments\.php\/(\d+)$/', $request_uri, $matches)) {
    $id = $matches[1];
    
    // Check authentication and role
    if (!isLoggedIn()) {
        apiResponse(false, null, 'Authentication required', 401);
    }
    
    $userRole = getCurrentUserRole();
    if ($userRole !== 'project_manager') {
        apiResponse(false, null, 'Only Project Managers can update payment configurations', 403);
    }
    
    // Validate DB connection
    if (!validateDBConnection($db)) {
        apiResponse(false, null, 'Database connection failed', 503);
    }
    
    $input = json_decode(file_get_contents('php://input'), true);
    
    // Get old data for audit
    $oldStmt = $db->getConnection()->prepare("SELECT * FROM payment_configurations WHERE id = :id");
    $oldStmt->execute([':id' => $id]);
    $oldData = $oldStmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$oldData) {
        apiResponse(false, null, 'Payment configuration not found', 404);
    }
    
    try {
        $db->beginTransaction();
        
        $updateFields = [];
        $params = [':id' => $id];
        
  $allowedFields = ['name', 'description', 'amount', 'currency', 'payment_type', 'is_active', 'display_order', 'metadata', 'is_promo', 'promo_end_date', 'linked_plan_id'];
        foreach ($allowedFields as $field) {
            // promo_end_date may be sent as null on purpose: "no end date"
            if (isset($input[$field]) || ($field === 'promo_end_date' && is_array($input) && array_key_exists($field, $input))) {
                $updateFields[] = "{$field} = :{$field}";
                if ($field === 'metadata') {
                    // Normalise metadata (includes/plan_pricing.php): the sent keys over the stored ones
                    // (so catalog_key and the like survive an edit), then billing / contract / free months
                    $sent = is_array($input[$field]) ? $input[$field] : (json_decode((string)$input[$field], true) ?: []);
                    $meta = jcPlanMetaNormalize(array_merge(json_decode((string)($oldData['metadata'] ?? '{}'), true) ?: [], $sent));
                    $params[':metadata'] = json_encode($meta);
                } elseif ($field === 'promo_end_date') {
                    $params[':promo_end_date'] = ($input[$field] ?? '') !== '' ? $input[$field] : null;
                } else {
                    $params[":{$field}"] = $input[$field];
                }
            }
        }
        
        if (empty($updateFields)) {
            apiResponse(false, null, 'No fields to update', 400);
        }
        
        $updateFields[] = "updated_at = NOW()";
        
        $stmt = $db->getConnection()->prepare("
            UPDATE payment_configurations 
            SET " . implode(', ', $updateFields) . "
            WHERE id = :id
        ");
        $stmt->execute($params);
        
        // Audit log
        $userId = getCurrentUserId();
        $auditStmt = $db->getConnection()->prepare("
            INSERT INTO payment_audit_logs 
            (payment_config_id, action, old_data, new_data, changed_by, ip_address, user_agent)
            VALUES 
            (:pid, 'UPDATE', :old, :new, :user_id, :ip, :ua)
        ");
        
        $auditStmt->execute([
            ':pid' => $id,
            ':old' => json_encode($oldData),
            ':new' => json_encode($input),
            ':user_id' => $userId,
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ':ua' => $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
        
        $db->commit();
    } catch (Exception $e) {
        $db->rollback();
        error_log("PUT payment error: " . $e->getMessage());
        apiResponse(false, null, 'Failed to update payment: ' . $e->getMessage(), 500);
    }

    // Post-commit: audit-trail log and tier/plan sync.
    // Deliberately outside the try/catch above — the UPDATE already
    // committed, so a failure in any of these must not call
    // $db->rollback() on an already-committed transaction and crash a
    // request that actually succeeded.
    try {
        if (function_exists('logActivity')) {
            logActivity('UPDATE_PAYMENT_CONFIG', 'payment_configurations', $id);
        }

        // Re-fetch the final row (PUT only updates whichever fields were sent)
        // so the sync always reflects the actual current name/amount/status.
        $freshStmt = $db->getConnection()->prepare("SELECT name, description, amount, is_active, is_promo, promo_end_date, metadata, linked_plan_id FROM payment_configurations WHERE id = :id");
        $freshStmt->execute([':id' => $id]);
        $fresh = $freshStmt->fetch(PDO::FETCH_ASSOC);
        if ($fresh) {
            jcSyncPricingTier([
                'id'        => $id,
                'name'      => $fresh['name'],
                'amount'    => $fresh['amount'],
                'is_active' => $fresh['is_active'],
                'is_promo'  => $fresh['is_promo'],
                'metadata'  => $fresh['metadata'],
                'user_id'   => $userId,
            ]);

            jcSyncMembershipPlan([
                'id'             => $id,
                'name'           => $fresh['name'],
                'description'    => $fresh['description'],
                'amount'         => $fresh['amount'],
                'metadata'       => $fresh['metadata'],
                'is_active'      => $fresh['is_active'],
                'linked_plan_id' => $fresh['linked_plan_id'],
            ]);
        }
    } catch (Exception $e) {
        error_log("Post-commit step failed after UPDATE_PAYMENT_CONFIG (id={$id}): " . $e->getMessage());
    }

    apiResponse(true, null, 'Payment configuration updated successfully');
}

// ============================================
// DELETE /api/payments/{id}
// Soft delete payment configuration (PM only)
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && preg_match('/\/api\/payments\.php\/(\d+)$/', $request_uri, $matches)) {
    $id = $matches[1];
    
    // Check authentication and role
    if (!isLoggedIn()) {
        apiResponse(false, null, 'Authentication required', 401);
    }
    
    $userRole = getCurrentUserRole();
    if ($userRole !== 'project_manager') {
        apiResponse(false, null, 'Only Project Managers can delete payment configurations', 403);
    }
    
    if (!validateDBConnection($db)) {
        apiResponse(false, null, 'Database connection failed', 503);
    }
    
    try {
        $db->beginTransaction();
        
        // Soft delete - just set is_active to false
        $stmt = $db->getConnection()->prepare("
            UPDATE payment_configurations 
            SET is_active = 0, updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute([':id' => $id]);
        
        // Audit log
        $userId = getCurrentUserId();
        $auditStmt = $db->getConnection()->prepare("
            INSERT INTO payment_audit_logs 
            (payment_config_id, action, changed_by, ip_address, user_agent)
            VALUES 
            (:pid, 'DELETE', :user_id, :ip, :ua)
        ");
        
        $auditStmt->execute([
            ':pid' => $id,
            ':user_id' => $userId,
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ':ua' => $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
        
        $db->commit();
    } catch (Exception $e) {
        $db->rollback();
        error_log("DELETE payment error: " . $e->getMessage());
        apiResponse(false, null, 'Failed to delete payment: ' . $e->getMessage(), 500);
    }

    // Post-commit: deliberately outside the try/catch above — the soft
    // delete already committed, so a sync/log failure must not call
    // $db->rollback() on an already-committed transaction.
    try {
        if (function_exists('logActivity')) {
            logActivity('DELETE_PAYMENT_CONFIG', 'payment_configurations', $id);
        }

        jcSyncPricingTier(['id' => $id, 'is_active' => false, 'user_id' => $userId]);
        $db->getConnection()->prepare("UPDATE membership_plans mp JOIN payment_configurations pc ON pc.linked_plan_id = mp.plan_id
                                       SET mp.is_active = 0 WHERE pc.id = :id")->execute([':id' => $id]);
    } catch (Exception $e) {
        error_log("Post-commit step failed after DELETE_PAYMENT_CONFIG (id={$id}): " . $e->getMessage());
    }

    apiResponse(true, null, 'Payment configuration deleted successfully');
}

// ============================================
// PATCH /api/payments/{id}/toggle
// Toggle payment active status
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'PATCH' && preg_match('/\/api\/payments\.php\/(\d+)\/toggle$/', $request_uri, $matches)) {
    $id = $matches[1];
    
    if (!isLoggedIn() || getCurrentUserRole() !== 'project_manager') {
        apiResponse(false, null, 'Unauthorized', 401);
    }
    
    try {
        $db->beginTransaction();
        
        $stmt = $db->getConnection()->prepare("
            UPDATE payment_configurations 
            SET is_active = NOT is_active, updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute([':id' => $id]);
        
        $userId = getCurrentUserId();
        $auditStmt = $db->getConnection()->prepare("
            INSERT INTO payment_audit_logs 
            (payment_config_id, action, changed_by, ip_address, user_agent)
            VALUES 
            (:pid, 'TOGGLE_STATUS', :user_id, :ip, :ua)
        ");
        
        $auditStmt->execute([
            ':pid' => $id,
            ':user_id' => $userId,
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ':ua' => $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
        
        $db->commit();
    } catch (Exception $e) {
        $db->rollback();
        apiResponse(false, null, 'Failed to toggle status: ' . $e->getMessage(), 500);
    }

    // Post-commit: deliberately outside the try/catch above — the toggle
    // already committed, so a sync/log failure must not call
    // $db->rollback() on an already-committed transaction.
    try {
        if (function_exists('logActivity')) {
            logActivity('TOGGLE_PAYMENT_CONFIG', 'payment_configurations', $id);
        }

        $freshStmt = $db->getConnection()->prepare("SELECT name, amount, is_active, is_promo, metadata FROM payment_configurations WHERE id = :id");
        $freshStmt->execute([':id' => $id]);
        $fresh = $freshStmt->fetch(PDO::FETCH_ASSOC);
        if ($fresh) {
            jcSyncPricingTier([
                'id'        => $id,
                'name'      => $fresh['name'],
                'amount'    => $fresh['amount'],
                'is_active' => $fresh['is_active'],
                'is_promo'  => $fresh['is_promo'],
                'metadata'  => $fresh['metadata'],
                'user_id'   => $userId,
            ]);
            // staff plan lists (Add Member, Reactivate, Process payment) read membership_plans.is_active
            $db->getConnection()->prepare("UPDATE membership_plans mp JOIN payment_configurations pc ON pc.linked_plan_id = mp.plan_id
                                           SET mp.is_active = pc.is_active WHERE pc.id = :id")->execute([':id' => $id]);
        }
    } catch (Exception $e) {
        error_log("Post-commit step failed after TOGGLE_PAYMENT_CONFIG (id={$id}): " . $e->getMessage());
    }

    apiResponse(true, null, 'Payment status toggled successfully');
}

apiResponse(false, null, 'Invalid endpoint', 404);
?>