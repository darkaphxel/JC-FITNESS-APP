<?php
// ============================================
// BRAND AMBASSADOR - VENUE RENTAL PAYMENTS: AJAX ENDPOINTS
// Used by the shared "Record rental payment" dialog
// (includes/ui_modals/rental_payment.php) on Sessions (venue booking details)
// and Payments ("Record rental payment"). Rules + writes live in
// includes/rental_payments.php; everything is scoped to the BA's branch.
//
// GET  ajax=open                 active bookings with a balance due (the picker)
// GET  ajax=booking&id=          one booking: fee, paid, balance, payments
// POST action=record  (CSRF)     booking_id, amount, payment_method, reference_number,
//                                payment_date, payer, notes, payment_confirmed=1, proof (file)
// POST action=refund  (CSRF)     payment_id, reason
// POST action=set_fee (CSRF)     booking_id, rental_fee ('' = no charge)
// Plain session check that always answers JSON (like sessions_ajax.php).
// ============================================

header('Content-Type: application/json');

require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/rental_payments.php';

$session = Session::getInstance();
if (!$session->isLoggedIn() || $session->getUserRole() !== 'brand_ambassador') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Session expired. Please log in again.']);
    exit;
}
$branch_id = (int)$session->getBranchId();
$admin_id  = (int)$session->getUserId();
$db        = Database::getInstance();

function rpOut(array $a) { echo json_encode($a); exit; }
function rpFail(string $m, int $code = 200) { if ($code !== 200) http_response_code($code); rpOut(['success' => false, 'message' => $m]); }

if (!jcRentalReady()) rpFail('Rental payments need the database update (migrations/2026_10_rental_payments.sql).');

// ── Reads ───────────────────────────────────────────────────────────
$ajax = (string)($_GET['ajax'] ?? '');
if ($ajax === 'open') {
    rpOut(['success' => true, 'bookings' => jcRentalOpenBookings($db, $branch_id)]);
}
if ($ajax === 'booking') {
    $b = jcRentalBooking($db, (int)($_GET['id'] ?? 0), $branch_id);
    if (!$b) rpFail('Booking not found in your branch.');
    rpOut(['success' => true, 'booking' => jcRentalJson($db, $b)]);
}

// ── Writes ──────────────────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') rpFail('Unknown request.');
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) rpFail('Your session has expired or the request was not valid. Please reload the page and try again.', 403);
$action = (string)($_POST['action'] ?? '');
$who = function () use ($db, $admin_id) {
    $u = $db->query("SELECT first_name, last_name FROM users WHERE user_id = :u")->bind(':u', $admin_id)->single();
    return $u ? trim(html_entity_decode($u['first_name'] . ' ' . $u['last_name'], ENT_QUOTES, 'UTF-8')) : '';
};
$rollback = function () use ($db) { if ($db->getConnection()->inTransaction()) $db->rollback(); };

