<?php
// ============================================================
// A member's payment receipt as a PDF
//   receipt.php?id=PAYMENT_ID             opens inline (browser PDF viewer)
//   receipt.php?id=PAYMENT_ID&download=1  saves the file
//   receipt.php?id=PAYMENT_ID&print=1     inline, asks the viewer to print
//
// Members only, and only their own payments (by user_id from the session,
// never from the request). Paid / refunded / partial payments only — a payment
// still under review or rejected has no receipt yet (payments.php shows its
// status instead). Layout + line items: includes/payment_receipt.php.
// ============================================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/plan_pricing.php';
require_once '../includes/pt_packages.php';      // a PT package payment's line (jcPtPayCols / jcPtPayJoin)
require_once '../includes/payment_receipt.php';

$session = Session::getInstance();
$auth    = Auth::getInstance();
$auth->requireRole(['member']);

$deny = function (int $code, string $title, string $msg) {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    $e = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    exit('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>' . $e($title) . '</title><style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
       . 'font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#f3f4f6;color:#111316;padding:16px}'
       . '.b{max-width:380px;background:#fff;border-radius:16px;padding:28px 26px;text-align:center;box-shadow:0 10px 30px -12px rgba(0,0,0,.2)}'
       . 'h1{font-size:18px;margin:0 0 6px}p{font-size:14px;color:#6b7280;margin:0;line-height:1.5}</style></head>'
       . '<body><div class="b"><h1>' . $e($title) . '</h1><p>' . $e($msg) . '</p></div></body></html>');
};

$paymentId = (int)($_GET['id'] ?? 0);
if ($paymentId <= 0) $deny(400, 'Receipt not found', 'This link is missing the payment number.');

$db  = Database::getInstance();
$uid = (int)$session->getUserId();
$p = $db->query("
    SELECT p.*, m.member_code, u.first_name, u.last_name, u.email,
           mp.plan_name, mp.features AS plan_features, mp.duration_months AS plan_months,
           TRIM(CONCAT_WS(' ', vu.first_name, vu.last_name)) AS verifier_name,
           TRIM(CONCAT_WS(' ', pu.first_name, pu.last_name)) AS recorder_name
           " . jcPtPayCols() . "
    FROM payments p" . jcPtPayJoin() . "
    JOIN members m ON m.member_id = p.member_id
    JOIN users u   ON u.user_id = m.user_id
    LEFT JOIN membership_plans mp ON mp.plan_id = p.plan_id
    LEFT JOIN users vu ON vu.user_id = p.verified_by
    LEFT JOIN users pu ON pu.user_id = p.processed_by AND p.processed_by <> m.user_id
    WHERE p.payment_id = :p AND m.user_id = :u
")->bind(':p', $paymentId)->bind(':u', $uid)->single();

if (!$p) $deny(404, 'Receipt not found', 'We couldn\'t find this payment in your account.');
if (!jcReceiptHasPdf($p['payment_status'])) {
    $deny(409, 'No receipt yet', $p['payment_status'] === 'Pending'
        ? 'Your receipt will be ready once your Club Admin verifies this payment.'
        : 'This payment wasn\'t accepted, so there is no receipt for it.');
}

// Same plan wording as Payment history (member/payments.php)
$premium = (int)((json_decode((string)($p['plan_features'] ?? ''), true) ?: [])['trainer_sessions'] ?? 0) > 0;
$months  = max(1, (int)(($p['term_months'] ?? null) ?: ($p['plan_months'] ?: 1)));
[$plan, $sub] = jcReceiptLineFor($p, $premium, $months);   // a PT package, an other sale (imported), or the plan

jcReceiptPdf([
    'receipt'  => (string)$p['receipt_number'],
    'status'   => $p['payment_status'],
    'date'     => date('M j, Y', strtotime($p['payment_date'])),
    'method'   => (string)$p['payment_method'],
    'ref'      => jcReceiptText($p['reference_number'] ?? ''),
    'verified' => $p['verified_at'] ? date('M j, Y · g:i A', strtotime($p['verified_at'])) : '',
    'verifier' => jcReceiptText($p['verifier_name'] ?? ''),
    'recorder' => jcReceiptText($p['recorder_name'] ?? ''),
    'created'  => $p['created_at'] ? date('M j, Y · g:i A', strtotime($p['created_at'])) : '',
    'member'   => [
        'name'  => jcReceiptText($p['first_name'] . ' ' . $p['last_name']),
        'code'  => jcReceiptText($p['member_code'] ?? ''),
        'email' => jcReceiptText($p['email'] ?? ''),
    ],
    'issuer'   => jcReceiptIssuer($uid),
    'plan'     => $plan,
] + jcReceiptLines($p, $plan, $sub), !empty($_GET['download']), !empty($_GET['print']));
