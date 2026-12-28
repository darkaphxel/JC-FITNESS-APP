<?php
// ============================================================
// Venue rental payments — the one place for their rules, reads and writes.
//
// A rental payment is an ordinary payments row
// (migrations/2026_10_rental_payments.sql): payment_category 'Rental',
// venue_booking_id, branch_id = the booking's branch, payer_name, and no
// member / plan. The BA records it as Completed on the spot, under the same
// cashless rule as staff membership payments (includes/payment_proofs.php):
// GCash / Bank Transfer / Credit Card / Debit Card, a reference number (card:
// the terminal approval code), a proof for GCash / Bank Transfer, and a
// reference no other payment uses. A recorded payment can be marked Refunded
// (revenue counts Completed only, like every other payment).
//
// Fee: venue_bookings.rental_fee (NULL = no charge). Balance = fee − the
// booking's Completed rental payments. Status: see jcRentalStatus().
//
// Reading payments together with their branch — Payments pages, dashboards,
// Reports, Analytics: jcPayFromSql() + jcPayBranchCol() (a rental counts under
// the booking's branch, a membership payment under the member's branch).
//
// Users: brand_ambassador/rental_payments_ajax.php (record / refund / fee),
// sessions_ajax.php (book, cancel), BA + PM payments.php, payment_proof.php,
// includes/report_functions.php, includes/analytics_functions.php, dashboards.
// ============================================================

require_once __DIR__ . '/payment_proofs.php';   // cashless rule, proof files, reference check

const JC_RENTAL_METHODS = JC_STAFF_PAYMENT_METHODS;   // GCash, Bank Transfer, Credit Card, Debit Card
const JC_RENTAL_FEE_MAX = 1000000;                    // ₱1M — a typo guard, not a business rule
// Payments type filter. PT packages = payment_category 'PT Package' (includes/pt_packages.php);
// other sales = 'Other' (walk-ins, fees… brought in by the Sales records import — includes/data_import.php)
const JC_PAY_TYPES      = ['membership' => 'Memberships', 'pt' => 'PT packages', 'rental' => 'Venue rentals', 'other' => 'Other sales'];
// status => [label, badge variant]
const JC_RENTAL_STATUS  = [
    'none'     => ['No charge', 'neutral'],
    'unpaid'   => ['Unpaid', 'danger'],
    'partial'  => ['Partially paid', 'warning'],
    'paid'     => ['Paid', 'success'],
    'kept'     => ['Payment kept', 'info'],
    'refunded' => ['Refunded', 'neutral'],
];

/** true once migrations/2026_10_rental_payments.sql has run on this database */
function jcRentalReady(): bool {
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool)Database::getInstance()->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                                                           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments'
                                                             AND COLUMN_NAME = 'payment_category'")->single();
        } catch (Exception $e) { $ready = false; }
    }
    return $ready;
}

