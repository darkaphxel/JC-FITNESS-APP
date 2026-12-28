<?php
// ============================================================
// View a payment's proof of payment
//   payment_proof.php?payment_id=123
//
// The files live in storage/proofs/ (web access denied by storage/.htaccess);
// this endpoint is the only way to open them.
// Access: Project Manager — any payment; Brand Ambassador — only payments of
// their own branch (branch from the DB, never from the request): a member's
// payment by the member's branch, a venue rental payment by the booking's
// branch (includes/rental_payments.php); Member — only their own payments.
// Everyone else is refused by requireRole().
// ============================================================
require_once 'includes/session.php';
require_once 'includes/auth.php';
require_once 'includes/functions.php';
require_once 'includes/payment_proofs.php';
require_once 'includes/rental_payments.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['project_manager', 'brand_ambassador', 'member']);

$paymentId = (int)($_GET['payment_id'] ?? 0);
$deny = function (int $code, string $msg) { http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); exit($msg); };
if ($paymentId <= 0) $deny(400, 'Invalid request.');

$db  = Database::getInstance();
$row = $db->query("SELECT p.proof_of_payment, p.member_id, m.user_id, " . jcPayBranchCol() . " AS branch_id
                   FROM " . jcPayFromSql() . "
                   WHERE p.payment_id = :p")->bind(':p', $paymentId)->single();
if (!$row) $deny(404, 'Proof not found.');

$role = $session->getUserRole();
$uid  = (int)$session->getUserId();
if ($role === 'brand_ambassador') {
    $ba = $db->query("SELECT branch_id FROM users WHERE user_id = :u")->bind(':u', $uid)->single();
    if (!$ba || (int)$ba['branch_id'] <= 0 || (int)$ba['branch_id'] !== (int)$row['branch_id']) $deny(403, 'You can only open proofs of payments made in your branch.');
} elseif ($role === 'member') {
    if (empty($row['user_id']) || (int)$row['user_id'] !== $uid) $deny(403, 'You can only open your own proofs of payment.');
}

$path = jcPaymentProofFile($row['proof_of_payment']);
if (!$path) $deny(404, 'Proof not found.');

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
if (!isset(JC_PROOF_TYPES[$mime])) $deny(404, 'Proof not found.');   // never serve anything but a real JPG/PNG/PDF

if ($role !== 'member') logActivity('VIEW_PAYMENT_PROOF', 'payments', $paymentId);
header('Content-Type: ' . $mime);
header('Content-Disposition: inline; filename="payment-proof-' . $paymentId . '.' . JC_PROOF_TYPES[$mime] . '"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($path);
