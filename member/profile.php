<?php
// ============================================
// MY PROFILE - ENHANCED UI with SPA Support (FIXED AJAX)
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/body_units.php';
require_once '../includes/password_policy.php';
require_once '../includes/registration_rules.php';   // JC_GENDER_OPTIONS (same list as sign-up)
require_once '../includes/address_field.php';        // Region → Province → City address picker (same as sign-up)
if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        // fallback: instantiate if no singleton
        $session = new Session();
    } else {
        $session = null;
    }
}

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
$auth->requireRole(['member']);

// Check if this is an AJAX request
$is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
// Fragment only — a direct visit (bookmark, email link) opens it inside the portal shell.
// POSTs carry on to the handlers below.
if (!$is_ajax && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Location: dashboard.php?page=' . (($_GET['section'] ?? '') === 'account' ? 'account' : 'profile'));
    exit();
}

$user_id = $session->getUserId();
$db = Database::getInstance();

// Get member details
$member = $db->query("SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number,
                      u.created_at, u.last_login, u.profile_photo, b.branch_name,
                      mp.plan_name, mp.features AS plan_features,
                      COALESCE(m.current_streak, 0) as current_streak,
                      COALESCE(m.longest_streak, 0) as longest_streak,
                      COALESCE(m.total_workouts_completed, 0) as total_workouts_completed
                      FROM members m
                      JOIN users u ON m.user_id = u.user_id
                      LEFT JOIN branches b ON u.branch_id = b.branch_id
                      LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
                      WHERE m.user_id = :user_id")
             ->bind(':user_id', $user_id)
             ->single();

$message = '';
$error   = '';

// MEMBERSHIP STATUS CALCULATION
$membership_end = $member['membership_end_date'] ?? null;
$membership_start = $member['membership_start_date'] ?? null;
$days_remaining = 0;
$expiry_warning = '';
$expiry_class = '';
$expiry_percentage = 0;

if (!empty($membership_end) && !empty($membership_start)) {
    $end_timestamp = strtotime($membership_end);
    $start_timestamp = strtotime($membership_start);
    $now_timestamp = time();
    
    if ($end_timestamp && $start_timestamp) {
        $days_remaining = ceil(($end_timestamp - $now_timestamp) / 86400);
        $total_days = ceil(($end_timestamp - $start_timestamp) / 86400);
        $days_passed = $total_days - $days_remaining;
        
        if ($total_days > 0) {
            $expiry_percentage = round(($days_passed / $total_days) * 100);
            $expiry_percentage = min(100, max(0, $expiry_percentage));
        }
        
        if ($days_remaining <= 0) {
            $expiry_warning = 'EXPIRED - Please renew your membership';
            $expiry_class = 'danger';
        } elseif ($days_remaining <= 3) {
            $expiry_warning = "⚠️ URGENT: Expires in {$days_remaining} days!";
            $expiry_class = 'danger';
        } elseif ($days_remaining <= 7) {
            $expiry_warning = "⚠️ Expires in {$days_remaining} days - Renew soon!";
            $expiry_class = 'warning';
        } elseif ($days_remaining <= 14) {
            $expiry_warning = "Expires in {$days_remaining} days";
            $expiry_class = 'info';
        } else {
            $expiry_warning = "Active - {$days_remaining} days remaining";
            $expiry_class = 'success';
        }
    }
}

// ============================================
// HANDLE PROFILE PHOTO UPLOAD
// ============================================
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['upload_photo'])) {
    ob_clean();
    header('Content-Type: application/json');

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'error' => 'Your session expired — please try again.']);
        exit();
    }

    if (!isset($_FILES['profile_photo']) || $_FILES['profile_photo']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'error' => 'No file uploaded or upload error.']);
        exit();
    }

    $file     = $_FILES['profile_photo'];
    $allowed  = ['image/jpeg', 'image/png', 'image/jpg'];
    $maxSize  = 2 * 1024 * 1024;

    $finfo    = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!in_array($mimeType, $allowed)) {
        echo json_encode(['success' => false, 'error' => 'Only JPG and PNG files are allowed.']);
        exit();
    }

    if ($file['size'] > $maxSize) {
        echo json_encode(['success' => false, 'error' => 'File size must not exceed 2MB.']);
        exit();
    }

    $ext       = ($mimeType === 'image/png') ? 'png' : 'jpg';
    $uploadDir = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/uploads/profile_photos/member/';

    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    foreach (['jpg', 'png'] as $oldExt) {
        $oldFile = $uploadDir . $user_id . '.' . $oldExt;
        if (file_exists($oldFile)) {
            unlink($oldFile);
        }
    }

    $filename   = $user_id . '.' . $ext;
    $targetPath = $uploadDir . $filename;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        echo json_encode(['success' => false, 'error' => 'Failed to save file. Check folder permissions.']);
        exit();
    }

    $dbPath = 'uploads/profile_photos/member/' . $filename;
    $db->query("UPDATE users SET profile_photo = :photo WHERE user_id = :uid")
        ->bind(':photo', $dbPath)
        ->bind(':uid', $user_id)
        ->execute();

    $photo_url = BASE_PATH . '/' . $dbPath . '?v=' . time();
    
    echo json_encode([
        'success'   => true,
        'message'   => 'Profile photo updated!',
        'photo_url' => $photo_url,
        'update_sidebar' => true
    ]);
    exit();
}

// ============================================
// HANDLE PROFILE UPDATE
// ============================================
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_profile'])) {
    ob_clean();
    header('Content-Type: application/json');

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'error' => 'Your session expired — please try again.']);
        exit();
    }

    $contact           = sanitize($_POST['contact_number']   ?? $member['contact_number']);
    $height            = $_POST['height']                    ?? $member['height'];
    $weight            = $_POST['weight']                    ?? $member['weight'];
    $fitness_goal      = $_POST['fitness_goal']              ?? $member['fitness_goal'];
    $fitness_level     = $_POST['fitness_level']             ?? $member['fitness_level'];
    $workout_days      = $_POST['workout_days']              ?? $member['workout_days'];
    $workout_time      = $_POST['workout_time']              ?? $member['workout_time'];
    $emergency_contact = sanitize($_POST['emergency_contact'] ?? $member['emergency_contact_name']);
    $emergency_phone   = sanitize($_POST['emergency_phone']   ?? $member['emergency_contact_number']);
    // Contract details the member keeps up to date themselves (same lists as sign-up)
    $gender  = trim((string)($_POST['gender'] ?? $member['gender'] ?? ''));
    $address = trim(preg_replace('/\s+/u', ' ', (string)($_POST['address'] ?? $member['address'] ?? '')));

    $errors = [];
    if (isset($_POST['gender']) && $gender !== '' && !in_array($gender, JC_GENDER_OPTIONS, true)) $errors[] = "Please choose a gender from the list";
    // An address on file can be changed but not emptied (a half-picked address posts as '')
    if (isset($_POST['address']) && $address === '' && trim((string)($member['address'] ?? '')) !== '') $errors[] = "Please finish your address: choose your city or municipality and barangay, then enter your house number and street";
    if (mb_strlen($address) > 255) $errors[] = "Address is too long (255 characters max)";

    // Each profile card saves only its own fields (the rest fall back to the
    // stored values above), so only validate what this request actually sent —
    // otherwise a member with no height on file couldn't save their phone number.
    if (isset($_POST['contact_number']) && empty($contact)) $errors[] = "Contact number is required";
    // Same limits as sign-up (includes/registration_rules.php); stored in cm / kg
    if (isset($_POST['height']) && (!is_numeric($height) || $height < 50 || $height > 250)) $errors[] = "Height must be between 50 and 250 cm";
    if (isset($_POST['weight']) && (!is_numeric($weight) || $weight < 20 || $weight > 300)) $errors[] = "Weight must be between 20 and 300 kg";

    if (empty($errors)) {
        try {
            $db->beginTransaction();
            $db->query("UPDATE users SET contact_number = :contact WHERE user_id = :user_id")
                ->bind(':contact', $contact)
                ->bind(':user_id', $user_id)
                ->execute();

            $db->query("UPDATE members SET
                        height = :height, weight = :weight, fitness_goal = :goal,
                        fitness_level = :level, workout_days = :days, workout_time = :time,
                        emergency_contact_name = :emergency_contact,
                        emergency_contact_number = :emergency_phone,
                        gender = :gender, address = :address
                        WHERE user_id = :user_id")
                ->bind(':height',            $height)
                ->bind(':weight',            $weight)
                ->bind(':goal',              $fitness_goal)
                ->bind(':level',             $fitness_level)
                ->bind(':days',              $workout_days)
                ->bind(':time',              $workout_time)
                ->bind(':emergency_contact', $emergency_contact)
                ->bind(':emergency_phone',   $emergency_phone)
                ->bind(':gender',            $gender !== '' ? $gender : null)
                ->bind(':address',           $address !== '' ? $address : null)
                ->bind(':user_id',           $user_id)
                ->execute();

            $db->commit();
            echo json_encode(['success' => true, 'message' => 'Profile updated successfully!']);
            exit();
        } catch (Exception $e) {
            $db->rollback();
            error_log("Profile update error: " . $e->getMessage());
            echo json_encode(['success' => false, 'error' => 'Failed to update profile: ' . $e->getMessage()]);
            exit();
        }
    } else {
        echo json_encode(['success' => false, 'error' => implode("<br>", $errors)]);
        exit();
    }
}

// ============================================
// HANDLE PASSWORD CHANGE
// ============================================
// request → a 6-digit code goes to the member's email (+ phone)
// verify  → the code proves it's them; it stands in for "current password"
//           because Google sign-up accounts never had one they know
// change  → within PW_CHANGE_WINDOW of verifying, set the new password
// All state lives server-side in $_SESSION['password_reset'], bound to this
// user; only a hash of the code is kept.
const PW_CODE_TTL      = 900;  // a code is good for 15 minutes
const PW_CODE_COOLDOWN = 60;   // seconds between sends
const PW_CODE_HOURLY   = 5;    // sends per hour, counted across sessions (audit_logs)
const PW_CODE_TRIES    = 5;    // wrong guesses before the code is void
const PW_CHANGE_WINDOW = 600;  // after verifying, 10 minutes to set the password

$pw_state = $_SESSION['password_reset'] ?? [];
if (($pw_state['user_id'] ?? null) !== $user_id) $pw_state = [];   // also drops the old plaintext-code format

