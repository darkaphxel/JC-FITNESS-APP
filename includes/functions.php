<?php
// ============================================
// JC FITNESS - MAIN FUNCTIONS FILE
// ============================================

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/email_templates.php';



// ============================================
// GENERAL HELPER FUNCTIONS
// ============================================

// Redirect with message
function redirect($url, $message = null, $type = 'success') {
    if ($message) {
        Session::getInstance()->setFlash($message, $type);
    }
    header("Location: " . APP_URL . $url);
    exit();
}

// Sanitize input
function sanitize($input) {
    return htmlspecialchars(strip_tags(trim($input)), ENT_QUOTES, 'UTF-8');
}

// CSRF protection — one token per session, checked on state-changing POSTs.
function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field() {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrfToken($token) {
    return !empty($_SESSION['csrf_token']) && is_string($token) && hash_equals($_SESSION['csrf_token'], $token);
}

// Guard for a state-changing staff action: POST only, with a valid csrf_token.
// Otherwise responds 403 (JSON for fetch handlers) and stops — nothing runs.
function requirePostWithCsrf($json = true) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && verifyCsrfToken($_POST['csrf_token'] ?? '')) return;
    http_response_code(403);
    $msg = 'Your session has expired or the request was not valid. Please reload the page and try again.';
    if ($json) { header('Content-Type: application/json'); echo json_encode(['success' => false, 'message' => $msg]); }
    else { header('Content-Type: text/plain; charset=utf-8'); echo $msg; }
    exit;
}

// Give a freshly-created account (trainer/member/branch-admin) a way to set its
// own password instead of a shared default one. Reuses the same
// password_reset_token/password_reset_expires columns and reset_password.php
// flow that self-service "forgot password" already uses.
function issueAccountSetupToken($db, $userId, $hours = 72) {
    $token   = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', strtotime("+{$hours} hours"));
    $db->query("UPDATE users SET password_reset_token = :token, password_reset_expires = :expires WHERE user_id = :uid")
       ->bind(':token', $token)->bind(':expires', $expires)->bind(':uid', $userId)->execute();
    return $token;
}

// Format date
function formatDate($date, $format = 'F j, Y') {
    if (!$date) return 'N/A';
    return date($format, strtotime($date));
}

// Format datetime
function formatDateTime($datetime, $format = 'F j, Y g:i A') {
    if (!$datetime) return 'N/A';
    return date($format, strtotime($datetime));
}

// Time ago
function timeAgo($datetime) {
    $time = strtotime($datetime);
    $now = time();
    $diff = $now - $time;
    
    $ago = function ($n, $unit) { return $n . ' ' . $unit . ($n == 1 ? '' : 's') . ' ago'; };
    if ($diff < 60) return $ago($diff, 'second');
    if ($diff < 3600) return $ago(floor($diff / 60), 'minute');
    if ($diff < 86400) return $ago(floor($diff / 3600), 'hour');
    if ($diff < 2592000) return $ago(floor($diff / 86400), 'day');
    return date('M j, Y', $time);
}

// Format currency
function formatCurrency($amount) {
    return '₱' . number_format($amount, 2);
}

// Get status badge
function getStatusBadge($status) {
    $colors = [
        'Active' => 'success',
        'Inactive' => 'secondary',
        'Pending' => 'warning',
        'Expired' => 'danger',
        'Paid' => 'success',
        'Overdue' => 'danger',
        'Scheduled' => 'primary',
        'Completed' => 'success',
        'Cancelled' => 'danger'
    ];
    
    $color = $colors[$status] ?? 'secondary';
    return "<span class='badge bg-{$color}'>{$status}</span>";
}

// Generate random string
function generateRandomString($length = 10) {
    return bin2hex(random_bytes($length / 2));
}

// Format name to title case
function formatNameTitleCase($name) {
    if (!$name) return '';
    // Convert to lowercase first
    $name = strtolower($name);
    // Use ucwords with spaces, hyphens, and apostrophes as delimiters
    return ucwords($name, " \t\r\n\f\v-'");
}

// Validates and stores a photo attached to an announcement (PM Communications
// / BA Notifications). Returns the relative path (from UPLOAD_PATH) to store
// as announcements.image_url, or null if no file was submitted with this
// request. Throws on a submitted-but-invalid file so callers can surface a
// clear rejection message instead of silently dropping the image — mirrors
// the validation in project_manager/page_builder_api.php's upload_media.
function handleAnnouncementImageUpload(): ?string {
    if (empty($_FILES['image']['name'])) {
        return null;
    }
    $file = $_FILES['image'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Upload error ' . $file['error'] . '.');
    }

    $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    $ext     = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed)) {
        throw new Exception('Only jpg, png, gif, or webp images are allowed.');
    }
    if ($file['size'] > 5242880) {
        throw new Exception('Image must be under 5 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'])) {
        throw new Exception('Invalid image file detected.');
    }

    $dir = UPLOAD_PATH . 'announcements/';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $fname = time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . $fname)) {
        throw new Exception('Could not save the uploaded image.');
    }

    return 'announcements/' . $fname;
}

// Shared SQL fragment for the "Members by Status" announcement audience
// (used by both project_manager/communications.php and
// brand_ambassador/notifications.php so the recipient list and the live
// count shown before sending can never drift apart). $filter is one of
// 'Active' | 'Expired' | 'Expiring' | null (null = all members regardless
// of status). "Expiring" reuses the app's existing 7-day "Expiring Soon"
// window (project_manager/dashboard_content.php, cron/membership_expiry_notices.php).
function memberStatusWhereClause(?string $filter): string {
    switch ($filter) {
        case 'Active':
            return "m.membership_status = 'Active'";
        case 'Expired':
            return "m.membership_status = 'Expired'";
        case 'Expiring':
            return "m.membership_status = 'Active' AND m.membership_end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)";
        default:
            return "m.membership_status IN ('Active','Inactive','Expired','Suspended')"; // exclude Pending/Terminated — not confirmed/no-longer-real memberships
    }
}

// ============================================
// BRANCH FUNCTIONS
// ============================================

function getBranches($activeOnly = true) {
    $db = Database::getInstance();
    $sql = "SELECT branch_id, branch_name, branch_code, address, contact_number, email 
            FROM branches";
    if ($activeOnly) {
        $sql .= " WHERE is_active = 1";
    }
    $sql .= " ORDER BY branch_name";
    return $db->query($sql)->resultSet();
}

function getBranchName($branch_id) {
    $db = Database::getInstance();
    $result = $db->query("SELECT branch_name FROM branches WHERE branch_id = :branch_id")
                 ->bind(':branch_id', $branch_id)
                 ->single();
    return $result ? $result['branch_name'] : 'N/A';
}

// ============================================
// MEMBERSHIP FUNCTIONS
// ============================================

function getMembershipPlans($activeOnly = true) {
    $db = Database::getInstance();
    $sql = "SELECT plan_id, plan_name, plan_type, price, duration_months, description 
            FROM membership_plans";
    if ($activeOnly) {
        $sql .= " WHERE is_active = 1";
    }
    $sql .= " ORDER BY price";
    return $db->query($sql)->resultSet();
}

function getPlanName($plan_id) {
    $db = Database::getInstance();
    $result = $db->query("SELECT plan_name FROM membership_plans WHERE plan_id = :plan_id")
                 ->bind(':plan_id', $plan_id)
                 ->single();
    return $result ? $result['plan_name'] : 'No Plan';
}

// ============================================
// MEMBER FUNCTIONS
// ============================================

