<?php
// ============================================
// PROJECT MANAGER - SETTINGS
// System-wide configuration management
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/comms_helpers.php';   // announcement email daily budget
require_once '../includes/recaptcha.php';       // Security › Bot protection card
require_once '../includes/password_rules_ui.php';   // Change password: the shared rules + requirements box

// Ensure $auth is defined (included file may expose an Auth class/instance)
if (!isset($auth)) {
    if (class_exists('Auth') && method_exists('Auth', 'getInstance')) {
        $auth = Auth::getInstance();
    } elseif (class_exists('Auth')) {
        $auth = new Auth();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Authentication service unavailable.');
    }
}

$auth->requireRole(['project_manager']);
$db      = Database::getInstance();
$pdo     = $db->getConnection();   // raw PDO for LIMIT/OFFSET binding
// Ensure $session is defined (included file may expose a Session class/instance)
if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        $session = new Session();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Session service unavailable.');
    }
}
$auth->requireRole(['project_manager']);

$db      = Database::getInstance();
$user_id = $session->getUserId();

// -------------------------------------------------------
// Helper: upsert a single setting key/value
// -------------------------------------------------------
/**
 * Upsert a single setting key/value.
 *
 * @param Database $db Database instance
 * @param string   $key
 * @param mixed    $value
 * @param string   $type
 * @param int      $user_id
 * @return void
 */
function upsertSetting(Database $db, $key, $value, $type, $user_id): void {
    $db->query(
        "INSERT INTO settings (setting_key, setting_value, setting_type, updated_by)
         VALUES (:key, :value, :type, :uid)
         ON DUPLICATE KEY UPDATE
             setting_value = VALUES(setting_value),
             setting_type  = VALUES(setting_type),
             updated_by    = VALUES(updated_by)"
    )->bind(':key',   $key)
     ->bind(':value', $value)
     ->bind(':type',  $type)
     ->bind(':uid',   $user_id)
     ->execute();
}

