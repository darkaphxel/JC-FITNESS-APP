<?php
// ============================================
// SESSION MANAGEMENT - UPDATED WITH IMPROVED FLASH MESSAGES
// Fixed session configuration order
// ============================================

require_once __DIR__ . '/database.php';

class Session {
    private static $instance = null;
    private $db;
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function __construct() {
        $this->db = Database::getInstance();
        
        // Configure session settings BEFORE session starts
        $this->configureSession();
        
        // Start session if not started
        if (session_status() == PHP_SESSION_NONE) {
            session_start();
        }
        
        // Validate session
        $this->validateSession();
    }
    
    // Configure session settings - MUST be called before session_start()
    private function configureSession() {
        // Only configure if session hasn't started yet
        if (session_status() == PHP_SESSION_NONE) {
            // Set session name
            session_name('JCFITNESS_SESSION');
            
            // Session cookie parameters
            session_set_cookie_params([
                'lifetime' => 86400, // 24 hours
                'path' => '/',
                'domain' => '',
                // HTTPS-only whenever the request actually arrived over HTTPS —
                // stays false on local XAMPP (plain HTTP) but locks to TLS the
                // moment the site is served over it, instead of being
                // hardcoded off forever.
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                'httponly' => true,
                'samesite' => 'Strict'
            ]);
            
            // Session garbage collection
            ini_set('session.gc_maxlifetime', 86400);
            ini_set('session.gc_probability', 1);
            ini_set('session.gc_divisor', 100);
            
            // Don't use transparent sid
            ini_set('session.use_trans_sid', 0);
            
            // Use only cookies
            ini_set('session.use_only_cookies', 1);
            
            // Cache limiter
            session_cache_limiter('private_no_expire');
        }
    }
    
    // Validate session integrity
    private function validateSession() {
        // Only validate if session exists and user is logged in
        if (isset($_SESSION['user_id']) && isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
            
            // Verify user agent to prevent session hijacking
            if (isset($_SESSION['user_agent']) && $_SESSION['user_agent'] !== $_SERVER['HTTP_USER_AGENT']) {
                $this->destroy();
                return;
            }
            
            // Check session timeout
            if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > SESSION_TIMEOUT)) {
                $this->destroy();
                return;
            }
            
            // Update last activity
            $_SESSION['last_activity'] = time();
        }
    }
   
    // ============================================