function getMemberData($userId) {
    $db = Database::getInstance();
    return $db->query("SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number,
                       b.branch_name, mp.plan_name, mp.price
                       FROM members m
                       JOIN users u ON m.user_id = u.user_id
                       LEFT JOIN branches b ON u.branch_id = b.branch_id
                       LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
                       WHERE m.user_id = :user_id")
                ->bind(':user_id', $userId)
                ->single();
}

function getMemberById($member_id) {
    $db = Database::getInstance();
    return $db->query("SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number,
                       b.branch_name, mp.plan_name, mp.price
                       FROM members m
                       JOIN users u ON m.user_id = u.user_id
                       LEFT JOIN branches b ON u.branch_id = b.branch_id
                       LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
                       WHERE m.member_id = :member_id")
                ->bind(':member_id', $member_id)
                ->single();
}

// Whether a member is currently in good standing (full access to interactive
// features: booking, rating, workout logging). Mirrors the banner logic in
// member/dashboard.php: the membership_status column alone isn't enough
// because nothing flips it to 'Expired' when membership_end_date passes.
// Accepts either a members row (array with 'membership_status' / optional
// 'membership_end_date') or a member_id.
function isMembershipActive($memberOrId): bool {
    $member = is_array($memberOrId) ? $memberOrId : getMemberById((int)$memberOrId);
    if (!$member) return false;

    if (($member['membership_status'] ?? '') !== 'Active') return false;

    $end_date = $member['membership_end_date'] ?? null;
    if ($end_date && strtotime($end_date) < strtotime(date('Y-m-d'))) return false;

    return true;
}

// Whether a member may have a personal trainer: an active PT package with
// sessions left, or an old Premium plan (features.trainer_sessions > 0) —
// the one rule in includes/pt_packages.php (jcMemberTrainerAccess), also used
// by My Schedule, trainer chat, ratings and plan refreshes. Trainer assignment
// uses it too, so a member without either never gets a primary_trainer_id.
// (The name is older than PT packages; it means "has trainer access".)
function isMemberPremium(int $member_id): bool {
    require_once __DIR__ . '/pt_packages.php';
    return jcMemberHasTrainerAccess($member_id);
}

// Emails every active member about a promotional plan. Called from
// api/payments.php whenever a PM creates a new promo or changes the price
// of an existing one. $originalPrice is optional — pass the previous
// amount to show a "was / now" comparison when a price actually changed.
function sendPromoBlastEmail($planId, $planName, $description, $amount, $promoEndDate, $originalPrice = null) {
    $db = Database::getInstance();
    $members = $db->query("SELECT user_id, email, first_name FROM users WHERE role_id = 4 AND is_active = 1")->resultSet();

    $sent = 0;
    foreach ($members as $m) {
        if (empty($m['email'])) continue;
        $body = renderPromotionalEmail($m['first_name'], $planName, $amount, $description, $promoEndDate, $originalPrice);
        if (sendEmail($m['email'], "New Offer: {$planName} - JC Fitness", $body)) {
            $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, status, sent_at, reference_type, reference_id, created_at)
                        VALUES (:uid, 'Email', :subject, :message, 'Sent', NOW(), 'promo', :pid, NOW())")
               ->bind(':uid', $m['user_id'])
               ->bind(':subject', "New Offer: {$planName}")
               ->bind(':message', "Check out our {$planName} promo!")
               ->bind(':pid', $planId)
               ->execute();
            $sent++;
        }
    }
    return $sent;
}

function getMembersByBranch($branch_id, $status = null) {
    $db = Database::getInstance();
    $sql = "SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number, mp.plan_name 
            FROM members m
            JOIN users u ON m.user_id = u.user_id
            LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
            WHERE u.branch_id = :branch_id";
    
    if ($status) {
        $sql .= " AND m.membership_status = :status";
    }
    
    $sql .= " ORDER BY m.created_at DESC";
    
    $query = $db->query($sql)->bind(':branch_id', $branch_id);
    if ($status) {
        $query->bind(':status', $status);
    }
    
    return $query->resultSet();
}

function getPendingMembers($branch_id = null) {
    $db = Database::getInstance();
    // + the latest PARQ health declaration (any_yes flag + answers) and the
    // parent/guardian (14–17) so staff see both before approving.
    $sql = "SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number, u.branch_id, mp.plan_name,
                   hd.any_yes AS parq_any_yes, hd.q1 AS parq_q1, hd.q2 AS parq_q2, hd.q3 AS parq_q3, hd.q4 AS parq_q4,
                   hd.q5 AS parq_q5, hd.q6 AS parq_q6, hd.q7 AS parq_q7,
                   g.guardian_name, g.guardian_phone
            FROM members m
            JOIN users u ON m.user_id = u.user_id
            LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
            LEFT JOIN member_health_declarations hd ON hd.declaration_id =
                 (SELECT MAX(h2.declaration_id) FROM member_health_declarations h2 WHERE h2.member_id = m.member_id)
            LEFT JOIN member_guardians g ON g.guardian_id =
                 (SELECT MAX(g2.guardian_id) FROM member_guardians g2 WHERE g2.member_id = m.member_id)
            WHERE m.membership_status = 'Pending'";
    
    if ($branch_id) {
        $sql .= " AND u.branch_id = :branch_id";
    }
    
    $sql .= " ORDER BY m.created_at DESC";
    
    $query = $db->query($sql);
    if ($branch_id) {
        $query->bind(':branch_id', $branch_id);
    }
    
    $result = $query->resultSet();

    return $result;
}

function getActiveMembers($branch_id = null) {
    $db = Database::getInstance();
    $sql = "SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number, mp.plan_name 
            FROM members m
            JOIN users u ON m.user_id = u.user_id
            LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
            WHERE m.membership_status = 'Active'";
    
    if ($branch_id) {
        $sql .= " AND u.branch_id = :branch_id";
    }
    
    $sql .= " ORDER BY m.created_at DESC";
    
    $query = $db->query($sql);
    if ($branch_id) {
        $query->bind(':branch_id', $branch_id);
    }
    
    return $query->resultSet();
}

/**
 * The approve/reject rule for a pending registration: only members with status
 * Pending, and only by a Brand Ambassador of the member's own branch (branch read
 * from the DB, never from the request). Approval is a BA task — any other role,
 * the Project Manager included, is refused.
 * Returns null when the action is allowed, else a message for the user.
 * $lock: SELECT … FOR UPDATE — call inside the caller's transaction so the
 * status can't change between this check and the update.
 */
function jcPendingMemberActionError($member_id, $actor_id, $actor_role, $verb = 'approve', $lock = false) {
    if ($actor_role !== 'brand_ambassador') {
        return "Only the member's Club Admin can {$verb} a registration.";
    }
    $db = Database::getInstance();
    $m = $db->query("SELECT m.membership_status, u.branch_id FROM members m JOIN users u ON u.user_id = m.user_id
                     WHERE m.member_id = :mid" . ($lock ? ' FOR UPDATE' : ''))
            ->bind(':mid', (int)$member_id)->single();
    if (!$m) return 'Member not found.';
    $actor = $db->query("SELECT branch_id FROM users WHERE user_id = :uid AND is_active = 1")->bind(':uid', (int)$actor_id)->single();
    if (!$actor || empty($actor['branch_id']) || (int)$actor['branch_id'] !== (int)$m['branch_id']) {
        return "You can only {$verb} members of your own branch.";
    }
    if ($m['membership_status'] !== 'Pending') {
        $past = $verb === 'approve' ? 'approved' : ($verb === 'reject' ? 'rejected' : $verb . 'ed');
        return "Only Pending members can be {$past} — this member is {$m['membership_status']}.";
    }
    return null;
}

// Approve member. $admin_id / $actor_role = the acting staff user. Every rule is
// enforced here so every caller is covered — a refusal changes nothing and sends nothing:
//   - Pending member of the BA's own branch (jcPendingMemberActionError);
//   - $payment_confirmed: the BA ticked "I checked this payment in the GCash/bank account";
//   - the member's Pending payment passes jcPaymentConfirmError() (method, reference,
//     amount = plan price, unused reference). A proof screenshot is NOT required here: the
//     BA confirms the money in the account itself, so a missing proof never blocks approval.
// $entry (optional, from the approval screen): ['payment_method', 'reference_number',
// 'proof_path'|null] — completes the member's Pending payment (proof kept when none is
// given) or, if there is none, creates it; saved only if the approval goes through.
function approveMember($member_id, $admin_id, $actor_role, $payment_confirmed = false, ?array $entry = null) {
    require_once __DIR__ . '/payment_proofs.php';
    require_once __DIR__ . '/plan_pricing.php';
    require_once __DIR__ . '/rental_payments.php';   // jcRentalReady(): payments.payment_category exists
    $db  = Database::getInstance();
    $pdo = $db->getConnection(); // raw PDO — needed for stored proc calls

    // ----------------------------------------------------------------
    // PHASE 1: Core approval inside a transaction
    // (Trainer assignment is done AFTER commit — see Phase 2 below)
    // ----------------------------------------------------------------
    try {
        $db->beginTransaction();

        $refused = jcPendingMemberActionError($member_id, $admin_id, $actor_role, 'approve', true);
        if ($refused === null && !$payment_confirmed) {
            $refused = 'Tick "I checked this payment in the GCash/bank account" to approve.';
        }
        if ($refused !== null) {
            $db->rollback();
            return ['success' => false, 'message' => $refused];
        }

        // The payment approval confirms: the member's latest Pending membership payment,
        // completed or created from $entry when the BA entered details.
        $plan = $db->query("SELECT m.membership_plan_id, mp.price FROM members m LEFT JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
                            WHERE m.member_id = :mid")->bind(':mid', $member_id)->single();
        $ptCat = jcRentalReady() ? " AND payment_category = 'Membership'" : '';   // a PT package is never the sign-up payment
        $findPending = fn() => $db->query("SELECT * FROM payments WHERE member_id = :mid AND payment_status = 'Pending'{$ptCat}
                                           ORDER BY created_at DESC, payment_id DESC LIMIT 1 FOR UPDATE")
                                  ->bind(':mid', $member_id)->single();
        $latestPayment = $findPending();
        if ($entry !== null) {
            $ref = trim((string)($entry['reference_number'] ?? ''));
            if ($latestPayment) {
                $db->query("UPDATE payments SET payment_method = :m, reference_number = :r,
                                   proof_of_payment = COALESCE(:p, proof_of_payment), notes = CONCAT(IFNULL(notes,''), '\nPayment details entered at approval.')
                            WHERE payment_id = :pid")
                   ->bind(':m', $entry['payment_method'])->bind(':r', $ref)->bind(':p', $entry['proof_path'] ?? null)
                   ->bind(':pid', $latestPayment['payment_id'])->execute();
            } else {
                // a new member's first payment: the plan + the one-time sign-up fees
                $feeTotal = jcPricingReady() ? jcSignupFeesTotal() : 0.0;
                $db->query("INSERT INTO payments (member_id, receipt_number, amount, " . (jcPricingReady() ? 'fee_amount, list_price, ' : '') . "payment_date, payment_method, payment_status,
                                                  proof_of_payment, reference_number, plan_id, notes, processed_by, created_at)
                            VALUES (:mid, :rcpt, :amt, " . (jcPricingReady() ? ':fee, :lp, ' : '') . "CURDATE(), :m, 'Pending', :p, :r, :plan, 'Payment details entered at approval.', :uid, NOW())")
                   ->bind(':mid', $member_id)->bind(':rcpt', 'RCT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4))))
                   ->bind(':amt', round((float)($plan['price'] ?? 0) + $feeTotal, 2))->bind(':m', $entry['payment_method'])->bind(':p', $entry['proof_path'] ?? null)
                   ->bind(':r', $ref)->bind(':plan', $plan['membership_plan_id'] ?? null)->bind(':uid', $admin_id);
                if (jcPricingReady()) $db->bind(':fee', $feeTotal)->bind(':lp', $plan['price'] ?? null);
                $db->execute();
            }
            $latestPayment = $findPending();
        }
        // Expected amount (includes/payment_proofs.php jcPaymentExpected): the price it was sold at —
        // or, for an older row, the plan / chosen length's price — plus the one-time sign-up fees and
        // any discount / extra charge. An older sign-up saved before fee_amount existed may include
        // today's fees without saying so.
        $termMonths = (int)($latestPayment['term_months'] ?? 0);
        $payError = $latestPayment
            ? jcPaymentRowConfirmError($latestPayment, $plan['membership_plan_id'] ?? null, true, false)
            : 'This member has no pending payment — enter the payment details first.';
        if ($payError !== null) {
            $db->rollback();
            return ['success' => false, 'message' => $payError, 'payment_error' => true];
        }

        // Get member's plan
        $memberInfo = $db->query("SELECT m.*, mp.plan_name, mp.price AS plan_price, mp.features, mp.duration_months, mp.plan_type
                                  FROM members m
                                  JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
                                  WHERE m.member_id = :member_id")
                         ->bind(':member_id', $member_id)
                         ->single();

        $duration_months = $termMonths > 0 ? $termMonths : (int)($memberInfo['duration_months'] ?? 1);
        $start_date      = date('Y-m-d');
        $end_date        = date('Y-m-d', strtotime("+{$duration_months} months"));

        $rfid = 'RFID' . time() . rand(100, 999);

        // Determine premium status for return value only
        $features        = json_decode($memberInfo['features'] ?? '{}', true);
        $trainer_sessions = (int)($features['trainer_sessions'] ?? 0);
        $is_premium      = $trainer_sessions > 0;

        // Activate the member
        $db->query("UPDATE members SET
                        membership_status     = 'Active',
                        payment_status        = 'Paid',
                        approved_by           = :admin_id,
                        approved_at           = NOW(),
                        rfid_tag              = :rfid,
                        membership_start_date = :start_date,
                        membership_end_date   = :end_date,
                        next_payment_due      = :next_due
                    WHERE member_id = :member_id")
           ->bind(':admin_id',   $admin_id)
           ->bind(':rfid',       $rfid)
           ->bind(':start_date', $start_date)
           ->bind(':end_date',   $end_date)
           ->bind(':next_due',   $end_date)
           ->bind(':member_id',  $member_id)
           ->execute();

        // Fetch user_id + email/first_name + accepted terms version (needed
        // for the membership contract email sent below)
        $member = $db->query("SELECT m.user_id, u.email, u.first_name, u.terms_version_id, tv.version_label, tv.body_html
                              FROM members m
                              JOIN users u ON u.user_id = m.user_id
                              LEFT JOIN terms_versions tv ON tv.version_id = u.terms_version_id
                              WHERE m.member_id = :member_id")
                     ->bind(':member_id', $member_id)
                     ->single();

        // Activate user account
        $db->query("UPDATE users SET is_active = 1, email_verified = 1 WHERE user_id = :user_id")
           ->bind(':user_id', $member['user_id'])
           ->execute();

        // ── Payment synchronisation ──────────────────────────────────────
        // Approval confirms the payment checked above ($latestPayment, which
        // passed jcPaymentConfirmError): mark it Completed and record who
        // confirmed it and when — in the SAME transaction as the activation.
        // (No payment, no approval: the old placeholder Cash payment is gone.)
        $db->query("
            UPDATE payments
            SET    payment_status = 'Completed',
                   verified_by   = :admin_id,
                   verified_at   = NOW(),
                   notes         = CONCAT(IFNULL(notes,''), '\nConfirmed by the Club Admin on member approval.')
            WHERE  payment_id    = :payment_id AND payment_status = 'Pending'
        ")
        ->bind(':admin_id',   $admin_id)
        ->bind(':payment_id', $latestPayment['payment_id'])
        ->execute();
        if ($db->rowCount() === 0) {
            throw new Exception("Payment sync failed: could not mark payment #{$latestPayment['payment_id']} as Completed. Approval aborted.");
        }
        // ── End payment synchronisation ───────────────────────────────────

        // The plan's contract (monthly plans) or paid-in-full term starts today (includes/plan_pricing.php)
        jcContractApply((int)$member_id, (int)($memberInfo['membership_plan_id'] ?? 0), $start_date, $end_date,
                        isset($latestPayment['list_price']) && $latestPayment['list_price'] !== null ? (float)$latestPayment['list_price'] : (float)($memberInfo['plan_price'] ?? 0));

        // Approval notification (trainer name appended later if assigned)
        $message  = "Your membership has been approved! Your RFID tag is: {$rfid}\n";
        $message .= "Membership valid until: " . date('F j, Y', strtotime($end_date));

        $db->query("INSERT INTO notifications
                        (user_id, notification_type, subject, message, reference_type, reference_id)
                    VALUES (:user_id, 'Email', 'Membership Approved!', :message, 'approval', :member_id)")
           ->bind(':user_id',   $member['user_id'])
           ->bind(':message',   $message)
           ->bind(':member_id', $member_id)
           ->execute();

        $db->commit();

    } catch (Exception $e) {
        $db->rollback();
        error_log("Approve member error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to approve member: ' . $e->getMessage()];
    }

    // ----------------------------------------------------------------
    // Post-commit: workout program + membership contract email.
    //
    // Deliberately OUTSIDE the try/catch above (same reason as Phase 2
    // below): buildWorkoutProgramFromTemplate() (called from
    // autoGenerateWorkoutForMember()) opens its own transaction on this
    // same PDO connection. Calling it — or letting anything else throw —
    // while still inside the try/catch would hit that block's
    // $db->rollback(), which throws "There is no active transaction"
    // since we already committed, turning an already-successful approval
    // into an uncaught fatal error. Running it after the try/catch closes
    // means a failure here can't undo or crash the approval that already
    // landed in the database.
    // ----------------------------------------------------------------
    try {
        autoGenerateWorkoutForMember($member_id);
    } catch (Exception $e) {
        // Approval itself already committed successfully — a failure here
        // must not be reported back as a failed approval.
        error_log("approveMember post-commit step failed for member_id={$member_id}: " . $e->getMessage());
    }

    // ----------------------------------------------------------------
    // PHASE 2: Trainer auto-assignment (PREMIUM members only)
    //
    // Basic plan members have no access to a personal trainer so this
    // block is skipped entirely for them.
    //
    // For premium members we use $pdo->exec() instead of the
    // query/bind wrapper because auto_assign_trainer_to_member
    // internally calls auto_generate_member_sessions (a nested CALL),
    // producing multiple result sets that PDO prepared statements
    // cannot handle with EMULATE_PREPARES = false.
    // Integer-casting the IDs prevents SQL-injection risk.
    // ----------------------------------------------------------------
    $trainer_assigned = null;

    if ($is_premium) {
        try {
            $safe_member_id = (int)$member_id;
            $safe_admin_id  = (int)$admin_id;

            $pdo->exec("CALL auto_assign_trainer_to_member({$safe_member_id}, {$safe_admin_id})");

            // Drain all result sets the proc may have produced so the
            // PDO connection is clean for subsequent queries.
            do { } while ($pdo->query("SELECT 1")->nextRowset() === true);

            // Read back the assigned trainer
            $check = $db->query("SELECT primary_trainer_id FROM members WHERE member_id = :member_id")
                        ->bind(':member_id', $member_id)
                        ->single();

            if (!empty($check['primary_trainer_id'])) {
                $trainer_assigned = $check['primary_trainer_id'];

                // Append trainer note to the approval notification
                $db->query("UPDATE notifications
                            SET message = CONCAT(message, '\nA trainer has been assigned to you based on your fitness goals.')
                            WHERE user_id        = :user_id
                              AND reference_type = 'approval'
                              AND reference_id   = :member_id
                            ORDER BY created_at DESC
                            LIMIT 1")
                   ->bind(':user_id',   $member['user_id'])
                   ->bind(':member_id', $member_id)
                   ->execute();
            }

        } catch (Exception $te) {
            // Trainer assignment failure must NOT undo the approval.
            // Admin can assign manually from the member detail page.
            error_log("Trainer auto-assign warning for member {$member_id}: " . $te->getMessage());
        }
    }

    // ----------------------------------------------------------------
    // PHASE 3: final contract PDF + "Approved & Active" email — last, so the
    // PDF carries the RFID and the coach from Phase 2. Replaces the old
    // contract email. Queued like every page email: the Brand Ambassador
    // doesn't wait on Gmail, and a failed send is retried. A failure here is
    // logged (member id only) and never affects the approval.
    // ----------------------------------------------------------------
    try {
        require_once __DIR__ . '/registration_pdf.php';
        $pdfPath = jcGenerateMemberPdf((int)$member_id, 'final', ['staff_user_id' => (int)$admin_id]);
        $first = html_entity_decode((string)$member['first_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $body  = renderMembershipApprovedEmail($first, $memberInfo['plan_name'] ?? '', $rfid,
                                               date('F j, Y', strtotime($end_date)), APP_URL . '/member/dashboard.php');
        $sent  = queueEmail($member['email'], 'Your JC Fitness Membership is Approved & Active', $body, null,
                            $pdfPath ? [['path' => $pdfPath, 'name' => 'JC-Fitness-Membership-Agreement-Final.pdf']] : []);
        if (!$sent) error_log("Approval email not queued: member_id={$member_id}");
    } catch (Throwable $e) {
        error_log("Approval PDF/email failed: member_id={$member_id} (" . get_class($e) . ')');
    }

    return [
        'success'          => true,
        'rfid'             => $rfid,
        'trainer_assigned' => $trainer_assigned,
        'is_premium'       => $is_premium,
        'expiry_date'      => $end_date,
    ];
}

// The one renewal rule: a plan payment extends the membership from the LATER
// of (current end date, payment date) by the plan's duration_months. Pure —
// shared by extendMembershipFromPayment() and the end-date backfill script.
function membershipExtendedEnd(?string $current_end, string $payment_date, int $months): string {
    $from = ($current_end && $current_end > $payment_date) ? $current_end : $payment_date;
    return date('Y-m-d', strtotime("+{$months} months", strtotime($from)));
}

// Extends the member's end date (and next_payment_due) for one plan payment,
// using the PAYMENT's plan, length (payments.term_months when the member chose
// one, else the plan's duration_months) and payment date, then records the
// contract / term it paid for (jcContractApply, includes/plan_pricing.php).
// No transaction of its own — every caller already runs inside one. Returns the
// new end date, or null when the payment has no plan (a PT package, a venue
// rental: nothing to extend). Callers set status / payment_status themselves.
function extendMembershipFromPayment($payment_id): ?string {
    require_once __DIR__ . '/plan_pricing.php';
    $db = Database::getInstance();
    $row = $db->query("SELECT p.*, mp.duration_months, mp.price AS plan_price, m.membership_end_date
                       FROM payments p
                       JOIN members m ON p.member_id = m.member_id
                       LEFT JOIN membership_plans mp ON p.plan_id = mp.plan_id
                       WHERE p.payment_id = :pid")
              ->bind(':pid', (int)$payment_id)
              ->single();
    if (!$row || empty($row['plan_id']) || (int)$row['duration_months'] <= 0) return null;
    if (in_array($row['payment_category'] ?? 'Membership', ['PT Package', 'Rental'], true)) return null;

    $months  = (int)($row['term_months'] ?? 0) > 0 ? (int)$row['term_months'] : (int)$row['duration_months'];
    $from    = ($row['membership_end_date'] && $row['membership_end_date'] > $row['payment_date']) ? $row['membership_end_date'] : $row['payment_date'];
    $new_end = membershipExtendedEnd($row['membership_end_date'], $row['payment_date'], $months);
    // Start date — the one place this is decided for every payment path: a membership
    // that had lapsed at the payment date (end before it, or no end) starts a new period
    // on the payment date; one still running keeps its start date.
    $lapsed = empty($row['membership_end_date']) || $row['membership_end_date'] < $row['payment_date'];
    $q = $db->query("UPDATE members
                     SET membership_end_date = :end, next_payment_due = :end2"
                       . ($lapsed ? ", membership_start_date = :start" : "") . "
                     WHERE member_id = :mid")
            ->bind(':end', $new_end)->bind(':end2', $new_end)
            ->bind(':mid', $row['member_id']);
    if ($lapsed) $q->bind(':start', $row['payment_date']);
    $q->execute();
    jcContractApply((int)$row['member_id'], (int)$row['plan_id'], date('Y-m-d', strtotime($from)), $new_end,
                    isset($row['list_price']) && $row['list_price'] !== null ? (float)$row['list_price'] : (float)$row['plan_price']);
    return $new_end;
}

// ============================================
// TRAINER FUNCTIONS
// ============================================

function getTrainersByBranch($branch_id) {
    $db = Database::getInstance();
    return $db->query("SELECT t.*, u.first_name, u.last_name, u.email, u.contact_number 
                       FROM trainers t
                       JOIN users u ON t.user_id = u.user_id
                       WHERE t.branch_id = :branch_id AND t.is_active = 1
                       ORDER BY u.first_name")
              ->bind(':branch_id', $branch_id)
              ->resultSet();
}

// ============================================
// SMART TRAINER MATCHING FUNCTIONS
// ============================================

// ============================================
// MEMBER TIME PREFERENCE PARSING
// ============================================
// members.preferred_workout_time is stored as a label carrying its own hour
// range, e.g. "Morning (6AM-9AM)", "Late Evening (9PM-12AM)" (see the
// dropdown in register.php). Returns ['start_hour' => int, 'end_hour' => int]
// in 24-hour time (end_hour may exceed 24 for ranges crossing midnight), or
// null if the label has no parseable range so callers can skip the check
// instead of false-matching against it.
function parsePreferredTimeWindow(?string $label): ?array {
    if (!$label || !preg_match('/\(\s*(\d{1,2})\s*(AM|PM)\s*-\s*(\d{1,2})\s*(AM|PM)\s*\)/i', $label, $m)) {
        return null;
    }
    $to24 = function ($hour, $meridiem) {
        $hour = (int)$hour % 12;
        return strtoupper($meridiem) === 'PM' ? $hour + 12 : $hour;
    };
    $start_hour = $to24($m[1], $m[2]);
    $end_hour   = $to24($m[3], $m[4]);
    if ($end_hour <= $start_hour) $end_hour += 24;
    return ['start_hour' => $start_hour, 'end_hour' => $end_hour];
}

// ============================================
// AVAILABILITY CHECK FUNCTION
// ============================================
function getTrainerAvailability($trainer_id, $date) {
    $db = Database::getInstance();
    
    // Get day of week
    $day_of_week = date('l', strtotime($date));
    
    // Get trainer's regular schedule
    $schedule = $db->query("SELECT start_time, end_time FROM trainer_availability 
                            WHERE trainer_id = :trainer_id AND day_of_week = :day_of_week")
                   ->bind(':trainer_id', $trainer_id)
                   ->bind(':day_of_week', $day_of_week)
                   ->resultSet();
    
    // Check for special hours
    $special = $db->query("SELECT start_time, end_time, is_available FROM trainer_special_hours 
                           WHERE trainer_id = :trainer_id AND special_date = :date")
                  ->bind(':trainer_id', $trainer_id)
                  ->bind(':date', $date)
                  ->single();
    
    if ($special) {
        if ($special['is_available'] == 0) {
            return []; // Not available on this date
        }
        // Override with special hours
        $schedule = [['start_time' => $special['start_time'], 'end_time' => $special['end_time']]];
    }
    
    if (empty($schedule)) {
        return [];
    }
    
    // Get already booked sessions
    $booked = $db->query("SELECT start_time FROM sessions 
                          WHERE trainer_id = :trainer_id 
                          AND session_date = :date 
                          AND status IN ('Scheduled', 'Confirmed')")
                 ->bind(':trainer_id', $trainer_id)
                 ->bind(':date', $date)
                 ->resultSet();
    
    $booked_times = array_column($booked, 'start_time');
    
    // Generate available time slots (hourly slots)
    $available_slots = [];
    foreach ($schedule as $slot) {
        $start = strtotime($slot['start_time']);
        $end = strtotime($slot['end_time']);
        
        while ($start < $end) {
            $time_slot = date('H:i:s', $start);
            if (!in_array($time_slot, $booked_times)) {
                $available_slots[] = $time_slot;
            }
            $start = strtotime('+60 minutes', $start);
        }
    }
    
    sort($available_slots);
    return $available_slots;
}

// Alias for backward compatibility
function getAvailableTimeSlots($trainer_id, $date) {
    return getTrainerAvailability($trainer_id, $date);
}

// ============================================
// SESSION BOOKING FUNCTIONS
// ============================================

function bookSession($member_id, $trainer_id, $date, $time, $type = 'Personal Training') {
    $db = Database::getInstance();
    
    try {
        $db->beginTransaction();
        
        // Calculate end time
        $start_time = $time;
        $end_time = date('H:i:s', strtotime($time) + (60 * 60)); // 1 hour sessions
        
        // Check if slot is still available
        $existing = $db->query("SELECT session_id FROM sessions 
                                WHERE trainer_id = :trainer_id AND session_date = :date AND start_time = :start_time 
                                AND status IN ('Scheduled', 'Confirmed')")
                       ->bind(':trainer_id', $trainer_id)
                       ->bind(':date', $date)
                       ->bind(':start_time', $start_time)
                       ->single();
        
        if ($existing) {
            $db->rollback();
            return ['success' => false, 'message' => 'Time slot no longer available'];
        }

        // Get trainer name for notification
        $trainer = $db->query("SELECT u.first_name, u.last_name FROM trainers t
                               JOIN users u ON t.user_id = u.user_id
                               WHERE t.trainer_id = :trainer_id")
                      ->bind(':trainer_id', $trainer_id)
                      ->single();
        
        // Create booking
        $db->query("INSERT INTO sessions (member_id, trainer_id, session_date, start_time, end_time, session_type, status, created_by) 
                    VALUES (:member_id, :trainer_id, :session_date, :start_time, :end_time, :session_type, 'Scheduled', :created_by)")
           ->bind(':member_id', $member_id)
           ->bind(':trainer_id', $trainer_id)
           ->bind(':session_date', $date)
           ->bind(':start_time', $start_time)
           ->bind(':end_time', $end_time)
           ->bind(':session_type', $type)
           ->bind(':created_by', $_SESSION['user_id'] ?? $member_id)
           ->execute();
        
        $session_id = $db->lastInsertId();
        
        // Get member for notification
        $member = $db->query("SELECT u.user_id, u.first_name FROM members m
                              JOIN users u ON m.user_id = u.user_id
                              WHERE m.member_id = :member_id")
                     ->bind(':member_id', $member_id)
                     ->single();
        
        // Send confirmation to member
        $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id) 
                    VALUES (:user_id, 'In-App', 'Session Confirmed', 
                    :message, 'session', :session_id)")
           ->bind(':user_id', $member['user_id'])
           ->bind(':message', "Your session with {$trainer['first_name']} {$trainer['last_name']} on " . date('F j, Y', strtotime($date)) . " at {$time} is confirmed.")
           ->bind(':session_id', $session_id)
           ->execute();
        
        $db->commit();
        
        return ['success' => true, 'session_id' => $session_id];
        
    } catch (Exception $e) {
        $db->rollback();
        error_log("Booking error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to book session'];
    }
}

function getMemberSessions($member_id, $limit = 10) {
    $db = Database::getInstance();
    return $db->query("SELECT s.*, CONCAT(tu.first_name, ' ', tu.last_name) as trainer_name
                       FROM sessions s
                       LEFT JOIN trainers t ON s.trainer_id = t.trainer_id
                       LEFT JOIN users tu ON t.user_id = tu.user_id
                       WHERE s.member_id = :member_id
                       ORDER BY s.session_date DESC, s.start_time DESC
                       LIMIT :limit")
              ->bind(':member_id', $member_id)
              ->bind(':limit', $limit, PDO::PARAM_INT)
              ->resultSet();
}

function getUpcomingSessions($member_id, $limit = 5) {
    $db = Database::getInstance();
    return $db->query("SELECT s.*, CONCAT(tu.first_name, ' ', tu.last_name) as trainer_name
                       FROM sessions s
                       LEFT JOIN trainers t ON s.trainer_id = t.trainer_id
                       LEFT JOIN users tu ON t.user_id = tu.user_id
                       WHERE s.member_id = :member_id AND s.session_date >= CURDATE()
                       ORDER BY s.session_date, s.start_time
                       LIMIT :limit")
              ->bind(':member_id', $member_id)
              ->bind(':limit', $limit, PDO::PARAM_INT)
              ->resultSet();
}

// ============================================
// ATTENDANCE FUNCTIONS
// ============================================

function getMemberAttendance($member_id, $days = 30) {
    $db = Database::getInstance();
    return $db->query("SELECT * FROM attendance_logs 
                       WHERE member_id = :member_id 
                       AND access_time >= DATE_SUB(NOW(), INTERVAL :days DAY)
                       ORDER BY access_time DESC")
              ->bind(':member_id', $member_id)
              ->bind(':days', $days)
              ->resultSet();
}

function getTodayAttendance($branch_id = null) {
    $db = Database::getInstance();
    $sql = "SELECT a.*, CONCAT(u.first_name, ' ', u.last_name) as member_name, m.member_code
            FROM attendance_logs a
            LEFT JOIN members m ON a.member_id = m.member_id
            LEFT JOIN users u ON m.user_id = u.user_id
            WHERE DATE(a.access_time) = CURDATE()";
    
    if ($branch_id) {
        $sql .= " AND a.branch_id = :branch_id";
    }
    
    $sql .= " ORDER BY a.access_time DESC";
    
    $query = $db->query($sql);
    if ($branch_id) {
        $query->bind(':branch_id', $branch_id);
    }
    
    return $query->resultSet();
}

// RFID Sync (called by API)
function syncRFIDAttendance($rfid_tag, $branch_id, $gate = null) {
    $db = Database::getInstance();
    
    // Find member by RFID
    $member = $db->query("SELECT member_id, membership_status, payment_status FROM members WHERE rfid_tag = :rfid")
                 ->bind(':rfid', $rfid_tag)
                 ->single();
    
    $status = 'Denied';
    $reason = null;
    
    if ($member) {
        if ($member['membership_status'] == 'Active' && $member['payment_status'] == 'Paid') {
            $status = 'Granted';
        } else {
            $reason = $member['membership_status'] == 'Active' ? 'Payment overdue' : 'Membership inactive';
        }
    } else {
        $reason = 'Invalid RFID';
    }
    
    // Determine access type based on last entry
    $access_type = 'Entry';
    if ($status == 'Granted' && $member) {
        $last = $db->query("SELECT access_type FROM attendance_logs 
                            WHERE member_id = :member_id AND DATE(access_time) = CURDATE()
                            ORDER BY access_time DESC LIMIT 1")
                   ->bind(':member_id', $member['member_id'])
                   ->single();
        
        if ($last && $last['access_type'] == 'Entry') {
            $access_type = 'Exit';
        }
    }
    
    // Log attendance
    $db->query("INSERT INTO attendance_logs (member_id, branch_id, access_type, access_time, rfid_used, gate, status, reason_denied) 
                VALUES (:member_id, :branch_id, :access_type, NOW(), :rfid, :gate, :status, :reason)")
       ->bind(':member_id', $member ? $member['member_id'] : null)
       ->bind(':branch_id', $branch_id)
       ->bind(':access_type', $access_type)
       ->bind(':rfid', $rfid_tag)
       ->bind(':gate', $gate)
       ->bind(':status', $status)
       ->bind(':reason', $reason)
       ->execute();
    
    return [
        'status' => $status,
        'reason' => $reason,
        'access_type' => $access_type,
        'timestamp' => date('Y-m-d H:i:s')
    ];
}

// ============================================
// PAYMENT FUNCTIONS
// ============================================

function getMemberPayments($member_id, $limit = 5) {
    $db = Database::getInstance();
    return $db->query("SELECT p.*, mp.plan_name 
                       FROM payments p
                       LEFT JOIN membership_plans mp ON p.plan_id = mp.plan_id
                       WHERE p.member_id = :member_id
                       ORDER BY p.payment_date DESC
                       LIMIT :limit")
              ->bind(':member_id', $member_id)
              ->bind(':limit', $limit, PDO::PARAM_INT)
              ->resultSet();
}

// The active Terms & Conditions version: the latest effective_date on or
// before today (a version dated in the future isn't live yet), with its
// numbered items (terms_version_items) — the single source for the sign-up
// form, Auth::register() and the member PDF. Returns null if none exists
// (callers fall back gracefully: terms_version_id stays NULL).
function jcActiveTermsVersion(): ?array {
    try {
        $db = Database::getInstance();
        $v = $db->query("SELECT version_id, version_label, effective_date, body_html
                         FROM terms_versions
                         WHERE effective_date <= CURDATE()
                         ORDER BY effective_date DESC, version_id DESC LIMIT 1")->single();
        if (!$v) return null;
        $v['items'] = array_column($db->query("SELECT item_no, item_text FROM terms_version_items
                                               WHERE version_id = :v ORDER BY item_no")
                                      ->bind(':v', $v['version_id'])->resultSet(), 'item_text', 'item_no');
        return $v;
    } catch (Exception $e) {
        error_log("jcActiveTermsVersion error: " . $e->getMessage());
        return null;
    }
}

function generateReceiptNumber() {
    $db = Database::getInstance();
    $year = date('Y');
    $result = $db->query("SELECT COUNT(*) as count FROM payments WHERE receipt_number LIKE 'RCT-{$year}-%'")->single();
    $next = ($result['count'] ?? 0) + 1;
    return 'RCT-' . $year . '-' . str_pad($next, 4, '0', STR_PAD_LEFT);
}

// ============================================
// NOTIFICATION FUNCTIONS
// ============================================

function getUserNotifications($user_id, $limit = 10) {
    $db = Database::getInstance();
    return $db->query("SELECT * FROM notifications 
                       WHERE user_id = :user_id 
                       ORDER BY created_at DESC 
                       LIMIT :limit")
              ->bind(':user_id', $user_id)
              ->bind(':limit', $limit, PDO::PARAM_INT)
              ->resultSet();
}

function markNotificationRead($notification_id, $user_id) {
    $db = Database::getInstance();
    return $db->query("UPDATE notifications SET status = 'Read', read_at = NOW()
                       WHERE notification_id = :notification_id AND user_id = :user_id")
              ->bind(':notification_id', $notification_id)
              ->bind(':user_id', $user_id)
              ->execute();
}

function getUnreadCount($user_id) {
    $db = Database::getInstance();
    // In-App only: this feeds every bell/sidebar badge the user actually
    // clicks through. Email/SMS rows are delivery-tracking records (their
    // 'status' means "was it sent", not "did the user read it") and never
    // transition to 'Read', so including them here left the badge permanently
    // inflated by notifications the user has no in-app way to dismiss.
    $result = $db->query("SELECT COUNT(*) as count FROM notifications
                          WHERE user_id = :user_id AND notification_type = 'In-App' AND status != 'Read'")
                 ->bind(':user_id', $user_id)
                 ->single();
    return $result['count'];
}

// ============================================
// WORKOUT PROGRAM FUNCTIONS
// ============================================

function getActiveWorkoutProgram($member_id) {
    $db = Database::getInstance();
    return $db->query("SELECT wp.*, 
                       COUNT(wd.day_id) as total_days
                       FROM workout_programs wp
                       LEFT JOIN workout_days wd ON wp.program_id = wd.program_id
                       WHERE wp.member_id = :member_id AND wp.is_active = 1
                       GROUP BY wp.program_id
                       ORDER BY wp.created_at DESC LIMIT 1")
              ->bind(':member_id', $member_id)
              ->single();
}

function getWorkoutDays($program_id) {
    $db = Database::getInstance();
    return $db->query("SELECT * FROM workout_days WHERE program_id = :program_id ORDER BY day_number")
              ->bind(':program_id', $program_id)
              ->resultSet();
}

function getWorkoutExercises($day_id) {
    $db = Database::getInstance();
    return $db->query("SELECT we.*, e.exercise_name, e.instructions,
                       eq.equipment_name
                       FROM workout_exercises we
                       JOIN exercises e ON we.exercise_id = e.exercise_id
                       LEFT JOIN equipment_types eq ON e.equipment_id = eq.equipment_id
                       WHERE we.day_id = :day_id
                       ORDER BY we.order_number")
              ->bind(':day_id', $day_id)
              ->resultSet();
}

// ============================================
// DATABASE-DRIVEN WORKOUT GENERATION
// ============================================

/**
 * Get exercises from database based on criteria
 * Used by buildDayExercisesFromDB() for workout generation
 */
function getExercisesFromDB($db, $category_ids, $difficulty, $movement_type, $limit = 3, $exclude_ids = []) {
    // Convert category_ids array to comma-separated string
    $cats = implode(',', array_map('intval', $category_ids));
    $exclude_clause = !empty($exclude_ids) ? 'AND e.exercise_id NOT IN (' . implode(',', array_map('intval', $exclude_ids)) . ')' : '';
    
    $rows = $db->query("SELECT e.exercise_id, e.exercise_name, e.instructions, e.tips,
                         e.difficulty, e.movement_type, e.category_id,
                         ec.category_name, eq.equipment_name
                         FROM exercises e
                         LEFT JOIN exercise_categories ec ON e.category_id = ec.category_id
                         LEFT JOIN equipment_types eq ON e.equipment_id = eq.equipment_id
                         WHERE e.category_id IN ($cats)
                         AND e.difficulty <= :diff
                         AND e.movement_type = :mtype
                         $exclude_clause
                         ORDER BY RAND()
                         LIMIT " . (int)$limit)  // ← FIX: Use direct integer, not placeholder
               ->bind(':diff', $difficulty)
               ->bind(':mtype', $movement_type)
               ->resultSet();

    // Fallback: if not enough, relax movement_type filter
    if (count($rows) < $limit) {
        $found_ids = array_column($rows, 'exercise_id');
        $all_excl = array_merge($exclude_ids, $found_ids);
        $excl_cl = !empty($all_excl) ? 'AND e.exercise_id NOT IN (' . implode(',', array_map('intval', $all_excl)) . ')' : '';
        $needed = $limit - count($rows);
    $more = $db->query("SELECT e.exercise_id, e.exercise_name, e.instructions, e.tips,
                        e.difficulty, e.movement_type, e.category_id,
                        ec.category_name, eq.equipment_name
                        FROM exercises e
                        LEFT JOIN exercise_categories ec ON e.category_id = ec.category_id
                        LEFT JOIN equipment_types eq ON e.equipment_id = eq.equipment_id
                        WHERE e.category_id IN ($cats)
                        AND e.difficulty <= :diff
                        $excl_cl
                        ORDER BY RAND()
                        LIMIT " . (int)$needed)  // ← FIX HERE TOO
                    ->bind(':diff', $difficulty)
                    ->resultSet();
        $rows = array_merge($rows, $more);
    }
    return $rows;
}

/**
 * Build exercises for a specific day using database-driven selection
 */
function buildDayExercisesFromDB($db, $focus, $level, $goal, $repScheme, $restTime) {
    $exercises = [];
    $order = 1;
    $used_ids = [];
    
    $diff_map = ['beginner' => 'beginner', 'intermediate' => 'intermediate', 'advanced' => 'advanced'];
    $diff = $diff_map[$level] ?? 'beginner';
    
    $sets_main = $repScheme['sets'];
    $sets_sub = max(2, $repScheme['sets'] - 1);
    
    // Determine which categories to pull based on focus
    if (stripos($focus, 'push') !== false || stripos($focus, 'chest') !== false) {
        $compounds = getExercisesFromDB($db, [1], $diff, 'compound', 2, $used_ids);
        $used_ids = array_merge($used_ids, array_column($compounds, 'exercise_id'));
        $shoulders = getExercisesFromDB($db, [4], $diff, 'isolation', 1, $used_ids);
        $used_ids = array_merge($used_ids, array_column($shoulders, 'exercise_id'));
        $triceps = getExercisesFromDB($db, [6], $diff, 'isolation', 1, $used_ids);
        $used_ids = array_merge($used_ids, array_column($triceps, 'exercise_id'));
        $core = getExercisesFromDB($db, [7], $diff, 'isolation', 1, $used_ids);
        $pool = array_merge($compounds, $shoulders, $triceps, $core);
    } elseif (stripos($focus, 'pull') !== false || stripos($focus, 'back') !== false) {
        $compounds = getExercisesFromDB($db, [2], $diff, 'compound', 3, $used_ids);
        $used_ids = array_merge($used_ids, array_column($compounds, 'exercise_id'));
        $biceps = getExercisesFromDB($db, [5], $diff, 'isolation', 1, $used_ids);
        $used_ids = array_merge($used_ids, array_column($biceps, 'exercise_id'));
        $shoulders = getExercisesFromDB($db, [4], $diff, 'isolation', 1, $used_ids);
        $used_ids = array_merge($used_ids, array_column($shoulders, 'exercise_id'));
        $core = getExercisesFromDB($db, [7], $diff, 'isolation', 1, $used_ids);
        $pool = array_merge($compounds, $biceps, $shoulders, $core);
    } elseif (stripos($focus, 'leg') !== false || stripos($focus, 'lower') !== false) {
        $compounds = getExercisesFromDB($db, [3], $diff, 'compound', 3, $used_ids);
        $used_ids = array_merge($used_ids, array_column($compounds, 'exercise_id'));
        $isolations = getExercisesFromDB($db, [3], $diff, 'isolation', 2, $used_ids);
        $used_ids = array_merge($used_ids, array_column($isolations, 'exercise_id'));
        $core = getExercisesFromDB($db, [7], $diff, 'isolation', 1, $used_ids);
        $pool = array_merge($compounds, $isolations, $core);
    } elseif (stripos($focus, 'shoulder') !== false) {
        $compounds = getExercisesFromDB($db, [4], $diff, 'compound', 2, $used_ids);
        $used_ids = array_merge($used_ids, array_column($compounds, 'exercise_id'));
        $isolations = getExercisesFromDB($db, [4], $diff, 'isolation', 2, $used_ids);
        $used_ids = array_merge($used_ids, array_column($isolations, 'exercise_id'));
        $core = getExercisesFromDB($db, [7], $diff, 'isolation', 1, $used_ids);
        $pool = array_merge($compounds, $isolations, $core);
    } elseif (stripos($focus, 'upper') !== false) {
        $chest = getExercisesFromDB($db, [1], $diff, 'compound', 2, $used_ids);
        $used_ids = array_merge($used_ids, array_column($chest, 'exercise_id'));
        $back = getExercisesFromDB($db, [2], $diff, 'compound', 2, $used_ids);
        $used_ids = array_merge($used_ids, array_column($back, 'exercise_id'));
        $iso = getExercisesFromDB($db, [5, 6], $diff, 'isolation', 2, $used_ids);
        $pool = array_merge($chest, $back, $iso);
    } else {
        // Full body
        $chest = getExercisesFromDB($db, [1], $diff, 'compound', 1, $used_ids);
        $used_ids = array_merge($used_ids, array_column($chest, 'exercise_id'));
        $back = getExercisesFromDB($db, [2], $diff, 'compound', 1, $used_ids);
        $used_ids = array_merge($used_ids, array_column($back, 'exercise_id'));
        $legs = getExercisesFromDB($db, [3], $diff, 'compound', 1, $used_ids);
        $used_ids = array_merge($used_ids, array_column($legs, 'exercise_id'));
        $sh = getExercisesFromDB($db, [4], $diff, 'isolation', 1, $used_ids);
        $used_ids = array_merge($used_ids, array_column($sh, 'exercise_id'));
        $core = getExercisesFromDB($db, [7], $diff, 'isolation', 2, $used_ids);
        $pool = array_merge($chest, $back, $legs, $sh, $core);
    }
    
    foreach ($pool as $ex) {
        $sets = ($order <= 2) ? $sets_main : $sets_sub;
        $rest = ($order <= 2) ? $restTime + 20 : $restTime;
        $exercises[] = [
            'order' => $order,
            'exercise_id' => $ex['exercise_id'],
            'exercise_name' => $ex['exercise_name'],
            'category_name' => $ex['category_name'],
            'instructions' => $ex['instructions'],
            'sets' => $sets,
            'reps' => $repScheme['reps'],
            'rest_seconds' => $rest,
        ];
        $order++;
        if ($order > 6) break;
    }
    
    return $exercises;
}

/**
 * Get rep scheme from config
 */
function getRepSchemeFromConfig($goal, $level) {
    $schemes = [
        'muscle_gain' => ['beginner' => ['sets' => 3, 'reps' => '10-12'], 'intermediate' => ['sets' => 4, 'reps' => '8-12'], 'advanced' => ['sets' => 4, 'reps' => '6-10']],
        'weight_loss' => ['beginner' => ['sets' => 3, 'reps' => '12-15'], 'intermediate' => ['sets' => 4, 'reps' => '10-15'], 'advanced' => ['sets' => 4, 'reps' => '15-20']],
        'strength'    => ['beginner' => ['sets' => 3, 'reps' => '5-8'],   'intermediate' => ['sets' => 5, 'reps' => '5'],    'advanced' => ['sets' => 5, 'reps' => '3-5']],
        'endurance'   => ['beginner' => ['sets' => 2, 'reps' => '15-20'], 'intermediate' => ['sets' => 3, 'reps' => '15-20'], 'advanced' => ['sets' => 4, 'reps' => '15-20']],
        'toning'      => ['beginner' => ['sets' => 3, 'reps' => '12-15'], 'intermediate' => ['sets' => 3, 'reps' => '12-15'], 'advanced' => ['sets' => 4, 'reps' => '12-15']],
    ];
    return $schemes[$goal][$level] ?? $schemes['muscle_gain']['intermediate'];
}

/**
 * Get rest time from config
 */
function getRestTimeFromConfig($goal) {
    $restTimes = ['strength' => 120, 'muscle_gain' => 75, 'weight_loss' => 45, 'endurance' => 35, 'toning' => 45];
    return $restTimes[$goal] ?? 60;
}

/**
 * Get all active named workout split templates (for the member-facing picker).
 * Replaces the old fixed 3/4/5/6-day arrays — members now pick a named split
 * (e.g. "Push Pull Legs") and the day count comes from the template itself.
 *
 * Returns rows shaped like:
 *   ['template_id', 'template_key', 'display_name', 'description', 'days_per_week', 'foci' => [...]]
 */
function getWorkoutSplitTemplates() {
    $db = Database::getInstance();

    $rows = $db->query("SELECT * FROM workout_split_templates 
                        WHERE is_active = 1 
                        ORDER BY sort_order ASC, display_name ASC")
               ->resultSet();

    foreach ($rows as &$row) {
        $row['foci'] = json_decode($row['foci'], true) ?: [];
    }

    return $rows;
}

/**
 * Look up a single split template by its stable key (e.g. 'ppl') or numeric ID.
 * Returns null if not found / inactive, so callers can fall back gracefully.
 */
function getWorkoutSplitTemplate($key_or_id) {
    $db = Database::getInstance();

    $column = is_numeric($key_or_id) ? 'template_id' : 'template_key';

    $row = $db->query("SELECT * FROM workout_split_templates 
                       WHERE $column = :val AND is_active = 1 
                       LIMIT 1")
              ->bind(':val', $key_or_id)
              ->single();

    if (!$row) return null;

    $row['foci'] = json_decode($row['foci'], true) ?: [];
    return $row;
}

/**
 * Resolve "whatever the member should get" into a concrete template row:
 * 1. explicit key/id passed in (member picked one on the form)
 * 2. the template already attached to their current/last program
 * 3. the first active template as a sane default
 * Never returns null as long as at least one active template exists.
 */
function resolveWorkoutSplitTemplate($member_id, $requested_key_or_id = null) {
    if ($requested_key_or_id) {
        $template = getWorkoutSplitTemplate($requested_key_or_id);
        if ($template) return $template;
    }

    $db = Database::getInstance();
    $last_program = $db->query("SELECT split_template_id FROM workout_programs 
                                WHERE member_id = :mid AND split_template_id IS NOT NULL
                                ORDER BY created_at DESC LIMIT 1")
                       ->bind(':mid', $member_id)
                       ->single();

    if ($last_program && $last_program['split_template_id']) {
        $template = getWorkoutSplitTemplate($last_program['split_template_id']);
        if ($template) return $template;
    }

    $all = getWorkoutSplitTemplates();
    return $all[0] ?? null;
}

/**
 * ============================================
 * SHARED CORE: build a full workout program from a named split template.
 * ============================================
 * This is the single source of truth for "create a program's days + exercises
 * from a split". generateWorkoutProgram(), autoGenerateWorkoutForMember(),
 * regenerateWorkout(), and the workout_api.php 'generate' action all call this
 * instead of each re-implementing the same insert logic with their own bugs.
 *
 * $options:
 *   'program_name'   => string label, auto-built if omitted
 *   'duration_weeks' => int, default 4
 *   'cycle_id'       => int|null, attach to an existing weekly cycle
 *   'fresh_exercises'=> bool, true = avoid recently-locked exercises (regenerate-style),
 *                       false = standard pool (first-generate-style)
 *   'notes'          => array, merged into the program's JSON notes column
 *
 * Returns ['success' => bool, 'program_id' => int, 'message' => string]
 */
function buildWorkoutProgramFromTemplate($member_id, $template, $level, $goal, array $options = []) {
    $db = Database::getInstance();

    if (!$template || empty($template['foci'])) {
        return ['success' => false, 'message' => 'No workout split template available.'];
    }

    $duration_weeks  = $options['duration_weeks'] ?? 4;
    $use_fresh_pool  = $options['fresh_exercises'] ?? false;
    $lock_exercises  = $options['lock_exercises'] ?? false;
    $cycle_id        = $options['cycle_id'] ?? null;

    // Every program spans a full 7-day week, no rest days. Short splits
    // (e.g. 4-day PPL+Core) cycle through their base foci repeatedly
    // until all 7 days are filled (Day 5 repeats Day 1's focus, etc.).
    $base_foci  = $template['foci'];
    $base_count = count($base_foci);
    $days_count = 7;

    $repScheme = getRepSchemeFromConfig($goal, $level);
    $restTime  = getRestTimeFromConfig($goal);

    $program_name = $options['program_name']
        ?? (ucfirst($level) . ' ' . ucfirst(str_replace('_', ' ', $goal)) . ' — ' . $template['display_name']);

    $notes = array_merge(['goal' => $goal, 'level' => $level, 'split' => $template['template_key']], $options['notes'] ?? []);

    try {
        $db->beginTransaction();

        // Clear any stale schedule rows + deactivate prior system programs
        // (preserves trainer-assigned programs, which use created_by != 'system')
        $db->query("DELETE ws FROM workout_schedule ws
                    INNER JOIN workout_programs wp ON ws.program_id = wp.program_id
                    WHERE wp.member_id = :mid AND wp.created_by = 'system'")
           ->bind(':mid', $member_id)
           ->execute();

        $db->query("UPDATE workout_programs SET is_active = 0 
                    WHERE member_id = :mid AND created_by = 'system' AND is_active = 1")
           ->bind(':mid', $member_id)
           ->execute();

        $db->query("INSERT INTO workout_programs
                    (member_id, program_name, program_type, difficulty_level, duration_weeks, frequency_per_week, is_active, created_by, split_template_id, notes)
                    VALUES (:mid, :pname, :ptype, :diff, :weeks, :freq, 1, 'system', :tplid, :notes)")
           ->bind(':mid', $member_id)
           ->bind(':pname', $program_name)
           ->bind(':ptype', $goal)
           ->bind(':diff', $level)
           ->bind(':weeks', $duration_weeks)
           ->bind(':freq', $days_count)
           ->bind(':tplid', $template['template_id'])
           ->bind(':notes', json_encode($notes))
           ->execute();

        $program_id = $db->lastInsertId();

        $all_exercises_used = [];
        for ($day_number = 1; $day_number <= 7; $day_number++) {
            $focus = $base_foci[($day_number - 1) % $base_count];

            $db->query("INSERT INTO workout_days
                        (program_id, day_number, day_name, focus_area, duration_minutes)
                        VALUES (:pid, :dnum, :dname, :focus, 75)")
               ->bind(':pid', $program_id)
               ->bind(':dnum', $day_number)
               ->bind(':dname', "Day $day_number: $focus")
               ->bind(':focus', $focus)
               ->execute();

            $day_id = $db->lastInsertId();

            $exercises_for_day = $use_fresh_pool
                ? getFreshExercisesForFocus($db, $focus, $level, $goal, $member_id, $repScheme, $restTime)
                : buildDayExercisesFromDB($db, $focus, $level, $goal, $repScheme, $restTime);

            $order = 1;
            foreach ($exercises_for_day as $ex) {
                $db->query("INSERT INTO workout_exercises
                            (day_id, exercise_id, sets, reps, rest_seconds, order_number, notes)
                            VALUES (:did, :eid, :sets, :reps, :rest, :ord, :notes)")
                   ->bind(':did', $day_id)
                   ->bind(':eid', $ex['exercise_id'])
                   ->bind(':sets', $ex['sets'])
                   ->bind(':reps', $ex['reps'])
                   ->bind(':rest', $ex['rest_seconds'])
                   ->bind(':ord', $ex['order'] ?? $order)
                   ->bind(':notes', $ex['instructions'] ?? '')
                   ->execute();

                $all_exercises_used[] = $ex['exercise_id'];
                if ($lock_exercises) {
                    updateExerciseLock($db, $member_id, $ex['exercise_id']);
                }
                $order++;
            }
        }

        // Record which exercises were used this cycle, if the caller is tracking one
        if ($cycle_id) {
            $db->query("UPDATE member_workout_cycles SET exercises_used = :exercises WHERE cycle_id = :cid")
               ->bind(':exercises', json_encode($all_exercises_used))
               ->bind(':cid', $cycle_id)
               ->execute();
        }

        $db->commit();

        return [
            'success'    => true,
            'program_id' => $program_id,
            'message'    => 'Workout plan created using the ' . $template['display_name'] . ' split!',
        ];

    } catch (Exception $e) {
        $db->rollback();
        error_log('buildWorkoutProgramFromTemplate error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to build workout program: ' . $e->getMessage()];
    }
}



function calculateBMI($height, $weight) {
    if ($height > 0 && $weight > 0) {
        $heightInMeters = $height / 100;
        return round($weight / ($heightInMeters * $heightInMeters), 1);
    }
    return 0;
}

function getBMICategory($bmi) {
    if ($bmi < 18.5) return 'Underweight';
    if ($bmi < 25) return 'Normal';
    if ($bmi < 30) return 'Overweight';
    return 'Obese';
}

// ============================================
// ANALYTICS FUNCTIONS
// ============================================

function getDashboardStats($branch_id = null, $excludePending = false) {
    $db = Database::getInstance();

    $stats = [];

    // Total members
    // $excludePending: a Pending registration hasn't been approved into an
    // actual member yet — reviewing/approving those is a Brand Ambassador
    // task, not a Project Manager one, so PM-facing callers pass true here
    // to keep Pending out of "Total Members" entirely. BA callers leave
    // this false (default) and keep their existing behavior unchanged —
    // BA already has its own separate Pending-approval tile/queue.
    $sql = "SELECT COUNT(*) as total FROM members m JOIN users u ON m.user_id = u.user_id";
    $conditions = [];
    if ($excludePending) $conditions[] = "m.membership_status != 'Pending'";
    if ($branch_id) $conditions[] = "u.branch_id = :branch_id";
    if ($conditions) $sql .= " WHERE " . implode(' AND ', $conditions);
    $query = $db->query($sql);
    if ($branch_id) {
        $query->bind(':branch_id', $branch_id);
    }
    $stats['total_members'] = $query->single()['total'];
    
    // Active members (status flag AND not past its end date, in case the daily expiry event hasn't run yet)
    $sql = "SELECT COUNT(*) as total FROM members m JOIN users u ON m.user_id = u.user_id WHERE m.membership_status = 'Active' AND (m.membership_end_date IS NULL OR m.membership_end_date >= CURDATE())";
    if ($branch_id) {
        $sql .= " AND u.branch_id = :branch_id";
    }
    $query = $db->query($sql);
    if ($branch_id) {
        $query->bind(':branch_id', $branch_id);
    }
    $stats['active_members'] = $query->single()['total'];
    
    // Pending members
    $sql = "SELECT COUNT(*) as total FROM members m JOIN users u ON m.user_id = u.user_id WHERE m.membership_status = 'Pending'";
    if ($branch_id) {
        $sql .= " AND u.branch_id = :branch_id";
    }
    $query = $db->query($sql);
    if ($branch_id) {
        $query->bind(':branch_id', $branch_id);
    }
    $stats['pending_members'] = $query->single()['total'];
    
    // Today's attendance
    $sql = "SELECT COUNT(DISTINCT member_id) as total FROM attendance_logs WHERE DATE(access_time) = CURDATE()";
    if ($branch_id) {
        $sql .= " AND branch_id = :branch_id";
    }
    $query = $db->query($sql);
    if ($branch_id) {
        $query->bind(':branch_id', $branch_id);
    }
    $stats['today_attendance'] = $query->single()['total'];
    
    // Monthly revenue
    $sql = "SELECT COALESCE(SUM(amount), 0) as total FROM payments p 
            JOIN members m ON p.member_id = m.member_id
            JOIN users u ON m.user_id = u.user_id
            WHERE MONTH(p.payment_date) = MONTH(CURDATE()) AND YEAR(p.payment_date) = YEAR(CURDATE()) AND p.payment_status = 'Completed'";
    if ($branch_id) {
        $sql .= " AND u.branch_id = :branch_id";
    }
    $query = $db->query($sql);
    if ($branch_id) {
        $query->bind(':branch_id', $branch_id);
    }
    $stats['monthly_revenue'] = $query->single()['total'];
    
    // Total trainers
    $sql = "SELECT COUNT(*) as total FROM trainers";
    if ($branch_id) {
        $sql .= " WHERE branch_id = :branch_id";
    }
    $query = $db->query($sql);
    if ($branch_id) {
        $query->bind(':branch_id', $branch_id);
    }
    $stats['total_trainers'] = $query->single()['total'];
    
    return $stats;
}

// ============================================
// LOGGING FUNCTIONS
// ============================================

function logActivity($action, $table, $record_id, $old_data = null, $new_data = null) {
    $db = Database::getInstance();
    
    return $db->query("INSERT INTO audit_logs (user_id, action, table_name, record_id, old_data, new_data, ip_address, user_agent) 
                       VALUES (:user_id, :action, :table_name, :record_id, :old_data, :new_data, :ip, :agent)")
              ->bind(':user_id', $_SESSION['user_id'] ?? null)
              ->bind(':action', $action)
              ->bind(':table_name', $table)
              ->bind(':record_id', $record_id)
              ->bind(':old_data', $old_data ? json_encode($old_data) : null)
              ->bind(':new_data', $new_data ? json_encode($new_data) : null)
              ->bind(':ip', $_SERVER['REMOTE_ADDR'] ?? '')
              ->bind(':agent', $_SERVER['HTTP_USER_AGENT'] ?? '')
              ->execute();
}

/**
 * Calculate estimated calories burned during workout
 * Using MET (Metabolic Equivalent of Task) values
 */
function calculateWorkoutCalories($exercise_type, $weight_kg, $duration_minutes) {
    $met_values = [
        'compound' => 6.0,  // Heavy compound lifts
        'isolation' => 3.5, // Isolation exercises
        'cardio' => 8.0,    // Cardio work
        'warmup' => 2.5,    // Light warm-up
        'cooldown' => 2.0,  // Stretching
        'default' => 4.0
    ];
    
    $met = $met_values[$exercise_type] ?? $met_values['default'];
    
    // Calories = MET × weight(kg) × duration(hours)
    $calories = $met * $weight_kg * ($duration_minutes / 60);
    
    return round($calories);
}

/**
 * Calculate EPOC (afterburn) effect
 */
function calculateEPOC($workout_intensity, $duration_minutes) {
    // Higher intensity = more afterburn
    $epoc_multiplier = [
        'low' => 0.05,     // 5% of workout calories
        'moderate' => 0.10, // 10%
        'high' => 0.15      // 15%
    ][$workout_intensity] ?? 0.10;
    
    return $epoc_multiplier;
}

/**
 * Calculate total workout volume
 */
function calculateWorkoutVolume($sets, $reps, $weight) {
    // Extract first number from reps string (e.g., "10-12" -> 10)
    $reps_num = (int)explode('-', $reps)[0];
    return $sets * $reps_num * $weight;
}

/**
 * Get progressive overload suggestion
 */
function getProgressiveOverloadSuggestion($last_weight, $last_sets, $last_reps, $target_sets, $target_reps) {
    if (!$last_weight) {
        return ['suggestion' => 'Start with recommended weight', 'next_weight' => 0, 'ready' => true];
    }
    
    // Check if they completed all sets/reps
    $reps_completed = explode(',', $last_reps);
    $all_reps_completed = true;
    foreach ($reps_completed as $rep) {
        if ((int)$rep < (int)explode('-', $target_reps)[0]) {
            $all_reps_completed = false;
            break;
        }
    }
    
    if ($last_sets >= $target_sets && $all_reps_completed) {
        $next_weight = round($last_weight * 1.05, 1); // 5% increase
        return [
            'suggestion' => "Ready to increase! Try $next_weight kg (+5%)",
            'next_weight' => $next_weight,
            'ready' => true
        ];
    } else {
        return [
            'suggestion' => "Master current weight first: $last_weight kg",
            'next_weight' => $last_weight,
            'ready' => false
        ];
    }
}

/**
 * Compute lift volume (sets x reps x weight). reps_completed is stored as a
 * "10-12" style range (never a single number), so this averages the range —
 * do NOT rely on exercise_logs.volume_calculated for this: that generated
 * column does CAST(reps_completed AS UNSIGNED), which for a range string
 * just parses the low end (e.g. "10-12" -> 10), silently under-counting
 * volume vs. this function everywhere it's compared against it.
 */
function calculateVolume($sets, $reps, $weight) {
    if (strpos($reps, '-') !== false) {
        $parts = explode('-', $reps);
        $avg_reps = ((float)$parts[0] + (float)$parts[1]) / 2;
    } else {
        $avg_reps = (float)$reps;
    }
    return $sets * $avg_reps * $weight;
}

/**
 * Check for personal record
 */
function checkPersonalRecord($db, $member_id, $exercise_id, $new_weight) {
    $previous_best = $db->query("SELECT MAX(weight_used) as best FROM exercise_logs el
                                  JOIN workout_exercises we ON el.workout_exercise_id = we.workout_exercise_id
                                  WHERE we.exercise_id = :exercise_id 
                                  AND el.member_id = :member_id")
                         ->bind(':exercise_id', $exercise_id)
                         ->bind(':member_id', $member_id)
                         ->single()['best'];
    
    if ($new_weight > $previous_best && $previous_best > 0) {
        return true; // New PR!
    }
    return false;
}

/**
 * Plateau check: has weight on this exercise failed to increase across the
 * last $window logged sessions? $series must be ascending by date, shape
 * [['date' => ..., 'weight' => ...], ...] — the same shape workout_summary.php
 * already builds per exercise, so callers can reuse data they've already fetched.
 */
function isWeightPlateaued(array $series, int $window = 3): bool {
    if (count($series) < $window) {
        return false; // not enough history to judge yet
    }
    $recent = array_slice($series, -$window);
    $latest = (float)end($recent)['weight'];
    $oldest_in_window = (float)$recent[0]['weight'];
    return $latest <= $oldest_in_window;
}

/**
 * Find every exercise where a member is currently plateaued (see
 * isWeightPlateaued()). Mirrors the grouping in workout_summary.php's
 * weight-progression query (exercise_logs -> workout_exercises -> exercises,
 * grouped by exercise_name — workout_exercise_id is not stable across weeks).
 *
 * @return array<int, array{exercise_name:string, latest_weight:float, weight_n_sessions_ago:float, sessions:int}>
 */
function getMemberExercisePlateaus($db, $member_id, int $window = 3): array {
    $rows = $db->query("
        SELECT e.exercise_name, el.log_date,
               MAX(COALESCE(el.weight_used, 0)) as max_weight
        FROM exercise_logs el
        JOIN workout_exercises we ON el.workout_exercise_id = we.workout_exercise_id
        JOIN exercises e ON we.exercise_id = e.exercise_id
        WHERE el.member_id = :member_id
        AND el.weight_used > 0
        AND el.log_date >= DATE_SUB(CURDATE(), INTERVAL 60 DAY)
        GROUP BY e.exercise_name, el.log_date
        ORDER BY e.exercise_name, el.log_date
    ")->bind(':member_id', $member_id)->resultSet();

    $by_exercise = [];
    foreach ($rows as $row) {
        $by_exercise[$row['exercise_name']][] = [
            'date'   => $row['log_date'],
            'weight' => (float)$row['max_weight'],
        ];
    }

    $plateaus = [];
    foreach ($by_exercise as $name => $series) {
        if (!isWeightPlateaued($series, $window)) continue;
        $recent = array_slice($series, -$window);
        $plateaus[] = [
            'exercise_name'         => $name,
            'latest_weight'         => (float)end($recent)['weight'],
            'weight_n_sessions_ago' => (float)$recent[0]['weight'],
            'sessions'              => count($series),
        ];
    }
    return $plateaus;
}

/**
 * Update workout streak
 */
function updateWorkoutStreak($db, $member_id) {
    $last_workout = $db->query("SELECT MAX(log_date) as last_date FROM exercise_logs 
                                 WHERE member_id = :member_id")
                        ->bind(':member_id', $member_id)
                        ->single()['last_date'];
    
    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    
    if ($last_workout == $yesterday) {
        // Consecutive day
        $db->query("UPDATE members SET 
                    current_streak = current_streak + 1,
                    longest_streak = GREATEST(longest_streak, current_streak + 1)
                    WHERE member_id = :member_id")
            ->bind(':member_id', $member_id)
            ->execute();
    } elseif ($last_workout < $yesterday) {
        // Streak broken
        $db->query("UPDATE members SET current_streak = 1 WHERE member_id = :member_id")
            ->bind(':member_id', $member_id)
            ->execute();
    }
}

/**
 * Create milestone notification
 */
function createMilestoneNotification($db, $user_id, $type, $exercise_name, $value) {
    $messages = [
        'weight_pr' => "🎉 New Personal Record! You hit $value kg on $exercise_name!",
        'volume_pr' => "📊 New Volume Record! You achieved $value total volume on $exercise_name!",
        'consistency' => "🔥 Amazing! You've worked out $value days in a row!"
    ];
    
    $subjects = [
        'weight_pr' => '🏆 New Personal Record!',
        'volume_pr' => '📈 New Volume Record!',
        'consistency' => '🔥 Streak Alert!'
    ];
    
    $db->query("INSERT INTO notifications
                (user_id, notification_type, subject, message, status)
                VALUES (:user_id, 'In-App', :subject, :message, 'Pending')")
        ->bind(':user_id', $user_id)
        ->bind(':subject', $subjects[$type])
        ->bind(':message', $messages[$type])
        ->execute();
}

/**
 * Generate workout program for a new member
 */
function generateWorkoutProgram($member_id, $split_key = null) {
    $db = Database::getInstance();

    $member = $db->query("SELECT m.fitness_goal, m.experience_level, m.fitness_level 
                          FROM members m 
                          WHERE m.member_id = :member_id")
                 ->bind(':member_id', $member_id)
                 ->single();

    if (!$member) {
        return false;
    }

    $goal  = strtolower($member['fitness_goal'] ?? 'muscle_gain');
    $level = strtolower($member['experience_level'] ?? $member['fitness_level'] ?? 'beginner');

    $template = resolveWorkoutSplitTemplate($member_id, $split_key);
    if (!$template) {
        error_log("generateWorkoutProgram error: no workout split templates available");
        return false;
    }

    $result = buildWorkoutProgramFromTemplate($member_id, $template, $level, $goal);

    return $result['success'] ? $result['program_id'] : false;
}

// ============================================
// DYNAMIC WEEKLY WORKOUT SYSTEM
// ============================================

/**
 * Get or create member workout status
 */
function getMemberWorkoutStatus($member_id) {
    $db = Database::getInstance();
    
    $status = $db->query("SELECT * FROM member_workout_status WHERE member_id = :member_id")
                  ->bind(':member_id', $member_id)
                  ->single();
    
    if (!$status) {
        $db->query("INSERT INTO member_workout_status (member_id, preferred_workout_days)
                    SELECT member_id, COALESCE(workout_days, 3) FROM members WHERE member_id = :member_id")
           ->bind(':member_id', $member_id)
           ->execute();
        
        $status = $db->query("SELECT * FROM member_workout_status WHERE member_id = :member_id")
                      ->bind(':member_id', $member_id)
                      ->single();
    }
    
    return $status;
}

/**
 * Check if member needs a new workout for current week
 */
function needsNewWorkout($member_id) {
    $db = Database::getInstance();
    $current_week = date('W');
    $current_year = date('Y');
    
    // Check if there's an active cycle for this week
    $active = $db->query("SELECT * FROM member_workout_cycles 
                          WHERE member_id = :member_id 
                          AND cycle_week = :week 
                          AND cycle_year = :year 
                          AND status = 'active'")
                 ->bind(':member_id', $member_id)
                 ->bind(':week', $current_week)
                 ->bind(':year', $current_year)
                 ->single();
    
    if ($active) {
        return false; // Already has active workout for this week
    }
    
    // Check if they completed last week's workout
    $last_week = $current_week - 1;
    $last_year = $current_year;
    if ($last_week < 1) {
        $last_week = 52;
        $last_year = $current_year - 1;
    }
    
    $last_cycle = $db->query("SELECT * FROM member_workout_cycles 
                              WHERE member_id = :member_id 
                              AND cycle_week = :week 
                              AND cycle_year = :year")
                     ->bind(':member_id', $member_id)
                     ->bind(':week', $last_week)
                     ->bind(':year', $last_year)
                     ->single();
    
    // If last week's workout wasn't completed, don't generate new one
    if ($last_cycle && $last_cycle['status'] != 'completed') {
        return false;
    }
    
    // Also check if they have ANY completed workouts this week already
    $has_any_this_week = $db->query("SELECT COUNT(*) as cnt 
                                     FROM member_workout_cycles 
                                     WHERE member_id = :member_id 
                                     AND cycle_week = :week 
                                     AND cycle_year = :year")
                            ->bind(':member_id', $member_id)
                            ->bind(':week', $current_week)
                            ->bind(':year', $current_year)
                            ->single()['cnt'];
    
    if ($has_any_this_week > 0) {
        return false; // Already has a cycle (could be incomplete)
    }
    
    return true;
}
/**
 * Generate a new weekly workout for member
 */
function generateWeeklyWorkout($member_id, $split_key = null) {
    $db = Database::getInstance();
    
    $member = $db->query("SELECT m.*, u.first_name 
                          FROM members m
                          JOIN users u ON m.user_id = u.user_id
                          WHERE m.member_id = :member_id")
                 ->bind(':member_id', $member_id)
                 ->single();
    
    if (!$member) return false;
    
    $goal  = $member['fitness_goal']  ?? 'muscle_gain';
    $level = $member['fitness_level'] ?? 'beginner';

    $template = resolveWorkoutSplitTemplate($member_id, $split_key);
    if (!$template) {
        error_log("generateWeeklyWorkout error: no workout split templates available");
        return false;
    }

    $current_week = date('W');
    $current_year = date('Y');
    $rotation     = (($current_week % 4) + 1);

    // Resolve/create this week's cycle
    $existing_cycle = $db->query("SELECT cycle_id FROM member_workout_cycles
                                  WHERE member_id = :mid AND cycle_week = :week AND cycle_year = :year
                                  LIMIT 1")
                         ->bind(':mid', $member_id)
                         ->bind(':week', $current_week)
                         ->bind(':year', $current_year)
                         ->single();

    if ($existing_cycle) {
        $cycle_id = $existing_cycle['cycle_id'];
        $db->query("UPDATE member_workout_cycles SET status = 'active', generated_at = NOW()
                    WHERE cycle_id = :cid")
           ->bind(':cid', $cycle_id)
           ->execute();
    } else {
        $db->query("INSERT INTO member_workout_cycles
                    (member_id, cycle_week, cycle_year, focus_rotation, status, generated_at)
                    VALUES (:mid, :week, :year, :rotation, 'active', NOW())")
            ->bind(':mid', $member_id)
            ->bind(':week', $current_week)
            ->bind(':year', $current_year)
            ->bind(':rotation', $rotation)
            ->execute();
        $cycle_id = $db->lastInsertId();
    }

    $result = buildWorkoutProgramFromTemplate($member_id, $template, $level, $goal, [
        'program_name'    => "Week {$current_week}: " . ucfirst($level) . ' ' . ucfirst(str_replace('_', ' ', $goal)) . ' — ' . $template['display_name'],
        'duration_weeks'  => 1,
        'fresh_exercises' => true,
        'lock_exercises'  => true,
        'cycle_id'        => $cycle_id,
        'notes'           => ['week' => $current_week, 'rotation' => $rotation, 'goal' => $goal, 'level' => $level],
    ]);

    if (!$result['success']) {
        return false;
    }

    $db->query("UPDATE member_workout_status 
                SET current_cycle_id = :cycle_id, last_workout_generated = CURDATE()
                WHERE member_id = :mid")
       ->bind(':cycle_id', $cycle_id)
       ->bind(':mid', $member_id)
       ->execute();

    return $result['program_id'];
}

/**
 * Get focus areas based on rotation week
 */
function getFocusAreasForRotation($rotation, $days_count) {
    // 4-week rotation of focus areas
    $rotations = [
        1 => ['Chest', 'Back', 'Legs', 'Shoulders', 'Arms', 'Full Body'],      // Week 1
        2 => ['Upper Body Push', 'Lower Body', 'Upper Body Pull', 'Core', 'Cardio', 'Full Body'], // Week 2
        3 => ['Chest & Triceps', 'Back & Biceps', 'Legs', 'Shoulders', 'Core', 'Cardio'], // Week 3
        4 => ['Push Day', 'Pull Day', 'Legs Day', 'Upper Body', 'Lower Body', 'Full Body'], // Week 4
    ];
    
    $focus_pool = $rotations[$rotation] ?? $rotations[1];
    
    // Return only the number of days the member prefers
    return array_slice($focus_pool, 0, $days_count);
}

/**
 * Get fresh exercises (avoiding recently used ones)
 */
function getFreshExercisesForFocus($db, $focus, $level, $goal, $member_id, $repScheme, $restTime) {
    $exercises = [];
    $order = 1;
    $used_ids = [];
    
    $diff_map = ['beginner' => 'beginner', 'intermediate' => 'intermediate', 'advanced' => 'advanced'];
    $diff = $diff_map[$level] ?? 'beginner';
    
    $sets_main = $repScheme['sets'];
    $sets_sub = max(2, $repScheme['sets'] - 1);
    
    // Get category IDs for this focus
    $category_ids = getCategoryIdsForFocusArea($focus);
    
    // Get exercises that aren't locked
    $exclude_ids = getLockedExerciseIds($db, $member_id);
    
    // Get compound exercises first
    $compounds = getExercisesFromDB($db, $category_ids, $diff, 'compound', 2, array_merge($used_ids, $exclude_ids));
    $used_ids = array_merge($used_ids, array_column($compounds, 'exercise_id'));
    
    // Get isolation exercises
    $isolations = getExercisesFromDB($db, $category_ids, $diff, 'isolation', 3, array_merge($used_ids, $exclude_ids));
    $used_ids = array_merge($used_ids, array_column($isolations, 'exercise_id'));
    
    // Get any remaining
    $remaining = getExercisesFromDB($db, $category_ids, $diff, 'compound', 5, array_merge($used_ids, $exclude_ids));
    
    $pool = array_merge($compounds, $isolations, $remaining);
    
    // Get previous performance to adjust weight
    foreach ($pool as $ex) {
        $previous_performance = getPreviousExercisePerformance($db, $member_id, $ex['exercise_id']);
        
        $sets = ($order <= 2) ? $sets_main : $sets_sub;
        $rest = ($order <= 2) ? $restTime + 20 : $restTime;
        
        // Calculate recommended weight based on previous performance
        $recommended_weight = calculateRecommendedWeight($previous_performance, $ex['exercise_name'], $level);
        
        $exercises[] = [
            'order' => $order,
            'exercise_id' => $ex['exercise_id'],
            'exercise_name' => $ex['exercise_name'],
            'category_name' => $ex['category_name'],
            'instructions' => $ex['instructions'],
            'sets' => $sets,
            'reps' => $repScheme['reps'],
            'rest_seconds' => $rest,
            'recommended_weight' => $recommended_weight,
        ];
        $order++;
        if ($order > 6) break;
    }
    
    return $exercises;
}

/**
 * Get category IDs for a focus area
 */
function getCategoryIdsForFocusArea($focus) {
    $focus_map = [
        'Chest' => [1],
        'Chest & Triceps' => [1, 6],
        'Back' => [2],
        'Back & Biceps' => [2, 5],
        'Legs' => [3],
        'Legs Day' => [3],
        'Shoulders' => [4],
        'Arms' => [5, 6],
        'Core' => [7],
        'Full Body' => [1, 2, 3, 4, 5, 6, 7],
        'Upper Body Push' => [1, 4, 6],
        'Upper Body Pull' => [2, 5],
        'Lower Body' => [3],
        'Push Day' => [1, 4, 6],
        'Pull Day' => [2, 5],
        'Upper Body' => [1, 2, 4, 5, 6],
        'Cardio' => [9],
    ];
    
    foreach ($focus_map as $key => $cats) {
        if (stripos($focus, $key) !== false) {
            return $cats;
        }
    }
    return [1, 2, 3];
}

/**
 * Get locked exercise IDs (recently used, can't repeat)
 */
function getLockedExerciseIds($db, $member_id) {
    $locks = $db->query("SELECT exercise_id FROM cycle_exercise_lock 
                         WHERE member_id = :member_id AND locked_until > CURDATE()")
                ->bind(':member_id', $member_id)
                ->resultSet();
    
    return array_column($locks, 'exercise_id');
}

/**
 * Update exercise lock after use
 */
function updateExerciseLock($db, $member_id, $exercise_id) {
    $lock_until = date('Y-m-d', strtotime('+21 days')); // Lock for 3 weeks
    
    $db->query("INSERT INTO cycle_exercise_lock (member_id, exercise_id, locked_until, times_used_this_year)
                VALUES (:mid, :eid, :until, 1)
                ON DUPLICATE KEY UPDATE 
                locked_until = VALUES(locked_until),
                times_used_this_year = times_used_this_year + 1")
       ->bind(':mid', $member_id)
       ->bind(':eid', $exercise_id)
       ->bind(':until', $lock_until)
       ->execute();
}

/**
 * Get previous exercise performance for progressive overload
 */
function getPreviousExercisePerformance($db, $member_id, $exercise_id) {
    return $db->query("SELECT * FROM exercise_performance_history 
                       WHERE member_id = :member_id AND exercise_id = :exercise_id 
                       ORDER BY completed_date DESC LIMIT 1")
              ->bind(':member_id', $member_id)
              ->bind(':exercise_id', $exercise_id)
              ->single();
}

/**
 * Calculate recommended weight based on previous performance
 */
function calculateRecommendedWeight($previous, $exercise_name, $level) {
    if ($previous && $previous['all_sets_completed']) {
        // Progressive overload: increase by 2.5kg or 5%, whichever is smaller
        $current_weight = (float)$previous['weight_used'];
        $increase = min($current_weight * 0.05, 2.5);
        
        // Adjust based on perceived difficulty
        if ($previous['perceived_difficulty'] == 'easy') {
            $increase = min($current_weight * 0.075, 5);
        } elseif ($previous['perceived_difficulty'] == 'hard') {
            $increase = min($current_weight * 0.025, 1.25);
        } elseif ($previous['perceived_difficulty'] == 'failed') {
            $increase = 0;
        }
        
        return round($current_weight + $increase, 1);
    }
    
    // Default weights for first time
    $defaults = [
        'beginner' => ['default' => 15],
        'intermediate' => ['default' => 30],
        'advanced' => ['default' => 50],
    ];
    
    return $defaults[$level]['default'] ?? 20;
}

/**
 * Log exercise completion for progressive overload tracking
 */
function logExerciseCompletion($member_id, $workout_exercise_id, $exercise_id, 
                               $sets_completed, $reps_completed, $weight_used, 
                               $all_sets_completed, $difficulty = 'moderate') {
    $db = Database::getInstance();
    
    // Write to exercise_performance_history (detailed analytics)
    $db->query("INSERT INTO exercise_performance_history 
                (member_id, exercise_id, workout_exercise_id, completed_date, 
                 sets_completed, reps_completed, weight_used, 
                 all_sets_completed, perceived_difficulty)
                VALUES (:mid, :eid, :weid, CURDATE(), 
                        :sets, :reps, :weight, 
                        :all_sets, :difficulty)")
       ->bind(':mid', $member_id)
       ->bind(':eid', $exercise_id)
       ->bind(':weid', $workout_exercise_id)
       ->bind(':sets', $sets_completed)
       ->bind(':reps', $reps_completed)
       ->bind(':weight', $weight_used)
       ->bind(':all_sets', $all_sets_completed ? 1 : 0)
       ->bind(':difficulty', $difficulty)
       ->execute();

    // Also write to exercise_logs so workout_summary progress charts pick it up
    $db->query("INSERT INTO exercise_logs
                (workout_exercise_id, member_id, log_date, sets_completed, reps_completed, weight_used)
                VALUES (:weid, :mid, CURDATE(), :sets, :reps, :weight)")
       ->bind(':weid', $workout_exercise_id)
       ->bind(':mid', $member_id)
       ->bind(':sets', $sets_completed)
       ->bind(':reps', $reps_completed)
       ->bind(':weight', $weight_used)
       ->execute();
}

/**
 * Mark weekly workout as completed
 */
function completeWeeklyWorkout($member_id, $cycle_id) {
    $db = Database::getInstance();
    
    $db->query("UPDATE member_workout_cycles 
                SET status = 'completed', completed_at = NOW()
                WHERE cycle_id = :cycle_id AND member_id = :mid")
       ->bind(':cycle_id', $cycle_id)
       ->bind(':mid', $member_id)
       ->execute();
    
    // Update streak
    $db->query("UPDATE member_workout_status 
                SET last_workout_completed = CURDATE(),
                    current_streak_weeks = current_streak_weeks + 1,
                    total_workouts_completed = total_workouts_completed + 1
                WHERE member_id = :mid")
       ->bind(':mid', $member_id)
       ->execute();
}

// ============================================
// WORKOUT CUSTOMIZATION FEATURES
// ============================================

/**
 * A member's plan-refresh allowance for the current Mon–Sun week.
 * With a trainer (a PT package with sessions left, or an old Premium plan —
 * isMemberPremium()) it's unlimited. Everyone else gets 2, plus 1
 * bonus once they've trained on their weekly-goal number of days
 * (members.workout_days) — plans always have 7 days, so "finish every day"
 * was effectively unreachable.
 * Counted by date range, not WEEK() — MySQL's WEEK() starts on Sunday while
 * the rest of the app uses ISO (Monday) weeks, so the old count drifted.
 */
function getWorkoutRegenQuota($member_id) {
    $db = Database::getInstance();

    $row = $db->query("SELECT m.workout_days, mp.features
                       FROM members m
                       LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
                       WHERE m.member_id = :mid")
              ->bind(':mid', $member_id)->single();
    $is_premium = isMemberPremium((int)$member_id);   // trainer access: PT package or old Premium plan
    $goal       = max(1, (int)($row['workout_days'] ?? 0) ?: 3);

    $week_start = date('Y-m-d', strtotime('monday this week'));
    $next_week  = date('Y-m-d', strtotime('monday next week'));

    $used = (int)$db->query("SELECT COUNT(*) AS cnt FROM workout_regeneration_log
                             WHERE member_id = :mid
                               AND regenerated_at >= :ws AND regenerated_at < :nw")
                    ->bind(':mid', $member_id)->bind(':ws', $week_start)->bind(':nw', $next_week)
                    ->single()['cnt'];

    // Training days this week — same definition as My Progress (logs + completed trainer sessions)
    $trained = (int)$db->query("SELECT COUNT(*) AS cnt FROM (
                                    SELECT log_date AS d FROM exercise_logs
                                    WHERE member_id = :mid AND log_date >= :ws AND log_date < :nw
                                    UNION
                                    SELECT session_date AS d FROM sessions
                                    WHERE member_id = :mid2 AND status = 'Completed'
                                      AND session_date >= :ws2 AND session_date < :nw2
                                ) t")
                       ->bind(':mid', $member_id)->bind(':ws', $week_start)->bind(':nw', $next_week)
                       ->bind(':mid2', $member_id)->bind(':ws2', $week_start)->bind(':nw2', $next_week)
                       ->single()['cnt'];

    $bonus = $trained >= $goal;
    $limit = 2 + ($bonus ? 1 : 0);

    return [
        'is_premium' => $is_premium,
        'used'       => $used,
        'base_limit' => 2,
        'limit'      => $limit,
        'bonus'      => $bonus,
        'remaining'  => $is_premium ? null : max(0, $limit - $used),
        'allowed'    => $is_premium || $used < $limit,
        'trained'    => $trained,
        'goal'       => $goal,
        'resets_on'  => $next_week,
    ];
}

/**
 * Check if a Basic member can still refresh their plan this week
 * (2 per week, +1 bonus for hitting the weekly goal — see getWorkoutRegenQuota).
 */
function canRegenerateWorkout($member_id, $cycle_id = null) {
    $quota = getWorkoutRegenQuota($member_id);
    return $quota['used'] < $quota['limit'];
}


/**
 * Regenerate workout with custom preferences.
 * $split_key lets the member switch templates on regenerate (e.g. "PPL" -> "Upper/Lower");
 * if omitted, the member's current split is reused.
 */
function regenerateWorkout($member_id, $cycle_id, $custom_focus = null, $difficulty_adjustment = null, $split_key = null) {
    $db = Database::getInstance();
    
    // If no cycle_id, create one first
    if (!$cycle_id) {
        $current_week = date('W');
        $current_year = date('Y');
        
        $db->query("INSERT INTO member_workout_cycles (member_id, cycle_week, cycle_year, focus_rotation, status)
                    VALUES (:mid, :week, :year, 1, 'active')")
           ->bind(':mid', $member_id)
           ->bind(':week', $current_week)
           ->bind(':year', $current_year)
           ->execute();
        
        $cycle_id = $db->lastInsertId();
        
        $db->query("INSERT INTO member_workout_status (member_id, current_cycle_id)
                    VALUES (:mid, :cid)
                    ON DUPLICATE KEY UPDATE current_cycle_id = VALUES(current_cycle_id)")
           ->bind(':mid', $member_id)
           ->bind(':cid', $cycle_id)
           ->execute();
    }
    
    // ─── Trainer access (PT package / old Premium plan) = unlimited regenerations ─
    $is_premium_member = isMemberPremium((int)$member_id);

    // With a trainer → unlimited refreshes; everyone else → 2/week (+ bonus if all days done)
    if (!$is_premium_member && !canRegenerateWorkout($member_id, $cycle_id)) {
        return [
            'success'   => false,
            'limit_hit' => true,
            'message'   => 'You have used your free plan refreshes for this week. Hit your weekly workout goal to earn a bonus refresh, or get a PT package for unlimited refreshes!',
        ];
    }

    // Get member preferences
    $member = $db->query("SELECT m.*, u.first_name
                          FROM members m
                          JOIN users u ON m.user_id = u.user_id
                          WHERE m.member_id = :member_id")
                 ->bind(':member_id', $member_id)
                 ->single();

    // Easier/Harder step from the plan the member is on now (falling back to
    // their profile level), so "Harder" twice actually keeps climbing and a
    // plain rebuild keeps the level they already chose.
    $current_plan = $db->query("SELECT difficulty_level FROM workout_programs
                                WHERE member_id = :mid AND is_active = 1 AND created_by = 'system'
                                ORDER BY created_at DESC LIMIT 1")
                       ->bind(':mid', $member_id)->single();
    $level = $current_plan['difficulty_level'] ?? ($member['fitness_level'] ?? 'beginner');
    if (!in_array($level, ['beginner', 'intermediate', 'advanced'], true)) {
        $level = 'beginner';
    }
    if ($difficulty_adjustment == 'easier') {
        $level = $level == 'advanced' ? 'intermediate' : 'beginner';
    } elseif ($difficulty_adjustment == 'harder') {
        $level = $level == 'beginner' ? 'intermediate' : 'advanced';
    }
    
    $goal = $member['fitness_goal'] ?? 'muscle_gain';

    $template = resolveWorkoutSplitTemplate($member_id, $split_key);
    if (!$template) {
        return ['success' => false, 'message' => 'No workout split template available.'];
    }

    // A custom single-day focus override replaces just the first day's
    // focus area; the rest of the template's split stays intact.
    if ($custom_focus) {
        $template['foci'][0] = $custom_focus;
    }

    $result = buildWorkoutProgramFromTemplate($member_id, $template, $level, $goal, [
        'duration_weeks'  => 4,
        'fresh_exercises' => true,
        'notes'           => ['regenerated' => true, 'original_cycle' => $cycle_id],
    ]);

    if (!$result['success']) {
        return $result;
    }

    // Log the regeneration (used by canRegenerateWorkout's weekly limit check)
    $db->query("INSERT INTO workout_regeneration_log (member_id, cycle_id, reason, regenerated_at)
                VALUES (:mid, :cid, :reason, NOW())")
       ->bind(':mid', $member_id)
       ->bind(':cid', $cycle_id)
       ->bind(':reason', $custom_focus ? "Custom focus: $custom_focus" : ($difficulty_adjustment ? "Difficulty: $difficulty_adjustment" : 'User requested'))
       ->execute();

    return ['success' => true, 'program_id' => $result['program_id'], 'message' => 'New workout generated!'];
}

/**
 * Save member's workout preferences
 */
function saveWorkoutPreferences($member_id, $preferences) {
    $db = Database::getInstance();
    
    $db->query("INSERT INTO member_workout_preferences 
                (member_id, preferred_focus, avoid_exercises, prefer_equipment, injury_concerns, updated_at)
                VALUES (:mid, :focus, :avoid, :equipment, :injury, NOW())
                ON DUPLICATE KEY UPDATE
                preferred_focus = VALUES(preferred_focus),
                avoid_exercises = VALUES(avoid_exercises),
                prefer_equipment = VALUES(prefer_equipment),
                injury_concerns = VALUES(injury_concerns),
                updated_at = NOW()")
       ->bind(':mid', $member_id)
       ->bind(':focus', $preferences['preferred_focus'] ?? null)
       ->bind(':avoid', json_encode($preferences['avoid_exercises'] ?? []))
       ->bind(':equipment', json_encode($preferences['prefer_equipment'] ?? []))
       ->bind(':injury', $preferences['injury_concerns'] ?? null)
       ->execute();
    
    return true;
}

/**
 * Get available focus areas for dropdown
 */
function getAvailableFocusAreas() {
    return [
        'Chest' => '🏋️ Chest',
        'Back' => '📐 Back', 
        'Legs' => '🦵 Legs',
        'Shoulders' => '💪 Shoulders',
        'Arms' => '💪 Arms (Biceps & Triceps)',
        'Core' => '⭐ Core/Abs',
        'Full Body' => '🏃 Full Body',
        'Cardio' => '❤️ Cardio'
    ];
}

/**
 * Replace a single exercise in current workout
 */
function replaceExercise($member_id, $workout_exercise_id, $new_exercise_id) {
    $db = Database::getInstance();
    
    // Verify ownership
    $exists = $db->query("SELECT we.workout_exercise_id 
                          FROM workout_exercises we
                          JOIN workout_days wd ON we.day_id = wd.day_id
                          JOIN workout_programs wp ON wd.program_id = wp.program_id
                          WHERE we.workout_exercise_id = :weid AND wp.member_id = :mid AND wp.is_active = 1")
                     ->bind(':weid', $workout_exercise_id)
                     ->bind(':mid', $member_id)
                     ->single();
    
    if (!$exists) {
        return ['success' => false, 'message' => 'Exercise not found'];
    }
    
    // Get the new exercise details
    $new_exercise = $db->query("SELECT exercise_name, instructions FROM exercises WHERE exercise_id = :eid")
                       ->bind(':eid', $new_exercise_id)
                       ->single();
    
    if (!$new_exercise) {
        return ['success' => false, 'message' => 'New exercise not found'];
    }
    
    // Replace the exercise
    $db->query("UPDATE workout_exercises 
                SET exercise_id = :eid, notes = :notes 
                WHERE workout_exercise_id = :weid")
       ->bind(':eid', $new_exercise_id)
       ->bind(':notes', "Replaced with: " . $new_exercise['exercise_name'])
       ->bind(':weid', $workout_exercise_id)
       ->execute();
    
    return ['success' => true, 'message' => 'Exercise replaced!', 'new_exercise' => $new_exercise['exercise_name']];
}

/**
 * Auto-generate workout program for a member (called on approval)
 * FIXED: Clean version with no duplicate code
 */
function autoGenerateWorkoutForMember($member_id, $split_key = null) {
    $db = Database::getInstance();
    
    $member = $db->query("SELECT m.*, u.first_name 
                          FROM members m
                          JOIN users u ON m.user_id = u.user_id
                          WHERE m.member_id = :member_id")
                 ->bind(':member_id', $member_id)
                 ->single();
    
    if (!$member) {
        return false;
    }
    
    $level = $member['fitness_level'] ?? 'beginner';
    $goal  = $member['fitness_goal'] ?? 'muscle_gain';

    $template = resolveWorkoutSplitTemplate($member_id, $split_key);
    if (!$template) {
        error_log("autoGenerateWorkoutForMember error: no workout split templates available");
        return false;
    }
    
    // Resolve/create this week's cycle (kept here since the cycle is a
    // weekly-tracking concern, separate from "how the days/exercises look")
    $current_week = date('W');
    $current_year = date('Y');
    
    $existing_cycle = $db->query("SELECT cycle_id FROM member_workout_cycles 
                                  WHERE member_id = :mid AND cycle_week = :week AND cycle_year = :year")
                         ->bind(':mid', $member_id)
                         ->bind(':week', $current_week)
                         ->bind(':year', $current_year)
                         ->single();
    
    if (!$existing_cycle) {
        $rotation = (($current_week % 4) + 1);
        $db->query("INSERT INTO member_workout_cycles 
                    (member_id, cycle_week, cycle_year, focus_rotation, status, generated_at)
                    VALUES (:mid, :week, :year, :rotation, 'active', NOW())")
           ->bind(':mid', $member_id)
           ->bind(':week', $current_week)
           ->bind(':year', $current_year)
           ->bind(':rotation', $rotation)
           ->execute();
        $cycle_id = $db->lastInsertId();
    } else {
        $cycle_id = $existing_cycle['cycle_id'];
        $db->query("UPDATE member_workout_cycles SET status = 'active', generated_at = NOW() 
                    WHERE cycle_id = :cid")
           ->bind(':cid', $cycle_id)
           ->execute();
    }

    $result = buildWorkoutProgramFromTemplate($member_id, $template, $level, $goal, [
        'duration_weeks' => 4,
    ]);

    if (!$result['success']) {
        return false;
    }

    $db->query("INSERT INTO member_workout_status (member_id, current_cycle_id, preferred_workout_days, last_workout_generated)
                VALUES (:mid, :cid, :days, CURDATE())
                ON DUPLICATE KEY UPDATE 
                current_cycle_id = VALUES(current_cycle_id), 
                last_workout_generated = CURDATE()")
       ->bind(':mid', $member_id)
       ->bind(':cid', $cycle_id)
       ->bind(':days', count($template['foci']))
       ->execute();

    return $result['program_id'];
}
/**
 * Link future sessions to workout days of a newly created program
 */
function link_routine_to_sessions($member_id, $program_id, $trainer_id) {
    $db = Database::getInstance();
    
    // Get workout days ordered by day_number
    $workout_days = $db->query("SELECT day_id, day_name, focus_area FROM workout_days WHERE program_id = :pid ORDER BY day_number")
        ->bind(':pid', $program_id)->resultSet();
    
    if (empty($workout_days)) return;
    
    // Get future sessions for this member (not completed, not cancelled), ordered by date and time
    $sessions = $db->query("
        SELECT session_id, session_date, start_time 
        FROM sessions 
        WHERE member_id = :mid AND trainer_id = :tid 
          AND session_date >= CURDATE() 
          AND status NOT IN ('Cancelled', 'Completed')
        ORDER BY session_date, start_time
    ")->bind(':mid', $member_id)->bind(':tid', $trainer_id)->resultSet();
    
    if (empty($sessions)) return;
    
    // Link sessions to workout days in order (cycle if more sessions than days)
    $num_days = count($workout_days);
    foreach ($sessions as $idx => $session) {
        $day_index = $idx % $num_days;
        $day = $workout_days[$day_index];
        
        // Update session with workout_day_id and enriched notes
        $db->query("UPDATE sessions SET workout_day_id = :day_id, notes = CONCAT(COALESCE(notes,''), ' | Workout: ', :focus) 
                    WHERE session_id = :sid")
            ->bind(':day_id', $day['day_id'])
            ->bind(':focus', $day['focus_area'] ?: $day['day_name'])
            ->bind(':sid', $session['session_id'])
            ->execute();
    }
}

function populate_workout_schedule($member_id, $program_id, $trainer_id) {
    $db = Database::getInstance();
    
    $program = $db->query("SELECT start_date, end_date, frequency_per_week FROM workout_programs WHERE program_id = :pid")
        ->bind(':pid', $program_id)->single();
    
    if (!$program || !$program['start_date']) {
        return false;
    }
    
    $workout_days = $db->query("
        SELECT day_id, day_number, scheduled_dow 
        FROM workout_days 
        WHERE program_id = :pid 
        AND scheduled_dow IS NOT NULL AND scheduled_dow != ''
        ORDER BY day_number
        LIMIT :limit
    ")->bind(':pid', $program_id)->bind(':limit', $program['frequency_per_week'])->resultSet();
    
    if (empty($workout_days)) {
        return false;
    }
    
    $db->query("DELETE FROM workout_schedule WHERE program_id = :pid")
        ->bind(':pid', $program_id)->execute();
    
    $start = new DateTime($program['start_date']);
    $end = new DateTime($program['end_date']);
    $end->modify('+1 day');
    
    $inserted = 0;
    $period = new DatePeriod($start, new DateInterval('P1D'), $end);
    
    foreach ($period as $date) {
        $current_weekday = $date->format('l');
        $date_str = $date->format('Y-m-d');
        
        foreach ($workout_days as $wd) {
            if ($wd['scheduled_dow'] == $current_weekday) {
                $db->query("
                    INSERT INTO workout_schedule 
                    (member_id, trainer_id, program_id, workout_day_id, scheduled_date, status, created_at)
                    VALUES (:mid, :tid, :pid, :did, :date, 'Scheduled', NOW())
                ")->bind(':mid', $member_id)
                  ->bind(':tid', $trainer_id)
                  ->bind(':pid', $program_id)
                  ->bind(':did', $wd['day_id'])
                  ->bind(':date', $date_str)
                  ->execute();
                $inserted++;
                break;
            }
        }
    }
    
    return $inserted > 0;
}

/**
 * Get smart exercise suggestions based on member's history
 */
function get_smart_exercise_suggestions($member_id, $goal, $level, $days_count) {
    $db = Database::getInstance();
    
    // Get member's exercise history (last 30 days)
    $history = $db->query("
        SELECT 
            e.exercise_id,
            e.exercise_name,
            e.difficulty,
            ec.category_id,
            ec.category_name,
            MAX(eph.weight_used) as max_weight,
            AVG(eph.sets_completed) as avg_sets,
            eph.perceived_difficulty,
            COUNT(*) as times_done
        FROM exercise_performance_history eph
        JOIN exercises e ON eph.exercise_id = e.exercise_id
        LEFT JOIN exercise_categories ec ON e.category_id = ec.category_id
        WHERE eph.member_id = :mid
        AND eph.completed_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY e.exercise_id
        ORDER BY times_done ASC, max_weight DESC
    ")->bind(':mid', $member_id)->resultSet();
    
    // Get exercises never done before
    $never_done = $db->query("
        SELECT e.*, ec.category_name
        FROM exercises e
        LEFT JOIN exercise_categories ec ON e.category_id = ec.category_id
        WHERE e.exercise_id NOT IN (
            SELECT DISTINCT exercise_id FROM exercise_performance_history 
            WHERE member_id = :mid
        )
        AND e.difficulty <= :level
        ORDER BY RAND()
        LIMIT 20
    ")->bind(':mid', $member_id)->bind(':level', $level)->resultSet();
    
    // Build suggestions per day
    $suggestions = [];
    $focus_areas = ['Chest', 'Back', 'Legs', 'Shoulders', 'Core', 'Cardio'];
    
    for($i = 1; $i <= $days_count; $i++) {
        $day_suggestions = [];
        
        // Pick 3-5 exercises for this day
        $focus = $focus_areas[($i-1) % count($focus_areas)];
        
        // First, suggest exercises they struggled with (for improvement)
        foreach($history as $h) {
            if(count($day_suggestions) >= 5) break;
            if($h['perceived_difficulty'] == 'hard' && $h['times_done'] < 3) {
                $day_suggestions[] = [
                    'id' => $h['exercise_id'],
                    'name' => $h['exercise_name'],
                    'diff' => $h['difficulty'],
                    'reason' => 'Needs improvement',
                    'sets' => $h['avg_sets'],
                    'reps' => '8-12',
                    'rest' => 60
                ];
            }
        }
        
        // Then suggest new exercises they haven't tried
        foreach($never_done as $nd) {
            if(count($day_suggestions) >= 6) break;
            // Check if category matches focus area
            if(strpos(strtolower($nd['category_name']), strtolower($focus)) !== false || 
               strpos(strtolower($nd['exercise_name']), strtolower($focus)) !== false) {
                $day_suggestions[] = [
                    'id' => $nd['exercise_id'],
                    'name' => $nd['exercise_name'],
                    'diff' => $nd['difficulty'],
                    'reason' => 'New exercise recommendation',
                    'sets' => 3,
                    'reps' => '10-12',
                    'rest' => 60
                ];
            }
        }
        
        // Fill remaining with random exercises
        if(count($day_suggestions) < 4) {
            $random = $db->query("
                SELECT exercise_id, exercise_name, difficulty
                FROM exercises
                WHERE difficulty <= :level
                ORDER BY RAND()
                LIMIT :limit
            ")->bind(':level', $level)->bind(':limit', 6 - count($day_suggestions))->resultSet();
            
            foreach($random as $r) {
                $day_suggestions[] = [
                    'id' => $r['exercise_id'],
                    'name' => $r['exercise_name'],
                    'diff' => $r['difficulty'],
                    'reason' => 'Suggested for variety',
                    'sets' => 3,
                    'reps' => '10-12',
                    'rest' => 60
                ];
            }
        }
        
        $suggestions[] = [
            'day' => $i,
            'focus' => $focus,
            'exercises' => $day_suggestions
        ];
    }
    
    return $suggestions;
}
// ============================================
// HELPER FUNCTIONS FOR SETTINGS
// ============================================

/**
 * Get a system setting value by key
 * @param string $key Setting key
 * @param mixed $default Default value if not found
 * @return mixed Setting value
 */
function getSetting($key, $default = null) {
    static $settings = null;
    
    // Cache all settings in static variable to avoid repeated DB queries
    if ($settings === null) {
        try {
            $db = Database::getInstance();
            $result = $db->query("SELECT setting_key, setting_value FROM settings")->resultSet();
            foreach ($result as $row) {
                $settings[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Exception $e) {
            error_log("Failed to load settings: " . $e->getMessage());
            return $default;
        }
    }
    
    return isset($settings[$key]) ? $settings[$key] : $default;
}

/**
 * Check if email notifications are enabled
 */
function isEmailEnabled() {
    return getSetting('enable_email_notifications', 1) == 1;
}

/**
 * Check if SMS notifications are enabled
 * @note Requires SMS API configuration (Twilio, Semaphore, etc.)
 */
function isSMSEnabled() {
    return getSetting('enable_sms_notifications', 0) == 1;
}

/**
 * Check if in-app notifications are enabled
 */
function isInAppEnabled() {
    return getSetting('enable_inapp_notifications', 1) == 1;
}

/**
 * Get max login attempts before lockout
 */
function getMaxLoginAttempts() {
    return (int)getSetting('max_login_attempts', 5);
}

/**
 * Check if 2FA is required for admin accounts
 * @note Requires 2FA implementation (see auth.php for instructions)
 */
function is2FARequired() {
    return getSetting('require_2fa', 0) == 1;
}

/**
 * Normalize a Philippine mobile number to this app's canonical 09XXXXXXXXX
 * form (matches the pattern="[0-9]{11}" already enforced client-side on
 * every phone input). Accepts 09XXXXXXXXX, +639XXXXXXXXX, 639XXXXXXXXX, or
 * 9XXXXXXXXX, with stray spaces/dashes/parens. Returns null if the input
 * doesn't resolve to a valid-looking PH mobile number.
 *
 * Deliberately outputs the app's own canonical format rather than whatever
 * the gateway wants (PhilSMS wants 639XXXXXXXXX, no leading 0/+) — that
 * conversion happens at the end of philSmsSendRaw() instead, so a future
 * gateway swap only ever touches that one function.
 */
function normalizePhoneNumber($raw) {
    $digits = preg_replace('/\D/', '', (string)$raw);

    if (strlen($digits) === 12 && substr($digits, 0, 2) === '63') {
        $digits = '0' . substr($digits, 2); // 639XXXXXXXXX -> 09XXXXXXXXX
    } elseif (strlen($digits) === 10 && $digits[0] === '9') {
        $digits = '0' . $digits; // 9XXXXXXXXX -> 09XXXXXXXXX
    }

    return preg_match('/^09\d{9}$/', $digits) ? $digits : null;
}

/**
 * The one seam that actually talks to the PhilSMS gateway. Isolated into its
 * own function on purpose (see docs/sms_implementation_plan.md) — PhilSMS
 * publishes a real, confirmed REST contract. Base API endpoint confirmed
 * directly from the account dashboard as dashboard.philsms.com (NOT
 * app.philsms.com, which some third-party docs/examples use instead):
 * POST https://dashboard.philsms.com/api/v3/sms/send, Bearer token auth, JSON body.
 *
 * @param string $normalizedPhone Already run through normalizePhoneNumber()
 * @param string $message
 * @return bool
 */
function philSmsSendRaw($normalizedPhone, $message) {
    // Dev-only fake mode — see includes/config.php. Lets every caller's
    // Sent/Failed branch be exercised locally without real credentials or
    // spending real credits.
    if (SMS_FAKE_MODE === '1') {
        error_log("SMS_FAKE_MODE: would send to {$normalizedPhone}: {$message}");
        return true;
    }
    if (SMS_FAKE_MODE === 'fail') {
        error_log("SMS_FAKE_MODE(fail): would send to {$normalizedPhone}: {$message}");
        return false;
    }

    // PhilSMS wants the number as 639XXXXXXXXX — country code, no leading
    // 0, no '+'. $normalizedPhone is always 09XXXXXXXXX (11 digits) here.
    $gatewayPhone = '63' . substr($normalizedPhone, 1);

    $payload = [
        'recipient' => $gatewayPhone,
        'sender_id' => PHILSMS_SENDER_ID,
        'type'      => 'plain',
        'message'   => $message,
    ];

    $ch = curl_init('https://dashboard.philsms.com/api/v3/sms/send');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15, // same rationale as mailer.php's PHPMailer::Timeout
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . PHILSMS_API_TOKEN,
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
    ]);
    $raw       = curl_exec($ch);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        error_log("philSmsSendRaw: cURL error sending to {$normalizedPhone}: {$curlError}");
        return false;
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        error_log("philSmsSendRaw: non-JSON response sending to {$normalizedPhone}: {$raw}");
        return false;
    }

    $success = ($decoded['status'] ?? '') === 'success';
    if (!$success) {
        error_log("philSmsSendRaw: gateway reported failure for {$normalizedPhone}: " . ($decoded['message'] ?? $raw));
    }
    return $success;
}

/**
 * Send an SMS via PhilSMS. Mirrors sendEmail()'s contract in
 * includes/mailer.php: bool-only return, no DB logging in here — callers
 * insert their own `notifications` row, same as they already do for email.
 * @param string $phone Recipient phone number
 * @param string $message SMS message
 * @return bool Success status
 */
function sendSMS($phone, $message) {
    if (!isSMSEnabled()) {
        return false;
    }

    $normalized = normalizePhoneNumber($phone);
    if ($normalized === null) {
        error_log("sendSMS skipped (invalid/blank phone number '{$phone}')");
        return false;
    }

    // SMS_FAKE_MODE (dev-only, see config.php) bypasses the credential guard
    // on purpose — it exists specifically to test this path before a real
    // PhilSMS account/token exists.
    if (SMS_FAKE_MODE === '' && empty(PHILSMS_API_TOKEN)) {
        error_log("sendSMS skipped (PhilSMS API token not configured in .env): to={$phone}");
        return false;
    }

    try {
        return philSmsSendRaw($normalized, $message);
    } catch (Throwable $e) {
        error_log("sendSMS failed to {$phone}: " . $e->getMessage());
        return false;
    }
}

/**
 * Send 2FA verification code (placeholder for future implementation)
 * @param string $email User email
 * @param string $code Verification code
 * @return bool Success status
 */
function send2FACode($email, $code) {
    // TODO: Implement 2FA code delivery (email or SMS)
    // This function should send the verification code to the user
    // For email: use your existing email system
    // For SMS: call sendSMS() above
    
    $subject = "Your JC Fitness Verification Code";
    $message = "Your verification code is: {$code}\n\nThis code will expire in 10 minutes.";
    
    // You can use your existing email function here
    // return sendEmail($email, $subject, $message);
    
    error_log("2FA code {$code} would be sent to {$email}");
    return false; // Not implemented yet
}
// ============================================
// CHECK IF WORKOUT DAY WAS COMPLETED
// ============================================

/**
 * Check if a workout day was completed by member on a specific date
 * @param int $member_id
 * @param int $day_id  
 * @param string|null $date (YYYY-MM-DD format, defaults to today)
 * @return bool
 */
function isWorkoutDayCompleted($member_id, $day_id, $date = null) {
    if (!$date) $date = date('Y-m-d');
    $db = Database::getInstance();
    $result = $db->query("SELECT COUNT(*) as cnt 
                          FROM exercise_logs el
                          JOIN workout_exercises we ON el.workout_exercise_id = we.workout_exercise_id
                          JOIN workout_days wd ON we.day_id = wd.day_id
                          WHERE wd.day_id = :day_id 
                          AND el.member_id = :member_id
                          AND DATE(el.log_date) = :date")
                 ->bind(':day_id', $day_id)
                 ->bind(':member_id', $member_id)
                 ->bind(':date', $date)
                 ->single();
    return $result['cnt'] > 0;
}

// ============================================
// CHECK AND GENERATE NEW WEEK WORKOUT
// ============================================

/**
 * Check if member needs a new weekly workout and generate if needed
 * @param int $member_id
 * @return bool|int - false if not needed, program_id if generated
 */
function checkAndGenerateNewWeekWorkout($member_id) {
    if (needsNewWorkout($member_id)) {
        return generateWeeklyWorkout($member_id);
    }
    return false;
}
?>