// -------------------------------------------------------
// AJAX: Create Complete Backup (Tables + Views + Procedures + Functions + Triggers + Events)
// -------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'create_backup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    try {
        $pdo        = $db->getConnection();
        $backup_dir = __DIR__ . '/../backups/';

        if (!is_dir($backup_dir) && !mkdir($backup_dir, 0755, true)) {
            throw new Exception('Could not create backups directory.');
        }
        if (!is_writable($backup_dir)) {
            throw new Exception('Backups directory is not writable.');
        }

        $filename = 'backup_' . date('Y-m-d_H-i-s') . '.sql';
        $filepath = $backup_dir . $filename;
        $output   = [];

        $output[] = '-- JC Fitness Gym Database Backup (COMPLETE)';
        $output[] = '-- Generated: ' . date('Y-m-d H:i:s');
        $output[] = '-- ----------------------------------------';
        $output[] = '';
        $output[] = 'SET FOREIGN_KEY_CHECKS=0;';
        $output[] = 'SET SQL_MODE="NO_AUTO_VALUE_ON_ZERO";';
        // TIMESTAMP values below are read in this connection's time zone
        // (+08:00, set in database.php) — the restore must use the same one.
        $output[] = 'SET time_zone = ' . $pdo->quote((string)$pdo->query('SELECT @@session.time_zone')->fetchColumn()) . ';';
        $output[] = '';

        // ============================================
        // 1. BACKUP ALL TABLES (including structure and data)
        // ============================================
        $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_COLUMN);

        foreach ($tables as $table) {
            // Get CREATE TABLE statement
            $create_row = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_ASSOC);
            $create_sql = $create_row['Create Table'] ?? array_values($create_row)[1];

            $output[] = '';
            $output[] = "-- --------------------------------------------------------";
            $output[] = "-- Table: `{$table}`";
            $output[] = "-- --------------------------------------------------------";
            $output[] = "DROP TABLE IF EXISTS `{$table}`;";
            $output[] = $create_sql . ';';
            $output[] = '';

            // Get table data
            $rows = $pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                $columns     = '`' . implode('`, `', array_keys($rows[0])) . '`';
                $insert_rows = [];
                foreach ($rows as $row) {
                    $values = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote($v), array_values($row));
                    $insert_rows[] = '(' . implode(', ', $values) . ')';
                    if (count($insert_rows) >= 100) {
                        $output[] = "INSERT INTO `{$table}` ({$columns}) VALUES";
                        $output[] = implode(",\n", $insert_rows) . ';';
                        $insert_rows = [];
                    }
                }
                if (!empty($insert_rows)) {
                    $output[] = "INSERT INTO `{$table}` ({$columns}) VALUES";
                    $output[] = implode(",\n", $insert_rows) . ';';
                }
                $output[] = '';
            }
        }

        // ============================================
        // 2. BACKUP ALL VIEWS
        // ============================================
        $views = $pdo->query('SHOW FULL TABLES WHERE Table_type = "VIEW"')->fetchAll(PDO::FETCH_COLUMN);
        
        if (!empty($views)) {
            $output[] = '-- ============================================';
            $output[] = '-- VIEWS';
            $output[] = '-- ============================================';
            $output[] = '';
            
            foreach ($views as $view) {
                $create_row = $pdo->query("SHOW CREATE VIEW `{$view}`")->fetch(PDO::FETCH_ASSOC);
                $create_sql = $create_row['Create View'] ?? '';
                
                if ($create_sql) {
                    $output[] = "DROP VIEW IF EXISTS `{$view}`;";
                    $output[] = $create_sql . ';';
                    $output[] = '';
                }
            }
        }

        // ============================================
        // 3. BACKUP ALL STORED PROCEDURES
        // ============================================
        $procedures = $pdo->query("SHOW PROCEDURE STATUS WHERE Db = DATABASE()")->fetchAll(PDO::FETCH_ASSOC);
        
        if (!empty($procedures)) {
            $output[] = '-- ============================================';
            $output[] = '-- STORED PROCEDURES';
            $output[] = '-- ============================================';
            $output[] = '';
            $output[] = 'DELIMITER $$';
            $output[] = '';
            
            foreach ($procedures as $proc) {
                $proc_name = $proc['Name'];
                $create_stmt = $pdo->query("SHOW CREATE PROCEDURE `{$proc_name}`")->fetch(PDO::FETCH_ASSOC);
                $create_sql = $create_stmt['Create Procedure'] ?? '';
                
                if ($create_sql) {
                    $output[] = "DROP PROCEDURE IF EXISTS `{$proc_name}`$$";
                    $output[] = $create_sql . '$$';
                    $output[] = '';
                }
            }
            
            $output[] = 'DELIMITER ;';
            $output[] = '';
        }

        // ============================================
        // 4. BACKUP ALL FUNCTIONS
        // ============================================
        $functions = $pdo->query("SHOW FUNCTION STATUS WHERE Db = DATABASE()")->fetchAll(PDO::FETCH_ASSOC);
        
        if (!empty($functions)) {
            $output[] = '-- ============================================';
            $output[] = '-- FUNCTIONS';
            $output[] = '-- ============================================';
            $output[] = '';
            $output[] = 'DELIMITER $$';
            $output[] = '';
            
            foreach ($functions as $func) {
                $func_name = $func['Name'];
                $create_stmt = $pdo->query("SHOW CREATE FUNCTION `{$func_name}`")->fetch(PDO::FETCH_ASSOC);
                $create_sql = $create_stmt['Create Function'] ?? '';
                
                if ($create_sql) {
                    $output[] = "DROP FUNCTION IF EXISTS `{$func_name}`$$";
                    $output[] = $create_sql . '$$';
                    $output[] = '';
                }
            }
            
            $output[] = 'DELIMITER ;';
            $output[] = '';
        }

        // ============================================
        // 5. BACKUP ALL TRIGGERS
        // ============================================
        $triggers = $pdo->query("SHOW TRIGGERS")->fetchAll(PDO::FETCH_ASSOC);
        
        if (!empty($triggers)) {
            $output[] = '-- ============================================';
            $output[] = '-- TRIGGERS';
            $output[] = '-- ============================================';
            $output[] = '';
            $output[] = 'DELIMITER $$';
            $output[] = '';
            
            foreach ($triggers as $trigger) {
                $trigger_name = $trigger['Trigger'];
                $create_stmt = $pdo->query("SHOW CREATE TRIGGER `{$trigger_name}`")->fetch(PDO::FETCH_ASSOC);
                $create_sql = $create_stmt['SQL Original Statement'] ?? '';
                
                if ($create_sql) {
                    $output[] = "DROP TRIGGER IF EXISTS `{$trigger_name}`$$";
                    $output[] = $create_sql . '$$';
                    $output[] = '';
                }
            }
            
            $output[] = 'DELIMITER ;';
            $output[] = '';
        }

        // ============================================
        // 6. BACKUP ALL EVENTS
        // ============================================
        $events = $pdo->query("SHOW EVENTS")->fetchAll(PDO::FETCH_ASSOC);
        
        if (!empty($events)) {
            $output[] = '-- ============================================';
            $output[] = '-- EVENTS';
            $output[] = '-- ============================================';
            $output[] = '';
            $output[] = 'DELIMITER $$';
            $output[] = '';
            
            foreach ($events as $event) {
                $event_name = $event['Name'];
                $create_stmt = $pdo->query("SHOW CREATE EVENT `{$event_name}`")->fetch(PDO::FETCH_ASSOC);
                $create_sql = $create_stmt['Create Event'] ?? '';
                
                if ($create_sql) {
                    $output[] = "DROP EVENT IF EXISTS `{$event_name}`$$";
                    $output[] = $create_sql . '$$';
                    $output[] = '';
                }
            }
            
            $output[] = 'DELIMITER ;';
            $output[] = '';
        }

        $output[] = 'SET FOREIGN_KEY_CHECKS=1;';
        $sql_content = implode("\n", $output);

        if (file_put_contents($filepath, $sql_content) === false) {
            throw new Exception('Failed to write backup file.');
        }

        // Log to audit_logs
        try {
            $db->query(
                "INSERT INTO audit_logs (user_id, action, table_name, new_data, ip_address, user_agent, created_at)
                 VALUES (:uid, 'BACKUP', 'database', :data, :ip, :ua, NOW())"
            )->bind(':uid',  $user_id)
             ->bind(':data', json_encode([
                 'file' => $filename, 
                 'size_kb' => round(strlen($sql_content) / 1024, 2),
                 'tables' => count($tables),
                 'views' => count($views),
                 'procedures' => count($procedures),
                 'functions' => count($functions),
                 'triggers' => count($triggers),
                 'events' => count($events)
             ]))
             ->bind(':ip',   $_SERVER['REMOTE_ADDR'] ?? '')
             ->bind(':ua',   $_SERVER['HTTP_USER_AGENT'] ?? '')
             ->execute();
        } catch (Exception $e) {
            error_log('Backup audit log error: ' . $e->getMessage());
        }

        echo json_encode([
            'success'  => true,
            'message'  => 'Complete backup created successfully.',
            'filename' => $filename,
            'size'     => round(strlen($sql_content) / 1024, 2) . ' KB',
            'stats'    => [
                'tables' => count($tables),
                'views' => count($views),
                'procedures' => count($procedures),
                'functions' => count($functions),
                'triggers' => count($triggers),
                'events' => count($events)
            ]
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// -------------------------------------------------------
// AJAX: Delete Backup
// -------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'delete_backup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    try {
        $filename   = basename(sanitize($_POST['filename'] ?? ''));
        $backup_dir = __DIR__ . '/../backups/';
        $filepath   = $backup_dir . $filename;

        if (empty($filename) || !preg_match('/^backup_[\d_\-]+\.sql$/', $filename)) {
            throw new Exception('Invalid filename.');
        }
        if (!file_exists($filepath)) {
            throw new Exception('Backup file not found.');
        }
        if (!unlink($filepath)) {
            throw new Exception('Could not delete the backup file.');
        }

        echo json_encode(['success' => true, 'message' => 'Backup deleted.']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// -------------------------------------------------------
// AJAX: Download Backup
// -------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'download_backup' && isset($_GET['file'])) {
    $filename   = basename($_GET['file']);
    $backup_dir = __DIR__ . '/../backups/';
    $filepath   = $backup_dir . $filename;
    
    if (file_exists($filepath) && preg_match('/^backup_[\d_\-]+\.sql$/', $filename)) {
        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($filepath));
        readfile($filepath);
        exit;
    } else {
        die('File not found or invalid.');
    }
}

// -------------------------------------------------------
// AJAX: Save Settings (all sections)
// Called via fetch() from JS — never causes a page reload
// -------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'save_settings' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    try {
        $section = $_POST['section'] ?? '';

        // The form posts "0" for a switch that's off, so test the value — isset() saved every switch as on
        $on = function ($name) { return ($_POST[$name] ?? '0') === '1' ? 1 : 0; };
        if ($section === 'notifications') {
            // Validate first, so a rejected save changes nothing
            $cap = null;
            if (isset($_POST['announcement_email_daily_cap'])) {
                $cap = filter_var(trim((string)$_POST['announcement_email_daily_cap']), FILTER_VALIDATE_INT);
                if ($cap === false || $cap < 0 || $cap > 5000) {
                    echo json_encode(['success' => false, 'message' => 'Announcement emails per day must be a whole number from 0 to 5,000.']);
                    exit;
                }
            }
            upsertSetting($db, 'enable_email_notifications', $on('enable_email'), 'boolean', $user_id);
            upsertSetting($db, 'enable_sms_notifications',   $on('enable_sms'),   'boolean', $user_id);
            upsertSetting($db, 'enable_inapp_notifications', $on('enable_inapp'), 'boolean', $user_id);
            if ($cap !== null) upsertSetting($db, 'announcement_email_daily_cap', $cap, 'number', $user_id);
            echo json_encode(['success' => true, 'message' => 'Notification settings updated successfully!']);

        } elseif ($section === 'adjustments') {
            // Largest discount (%) a Brand Ambassador may give that isn't on the discount list
            // (includes/payment_proofs.php jcReadAdjustment); listed discounts always apply in full
            $max = filter_var(str_replace('%', '', trim((string)($_POST['max_ba_discount_pct'] ?? ''))), FILTER_VALIDATE_FLOAT);
            if ($max === false || $max < 0 || $max > 100) {
                echo json_encode(['success' => false, 'message' => 'The Club Admin limit must be a percentage from 0 to 100 (0 = only the discounts on the list).']);
                exit;
            }
            $old = getSetting('max_ba_discount_pct', JC_BA_DISCOUNT_PCT_DEFAULT);
            upsertSetting($db, 'max_ba_discount_pct', round($max, 2), 'number', $user_id);
            if (round((float)$old, 2) !== round($max, 2)) logActivity('DISCOUNT_LIMIT_UPDATE', 'settings', null, ['percent' => (float)$old], ['percent' => round($max, 2)]);
            echo json_encode(['success' => true, 'message' => $max > 0 ? 'Saved — Club Admins can give up to ' . jcDiscountPctText($max) . ' without a listed discount.'
                                                                        : 'Saved — Club Admins can only give the discounts on the list.']);

        } elseif ($section === 'security') {
            // Days a device stays trusted after its 2FA code (Auth::trustThisDevice; 0 = always ask)
            $trustDays = $_POST['trusted_device_days'] ?? null;
            if ($trustDays !== null && !in_array((string)$trustDays, ['0', '7', '30', '90'], true)) {
                echo json_encode(['success' => false, 'message' => 'Choose how long a device stays trusted from the list.']);
                exit;
            }
            // Members' emailed sign-in code (Auth::memberCodeMode): every | new_device | off
            $memberCode = $_POST['member_signin_code'] ?? null;
            if ($memberCode !== null && !in_array((string)$memberCode, ['every', 'new_device', 'off'], true)) {
                echo json_encode(['success' => false, 'message' => 'Choose when members get a sign-in code from the list.']);
                exit;
            }
            upsertSetting($db, 'max_login_attempts', (int)($_POST['max_login_attempts'] ?? 5),  'number',  $user_id);
            upsertSetting($db, 'require_2fa',        $on('require_2fa'),                        'boolean', $user_id);
            if ($trustDays !== null) upsertSetting($db, 'trusted_device_days', (int)$trustDays, 'number', $user_id);
            if ($memberCode !== null) upsertSetting($db, 'member_signin_code', (string)$memberCode, 'text', $user_id);
            echo json_encode(['success' => true, 'message' => 'Security settings updated successfully!']);

        } elseif ($section === 'captcha') {
            // Keys live in .env; only the on/off switch and sensitivity are stored here
            $sensitivity = $_POST['recaptcha_sensitivity'] ?? null;
            if ($sensitivity !== null && !isset(JC_CAPTCHA_SENSITIVITY[$sensitivity])) {
                echo json_encode(['success' => false, 'message' => 'Choose a sensitivity from the list.']);
                exit;
            }
            if ($sensitivity === 'always' && !jcCaptchaPuzzleReady()) {
                echo json_encode(['success' => false, 'message' => 'The puzzle test needs the picture-puzzle key in .env.']);
                exit;
            }
            upsertSetting($db, 'recaptcha_enabled', $on('recaptcha_enabled'), 'boolean', $user_id);
            if ($sensitivity !== null) upsertSetting($db, 'recaptcha_sensitivity', $sensitivity, 'text', $user_id);
            echo json_encode(['success' => true, 'message' => 'Bot protection settings updated.']);

        } elseif ($section === 'password') {
            $current  = $_POST['current_password'] ?? '';
            $new      = $_POST['new_password']     ?? '';
            $confirm  = $_POST['confirm_password'] ?? '';

            // The same rules as sign-up, resets, members and trainers (includes/password_policy.php)
            $user = $db->query("SELECT email, first_name, last_name, password_hash FROM users WHERE user_id = :uid")
                       ->bind(':uid', $user_id)->single();
            $policyError = $new !== '' ? jcPasswordError($new, ['email' => $user['email'] ?? '', 'first_name' => $user['first_name'] ?? '',
                                                                 'last_name' => $user['last_name'] ?? '', 'current_hash' => $user['password_hash'] ?? ''])
                                       : null;
            if (empty($current) || empty($new) || empty($confirm)) {
                echo json_encode(['success' => false, 'message' => 'All password fields are required.']);
            } elseif ($policyError) {
                echo json_encode(['success' => false, 'message' => $policyError]);
            } elseif ($new !== $confirm) {
                echo json_encode(['success' => false, 'message' => 'New passwords do not match.']);
            } elseif (!$user || !password_verify($current, $user['password_hash'])) {
                echo json_encode(['success' => false, 'message' => 'Current password is incorrect.']);
            } else {
                // Saves it, signs out every other session on the old password, voids reset links
                jcSetPassword($db, (int)$user_id, $new);
                $_SESSION['auth_since'] = time();   // this session stays signed in
                logActivity('PASSWORD_CHANGE', 'users', $user_id);
                echo json_encode(['success' => true, 'message' => 'Password changed successfully!']);
            }

        } else {
            echo json_encode(['success' => false, 'message' => 'Unknown section.']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
    }
    exit;
}

// -------------------------------------------------------
// AJAX: One-time sign-up fees + PT packages (Settings › Payment plans)
//   GET  action=price_list            fees and packages (all, with what's been sold)
//   POST action=save_fee     (CSRF)   fee_id (0 = new), fee_name, amount
//   POST action=toggle_fee   (CSRF)   fee_id — charged at sign-up or not
//   POST action=save_pt      (CSRF)   package_id (0 = new), package_name, sessions, price, validity_days ('' = no expiry)
//   POST action=toggle_pt    (CSRF)   package_id — on sale or not (members who bought it keep their sessions)
// Every change goes to the Audit trail (FEE_* / PT_PACKAGE_CONFIG_*). Tables come from
// includes/pricing_schema.php.
// -------------------------------------------------------
if (isset($_GET['action']) && in_array($_GET['action'], ['price_list', 'save_fee', 'toggle_fee', 'save_pt', 'toggle_pt'], true)) {
    header('Content-Type: application/json');
    require_once '../includes/pt_packages.php';
    $act = $_GET['action'];
    $out = fn(array $a) => exit(json_encode($a));
    if (!jcPricingReady()) $out(['success' => false, 'message' => 'The price list isn\'t set up on this database yet. Reload the page in a minute.']);
    $pdo = $db->getConnection();
    $listFees = fn() => $pdo->query("SELECT f.fee_id, f.fee_name, f.amount, f.is_active, f.display_order FROM membership_fees f ORDER BY f.display_order, f.fee_id")->fetchAll(PDO::FETCH_ASSOC);
    $listPt   = fn() => $pdo->query("SELECT pk.*, (SELECT COUNT(*) FROM member_pt_packages x WHERE x.package_id = pk.package_id AND x.status <> 'Cancelled') AS sold
                                     FROM pt_packages pk ORDER BY pk.display_order, pk.sessions, pk.package_id")->fetchAll(PDO::FETCH_ASSOC);
    if ($act === 'price_list') $out(['success' => true, 'fees' => $listFees(), 'packages' => $listPt()]);

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $out(['success' => false, 'message' => 'Your session has expired. Reload the page and try again.']);
    }
    $money = function ($v, float $max) { $v = str_replace([',', '₱', ' '], '', trim((string)$v)); return is_numeric($v) && (float)$v >= 0 && (float)$v <= $max ? round((float)$v, 2) : null; };
    $line  = fn($k) => trim((string)preg_replace('/\s+/u', ' ', (string)($_POST[$k] ?? '')));

    if ($act === 'save_fee' || $act === 'toggle_fee') {
        $id  = (int)($_POST['fee_id'] ?? 0);
        $old = $id ? ($pdo->query("SELECT * FROM membership_fees WHERE fee_id = " . $id)->fetch(PDO::FETCH_ASSOC) ?: null) : null;
        if ($id && !$old) $out(['success' => false, 'message' => 'That fee no longer exists.']);
        if ($act === 'toggle_fee') {
            $pdo->prepare("UPDATE membership_fees SET is_active = 1 - is_active, updated_by = :u WHERE fee_id = :id")->execute([':u' => $user_id, ':id' => $id]);
            logActivity((int)$old['is_active'] ? 'FEE_SWITCHED_OFF' : 'FEE_SWITCHED_ON', 'membership_fees', $id, ['is_active' => (int)$old['is_active']], ['is_active' => 1 - (int)$old['is_active'], 'fee' => $old['fee_name']]);
            $out(['success' => true, 'message' => $old['fee_name'] . ((int)$old['is_active'] ? ' is no longer charged at sign-up.' : ' is charged at sign-up again.'), 'fees' => $listFees()]);
        }
        $name = $line('fee_name'); $amt = $money($_POST['amount'] ?? '', 100000);
        if ($name === '' || mb_strlen($name) > 100) $out(['success' => false, 'message' => 'Enter the fee\'s name (up to 100 characters).']);
        if ($amt === null || $amt <= 0) $out(['success' => false, 'message' => 'Enter the fee amount (₱1 to ₱100,000).']);
        $name = strip_tags($name);   // shown escaped everywhere
        if ($id) {
            $pdo->prepare("UPDATE membership_fees SET fee_name = :n, amount = :a, updated_by = :u WHERE fee_id = :id")->execute([':n' => $name, ':a' => $amt, ':u' => $user_id, ':id' => $id]);
        } else {
            $ord = (int)$pdo->query("SELECT COALESCE(MAX(display_order), 0) + 1 FROM membership_fees")->fetchColumn();
            $pdo->prepare("INSERT INTO membership_fees (fee_name, amount, is_active, display_order, updated_by) VALUES (:n, :a, 1, :o, :u)")->execute([':n' => $name, ':a' => $amt, ':o' => $ord, ':u' => $user_id]);
            $id = (int)$pdo->lastInsertId();
        }
        logActivity($old ? 'FEE_UPDATED' : 'FEE_ADDED', 'membership_fees', $id, $old ? ['fee' => $old['fee_name'], 'amount' => (float)$old['amount']] : null, ['fee' => $name, 'amount' => $amt]);
        $out(['success' => true, 'message' => $old ? 'Fee updated.' : 'Fee added — new members pay it with their first payment.', 'fees' => $listFees()]);
    }

    // PT packages
    $id  = (int)($_POST['package_id'] ?? 0);
    $old = $id ? ($pdo->query("SELECT * FROM pt_packages WHERE package_id = " . $id)->fetch(PDO::FETCH_ASSOC) ?: null) : null;
    if ($id && !$old) $out(['success' => false, 'message' => 'That package no longer exists.']);
    if ($act === 'toggle_pt') {
        $pdo->prepare("UPDATE pt_packages SET is_active = 1 - is_active, updated_by = :u WHERE package_id = :id")->execute([':u' => $user_id, ':id' => $id]);
        logActivity((int)$old['is_active'] ? 'PT_PACKAGE_CONFIG_OFF' : 'PT_PACKAGE_CONFIG_ON', 'pt_packages', $id, ['is_active' => (int)$old['is_active']], ['is_active' => 1 - (int)$old['is_active'], 'package' => $old['package_name']]);
        $out(['success' => true, 'message' => $old['package_name'] . ((int)$old['is_active'] ? ' is off sale. Members who bought it keep their sessions.' : ' is on sale again.'), 'packages' => $listPt()]);
    }
    $sessions = (int)($_POST['sessions'] ?? 0);
    $price    = $money($_POST['price'] ?? '', 1000000);
    $valid    = trim((string)($_POST['validity_days'] ?? ''));
    $name     = $line('package_name');
    if ($sessions < 1 || $sessions > 500) $out(['success' => false, 'message' => 'Sessions: a whole number from 1 to 500.']);
    if ($price === null || $price <= 0) $out(['success' => false, 'message' => 'Enter the package price.']);
    if ($valid !== '' && (!ctype_digit($valid) || (int)$valid < 1 || (int)$valid > 1095)) $out(['success' => false, 'message' => 'Use within: 1 to 1,095 days, or leave it empty for no expiry.']);
    if ($name === '') $name = $sessions . ' session' . ($sessions === 1 ? '' : 's');
    if (mb_strlen($name) > 100) $out(['success' => false, 'message' => 'Package name: 100 characters at most.']);
    $name = strip_tags($name);
    $params = [':n' => $name, ':s' => $sessions, ':p' => $price, ':v' => $valid === '' ? null : (int)$valid, ':u' => $user_id];
    if ($id) {
        $pdo->prepare("UPDATE pt_packages SET package_name = :n, sessions = :s, price = :p, validity_days = :v, updated_by = :u WHERE package_id = :id")->execute($params + [':id' => $id]);
    } else {
        $ord = (int)$pdo->query("SELECT COALESCE(MAX(display_order), 0) + 1 FROM pt_packages")->fetchColumn();
        $pdo->prepare("INSERT INTO pt_packages (package_name, sessions, price, validity_days, is_active, display_order, updated_by) VALUES (:n, :s, :p, :v, 1, :o, :u)")->execute($params + [':o' => $ord]);
        $id = (int)$pdo->lastInsertId();
    }
    logActivity($old ? 'PT_PACKAGE_CONFIG_UPDATE' : 'PT_PACKAGE_CONFIG_ADD', 'pt_packages', $id,
                $old ? ['package' => $old['package_name'], 'sessions' => (int)$old['sessions'], 'price' => (float)$old['price'], 'validity_days' => $old['validity_days']] : null,
                ['package' => $name, 'sessions' => $sessions, 'price' => $price, 'validity_days' => $valid === '' ? null : (int)$valid]);
    $out(['success' => true, 'message' => $old ? 'Package updated. Members who already bought it keep what they paid for.' : 'Package added — it\'s on sale now.', 'packages' => $listPt()]);
}

// -------------------------------------------------------
// AJAX: the discount list (Settings › Payment plans › Discounts — includes/discounts.php)
//   GET  action=discounts                 every discount, with how many payments used it
//   POST action=save_discount   (CSRF)    discount_id (0 = new), discount_name, percent, applies_to
//   POST action=toggle_discount (CSRF)    discount_id — offered in the payment dialogs or not
//   POST action=delete_discount (CSRF)    discount_id — only one no payment used (else switch it off)
// Every change goes to the Audit trail (DISCOUNT_CONFIG_*).
// -------------------------------------------------------
if (isset($_GET['action']) && in_array($_GET['action'], ['discounts', 'save_discount', 'toggle_discount', 'delete_discount'], true)) {
    header('Content-Type: application/json');
    require_once '../includes/discounts.php';
    $act = $_GET['action'];
    $out = fn(array $a) => exit(json_encode($a));
    if (!jcDiscountsReady()) $out(['success' => false, 'message' => 'The discount list isn\'t set up on this database yet. Reload the page in a minute.']);
    $pdo  = $db->getConnection();
    $list = fn() => $pdo->query("SELECT d.discount_id, d.discount_name, d.percent, d.applies_to, d.is_active, d.display_order,
                                        (SELECT COUNT(*) FROM payments p WHERE p.discount_id = d.discount_id) AS used
                                 FROM payment_discounts d ORDER BY d.display_order, d.percent, d.discount_id")->fetchAll(PDO::FETCH_ASSOC);
    if ($act === 'discounts') $out(['success' => true, 'discounts' => $list(), 'limit' => jcMaxBaDiscountPct()]);

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $out(['success' => false, 'message' => 'Your session has expired. Reload the page and try again.']);
    }
    $id  = (int)($_POST['discount_id'] ?? 0);
    $old = null;
    if ($id) {
        $st = $pdo->prepare("SELECT d.*, (SELECT COUNT(*) FROM payments p WHERE p.discount_id = d.discount_id) AS used FROM payment_discounts d WHERE d.discount_id = :id");
        $st->execute([':id' => $id]);
        $old = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$old) $out(['success' => false, 'message' => 'That discount no longer exists.']);
    }
    $label = fn(array $r) => ['discount' => $r['discount_name'], 'percent' => round((float)$r['percent'], 2), 'for' => JC_DISCOUNT_FOR[$r['applies_to']] ?? $r['applies_to']];

    if ($act === 'toggle_discount') {
        if (!$old) $out(['success' => false, 'message' => 'Choose a discount.']);
        $pdo->prepare("UPDATE payment_discounts SET is_active = 1 - is_active, updated_by = :u WHERE discount_id = :id")->execute([':u' => $user_id, ':id' => $id]);
        logActivity((int)$old['is_active'] ? 'DISCOUNT_CONFIG_OFF' : 'DISCOUNT_CONFIG_ON', 'payment_discounts', $id, ['is_active' => (int)$old['is_active']], $label($old) + ['is_active' => 1 - (int)$old['is_active']]);
        $out(['success' => true, 'message' => $old['discount_name'] . ((int)$old['is_active'] ? ' is no longer offered. Payments that got it keep it.' : ' is offered again.'), 'discounts' => $list()]);
    }
    if ($act === 'delete_discount') {
        if (!$old) $out(['success' => false, 'message' => 'Choose a discount.']);
        if ((int)$old['used'] > 0) $out(['success' => false, 'message' => $old['discount_name'] . ' is on ' . number_format((int)$old['used']) . ' payment' . ((int)$old['used'] === 1 ? '' : 's') . ', so it stays for the records. Switch it off instead.']);
        $pdo->prepare("DELETE FROM payment_discounts WHERE discount_id = :id")->execute([':id' => $id]);
        logActivity('DISCOUNT_CONFIG_DELETE', 'payment_discounts', $id, $label($old), $label($old));
        $out(['success' => true, 'message' => $old['discount_name'] . ' removed.', 'discounts' => $list()]);
    }

    // save_discount
    $name = strip_tags(trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['discount_name'] ?? ''))));   // shown escaped everywhere
    $pct  = filter_var(str_replace('%', '', trim((string)($_POST['percent'] ?? ''))), FILTER_VALIDATE_FLOAT);
    $for  = (string)($_POST['applies_to'] ?? 'all');
    if ($name === '' || mb_strlen($name) > 80) $out(['success' => false, 'message' => 'Enter the discount\'s name (up to 80 characters), e.g. Senior citizen.']);
    if ($pct === false || $pct < 0.01 || $pct > 100) $out(['success' => false, 'message' => 'Enter the discount as a percentage from 0.01 to 100.']);
    if (!isset(JC_DISCOUNT_FOR[$for])) $out(['success' => false, 'message' => 'Choose what the discount is for.']);
    $dup = $pdo->prepare("SELECT 1 FROM payment_discounts WHERE LOWER(discount_name) = LOWER(:n) AND discount_id <> :id LIMIT 1");
    $dup->execute([':n' => $name, ':id' => $id]);
    if ($dup->fetchColumn()) $out(['success' => false, 'message' => 'There is already a discount called ' . $name . '.']);
    $pct = round($pct, 2);
    if ($old) {
        $pdo->prepare("UPDATE payment_discounts SET discount_name = :n, percent = :p, applies_to = :f, updated_by = :u WHERE discount_id = :id")
            ->execute([':n' => $name, ':p' => $pct, ':f' => $for, ':u' => $user_id, ':id' => $id]);
    } else {
        $ord = (int)$pdo->query("SELECT COALESCE(MAX(display_order), 0) + 1 FROM payment_discounts")->fetchColumn();
        $pdo->prepare("INSERT INTO payment_discounts (discount_name, percent, applies_to, is_active, display_order, created_by, updated_by) VALUES (:n, :p, :f, 1, :o, :u, :u2)")
            ->execute([':n' => $name, ':p' => $pct, ':f' => $for, ':o' => $ord, ':u' => $user_id, ':u2' => $user_id]);
        $id = (int)$pdo->lastInsertId();
    }
    logActivity($old ? 'DISCOUNT_CONFIG_UPDATE' : 'DISCOUNT_CONFIG_ADD', 'payment_discounts', $id, $old ? $label($old) : null,
                ['discount' => $name, 'percent' => $pct, 'for' => JC_DISCOUNT_FOR[$for]]);
    $out(['success' => true, 'message' => $old ? 'Discount updated. Payments that already got it keep their amount.' : 'Discount added — staff can pick it in every payment dialog now.', 'discounts' => $list()]);
}

