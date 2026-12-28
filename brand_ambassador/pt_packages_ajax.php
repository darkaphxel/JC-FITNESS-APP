<?php
// ============================================
// BRAND AMBASSADOR - PT PACKAGE SALES: AJAX ENDPOINTS
// Used by the shared "Sell PT package" dialog (includes/ui_modals/pt_sale.php)
// on Payments and Members. Rules + writes live in includes/pt_packages.php;
// everything is scoped to the BA's branch.
//
// GET  ajax=open[&member_id=]   members who can buy one (Active, admitted), the
//                               packages on sale, the branch's trainers, the BA's
//                               discount limit (%); with member_id: that member's PT now
// GET  ajax=member&id=          one member's PT summary (sessions left, trainer, pending)
// POST action=sell (CSRF)       member_id, trainer_id, payment_method, reference_number,
//                               payment_date, notes, payment_confirmed=1, proof (file) +
//                               what is sold — package_id + months (1–12), or custom_sessions —
//                               + the discount (discount_id | discount_percent | adjustment_amount
//                               + adjustment_reason, includes/ui_adjust.php)
// The price is worked out here again (jcPtQuote + jcReadAdjustment), never taken from the form.
// A counter sale is paid on the spot, so it's Completed and the package starts at once (the
// trainer becomes the member's trainer). Members who buy online (member/payments.php) wait for
// the BA to verify on Payments instead.
// ============================================

header('Content-Type: application/json');

require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/payment_proofs.php';
require_once '../includes/pt_packages.php';

$session = Session::getInstance();
if (!$session->isLoggedIn() || $session->getUserRole() !== 'brand_ambassador') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Session expired. Please log in again.']);
    exit;
}
$branch_id = (int)$session->getBranchId();
$admin_id  = (int)$session->getUserId();
$db        = Database::getInstance();