// ── Payments with their branch (aliases p, m, u) ─────────────────────────────
/** "payments p … members m … users u" — LEFT joins once rentals exist (a rental has no member). */
function jcPayFromSql(): string {
    $j = jcRentalReady() ? 'LEFT JOIN' : 'JOIN';
    return "payments p $j members m ON m.member_id = p.member_id $j users u ON u.user_id = m.user_id";
}
/** The branch a payment counts under: where a rental was paid, else the member's branch. */
function jcPayBranchCol(): string {
    return jcRentalReady() ? 'COALESCE(p.branch_id, u.branch_id)' : 'u.branch_id';
}
/** " AND …" for a Payments type filter ('membership' | 'pt' | 'rental' | 'other'); '' = all. */
function jcPayTypeSql(string $type): string {
    if (!jcRentalReady() || !isset(JC_PAY_TYPES[$type])) return '';
    return " AND p.payment_category = '" . ['membership' => 'Membership', 'pt' => 'PT Package', 'rental' => 'Rental', 'other' => 'Other'][$type] . "'";
}
/** What an 'Other' sale was, in SQL (alias p): its label (imported sales), else 'Other sales'. */
function jcPayOtherLabelSql(): string {
    return function_exists('jcDiscountsReady') && jcDiscountsReady() ? "COALESCE(NULLIF(p.item_label, ''), 'Other sales')" : "'Other sales'";
}
/** Who paid, for lists: the member, or the rental's payer (alias p, u). */
function jcPayNameSql(): string {
    return jcRentalReady() ? "COALESCE(CONCAT(u.first_name, ' ', u.last_name), p.payer_name, 'Walk-in client')" : "CONCAT(u.first_name, ' ', u.last_name)";
}
/** What a payment was for, for breakdowns (alias p, mp = membership_plans): the plan, 'Venue rental', 'PT packages' or an other sale's label. */
function jcPayPlanNameSql(): string {
    return jcRentalReady() ? "CASE WHEN p.payment_category = 'Rental' THEN 'Venue rental' WHEN p.payment_category = 'PT Package' THEN 'PT packages'
                                   WHEN p.payment_category = 'Other' THEN " . jcPayOtherLabelSql() . "
                                   ELSE COALESCE(mp.plan_name, 'Unassigned') END"
                           : "COALESCE(mp.plan_name, 'Unassigned')";
}
/** Group key that keeps venue rentals (-1), PT packages (-3) and other sales (-4) apart from plan-less membership payments (all have no plan_id). */
function jcPayPlanKeySql(): string {
    return jcRentalReady() ? "CASE WHEN p.payment_category = 'Rental' THEN -1 WHEN p.payment_category = 'PT Package' THEN -3 WHEN p.payment_category = 'Other' THEN -4 ELSE mp.plan_id END" : 'mp.plan_id';
}
/** Rental columns for a payments list (alias p + LEFT JOIN venue_bookings vb): '' before the migration. */
function jcPayRentalCols(): string {
    return jcRentalReady() ? ", p.payment_category, p.payer_name, p.venue_booking_id, vb.title AS rental_title, vb.booking_type AS rental_type,
                               vb.booking_date AS rental_date, vb.start_time AS rental_start, vb.end_time AS rental_end"
                           : ", 'Membership' AS payment_category, NULL AS payer_name, NULL AS venue_booking_id, NULL AS rental_title,
                               NULL AS rental_type, NULL AS rental_date, NULL AS rental_start, NULL AS rental_end";
}
/** The venue_bookings join that goes with jcPayRentalCols(). */
function jcPayRentalJoin(): string {
    return jcRentalReady() ? ' LEFT JOIN venue_bookings vb ON vb.booking_id = p.venue_booking_id' : '';
}

// ── Money / status ───────────────────────────────────────────────────────────
function jcRentalMoney($n): string { return '₱' . number_format((float)$n, 2); }

/**
 * Where a booking's money stands. $bookingStatus: venue_bookings.status.
 *   Active booking:    none (no fee) · unpaid · partial · paid
 *   Cancelled booking: kept (payments not refunded) · refunded · none
 * Returns fee (float|null), paid, refunded, balance, status, label, variant.
 */
function jcRentalStatus($fee, float $paid, float $refunded, string $bookingStatus): array {
    $fee    = ($fee === null || $fee === '') ? null : round((float)$fee, 2);
    $charge = $fee !== null && $fee > 0;
    $paid   = round($paid, 2); $refunded = round($refunded, 2);
    if ($bookingStatus === 'Cancelled') {
        $s = $paid > 0 ? 'kept' : ($refunded > 0 ? 'refunded' : 'none');
        $balance = 0.0;
    } else {
        $balance = $charge ? max(0.0, round($fee - $paid, 2)) : 0.0;
        if (!$charge)          $s = $paid > 0 ? 'paid' : 'none';
        elseif ($paid <= 0)    $s = 'unpaid';
        elseif ($balance > 0)  $s = 'partial';
        else                   $s = 'paid';
    }
    return ['fee' => $fee, 'paid' => $paid, 'refunded' => $refunded, 'balance' => $balance,
            'status' => $s, 'label' => JC_RENTAL_STATUS[$s][0], 'variant' => JC_RENTAL_STATUS[$s][1]];
}