// Record a payment: rule check on the locked booking, then insert (proof stored first, removed on any failure)
if ($action === 'record') {
    $bookingId = (int)($_POST['booking_id'] ?? 0);
    $method    = (string)($_POST['payment_method'] ?? '');
    $reference = trim((string)($_POST['reference_number'] ?? ''));
    $amount    = (string)($_POST['amount'] ?? '');
    $date      = trim((string)($_POST['payment_date'] ?? '')) ?: date('Y-m-d');
    $payer     = trim((string)($_POST['payer'] ?? ''));
    $notes     = trim((string)($_POST['notes'] ?? ''));
    if (!$bookingId) rpFail('Choose the booking this payment is for.');
    if (($_POST['payment_confirmed'] ?? '') !== '1') rpFail('Tick "I checked this payment" to record it.');
    if (mb_strlen($reference) > 100 || mb_strlen($payer) > 150 || mb_strlen($notes) > 500) rpFail('One of the fields is too long.');

    $proof = null;
    if (isset($_FILES['proof']) && ($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $stored = jcStorePaymentProof($_FILES['proof']);
        if (!$stored['success']) rpFail($stored['message']);
        $proof = $stored['path'];
    }
    try {
        $db->beginTransaction();
        $b = jcRentalBooking($db, $bookingId, $branch_id, true);
        if (!$b) { $rollback(); if ($proof) jcDeletePaymentProof($proof); rpFail('Booking not found in your branch.'); }
        $sum = jcRentalSummary($db, $b);
        if ($err = jcRentalPaymentError($b, $sum, $method, $reference, $proof, $amount, $date)) {
            $rollback(); if ($proof) jcDeletePaymentProof($proof); rpFail($err);
        }
        $payer = $payer !== '' ? $payer : trim(html_entity_decode((string)$b['organizer'], ENT_QUOTES, 'UTF-8'));
        if ($payer === '') { $rollback(); if ($proof) jcDeletePaymentProof($proof); rpFail('Enter who paid (the organizer / client).'); }
        [$pid, $receipt] = jcRentalInsertPayment($db, $b, round((float)$amount, 2), $method, $reference, $proof, $date, $payer, $notes, $admin_id);
        $db->commit();
        $after = jcRentalSummary($db, $b);
        rpOut(['success' => true, 'payment_id' => $pid, 'receipt' => $receipt, 'booking' => jcRentalJson($db, $b),
               'message' => 'Payment recorded — receipt ' . $receipt . '.'
                          . ($after['balance'] > 0 ? ' ' . jcRentalMoney($after['balance']) . ' still due.' : ' The rental is fully paid.')]);
    } catch (Exception $e) {
        $rollback();
        if ($proof) jcDeletePaymentProof($proof);
        error_log('rental record error: ' . $e->getMessage());
        rpFail('Could not record the payment. Please try again.');
    }
}

// Refund one completed rental payment (it leaves revenue)
if ($action === 'refund') {
    $paymentId = (int)($_POST['payment_id'] ?? 0);
    $reason    = trim((string)($_POST['reason'] ?? ''));
    if (!$paymentId) rpFail('Invalid request.');
    if (mb_strlen($reason) > 255) rpFail('Keep the reason under 255 characters.');
    try {
        $db->beginTransaction();
        if ($err = jcRentalRefundPayment($db, $paymentId, $branch_id, $reason, $who())) { $rollback(); rpFail($err); }
        $bid = (int)$db->query("SELECT venue_booking_id FROM payments WHERE payment_id = :p")->bind(':p', $paymentId)->single()['venue_booking_id'];
        $db->commit();
        $b = $bid ? jcRentalBooking($db, $bid, $branch_id) : null;
        rpOut(['success' => true, 'message' => 'Payment marked refunded.', 'booking' => $b ? jcRentalJson($db, $b) : null]);
    } catch (Exception $e) {
        $rollback();
        error_log('rental refund error: ' . $e->getMessage());
        rpFail('Could not refund the payment. Please try again.');
    }
}

// Set / change / clear the rental fee (never below what was already paid)
if ($action === 'set_fee') {
    $bookingId = (int)($_POST['booking_id'] ?? 0);
    [$fee, $feeErr] = jcRentalParseFee($_POST['rental_fee'] ?? '');
    if (!$bookingId) rpFail('Invalid request.');
    if ($feeErr) rpFail($feeErr);
    try {
        $db->beginTransaction();
        $b = jcRentalBooking($db, $bookingId, $branch_id, true);
        if (!$b) { $rollback(); rpFail('Booking not found in your branch.'); }
        if ($err = jcRentalSetFee($db, $b, jcRentalSummary($db, $b), $fee)) { $rollback(); rpFail($err); }
        $db->commit();
        $b = jcRentalBooking($db, $bookingId, $branch_id);
        rpOut(['success' => true, 'message' => $fee === null ? 'Rental fee cleared (no charge).' : 'Rental fee set to ' . jcRentalMoney($fee) . '.',
               'booking' => jcRentalJson($db, $b)]);
    } catch (Exception $e) {
        $rollback();
        error_log('rental fee error: ' . $e->getMessage());
        rpFail('Could not save the fee. Please try again.');
    }
}

rpFail('Unknown request.');