function ptOut(array $a) { echo json_encode($a); exit; }
function ptFail(string $m, int $code = 200, array $extra = []) { if ($code !== 200) http_response_code($code); ptOut(['success' => false, 'message' => $m] + $extra); }
$dx = fn($s) => trim(html_entity_decode((string)($s ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

if (!jcPtReady()) ptFail('PT packages aren\'t set up on this database yet. Reload the page in a minute and try again.');

/** A member of this branch with their plan and trainer, or null. */
$memberRow = function (int $id) use ($db, $branch_id) {
    if ($id <= 0) return null;
    return $db->query("SELECT m.member_id, m.member_code, m.membership_status, m.membership_end_date, m.rfid_tag, m.primary_trainer_id,
                              m.user_id, u.first_name, u.last_name, u.email, mp.plan_name,
                              TRIM(CONCAT(tu.first_name, ' ', tu.last_name)) AS trainer_name
                       FROM members m
                       JOIN users u ON u.user_id = m.user_id
                       LEFT JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
                       LEFT JOIN trainers t ON t.trainer_id = m.primary_trainer_id
                       LEFT JOIN users tu ON tu.user_id = t.user_id
                       WHERE m.member_id = :m AND u.branch_id = :b")->bind(':m', $id)->bind(':b', $branch_id)->single() ?: null;
};
/** The member's PT, for the dialog. */
$ptJson = function (int $memberId) use ($dx) {
    $s = jcMemberPtSummary($memberId);
    return [
        'left'      => $s['left'],
        'booked'    => $s['booked'],
        'trainerId' => $s['trainer_id'],
        'trainer'   => $dx($s['trainer_name']),
        'pending'   => array_map(fn($p) => ['receipt' => $p['receipt_number'], 'sessions' => (int)$p['sessions_total']], $s['pending']),
        'active'    => array_map(fn($p) => ['name' => $p['package_name'], 'left' => (int)$p['left'], 'total' => (int)$p['sessions_total'],
                                            'trainer' => $dx($p['trainer_name']), 'expires' => $p['expires_on']], $s['active']),
    ];
};
/** A trainer's photo URL from users.profile_photo ('' when none). */
$photoUrl = fn($p) => $p ? BASE_PATH . '/' . ltrim((string)$p, '/') : '';

// ── Reads ────────────────────────────────────────────────────────────
$ajax = (string)($_GET['ajax'] ?? '');
if ($ajax === 'open') {
    // Admitted members whose membership is running (or in its grace days): PT needs gym access
    $rows = $db->query("SELECT m.member_id, m.member_code, m.membership_end_date, m.primary_trainer_id,
                               u.first_name, u.last_name, mp.plan_name
                        FROM members m
                        JOIN users u ON u.user_id = m.user_id
                        LEFT JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
                        WHERE u.branch_id = :b AND m.membership_status = 'Active' AND m.rfid_tag IS NOT NULL
                        ORDER BY u.first_name, u.last_name")->bind(':b', $branch_id)->resultSet();
    $members = array_map(fn($r) => ['id' => (int)$r['member_id'], 'name' => $dx($r['first_name'] . ' ' . $r['last_name']), 'code' => $r['member_code'],
                                    'plan' => $dx($r['plan_name']), 'until' => $r['membership_end_date'], 'trainerId' => $r['primary_trainer_id'] ? (int)$r['primary_trainer_id'] : null], $rows);
    $out = [
        'success'   => true,
        'members'   => $members,
        'packages'  => jcPtPackagesOnSale(),
        'maxMonths' => JC_PT_MAX_MONTHS,
        'maxCustom' => JC_PT_MAX_CUSTOM_SESSIONS,
        'trainers'  => array_map(fn($t) => ['id' => (int)$t['trainer_id'], 'name' => $dx($t['name']), 'spec' => $dx($t['specialization']),
                                            'years' => $t['years'] !== null ? (int)$t['years'] : null, 'photo' => $photoUrl($t['photo'] ?? null),
                                            'clients' => (int)$t['active_members'], 'leave' => (bool)$t['on_leave']], jcPtBranchTrainers($branch_id)),
        'capPct'    => jcMaxBaDiscountPct(),
    ];
    $mid = (int)($_GET['member_id'] ?? 0);
    if ($mid > 0) {
        $m = $memberRow($mid);
        if ($m) $out['member'] = ['id' => (int)$m['member_id'], 'name' => $dx($m['first_name'] . ' ' . $m['last_name']), 'code' => $m['member_code'],
                                  'plan' => $dx($m['plan_name']), 'until' => $m['membership_end_date'], 'status' => $m['membership_status'],
                                  'trainerId' => $m['primary_trainer_id'] ? (int)$m['primary_trainer_id'] : null, 'pt' => $ptJson($mid)];
    }
    ptOut($out);
}
if ($ajax === 'member') {
    $m = $memberRow((int)($_GET['id'] ?? 0));
    if (!$m) ptFail('Member not found in your branch.');
    ptOut(['success' => true, 'pt' => $ptJson((int)$m['member_id'])]);
}

// ── Sell ─────────────────────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') ptFail('Unknown request.');
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) ptFail('Your session has expired or the request was not valid. Please reload the page and try again.', 403);
if (($_POST['action'] ?? '') !== 'sell') ptFail('Unknown action.');

$m = $memberRow((int)($_POST['member_id'] ?? 0));
if (!$m) ptFail('Choose a member from your branch.', 200, ['field' => 'member']);
if ($m['membership_status'] !== 'Active' || empty($m['rfid_tag'])) {
    ptFail($dx($m['first_name']) . '\'s membership isn\'t active, so they can\'t train with a coach yet. Renew the membership first.', 200, ['field' => 'member']);
}
// What is sold: a package for 1–12 months, or a custom number of sessions — priced here (jcPtQuote)
$custom = (int)($_POST['custom_sessions'] ?? 0);
$months = (int)($_POST['months'] ?? 1);
if ($custom > 0) {
    $pkg = jcPtQuote(0, 1, $custom);
    if (!$pkg) ptFail('Custom sessions: a whole number from 1 to ' . JC_PT_MAX_CUSTOM_SESSIONS . '.', 200, ['field' => 'package']);
} else {
    if ($months < 1 || $months > JC_PT_MAX_MONTHS) ptFail('Months: from 1 to ' . JC_PT_MAX_MONTHS . '.', 200, ['field' => 'package']);
    $pkg = jcPtQuote((int)($_POST['package_id'] ?? 0), $months);
    if (!$pkg) ptFail('Choose a PT package that is on sale.', 200, ['field' => 'package']);
}
$trainerId = (int)($_POST['trainer_id'] ?? 0);
$trainer = null;
foreach (jcPtBranchTrainers($branch_id) as $t) if ((int)$t['trainer_id'] === $trainerId) $trainer = $t;
if (!$trainer) ptFail('Choose an active trainer from your branch.', 200, ['field' => 'trainer']);

// one package waiting for verification at a time (an online purchase may already be in)
$waiting = $db->query("SELECT p.receipt_number FROM member_pt_packages mpp JOIN payments p ON p.payment_id = mpp.payment_id
                       WHERE mpp.member_id = :m AND mpp.status = 'Pending' LIMIT 1")->bind(':m', (int)$m['member_id'])->single();
if ($waiting) ptFail('This member already bought a PT package online (receipt ' . $waiting['receipt_number'] . ') that is waiting for verification. Verify or reject it on Payments first.');

$method = (string)($_POST['payment_method'] ?? '');
$isCard = in_array($method, JC_CARD_PAYMENT_METHODS, true);
if (!in_array($method, JC_STAFF_PAYMENT_METHODS, true)) ptFail('Payment method must be GCash, Bank Transfer, Credit Card or Debit Card.', 200, ['field' => 'method']);
$reference = sanitize(trim((string)($_POST['reference_number'] ?? '')));
if ($reference === '') ptFail($isCard ? 'Enter the card terminal approval code.' : 'Enter the payment reference number.', 200, ['field' => 'reference']);
if (mb_strlen($reference) > 100) ptFail('Reference number: 100 characters at most.', 200, ['field' => 'reference']);
if (jcReferenceTaken($method, $reference)) ptFail('This reference number is already used on another ' . $method . ' payment.', 200, ['field' => 'reference']);
$payDate = (string)($_POST['payment_date'] ?? date('Y-m-d'));
$d = DateTime::createFromFormat('!Y-m-d', $payDate);
if (!$d || $d->format('Y-m-d') !== $payDate || $payDate > date('Y-m-d') || $payDate < date('Y-m-d', strtotime('-60 days'))) {
    ptFail('Enter the payment date (today or up to 60 days back).', 200, ['field' => 'date']);
}
$notes = sanitize(trim((string)($_POST['notes'] ?? '')));
if (mb_strlen($notes) > 500) ptFail('Notes: 500 characters at most.', 200, ['field' => 'notes']);
// A listed discount applies in full; the BA's own ("Other") is limited to max_ba_discount_pct of the price
$adj = jcReadAdjustment($_POST, $pkg['price'], true, $pkg['price'], 'pt');
if (!$adj['ok']) ptFail($adj['message'], 200, ['field' => 'adjust']);
if (($_POST['payment_confirmed'] ?? '') !== '1') {
    ptFail($isCard ? 'Tick "I checked this payment on the card terminal" to record the sale.' : 'Tick "I checked this payment in the GCash / bank account" to record the sale.', 200, ['field' => 'confirm']);
}
$proof = null;
if (isset($_FILES['proof']) && ($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
    $st = jcStorePaymentProof($_FILES['proof']);
    if (!$st['success']) ptFail($st['message'], 200, ['field' => 'proof']);
    $proof = $st['path'];
}
if (!$isCard && !$proof) ptFail('Attach the proof of payment for ' . $method . '.', 200, ['field' => 'proof']);

$memberName = $dx($m['first_name'] . ' ' . $m['last_name']);
try {
    $db->beginTransaction();
    $sale = jcPtCreatePurchase([
        'member_id' => (int)$m['member_id'], 'package' => $pkg, 'trainer_id' => $trainerId, 'method' => $method,
        'reference' => $reference, 'proof' => $proof, 'status' => 'Completed', 'adjustment' => $adj, 'user_id' => $admin_id,
        'payment_date' => $payDate, 'notes' => $notes !== '' ? $notes : 'Sold at the front desk.',
    ]);
    if ($adj['amount'] != 0) {
        jcSaveDiscountCols($sale['payment_id'], $adj);   // which listed discount / what %
        jcLogAdjustment($sale['payment_id'], 0, null, $adj['amount'], $adj['reason'], [
            'receipt' => $sale['receipt'], 'member' => $memberName, 'for' => jcPtLabel($pkg['name'], $pkg['sessions']),
            'price' => $pkg['price'], 'paid' => $sale['amount'], 'where' => 'pt_sale',
            'discount_id' => $adj['discount_id'], 'percent' => $adj['percent'],
        ]);
    }
    logActivity('PT_PACKAGE_SALE', 'member_pt_packages', $sale['member_package_id'], null, [
        'member' => $memberName, 'member_code' => $m['member_code'], 'package' => $pkg['name'], 'sessions' => $pkg['sessions'],
        'months' => $pkg['custom'] ? null : $pkg['months'], 'custom' => $pkg['custom'], 'rate_from' => $pkg['custom'] ? $pkg['rate_from'] : null,
        'trainer' => $dx($trainer['name']), 'price' => $pkg['price'], 'paid' => $sale['amount'],
        'adjustment' => $adj['amount'], 'discount' => $adj['amount'] < 0 ? html_entity_decode((string)$adj['reason'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null,
        'receipt' => $sale['receipt'], 'method' => $method,
        'trainer_changed' => (int)$m['primary_trainer_id'] !== $trainerId && !empty($m['primary_trainer_id']),
    ]);
    $db->commit();
} catch (Throwable $e) {
    if ($db->getConnection()->inTransaction()) $db->rollback();
    if ($proof) jcDeletePaymentProof($proof);
    error_log('PT package sale failed: ' . $e->getMessage());
    ptFail('The sale could not be saved. Please try again.');
}

ptOut(['success' => true, 'receipt' => $sale['receipt'], 'payment_id' => $sale['payment_id'],
       'message' => jcPtSessionsText($pkg['sessions']) . ' with ' . $dx($trainer['name']) . ' sold to ' . $memberName . ' — ₱' . number_format($sale['amount'], 2)
                  . ' (receipt ' . $sale['receipt'] . '). The package is active.']);