// ── Page load: just read settings (no POST processing needed anymore) ──

// Determine which tab should be active after a POST
$active_tab = in_array($_GET['tab'] ?? '', ['payments', 'notifications', 'security', 'backup'], true) ? $_GET['tab'] : 'payments';

// Get current settings
$settings = [];
$result = $db->query("SELECT setting_key, setting_value FROM settings")->resultSet();
foreach ($result as $row) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

// Set default values if not exist
$default_settings = [
    'enable_email_notifications' => 1,
    'enable_sms_notifications' => 0,
    'enable_inapp_notifications' => 1,
    'announcement_email_daily_cap' => COMMS_EMAIL_DAILY_CAP,
    'max_login_attempts' => 5,
    'require_2fa' => 0,
    'trusted_device_days' => 30,
    'member_signin_code' => 'every',
    'max_ba_discount_pct' => JC_BA_DISCOUNT_PCT_DEFAULT
];

foreach ($default_settings as $key => $default) {
    if (!isset($settings[$key])) {
        $settings[$key] = $default;
    }
}
?>
<?php
$backup_dir = '../backups/';
if (!is_dir($backup_dir)) {
    @mkdir($backup_dir, 0755, true);
}
$backups = glob($backup_dir . 'backup_*.sql') ?: [];
rsort($backups);
$stTabs = ['payments' => 'Payment plans', 'notifications' => 'Notifications', 'security' => 'Security', 'backup' => 'Backup & restore'];
?>
<div class="jc-page">
    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Settings</h2>
            <p class="jc-page-sub">System-wide configuration and preferences</p>
        </div>
    </div>

    <nav class="jc-tabbar" role="tablist" aria-label="Settings sections">
        <?php foreach ($stTabs as $k => $label): ?>
        <button type="button" class="jc-tabbar-item<?= $active_tab === $k ? ' is-active' : '' ?>" role="tab" data-tab="<?= $k ?>"
                aria-selected="<?= $active_tab === $k ? 'true' : 'false' ?>" aria-controls="<?= $k ?>-tab"><?= jcE($label) ?></button>
        <?php endforeach; ?>
    </nav>

    <!-- ══ Payment plans ══ -->
    <section class="jc-stack" id="payments-tab" role="tabpanel" <?= $active_tab === 'payments' ? '' : 'hidden' ?>>
        <div class="jc-card jc-table-card">
            <?= jcTableToolbar(['title' => 'Payment plans', 'count' => 0, 'noun' => 'plan', 'placeholder' => 'Search plans…',
                                'actions' => '<button type="button" class="jc-btn jc-btn--primary" onclick="openPaymentPlanModal()"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add plan</button>']) ?>
            <div class="jc-table-wrap">
                <?php /* Fixed columns (jc-ui.css .jc-table--fixed): % = share of the width. Price sits last, beside the
                         actions, so the right-aligned amount isn't crowded against the next left-aligned column. */ ?>
                <table class="jc-table jc-table--fixed" data-jc-table id="paymentPlansTable" data-empty-title="No payment plans yet" data-empty-text="Add a plan to make it available to Club Admins." data-empty-icon="fa-credit-card">
                    <thead><tr>
                        <th style="width:100%">Plan</th><th style="width:58%">Billing</th><th data-priority="low" style="width:40%">Covers</th>
                        <th style="width:75%">Special offer <i class="fa-solid fa-circle-info jc-help-icon" aria-hidden="true" data-jc-tip="Tick a plan to sell it as a special offer: shown on the homepage and the sign-up form only, never to members renewing. Its sales show in Reports › Revenue › Special offers."></i></th>
                        <th style="width:50%">Status</th><th class="jc-num" style="width:50%">Price</th>
                        <th class="jc-col-actions jc-col-actions--3"><span class="jc-sr-only">Actions</span></th>
                    </tr></thead>
                    <tbody id="paymentPlansBody"><tr class="jc-table-skel"><td colspan="7"><span class="jc-skeleton jc-skeleton--line"></span></td></tr></tbody>
                </table>
            </div>
        </div>
        <p class="jc-page-sub">Active plans are on sale everywhere: sign-up, Club Admins and member renewals. Monthly plans are paid every month while their contract runs — a member on one keeps paying it at the same rate until the contract ends. Special offers are for new sign-ups only.</p>

        <div class="jc-grid-2 st-price-grid">
            <div class="jc-card jc-table-card">
                <?= jcTableToolbar(['title' => 'One-time fees', 'search' => false,
                                    'actions' => '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" onclick="openFeeModal()"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add fee</button>']) ?>
                <div class="jc-table-wrap">
                    <table class="jc-table" id="feesTable">
                        <thead><tr><th>Fee</th><th>Status</th><th class="jc-num">Amount</th><th class="jc-col-actions jc-col-actions--2"><span class="jc-sr-only">Actions</span></th></tr></thead>
                        <tbody id="feesBody"><tr class="jc-table-skel"><td colspan="4"><span class="jc-skeleton jc-skeleton--line"></span></td></tr></tbody>
                    </table>
                </div>
                <p class="jc-help st-card-note">Charged once, with a new member's first payment (sign-up, Club Admin › Add Member, approval). Renewals don't pay them.</p>
            </div>
            <div class="jc-card jc-table-card">
                <?= jcTableToolbar(['title' => 'PT packages', 'search' => false,
                                    'actions' => '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" onclick="openPtModal()"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add package</button>']) ?>
                <div class="jc-table-wrap">
                    <table class="jc-table" id="ptTable">
                        <thead><tr><th>Package</th><th data-priority="low">Per session</th><th>Status</th><th class="jc-num">Price</th><th class="jc-col-actions jc-col-actions--2"><span class="jc-sr-only">Actions</span></th></tr></thead>
                        <tbody id="ptBody"><tr class="jc-table-skel"><td colspan="5"><span class="jc-skeleton jc-skeleton--line"></span></td></tr></tbody>
                    </table>
                </div>
                <p class="jc-help st-card-note">Personal training, sold apart from the membership with the trainer who coaches it. Club Admins sell them at the counter; members can buy online.</p>
            </div>
        </div>

        <div class="jc-card jc-table-card">
            <?= jcTableToolbar(['title' => 'Discounts', 'search' => false,
                                'actions' => '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" onclick="openDiscountModal()"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add discount</button>']) ?>
            <div class="jc-table-wrap">
                <table class="jc-table" id="discountsTable">
                    <thead><tr><th>Discount</th><th data-priority="low">For</th><th>Status</th><th class="jc-num">Off the price</th><th class="jc-col-actions jc-col-actions--3"><span class="jc-sr-only">Actions</span></th></tr></thead>
                    <tbody id="discountsBody"><tr class="jc-table-skel"><td colspan="5"><span class="jc-skeleton jc-skeleton--line"></span></td></tr></tbody>
                </table>
            </div>
            <p class="jc-help st-card-note">Staff pick these in every payment dialog — the name is the reason, and the % comes off the plan or PT package price (never the one-time fees).</p>
            <form class="jc-card-body jc-stack st-disc-limit" id="adjustmentsForm" onsubmit="return false;">
                <div class="jc-setting-list">
                    <div class="jc-setting">
                        <div class="jc-setting-text"><label class="jc-setting-title" for="max_ba_discount_pct">Largest discount a Club Admin can give that isn't on the list (%)</label><span class="jc-setting-desc">For "Other discount" — a voucher or special case, always with a reason. 0 = only the discounts above. You have no limit.</span></div>
                        <input type="number" class="jc-input jc-input--narrow" id="max_ba_discount_pct" name="max_ba_discount_pct" value="<?php echo jcE(rtrim(rtrim(number_format((float)$settings['max_ba_discount_pct'], 2, '.', ''), '0'), '.')); ?>" min="0" max="100" step="0.01" required>
                    </div>
                </div>
                <div class="jc-page-actions jc-form-actions">
                    <button type="button" class="jc-btn jc-btn--primary" onclick="saveSettings('adjustments')">Save limit</button>
                </div>
            </form>
        </div>
    </section>

    <!-- ══ Notifications ══ -->
    <section class="jc-card" id="notifications-tab" role="tabpanel" <?= $active_tab === 'notifications' ? '' : 'hidden' ?>>
        <div class="jc-card-header"><div class="jc-card-heading">
            <h3 class="jc-card-title">Notification settings</h3>
            <p class="jc-card-sub">How and when notifications are sent</p>
        </div></div>
        <form class="jc-card-body jc-stack" id="notificationForm" onsubmit="return false;">
            <div class="jc-setting-list">
                <div class="jc-setting">
                    <div class="jc-setting-text"><label class="jc-setting-title" for="enable_email">Email notifications</label><span class="jc-setting-desc">Send email notifications for system events</span></div>
                    <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="enable_email" name="enable_email" value="1" <?php echo $settings['enable_email_notifications'] ? 'checked' : ''; ?>></div>
                </div>
                <?php
                $email_used = 0;
                try { $email_used = commsEmailAllowance()['used']; } catch (Throwable $e) { /* queue table not migrated yet */ }
                ?>
                <div class="jc-setting">
                    <div class="jc-setting-text"><label class="jc-setting-title" for="announcement_email_daily_cap">Announcement emails per day</label>
                        <span class="jc-setting-desc">Sent in the last 24 hours: <?= number_format($email_used) ?>. Gmail allows about 500 a day in total, so keep some for sign-up and approval emails.</span></div>
                    <input type="number" class="jc-input" id="announcement_email_daily_cap" name="announcement_email_daily_cap" min="0" max="5000" step="1" inputmode="numeric"
                           value="<?= (int)$settings['announcement_email_daily_cap'] ?>" style="width:110px;flex-shrink:0;text-align:right;">
                </div>
                <div class="jc-setting">
                    <div class="jc-setting-text"><label class="jc-setting-title" for="enable_sms">SMS notifications</label><span class="jc-setting-desc">Send SMS notifications for critical updates</span></div>
                    <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="enable_sms" name="enable_sms" value="1" <?php echo $settings['enable_sms_notifications'] ? 'checked' : ''; ?>></div>
                </div>
                <?php $sms_ready = PHILSMS_API_TOKEN !== '' || SMS_FAKE_MODE !== ''; ?>
                <p class="jc-help" style="display:flex;align-items:center;gap:6px;padding:10px 0;border-bottom:1px solid var(--jc-border);">
                    <i class="fa-solid <?= $sms_ready ? 'fa-circle-check' : 'fa-circle-exclamation' ?>" style="color:var(<?= $sms_ready ? '--jc-success-text' : '--jc-warning-text' ?>)" aria-hidden="true"></i>
                    <?= $sms_ready ? 'PhilSMS is connected. Every text uses paid credits.' : 'PhilSMS isn\'t set up yet — add PHILSMS_API_TOKEN to .env before turning SMS on.' ?>
                </p>
                <div class="jc-setting">
                    <div class="jc-setting-text"><label class="jc-setting-title" for="enable_inapp">In-app notifications</label><span class="jc-setting-desc">Show in-app notification alerts</span></div>
                    <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="enable_inapp" name="enable_inapp" value="1" <?php echo $settings['enable_inapp_notifications'] ? 'checked' : ''; ?>></div>
                </div>
            </div>
            <div class="jc-page-actions jc-form-actions">
                <button type="button" class="jc-btn jc-btn--primary" onclick="saveSettings('notifications')">Save changes</button>
            </div>
        </form>
    </section>

    <!-- ══ Security ══ -->
    <section class="jc-stack" id="security-tab" role="tabpanel" <?= $active_tab === 'security' ? '' : 'hidden' ?>>
        <div class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading">
                <h3 class="jc-card-title">Security settings</h3>
                <p class="jc-card-sub">Security policies and authentication</p>
            </div></div>
            <form class="jc-card-body jc-stack" id="securityForm" onsubmit="return false;">
                <div class="jc-setting-list">
                    <div class="jc-setting">
                        <div class="jc-setting-text"><label class="jc-setting-title" for="max_login_attempts">Max login attempts</label><span class="jc-setting-desc">Failed attempts allowed before lockout — applies both per account and per source IP address</span></div>
                        <input type="number" class="jc-input jc-input--narrow" id="max_login_attempts" name="max_login_attempts" value="<?php echo (int)$settings['max_login_attempts']; ?>" min="3" max="10" required>
                    </div>
                    <div class="jc-setting">
                        <div class="jc-setting-text"><label class="jc-setting-title" for="member_signin_code">Sign-in code for members</label><span class="jc-setting-desc">A 6-digit code emailed after the password or Google sign-in, entered to finish signing in</span></div>
                        <select class="jc-input" id="member_signin_code" name="member_signin_code" style="width:auto;flex-shrink:0;">
                            <?php foreach (['every' => 'Every sign-in (recommended)', 'new_device' => 'New devices only', 'off' => 'Off'] as $mode => $label): ?>
                            <option value="<?= $mode ?>" <?= (string)$settings['member_signin_code'] === $mode ? 'selected' : '' ?>><?= jcE($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="jc-setting">
                        <div class="jc-setting-text"><label class="jc-setting-title" for="require_2fa">Sign-in code for staff</label><span class="jc-setting-desc">Project managers, Club Admins and trainers enter an emailed code on a new device</span></div>
                        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="require_2fa" name="require_2fa" value="1" <?php echo $settings['require_2fa'] ? 'checked' : ''; ?>></div>
                    </div>
                    <div class="jc-setting">
                        <div class="jc-setting-text"><label class="jc-setting-title" for="trusted_device_days">Trusted devices</label><span class="jc-setting-desc">How long "Trust this device" skips the code on that browser (staff, and members on "New devices only"). A password change asks again everywhere.</span></div>
                        <select class="jc-input" id="trusted_device_days" name="trusted_device_days" style="width:auto;flex-shrink:0;">
                            <?php foreach (['0' => 'Ask every time', '7' => '7 days', '30' => '30 days', '90' => '90 days'] as $days => $label): ?>
                            <option value="<?= $days ?>" <?= (string)(int)$settings['trusted_device_days'] === (string)$days ? 'selected' : '' ?>><?= jcE($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="jc-alert jc-alert--warning">
                        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                        <div>
                            <strong>Sign-in codes need working email</strong><br>
                            They're sent through the Gmail SMTP in <code>.env</code>. If those credentials stop working, nobody who needs a code can sign in — check that email goes out after changing them.
                        </div>
                    </div>
                </div>
                <div class="jc-page-actions jc-form-actions">
                    <button type="button" class="jc-btn jc-btn--primary" onclick="saveSettings('security')">Save changes</button>
                </div>
            </form>
        </div>

        <?php
        // Bot protection — the v3 key comes from .env (includes/config.php), this
        // card only switches it on/off and sets the lowest score accepted.
        $cap = jcCaptchaStatus();
        if (!$cap['configured'])      { $capBadge = ['Not set up', 'neutral']; }
        elseif (!$cap['switched_on']) { $capBadge = ['Off', 'neutral']; }
        else                          { $capBadge = ['On', 'success']; }
        ?>
        <div class="jc-card">
            <div class="jc-card-header">
                <div class="jc-card-heading">
                    <h3 class="jc-card-title">Bot protection</h3>
                    <p class="jc-card-sub">Google reCAPTCHA v3 on the public forms — invisible, no checkbox</p>
                </div>
                <span class="jc-badge jc-badge--<?= $capBadge[1] ?>" id="captchaStatusBadge" data-configured="<?= $cap['configured'] ? 1 : 0 ?>"><?= jcE($capBadge[0]) ?></span>
            </div>
            <form class="jc-card-body jc-stack" id="captchaForm" onsubmit="return false;">
                <div class="jc-setting-list">
                    <?php if (!$cap['configured']): ?>
                    <div class="jc-alert jc-alert--info">
                        <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                        <div>
                            <strong>Needs a Google reCAPTCHA v3 key</strong><br>
                            Create a <em>Score based (v3)</em> key at <a href="https://www.google.com/recaptcha/admin/create" target="_blank" rel="noopener">google.com/recaptcha/admin/create</a> with your website domain. Put it in <code>.env</code> as <code>RECAPTCHA_V3_SITE_KEY</code> and <code>RECAPTCHA_V3_SECRET_KEY</code>, then reload this page. Full checklist: <code>docs/recaptcha_setup.md</code>.
                        </div>
                    </div>
                    <?php endif; ?>
                    <div class="jc-setting">
                        <div class="jc-setting-text"><label class="jc-setting-title" for="recaptcha_enabled">Protect public forms</label>
                            <span class="jc-setting-desc"><?= jcE(implode(', ', JC_CAPTCHA_ACTIONS)) ?></span></div>
                        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="recaptcha_enabled" name="recaptcha_enabled" value="1" <?= $cap['switched_on'] ? 'checked' : '' ?> <?= $cap['configured'] ? '' : 'disabled' ?>></div>
                    </div>
                    <?php if ($cap['sensitivity'] === 'always'): ?>
                    <div class="jc-alert jc-alert--warning">
                        <i class="fa-solid fa-flask" aria-hidden="true"></i>
                        <div>
                            <strong>Puzzle test is on</strong><br>
                            Every sign-in and form now goes through Google's picture-puzzle step. Google still lets people it trusts through without pictures. Set Sensitivity back to Balanced when you're done testing.
                        </div>
                    </div>
                    <?php endif; ?>
                    <div class="jc-setting">
                        <div class="jc-setting-text"><label class="jc-setting-title" for="recaptcha_sensitivity">Sensitivity</label>
                            <span class="jc-setting-desc"><?= !$cap['configured'] ? 'Needs the v3 key.'
                                : 'The lowest score Google\'s invisible check accepts (Relaxed 0.3 · Balanced 0.5 · Strict 0.7). '
                                . ($cap['puzzle'] ? 'Below it, Google\'s picture puzzle pops up first.' : 'Below it, the form is refused with "Security verification failed. Please try again."')
                                . ' Stricter stops more bots but bothers more real people.' ?></span></div>
                        <select class="jc-input" id="recaptcha_sensitivity" name="recaptcha_sensitivity" style="width:auto;flex-shrink:0;" <?= $cap['configured'] ? '' : 'disabled' ?>>
                            <?php foreach (['relaxed' => 'Relaxed', 'balanced' => 'Balanced (recommended)', 'strict' => 'Strict'] + ($cap['puzzle'] ? ['always' => 'Test: puzzle for everyone'] : []) as $k => $label): ?>
                            <option value="<?= $k ?>" <?= $cap['sensitivity'] === $k ? 'selected' : '' ?>><?= jcE($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="jc-setting">
                        <div class="jc-setting-text"><span class="jc-setting-title">Invisible check <span class="jc-text-muted" style="font-weight:400">· reCAPTCHA v3</span></span>
                            <span class="jc-setting-desc">Scores every protected submit in the background. Nobody ticks a box; anything Google can't be asked about is refused.</span></div>
                        <?= $cap['configured'] ? '<span class="jc-badge jc-badge--success">Connected</span>' : '<span class="jc-badge jc-badge--neutral">Not set up</span>' ?>
                    </div>
                    <div class="jc-setting">
                        <div class="jc-setting-text"><span class="jc-setting-title">Picture puzzle <span class="jc-text-muted" style="font-weight:400">· reCAPTCHA v2 invisible</span></span>
                            <span class="jc-setting-desc"><?= $cap['puzzle']
                                ? 'Only for visitors the invisible check thinks may be bots: Google pops up its picture puzzle, or lets them through if it trusts them. Real members never see it.'
                                : 'Not set up, so visitors the invisible check thinks may be bots are simply refused. To show them Google\'s picture puzzle instead, create a <em>Challenge (v2) › Invisible reCAPTCHA badge</em> key and put it in <code>.env</code> as <code>RECAPTCHA_V2_INVISIBLE_SITE_KEY</code> and <code>RECAPTCHA_V2_INVISIBLE_SECRET_KEY</code>.' ?></span></div>
                        <?= $cap['puzzle'] ? '<span class="jc-badge jc-badge--success">Connected</span>' : '<span class="jc-badge jc-badge--neutral">Not set up</span>' ?>
                    </div>
                </div>
                <?php if ($cap['configured']): ?>
                <div class="jc-page-actions jc-form-actions">
                    <button type="button" class="jc-btn jc-btn--primary" onclick="saveSettings('captcha')">Save changes</button>
                </div>
                <?php endif; ?>
            </form>
        </div>

        <div class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading">
                <h3 class="jc-card-title">Change password</h3>
                <p class="jc-card-sub">Update your account password</p>
            </div></div>
            <form class="jc-card-body jc-stack" id="passwordForm" onsubmit="return false;">
                <div class="jc-form-grid jc-form-grid--1 jc-form-narrow">
                    <div class="jc-form-group">
                        <label class="jc-label" for="current_password">Current password</label>
                        <input type="password" class="jc-input" name="current_password" id="current_password" autocomplete="current-password" required>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="new_password">New password</label>
                        <input type="password" class="jc-input" name="new_password" id="new_password" autocomplete="new-password" required>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="confirm_password">Confirm new password</label>
                        <input type="password" class="jc-input" name="confirm_password" id="confirm_password" autocomplete="new-password" required>
                        <p class="jc-field-error" id="passwordMatchError" hidden></p>
                    </div>
                    <div class="jc-form-group"><?= jcPasswordRulesBox('new_password', 'confirm_password') ?></div>
                </div>
                <div class="jc-page-actions jc-form-actions">
                    <button type="button" class="jc-btn jc-btn--primary" id="changePasswordBtn" onclick="saveSettings('password')">Change password</button>
                </div>
            </form>
        </div>
    </section>

    <!-- ══ Backup & restore ══ -->
    <section class="jc-stack" id="backup-tab" role="tabpanel" <?= $active_tab === 'backup' ? '' : 'hidden' ?>>
        <div class="jc-card jc-table-card">
            <?= jcTableToolbar(['title' => 'Database backups', 'count' => min(10, count($backups)), 'noun' => 'backup', 'placeholder' => 'Search backups…',
                                'actions' => '<button type="button" class="jc-btn jc-btn--primary" id="createBackupBtn" onclick="createBackup()">Create backup</button>']) ?>
            <div class="jc-table-wrap">
                <?php /* Same column rules as the plans table above: Size (right-aligned) last, beside the actions */ ?>
                <table class="jc-table jc-table--fixed" data-jc-table id="backupsTable" data-empty-title="No backups yet" data-empty-text="Create your first backup — weekly backups are recommended." data-empty-icon="fa-download" style="--jc-table-min: 780px">
                    <thead><tr><th style="width:100%">Backup file</th><th style="width:55%">Date</th><th class="jc-num" style="width:30%">Size</th><th class="jc-col-actions jc-col-actions--3"><span class="jc-sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($backups, 0, 10) as $backup):
                        $filename = basename($backup);
                        $size = filesize($backup);
                        $mtime = filemtime($backup); ?>
                        <tr data-backup="<?php echo htmlspecialchars($filename); ?>">
                            <td><span class="jc-truncate" title="<?= jcE($filename) ?>"><?= jcE($filename) ?></span></td>
                            <td class="jc-nowrap" data-sort="<?= (int)$mtime ?>"><?= jcE(jcDateTime($mtime)) ?></td>
                            <td class="jc-num jc-nowrap" data-sort="<?= (int)$size ?>"><?php echo round($size / 1024, 2); ?> KB</td>
                            <td class="jc-col-actions"><div class="jc-row-actions">
                                <a class="jc-btn jc-btn--icon" href="settings.php?action=download_backup&amp;file=<?php echo urlencode($filename); ?>" aria-label="Download backup" data-jc-tip="Download"><i class="fa-solid fa-download" aria-hidden="true"></i></a>
                                <?= jcIconBtn('fa-upload', 'Restore instructions', 'onclick="restoreBackup(' . jcE(json_encode($filename)) . ')"') ?>
                                <?= jcIconBtn('fa-trash-can', 'Delete backup', 'onclick="deleteBackup(' . jcE(json_encode($filename)) . ')"') ?>
                            </div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="jc-alert jc-alert--info">
            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
            <div>
                <strong>How to restore a backup</strong>
                <ol class="jc-list">
                    <li>Click <strong>Download</strong> to save the .sql file to your computer</li>
                    <li>Open <strong>phpMyAdmin</strong> or <strong>MySQL Workbench</strong></li>
                    <li>Select your database (<code><?= jcE(DB_NAME) ?></code>)</li>
                    <li>Click the <strong>Import</strong> tab</li>
                    <li>Choose the downloaded .sql file and click <strong>Go</strong></li>
                    <li>Wait for the import to complete (may take a few minutes for large databases)</li>
                </ol>
                <strong>Warning:</strong> restoring overwrites all current data with the backup version. This cannot be undone.
            </div>
        </div>

        <div class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">System information</h3></div></div>
            <div class="jc-card-body">
                <dl class="jc-detail-grid">
                    <div class="jc-detail-field"><dt class="jc-detail-label">PHP version</dt><dd class="jc-detail-value"><?php echo phpversion(); ?></dd></div>
                    <div class="jc-detail-field"><dt class="jc-detail-label">Database</dt><dd class="jc-detail-value">MySQL <?php echo jcE($db->getConnection()->getAttribute(PDO::ATTR_SERVER_VERSION)); ?></dd></div>
                    <div class="jc-detail-field"><dt class="jc-detail-label">Server software</dt><dd class="jc-detail-value"><?php echo jcE($_SERVER['SERVER_SOFTWARE'] ?? 'N/A'); ?></dd></div>
                    <div class="jc-detail-field"><dt class="jc-detail-label">Last backup</dt><dd class="jc-detail-value"><?php echo isset($backups[0]) ? jcE(jcDateTime(filemtime($backups[0]))) : 'Never'; ?></dd></div>
                </dl>
            </div>
        </div>
    </section>
</div>

<!-- Payment plan (master template; moved to <body> by jcAdoptModals) -->
<div class="modal fade" id="paymentPlanModal" tabindex="-1" aria-hidden="true" aria-labelledby="modalTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="modalTitle">Add payment plan</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <form id="paymentPlanForm">
        <input type="hidden" id="planId">
        <div class="jc-modal-body">
          <div class="jc-form-grid">
            <div class="jc-form-group jc-full-width">
              <label class="jc-label" for="planName">Plan name <span class="jc-required">*</span></label>
              <input type="text" id="planName" class="jc-input" required placeholder="e.g. Monthly · 6-month contract, Holiday Special">
            </div>
            <div class="jc-form-group jc-full-width">
              <span class="jc-label" id="planBillingLbl">How it's paid <span class="jc-required">*</span></span>
              <div class="jc-pills" role="group" aria-labelledby="planBillingLbl">
                <button type="button" class="jc-pill" data-plan-billing="monthly" aria-pressed="true"><i class="fa-solid fa-calendar-days" aria-hidden="true"></i>&nbsp;Every month (contract)</button>
                <button type="button" class="jc-pill" data-plan-billing="full" aria-pressed="false"><i class="fa-solid fa-wallet" aria-hidden="true"></i>&nbsp;Paid in full</button>
              </div>
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="planAmount"><span id="planAmountLbl">Price per month</span> (₱) <span class="jc-required">*</span></label>
              <input type="number" id="planAmount" class="jc-input" required step="0.01" min="0" placeholder="0.00">
            </div>
            <div class="jc-form-group" data-plan-for="monthly">
              <label class="jc-label" for="planCommit">Contract length (months) <span class="jc-required">*</span></label>
              <input type="number" id="planCommit" class="jc-input" value="6" min="1" max="36">
              <p class="jc-help">While it runs, the member pays this plan every month at the same rate. 1 = no contract.</p>
            </div>
            <div class="jc-form-group" data-plan-for="full" hidden>
              <label class="jc-label" for="planDuration">Months it covers <span class="jc-required">*</span></label>
              <input type="number" id="planDuration" class="jc-input" value="3" min="1" max="36">
            </div>
            <div class="jc-form-group" data-plan-for="full" hidden>
              <label class="jc-label" for="planBonus">Free months included</label>
              <input type="number" id="planBonus" class="jc-input" value="0" min="0" max="12">
              <p class="jc-help">"6+1" = covers 7 months, 1 of them free.</p>
            </div>
            <p class="jc-help jc-full-width" id="planSummary"></p>
            <p class="jc-help jc-full-width" id="planPremiumNote" hidden><i class="fa-solid fa-dumbbell" aria-hidden="true"></i> An older plan that includes a personal trainer. Trainer access is now sold as PT packages.</p>
          </div>
          <hr class="jc-divider">
          <div class="jc-stack">
            <label class="jc-check"><input type="checkbox" class="form-check-input" id="isPromo"><span><strong>Special offer</strong> — for new sign-ups only<br><span class="jc-help">Shown on the homepage and the sign-up form; members renewing never see it.</span></span></label>
            <div class="jc-form-group" id="promoDateContainer" hidden>
              <label class="jc-label" for="promoEndDate">Offer ends <span class="jc-text-muted">(optional)</span></label>
              <input type="date" id="promoEndDate" class="jc-input">
              <p class="jc-help">It disappears from the homepage and sign-up form after this date. Leave empty to run it until you turn it off.</p>
            </div>
            <label class="jc-check"><input type="checkbox" class="form-check-input" id="isActive" checked><span>Active (visible to Club Admins)</span></label>
          </div>
        </div>
        <div class="jc-modal-footer">
          <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="jc-btn jc-btn--primary" id="planSaveBtn">Save plan</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Special offer: start / change the end date (master template; moved to <body> by jcAdoptModals) -->
<div class="modal fade" id="offerModal" tabindex="-1" aria-hidden="true" aria-labelledby="offerModalTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="offerModalTitle">Sell as a special offer</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <form id="offerForm">
        <input type="hidden" id="offerPlanId">
        <div class="jc-modal-body jc-stack">
          <div class="st-offer-plan">
            <span class="st-offer-plan-ico"><i class="fa-solid fa-tags" aria-hidden="true"></i></span>
            <div><strong id="offerPlanName"></strong><span id="offerPlanMeta"></span></div>
          </div>
          <ul class="st-offer-rules">
            <li><i class="fa-solid fa-house" aria-hidden="true"></i>Shown on the homepage, the sign-up form and Club Admin › Add Member</li>
            <li><i class="fa-solid fa-user-lock" aria-hidden="true"></i>New sign-ups only — members renewing never see it</li>
            <li><i class="fa-solid fa-chart-column" aria-hidden="true"></i>Its sales show in Reports › Revenue › Special offers</li>
          </ul>
          <div class="jc-form-group">
            <label class="jc-label" for="offerEnd">Offer ends</label>
            <div class="jc-pills st-offer-quick" role="group" aria-label="Quick end dates">
              <button type="button" class="jc-pill" data-offer-end="14">In 2 weeks</button>
              <button type="button" class="jc-pill" data-offer-end="30">In 30 days</button>
              <button type="button" class="jc-pill" data-offer-end="eom">End of this month</button>
              <button type="button" class="jc-pill" data-offer-end="none">No end date</button>
              <button type="button" class="jc-pill" data-offer-end="stop" id="offerStopPill" hidden>End it now</button>
            </div>
            <input type="date" id="offerEnd" class="jc-input">
            <p class="jc-help" id="offerEndHelp"></p>
          </div>
        </div>
        <div class="jc-modal-footer">
          <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="jc-btn jc-btn--primary" id="offerSaveBtn">Start offer</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- One-time fee (master template; moved to <body> by jcAdoptModals) -->
<div class="modal fade" id="feeModal" tabindex="-1" aria-hidden="true" aria-labelledby="feeModalTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="feeModalTitle">Add one-time fee</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <form id="feeForm">
        <input type="hidden" id="feeId" value="0">
        <div class="jc-modal-body jc-form-grid">
          <div class="jc-form-group"><label class="jc-label" for="feeName">Fee <span class="jc-required">*</span></label><input type="text" id="feeName" class="jc-input" maxlength="100" placeholder="e.g. Joining fee" required></div>
          <div class="jc-form-group"><label class="jc-label" for="feeAmount">Amount (₱) <span class="jc-required">*</span></label><input type="number" id="feeAmount" class="jc-input" min="1" step="0.01" required></div>
          <p class="jc-help jc-full-width">New members pay it once with their first payment. A change applies to sign-ups from now on.</p>
        </div>
        <div class="jc-modal-footer">
          <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="jc-btn jc-btn--primary" id="feeSaveBtn">Save fee</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- PT package (master template; moved to <body> by jcAdoptModals) -->
<div class="modal fade" id="ptModal" tabindex="-1" aria-hidden="true" aria-labelledby="ptModalTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="ptModalTitle">Add PT package</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <form id="ptForm">
        <input type="hidden" id="ptId" value="0">
        <div class="jc-modal-body jc-form-grid">
          <div class="jc-form-group"><label class="jc-label" for="ptSessions">Sessions <span class="jc-required">*</span></label><input type="number" id="ptSessions" class="jc-input" min="1" max="500" step="1" required></div>
          <div class="jc-form-group"><label class="jc-label" for="ptPrice">Price (₱) <span class="jc-required">*</span></label><input type="number" id="ptPrice" class="jc-input" min="1" step="0.01" required></div>
          <div class="jc-form-group"><label class="jc-label" for="ptName">Name</label><input type="text" id="ptName" class="jc-input" maxlength="100" placeholder="e.g. 12 sessions"><p class="jc-help">Left empty: "N sessions".</p></div>
          <div class="jc-form-group"><label class="jc-label" for="ptValid">Use within (days)</label><input type="number" id="ptValid" class="jc-input" min="1" max="1095" step="1" placeholder="No expiry"><p class="jc-help">Counted from the day it's paid.</p></div>
          <p class="jc-help jc-full-width" id="ptSummary"></p>
        </div>
        <div class="jc-modal-footer">
          <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="jc-btn jc-btn--primary" id="ptSaveBtn">Save package</button>
        </div>
      </form>
    </div>
  </div>
</div>
<!-- Discount (master template; moved to <body> by jcAdoptModals) -->
<div class="modal fade" id="discountModal" tabindex="-1" aria-hidden="true" aria-labelledby="discountModalTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="discountModalTitle">Add discount</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <form id="discountForm">
        <input type="hidden" id="discountId" value="0">
        <div class="jc-modal-body jc-form-grid">
          <div class="jc-form-group"><label class="jc-label" for="discountName">Name <span class="jc-required">*</span></label><input type="text" id="discountName" class="jc-input" maxlength="80" placeholder="e.g. Senior citizen" required><p class="jc-help">Also the reason saved with the payment.</p></div>
          <div class="jc-form-group"><label class="jc-label" for="discountPct">Discount (%) <span class="jc-required">*</span></label><input type="number" id="discountPct" class="jc-input" min="0.01" max="100" step="0.01" placeholder="e.g. 20" required></div>
          <div class="jc-form-group jc-full-width"><span class="jc-label" id="discountForLbl">For</span>
            <div class="jc-pills" role="group" aria-labelledby="discountForLbl" id="discountFor">
              <?php foreach (JC_DISCOUNT_FOR as $k => $l): ?><button type="button" class="jc-pill" data-disc-for="<?= jcE($k) ?>" aria-pressed="<?= $k === 'all' ? 'true' : 'false' ?>"><?= jcE($l) ?></button><?php endforeach; ?>
            </div></div>
          <p class="jc-help jc-full-width" id="discountSummary"></p>
        </div>
        <div class="jc-modal-footer">
          <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="jc-btn jc-btn--primary" id="discountSaveBtn">Save discount</button>
        </div>
      </form>
    </div>
  </div>
</div>
<style>
.st-price-grid { align-items: start; }
.st-card-note { padding: 0 var(--jc-space-4) var(--jc-space-4); margin: var(--jc-space-2) 0 0; }
.st-disc-limit { border-top: 1px solid var(--jc-border); }
</style>

<script>
// One IIFE: the SPA re-runs this script on every visit (top-level let/const would throw on the second run).
(function () {
    function toast(message, type) { jcToast(message, type || 'success'); }

    /* ── Tabs ── */
    function showTab(tab) {
        document.querySelectorAll('.jc-tabbar-item[data-tab]').forEach(function (b) {
            var on = b.dataset.tab === tab;
            b.classList.toggle('is-active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
            var panel = document.getElementById(b.dataset.tab + '-tab');
            if (panel) panel.hidden = !on;
        });
        if (tab === 'payments') { loadPlans(); loadPriceList(); loadDiscounts(); }
    }
    document.querySelectorAll('.jc-tabbar-item[data-tab]').forEach(function (b) {
        b.addEventListener('click', function () { showTab(this.dataset.tab); });
    });

    /* ── Payment plans (api/payments.php, unchanged) ── */
    var plansData = [];
    function planMeta(plan) { return plan.metadata ? (typeof plan.metadata === 'string' ? JSON.parse(plan.metadata) : plan.metadata) : {}; }
    // = jcPlanMetaNormalize() (includes/plan_pricing.php): how a plan is paid and what it covers
    function planShape(plan) {
        var m = planMeta(plan), billing = m.billing === 'monthly' ? 'monthly' : 'full';
        var months = billing === 'monthly' ? 1 : Math.max(1, parseInt(m.duration_months || 1, 10));
        return {
            billing: billing, months: months,
            commit: billing === 'monthly' ? Math.max(1, parseInt(m.commitment_months || 1, 10)) : months,
            bonus: billing === 'full' ? Math.max(0, Math.min(months - 1, parseInt(m.bonus_months || 0, 10))) : 0,
            premium: parseInt(m.trainer_sessions || 0, 10) > 0 || m.plan_type === 'premium'
        };
    }
    function plural(n, w) { return n + ' ' + w + (n === 1 ? '' : 's'); }
    function planBilling(s) { return s.billing === 'monthly' ? (s.commit > 1 ? s.commit + '-month contract' : 'Monthly, no contract') : 'Paid in full'; }
    function planCovers(s) { return s.billing === 'monthly' ? '1 month per payment' : plural(s.months, 'month') + (s.bonus ? ' (' + s.bonus + ' free)' : ''); }

    function loadPlans() {
        var tb = document.getElementById('paymentPlansBody');
        if (!tb) return;
        fetch(<?= json_encode(BASE_PATH . '/api/payments.php') ?>)
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (data.success) { plansData = data.data; renderPlans(plansData); }
                else { tb.innerHTML = ''; jcTableRefresh('paymentPlansTable'); toast('Failed to load plans.', 'error'); }
            })
            .catch(function () { tb.innerHTML = ''; jcTableRefresh('paymentPlansTable'); toast('Connection error while loading plans.', 'error'); });
    }

    /* ── Special offers (is_promo): new sign-ups only; the column's switch + the offer dialog ── */
    function pad2(n) { return (n < 10 ? '0' : '') + n; }
    function ymd(d) { return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()); }
    function today() { return ymd(new Date()); }
    function prettyDate(s) { var d = new Date(s + 'T00:00:00'); return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: d.getFullYear() === new Date().getFullYear() ? undefined : 'numeric' }); }
    // running · ended · paused (inactive) · null (not an offer)
    function offerState(plan) {
        if (plan.is_promo != 1) return null;
        if (!(plan.is_active == 1 || plan.is_active === true)) return 'paused';
        return plan.promo_end_date && plan.promo_end_date < today() ? 'ended' : 'running';
    }
    function offerCell(plan) {
        var id = parseInt(plan.id, 10), st = offerState(plan), n = parseInt(plan.sold || 0, 10);
        var sw = '<div class="form-check form-switch st-offer-switch"><input class="form-check-input" type="checkbox" role="switch" ' + (st ? 'checked ' : '') +
                 'aria-label="Special offer: ' + jcEsc(plan.name) + '" onchange="toggleOffer(' + id + ', this)"></div>';
        if (!st) return '<td data-sort="0"><div class="st-offer">' + sw + '<span class="jc-text-muted">Off</span></div></td>';
        var when = st === 'ended' ? 'Ended ' + prettyDate(plan.promo_end_date)
                 : plan.promo_end_date ? 'Ends ' + prettyDate(plan.promo_end_date) : 'No end date';
        return '<td data-sort="' + (st === 'running' ? 2 : 1) + '"><div class="st-offer">' + sw +
            '<div class="st-offer-text"><button type="button" class="st-offer-when is-' + st + '" onclick="editOffer(' + id + ')" data-jc-tip="Change the end date">' +
                (st === 'running' ? '<i class="fa-solid fa-circle" aria-hidden="true"></i>' : '') + jcEsc(st === 'paused' ? 'Paused (inactive)' : when) + '</button>' +
            '<span class="jc-cell-sub">' + n.toLocaleString() + ' sold</span></div></div></td>';
    }

    function renderPlans(plans) {
        var html = (plans || []).map(function (plan) {
            var s = planShape(plan);
            var active = plan.is_active == 1 || plan.is_active === true;
            return '<tr data-status="' + (active ? 'active' : 'inactive') + '">' +
                '<td><div class="jc-cell-name">' + jcEsc(plan.name) + '</div>' +
                    (plan.description ? '<div class="jc-cell-sub">' + jcEsc(plan.description) + '</div>' : '') + '</td>' +
                '<td data-sort="' + (s.billing === 'monthly' ? s.commit : 100 + s.months) + '"><span class="jc-badge jc-badge--' + (s.billing === 'monthly' ? 'info' : 'neutral') + ' jc-badge--nodot">' + jcEsc(planBilling(s)) + '</span>'
                    + (s.premium ? '<div class="jc-cell-sub"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i> includes a trainer</div>' : '') + '</td>' +
                '<td data-priority="low" data-sort="' + s.months + '">' + jcEsc(planCovers(s)) + '</td>' +
                offerCell(plan) +
                '<td>' + jcStatusBadge(active ? 'Active' : 'Inactive') + '</td>' +
                '<td class="jc-num" data-sort="' + parseFloat(plan.amount) + '">' + jcFormat.money(plan.amount) + (s.billing === 'monthly' ? '<div class="jc-cell-sub">a month</div>' : '') + '</td>' +
                '<td class="jc-col-actions"><div class="jc-row-actions">' +
                    '<button type="button" class="jc-btn jc-btn--icon" onclick="editPlan(' + parseInt(plan.id, 10) + ')" aria-label="Edit plan" data-jc-tip="Edit"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i></button>' +
                    '<button type="button" class="jc-btn jc-btn--icon" onclick="toggleStatus(' + parseInt(plan.id, 10) + ')" aria-label="' + (active ? 'Deactivate' : 'Activate') + '" data-jc-tip="' + (active ? 'Deactivate' : 'Activate') + '"><i class="fa-solid fa-' + (active ? 'ban' : 'check') + '" aria-hidden="true"></i></button>' +
                    '<button type="button" class="jc-btn jc-btn--icon" onclick="deletePlan(' + parseInt(plan.id, 10) + ')" aria-label="Delete plan" data-jc-tip="Delete"><i class="fa-solid fa-trash-can" aria-hidden="true"></i></button>' +
                '</div></td></tr>';
        }).join('');
        document.getElementById('paymentPlansBody').innerHTML = html;
        jcTableRefresh('paymentPlansTable');
    }

    function planModal() { return bootstrap.Modal.getOrCreateInstance(document.getElementById('paymentPlanModal')); }

    // "How it's paid": every month while a contract runs, or paid in full for N months (+ free months)
    var planBilling_ = 'monthly';
    function setPlanBilling(b) {
        planBilling_ = b === 'full' ? 'full' : 'monthly';
        document.querySelectorAll('#paymentPlanModal [data-plan-billing]').forEach(function (x) { x.setAttribute('aria-pressed', x.dataset.planBilling === planBilling_ ? 'true' : 'false'); });
        document.querySelectorAll('#paymentPlanModal [data-plan-for]').forEach(function (x) { x.hidden = x.dataset.planFor !== planBilling_; });
        document.getElementById('planAmountLbl').textContent = planBilling_ === 'monthly' ? 'Price per month' : 'Price';
        syncPlanSummary();
    }
    function syncPlanSummary() {
        var amt = parseFloat(document.getElementById('planAmount').value) || 0, out = document.getElementById('planSummary');
        if (planBilling_ === 'monthly') {
            var c = Math.max(1, parseInt(document.getElementById('planCommit').value, 10) || 1);
            out.textContent = amt ? jcFormat.money(amt) + ' every month' + (c > 1 ? ' for ' + c + ' months — ' + jcFormat.money(amt * c) + ' over the contract.' : ', no contract.') : '';
        } else {
            var m = Math.max(1, parseInt(document.getElementById('planDuration').value, 10) || 1), b = Math.max(0, parseInt(document.getElementById('planBonus').value, 10) || 0);
            out.textContent = amt ? jcFormat.money(amt) + ' once for ' + plural(m, 'month') + (b ? ' (' + (m - b) + ' + ' + b + ' free)' : '') + (m > 1 ? ' — ' + jcFormat.money(amt / m) + ' a month.' : '.') : '';
        }
    }
    document.querySelectorAll('#paymentPlanModal [data-plan-billing]').forEach(function (b) { b.addEventListener('click', function () { setPlanBilling(this.dataset.planBilling); }); });
    ['planAmount', 'planCommit', 'planDuration', 'planBonus'].forEach(function (id) { document.getElementById(id).addEventListener('input', syncPlanSummary); });

    window.openPaymentPlanModal = function (plan) {
        var f = document.getElementById('paymentPlanForm');
        if (plan) {
            var s = planShape(plan);
            document.getElementById('modalTitle').textContent = 'Edit payment plan';
            document.getElementById('planId').value = plan.id;
            document.getElementById('planName').value = plan.name;
            document.getElementById('planAmount').value = plan.amount;
            document.getElementById('isActive').checked = plan.is_active == 1;
            document.getElementById('planCommit').value = s.billing === 'monthly' ? s.commit : 6;
            document.getElementById('planDuration').value = s.months;
            document.getElementById('planBonus').value = s.bonus;
            document.getElementById('planPremiumNote').hidden = !s.premium;
            document.getElementById('isPromo').checked = plan.is_promo == 1;
            document.getElementById('promoEndDate').value = plan.promo_end_date || '';
            setPlanBilling(s.billing);
        } else {
            document.getElementById('modalTitle').textContent = 'Add payment plan';
            f.reset();
            document.getElementById('planId').value = '';
            document.getElementById('planCommit').value = 6;
            document.getElementById('planDuration').value = 3;
            document.getElementById('planBonus').value = 0;
            document.getElementById('planPremiumNote').hidden = true;
            document.getElementById('isPromo').checked = false;
            document.getElementById('promoEndDate').value = '';
            document.getElementById('isActive').checked = true;
            setPlanBilling('monthly');
        }
        document.getElementById('promoDateContainer').hidden = !document.getElementById('isPromo').checked;
        planModal().show();
    };
    window.closePaymentPlanModal = function () { planModal().hide(); };

    window.editPlan = function (id) {
        var plan = plansData.find(function (p) { return parseInt(p.id, 10) === parseInt(id, 10); });
        if (plan) openPaymentPlanModal(plan);
    };

    window.toggleStatus = function (id) {
        fetch(<?= json_encode(BASE_PATH . '/api/payments.php/') ?> + id + '/toggle', { method: 'PATCH' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (data.success) { toast('Status updated.'); loadPlans(); }
                else toast(data.message || 'Failed to update the status.', 'error');
            });
    };

    window.deletePlan = function (id) {
        var plan = plansData.find(function (p) { return parseInt(p.id, 10) === parseInt(id, 10); });
        if (!plan) return;
        jcConfirm({ title: 'Delete plan?', text: 'Delete "' + plan.name + '"? This action cannot be undone.', confirmText: 'Delete', variant: 'danger' })
            .then(function (ok) {
                if (!ok) return;
                fetch(<?= json_encode(BASE_PATH . '/api/payments.php/') ?> + id, { method: 'DELETE' })
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (data.success) { toast('Plan deleted.'); loadPlans(); }
                        else toast(data.message || 'Failed to delete the plan.', 'error');
                    });
            });
    };

    document.getElementById('paymentPlanForm').addEventListener('submit', function (e) {
        e.preventDefault();
        var planId = document.getElementById('planId').value;
        var isEdit = planId !== '';
        var months = Math.max(1, parseInt(document.getElementById('planDuration').value, 10) || 1);
        var bonus = Math.max(0, parseInt(document.getElementById('planBonus').value, 10) || 0);
        if (planBilling_ === 'full' && bonus >= months) { toast('Free months must be fewer than the months it covers.', 'error'); return; }
        // billing / contract / free months; the server keeps any other stored keys (catalog_key, old Premium flag)
        var meta = planBilling_ === 'monthly'
            ? { billing: 'monthly', duration_months: 1, commitment_months: Math.max(1, parseInt(document.getElementById('planCommit').value, 10) || 1), bonus_months: 0 }
            : { billing: 'full', duration_months: months, commitment_months: months, bonus_months: bonus };
        var planData = {
            name: document.getElementById('planName').value,
            amount: parseFloat(document.getElementById('planAmount').value),
            payment_type: 'membership',
            is_active: document.getElementById('isActive').checked,
            is_promo: document.getElementById('isPromo').checked ? 1 : 0,
            promo_end_date: document.getElementById('isPromo').checked ? document.getElementById('promoEndDate').value : null,
            metadata: meta
        };
        if (!isEdit) planData.display_order = (plansData || []).length + 1;
        var btn = document.getElementById('planSaveBtn');
        jcBtnLoading(btn, true);
        fetch(isEdit ? <?= json_encode(BASE_PATH . '/api/payments.php/') ?> + planId : <?= json_encode(BASE_PATH . '/api/payments.php') ?>, {
            method: isEdit ? 'PUT' : 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(planData)
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            jcBtnLoading(btn, false);
            if (data.success) {
                document.getElementById('paymentPlanModal')._jcSubmitted = true;
                planModal().hide();
                toast(isEdit ? 'Plan updated.' : 'Plan created.');
                loadPlans();
            } else toast(data.message || 'Operation failed.', 'error');
        })
        .catch(function () { jcBtnLoading(btn, false); toast('Network error. Please try again.', 'error'); });
    });

    document.getElementById('isPromo').addEventListener('change', function () {
        document.getElementById('promoDateContainer').hidden = !this.checked;
    });

    /* ── One-time fees + PT packages (settings.php?action=…, CSRF) ── */
    var CSRF = <?= json_encode(csrf_token()) ?>, priceList = { fees: [], packages: [] };
    function postAction(action, data) {
        var fd = new FormData(); fd.append('csrf_token', CSRF);
        Object.keys(data).forEach(function (k) { fd.append(k, data[k] == null ? '' : data[k]); });
        return fetch('settings.php?action=' + action, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (r) { return r.json(); });
    }
    function rowBtns(kind, id, active) {
        return '<td class="jc-col-actions"><div class="jc-row-actions">'
            + '<button type="button" class="jc-btn jc-btn--icon" onclick="' + (kind === 'fee' ? 'openFeeModal' : 'openPtModal') + '(' + id + ')" aria-label="Edit" data-jc-tip="Edit"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i></button>'
            + '<button type="button" class="jc-btn jc-btn--icon" onclick="togglePrice(\'' + kind + '\', ' + id + ')" aria-label="' + (active ? 'Switch off' : 'Switch on') + '" data-jc-tip="' + (active ? 'Switch off' : 'Switch on') + '"><i class="fa-solid fa-' + (active ? 'ban' : 'check') + '" aria-hidden="true"></i></button>'
            + '</div></td>';
    }
    function renderFees() {
        var tb = document.getElementById('feesBody'); if (!tb) return;
        tb.innerHTML = priceList.fees.length ? priceList.fees.map(function (f) {
            var on = f.is_active == 1;
            return '<tr><td>' + jcEsc(f.fee_name) + '</td><td>' + jcStatusBadge(on ? 'Active' : 'Inactive', on ? 'Charged' : 'Off') + '</td>'
                 + '<td class="jc-num">' + jcFormat.money(f.amount) + '</td>' + rowBtns('fee', +f.fee_id, on) + '</tr>';
        }).join('') : '<tr><td colspan="4" class="jc-text-muted">No one-time fees — sign-up charges the plan only.</td></tr>';
    }
    function renderPt() {
        var tb = document.getElementById('ptBody'); if (!tb) return;
        var single = null;
        priceList.packages.forEach(function (p) { if (+p.sessions === 1 && p.is_active == 1) single = single === null ? +p.price : Math.min(single, +p.price); });
        tb.innerHTML = priceList.packages.length ? priceList.packages.map(function (p) {
            var on = p.is_active == 1, n = +p.sessions, save = single !== null && n > 1 ? single * n - p.price : 0;
            return '<tr><td><div class="jc-cell-name">' + jcEsc(p.package_name) + '</div><div class="jc-cell-sub">' + plural(n, 'session')
                 + (p.validity_days ? ' · use within ' + p.validity_days + ' days' : '') + ' · ' + (+p.sold).toLocaleString() + ' sold</div></td>'
                 + '<td data-priority="low">' + jcFormat.money(p.price / n) + (save > 0 ? '<div class="jc-cell-sub">saves ' + jcFormat.money(save) + '</div>' : '') + '</td>'
                 + '<td>' + jcStatusBadge(on ? 'Active' : 'Inactive', on ? 'On sale' : 'Off sale') + '</td>'
                 + '<td class="jc-num">' + jcFormat.money(p.price) + '</td>' + rowBtns('pt', +p.package_id, on) + '</tr>';
        }).join('') : '<tr><td colspan="5" class="jc-text-muted">No PT packages yet.</td></tr>';
    }
    function loadPriceList() {
        fetch('settings.php?action=price_list', { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (r) { return r.json(); }).then(function (d) {
            if (!d.success) { toast(d.message || 'Could not load the fees and PT packages.', 'error'); return; }
            priceList.fees = d.fees || []; priceList.packages = d.packages || []; renderFees(); renderPt();
        }).catch(function () { toast('Connection error while loading the fees and PT packages.', 'error'); });
    }
    function bsModal(id) { return bootstrap.Modal.getOrCreateInstance(document.getElementById(id)); }
    window.openFeeModal = function (id) {
        var f = priceList.fees.find(function (x) { return +x.fee_id === id; }) || null;
        document.getElementById('feeModalTitle').textContent = f ? 'Edit one-time fee' : 'Add one-time fee';
        document.getElementById('feeId').value = f ? f.fee_id : 0;
        document.getElementById('feeName').value = f ? f.fee_name : '';
        document.getElementById('feeAmount').value = f ? f.amount : '';
        bsModal('feeModal').show();
    };
    function syncPtSummary() {
        var n = parseInt(document.getElementById('ptSessions').value, 10) || 0, p = parseFloat(document.getElementById('ptPrice').value) || 0;
        document.getElementById('ptSummary').textContent = n && p ? plural(n, 'session') + ' for ' + jcFormat.money(p) + ' — ' + jcFormat.money(p / n) + ' a session.' : '';
    }
    ['ptSessions', 'ptPrice'].forEach(function (id) { document.getElementById(id).addEventListener('input', syncPtSummary); });
    window.openPtModal = function (id) {
        var p = priceList.packages.find(function (x) { return +x.package_id === id; }) || null;
        document.getElementById('ptModalTitle').textContent = p ? 'Edit PT package' : 'Add PT package';
        document.getElementById('ptId').value = p ? p.package_id : 0;
        document.getElementById('ptSessions').value = p ? p.sessions : '';
        document.getElementById('ptPrice').value = p ? p.price : '';
        document.getElementById('ptName').value = p ? p.package_name : '';
        document.getElementById('ptValid').value = p && p.validity_days ? p.validity_days : '';
        syncPtSummary();
        bsModal('ptModal').show();
    };
    window.togglePrice = function (kind, id) {
        postAction(kind === 'fee' ? 'toggle_fee' : 'toggle_pt', kind === 'fee' ? { fee_id: id } : { package_id: id }).then(function (d) {
            toast(d.message || (d.success ? 'Saved.' : 'Could not save.'), d.success ? 'success' : 'error');
            if (d.fees) { priceList.fees = d.fees; renderFees(); }
            if (d.packages) { priceList.packages = d.packages; renderPt(); }
        }).catch(function () { toast('Network error. Please try again.', 'error'); });
    };
    document.getElementById('feeForm').addEventListener('submit', function (e) {
        e.preventDefault();
        var btn = document.getElementById('feeSaveBtn'); jcBtnLoading(btn, true);
        postAction('save_fee', { fee_id: document.getElementById('feeId').value, fee_name: document.getElementById('feeName').value, amount: document.getElementById('feeAmount').value })
            .then(function (d) {
                jcBtnLoading(btn, false);
                if (!d.success) { toast(d.message || 'Could not save the fee.', 'error'); return; }
                document.getElementById('feeModal')._jcSubmitted = true; bsModal('feeModal').hide();
                toast(d.message); priceList.fees = d.fees || priceList.fees; renderFees();
            }).catch(function () { jcBtnLoading(btn, false); toast('Network error. Please try again.', 'error'); });
    });
    document.getElementById('ptForm').addEventListener('submit', function (e) {
        e.preventDefault();
        var btn = document.getElementById('ptSaveBtn'); jcBtnLoading(btn, true);
        postAction('save_pt', { package_id: document.getElementById('ptId').value, sessions: document.getElementById('ptSessions').value,
                                price: document.getElementById('ptPrice').value, package_name: document.getElementById('ptName').value, validity_days: document.getElementById('ptValid').value })
            .then(function (d) {
                jcBtnLoading(btn, false);
                if (!d.success) { toast(d.message || 'Could not save the package.', 'error'); return; }
                document.getElementById('ptModal')._jcSubmitted = true; bsModal('ptModal').hide();
                toast(d.message); priceList.packages = d.packages || priceList.packages; renderPt();
            }).catch(function () { jcBtnLoading(btn, false); toast('Network error. Please try again.', 'error'); });
    });

    /* ── Discounts (settings.php?action=…discount…, CSRF) — the list staff pick from in every payment dialog ── */
    var FOR_LABEL = <?= json_encode(JC_DISCOUNT_FOR) ?>, discounts = [];
    var pctTxt = function (p) { p = Math.round(Number(p) * 100) / 100; return (p % 1 === 0 ? p.toFixed(0) : String(p)) + '%'; };
    function renderDiscounts() {
        var tb = document.getElementById('discountsBody'); if (!tb) return;
        tb.innerHTML = discounts.length ? discounts.map(function (d) {
            var on = d.is_active == 1, used = +d.used, id = +d.discount_id;
            return '<tr><td><div class="jc-cell-name">' + jcEsc(d.discount_name) + '</div><div class="jc-cell-sub">' + (used ? used.toLocaleString() + ' payment' + (used === 1 ? '' : 's') : 'Not used yet') + '</div></td>'
                 + '<td data-priority="low">' + jcEsc(FOR_LABEL[d.applies_to] || d.applies_to) + '</td>'
                 + '<td>' + jcStatusBadge(on ? 'Active' : 'Inactive', on ? 'Offered' : 'Off') + '</td>'
                 + '<td class="jc-num"><strong>' + pctTxt(d.percent) + '</strong></td>'
                 + '<td class="jc-col-actions"><div class="jc-row-actions">'
                 +   '<button type="button" class="jc-btn jc-btn--icon" onclick="openDiscountModal(' + id + ')" aria-label="Edit" data-jc-tip="Edit"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i></button>'
                 +   '<button type="button" class="jc-btn jc-btn--icon" onclick="toggleDiscount(' + id + ')" aria-label="' + (on ? 'Switch off' : 'Switch on') + '" data-jc-tip="' + (on ? 'Switch off' : 'Switch on') + '"><i class="fa-solid fa-' + (on ? 'ban' : 'check') + '" aria-hidden="true"></i></button>'
                 +   (used ? '' : '<button type="button" class="jc-btn jc-btn--icon" onclick="deleteDiscount(' + id + ')" aria-label="Remove" data-jc-tip="Remove"><i class="fa-solid fa-trash-can" aria-hidden="true"></i></button>')
                 + '</div></td></tr>';
        }).join('') : '<tr><td colspan="5" class="jc-text-muted">No discounts yet — staff can still give an "Other discount" with a reason.</td></tr>';
    }
    function loadDiscounts() {
        fetch('settings.php?action=discounts', { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (r) { return r.json(); }).then(function (d) {
            if (!d.success) { toast(d.message || 'Could not load the discounts.', 'error'); return; }
            discounts = d.discounts || []; renderDiscounts();
        }).catch(function () { toast('Connection error while loading the discounts.', 'error'); });
    }
    function discFor() { var b = document.querySelector('#discountFor [aria-pressed="true"]'); return b ? b.getAttribute('data-disc-for') : 'all'; }
    function syncDiscountSummary() {
        var n = document.getElementById('discountName').value.trim(), p = parseFloat(document.getElementById('discountPct').value);
        document.getElementById('discountSummary').textContent = n && p > 0 && p <= 100
            ? 'Example: ' + n + ' on an ₱11,600.00 package takes off ' + jcFormat.money(Math.round(11600 * p) / 100) + ' — the member pays ' + jcFormat.money(11600 - Math.round(11600 * p) / 100) + '.' : '';
    }
    ['discountName', 'discountPct'].forEach(function (id) { document.getElementById(id).addEventListener('input', syncDiscountSummary); });
    document.getElementById('discountFor').addEventListener('click', function (e) {
        var b = e.target.closest('[data-disc-for]'); if (!b) return;
        this.querySelectorAll('[data-disc-for]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
    });
    window.openDiscountModal = function (id) {
        var d = discounts.find(function (x) { return +x.discount_id === id; }) || null;
        document.getElementById('discountModalTitle').textContent = d ? 'Edit discount' : 'Add discount';
        document.getElementById('discountId').value = d ? d.discount_id : 0;
        document.getElementById('discountName').value = d ? d.discount_name : '';
        document.getElementById('discountPct').value = d ? (+d.percent) : '';
        document.querySelectorAll('#discountFor [data-disc-for]').forEach(function (x) { x.setAttribute('aria-pressed', x.getAttribute('data-disc-for') === (d ? d.applies_to : 'all') ? 'true' : 'false'); });
        syncDiscountSummary();
        bsModal('discountModal').show();
    };
    window.toggleDiscount = function (id) {
        postAction('toggle_discount', { discount_id: id }).then(function (d) {
            toast(d.message || (d.success ? 'Saved.' : 'Could not save.'), d.success ? 'success' : 'error');
            if (d.discounts) { discounts = d.discounts; renderDiscounts(); }
        }).catch(function () { toast('Network error. Please try again.', 'error'); });
    };
    window.deleteDiscount = function (id) {
        var d = discounts.find(function (x) { return +x.discount_id === id; }); if (!d) return;
        jcConfirm({ title: 'Remove ' + d.discount_name + '?', text: 'No payment used it, so it can be removed. Staff won\'t see it in the payment dialogs any more.', variant: 'danger', confirmText: 'Remove' }).then(function (ok) {
            if (!ok) return;
            postAction('delete_discount', { discount_id: id }).then(function (r) {
                toast(r.message || (r.success ? 'Removed.' : 'Could not remove.'), r.success ? 'success' : 'error');
                if (r.discounts) { discounts = r.discounts; renderDiscounts(); }
            }).catch(function () { toast('Network error. Please try again.', 'error'); });
        });
    };
    document.getElementById('discountForm').addEventListener('submit', function (e) {
        e.preventDefault();
        var btn = document.getElementById('discountSaveBtn'); jcBtnLoading(btn, true);
        postAction('save_discount', { discount_id: document.getElementById('discountId').value, discount_name: document.getElementById('discountName').value,
                                      percent: document.getElementById('discountPct').value, applies_to: discFor() })
            .then(function (d) {
                jcBtnLoading(btn, false);
                if (!d.success) { toast(d.message || 'Could not save the discount.', 'error'); return; }
                document.getElementById('discountModal')._jcSubmitted = true; bsModal('discountModal').hide();
                toast(d.message); discounts = d.discounts || discounts; renderDiscounts();
            }).catch(function () { jcBtnLoading(btn, false); toast('Network error. Please try again.', 'error'); });
    });

    function offerModal() { return bootstrap.Modal.getOrCreateInstance(document.getElementById('offerModal')); }
    function findPlan(id) { return plansData.find(function (p) { return parseInt(p.id, 10) === parseInt(id, 10); }); }
    function putPlan(id, body) {
        return fetch(<?= json_encode(BASE_PATH . '/api/payments.php/') ?> + id, { method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
            .then(function (res) { return res.json(); });
    }
    function syncOfferHelp() {
        var v = document.getElementById('offerEnd').value, help = document.getElementById('offerEndHelp');
        help.textContent = !v ? 'No end date: it stays on the homepage and sign-up form until you turn the switch off.'
                         : v < today() ? 'Ended — it is off the homepage and sign-up form, and stays in the Special offers report.'
                         : 'Shown until the end of ' + prettyDate(v) + ', then it disappears from the homepage and sign-up form by itself.';
        document.querySelectorAll('#offerModal [data-offer-end]').forEach(function (b) { b.setAttribute('aria-pressed', 'false'); });
    }
    // Switch on → the dialog asks for the end date. Switch off → back to a regular plan (confirm first).
    window.toggleOffer = function (id, input) {
        var plan = findPlan(id);
        if (!plan) return;
        if (input.checked) { input.checked = false; openOfferDialog(plan); return; }
        input.checked = true;
        jcConfirm({
            title: 'Make “' + plan.name + '” a regular plan?',
            html: 'Members will be able to renew on it at <strong>' + jcEsc(jcFormat.money(plan.amount)) + '</strong>, and it leaves the Special offers report.<br><br>' +
                  'To stop selling the offer but keep its sales in the report, use <strong>End it now</strong> on its end date instead.',
            confirmText: 'Make it regular', cancelText: 'Keep the offer', variant: 'warning', icon: 'fa-tags'
        }).then(function (ok) {
            if (!ok) return;
            putPlan(id, { is_promo: 0 }).then(function (d) {
                if (d.success) { toast('“' + plan.name + '” is a regular plan now.'); loadPlans(); }
                else toast(d.message || 'Could not update the plan.', 'error');
            }).catch(function () { toast('Network error. Please try again.', 'error'); });
        });
    };
    window.editOffer = function (id) { var plan = findPlan(id); if (plan) openOfferDialog(plan); };
    function openOfferDialog(plan) {
        var editing = plan.is_promo == 1, s = planShape(plan);
        document.getElementById('offerPlanId').value = plan.id;
        document.getElementById('offerPlanName').textContent = plan.name;
        document.getElementById('offerPlanMeta').textContent = jcFormat.money(plan.amount) + ' · ' + planBilling(s) + ' · ' + planCovers(s) + (s.premium ? ' · includes a trainer' : '');
        document.getElementById('offerModalTitle').textContent = editing ? 'Special offer end date' : 'Sell as a special offer';
        document.getElementById('offerSaveBtn').textContent = editing ? 'Save' : 'Start offer';
        document.getElementById('offerStopPill').hidden = !editing || offerState(plan) !== 'running';
        var end = plan.promo_end_date || '';
        if (!editing) { var d = new Date(); d.setDate(d.getDate() + 30); end = ymd(d); }   // a sensible default: 30 days
        document.getElementById('offerEnd').value = end;
        syncOfferHelp();
        offerModal().show();
    }
    document.querySelectorAll('#offerModal [data-offer-end]').forEach(function (b) {
        b.addEventListener('click', function () {
            var k = this.dataset.offerEnd, d = new Date();
            if (k === 'none') d = null;
            else if (k === 'eom') d = new Date(d.getFullYear(), d.getMonth() + 1, 0);
            else if (k === 'stop') d.setDate(d.getDate() - 1);   // ended yesterday = off today, still counted in reports
            else d.setDate(d.getDate() + parseInt(k, 10));
            document.getElementById('offerEnd').value = d ? ymd(d) : '';
            syncOfferHelp();
            this.setAttribute('aria-pressed', 'true');
        });
    });
    document.getElementById('offerEnd').addEventListener('input', syncOfferHelp);
    document.getElementById('offerForm').addEventListener('submit', function (e) {
        e.preventDefault();
        var id = document.getElementById('offerPlanId').value, plan = findPlan(id), end = document.getElementById('offerEnd').value;
        var btn = document.getElementById('offerSaveBtn');
        jcBtnLoading(btn, true);
        putPlan(id, { is_promo: 1, promo_end_date: end || null }).then(function (d) {
            jcBtnLoading(btn, false);
            if (!d.success) { toast(d.message || 'Could not save the offer.', 'error'); return; }
            document.getElementById('offerModal')._jcSubmitted = true;
            offerModal().hide();
            var was = plan && plan.is_promo == 1;
            toast(end && end < today() ? 'Offer ended. Its sales stay in Reports.' : was ? 'Offer updated.' : '“' + (plan ? plan.name : 'Plan') + '” is now a special offer for new sign-ups.');
            loadPlans();
        }).catch(function () { jcBtnLoading(btn, false); toast('Network error. Please try again.', 'error'); });
    });

    /* Bot protection header badge follows the saved switch (same wording as the PHP render) */
    function syncCaptchaBadge() {
        var badge = document.getElementById('captchaStatusBadge');
        var sw = document.getElementById('recaptcha_enabled');
        if (!badge || !sw || badge.dataset.configured !== '1') return;
        badge.className = 'jc-badge jc-badge--' + (sw.checked ? 'success' : 'neutral');
        badge.textContent = sw.checked ? 'On' : 'Off';
    }

    /* ── Save settings sections (AJAX, never reloads) ── */
    window.saveSettings = function (section) {
        var formMap = { adjustments: 'adjustmentsForm', notifications: 'notificationForm', security: 'securityForm', captcha: 'captchaForm', password: 'passwordForm' };
        var form = document.getElementById(formMap[section]);
        if (!form) return;

        if (section === 'password') {
            var np = document.getElementById('new_password').value;
            var cp = document.getElementById('confirm_password').value;
            var err = document.getElementById('passwordMatchError');
            // Same rules as the server (includes/password_policy.php); the box outlines what's missing
            var miss = window.jcPasswordRules ? jcPasswordRules.check(document.getElementById('new_passwordRules'))
                     : (np !== cp ? 'Passwords do not match.' : '');
            if (miss) { err.textContent = miss; err.hidden = false; return; }
            err.hidden = true;
        }

        var fd = new FormData(form);
        fd.append('section', section);
        ['enable_email', 'enable_sms', 'enable_inapp', 'require_2fa', 'recaptcha_enabled'].forEach(function (name) {
            if (form.elements[name] && !fd.has(name)) fd.append(name, '0');
        });

        var btn = form.querySelector('.jc-form-actions .jc-btn--primary');
        if (btn) jcBtnLoading(btn, true);
        fetch('settings.php?action=save_settings', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (btn) jcBtnLoading(btn, false);
                toast(data.message, data.success ? 'success' : 'error');
                if (section === 'password' && data.success) {
                    form.querySelectorAll('input[type="password"]').forEach(function (i) { i.value = ''; });
                    if (window.jcPasswordRules) jcPasswordRules.refresh(form);
                }
                if (section === 'captcha' && data.success) syncCaptchaBadge();
            })
            .catch(function (e) {
                if (btn) jcBtnLoading(btn, false);
                toast('Network error: ' + e.message, 'error');
            });
    };

    /* ── Live password feedback: the requirements box under the fields; a shown error clears as you type ── */
    var newPassword = document.getElementById('new_password');
    var confirmPassword = document.getElementById('confirm_password');
    var passwordMatchError = document.getElementById('passwordMatchError');
    function clearPasswordError() { passwordMatchError.hidden = true; }
    newPassword.addEventListener('input', clearPasswordError);
    confirmPassword.addEventListener('input', clearPasswordError);

    /* ── Backups ── */
    window.createBackup = function () {
        jcConfirm({ title: 'Create database backup?', text: 'This creates a full backup of your database. It may take a few moments.', confirmText: 'Create backup', variant: 'info' })
            .then(function (ok) {
                if (!ok) return;
                var btn = document.getElementById('createBackupBtn');
                jcBtnLoading(btn, true);
                fetch('settings.php?action=create_backup', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        jcBtnLoading(btn, false);
                        if (!data.success) { jcAlert({ title: 'Backup failed', text: data.message, variant: 'warning' }); return; }
                        var stats = data.stats ? '<br><br>Includes ' + data.stats.tables + ' tables, ' + data.stats.views + ' views, ' + data.stats.procedures + ' procedures, ' + data.stats.triggers + ' triggers, ' + data.stats.events + ' events.' : '';
                        jcAlert({ title: 'Backup created', html: 'File: <strong>' + jcEsc(data.filename) + '</strong><br>Size: ' + jcEsc(data.size) + stats, variant: 'success' })
                            .then(function () { if (typeof loadContent === 'function') loadContent('settings.php?tab=backup', 'Settings'); });
                    })
                    .catch(function (e) { jcBtnLoading(btn, false); jcAlert({ title: 'Error', text: 'Network error: ' + e.message, variant: 'warning' }); });
            });
    };

    window.deleteBackup = function (filename) {
        jcConfirm({ title: 'Delete backup?', html: 'Delete <strong>' + jcEsc(filename) + '</strong>? This cannot be undone.', confirmText: 'Delete', variant: 'danger' })
            .then(function (ok) {
                if (!ok) return;
                var fd = new FormData();
                fd.append('filename', filename);
                fetch('settings.php?action=delete_backup', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (!data.success) { jcAlert({ title: 'Delete failed', text: data.message, variant: 'warning' }); return; }
                        toast('Backup deleted.');
                        var row = document.querySelector('tr[data-backup="' + CSS.escape(filename) + '"]');
                        if (row) { row.remove(); jcTableRefresh('backupsTable'); }
                    })
                    .catch(function (e) { jcAlert({ title: 'Error', text: 'Network error: ' + e.message, variant: 'warning' }); });
            });
    };

    window.restoreBackup = function (filename) {
        jcConfirm({
            title: 'Restore database backup',
            html: '<p><strong>Restoring overwrites ALL current data</strong> with the backup version and cannot be undone. Make sure you have a recent backup first.</p>' +
                  '<p>To restore <strong>' + jcEsc(filename) + '</strong>:</p><ol class="jc-list">' +
                  '<li>Download this backup file</li><li>Open <strong>phpMyAdmin</strong> (or your MySQL tool)</li>' +
                  '<li>Select the database <code>' + jcEsc(<?= json_encode(DB_NAME) ?>) + '</code></li><li>Go to the <strong>Import</strong> tab</li>' +
                  '<li>Choose the downloaded .sql file</li><li>Click <strong>Go</strong> and wait for completion</li></ol>' +
                  '<p>Never restore a database through a web form — use phpMyAdmin or the MySQL CLI.</p>',
            confirmText: 'Download backup file', variant: 'warning'
        }).then(function (ok) {
            if (!ok) return;
            window.location.href = 'settings.php?action=download_backup&file=' + encodeURIComponent(filename);
            toast('Download started — follow the steps to restore with phpMyAdmin.', 'info');
        });
    };

    if (!document.getElementById('payments-tab').hidden) { loadPlans(); loadPriceList(); loadDiscounts(); }
})();
</script>