$pw_actions = ['request_password_change', 'verify_code', 'change_password', 'cancel_password_change'];
if ($_SERVER['REQUEST_METHOD'] == 'POST' && array_intersect($pw_actions, array_keys($_POST))) {
    ob_clean();
    header('Content-Type: application/json');
    $reply = function (array $r) { echo json_encode($r); exit(); };

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $reply(['success' => false, 'error' => 'Your session expired — please try again.']);
    }

    // Only the send time survives a cancel/lockout, so the cooldown still applies
    $pw_reset_to_start = function () use ($user_id, $pw_state) {
        $_SESSION['password_reset'] = ['user_id' => $user_id, 'sent_at' => $pw_state['sent_at'] ?? 0];
    };

    if (isset($_POST['cancel_password_change'])) {
        $pw_reset_to_start();
        $reply(['success' => true]);
    }

    if (isset($_POST['request_password_change'])) {
        $wait = PW_CODE_COOLDOWN - (time() - ($pw_state['sent_at'] ?? 0));
        if ($wait > 0) {
            $reply(['success' => false, 'error' => "Please wait {$wait} seconds before requesting another code.", 'retry_after' => $wait]);
        }
        $recent = $db->query("SELECT COUNT(*) AS n,
                                     TIMESTAMPDIFF(SECOND, NOW(), MIN(created_at) + INTERVAL 1 HOUR) AS free_in
                              FROM audit_logs
                              WHERE user_id = :uid AND action = 'PASSWORD_CODE_SENT'
                                AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)")
                     ->bind(':uid', $user_id)->single();
        if ((int)$recent['n'] >= PW_CODE_HOURLY) {
            $mins = max(1, (int)ceil(((int)$recent['free_in']) / 60));
            $reply(['success' => false, 'error' => "You've requested too many codes. Please try again in {$mins} minute" . ($mins === 1 ? '' : 's') . '.']);
        }

        $code = sprintf('%06d', random_int(0, 999999));
        $name = htmlspecialchars(html_entity_decode($member['first_name'], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $emailBody = "<p>Hi {$name},</p>"
                   . "<p>Your password change verification code is:</p>"
                   . "<p style=\"font-size:24px; font-weight:bold; letter-spacing:4px;\">{$code}</p>"
                   . "<p>This code will expire in 15 minutes. Never share it — JC Fitness staff will never ask for it.</p>"
                   . "<p>If you didn't request this, someone may be signed in to your account. Change your password and let your branch know.</p>";
        $smsMessage = "JC Fitness password change code: {$code}. Expires in 15 minutes. Never share this code. Didn't request it? Contact your branch.";

        // SMS is an additive second channel — sendSMS() no-ops on its own if SMS
        // is disabled or the number doesn't normalize, no per-user preference exists.
        $emailSent = queueEmail($member['email'], "JC Fitness Password Change Code", $emailBody, null, [], ['priority' => 'high', 'expires_in' => PW_CODE_TTL]);
        $smsSent   = sendSMS($member['contact_number'], $smsMessage);
        if (!$emailSent && !$smsSent) {
            $reply(['success' => false, 'error' => "We couldn't send your verification code. Please try again or contact the gym."]);
        }

        $_SESSION['password_reset'] = [
            'user_id'   => $user_id,
            'code_hash' => hash('sha256', $code),
            'expires'   => time() + PW_CODE_TTL,
            'tries'     => 0,
            'sent_at'   => time(),
        ];
        logActivity('PASSWORD_CODE_SENT', 'users', $user_id);
        $via = $emailSent && $smsSent ? "your email and phone" : ($emailSent ? "your email" : "your phone");
        $reply(['success' => true, 'message' => "Verification code sent to {$via}.", 'cooldown' => PW_CODE_COOLDOWN]);
    }

    if (isset($_POST['verify_code'])) {
        if (empty($pw_state['code_hash'])) {
            $reply(['success' => false, 'error' => 'Please request a new code to continue.', 'restart' => true]);
        }
        if (time() > $pw_state['expires']) {
            $pw_reset_to_start();
            $reply(['success' => false, 'error' => 'That code has expired. Please request a new one.', 'restart' => true]);
        }
        $entered = preg_replace('/\D/', '', (string)($_POST['verification_code'] ?? ''));   // tolerate "123 456"
        if (!hash_equals($pw_state['code_hash'], hash('sha256', $entered))) {
            $left = PW_CODE_TRIES - ($pw_state['tries'] + 1);
            if ($left <= 0) {
                $pw_reset_to_start();
                logActivity('PASSWORD_CODE_LOCKED', 'users', $user_id);
                $reply(['success' => false, 'error' => 'Too many incorrect attempts. Please request a new code.', 'restart' => true]);
            }
            $_SESSION['password_reset']['tries'] = $pw_state['tries'] + 1;
            $reply(['success' => false, 'error' => "That code isn't right. {$left} attempt" . ($left === 1 ? '' : 's') . ' left.', 'attempts_left' => $left]);
        }
        $_SESSION['password_reset'] = ['user_id' => $user_id, 'sent_at' => $pw_state['sent_at'], 'verified_at' => time()];
        $reply(['success' => true, 'message' => 'Code verified — now choose your new password.']);
    }

    // change_password
    if (empty($pw_state['verified_at'])) {
        $reply(['success' => false, 'error' => 'Please verify the code we sent you first.', 'restart' => true]);
    }
    if (time() - $pw_state['verified_at'] > PW_CHANGE_WINDOW) {
        $pw_reset_to_start();
        $reply(['success' => false, 'error' => 'For your security, verification is only good for 10 minutes. Please request a new code.', 'restart' => true]);
    }

    $new_password     = $_POST['new_password']     ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    $current_hash = $db->query("SELECT password_hash FROM users WHERE user_id = :uid")->bind(':uid', $user_id)->single()['password_hash'] ?? '';
    $pw_error = jcPasswordError($new_password, [
        'email'        => $member['email'],
        'first_name'   => $member['first_name'],
        'last_name'    => $member['last_name'],
        'current_hash' => $current_hash,
    ]);
    if ($pw_error) $reply(['success' => false, 'error' => $pw_error, 'field' => 'new_password']);
    if ($new_password !== $confirm_password) $reply(['success' => false, 'error' => 'Passwords do not match.', 'field' => 'confirm_password']);

    try {
        jcSetPassword($db, $user_id, $new_password);
    } catch (Exception $e) {
        error_log("Member password change failed for user {$user_id}: " . $e->getMessage());
        $reply(['success' => false, 'error' => "We couldn't update your password. Please try again."]);
    }

    // Every other session is now signed out (Auth::enforceAccountActive);
    // this one gets a fresh ID — dropping any stolen copy of the old one —
    // and a new auth stamp so it stays signed in.
    unset($_SESSION['password_reset']);
    session_regenerate_id(true);
    $_SESSION['auth_since'] = time();
    logActivity('PASSWORD_CHANGE', 'users', $user_id);

    queueEmail($member['email'], 'Your JC Fitness password was changed',
        renderPasswordChangedEmail($member['first_name'], date('F j, Y \a\t g:i A'),
                                   jcDeviceLabel($_SERVER['HTTP_USER_AGENT'] ?? ''), APP_URL . '/forgot_password.php'));

    $reply(['success' => true, 'message' => 'Password updated. Any other devices signed in to your account have been signed out.']);
}

// Calculate BMI
$bmi        = 0;
$bmi_status = '';
$bmi_color  = '';

if (!empty($member['height']) && $member['height'] > 0 &&
    !empty($member['weight']) && $member['weight'] > 0) {

    $height_m = $member['height'] / 100;
    $bmi      = round($member['weight'] / ($height_m * $height_m), 1);

    if ($bmi < 18.5)   { $bmi_status = 'Underweight'; $bmi_color = 'info'; }
    elseif ($bmi < 25) { $bmi_status = 'Normal';      $bmi_color = 'success'; }
    elseif ($bmi < 30) { $bmi_status = 'Overweight';  $bmi_color = 'warning'; }
    else               { $bmi_status = 'Obese';        $bmi_color = 'danger'; }
}

$top_exercises = [];
if ($member['fitness_goal'] == 'muscle_gain') {
    $top_exercises = $db->query("SELECT e.exercise_name, MAX(el.weight_used) as best_weight,
                                  MAX(el.log_date) as last_date
                                  FROM exercise_logs el
                                  JOIN workout_exercises we ON el.workout_exercise_id = we.workout_exercise_id
                                  JOIN exercises e ON we.exercise_id = e.exercise_id
                                  WHERE el.member_id = :member_id
                                  AND e.exercise_name IN ('Barbell Bench Press', 'Barbell Squat', 'Deadlift')
                                  GROUP BY e.exercise_name")
                         ->bind(':member_id', $member['member_id'])
                         ->resultSet();
}

$unread_count = $db->query("SELECT COUNT(*) as count FROM notifications
                             WHERE user_id = :user_id AND status != 'Read'")
                    ->bind(':user_id', $user_id)
                    ->single()['count'];

function h($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function getProfilePhotoUrl($photo_path) {
    if (empty($photo_path)) return '';
    $full = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $photo_path;
    if (file_exists($full)) {
        return BASE_PATH . '/' . $photo_path . '?v=' . filemtime($full);
    }
    return '';
}

$photoUrl = getProfilePhotoUrl($member['profile_photo'] ?? '');

// Which half of the page to render: "profile" (personal + fitness) or
// "account" (membership, login details, security). Both share this file so
// the POST handlers above serve either view, and both share the same hero.
$section = (($_GET['section'] ?? '') === 'account') ? 'account' : 'profile';
$initials = strtoupper(substr($member['first_name'], 0, 1) . substr($member['last_name'], 0, 1));

// Membership status summary
$ms_status = $member['membership_status'] ?? 'Active';
if ($ms_status === 'Active' && !empty($membership_end) && $days_remaining <= 0) $ms_status = 'Expired';
if ($ms_status === 'Active')      $ms_pill = $days_remaining > 0 && $days_remaining <= 7 ? 'warning' : 'success';
elseif ($ms_status === 'Pending') $ms_pill = 'info';
else                              $ms_pill = 'danger';
$ms_can_renew = !in_array($ms_status, ['Pending', 'Terminated'], true)
             && ($ms_status !== 'Active' || (!empty($membership_end) && $days_remaining <= 14));

// The member's signed agreement PDFs (includes/registration_pdf.php), newest renewal first —
// downloaded through document.php, which only ever serves the signed-in member's own files
$pf_docs = [];
if ($section === 'account') {
    require_once '../includes/registration_pdf.php';
    $pf_dir = JC_MEMBER_DOCS_DIR . '/' . (int)$member['member_id'];
    if (is_file("$pf_dir/final.pdf"))            $pf_docs[] = ['doc' => 'final', 'label' => 'Membership agreement'];
    elseif (is_file("$pf_dir/registration.pdf")) $pf_docs[] = ['doc' => 'registration', 'label' => 'Registration form'];
    $pf_renewals = glob("$pf_dir/renewal_*.pdf") ?: [];
    rsort($pf_renewals);
    foreach ($pf_renewals as $f) {
        $doc = basename($f, '.pdf');
        if (jcIsMemberDocName($doc)) $pf_docs[] = ['doc' => $doc, 'label' => 'Renewal agreement · ' . date('M j, Y', strtotime(substr($doc, 8, 10)))];
    }
}

// Password flow step, driven by the session state the POST handlers keep —
// a lapsed code or verification falls back to the start instead of a dead end
$pw_step = (!empty($pw_state['verified_at']) && time() - $pw_state['verified_at'] <= PW_CHANGE_WINDOW) ? 'change'
         : ((!empty($pw_state['code_hash']) && $pw_state['expires'] > time()) ? 'verify' : 'request');
$pw_resend_wait = max(0, PW_CODE_COOLDOWN - (time() - ($pw_state['sent_at'] ?? 0)));
$pw_tries_left  = PW_CODE_TRIES - ($pw_state['tries'] ?? 0);
// SELECT *: password_changed_at may not exist on a DB copy without the migration
$pw_user = $db->query("SELECT * FROM users WHERE user_id = :uid")->bind(':uid', $user_id)->single() ?: [];
$pw_changed_at = $pw_user['password_changed_at'] ?? null;
// Google sign-ups got a random password nobody knows — offer to "set" one
$pw_google_only = ($pw_user['auth_provider'] ?? 'local') === 'google' && !$pw_changed_at;

// BMI gauge: 15 → 0, 40 → 1 along a half circle (center 100,100, r 80)
$bmi_p   = $bmi ? max(0, min(1, ($bmi - 15) / 25)) : 0;
$bmi_dot = [round(100 + 80 * cos(M_PI * (1 - $bmi_p)), 2), round(100 - 80 * sin(M_PI * (1 - $bmi_p)), 2)];

$goals = [
    'weight_loss' => ['Weight loss', 'Burn fat',       'fa-fire-flame-curved'],
    'muscle_gain' => ['Muscle gain', 'Build size',     'fa-dumbbell'],
    'strength'    => ['Strength',    'Lift heavier',   'fa-hand-fist'],
    'endurance'   => ['Endurance',   'Go longer',      'fa-person-running'],
    'toning'      => ['Toning',      'Lean & defined', 'fa-child-reaching'],
];
$levels = ['beginner' => ['Beginner', 1], 'intermediate' => ['Intermediate', 2], 'advanced' => ['Advanced', 3]];
$cur_days = (int)($member['workout_days'] ?? 3);
$cur_time = (int)($member['workout_time'] ?? 60);
$max_lift = !empty($top_exercises) ? max(1, max(array_map('floatval', array_column($top_exercises, 'best_weight')))) : 1;

// Plan, contract and personal training. A personal trainer comes with a PT
// package that has sessions left (or an old Premium plan) — the same rule My
// Schedule, workout_api and the staff side use (includes/pt_packages.php).
require_once '../includes/pt_packages.php';
$plan_features = json_decode($member['plan_features'] ?? '', true) ?: [];
$pf_plan    = !empty($member['membership_plan_id']) ? jcPlanInfo((int)$member['membership_plan_id']) : null;
$pf_ctr     = ($member['membership_status'] ?? '') !== 'Pending' ? jcMemberContract($member) : null;
$pf_pt      = jcMemberPtSummary((int)$member['member_id']);
$pf_access  = jcMemberTrainerAccess((int)$member['member_id']);
$is_premium = $pf_access['access'];   // trains with a personal trainer right now
$pf_pt_left = (int)$pf_pt['left'];
$pf_pt_pkgs = jcPtReady() ? jcPtPackagesOnSale() : [];
$pf_can_pt  = ($member['membership_status'] ?? '') === 'Active' && !empty($member['rfid_tag']) && $pf_pt_pkgs && !$pf_pt['pending'];
$perks = [
    ['fa-dumbbell',        'Gym access', 'All gym areas', true],
    ['fa-file-signature',  'Your plan',  $pf_plan ? jcPlanTermText($pf_plan) : 'No plan yet', (bool)$pf_plan],
    ['fa-user-tie',        'Personal trainer', $pf_pt_left > 0 ? jcPtSessionsText($pf_pt_left) . ' left'
                                             : ($pf_access['via'] === 'plan' ? 'Included with your plan' : 'Add a PT package'), $is_premium],
    ['fa-star',            'Rate your trainer', $is_premium ? 'After each session' : 'With PT sessions', $is_premium],
    ['fa-rotate',          'Workout plan regenerations', $is_premium ? 'Unlimited' : 'Limited', $is_premium],
    ['fa-mobile-screen-button', 'Online payments', 'GCash or bank transfer', true],
];

// The plan tracker: a monthly contract month by month, or a paid-in-full term day by day
$pf_track = null;
if ($pf_ctr) {
    $c = $pf_ctr; $p = $c['plan'];
    $pf_track = ['kind' => $c['kind'], 'name' => $c['name'], 'term' => jcPlanTermText($p), 'ended' => $c['ended'],
                 'start' => $c['start'], 'end' => $c['end'], 'months' => $c['months'], 'on_sale' => !empty($p['on_sale'])];
    if ($c['kind'] === 'contract') {
        $segs = [];
        for ($i = 1; $i <= $c['months']; $i++) {
            $segs[] = ['label' => date('M', strtotime('+' . ($i - 1) . ' months', strtotime($c['start']))),
                       'paid' => $i <= (int)$c['paid'], 'now' => !$c['ended'] && $i === (int)$c['month_no']];
        }
        $pf_track += ['segs' => $segs, 'paid' => (int)$c['paid'], 'month_no' => (int)$c['month_no'], 'rate' => (float)$c['rate'],
                      'locked' => $c['locked'], 'fulfilled' => $c['fulfilled'], 'paid_through' => $c['paid_through']];
    } else {
        $pf_track += ['pct' => (int)round($c['days_done'] / max(1, $c['days_total']) * 100), 'day' => min($c['days_total'], $c['days_done'] + 1),
                      'days' => $c['days_total'], 'bonus' => (int)($p['bonus'] ?? 0), 'amount' => (float)$p['amount'],
                      'billing' => $p['billing'] ?? 'full', 'old' => !$c['on_file']];
    }
    unset($c, $p);
}

// The trainer: the one their PT sessions are with (else the assigned one)
$trainer = null; $next_session = null; $sessions_together = 0; $trainer_photo = '';
$pf_trainer_id = $pf_pt['trainer_id'] ?: (int)($member['primary_trainer_id'] ?? 0);
if ($section === 'profile' && $is_premium && $pf_trainer_id) {
    $trainer = $db->query("SELECT t.trainer_id, t.years_experience, t.certifications,
                                  u.first_name, u.last_name, u.profile_photo
                           FROM trainers t JOIN users u ON t.user_id = u.user_id
                           WHERE t.trainer_id = :tid AND t.is_active = 1")
                  ->bind(':tid', $pf_trainer_id)->single() ?: null;
    if ($trainer) {
        $trainer_photo = getProfilePhotoUrl($trainer['profile_photo'] ?? '');
        $next_session = $db->query("SELECT session_date, start_time, session_type FROM sessions
                                    WHERE member_id = :mid AND status IN ('Scheduled','Confirmed')
                                      AND (session_date > CURDATE() OR (session_date = CURDATE() AND start_time >= CURTIME()))
                                    ORDER BY session_date, start_time LIMIT 1")
                          ->bind(':mid', $member['member_id'])->single() ?: null;
        $sessions_together = (int)$db->query("SELECT COUNT(*) AS c FROM sessions
                                               WHERE member_id = :mid AND trainer_id = :tid AND status = 'Completed'")
                                     ->bind(':mid', $member['member_id'])->bind(':tid', $trainer['trainer_id'])
                                     ->single()['c'];
    }
}

// If AJAX GET request, only return content area
if ($is_ajax && $_SERVER['REQUEST_METHOD'] === 'GET') {
?>

<style>
/* ============================================
   MY PROFILE / ACCOUNT DETAILS — bento layout
   Shared hero + segmented tabs, then a 12-col
   grid of cards for each view.
   ============================================ */
.pf { --pf-gap: 20px; max-width: 1280px; margin: 0 auto; font-variant-numeric: tabular-nums; }

/* ---------- Hero ---------- */
.pf-hero {
    position: relative; overflow: hidden; isolation: isolate;
    border-radius: 22px; color: #fff; padding: 28px 30px;
    background:
        radial-gradient(circle at 100% 0%, rgba(255,255,255,.20) 0, transparent 40%),
        radial-gradient(circle at 0% 130%, rgba(0,0,0,.28) 0, transparent 55%),
        linear-gradient(125deg, #ea4a58 0%, #dc3545 42%, #a51d2d 100%);
    box-shadow: 0 16px 34px -18px rgba(220,53,69,.65);
}
.pf-hero::before {
    content: ''; position: absolute; inset: 0; z-index: -1; pointer-events: none;
    background-image: radial-gradient(rgba(255,255,255,.16) 1px, transparent 1.5px);
    background-size: 16px 16px;
    -webkit-mask-image: linear-gradient(100deg, transparent 30%, #000 90%);
            mask-image: linear-gradient(100deg, transparent 30%, #000 90%);
}
.pf-hero::after {
    content: ''; position: absolute; z-index: -1; pointer-events: none;
    right: -90px; top: -140px; width: 360px; height: 360px; border-radius: 50%;
    border: 46px solid rgba(255,255,255,.07);
}
.pf-hero-grid { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: 24px; }

.pf-avatar {
    width: 96px; height: 96px; flex-shrink: 0; position: relative;
    border: none; padding: 0; background: none; border-radius: 50%; cursor: pointer;
}
.pf-avatar:focus-visible { outline: 2px solid #fff; outline-offset: 4px; }
.pf-avatar-img {
    width: 100%; height: 100%; border-radius: 50%; overflow: hidden;
    border: 3px solid rgba(255,255,255,.6); background: rgba(255,255,255,.18);
    display: flex; align-items: center; justify-content: center;
    box-shadow: 0 10px 24px rgba(0,0,0,.2);
    transition: border-color .2s;
}
.pf-avatar:hover .pf-avatar-img { border-color: #fff; }
.pf-avatar-img img { width: 100%; height: 100%; object-fit: cover; }
.pf-avatar-initials { font-size: 32px; font-weight: 800; color: #fff; }
.pf-avatar-badge {
    position: absolute; right: 0; bottom: 4px;
    width: 30px; height: 30px; border-radius: 50%;
    background: #fff; color: var(--red);
    display: flex; align-items: center; justify-content: center;
    font-size: 12px; box-shadow: 0 3px 10px rgba(0,0,0,.2);
    transition: transform .15s;
}
.pf-avatar:hover .pf-avatar-badge { transform: scale(1.08); }

.pf-id { min-width: 0; }
.pf-name { font-size: 27px; font-weight: 800; letter-spacing: -.5px; margin: 0; line-height: 1.2; color: #fff; }
.pf-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
.pf-gchip {
    display: inline-flex; align-items: center; gap: 7px;
    padding: 5px 12px; border-radius: 30px;
    background: rgba(255,255,255,.16); border: 1px solid rgba(255,255,255,.28);
    font-size: 12px; font-weight: 600; color: #fff;
    -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px);
}
.pf-gchip i { font-size: 11px; opacity: .9; }
.pf-meta { display: flex; flex-wrap: wrap; gap: 6px 20px; margin-top: 12px; font-size: 13px; color: rgba(255,255,255,.9); }
.pf-meta span { display: inline-flex; align-items: center; gap: 7px; min-width: 0; }
.pf-meta span[hidden] { display: none; }
.pf-meta i { font-size: 11px; opacity: .75; }


.pf-photo-bar {
    display: none; align-items: center; gap: 10px; flex-wrap: wrap;
    margin-top: 20px; padding: 10px 12px 10px 16px; border-radius: 14px;
    background: rgba(0,0,0,.18); border: 1px solid rgba(255,255,255,.18);
    font-size: 13px;
}
.pf-photo-bar.visible { display: flex; }
.pf-photo-bar-txt { margin-right: auto; display: inline-flex; align-items: center; gap: 8px; }

/* ---------- Segmented tabs ---------- */
.pf-toolbar { display: flex; align-items: center; gap: 12px; margin: 20px 0; }
.pf-seg {
    display: inline-flex; gap: 4px; padding: 4px;
    background: var(--surface); border: 1px solid var(--border); border-radius: 14px;
    box-shadow: 0 1px 2px rgba(16,24,40,.04);
}
.pf-seg a {
    display: inline-flex; align-items: center; gap: 8px;
    height: 38px; padding: 0 18px; border-radius: 10px;
    font-size: 13.5px; font-weight: 600; color: var(--text-muted); text-decoration: none;
    transition: background .15s, color .15s, box-shadow .15s;
}
.pf-seg a:hover { color: var(--text); background: var(--surface-2); }
.pf-seg a.active { background: var(--red); color: #fff; box-shadow: 0 6px 14px -6px rgba(220,53,69,.7); }
.pf-seg a i { font-size: 12px; }

/* ---------- Bento grid & cards ---------- */
.pf-bento { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: var(--pf-gap); }
.pf-span-12 { grid-column: span 12; }
.pf-span-7  { grid-column: span 7; }
.pf-span-5  { grid-column: span 5; }
.pf-rows-2  { grid-row: span 2; }

.pf-card {
    display: flex; flex-direction: column; min-width: 0;
    background: var(--surface); border: 1px solid var(--border); border-radius: 20px;
    box-shadow: 0 1px 2px rgba(16,24,40,.04);
    overflow: hidden; transition: border-color .2s, box-shadow .2s;
}
.pf-card.dirty { border-color: var(--warning, #fd7e14); box-shadow: 0 0 0 3px rgba(253,126,20,.12); }
.pf-card-head { display: flex; align-items: center; gap: 12px; padding: 20px 22px 0; }
.pf-card-title { font-size: 15px; font-weight: 700; color: var(--text); margin: 0; line-height: 1.3; }
.pf-card-sub { font-size: 12.5px; color: var(--text-muted); margin-top: 1px; }
.pf-card-body { padding: 20px 22px 22px; flex: 1; }

.pf-ico {
    width: 38px; height: 38px; border-radius: 11px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center; font-size: 15px;
}
.pf-ico.red    { background: var(--red-soft); color: var(--red); }
.pf-ico.blue   { background: rgba(59,130,246,.12);  color: #3b82f6; }
.pf-ico.green  { background: rgba(34,197,94,.12);   color: #16a34a; }
.pf-ico.amber  { background: rgba(245,158,11,.14);  color: #d97706; }
.pf-ico.purple { background: rgba(139,92,246,.13);  color: #7c3aed; }

.pf-savebar {
    display: flex; align-items: center; gap: 8px; flex-wrap: wrap;
    padding: 12px 22px; border-top: 1px solid var(--border);
    background: var(--warning-soft, #fff8f0);
    animation: pf-rise .18s ease;
}
.pf-savebar[hidden] { display: none; }
.pf-savebar-txt { margin-right: auto; display: inline-flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: var(--text); }
.pf-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--warning, #fd7e14); box-shadow: 0 0 0 3px rgba(253,126,20,.2); }
@keyframes pf-rise { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }

/* ---------- Form fields ---------- */
.pf-grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 18px 16px; }
.pf-field-label, .pf-field label.pf-lbl {
    display: block; font-size: 12.5px; font-weight: 600; color: var(--text); margin-bottom: 8px;
}
.pf-input {
    width: 100%; height: 44px; padding: 0 14px;
    background: var(--surface); color: var(--text);
    border: 1px solid var(--border); border-radius: 12px;
    font-family: inherit; font-size: 14px;
    outline: none; transition: border-color .15s, box-shadow .15s, background .15s;
}
.pf-input:hover { border-color: var(--border-strong, #d0d0d8); }
.pf-input:focus { border-color: var(--red); box-shadow: 0 0 0 3px rgba(220,53,69,.12); }
.pf-input[readonly] { background: var(--surface-2); color: var(--text-muted); cursor: default; }
.pf-input[readonly]:hover, .pf-input[readonly]:focus { border-color: var(--border); box-shadow: none; }
input[type=number].pf-input { -moz-appearance: textfield; }
input[type=number].pf-input::-webkit-inner-spin-button,
input[type=number].pf-input::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
.pf-affix { position: relative; }
.pf-affix .pf-input { padding-right: 46px; }
.pf-affix-end {
    position: absolute; right: 14px; top: 50%; transform: translateY(-50%);
    font-size: 12.5px; font-weight: 600; color: var(--text-muted); pointer-events: none;
}
.pf-affix-btn {
    position: absolute; right: 6px; top: 50%; transform: translateY(-50%);
    width: 34px; height: 34px; border-radius: 9px; border: none; background: none;
    color: var(--text-muted); cursor: pointer;
}
.pf-affix-btn:hover { color: var(--text); background: var(--surface-2); }
.pf-sublabel {
    grid-column: 1 / -1; display: flex; align-items: center; gap: 8px;
    font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted);
    padding-top: 16px; margin-top: 2px; border-top: 1px dashed var(--border);
}
.pf-sublabel i { color: var(--red); font-size: 11px; }
.pf-field-wide { grid-column: 1 / -1; }
.pf-opt { font-weight: 500; color: var(--text-muted); }
select.pf-input { padding-right: 34px; }
.pf-hint { font-size: 12px; color: var(--text-muted); margin-top: 8px; }
.pf-card-body.col { display: flex; flex-direction: column; }
.pf-foot-tip {
    margin-top: auto; padding: 11px 14px; border-radius: 12px;
    display: flex; align-items: center; gap: 10px;
    background: var(--surface-2); font-size: 12.5px; color: var(--text-muted);
}
.pf-foot-tip i { color: var(--text-muted); }
.pf-card-body.col > .pf-grid2 { margin-bottom: 20px; }

/* ---------- Buttons ---------- */
.pf-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    height: 40px; padding: 0 18px; border-radius: 11px;
    font-family: inherit; font-size: 13.5px; font-weight: 600; line-height: 1; white-space: nowrap;
    cursor: pointer; border: 1px solid transparent; text-decoration: none;
    transition: background .15s, border-color .15s, color .15s, transform .15s, box-shadow .15s;
}
.pf-btn-primary { background: var(--red); color: #fff; box-shadow: 0 6px 14px -8px rgba(220,53,69,.8); }
.pf-btn-primary:hover:not(:disabled) { background: var(--red-dark); transform: translateY(-1px); }
.pf-btn-outline { background: var(--surface); color: var(--text); border-color: var(--border); }
.pf-btn-outline:hover:not(:disabled) { border-color: var(--red); color: var(--red); }
.pf-btn-ghost { background: transparent; color: var(--text-muted); }
.pf-btn-ghost:hover { color: var(--text); background: rgba(0,0,0,.05); }
.pf-btn-light { background: #fff; color: var(--red); }
.pf-btn-light:hover { background: #fff5f5; }
.pf-btn-glass { background: rgba(255,255,255,.14); color: #fff; border-color: rgba(255,255,255,.35); }
.pf-btn-glass:hover { background: rgba(255,255,255,.24); }
.pf-btn-sm { height: 32px; padding: 0 12px; font-size: 12.5px; border-radius: 9px; }
.pf-btn-block { width: 100%; height: 46px; font-size: 14px; }
.pf-btn:disabled { opacity: .55; cursor: not-allowed; }
.pf-link { background: none; border: none; padding: 0; font: inherit; font-size: 12.5px; font-weight: 600; color: var(--red); cursor: pointer; }
.pf-link:hover { text-decoration: underline; }
.pf-link:disabled { opacity: .5; cursor: not-allowed; text-decoration: none; }

/* ---------- BMI gauge ---------- */
.pf-gauge { position: relative; width: 100%; max-width: 250px; margin: 0 auto; }
.pf-gauge svg { display: block; width: 100%; height: auto; overflow: visible; }
.pf-gauge .seg { fill: none; stroke-width: 14; }
.pf-gauge .dot { fill: var(--surface); stroke: var(--text); stroke-width: 4; transition: cx .3s ease, cy .3s ease; }
.pf-gauge .dot[hidden] { display: none; }
.pf-gauge-center { position: absolute; left: 0; right: 0; bottom: 0; text-align: center; }
.pf-gauge-v { font-size: 34px; font-weight: 800; color: var(--text); line-height: 1; letter-spacing: -1px; }
.pf-gauge-l { font-size: 11px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: var(--text-muted); margin-top: 4px; }
.pf-gauge-foot { display: flex; flex-direction: column; align-items: center; gap: 10px; margin: 12px 0 20px; }
.pf-bmi-chip { padding: 5px 14px; border-radius: 30px; font-size: 12px; font-weight: 700; }
.pf-bmi-chip[hidden] { display: none; }
.pf-bmi-chip.info    { background: rgba(59,130,246,.12);  color: #3b82f6; }
.pf-bmi-chip.success { background: rgba(34,197,94,.13);   color: #16a34a; }
.pf-bmi-chip.warning { background: rgba(245,158,11,.15);  color: #d97706; }
.pf-bmi-chip.danger  { background: var(--red-soft); color: var(--red); }
.pf-bmi-empty { font-size: 12.5px; color: var(--text-muted); }
.pf-legend { display: flex; flex-wrap: wrap; justify-content: center; gap: 4px 14px; font-size: 11.5px; color: var(--text-muted); }
.pf-legend span { display: inline-flex; align-items: center; gap: 6px; }
.pf-legend i { width: 8px; height: 8px; border-radius: 50%; display: inline-block; }

/* ---------- Choice controls (radios styled as tiles / pills) ---------- */
.pf-choice { position: relative; display: block; cursor: pointer; }
.pf-choice input { position: absolute; opacity: 0; width: 1px; height: 1px; pointer-events: none; }
.pf-choice input:focus-visible + * { outline: 2px solid var(--red); outline-offset: 2px; }

.pf-goals { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; }
.pf-goal {
    position: relative; height: 100%;
    display: flex; flex-direction: column; align-items: flex-start; gap: 2px;
    padding: 16px; border-radius: 16px;
    border: 1.5px solid var(--border); background: var(--surface);
    transition: border-color .15s, background .15s, transform .15s, box-shadow .15s;
}
.pf-choice:hover .pf-goal { border-color: var(--border-strong, #d0d0d8); transform: translateY(-1px); }
.pf-goal-ico {
    width: 40px; height: 40px; border-radius: 12px; margin-bottom: 10px;
    display: flex; align-items: center; justify-content: center; font-size: 16px;
    background: var(--surface-2); color: var(--text-muted);
    transition: background .15s, color .15s;
}
.pf-goal-name { font-size: 13.5px; font-weight: 700; color: var(--text); }
.pf-goal-desc { font-size: 12px; color: var(--text-muted); }
.pf-goal-check { position: absolute; top: 12px; right: 12px; font-size: 16px; color: var(--red); opacity: 0; transform: scale(.6); transition: opacity .15s, transform .15s; }
.pf-choice input:checked + .pf-goal { border-color: var(--red); background: var(--red-soft); box-shadow: 0 8px 18px -12px rgba(220,53,69,.7); }
.pf-choice input:checked + .pf-goal .pf-goal-ico { background: var(--red); color: #fff; }
.pf-choice input:checked + .pf-goal .pf-goal-check { opacity: 1; transform: none; }

/* Each group keeps its natural width; when the three don't fit on one
   line (e.g. 1366px laptops) a whole group wraps, never a single pill. */
.pf-prefs {
    display: flex; flex-wrap: wrap; justify-content: flex-start; gap: 22px 48px;
    margin-top: 22px; padding-top: 20px; border-top: 1px dashed var(--border);
}
.pf-prefs > div { min-width: 0; }

.pf-segctl { display: flex; padding: 4px; gap: 4px; border-radius: 12px; background: var(--surface-2); }
.pf-segctl .pf-choice { flex: 1; }
.pf-segctl span.opt {
    height: 38px; border-radius: 9px; padding: 0 10px;
    display: flex; align-items: center; justify-content: center; gap: 8px;
    font-size: 13px; font-weight: 600; color: var(--text-muted); white-space: nowrap;
    transition: background .15s, color .15s, box-shadow .15s;
}
.pf-segctl .pf-choice:hover span.opt { color: var(--text); }
.pf-segctl input:checked + span.opt { background: var(--surface); color: var(--red); box-shadow: 0 1px 3px rgba(0,0,0,.1); }
.pf-bars { display: inline-flex; align-items: flex-end; gap: 2px; height: 12px; }
.pf-bars b { width: 3px; border-radius: 1px; background: currentColor; opacity: .25; }
.pf-bars b:nth-child(1) { height: 5px; } .pf-bars b:nth-child(2) { height: 8px; } .pf-bars b:nth-child(3) { height: 12px; }
.pf-bars.l1 b:nth-child(-n+1), .pf-bars.l2 b:nth-child(-n+2), .pf-bars.l3 b { opacity: 1; }

.pf-dots, .pf-pills { display: flex; gap: 8px; }
.pf-dots span.opt {
    width: 40px; height: 40px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    border: 1.5px solid var(--border); background: var(--surface);
    font-size: 14px; font-weight: 700; color: var(--text);
    transition: background .15s, border-color .15s, color .15s;
}
.pf-pills span.opt {
    height: 40px; padding: 0 13px; border-radius: 30px;
    display: flex; align-items: center; gap: 3px;
    border: 1.5px solid var(--border); background: var(--surface);
    font-size: 13.5px; font-weight: 700; color: var(--text);
    transition: background .15s, border-color .15s, color .15s;
}
.pf-pills span.opt small { font-size: 11px; font-weight: 600; color: var(--text-muted); }
.pf-dots .pf-choice:hover span.opt, .pf-pills .pf-choice:hover span.opt { border-color: var(--border-strong, #d0d0d8); }
.pf-dots input:checked + span.opt, .pf-pills input:checked + span.opt { background: var(--red); border-color: var(--red); color: #fff; }
.pf-pills input:checked + span.opt small { color: rgba(255,255,255,.8); }

/* ---------- Strength lifts ---------- */
.pf-lifts { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; }
.pf-lift { padding: 18px; border-radius: 16px; background: var(--surface-2); }
.pf-lift-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.pf-lift-name { font-size: 13px; font-weight: 600; color: var(--text); }
.pf-lift-date { font-size: 11.5px; color: var(--text-muted); white-space: nowrap; }
.pf-lift-val { font-size: 28px; font-weight: 800; color: var(--text); margin-top: 8px; letter-spacing: -.5px; line-height: 1.1; }
.pf-lift-val small { font-size: 13px; font-weight: 600; color: var(--text-muted); margin-left: 3px; letter-spacing: 0; }
.pf-lift-bar { height: 6px; border-radius: 6px; background: var(--border); overflow: hidden; margin-top: 12px; }
.pf-lift-bar i { display: block; height: 100%; border-radius: 6px; background: linear-gradient(90deg, #f59e0b, var(--red)); }

/* ---------- Digital member card ---------- */
.pf-mcard {
    position: relative; overflow: hidden; isolation: isolate;
    aspect-ratio: 1.586; min-height: 210px;
    border-radius: 20px; padding: 22px 24px; color: #fff;
    display: flex; flex-direction: column;
    background:
        radial-gradient(120% 90% at 100% 0%, rgba(220,53,69,.55) 0, transparent 55%),
        radial-gradient(90% 80% at 0% 100%, rgba(220,53,69,.22) 0, transparent 60%),
        linear-gradient(135deg, #23262c 0%, #111316 100%);
    box-shadow: 0 22px 40px -22px rgba(0,0,0,.7), inset 0 1px 0 rgba(255,255,255,.08);
}
.pf-mcard::before {
    content: ''; position: absolute; inset: 0; z-index: -1; pointer-events: none;
    background: repeating-linear-gradient(115deg, rgba(255,255,255,.035) 0 2px, transparent 2px 14px);
}
.pf-mcard.muted {
    background:
        radial-gradient(120% 90% at 100% 0%, rgba(148,163,184,.28) 0, transparent 55%),
        linear-gradient(135deg, #2a2d33 0%, #16181c 100%);
}
.pf-mcard.muted .pf-mcard-logo { filter: grayscale(1) brightness(1.4); opacity: .7; }
.pf-mcard-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
.pf-mcard-logo { height: 38px; width: auto; display: block; }
.pf-mcard-status {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 5px 11px; border-radius: 30px;
    font-size: 10.5px; font-weight: 800; letter-spacing: .1em; text-transform: uppercase;
    border: 1px solid transparent;
}
.pf-mcard-status::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.pf-mcard-status.success { background: rgba(34,197,94,.16);  color: #4ade80; border-color: rgba(74,222,128,.35); }
.pf-mcard-status.warning { background: rgba(245,158,11,.16); color: #fbbf24; border-color: rgba(251,191,36,.35); }
.pf-mcard-status.info    { background: rgba(59,130,246,.16); color: #93c5fd; border-color: rgba(147,197,253,.35); }
.pf-mcard-status.danger  { background: rgba(239,68,68,.18);  color: #fca5a5; border-color: rgba(252,165,165,.35); }
.pf-mcard-chiprow { display: flex; align-items: center; gap: 12px; margin-top: 16px; }
.pf-mcard-chip {
    width: 44px; height: 33px; border-radius: 7px; position: relative;
    background: linear-gradient(135deg, #f1d58a 0%, #c9a24a 55%, #a88332 100%);
    box-shadow: inset 0 0 0 1px rgba(0,0,0,.25);
}
.pf-mcard-chip::before {
    content: ''; position: absolute; inset: 7px 9px; border-radius: 3px;
    border: 1px solid rgba(0,0,0,.28); border-left: none; border-right: none;
}
.pf-mcard-chip::after { content: ''; position: absolute; top: 5px; bottom: 5px; left: 50%; border-left: 1px solid rgba(0,0,0,.28); }
.pf-mcard-nfc { font-size: 18px; opacity: .65; transform: rotate(90deg); }
.pf-mcard-plan { margin-top: auto; font-size: 21px; font-weight: 800; letter-spacing: -.3px; line-height: 1.2; }
.pf-mcard-num { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-size: 13px; letter-spacing: .14em; opacity: .75; margin-top: 4px; }
.pf-mcard-foot { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; margin-top: 14px; }
.pf-mcard-k { font-size: 9.5px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; opacity: .55; }
.pf-mcard-v { font-size: 13.5px; font-weight: 600; margin-top: 3px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pf-mcard-foot > div:last-child { text-align: right; }

.pf-mstats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-top: 18px; }
.pf-mstat { padding: 12px 14px; border-radius: 14px; background: var(--surface-2); min-width: 0; }
.pf-mstat-k { font-size: 11px; font-weight: 600; color: var(--text-muted); }
.pf-mstat-v { font-size: 14px; font-weight: 700; color: var(--text); margin-top: 4px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pf-mstat-v.bad { color: var(--red); }
.pf-usage { margin-top: 16px; }
.pf-usage-bar { height: 8px; background: var(--surface-2); border-radius: 10px; overflow: hidden; }
.pf-usage-fill { height: 100%; border-radius: 10px; }
.pf-usage-fill.green  { background: linear-gradient(90deg, #22c55e, #16a34a); }
.pf-usage-fill.yellow { background: linear-gradient(90deg, #fbbf24, #f59e0b); }
.pf-usage-fill.red    { background: linear-gradient(90deg, #f87171, var(--red)); }
.pf-usage-meta { display: flex; justify-content: space-between; font-size: 12px; color: var(--text-muted); margin-top: 8px; }
.pf-usage-meta strong { color: var(--text); }
.pf-cta { margin-top: 18px; }
.pf-docs { margin-top: 18px; padding-top: 14px; border-top: 1px dashed var(--border); display: grid; gap: 8px; }
.pf-docs-title { display: flex; align-items: center; gap: 8px; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); }
.pf-docs-title i { color: var(--red); }
.pf-doc {
    display: flex; align-items: center; gap: 10px; padding: 10px 12px;
    border: 1px solid var(--border); border-radius: 12px; background: var(--surface);
    color: var(--text); text-decoration: none; font-size: 13.5px; font-weight: 600;
    transition: border-color .15s, background .15s;
}
.pf-doc:hover, .pf-doc:focus-visible { border-color: var(--red); background: var(--surface-2); color: var(--text); }
.pf-doc-ic { color: var(--red); }
.pf-doc-dl { margin-left: auto; color: var(--text-muted); font-size: 12px; }
.pf-note {
    margin-top: 18px; padding: 12px 14px; border-radius: 12px;
    background: var(--surface-2); font-size: 13px; color: var(--text-muted);
    display: flex; gap: 10px; align-items: flex-start;
}

/* ---------- Detail list ---------- */
.pf-list { margin: 0; padding: 10px 12px 14px; }
.pf-li {
    display: grid; grid-template-columns: 38px minmax(0, 1fr) auto; align-items: center; gap: 14px;
    padding: 10px; border-radius: 14px; transition: background .15s;
}
.pf-li:hover { background: var(--surface-2); }
.pf-li-ico {
    width: 38px; height: 38px; border-radius: 11px;
    display: flex; align-items: center; justify-content: center;
    background: var(--surface-2); color: var(--text-muted); font-size: 13px;
    transition: background .15s;
}
.pf-li:hover .pf-li-ico { background: var(--surface); }
.pf-li-main { display: grid; grid-template-columns: 150px minmax(0, 1fr); align-items: center; gap: 12px; min-width: 0; }
.pf-li dt { font-size: 13px; font-weight: 500; color: var(--text-muted); }
.pf-li dd { margin: 0; font-size: 13.5px; font-weight: 600; color: var(--text); overflow-wrap: anywhere; }
.pf-li dd.muted { color: var(--text-muted); font-weight: 500; }
.pf-li-act { font-size: 12px; color: var(--text-muted); padding-right: 4px; }

/* ---------- Password ---------- */
.pf-pw-step[hidden] { display: none; }
.pf-setting { display: flex; align-items: center; gap: 16px; }
.pf-setting-txt { flex: 1; min-width: 0; }
.pf-setting-title { font-size: 14px; font-weight: 700; color: var(--text); }
.pf-setting-sub { font-size: 12.5px; color: var(--text-muted); margin-top: 2px; line-height: 1.5; }
.pf-pw-dots { font-size: 18px; letter-spacing: 3px; color: var(--text-muted); line-height: 1; margin-top: 4px; }
.pf-code { max-width: 240px; height: 52px; letter-spacing: .45em; font-size: 20px; font-weight: 700; text-align: center; }
.pf-actions { display: flex; align-items: center; gap: 8px; margin-top: 18px; }
.pf-actions .pf-link, .pf-actions .pf-pw-verified { margin: 0 auto 0 0; }
.pf-pw-verified i { color: #16a34a; }
.pf-input.invalid { border-color: var(--red); }
.pf-pw-msg { display: flex; align-items: flex-start; gap: 7px; margin-top: 10px; font-size: 12.5px; font-weight: 600; color: var(--red); line-height: 1.45; }
.pf-pw-msg i { margin-top: 2px; }
.pf-pw-msg[hidden] { display: none; }
/* Strength meter: data-level 0–4 lights that many bars */
.pf-pw-meter { display: flex; align-items: center; gap: 10px; margin-top: 10px; min-height: 16px; }
.pf-pw-bars { flex: 1; display: grid; grid-template-columns: repeat(4, 1fr); gap: 4px; }
.pf-pw-bars span { height: 4px; border-radius: 4px; background: var(--border); transition: background .2s; }
.pf-pw-meter[data-level="1"] .pf-pw-bars span:nth-child(-n+1) { background: #dc3545; }
.pf-pw-meter[data-level="2"] .pf-pw-bars span:nth-child(-n+2) { background: #f59f00; }
.pf-pw-meter[data-level="3"] .pf-pw-bars span:nth-child(-n+3) { background: #65a30d; }
.pf-pw-meter[data-level="4"] .pf-pw-bars span { background: #16a34a; }
.pf-pw-meter-lbl { min-width: 46px; text-align: right; font-size: 11.5px; font-weight: 700; color: var(--text-muted); }
.pf-pw-meter[data-level="1"] .pf-pw-meter-lbl { color: #dc3545; }
.pf-pw-meter[data-level="2"] .pf-pw-meter-lbl { color: #d97706; }
.pf-pw-meter[data-level="3"] .pf-pw-meter-lbl { color: #65a30d; }
.pf-pw-meter[data-level="4"] .pf-pw-meter-lbl { color: #16a34a; }
.pf-pw-match { margin-top: 10px; font-size: 12px; font-weight: 600; display: flex; align-items: center; gap: 6px; }
.pf-pw-match[hidden] { display: none; }
.pf-pw-match.ok { color: #16a34a; }
.pf-pw-match.bad { color: var(--text-muted); }
/* Requirement chips tick green as they're met */
.pf-pw-rules { list-style: none; margin: 16px 0 0; padding: 0; display: flex; flex-wrap: wrap; gap: 6px 8px; }
.pf-pw-rules li {
    display: inline-flex; align-items: center; gap: 7px; padding: 6px 11px; border-radius: 30px;
    font-size: 12px; font-weight: 600; color: var(--text-muted); background: var(--surface-2);
    transition: color .15s, background .15s;
}
.pf-pw-rules li i { font-size: 7px; opacity: .55; }
.pf-pw-rules li.ok { color: #16a34a; background: rgba(22,163,74,.12); }
.pf-pw-rules li.ok i { font-size: 11px; opacity: 1; }
.pf-pw-rules li.ok i::before { content: "\f00c"; }

/* ---------- Personal training chips (PT sessions left / old plan with a trainer) ---------- */
.pf-gchip.gold, .pf-tier-badge {
    background: linear-gradient(135deg, #f7dc8f 0%, #d4a843 100%); color: #4a3200;
    border-color: rgba(255,255,255,.55);
}
.pf-tier-badge {
    display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0;
    padding: 5px 12px; border-radius: 30px; font-size: 11.5px; font-weight: 700;
    box-shadow: 0 6px 14px -8px rgba(212,168,67,.9);
}
.pf-card-head-end { margin-left: auto; }
.pf-btn-gold { background: linear-gradient(135deg, #f7dc8f 0%, #d4a843 100%); color: #3d2900; box-shadow: 0 8px 18px -10px rgba(212,168,67,.95); }
.pf-btn-gold:hover:not(:disabled) { filter: brightness(1.05); transform: translateY(-1px); }

/* My plan: contract month by month / paid-in-full term */
.pf-plan-badge {
    display: inline-flex; align-items: center; flex-shrink: 0; padding: 5px 12px; border-radius: 30px;
    font-size: 11.5px; font-weight: 700; background: rgba(22,163,74,.12); color: #15803d;
}
.pf-plan-badge.monthly { background: rgba(37,99,235,.12); color: #1d4ed8; }
[data-theme="dark"] .pf-plan-badge { background: rgba(34,197,94,.16); color: #4ade80; }
[data-theme="dark"] .pf-plan-badge.monthly { background: rgba(96,165,250,.16); color: #93c5fd; }
.pf-plan-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; }
.pf-plan-name { font-size: 17px; font-weight: 800; color: var(--text); letter-spacing: -.2px; }
.pf-plan-term { font-size: 12.5px; color: var(--text-muted); margin-top: 2px; }
.pf-plan-price { text-align: right; flex-shrink: 0; }
.pf-plan-price b { display: block; font-size: 22px; font-weight: 800; color: var(--text); letter-spacing: -.4px; line-height: 1.1; }
.pf-plan-price small { font-size: 12px; font-weight: 600; color: var(--text-muted); }
.pf-ctr { list-style: none; margin: 18px 0 0; padding: 0; display: grid; grid-template-columns: repeat(var(--n, 6), minmax(0, 1fr)); gap: 6px; }
.pf-ctr li { min-width: 0; text-align: center; }
.pf-ctr-bar { display: block; height: 10px; border-radius: 6px; background: var(--surface-2); border: 1px solid var(--border); }
.pf-ctr li.paid .pf-ctr-bar { background: #16a34a; border-color: #16a34a; }
.pf-ctr li.now .pf-ctr-bar { box-shadow: 0 0 0 2px var(--surface), 0 0 0 4px var(--red, #dc3545); }
.pf-ctr li small { display: block; margin-top: 6px; font-size: 11px; font-weight: 600; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pf-ctr li.now small { color: var(--text); font-weight: 800; }
.pf-ctr-legend { display: flex; flex-wrap: wrap; gap: 6px 14px; margin-top: 10px; font-size: 11.5px; color: var(--text-muted); }
.pf-ctr-legend span { display: inline-flex; align-items: center; gap: 6px; }
.pf-ctr-legend i { width: 10px; height: 10px; border-radius: 3px; background: var(--surface-2); border: 1px solid var(--border); }
.pf-ctr-legend i.paid { background: #16a34a; border-color: #16a34a; }
.pf-ctr-legend i.now { background: var(--surface); border: 2px solid var(--red, #dc3545); }
.pf-term { margin-top: 18px; }
.pf-term-bar { height: 10px; border-radius: 6px; background: var(--surface-2); overflow: hidden; }
.pf-term-bar span { display: block; height: 100%; border-radius: 6px; background: linear-gradient(90deg, #16a34a, #22c55e); }
.pf-term-meta { display: flex; justify-content: space-between; gap: 10px; margin-top: 8px; font-size: 12px; font-weight: 600; color: var(--text-muted); }
.pf-plan-facts { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-top: 16px; }
.pf-plan-facts > div { padding: 10px 12px; border-radius: 12px; background: var(--surface-2); min-width: 0; }
.pf-plan-facts span { display: block; font-size: 11px; font-weight: 600; color: var(--text-muted); }
.pf-plan-facts b { display: block; margin-top: 3px; font-size: 13.5px; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
#pfPlanCard .pf-note, #pfPtCard .pf-note { margin-top: 14px; }
.pf-note.ok i { color: #16a34a; }
.pf-plan-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; margin-top: 16px; }

/* Personal training: sessions left */
.pf-pt-num { display: flex; align-items: baseline; gap: 8px; }
.pf-pt-num b { font-size: 34px; font-weight: 800; color: var(--text); letter-spacing: -.8px; line-height: 1; }
.pf-pt-num span { font-size: 13px; font-weight: 600; color: var(--text-muted); }
.pf-pt-bar { height: 10px; margin-top: 12px; border-radius: 6px; background: var(--surface-2); overflow: hidden; }
.pf-pt-bar span { display: block; height: 100%; border-radius: 6px; background: linear-gradient(90deg, #d4a843, #f7dc8f); }
.pf-pt-meta { display: flex; flex-wrap: wrap; gap: 4px 14px; margin-top: 8px; font-size: 12px; font-weight: 600; color: var(--text-muted); }
.pf-pt-with { display: flex; align-items: center; gap: 8px; margin-top: 14px; font-size: 13px; color: var(--text-muted); }
.pf-pt-with i { color: #d4a843; }
.pf-pt-with b { color: var(--text); }
.pf-pt-pitch { margin: 0; font-size: 13px; line-height: 1.5; color: var(--text-muted); }
.pf-pt-prices { list-style: none; margin: 12px 0 0; padding: 0; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
.pf-pt-prices li { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; padding: 9px 12px; border-radius: 12px; border: 1px solid var(--border); font-size: 12.5px; color: var(--text-muted); }
.pf-pt-prices b { font-size: 14px; color: var(--text); }
@media (max-width: 760px) {
    .pf-plan-facts { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
    .pf-plan-facts > div:last-child { grid-column: 1 / -1; }
    .pf-ctr li small { font-size: 10px; }
}
/* My trainer (PT sessions or an old Premium plan) */
.pf-trainer { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr) minmax(0, 1fr) auto; align-items: center; gap: 16px; }
.pf-tr-who { display: flex; align-items: center; gap: 14px; min-width: 0; }
.pf-tr-avatar {
    width: 58px; height: 58px; border-radius: 50%; overflow: hidden; flex-shrink: 0;
    background: linear-gradient(135deg, var(--red), var(--red-light, #ff6b7a)); color: #fff;
    display: flex; align-items: center; justify-content: center; font-size: 19px; font-weight: 800;
    box-shadow: 0 0 0 3px var(--surface), 0 0 0 5px #d4a843;
}
.pf-tr-avatar img { width: 100%; height: 100%; object-fit: cover; }
.pf-tr-name { font-size: 16px; font-weight: 700; color: var(--text); }
.pf-tr-sub { font-size: 12.5px; color: var(--text-muted); margin-top: 2px; }
.pf-tr-fact { padding: 12px 14px; border-radius: 14px; background: var(--surface-2); min-width: 0; }
.pf-tr-fact-k { font-size: 11px; font-weight: 600; color: var(--text-muted); display: flex; align-items: center; gap: 6px; }
.pf-tr-fact-v { font-size: 14px; font-weight: 700; color: var(--text); margin-top: 4px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pf-tr-fact-v.muted { color: var(--text-muted); font-weight: 600; }
.pf-tr-actions { display: flex; gap: 8px; }
.pf-tr-empty { display: flex; align-items: center; gap: 14px; }
.pf-tr-empty .pf-ico { width: 46px; height: 46px; }

/* Account: what's included */
.pf-perks { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.pf-perk { display: flex; align-items: center; gap: 12px; padding: 14px; border-radius: 14px; border: 1px solid var(--border); min-width: 0; }
.pf-perk-ico {
    width: 38px; height: 38px; border-radius: 11px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center; font-size: 14px;
    background: rgba(34,197,94,.12); color: #16a34a;
}
.pf-perk-txt { min-width: 0; }
.pf-perk-name { font-size: 13.5px; font-weight: 700; color: var(--text); }
.pf-perk-val { font-size: 12px; color: var(--text-muted); margin-top: 1px; }
.pf-perk-state { margin-left: auto; font-size: 15px; color: #16a34a; }
.pf-perk.locked { background: var(--surface-2); border-style: dashed; }
.pf-perk.locked .pf-perk-ico { background: var(--surface); color: var(--text-muted); }
.pf-perk.locked .pf-perk-name { color: var(--text-muted); }
.pf-perk.locked .pf-perk-state { color: var(--text-muted); font-size: 13px; }

/* Member card of someone with personal training: gold edge + PT tag */
.pf-mcard.premium { box-shadow: 0 22px 40px -22px rgba(0,0,0,.7), inset 0 0 0 1px rgba(233,196,106,.5); }
.pf-mcard-tier {
    display: inline-flex; align-items: center; gap: 5px; vertical-align: middle; margin-left: 8px;
    padding: 3px 8px; border-radius: 6px; font-size: 9.5px; font-weight: 800; letter-spacing: .12em;
    background: linear-gradient(135deg, #f7dc8f 0%, #d4a843 100%); color: #4a3200;
}

@media (max-width: 1180px) {
    .pf-trainer { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
    .pf-tr-who, .pf-tr-actions { grid-column: 1 / -1; }
    .pf-perks { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 760px) {
    .pf-tr-actions .pf-btn { flex: 1; }
    .pf-perks { grid-template-columns: minmax(0, 1fr); }
}

/* ---------- Toasts ---------- */
.pf-toasts {
    position: fixed; top: 76px; right: 24px; z-index: 3000;
    display: flex; flex-direction: column; gap: 10px;
    width: min(380px, calc(100vw - 32px)); pointer-events: none;
}
.pf-toast {
    pointer-events: auto; display: flex; align-items: flex-start; gap: 10px;
    padding: 12px 14px; border-radius: 14px;
    background: var(--surface); color: var(--text); border: 1px solid var(--border);
    box-shadow: 0 12px 30px rgba(0,0,0,.15);
    font-size: 13.5px; line-height: 1.45;
    animation: pf-toast-in .22s ease; transition: opacity .2s, transform .2s;
}
.pf-toast > i { margin-top: 2px; font-size: 15px; }
.pf-toast.success > i { color: #16a34a; }
.pf-toast.error > i { color: var(--red); }
.pf-toast button { margin-left: auto; background: none; border: none; color: var(--text-muted); font-size: 18px; line-height: 1; cursor: pointer; padding: 0 2px; }
.pf-toast.out { opacity: 0; transform: translateX(12px); }
@keyframes pf-toast-in { from { opacity: 0; transform: translateX(12px); } to { opacity: 1; transform: none; } }

/* ---------- Responsive ---------- */
@media (max-width: 1180px) {
    .pf-span-7, .pf-span-5 { grid-column: span 12; }
    .pf-rows-2 { grid-row: auto; }
    .pf-mcard { max-width: 480px; }
}
@media (max-width: 760px) {
    /* Goals become compact full-width rows: icon · name/desc · check */
    .pf-goals { grid-template-columns: 1fr; gap: 8px; }
    .pf-goal {
        display: grid; grid-template-columns: 40px minmax(0, 1fr); column-gap: 12px; row-gap: 0;
        align-items: center; padding: 10px 40px 10px 10px; border-radius: 14px;
    }
    .pf-goal-ico { grid-row: 1 / span 2; margin-bottom: 0; }
    .pf-goal-check { top: 50%; right: 14px; transform: translateY(-50%) scale(.6); }
    .pf-choice input:checked + .pf-goal .pf-goal-check { transform: translateY(-50%); }
    .pf-prefs { flex-direction: column; }
}
@media (max-width: 600px) {
    .pf { --pf-gap: 14px; }
    .pf-hero { padding: 20px; border-radius: 18px; }
    .pf-hero-grid { gap: 16px; }
    .pf-avatar { width: 72px; height: 72px; }
    .pf-avatar-initials { font-size: 24px; }
    .pf-avatar-badge { width: 26px; height: 26px; font-size: 11px; }
    .pf-name { font-size: 20px; }
    .pf-meta { font-size: 12.5px; gap: 4px 14px; }
    .pf-toolbar { margin: 16px 0; }
    .pf-seg { display: flex; width: 100%; }
    .pf-seg a { flex: 1; justify-content: center; padding: 0 10px; }
    .pf-card { border-radius: 18px; }
    .pf-card-head { padding: 18px 18px 0; }
    .pf-card-body { padding: 18px; }
    .pf-savebar { padding: 12px 18px; }
    .pf-grid2 { grid-template-columns: 1fr; }
    .pf-prefs { gap: 20px; }
    .pf-segctl .pf-choice { min-width: 0; }
    .pf-segctl span.opt { padding: 0 4px; gap: 5px; font-size: 12.5px; }
    .pf-dots, .pf-pills { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 6px; }
    .pf-dots .pf-choice { display: flex; justify-content: center; }
    .pf-dots span.opt { width: 100%; max-width: 44px; height: auto; aspect-ratio: 1; }
    .pf-pills span.opt { padding: 0; justify-content: center; font-size: 13px; }
    .pf-mstats { grid-template-columns: 1fr 1fr; }
    .pf-mstats > :last-child { grid-column: 1 / -1; }
    .pf-mcard { padding: 18px 20px; }
    .pf-list { padding: 8px 8px 12px; }
    .pf-li-main { grid-template-columns: 1fr; gap: 1px; }
    .pf-setting { flex-wrap: wrap; }
    .pf-setting .pf-btn { width: 100%; }
    .pf-actions:has(.pf-pw-verified) { flex-wrap: wrap; }
    .pf-actions .pf-pw-verified { flex-basis: 100%; margin-bottom: 4px; }
    .pf-actions .pf-pw-verified ~ [data-pw-cancel] { margin-left: auto; }
}
</style>

<div class="pf" data-pf-section="<?= $section ?>">

    <div class="pf-toasts" id="pfToasts" aria-live="polite"></div>

    <!-- ================= HERO (shared) ================= -->
    <header class="pf-hero">
        <div class="pf-hero-grid">
            <button type="button" class="pf-avatar" id="pfAvatarBtn" title="Change photo" aria-label="Change profile photo">
                <div class="pf-avatar-img" id="pfAvatarImgWrap">
                    <?php if ($photoUrl): ?>
                        <img src="<?= h($photoUrl) ?>" alt="">
                    <?php else: ?>
                        <span class="pf-avatar-initials"><?= h($initials) ?></span>
                    <?php endif; ?>
                </div>
                <span class="pf-avatar-badge"><i class="fas fa-camera"></i></span>
            </button>
            <input type="file" id="photoInput" accept="image/jpeg,image/png" hidden>

            <div class="pf-id">
                <h1 class="pf-name"><?= h($member['first_name'] . ' ' . $member['last_name']) ?></h1>
                <div class="pf-chips">
                    <?php if ($pf_pt_left > 0): ?>
                        <span class="pf-gchip gold"><i class="fas fa-dumbbell"></i>PT · <?= $pf_pt_left ?> left</span>
                    <?php elseif ($is_premium): ?>
                        <span class="pf-gchip gold"><i class="fas fa-user-tie"></i>Personal trainer</span>
                    <?php endif; ?>
                    <span class="pf-gchip"><i class="fas fa-id-badge"></i><?= h($member['plan_name'] ?? 'No plan') ?></span>
                    <?php if (!empty($member['fitness_goal']) && isset($goals[$member['fitness_goal']])): ?>
                        <span class="pf-gchip" id="pfGoalChip"><i class="fas <?= $goals[$member['fitness_goal']][2] ?>"></i><?= h($goals[$member['fitness_goal']][0]) ?></span>
                    <?php endif; ?>
                </div>
                <div class="pf-meta">
                    <span><i class="fas fa-envelope"></i><?= h($member['email']) ?></span>
                    <span id="pfMetaPhone" <?= empty($member['contact_number']) ? 'hidden' : '' ?>><i class="fas fa-phone"></i><b style="font-weight:inherit"><?= h($member['contact_number']) ?></b></span>
                    <span><i class="fas fa-location-dot"></i><?= h($member['branch_name'] ?? 'Main Branch') ?></span>
                </div>
            </div>
        </div>

        <!-- Appears after picking a new photo -->
        <div class="pf-photo-bar" id="pfPhotoBar">
            <span class="pf-photo-bar-txt"><i class="fas fa-image"></i> New photo selected &middot; JPG or PNG, max 2 MB</span>
            <button type="button" class="pf-btn pf-btn-glass pf-btn-sm" id="pfPhotoCancel">Cancel</button>
            <button type="button" class="pf-btn pf-btn-light pf-btn-sm" id="pfPhotoSave">Save photo</button>
        </div>
    </header>

    <div class="pf-toolbar">
        <nav class="pf-seg" aria-label="Profile sections">
            <a href="profile.php" class="<?= $section === 'profile' ? 'active' : '' ?>" data-pf-go data-pf-title="My Profile" <?= $section === 'profile' ? 'aria-current="page"' : '' ?>>
                <i class="fas fa-user"></i>Profile
            </a>
            <a href="profile.php?section=account" class="<?= $section === 'account' ? 'active' : '' ?>" data-pf-go data-pf-title="Account Details" <?= $section === 'account' ? 'aria-current="page"' : '' ?>>
                <i class="fas fa-shield-halved"></i>Account Details
            </a>
        </nav>
    </div>

<?php if ($section === 'profile'): ?>
    <div class="pf-bento">

        <!-- ================= PERSONAL ================= -->
        <form class="pf-card pf-span-7" id="profileForm" novalidate>
            <?php echo csrf_field(); ?>
            <div class="pf-card-head">
                <div class="pf-ico blue"><i class="fas fa-address-card"></i></div>
                <div>
                    <h2 class="pf-card-title">Personal information</h2>
                    <div class="pf-card-sub">How the gym can reach you</div>
                </div>
            </div>
            <div class="pf-card-body col">
                <div class="pf-grid2">
                    <div class="pf-field">
                        <label class="pf-lbl" for="pf_full_name">Full name</label>
                        <div class="pf-affix">
                            <input type="text" id="pf_full_name" class="pf-input" value="<?= h($member['first_name'] . ' ' . $member['last_name']) ?>" readonly tabindex="-1">
                            <span class="pf-affix-end" title="Only the front desk can change your name"><i class="fas fa-lock"></i></span>
                        </div>
                    </div>
                    <div class="pf-field">
                        <label class="pf-lbl" for="contact_number">Mobile number</label>
                        <input type="tel" id="contact_number" name="contact_number" class="pf-input" value="<?= h($member['contact_number']) ?>" autocomplete="tel">
                    </div>
                    <div class="pf-field">
                        <label class="pf-lbl" for="pf_birthdate">Date of birth</label>
                        <div class="pf-affix">
                            <input type="text" id="pf_birthdate" class="pf-input" value="<?= !empty($member['birthdate']) ? h(date('F j, Y', strtotime($member['birthdate']))) : 'Not on file' ?>" readonly tabindex="-1">
                            <span class="pf-affix-end" title="Only the front desk can change your date of birth"><i class="fas fa-lock"></i></span>
                        </div>
                    </div>
                    <div class="pf-field">
                        <label class="pf-lbl" for="pf_gender">Gender <span class="pf-opt">(optional)</span></label>
                        <select id="pf_gender" name="gender" class="pf-input">
                            <option value="">Not given</option>
                            <?php foreach (JC_GENDER_OPTIONS as $g): ?><option value="<?= h($g) ?>"<?= ($member['gender'] ?? '') === $g ? ' selected' : '' ?>><?= h($g) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="pf-field pf-field-wide">
                        <label class="pf-lbl" for="pf_addressRegion">Home address</label>
                        <?= jcAddressField(['id' => 'pf_address', 'class' => 'pf-input', 'value' => $member['address'] ?? '']) ?>
                    </div>

                    <div class="pf-sublabel"><i class="fas fa-heart-pulse"></i>Emergency contact</div>
                    <div class="pf-field">
                        <label class="pf-lbl" for="emergency_contact">Name</label>
                        <input type="text" id="emergency_contact" name="emergency_contact" class="pf-input" value="<?= h($member['emergency_contact_name']) ?>" placeholder="Who should we call?">
                    </div>
                    <div class="pf-field">
                        <label class="pf-lbl" for="emergency_phone">Mobile number</label>
                        <input type="tel" id="emergency_phone" name="emergency_phone" class="pf-input" value="<?= h($member['emergency_contact_number']) ?>">
                    </div>
                </div>
                <div class="pf-foot-tip"><i class="fas fa-lock"></i>Your name, email and date of birth can only be changed at the front desk.</div>
            </div>
            <div class="pf-savebar" hidden>
                <span class="pf-savebar-txt"><span class="pf-dot"></span>Unsaved changes</span>
                <button type="button" class="pf-btn pf-btn-ghost pf-btn-sm" data-discard>Discard</button>
                <button type="submit" class="pf-btn pf-btn-primary pf-btn-sm">Save</button>
            </div>
        </form>

        <!-- ================= BODY METRICS ================= -->
        <form class="pf-card pf-span-5" id="bodyForm" novalidate>
            <?php echo csrf_field(); ?>
            <div class="pf-card-head">
                <div class="pf-ico green"><i class="fas fa-heart-pulse"></i></div>
                <div>
                    <h2 class="pf-card-title">Body metrics</h2>
                    <div class="pf-card-sub">BMI updates as you type</div>
                </div>
            </div>
            <div class="pf-card-body">
                <div class="pf-gauge" aria-hidden="true">
                    <svg viewBox="0 0 200 112">
                        <path class="seg" d="M20 100 A80 80 0 0 1 180 100" pathLength="100" stroke="#3b82f6" stroke-dasharray="13 100" stroke-dashoffset="0"/>
                        <path class="seg" d="M20 100 A80 80 0 0 1 180 100" pathLength="100" stroke="#22c55e" stroke-dasharray="25 100" stroke-dashoffset="-14"/>
                        <path class="seg" d="M20 100 A80 80 0 0 1 180 100" pathLength="100" stroke="#f59e0b" stroke-dasharray="19 100" stroke-dashoffset="-40"/>
                        <path class="seg" d="M20 100 A80 80 0 0 1 180 100" pathLength="100" stroke="#ef4444" stroke-dasharray="40 100" stroke-dashoffset="-60"/>
                        <circle class="dot" id="pfBmiDot" r="9" cx="<?= $bmi_dot[0] ?>" cy="<?= $bmi_dot[1] ?>" <?= $bmi ? '' : 'hidden' ?>/>
                    </svg>
                    <div class="pf-gauge-center">
                        <div class="pf-gauge-v" id="pfBmiVal"><?= $bmi ? number_format($bmi, 1) : '—' ?></div>
                        <div class="pf-gauge-l">BMI</div>
                    </div>
                </div>
                <div class="pf-gauge-foot">
                    <span class="pf-bmi-chip <?= h($bmi_color) ?>" id="pfBmiChip" <?= $bmi ? '' : 'hidden' ?>><?= h($bmi_status) ?></span>
                    <span class="pf-bmi-empty" id="pfBmiEmpty" <?= $bmi ? 'hidden' : '' ?>>Add your height and weight to see your BMI.</span>
                    <div class="pf-legend">
                        <span><i style="background:#3b82f6"></i>Under</span>
                        <span><i style="background:#22c55e"></i>Normal</span>
                        <span><i style="background:#f59e0b"></i>Over</span>
                        <span><i style="background:#ef4444"></i>Obese</span>
                    </div>
                </div>
                <!-- Height / weight with a unit switch (includes/body_units.php) — still posts cm / kg -->
                <div class="pf-grid2">
                    <div class="pf-field">
                        <?= jcBodyUnitField('height', $member['height'], ['input_class' => 'pf-input', 'label_class' => 'pf-lbl']) ?>
                    </div>
                    <div class="pf-field">
                        <?= jcBodyUnitField('weight', $member['weight'], ['input_class' => 'pf-input', 'label_class' => 'pf-lbl']) ?>
                    </div>
                </div>
            </div>
            <div class="pf-savebar" hidden>
                <span class="pf-savebar-txt"><span class="pf-dot"></span>Unsaved changes</span>
                <button type="button" class="pf-btn pf-btn-ghost pf-btn-sm" data-discard>Discard</button>
                <button type="submit" class="pf-btn pf-btn-primary pf-btn-sm">Save</button>
            </div>
        </form>

        <!-- ================= MY PLAN (contract month by month / paid-in-full term) ================= -->
        <div class="pf-card pf-span-7" id="pfPlanCard">
            <div class="pf-card-head">
                <div class="pf-ico red"><i class="fas fa-file-signature"></i></div>
                <div>
                    <h2 class="pf-card-title">My plan</h2>
                    <div class="pf-card-sub"><?= !$pf_track ? 'Your membership plan' : ($pf_track['kind'] === 'contract' ? 'Your contract, month by month' : 'Your membership term') ?></div>
                </div>
                <?php if ($pf_plan): ?>
                    <span class="pf-plan-badge pf-card-head-end <?= $pf_plan['billing'] === 'monthly' ? 'monthly' : '' ?>"><?= $pf_plan['billing'] === 'monthly' ? 'Monthly' : 'Paid in full' ?></span>
                <?php endif; ?>
            </div>
            <div class="pf-card-body">
            <?php if ($pf_track): $t = $pf_track; ?>
                <div class="pf-plan-top">
                    <div style="min-width:0">
                        <div class="pf-plan-name"><?= h($t['name']) ?></div>
                        <div class="pf-plan-term"><?= h($t['term']) ?></div>
                    </div>
                    <?php if ($t['kind'] === 'contract'): ?>
                        <div class="pf-plan-price"><b>₱<?= number_format($t['rate'], floor($t['rate']) == $t['rate'] ? 0 : 2) ?></b><small>/ month</small></div>
                    <?php elseif (!$t['old']): ?>
                        <div class="pf-plan-price"><b>₱<?= number_format($t['amount'], floor($t['amount']) == $t['amount'] ? 0 : 2) ?></b><small>paid once</small></div>
                    <?php endif; ?>
                </div>

                <?php if ($t['kind'] === 'contract'): ?>
                    <ol class="pf-ctr" style="--n:<?= count($t['segs']) ?>" aria-label="<?= $t['paid'] ?> of <?= $t['months'] ?> months paid">
                        <?php foreach ($t['segs'] as $i => $s): ?>
                            <li class="<?= $s['paid'] ? 'paid' : '' ?><?= $s['now'] ? ' now' : '' ?>" title="Month <?= $i + 1 ?> · <?= $s['paid'] ? 'paid' : 'to pay' ?>">
                                <span class="pf-ctr-bar"></span><small><?= h($s['label']) ?></small>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <div class="pf-ctr-legend" aria-hidden="true">
                        <span><i class="paid"></i>Paid</span><span><i class="now"></i>This month</span><span><i></i>To pay</span>
                    </div>
                    <div class="pf-plan-facts">
                        <div><span>Month</span><b><?= $t['ended'] ? 'Done' : $t['month_no'] . ' of ' . $t['months'] ?></b></div>
                        <div><span>Paid</span><b><?= $t['paid'] ?> of <?= $t['months'] ?></b></div>
                        <div><span><?= $t['ended'] ? 'Ended' : 'Runs until' ?></span><b><?= h(date('M j, Y', strtotime($t['end']))) ?></b></div>
                    </div>
                    <?php if ($t['locked']): ?>
                        <div class="pf-note"><i class="fas fa-calendar-day"></i><span>Next payment: <b>₱<?= number_format($t['rate'], 2) ?></b> for month <?= $t['paid'] + 1 ?><?= $t['paid_through'] ? ', due by <b>' . h(date('M j, Y', strtotime($t['paid_through']))) . '</b>' : '' ?>. You can switch plans once your contract ends.</span></div>
                    <?php elseif (!$t['ended']): ?>
                        <div class="pf-note ok"><i class="fas fa-circle-check"></i><span>All <?= $t['months'] ?> months are paid. When your contract ends you can choose any plan.</span></div>
                    <?php else: ?>
                        <div class="pf-note ok"><i class="fas fa-flag-checkered"></i><span>Your <?= $t['months'] ?>-month contract is complete. Choose any plan when you renew.</span></div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="pf-term">
                        <div class="pf-term-bar"><span style="width:<?= $t['pct'] ?>%"></span></div>
                        <div class="pf-term-meta"><span><?= $t['ended'] ? 'Term ended' : 'Day ' . $t['day'] . ' of ' . $t['days'] ?></span><span><?= $t['pct'] ?>% used</span></div>
                    </div>
                    <div class="pf-plan-facts">
                        <div><span>Started</span><b><?= h(date('M j, Y', strtotime($t['start']))) ?></b></div>
                        <div><span>Length</span><b><?= $t['months'] ?> month<?= $t['months'] === 1 ? '' : 's' ?><?= $t['bonus'] > 0 ? ' (' . $t['bonus'] . ' free)' : '' ?></b></div>
                        <div><span><?= $t['ended'] ? 'Ended' : 'Ends' ?></span><b><?= h(date('M j, Y', strtotime($t['end']))) ?></b></div>
                    </div>
                    <?php if (!$t['on_sale']): ?>
                        <div class="pf-note"><i class="fas fa-circle-info"></i><span>This plan is no longer sold. When you renew, pick one of the current plans — monthly with a contract, or paid in full.</span></div>
                    <?php elseif (!$t['ended']): ?>
                        <div class="pf-note ok"><i class="fas fa-circle-check"></i><span>Paid in full — nothing more to pay until your term ends.</span></div>
                    <?php endif; ?>
                <?php endif; ?>

                <div class="pf-plan-actions">
                    <button type="button" class="pf-btn pf-btn-outline pf-btn-sm" data-pf-nav="payments.php" data-pf-title="My Payments"><i class="fas fa-receipt"></i>Payments</button>
                    <?php if ($t['kind'] === 'contract' && $t['locked']): ?>
                        <button type="button" class="pf-btn pf-btn-primary pf-btn-sm" data-pf-nav="payments.php?renew=1" data-pf-title="My Payments"><i class="fas fa-wallet"></i>Pay month <?= $t['paid'] + 1 ?></button>
                    <?php elseif ($ms_can_renew): ?>
                        <button type="button" class="pf-btn pf-btn-primary pf-btn-sm" data-pf-nav="payments.php?plans=1" data-pf-title="My Payments"><i class="fas fa-rotate"></i>Renew</button>
                    <?php endif; ?>
                </div>
                <?php unset($t); ?>
            <?php elseif ($pf_plan): ?>
                <div class="pf-plan-top">
                    <div style="min-width:0">
                        <div class="pf-plan-name"><?= h($pf_plan['name']) ?></div>
                        <div class="pf-plan-term"><?= h(jcPlanTermText($pf_plan)) ?></div>
                    </div>
                </div>
                <div class="pf-note"><i class="fas fa-hourglass-half"></i><span><?= ($member['membership_status'] ?? '') === 'Pending'
                    ? 'Your plan starts once your registration is approved.' . ($pf_plan['contract'] ? ' Then you pay ₱' . number_format($pf_plan['amount']) . ' each month for ' . (int)$pf_plan['commitment'] . ' months.' : '')
                    : 'Your plan details will show here after your next payment.' ?></span></div>
            <?php else: ?>
                <div class="pf-tr-empty">
                    <div class="pf-ico red"><i class="fas fa-layer-group"></i></div>
                    <div>
                        <div class="pf-tr-name">No plan yet</div>
                        <div class="pf-tr-sub">Choose a plan at the front desk or on My Payments.</div>
                    </div>
                </div>
            <?php endif; ?>
            </div>
        </div>

        <!-- ================= PERSONAL TRAINING (PT packages) ================= -->
        <div class="pf-card pf-span-5" id="pfPtCard">
            <div class="pf-card-head">
                <div class="pf-ico amber"><i class="fas fa-dumbbell"></i></div>
                <div>
                    <h2 class="pf-card-title">Personal training</h2>
                    <div class="pf-card-sub"><?= $pf_pt_left > 0 ? h(jcPtSessionsText($pf_pt_left)) . ' left' : ($pf_access['via'] === 'plan' ? 'Included with your plan' : 'One-on-one with a coach') ?></div>
                </div>
            </div>
            <div class="pf-card-body">
            <?php if ($pf_pt_left > 0): ?>
                <div class="pf-pt-meter">
                    <div class="pf-pt-num"><b><?= $pf_pt_left ?></b><span>of <?= (int)$pf_pt['total'] ?> session<?= (int)$pf_pt['total'] === 1 ? '' : 's' ?> left</span></div>
                    <div class="pf-pt-bar"><span style="width:<?= round($pf_pt_left / max(1, (int)$pf_pt['total']) * 100) ?>%"></span></div>
                    <div class="pf-pt-meta">
                        <span><?= (int)$pf_pt['used'] ?> used</span>
                        <span><?= (int)$pf_pt['booked'] ?> booked</span>
                        <?php if ($pf_pt['next_expiry']): ?><span>Use by <?= h(date('M j, Y', strtotime($pf_pt['next_expiry']))) ?></span><?php endif; ?>
                    </div>
                </div>
                <?php if ($pf_pt['trainer_name']): ?>
                    <div class="pf-pt-with"><i class="fas fa-user-tie"></i>With <b><?= h(html_entity_decode($pf_pt['trainer_name'], ENT_QUOTES, 'UTF-8')) ?></b> — they book each session with you</div>
                <?php endif; ?>
            <?php elseif ($pf_access['via'] === 'plan'): ?>
                <p class="pf-pt-pitch">Your plan comes with a personal trainer. When it ends, PT packages keep your coach.</p>
            <?php else: ?>
                <p class="pf-pt-pitch">Train one-on-one with a coach from your branch. Pick a package — your trainer books each session with you.</p>
                <?php if ($pf_pt_pkgs): ?>
                    <ul class="pf-pt-prices">
                        <?php foreach ($pf_pt_pkgs as $k): ?>
                            <li><span><?= h(jcPtSessionsText($k['sessions'])) ?></span><b>₱<?= number_format($k['price']) ?></b></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endif; ?>

            <?php foreach ($pf_pt['pending'] as $pp): ?>
                <div class="pf-note"><i class="fas fa-hourglass-half"></i><span>Your <?= h(jcPtSessionsText((int)$pp['sessions_total'])) ?> package is waiting for the front desk to verify the payment.</span></div>
            <?php endforeach; ?>

            <?php if ($pf_can_pt): ?>
                <div class="pf-plan-actions">
                    <button type="button" class="pf-btn pf-btn-gold pf-btn-sm" data-pf-nav="payments.php?pt=1" data-pf-title="My Payments"><i class="fas fa-plus"></i><?= $is_premium ? 'Add sessions' : 'Get a personal trainer' ?></button>
                </div>
            <?php elseif (!$is_premium && !$pf_pt['pending'] && $pf_pt_pkgs): ?>
                <div class="pf-note"><i class="fas fa-circle-info"></i><span>PT packages are for active members — renew your membership first.</span></div>
            <?php endif; ?>
            </div>
        </div>

        <?php if ($is_premium): ?>
        <!-- ================= MY TRAINER (PT sessions left, or an old Premium plan) ================= -->
        <div class="pf-card pf-span-12">
            <div class="pf-card-head">
                <div class="pf-ico amber"><i class="fas fa-user-tie"></i></div>
                <div>
                    <h2 class="pf-card-title">My trainer</h2>
                    <div class="pf-card-sub"><?= $pf_pt_left > 0 ? 'Your PT sessions are with this coach' : 'Included with your plan' ?></div>
                </div>
                <span class="pf-tier-badge pf-card-head-end"><i class="fas fa-dumbbell"></i><?= $pf_pt_left > 0 ? h(jcPtSessionsText($pf_pt_left)) . ' left' : 'Personal trainer' ?></span>
            </div>
            <div class="pf-card-body">
                <?php if ($trainer): ?>
                    <div class="pf-trainer">
                        <div class="pf-tr-who">
                            <div class="pf-tr-avatar">
                                <?php if ($trainer_photo): ?>
                                    <img src="<?= h($trainer_photo) ?>" alt="">
                                <?php else: ?>
                                    <?= h(strtoupper(substr($trainer['first_name'], 0, 1) . substr($trainer['last_name'], 0, 1))) ?>
                                <?php endif; ?>
                            </div>
                            <div style="min-width:0">
                                <div class="pf-tr-name"><?= h($trainer['first_name'] . ' ' . $trainer['last_name']) ?></div>
                                <div class="pf-tr-sub">
                                    Personal trainer<?= !empty($trainer['years_experience']) ? ' · ' . (int)$trainer['years_experience'] . ' yr' . ((int)$trainer['years_experience'] === 1 ? '' : 's') . ' experience' : '' ?>
                                </div>
                            </div>
                        </div>
                        <div class="pf-tr-fact">
                            <div class="pf-tr-fact-k"><i class="fas fa-calendar-day"></i>Next session</div>
                            <?php if ($next_session): ?>
                                <div class="pf-tr-fact-v"><?= h(date('D, M j', strtotime($next_session['session_date'])) . ' · ' . date('g:i A', strtotime($next_session['start_time']))) ?></div>
                            <?php else: ?>
                                <div class="pf-tr-fact-v muted">Not scheduled yet</div>
                            <?php endif; ?>
                        </div>
                        <div class="pf-tr-fact">
                            <div class="pf-tr-fact-k"><i class="fas fa-circle-check"></i>Sessions together</div>
                            <div class="pf-tr-fact-v"><?= $sessions_together ?> completed</div>
                        </div>
                        <div class="pf-tr-actions">
                            <button type="button" class="pf-btn pf-btn-outline" data-pf-nav="my_schedule.php" data-pf-title="My Schedule"><i class="fas fa-calendar"></i>Schedule</button>
                            <button type="button" class="pf-btn pf-btn-primary" data-pf-nav="messages.php" data-pf-title="Messages"><i class="fas fa-comment"></i>Message</button>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="pf-tr-empty">
                        <div class="pf-ico amber"><i class="fas fa-hourglass-half"></i></div>
                        <div>
                            <div class="pf-tr-name">Your personal trainer is being assigned</div>
                            <div class="pf-tr-sub">You'll get a notification as soon as a trainer is matched to you.</div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- ================= TRAINING PREFERENCES ================= -->
        <form class="pf-card pf-span-12" id="trainingForm" novalidate>
            <?php echo csrf_field(); ?>
            <div class="pf-card-head">
                <div class="pf-ico purple"><i class="fas fa-bullseye"></i></div>
                <div>
                    <h2 class="pf-card-title">Training preferences</h2>
                    <div class="pf-card-sub">We use these to tailor your workout plan</div>
                </div>
            </div>
            <div class="pf-card-body">
                <span class="pf-field-label" id="pfGoalLbl">Main goal</span>
                <div class="pf-goals" role="radiogroup" aria-labelledby="pfGoalLbl">
                    <?php foreach ($goals as $val => [$name, $desc, $icon]): ?>
                        <label class="pf-choice">
                            <input type="radio" name="fitness_goal" value="<?= $val ?>" <?= ($member['fitness_goal'] ?? '') === $val ? 'checked' : '' ?>>
                            <span class="pf-goal">
                                <span class="pf-goal-ico"><i class="fas <?= $icon ?>"></i></span>
                                <span class="pf-goal-name"><?= h($name) ?></span>
                                <span class="pf-goal-desc"><?= h($desc) ?></span>
                                <i class="fas fa-circle-check pf-goal-check"></i>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="pf-prefs">
                    <div>
                        <span class="pf-field-label" id="pfLevelLbl">Experience level</span>
                        <div class="pf-segctl" role="radiogroup" aria-labelledby="pfLevelLbl">
                            <?php foreach ($levels as $val => [$name, $bars]): ?>
                                <label class="pf-choice">
                                    <input type="radio" name="fitness_level" value="<?= $val ?>" <?= ($member['fitness_level'] ?? '') === $val ? 'checked' : '' ?>>
                                    <span class="opt"><span class="pf-bars l<?= $bars ?>"><b></b><b></b><b></b></span><?= $name ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div>
                        <span class="pf-field-label" id="pfDaysLbl">Days per week</span>
                        <div class="pf-dots" role="radiogroup" aria-labelledby="pfDaysLbl">
                            <?php for ($i = 2; $i <= 6; $i++): ?>
                                <label class="pf-choice" title="<?= $i ?> days per week">
                                    <input type="radio" name="workout_days" value="<?= $i ?>" <?= $cur_days === $i ? 'checked' : '' ?>>
                                    <span class="opt"><?= $i ?></span>
                                </label>
                            <?php endfor; ?>
                        </div>
                    </div>
                    <div>
                        <span class="pf-field-label" id="pfTimeLbl">Session length</span>
                        <div class="pf-pills" role="radiogroup" aria-labelledby="pfTimeLbl">
                            <?php foreach ([30, 45, 60, 75, 90] as $mins): ?>
                                <label class="pf-choice">
                                    <input type="radio" name="workout_time" value="<?= $mins ?>" <?= $cur_time === $mins ? 'checked' : '' ?>>
                                    <span class="opt"><?= $mins ?><small>min</small></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="pf-savebar" hidden>
                <span class="pf-savebar-txt"><span class="pf-dot"></span>Unsaved changes</span>
                <button type="button" class="pf-btn pf-btn-ghost pf-btn-sm" data-discard>Discard</button>
                <button type="submit" class="pf-btn pf-btn-primary pf-btn-sm">Save</button>
            </div>
        </form>

        <?php if ($member['fitness_goal'] == 'muscle_gain' && !empty($top_exercises)): ?>
        <!-- ================= STRENGTH ================= -->
        <div class="pf-card pf-span-12">
            <div class="pf-card-head">
                <div class="pf-ico amber"><i class="fas fa-trophy"></i></div>
                <div>
                    <h2 class="pf-card-title">Strength progress</h2>
                    <div class="pf-card-sub">Best logged weight on the core lifts</div>
                </div>
            </div>
            <div class="pf-card-body">
                <div class="pf-lifts">
                    <?php foreach ($top_exercises as $ex): $w = (float)$ex['best_weight']; ?>
                        <div class="pf-lift">
                            <div class="pf-lift-top">
                                <span class="pf-lift-name"><?= h($ex['exercise_name']) ?></span>
                                <span class="pf-lift-date"><?= h(date('M d', strtotime($ex['last_date']))) ?></span>
                            </div>
                            <div class="pf-lift-val"><?= h(rtrim(rtrim(number_format($w, 2), '0'), '.')) ?><small>kg</small></div>
                            <div class="pf-lift-bar"><i style="width:<?= round($w / $max_lift * 100) ?>%"></i></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

<?php else: /* ================= ACCOUNT ================= */ ?>
    <div class="pf-bento">

        <!-- ================= MEMBERSHIP ================= -->
        <div class="pf-card pf-span-5 pf-rows-2">
            <div class="pf-card-head">
                <div class="pf-ico red"><i class="fas fa-id-card"></i></div>
                <div>
                    <h2 class="pf-card-title">Membership</h2>
                    <div class="pf-card-sub">Your digital member card</div>
                </div>
            </div>
            <div class="pf-card-body">
                <div class="pf-mcard <?= in_array($ms_pill, ['danger', 'info'], true) ? 'muted' : '' ?> <?= $is_premium ? 'premium' : '' ?>">
                    <div class="pf-mcard-top">
                        <img class="pf-mcard-logo" src="../assets/images/logo2.png" alt="JC Fitness">
                        <span class="pf-mcard-status <?= $ms_pill ?>"><?= h($ms_status) ?></span>
                    </div>
                    <div class="pf-mcard-chiprow">
                        <span class="pf-mcard-chip"></span>
                        <i class="fas fa-wifi pf-mcard-nfc" aria-hidden="true"></i>
                    </div>
                    <div class="pf-mcard-plan"><?= h($member['plan_name'] ?? 'No plan') ?><?php if ($pf_pt_left > 0): ?><span class="pf-mcard-tier"><i class="fas fa-dumbbell"></i>PT · <?= $pf_pt_left ?></span><?php endif; ?></div>
                    <div class="pf-mcard-num"><?= !empty($member['rfid_tag']) ? h($member['rfid_tag']) : 'RFID not linked yet' ?></div>
                    <div class="pf-mcard-foot">
                        <div style="min-width:0">
                            <div class="pf-mcard-k">Member</div>
                            <div class="pf-mcard-v"><?= h($member['first_name'] . ' ' . $member['last_name']) ?></div>
                        </div>
                        <div>
                            <div class="pf-mcard-k">Valid thru</div>
                            <div class="pf-mcard-v"><?= !empty($membership_end) ? h(date('m/y', strtotime($membership_end))) : '—' ?></div>
                        </div>
                    </div>
                </div>

                <div class="pf-mstats">
                    <div class="pf-mstat">
                        <div class="pf-mstat-k">Started</div>
                        <div class="pf-mstat-v"><?= !empty($membership_start) ? h(date('M d, Y', strtotime($membership_start))) : '—' ?></div>
                    </div>
                    <div class="pf-mstat">
                        <div class="pf-mstat-k"><?= (!empty($membership_end) && $days_remaining <= 0) ? 'Ended' : 'Ends' ?></div>
                        <div class="pf-mstat-v"><?= !empty($membership_end) ? h(date('M d, Y', strtotime($membership_end))) : '—' ?></div>
                    </div>
                    <div class="pf-mstat">
                        <div class="pf-mstat-k">Days left</div>
                        <div class="pf-mstat-v <?= $days_remaining <= 0 ? 'bad' : '' ?>"><?= !empty($membership_end) ? max(0, (int)$days_remaining) : '—' ?></div>
                    </div>
                </div>

                <?php if (!empty($membership_end) && $days_remaining > 0): ?>
                    <div class="pf-usage">
                        <div class="pf-usage-bar">
                            <div class="pf-usage-fill <?= $expiry_percentage >= 90 ? 'red' : ($expiry_percentage >= 75 ? 'yellow' : 'green') ?>" style="width:<?= $expiry_percentage ?>%;"></div>
                        </div>
                        <div class="pf-usage-meta">
                            <span><?= $expiry_percentage ?>% of your plan used</span>
                            <span><strong><?= $days_remaining ?></strong> day<?= $days_remaining == 1 ? '' : 's' ?> to go</span>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($ms_can_renew): ?>
                    <div class="pf-cta">
                        <button type="button" class="pf-btn pf-btn-primary pf-btn-block" id="pfRenewBtn">
                            <i class="fas fa-rotate"></i><?= $ms_status === 'Active' ? 'Renew early' : 'Renew membership' ?>
                        </button>
                    </div>
                <?php elseif ($ms_status === 'Pending'): ?>
                    <div class="pf-note"><i class="fas fa-hourglass-half"></i><span>Your membership is waiting for admin approval.</span></div>
                <?php elseif ($ms_status === 'Terminated'): ?>
                    <div class="pf-note"><i class="fas fa-circle-info"></i><span>This membership was terminated. Please contact the gym to reinstate it.</span></div>
                <?php endif; ?>

                <?php if ($pf_docs): ?>
                    <div class="pf-docs">
                        <div class="pf-docs-title"><i class="fas fa-file-signature"></i>Your signed agreement</div>
                        <?php foreach ($pf_docs as $d): ?>
                        <a class="pf-doc" href="document.php?doc=<?= h($d['doc']) ?>" download>
                            <i class="fas fa-file-pdf pf-doc-ic" aria-hidden="true"></i><span><?= h($d['label']) ?></span><i class="fas fa-download pf-doc-dl" aria-hidden="true"></i>
                        </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ================= LOGIN DETAILS ================= -->
        <div class="pf-card pf-span-7">
            <div class="pf-card-head">
                <div class="pf-ico blue"><i class="fas fa-user-gear"></i></div>
                <div>
                    <h2 class="pf-card-title">Login details</h2>
                    <div class="pf-card-sub">Locked fields are managed by the front desk</div>
                </div>
            </div>
            <dl class="pf-list">
                <div class="pf-li">
                    <span class="pf-li-ico"><i class="fas fa-envelope"></i></span>
                    <div class="pf-li-main"><dt>Email</dt><dd><?= h($member['email']) ?></dd></div>
                    <span class="pf-li-act" title="Managed by the front desk"><i class="fas fa-lock"></i></span>
                </div>
                <div class="pf-li">
                    <span class="pf-li-ico"><i class="fas fa-phone"></i></span>
                    <div class="pf-li-main">
                        <dt>Mobile number</dt>
                        <?php if (!empty($member['contact_number'])): ?>
                            <dd><?= h($member['contact_number']) ?></dd>
                        <?php else: ?>
                            <dd class="muted">Not set</dd>
                        <?php endif; ?>
                    </div>
                    <span class="pf-li-act"><button type="button" class="pf-link" id="pfEditContact">Edit</button></span>
                </div>
                <div class="pf-li">
                    <span class="pf-li-ico"><i class="fas fa-location-dot"></i></span>
                    <div class="pf-li-main"><dt>Home branch</dt><dd><?= h($member['branch_name'] ?? 'Main Branch') ?></dd></div>
                    <span class="pf-li-act"></span>
                </div>
                <div class="pf-li">
                    <span class="pf-li-ico"><i class="fas fa-calendar-check"></i></span>
                    <div class="pf-li-main"><dt>Member since</dt><dd><?= h(date('M d, Y', strtotime($member['created_at']))) ?></dd></div>
                    <span class="pf-li-act"></span>
                </div>
                <div class="pf-li">
                    <span class="pf-li-ico"><i class="fas fa-clock-rotate-left"></i></span>
                    <div class="pf-li-main"><dt>Last login</dt><dd><?= $member['last_login'] ? h(timeAgo($member['last_login'])) : 'Never' ?></dd></div>
                    <span class="pf-li-act"></span>
                </div>
            </dl>
        </div>

        <!-- ================= SECURITY ================= -->
        <div class="pf-card pf-span-7">
            <div class="pf-card-head">
                <div class="pf-ico green"><i class="fas fa-shield-halved"></i></div>
                <div>
                    <h2 class="pf-card-title">Security</h2>
                    <div class="pf-card-sub">We'll confirm it's you with a one-time code</div>
                </div>
            </div>
            <div class="pf-card-body">
                <!-- Step 1: request code -->
                <form class="pf-pw-step" data-step="request" id="passwordRequestForm" <?= $pw_step !== 'request' ? 'hidden' : '' ?>>
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="request_password_change" value="1">
                    <div class="pf-setting">
                        <div class="pf-setting-txt">
                            <div class="pf-setting-title">Password</div>
                            <?php if ($pw_google_only): ?>
                                <div class="pf-setting-sub" id="pwGoogleNote">You sign in with Google. Set a password to also log in with your email.</div>
                            <?php else: ?>
                                <div class="pf-pw-dots" aria-hidden="true">••••••••••</div>
                            <?php endif; ?>
                            <div class="pf-setting-sub" id="pwLastChanged" <?= $pw_changed_at ? '' : 'hidden' ?>><?= $pw_changed_at ? 'Last changed ' . h(timeAgo($pw_changed_at)) : '' ?></div>
                            <div class="pf-setting-sub">We'll send a 6-digit code to your email<?= !empty($member['contact_number']) ? ' and phone' : '' ?> to confirm it's you.</div>
                        </div>
                        <button type="submit" class="pf-btn pf-btn-outline"><i class="fas fa-key"></i><span id="pwReqLabel"><?= $pw_google_only ? 'Set password' : 'Change password' ?></span></button>
                    </div>
                </form>

                <!-- Step 2: verify code -->
                <form class="pf-pw-step" data-step="verify" id="verifyCodeForm" <?= $pw_step !== 'verify' ? 'hidden' : '' ?> novalidate>
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="verify_code" value="1">
                    <label class="pf-field-label" for="verification_code">Verification code</label>
                    <input type="text" id="verification_code" name="verification_code" class="pf-input pf-code"
                           placeholder="••••••" inputmode="numeric" autocomplete="one-time-code" aria-describedby="pwCodeHint">
                    <div class="pf-pw-msg" id="pwCodeMsg" role="alert" hidden><i class="fas fa-circle-exclamation"></i><span></span></div>
                    <div class="pf-hint" id="pwCodeHint">Check <?= h($member['email']) ?><?= !empty($member['contact_number']) ? ' or your phone' : '' ?>. The code expires in 15 minutes — never share it with anyone.</div>
                    <div class="pf-actions">
                        <button type="button" class="pf-link" data-pw-resend data-wait="<?= (int)$pw_resend_wait ?>">Resend code</button>
                        <button type="button" class="pf-btn pf-btn-ghost" data-pw-cancel>Cancel</button>
                        <button type="submit" class="pf-btn pf-btn-primary">Verify</button>
                    </div>
                </form>

                <!-- Step 3: new password -->
                <form class="pf-pw-step" data-step="change" id="changePasswordForm" <?= $pw_step !== 'change' ? 'hidden' : '' ?> novalidate>
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="change_password" value="1">
                    <div class="pf-grid2">
                        <div class="pf-field">
                            <label class="pf-lbl" for="new_password">New password</label>
                            <div class="pf-affix">
                                <input type="password" id="new_password" name="new_password" class="pf-input" placeholder="Create a strong password" autocomplete="new-password" aria-describedby="pwRules">
                                <button type="button" class="pf-affix-btn" data-pw-toggle="new_password" aria-label="Show password"><i class="fas fa-eye"></i></button>
                            </div>
                            <div class="pf-pw-meter" id="pwMeter" data-level="0" aria-hidden="true">
                                <div class="pf-pw-bars"><span></span><span></span><span></span><span></span></div>
                                <span class="pf-pw-meter-lbl" id="pwMeterLabel"></span>
                            </div>
                        </div>
                        <div class="pf-field">
                            <label class="pf-lbl" for="confirm_password">Confirm password</label>
                            <div class="pf-affix">
                                <input type="password" id="confirm_password" name="confirm_password" class="pf-input" placeholder="Repeat password" autocomplete="new-password">
                                <button type="button" class="pf-affix-btn" data-pw-toggle="confirm_password" aria-label="Show password"><i class="fas fa-eye"></i></button>
                            </div>
                            <div class="pf-pw-match" id="pwMatch" aria-live="polite" hidden></div>
                        </div>
                    </div>
                    <ul class="pf-pw-rules" id="pwRules" aria-label="Password requirements">
                        <?php foreach (jcPasswordRules() as $key => [$label]): ?>
                            <li data-pw-rule="<?= h($key) ?>"><i class="fas fa-circle" aria-hidden="true"></i><?= h($label) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="pf-pw-msg" id="pwChangeMsg" role="alert" hidden><i class="fas fa-circle-exclamation"></i><span></span></div>
                    <div class="pf-hint"><i class="fas fa-circle-info"></i> Updating signs you out on every other device.</div>
                    <div class="pf-actions">
                        <span class="pf-hint pf-pw-verified"><i class="fas fa-circle-check"></i> Code verified</span>
                        <button type="button" class="pf-btn pf-btn-ghost" data-pw-cancel>Cancel</button>
                        <button type="submit" class="pf-btn pf-btn-primary">Update password</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ================= WHAT'S INCLUDED ================= -->
        <div class="pf-card pf-span-12">
            <div class="pf-card-head">
                <div class="pf-ico <?= $is_premium ? 'amber' : 'green' ?>"><i class="fas fa-gift"></i></div>
                <div>
                    <h2 class="pf-card-title">What's included</h2>
                    <div class="pf-card-sub">Benefits of your <?= h($member['plan_name'] ?? 'current') ?> plan</div>
                </div>
                <?php if ($is_premium): ?>
                    <span class="pf-tier-badge pf-card-head-end"><i class="fas fa-dumbbell"></i><?= $pf_pt_left > 0 ? 'PT · ' . $pf_pt_left . ' left' : 'Personal trainer' ?></span>
                <?php elseif ($pf_can_pt): ?>
                    <button type="button" class="pf-btn pf-btn-gold pf-btn-sm pf-card-head-end" data-pf-nav="payments.php?pt=1" data-pf-title="My Payments"><i class="fas fa-plus"></i>Add personal training</button>
                <?php endif; ?>
            </div>
            <div class="pf-card-body">
                <div class="pf-perks">
                    <?php foreach ($perks as [$icon, $name, $value, $included]): ?>
                        <div class="pf-perk <?= $included ? '' : 'locked' ?>">
                            <div class="pf-perk-ico"><i class="fas <?= $icon ?>"></i></div>
                            <div class="pf-perk-txt">
                                <div class="pf-perk-name"><?= h($name) ?></div>
                                <div class="pf-perk-val"><?= h($value) ?></div>
                            </div>
                            <i class="fas <?= $included ? 'fa-circle-check' : 'fa-lock' ?> pf-perk-state" aria-label="<?= $included ? 'Included' : 'Not included' ?>"></i>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>
</div>

<script>
/* Wrapped in an IIFE: the dashboard SPA re-injects this script on every
   visit, and top-level const/let would throw "already declared" the 2nd time. */
(function () {
    const root = document.querySelector('[data-pf-section]');
    if (!root) return;
    const SECTION = root.dataset.pfSection;
    const $ = id => document.getElementById(id);

    const inShell = () => typeof window.loadContent === 'function' && !!document.getElementById('content-area');
    function go(url, title) { if (inShell()) window.loadContent(url, title); else window.location.href = url; }

    root.querySelectorAll('[data-pf-go]').forEach(a => a.addEventListener('click', e => {
        e.preventDefault();
        if (!a.classList.contains('active')) go(a.getAttribute('href'), a.dataset.pfTitle);
    }));
    // Buttons that jump to another portal page (trainer schedule, messages, upgrade)
    root.querySelectorAll('[data-pf-nav]').forEach(b => b.addEventListener('click', () => go(b.dataset.pfNav, b.dataset.pfTitle)));

    /* ---- Toasts ---- */
    function toast(message, type) {
        const wrap = $('pfToasts');
        if (!wrap) return;
        const el = document.createElement('div');
        el.className = 'pf-toast ' + type;
        el.setAttribute('role', type === 'error' ? 'alert' : 'status');
        el.innerHTML = '<i class="fas fa-' + (type === 'success' ? 'circle-check' : 'circle-exclamation') + '"></i>'
                     + '<span></span><button type="button" aria-label="Dismiss">&times;</button>';
        el.querySelector('span').innerHTML = message; // server messages may contain <br>
        const dismiss = () => { el.classList.add('out'); setTimeout(() => el.remove(), 200); };
        el.querySelector('button').addEventListener('click', dismiss);
        wrap.appendChild(el);
        setTimeout(dismiss, 4500);
    }

    function post(fd) {
        return fetch('profile.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(r => r.json());
    }
    function busy(btn, label) {
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> ' + label;
        return () => { btn.disabled = false; btn.innerHTML = orig; };
    }

    /* ---- Photo (hero, both views) ---- */
    (function () {
        const input = $('photoInput'), bar = $('pfPhotoBar'), wrap = $('pfAvatarImgWrap'), saveBtn = $('pfPhotoSave');
        let savedHtml = wrap.innerHTML, file = null;

        function setAvatar(src) {
            wrap.innerHTML = '';
            const img = document.createElement('img');
            img.alt = ''; img.src = src;
            wrap.appendChild(img);
        }
        function resetPicker() { file = null; input.value = ''; bar.classList.remove('visible'); }

        $('pfAvatarBtn').addEventListener('click', () => input.click());
        input.addEventListener('change', function () {
            const f = this.files[0];
            if (!f) return;
            if (!['image/jpeg', 'image/png', 'image/jpg'].includes(f.type)) { toast('Only JPG and PNG files are allowed.', 'error'); this.value = ''; return; }
            if (f.size > 2 * 1024 * 1024) { toast('File must be 2 MB or smaller.', 'error'); this.value = ''; return; }
            file = f;
            const reader = new FileReader();
            reader.onload = e => setAvatar(e.target.result);
            reader.readAsDataURL(f);
            bar.classList.add('visible');
        });
        $('pfPhotoCancel').addEventListener('click', () => { wrap.innerHTML = savedHtml; resetPicker(); });
        saveBtn.addEventListener('click', () => {
            if (!file) return;
            const fd = new FormData();
            fd.append('upload_photo', '1');
            fd.append('csrf_token', root.querySelector('[name="csrf_token"]').value);
            fd.append('profile_photo', file);
            const done = busy(saveBtn, 'Saving…');
            post(fd).then(data => {
                done();
                if (data.success) {
                    setAvatar(data.photo_url);
                    savedHtml = wrap.innerHTML;
                    resetPicker();
                    toast(data.message, 'success');
                    if (window.updateSidebarProfile) window.updateSidebarProfile({ photo_url: data.photo_url });
                    window.dispatchEvent(new CustomEvent('profileUpdated', { detail: { photo_url: data.photo_url } }));
                } else toast(data.error || 'Upload failed.', 'error');
            }).catch(() => { done(); toast('Upload error. Please try again.', 'error'); });
        });
    })();

    /* ================= PROFILE ================= */
    if (SECTION === 'profile') {
        // Each card is its own form. Its save bar only appears once something
        // actually changes; saving happens in place, no reload.
        function trackForm(form, onSaved) {
            const bar = form.querySelector('.pf-savebar');
            const btn = bar.querySelector('[type="submit"]');
            const snap = () => JSON.stringify([...new FormData(form)].filter(([k]) => k !== 'csrf_token'));
            let base = snap();

            function refresh() {
                const dirty = snap() !== base;
                bar.hidden = !dirty;
                form.classList.toggle('dirty', dirty);
            }
            form.addEventListener('input', refresh);
            form.addEventListener('change', refresh);
            bar.querySelector('[data-discard]').addEventListener('click', () => {
                form.reset(); refresh(); form.dispatchEvent(new Event('pf:reset'));
            });

            form.addEventListener('submit', e => {
                e.preventDefault();
                const fd = new FormData(form);
                fd.append('update_profile', '1');
                const done = busy(btn, 'Saving…');
                post(fd).then(data => {
                    done();
                    if (data.success) {
                        // Make the saved values the new "discard" point
                        form.querySelectorAll('input').forEach(el => {
                            if (el.type === 'radio' || el.type === 'checkbox') el.defaultChecked = el.checked;
                            else el.defaultValue = el.value;
                        });
                        form.querySelectorAll('select option').forEach(o => { o.defaultSelected = o.selected; });
                        base = snap();
                        toast(data.message, 'success');
                        if (onSaved) onSaved();
                    } else toast(data.error || 'Something went wrong.', 'error');
                    refresh();
                }).catch(() => { done(); refresh(); toast('Network error. Please try again.', 'error'); });
            });
            refresh();
        }

        trackForm($('profileForm'), () => {
            const phone = $('contact_number').value.trim(), meta = $('pfMetaPhone');
            meta.querySelector('b').textContent = phone;
            meta.hidden = !phone;
        });

        // Live BMI gauge
        const body = $('bodyForm');
        function updateBmi() {
            const hv = parseFloat($('height').value), wv = parseFloat($('weight').value);
            const ok = hv > 0 && wv > 0;
            const bmi = ok ? Math.round(wv / Math.pow(hv / 100, 2) * 10) / 10 : 0;
            const chip = $('pfBmiChip'), dot = $('pfBmiDot');
            $('pfBmiVal').textContent = ok ? bmi.toFixed(1) : '—';
            chip.hidden = !ok;
            $('pfBmiEmpty').hidden = ok;
            if (ok) dot.removeAttribute('hidden'); else dot.setAttribute('hidden', '');
            if (!ok) return;
            const [cls, label] = bmi < 18.5 ? ['info', 'Underweight'] : bmi < 25 ? ['success', 'Normal']
                               : bmi < 30 ? ['warning', 'Overweight'] : ['danger', 'Obese'];
            chip.className = 'pf-bmi-chip ' + cls;
            chip.textContent = label;
            const a = Math.PI * (1 - Math.max(0, Math.min(1, (bmi - 15) / 25)));
            dot.setAttribute('cx', (100 + 80 * Math.cos(a)).toFixed(2));
            dot.setAttribute('cy', (100 - 80 * Math.sin(a)).toFixed(2));
        }
        body.addEventListener('input', updateBmi);
        body.addEventListener('pf:reset', updateBmi);
        body.addEventListener('submit', e => {   // range errors show under the fields; don't post them
            if (window.jcBodyUnits && jcBodyUnits.errors(body).length) { e.preventDefault(); e.stopImmediatePropagation(); }
        });
        window.jcBodyUnits?.mount(body);
        trackForm(body);

        // Keep the goal chip in the hero in sync after saving
        const training = $('trainingForm');
        trackForm(training, () => {
            const checked = training.querySelector('input[name="fitness_goal"]:checked');
            const chip = $('pfGoalChip');
            if (!checked || !chip) return;
            const box = checked.nextElementSibling;
            chip.innerHTML = box.querySelector('.pf-goal-ico').innerHTML + box.querySelector('.pf-goal-name').textContent;
        });
    }

    /* ================= ACCOUNT ================= */
    if (SECTION === 'account') {
        $('pfRenewBtn')?.addEventListener('click', () => go('payments.php?renew=1', 'My Payments'));
        $('pfEditContact')?.addEventListener('click', () => go('profile.php', 'My Profile'));

        // Same character rules the server enforces (includes/password_policy.php);
        // name/email, reuse and common-word checks come back from the server.
        const PW = <?= json_encode(jcPasswordClientRules()) ?>;
        const pwRules = PW.rules.map(r => Object.assign({}, r, {
            test: r.re ? (s => new RegExp(r.re).test(s)) : (s => [...s].length >= PW.min),
        }));
        const reqForm = $('passwordRequestForm'), verifyForm = $('verifyCodeForm'), changeForm = $('changePasswordForm');
        const codeInput = $('verification_code'), newPw = $('new_password'), confPw = $('confirm_password');
        const resendBtn = root.querySelector('[data-pw-resend]');

        function showStep(step) {
            root.querySelectorAll('.pf-pw-step').forEach(s => { s.hidden = s.dataset.step !== step; });
            showMsg('pwCodeMsg', ''); showMsg('pwChangeMsg', '');
            const focus = { verify: codeInput, change: newPw }[step];
            if (focus) focus.focus();
        }
        function showMsg(id, text) {
            const m = $(id);
            m.querySelector('span').textContent = text || '';
            m.hidden = !text;
        }
        function fieldError(field, text) {
            showMsg('pwChangeMsg', text);
            const inp = field && $(field);
            if (inp) { inp.classList.add('invalid'); inp.focus(); }
        }

        root.querySelectorAll('[data-pw-toggle]').forEach(b => b.addEventListener('click', () => {
            const inp = $(b.dataset.pwToggle);
            const show = inp.type === 'password';
            inp.type = show ? 'text' : 'password';
            b.querySelector('i').className = 'fas ' + (show ? 'fa-eye-slash' : 'fa-eye');
            b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        }));

        // Cancel also voids the code/verification on the server, so a reload
        // doesn't drop the member back into a half-finished step.
        root.querySelectorAll('[data-pw-cancel]').forEach(b => b.addEventListener('click', () => {
            const fd = new FormData();
            fd.append('cancel_password_change', '1');
            fd.append('csrf_token', reqForm.querySelector('[name="csrf_token"]').value);
            post(fd).catch(() => {});
            verifyForm.reset(); resetChangeForm();
            showStep('request');
        }));

        /* ---- Step 1: send a code (also "Resend code") ---- */
        let resendTimer = null;
        function startCooldown(sec) {
            clearInterval(resendTimer);
            let left = sec;
            const tick = () => {
                if (!resendBtn.isConnected || left <= 0) {
                    clearInterval(resendTimer);
                    resendBtn.disabled = false; resendBtn.textContent = 'Resend code';
                    return;
                }
                resendBtn.disabled = true;
                resendBtn.textContent = 'Resend in ' + Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
                left--;
            };
            tick();
            resendTimer = setInterval(tick, 1000);
        }
        startCooldown(parseInt(resendBtn.dataset.wait, 10) || 0);

        function requestCode(btn) {
            const done = btn ? busy(btn, 'Sending…') : () => {};
            if (!btn) resendBtn.disabled = true;
            post(new FormData(reqForm)).then(data => {
                done();
                if (data.success) {
                    toast(data.message, 'success');
                    verifyForm.reset();
                    showStep('verify');
                    startCooldown(data.cooldown || 60);
                } else {
                    toast(data.error || 'Could not send the code.', 'error');
                    startCooldown(data.retry_after || 0);
                }
            }).catch(() => { done(); startCooldown(0); toast('Network error. Please try again.', 'error'); });
        }
        reqForm.addEventListener('submit', e => { e.preventDefault(); requestCode(reqForm.querySelector('[type="submit"]')); });
        resendBtn.addEventListener('click', () => requestCode(null));

        /* ---- Step 2: verify — digits only, submits itself at 6 ---- */
        let verifying = false;
        codeInput.addEventListener('input', () => {
            const v = codeInput.value.replace(/\D/g, '').slice(0, 6);   // pasted "123 456" works too
            if (codeInput.value !== v) codeInput.value = v;
            showMsg('pwCodeMsg', '');
            if (v.length === 6) verifyForm.requestSubmit();
        });
        verifyForm.addEventListener('submit', e => {
            e.preventDefault();
            if (verifying) return;
            if (!/^\d{6}$/.test(codeInput.value)) { showMsg('pwCodeMsg', 'Enter the 6-digit code.'); codeInput.focus(); return; }
            verifying = true;
            const done = busy(verifyForm.querySelector('[type="submit"]'), 'Verifying…');
            post(new FormData(verifyForm)).then(data => {
                verifying = false; done();
                if (data.success) { toast(data.message, 'success'); verifyForm.reset(); showStep('change'); }
                else if (data.restart) { toast(data.error, 'error'); verifyForm.reset(); showStep('request'); }
                else { showMsg('pwCodeMsg', data.error || 'Something went wrong.'); codeInput.select(); }
            }).catch(() => { verifying = false; done(); toast('Network error. Please try again.', 'error'); });
        });

        /* ---- Step 3: new password — live checklist, meter, match ---- */
        const meter = $('pwMeter'), matchEl = $('pwMatch');
        function checkRules() {
            const v = newPw.value;
            let met = 0;
            pwRules.forEach(r => {
                const ok = r.test(v);
                if (ok) met++;
                root.querySelector('[data-pw-rule="' + r.key + '"]')?.classList.toggle('ok', ok);
            });
            // Weak/Fair until every rule passes; then Good, or Strong at 12+ characters
            const level = !v ? 0 : met < pwRules.length ? (met >= 3 ? 2 : 1) : ([...v].length >= 12 ? 4 : 3);
            meter.dataset.level = level;
            $('pwMeterLabel').textContent = ['', 'Weak', 'Fair', 'Good', 'Strong'][level];
        }
        function checkMatch() {
            const ok = confPw.value === newPw.value;
            matchEl.hidden = !confPw.value;
            matchEl.className = 'pf-pw-match ' + (ok ? 'ok' : 'bad');
            matchEl.innerHTML = ok ? '<i class="fas fa-circle-check"></i> Passwords match'
                                   : '<i class="fas fa-circle-xmark"></i> Doesn\'t match yet';
        }
        function resetChangeForm() {
            changeForm.reset();
            [newPw, confPw].forEach(i => { i.type = 'password'; i.classList.remove('invalid'); });
            root.querySelectorAll('[data-pw-toggle]').forEach(b => {
                b.querySelector('i').className = 'fas fa-eye'; b.setAttribute('aria-label', 'Show password');
            });
            checkRules(); checkMatch(); showMsg('pwChangeMsg', '');
        }
        newPw.addEventListener('input', () => {
            newPw.classList.remove('invalid'); showMsg('pwChangeMsg', '');
            checkRules(); if (confPw.value) checkMatch();
        });
        confPw.addEventListener('input', () => { confPw.classList.remove('invalid'); showMsg('pwChangeMsg', ''); checkMatch(); });

        changeForm.addEventListener('submit', e => {
            e.preventDefault();
            const v = newPw.value;
            const failed = pwRules.find(r => !r.test(v));
            if (failed) return fieldError('new_password', failed.message);
            if (new TextEncoder().encode(v).length > PW.maxBytes) return fieldError('new_password', 'Password is too long — use ' + PW.maxBytes + ' characters or fewer.');
            if (v !== confPw.value) return fieldError('confirm_password', 'Passwords do not match.');
            const done = busy(changeForm.querySelector('[type="submit"]'), 'Updating…');
            post(new FormData(changeForm)).then(data => {
                done();
                if (data.success) {
                    toast(data.message, 'success');
                    resetChangeForm(); showStep('request');
                    const lc = $('pwLastChanged');
                    lc.textContent = 'Last changed just now'; lc.hidden = false;
                    $('pwReqLabel').textContent = 'Change password';
                    $('pwGoogleNote')?.remove();
                } else if (data.restart) { toast(data.error, 'error'); resetChangeForm(); showStep('request'); }
                else fieldError(data.field, data.error || 'Something went wrong.');
            }).catch(() => { done(); toast('Network error. Please try again.', 'error'); });
        });
    }
})();
</script>

<?php
    exit();
}

// Anything else that isn't the fragment (a plain visit is sent on near the
// top; this catches a stray POST) opens the page inside the member portal.
header('Location: dashboard.php?page=' . ($section === 'account' ? 'account' : 'profile'));
exit();