/** jcRentalStatus() for one booking row (needs booking_id, rental_fee, status). */
function jcRentalSummary($db, array $booking): array {
    $r = $db->query("SELECT COALESCE(SUM(CASE WHEN payment_status = 'Completed' THEN amount END), 0) AS paid,
                            COALESCE(SUM(CASE WHEN payment_status = 'Refunded'  THEN amount END), 0) AS refunded
                     FROM payments WHERE venue_booking_id = :b AND payment_category = 'Rental'")
            ->bind(':b', (int)$booking['booking_id'])->single();
    return jcRentalStatus($booking['rental_fee'] ?? null, (float)$r['paid'], (float)$r['refunded'], (string)$booking['status']);
}

// ── Reads ────────────────────────────────────────────────────────────────────
/** One booking of the branch (FOR UPDATE when $lock — inside a transaction). */
function jcRentalBooking($db, int $bookingId, int $branchId, bool $lock = false): ?array {
    $row = $db->query("SELECT * FROM venue_bookings WHERE booking_id = :id AND branch_id = :b" . ($lock ? ' FOR UPDATE' : ''))
              ->bind(':id', $bookingId)->bind(':b', $branchId)->single();
    return $row ?: null;
}

/** A booking's rental payments, oldest first. */
function jcRentalPayments($db, int $bookingId): array {
    $rows = $db->query("SELECT p.payment_id, p.receipt_number, p.amount, p.payment_date, p.payment_method, p.reference_number,
                               p.payment_status, p.payer_name, p.notes, p.proof_of_payment, p.created_at,
                               CONCAT(u.first_name, ' ', u.last_name) AS recorded_by
                        FROM payments p
                        LEFT JOIN users u ON u.user_id = p.created_by
                        WHERE p.venue_booking_id = :b AND p.payment_category = 'Rental'
                        ORDER BY p.payment_date, p.payment_id")
               ->bind(':b', $bookingId)->resultSet();
    $dec = function ($s) { return html_entity_decode(trim((string)$s), ENT_QUOTES, 'UTF-8'); };
    return array_map(function ($r) use ($dec) {
        return ['id' => (int)$r['payment_id'], 'receipt' => $r['receipt_number'], 'amount' => round((float)$r['amount'], 2),
                'date' => $r['payment_date'], 'method' => $r['payment_method'], 'reference' => $dec($r['reference_number']),
                'status' => $r['payment_status'], 'payer' => $dec($r['payer_name']), 'notes' => $dec($r['notes']),
                'proof' => $r['proof_of_payment'] ? '../' . jcPaymentProofUrl((int)$r['payment_id']) : null,
                'recorded_by' => $dec($r['recorded_by']), 'recorded_at' => $r['created_at']];
    }, $rows);
}

/** Booking + summary + payments, as the BA pages' modals read it. */
function jcRentalJson($db, array $b): array {
    $dec = function ($s) { return html_entity_decode(trim((string)$s), ENT_QUOTES, 'UTF-8'); };
    return [
        'booking_id' => (int)$b['booking_id'], 'title' => $dec($b['title']), 'type' => $dec($b['booking_type']),
        'date' => $b['booking_date'], 'start' => substr((string)$b['start_time'], 0, 5), 'end' => substr((string)$b['end_time'], 0, 5),
        'organizer' => $dec($b['organizer']), 'capacity' => $b['capacity'] !== null ? (int)$b['capacity'] : null,
        'notes' => $dec($b['notes']), 'status' => $b['status'],
        'cancelled_at' => $b['cancelled_at'] ?? null, 'cancel_reason' => $dec($b['cancel_reason'] ?? ''),
        'rebooked_at' => $b['rebooked_at'] ?? null,
        'rental' => jcRentalSummary($db, $b),
        'payments' => jcRentalPayments($db, (int)$b['booking_id']),
    ];
}

/** Active bookings of the branch with a balance due (the Payments page picker), soonest first. */
function jcRentalOpenBookings($db, int $branchId): array {
    $rows = $db->query("SELECT vb.booking_id, vb.title, vb.booking_type, vb.booking_date, vb.start_time, vb.end_time,
                               vb.organizer, vb.rental_fee, vb.status,
                               COALESCE(SUM(CASE WHEN p.payment_status = 'Completed' THEN p.amount END), 0) AS paid
                        FROM venue_bookings vb
                        LEFT JOIN payments p ON p.venue_booking_id = vb.booking_id AND p.payment_category = 'Rental'
                        WHERE vb.branch_id = :b AND vb.status <> 'Cancelled' AND vb.rental_fee > 0
                        GROUP BY vb.booking_id
                        HAVING paid < vb.rental_fee
                        ORDER BY vb.booking_date, vb.start_time")
               ->bind(':b', $branchId)->resultSet();
    $dec = function ($s) { return html_entity_decode(trim((string)$s), ENT_QUOTES, 'UTF-8'); };
    return array_map(function ($r) use ($dec) {
        $fee = round((float)$r['rental_fee'], 2); $paid = round((float)$r['paid'], 2);
        return ['booking_id' => (int)$r['booking_id'], 'title' => $dec($r['title']), 'type' => $dec($r['booking_type']),
                'date' => $r['booking_date'], 'start' => substr($r['start_time'], 0, 5), 'end' => substr($r['end_time'], 0, 5),
                'organizer' => $dec($r['organizer']), 'fee' => $fee, 'paid' => $paid, 'balance' => round($fee - $paid, 2)];
    }, $rows);
}

// ── Rules ────────────────────────────────────────────────────────────────────
/** A posted fee → [float|null, error|null]. '' = no charge. */
function jcRentalParseFee($raw): array {
    $raw = trim((string)$raw);
    if ($raw === '') return [null, null];
    if (!is_numeric($raw)) return [null, 'Enter the rental fee as an amount, e.g. 2500.'];
    $fee = round((float)$raw, 2);
    if ($fee < 0) return [null, 'The rental fee can\'t be negative.'];
    if ($fee > JC_RENTAL_FEE_MAX) return [null, 'The rental fee looks too high. Check the amount.'];
    return [$fee > 0 ? $fee : null, null];
}

/**
 * null when this payment may be recorded against the booking, else the reason.
 * $summary: jcRentalSummary() of the (locked) booking. $date: Y-m-d, today or earlier.
 */
function jcRentalPaymentError(array $booking, array $summary, string $method, string $reference, ?string $proofPath, $amount, string $date): ?string {
    if ($booking['status'] === 'Cancelled')            return 'This booking is cancelled. Rebook it before recording a payment.';
    if ($summary['fee'] === null)                      return 'Set the rental fee for this booking first.';
    if ($summary['balance'] <= 0)                      return 'This booking is already fully paid.';
    if (!is_numeric($amount) || round((float)$amount, 2) <= 0) return 'Enter the amount received.';
    $amt = round((float)$amount, 2);
    if ($amt > $summary['balance'])                    return 'The amount is more than the balance due (' . jcRentalMoney($summary['balance']) . ').';
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date)          return 'Choose the payment date.';
    if ($date > date('Y-m-d'))                         return 'The payment date can\'t be in the future.';
    if ($date < date('Y-m-d', strtotime('-1 year')))   return 'The payment date is more than a year ago. Check the date.';
    if (!in_array($method, JC_RENTAL_METHODS, true))   return 'Payment method must be GCash, Bank Transfer, Credit Card or Debit Card.';
    $isCard = in_array($method, JC_CARD_PAYMENT_METHODS, true);
    if (trim($reference) === '')                       return $isCard ? 'Enter the card terminal approval code.' : 'Enter the payment reference number.';
    if (!$isCard && !jcPaymentProofFile($proofPath))   return "Attach the proof of payment for {$method}.";
    if (jcReferenceTaken($method, $reference))         return 'This reference number is already used on another ' . $method . ' payment.';
    return null;
}

/** Unique receipt number for a rental payment: RNT-2026-1A2B3C4D */
function jcRentalReceiptNumber($db): string {
    do {
        $r = 'RNT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
    } while ($db->query("SELECT 1 FROM payments WHERE receipt_number = :r")->bind(':r', $r)->single());
    return $r;
}

// ── Writes (inside the caller's transaction; the caller checked branch + rules) ──
/** Inserts a Completed rental payment. Returns [payment_id, receipt]. */
function jcRentalInsertPayment($db, array $booking, float $amount, string $method, string $reference, ?string $proofPath,
                               string $date, string $payer, string $notes, int $actorId): array {
    $receipt = jcRentalReceiptNumber($db);
    $db->query("INSERT INTO payments
                    (member_id, payment_category, venue_booking_id, branch_id, payer_name, receipt_number, amount, payment_date,
                     payment_method, payment_status, proof_of_payment, plan_id, reference_number, notes,
                     processed_by, created_by, verified_by, verified_at, created_at)
                VALUES (NULL, 'Rental', :b, :br, :payer, :r, :amt, :d, :m, 'Completed', :proof, NULL, :ref, :notes,
                        :u1, :u2, :u3, NOW(), NOW())")
       ->bind(':b', (int)$booking['booking_id'])->bind(':br', (int)$booking['branch_id'])
       ->bind(':payer', $payer !== '' ? mb_substr($payer, 0, 150) : null)->bind(':r', $receipt)
       ->bind(':amt', round($amount, 2))->bind(':d', $date)->bind(':m', $method)->bind(':proof', $proofPath)
       ->bind(':ref', trim($reference))->bind(':notes', $notes !== '' ? $notes : null)
       ->bind(':u1', $actorId)->bind(':u2', $actorId)->bind(':u3', $actorId)->execute();
    $id = (int)$db->lastInsertId();
    logActivity('RECORD_RENTAL_PAYMENT', 'payments', $id, null,
                ['venue_booking_id' => (int)$booking['booking_id'], 'amount' => round($amount, 2), 'method' => $method,
                 'reference' => trim($reference), 'payment_date' => $date, 'receipt' => $receipt]);
    return [$id, $receipt];
}

/**
 * Marks one Completed rental payment of the branch Refunded. Returns null on
 * success, else the reason. $who: the staff name for the notes line.
 */
function jcRentalRefundPayment($db, int $paymentId, int $branchId, string $reason, string $who): ?string {
    $p = $db->query("SELECT payment_id, payment_status, amount, notes FROM payments
                     WHERE payment_id = :id AND payment_category = 'Rental' AND branch_id = :b FOR UPDATE")
            ->bind(':id', $paymentId)->bind(':b', $branchId)->single();
    if (!$p) return 'Payment not found in your branch.';
    if ($p['payment_status'] !== 'Completed') return 'Only a completed payment can be refunded (this one is ' . $p['payment_status'] . ').';
    $line = 'Refunded ' . date('M j, Y') . ($who !== '' ? ' by ' . $who : '') . ($reason !== '' ? ': ' . $reason : '') . '.';
    $db->query("UPDATE payments SET payment_status = 'Refunded', notes = CONCAT_WS('\n', NULLIF(notes, ''), :line) WHERE payment_id = :id")
       ->bind(':line', $line)->bind(':id', $paymentId)->execute();
    logActivity('REFUND_RENTAL_PAYMENT', 'payments', $paymentId, ['payment_status' => 'Completed'],
                ['payment_status' => 'Refunded', 'amount' => round((float)$p['amount'], 2), 'reason' => $reason]);
    return null;
}

/** Refunds every Completed payment of a booking (cancel → "refund what was paid"). Returns [count, amount]. */
function jcRentalRefundAll($db, array $booking, string $reason, string $who): array {
    $ids = $db->query("SELECT payment_id, amount FROM payments
                       WHERE venue_booking_id = :b AND payment_category = 'Rental' AND payment_status = 'Completed' FOR UPDATE")
              ->bind(':b', (int)$booking['booking_id'])->resultSet();
    $n = 0; $sum = 0.0;
    foreach ($ids as $r) {
        if (jcRentalRefundPayment($db, (int)$r['payment_id'], (int)$booking['branch_id'], $reason, $who) === null) { $n++; $sum += (float)$r['amount']; }
    }
    return [$n, round($sum, 2)];
}

/** Sets (or clears, null) the booking's fee. Returns null on success, else the reason. $summary of the locked booking. */
function jcRentalSetFee($db, array $booking, array $summary, ?float $fee): ?string {
    if ($booking['status'] === 'Cancelled') return 'This booking is cancelled. Rebook it before changing the fee.';
    if ($summary['paid'] > 0 && ($fee === null || $fee < $summary['paid'])) {
        return 'The fee can\'t be lower than what was already paid (' . jcRentalMoney($summary['paid']) . '). Refund a payment first.';
    }
    $old = $booking['rental_fee'] !== null ? round((float)$booking['rental_fee'], 2) : null;
    if ($old === $fee) return null;
    $db->query("UPDATE venue_bookings SET rental_fee = :f WHERE booking_id = :id")
       ->bind(':f', $fee)->bind(':id', (int)$booking['booking_id'])->execute();
    logActivity('SET_RENTAL_FEE', 'venue_bookings', (int)$booking['booking_id'], ['rental_fee' => $old], ['rental_fee' => $fee]);
    return null;
}