// SESSION TIMEOUT - DYNAMIC FROM SETTINGS
// ============================================
// To make session timeout dynamic (editable from settings page), replace the hardcoded
// SESSION_TIMEOUT constant with database-driven value:
//
// // Get session timeout from settings (default 30 minutes)
// $timeout_minutes = 30;
// try {
//     $result = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'session_timeout'")->single();
//     if ($result && $result['setting_value']) {
//         $timeout_minutes = (int)$result['setting_value'];
//     }
// } catch (Exception $e) {
//     error_log("Failed to load session timeout setting: " . $e->getMessage());
// }
// $timeout_seconds = $timeout_minutes * 60;
//
// // Then use $timeout_seconds instead of SESSION_TIMEOUT constant
// ============================================
    // Set user session after login
    public function setUser($user) {
        // Regenerate session ID to prevent session fixation
        session_regenerate_id(true);
        
        $_SESSION['user_id'] = $user['user_id'];
        $_SESSION['email'] = $user['email'];
        $_SESSION['first_name'] = $user['first_name'];
        $_SESSION['last_name'] = $user['last_name'];
        $_SESSION['role_id'] = $user['role_id'];
        $_SESSION['role_name'] = $user['role_name'];
        $_SESSION['branch_id'] = $user['branch_id'] ?? null;
        $_SESSION['logged_in'] = true;
        $_SESSION['login_time'] = time();
        // Compared against users.password_changed_at on every protected
        // request (Auth::enforceAccountActive) — a password change re-stamps
        // it for the session that made the change, so only the others end.
        $_SESSION['auth_since'] = time();
        $_SESSION['last_activity'] = time();
        $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'];
        $_SESSION['ip_address'] = $_SERVER['REMOTE_ADDR'];
        
        // Update last login in database
        try {
            $this->db->query("UPDATE users SET last_login = NOW() WHERE user_id = :user_id")
                     ->bind(':user_id', $user['user_id'])
                     ->execute();
            
            $this->logActivity('LOGIN', 'users', $user['user_id']);
        } catch (Exception $e) {
            error_log("Login update error: " . $e->getMessage());
        }
    }
    
    // Check if user is logged in
    public function isLoggedIn() {
        return isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;
    }
    
    // Destroy session (logout)
    public function destroy() {
        if ($this->isLoggedIn()) {
            $this->logActivity('LOGOUT', 'users', $_SESSION['user_id'] ?? 0);
        }
        
        // Clear all session variables
        $_SESSION = array();
        
        // Delete session cookie
        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params["path"],
                $params["domain"],
                $params["secure"],
                $params["httponly"]
            );
        }
        
        // Destroy session
        session_destroy();
    }
    
    // Logout (alias for destroy)
    public function logout() {
        $this->destroy();
    }
    
    // Get user role
    public function getUserRole() {
        return $_SESSION['role_name'] ?? null;
    }
    
    // Get user ID
    public function getUserId() {
        return $_SESSION['user_id'] ?? null;
    }
    
    // Get branch ID
    public function getBranchId() {
        return $_SESSION['branch_id'] ?? null;
    }
    
    // Get full name
    public function getUserName() {
        return ($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '');
    }
    
    // Get user email
    public function getUserEmail() {
        return $_SESSION['email'] ?? null;
    }
    
    // Set flash message - IMPROVED VERSION
    public function setFlash($message, $type = 'info') {
        // Store flash message in session with a unique key to prevent conflicts
        $_SESSION['_flash'] = [
            'message' => $message,
            'type' => $type,
            'timestamp' => time()
        ];
        
        // Also store in a separate array for backward compatibility
        $_SESSION['flash_message'] = $message;
        $_SESSION['flash_type'] = $type;
    }
    
    // Get flash message - IMPROVED VERSION
    public function getFlash() {
        // Check for the new flash format
        if (isset($_SESSION['_flash'])) {
            $flash = $_SESSION['_flash'];
            unset($_SESSION['_flash']);
            return [
                'message' => $flash['message'],
                'type' => $flash['type']
            ];
        }
        
        // Check for backward compatibility
        if (isset($_SESSION['flash_message'])) {
            $message = $_SESSION['flash_message'];
            $type = $_SESSION['flash_type'] ?? 'info';
            unset($_SESSION['flash_message']);
            unset($_SESSION['flash_type']);
            return [
                'message' => $message,
                'type' => $type
            ];
        }
        
        return null;
    }
    
    // Check if flash message exists
    public function hasFlash() {
        return isset($_SESSION['_flash']) || isset($_SESSION['flash_message']);
    }
    
    // Display flash message as HTML
    public function displayFlash() {
        $flash = $this->getFlash();
        if ($flash) {
            $icon = match($flash['type']) {
                'success' => 'check-circle',
                'danger' => 'exclamation-circle',
                'warning' => 'exclamation-triangle',
                default => 'info-circle'
            };
            
            return "<div class='alert alert-{$flash['type']} alert-dismissible fade show' role='alert' style='position: fixed; top: 20px; right: 20px; z-index: 9999; min-width: 300px; animation: slideIn 0.3s ease-out;'>
                        <i class='fas fa-{$icon} me-2'></i>
                        " . htmlspecialchars($flash['message']) . "
                        <button type='button' class='btn-close' onclick=\"this.closest('.alert').remove()\" style='position: absolute; top: 50%; right: 12px; transform: translateY(-50%); background: transparent; border: none; font-size: 1.25rem; cursor: pointer;'>&times;</button>
                    </div>
                    <style>
                        @keyframes slideIn {
                            from {
                                transform: translateX(100%);
                                opacity: 0;
                            }
                            to {
                                transform: translateX(0);
                                opacity: 1;
                            }
                        }
                    </style>
                    <script>
                        setTimeout(function() {
                            const alert = document.querySelector('.alert');
                            if (alert) {
                                alert.style.opacity = '0';
                                alert.style.transform = 'translateX(100%)';
                                setTimeout(() => alert.remove(), 300);
                            }
                        }, 5000);
                    </script>";
        }
        return '';
    }
    
    // Log activity
    private function logActivity($action, $table, $record_id) {
        try {
            $this->db->query("INSERT INTO audit_logs (user_id, action, table_name, record_id, ip_address, user_agent) 
                              VALUES (:user_id, :action, :table_name, :record_id, :ip, :agent)")
                     ->bind(':user_id', $_SESSION['user_id'] ?? null)
                     ->bind(':action', $action)
                     ->bind(':table_name', $table)
                     ->bind(':record_id', $record_id)
                     ->bind(':ip', $_SERVER['REMOTE_ADDR'] ?? '')
                     ->bind(':agent', $_SERVER['HTTP_USER_AGENT'] ?? '')
                     ->execute();
        } catch (Exception $e) {
            error_log("Activity log error: " . $e->getMessage());
        }
    }
}

// Create global session instance
$session = Session::getInstance();
?>