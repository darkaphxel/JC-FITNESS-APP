<?php
// ============================================================
// Payment proofs — one place for storing and locating them.
//
// Files live in storage/proofs/ (web access denied by storage/.htaccess);
// payments.proof_of_payment holds 'proofs/<file>' (relative to storage/).
// Viewing goes through payment_proof.php (role + branch / own-member check).
//
// Used by: public sign-up (login.php), BA add member + reactivate
// (brand_ambassador/members.php), member payments (member/payments.php).
// ============================================================

const JC_PROOF_DIR       = __DIR__ . '/../storage/proofs';
const JC_PROOF_MAX_BYTES = 5 * 1024 * 1024;   // 5 MB
// Real file type (finfo) => stored extension
const JC_PROOF_TYPES     = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

/**
 * Validates and stores one uploaded proof ($_FILES entry).
 * Returns ['success' => true, 'path' => 'proofs/<random>.<ext>'] or
 * ['success' => false, 'message' => '…'] — nothing is stored on failure.
 * Allowed: JPG/JPEG, PNG, PDF by extension AND by real content (finfo); max 5 MB.
 */
function jcStorePaymentProof(array $file): array {
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return ['success' => false, 'message' => 'Proof of payment must be 5 MB or smaller.'];
    if ($err !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        return ['success' => false, 'message' => 'The proof of payment could not be uploaded. Please try again.'];
    }
    $size = filesize($file['tmp_name']);
    if ($size === false || $size <= 0 || $size > JC_PROOF_MAX_BYTES) return ['success' => false, 'message' => 'Proof of payment must be 5 MB or smaller.'];

    $extIn = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    $mime  = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext   = JC_PROOF_TYPES[$mime] ?? null;
    $extOk = $ext !== null && ($extIn === $ext || ($ext === 'jpg' && $extIn === 'jpeg'));
    if (!$extOk) return ['success' => false, 'message' => 'Proof of payment must be a JPG, PNG or PDF file.'];

    if (!is_dir(JC_PROOF_DIR) && !mkdir(JC_PROOF_DIR, 0755, true) && !is_dir(JC_PROOF_DIR)) {
        error_log('jcStorePaymentProof: cannot create storage/proofs');
        return ['success' => false, 'message' => 'The proof of payment could not be saved. Please try again.'];
    }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], JC_PROOF_DIR . '/' . $name)) {
        error_log('jcStorePaymentProof: move_uploaded_file failed');
        return ['success' => false, 'message' => 'The proof of payment could not be saved. Please try again.'];
    }
    return ['success' => true, 'path' => 'proofs/' . $name];
}

/** Deletes a stored proof by its DB path (e.g. when the surrounding save failed). */
function jcDeletePaymentProof(?string $dbPath): void {
    $p = jcPaymentProofFile($dbPath);
    if ($p) @unlink($p);
}

/** Absolute file path for a payments.proof_of_payment value, or null if missing/invalid. */
function jcPaymentProofFile(?string $dbPath): ?string {
    if (!$dbPath || !preg_match('#^proofs/([A-Za-z0-9._-]+)$#', $dbPath, $m) || $m[1][0] === '.') return null;
    $p = JC_PROOF_DIR . '/' . $m[1];
    return is_file($p) ? $p : null;
}

// ── Cashless payment rules ───────────────────────────────────────────
// Online (public sign-up, member renewals): GCash / Bank Transfer. Staff flows
// (BA add / reactivate / approval entry, PM process payment) also take cards —
// the reference number is then the terminal approval code and the proof is optional.
const JC_ONLINE_PAYMENT_METHODS = ['GCash', 'Bank Transfer'];
const JC_STAFF_PAYMENT_METHODS  = ['GCash', 'Bank Transfer', 'Credit Card', 'Debit Card'];
const JC_CARD_PAYMENT_METHODS   = ['Credit Card', 'Debit Card'];

/** Reference number as compared for duplicates: lower-case, no whitespace. */
function jcNormalizeReference(?string $ref): string {
    return strtolower(preg_replace('/\s+/u', '', (string)$ref));
}

/** True if another Pending/Completed payment with the same method already uses this reference (case/spaces ignored). */
function jcReferenceTaken(string $method, ?string $ref, int $exceptPaymentId = 0): bool {
    $norm = jcNormalizeReference($ref);
    if ($norm === '') return false;
    return (bool)Database::getInstance()->query("
        SELECT 1 FROM payments
        WHERE payment_method = :m AND payment_status IN ('Pending', 'Completed') AND payment_id <> :x
          AND LOWER(REPLACE(REPLACE(REPLACE(REPLACE(reference_number, ' ', ''), '\t', ''), '\r', ''), '\n', '')) = :r
        LIMIT 1")->bind(':m', $method)->bind(':x', $exceptPaymentId)->bind(':r', $norm)->single();
}

/**
 * The rule a payment must meet before staff may confirm it, one check at a time, in order:
 *   method GCash / Bank Transfer / Credit Card / Debit Card; a reference number
 *   (card: terminal approval code); a proof file (GCash / Bank Transfer; not needed for
 *   cards); amount = plan price; reference not used by another Pending/Completed payment
 *   (same method).
 * Returns [['key', 'label', 'ok' => true|false|null (null = not needed), 'message' => why it
 * fails]] — the approval screen lists them; jcPaymentConfirmError() returns the first failure.
 * $proofRequired = false (member approval): the BA confirms the money in the GCash/bank account
 * itself, so a missing screenshot is noted ('ok' => null) instead of blocking.
 */
function jcPaymentChecks(?string $method, ?string $reference, ?string $proofPath, $amount, $planPrice, int $exceptPaymentId = 0, string $priceOf = 'the plan price', bool $proofRequired = true): array {
    $methodOk = in_array($method, JC_STAFF_PAYMENT_METHODS, true);
    $isCard   = in_array($method, JC_CARD_PAYMENT_METHODS, true);
    $hasRef   = trim((string)$reference) !== '';
    $amountOk = $planPrice !== null && round((float)$amount, 2) === round((float)$planPrice, 2);
    $hasProof = (bool)jcPaymentProofFile($proofPath);
    return [
        ['key' => 'method', 'label' => 'Cashless method (GCash, bank transfer or card)', 'ok' => $methodOk,
         'message' => 'Payment method must be GCash, Bank Transfer, Credit Card or Debit Card.'],
        ['key' => 'reference', 'label' => $isCard ? 'Terminal approval code given' : 'Reference number given', 'ok' => $hasRef,
         'message' => $isCard ? 'Enter the card terminal approval code.' : 'Enter the payment reference number.'],
        ['key' => 'proof',
         'label' => $isCard ? 'Proof of payment (optional for cards)'
                  : (!$proofRequired ? ($hasProof ? 'Proof of payment sent by the member' : 'No proof sent — check the account below')
                                     : 'Proof of payment attached'),
         'ok' => $isCard ? null : ($proofRequired ? $hasProof : ($hasProof ? true : null)),
         'message' => 'A proof of payment is required for ' . ($method ?: 'this method') . '.'],
        ['key' => 'amount', 'label' => 'Amount matches ' . $priceOf . ($planPrice !== null ? ' (₱' . number_format((float)$planPrice, 2) . ')' : ''), 'ok' => $amountOk,
         'message' => $planPrice === null
            ? 'This plan is no longer sold, so the amount can\'t be checked. Ask the Project Manager to put the plan back on sale, or reject the payment.'
            : 'The payment amount (₱' . number_format((float)$amount, 2) . ') does not match ' . $priceOf . ' (₱' . number_format((float)$planPrice, 2) . ').'],
        ['key' => 'unique', 'label' => 'Reference not used on another payment',
         'ok' => $methodOk && $hasRef ? !jcReferenceTaken($method, $reference, $exceptPaymentId) : null,
         'message' => 'This reference number is already used on another ' . $method . ' payment.'],
    ];
}

/**
 * The rule a payment must meet before staff may confirm it (approval, or a BA
 * marking a payment Completed directly). Returns null if it passes, else the reason
 * (the first failing check of jcPaymentChecks()).
 */
function jcPaymentConfirmError(?string $method, ?string $reference, ?string $proofPath, $amount, $planPrice, int $exceptPaymentId = 0, string $priceOf = 'the plan price', bool $proofRequired = true): ?string {
    foreach (jcPaymentChecks($method, $reference, $proofPath, $amount, $planPrice, $exceptPaymentId, $priceOf, $proofRequired) as $c) {
        if ($c['ok'] === false) return $c['message'];
    }
    return null;
}

// ── Which queue a pending payment belongs to ─────────────────────────
// The one rule: a member still waiting for approval (membership_status Pending) has their
// payment confirmed BY the approval (brand_ambassador/approve_members.php) — it is part of
// the application, never verified or rejected on its own. Every other pending payment
// (renewals, reactivations) is verified on Payments. Aliases: p = payments, m = members
// (m may be NULL for a venue rental, which is never a sign-up payment).
const JC_SIGNUP_PAYMENT_SQL  = "(p.payment_status = 'Pending' AND m.membership_status = 'Pending')";
const JC_TO_VERIFY_SQL       = "(p.payment_status = 'Pending' AND COALESCE(m.membership_status, '') <> 'Pending')";
const JC_SIGNUP_PAYMENT_MSG  = 'This payment is part of a new member application — it is confirmed when you approve the member on Approve Members (or rejected with the application).';

/**
 * The price a payments row is checked against BEFORE its fees and adjustment:
 *   - payments.list_price — the plan / package price when it was sold (every payment since
 *     the 2026-10-18 price list), so a later price change can't block verifying it;
 *   - older rows: the plan's price, or the member-chosen length's price (term_months).
 * Returns [price|null, 'the plan price' | 'the package price' | 'the price for N months' | 'the contract price'].
 */
function jcPaymentRowPrice(array $pay, $fallbackPlanId = null): array {
    $isPt = ($pay['payment_category'] ?? '') === 'PT Package';
    if (isset($pay['list_price']) && $pay['list_price'] !== null && $pay['list_price'] !== '') {
        return [(float)$pay['list_price'], $isPt ? 'the package price' : 'the plan price'];
    }
    if ($isPt) {   // a PT payment without list_price: the package it bought
        $pk = !empty($pay['payment_id']) ? Database::getInstance()->query("SELECT price FROM member_pt_packages WHERE payment_id = :p")
                                                   ->bind(':p', (int)$pay['payment_id'])->single() : null;
        return [$pk ? (float)$pk['price'] : null, 'the package price'];
    }
    $planId = !empty($pay['plan_id']) ? (int)$pay['plan_id'] : (int)$fallbackPlanId;
    $term   = (int)($pay['term_months'] ?? 0);
    if ($planId && $term > 0) {
        require_once __DIR__ . '/plan_pricing.php';
        $price   = jcTermPriceForPlan($planId, $term);
        $priceOf = 'the price for ' . $term . ' month' . ($term > 1 ? 's' : '');
    } else {
        $price   = $planId ? (Database::getInstance()->query("SELECT price FROM membership_plans WHERE plan_id = :p")->bind(':p', $planId)->single()['price'] ?? null) : null;
        $priceOf = 'the plan price';
    }
    return [$price !== null ? (float)$price : null, $priceOf];
}

/**
 * What a payments row has to add up to, with its parts:
 *   ['expected' => float|null, 'price_of' => label, 'base' => plan/package price|null,
 *    'fee' => one-time fees, 'adj' => discount (< 0) / extra charge (> 0)]
 * expected = base + fee + adj. $guessFees: an older sign-up payment saved before fee_amount
 * existed may include today's one-time fees — accepted when the amount matches exactly.
 */
function jcPaymentExpected(array $pay, $fallbackPlanId = null, bool $guessFees = false): array {
    [$base, $priceOf] = jcPaymentRowPrice($pay, $fallbackPlanId);
    $fee = round((float)($pay['fee_amount'] ?? 0), 2);
    $adj = round((float)($pay['adjustment_amount'] ?? 0), 2);
    if ($guessFees && $base !== null && $fee == 0.0) {
        require_once __DIR__ . '/plan_pricing.php';
        $fees = jcSignupFeesTotal();
        $amt  = round((float)($pay['amount'] ?? 0), 2);
        if ($fees > 0 && abs($amt - round($base + $adj, 2)) > 0.004 && abs($amt - round($base + $fees + $adj, 2)) < 0.005) $fee = $fees;
    }
    return ['expected' => $base !== null ? round($base + $fee + $adj, 2) : null, 'price_of' => jcPriceOfLabel($priceOf, $fee, $adj),
            'base' => $base, 'fee' => $fee, 'adj' => $adj];
}

/**
 * jcPaymentConfirmError() for an existing payments row (verify / approval): the amount must
 * equal jcPaymentExpected() — the price it was sold at (or, for older rows, the plan / term
 * price) + one-time fees + any discount or extra charge. $proofRequired: see jcPaymentChecks().
 */
function jcPaymentRowConfirmError(array $pay, $fallbackPlanId = null, bool $guessFees = false, bool $proofRequired = true): ?string {
    $e = jcPaymentExpected($pay, $fallbackPlanId, $guessFees);
    return jcPaymentConfirmError($pay['payment_method'] ?? null, $pay['reference_number'] ?? null, $pay['proof_of_payment'] ?? null,
                                 $pay['amount'] ?? null, $e['expected'], (int)($pay['payment_id'] ?? 0), $e['price_of'], $proofRequired);
}

// ── Payment adjustments (columns added by includes/pricing_schema.php + discounts.php) ──
// A discount or an extra charge (late renewal) staff add to a payment, with a reason.
// payments.amount = price + fee_amount + adjustment_amount. A discount is one from the PM's list
// (Settings › Payment plans › Discounts — a % that always applies in full) or an "Other
// discount" (a % or ₱ with a typed reason), which a Brand Ambassador can give up to
// max_ba_discount_pct of the plan / package price. A % never comes off the one-time fees.
// Extra charges can't exceed the price itself. The dialogs (includes/ui_adjust.php) post
// discount_id / discount_percent / adjustment_amount (signed: discount < 0) + adjustment_reason;
// every change is written to the Audit trail (jcLogAdjustment()).
const JC_ADJ_REASON_MAX = 255;

/** True once payments.adjustment_amount exists. */
function jcAdjustmentsReady(): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $ready = (bool)Database::getInstance()->query("SHOW COLUMNS FROM payments LIKE 'adjustment_amount'")->single();
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/**
 * The old ₱ limit (max_ba_discount, before the 2026-10-26 discount list). Nothing checks it any
 * more — a Brand Ambassador's own discount is limited by a percentage (jcMaxBaDiscountPct() in
 * includes/discounts.php). Kept so an older page still calling it doesn't break.
 */
function jcMaxBaDiscount(): float {
    $v = function_exists('getSetting') ? getSetting('max_ba_discount', 500) : 500;
    return max(0.0, round((float)$v, 2));
}

/**
 * Why a Brand Ambassador's own discount is refused: over the % limit of $discountBase
 * (the plan / package price), or custom discounts are switched off.
 */
function jcBaDiscountCapMessage(float $discountBase): string {
    require_once __DIR__ . '/discounts.php';
    $pct = jcMaxBaDiscountPct();
    if ($pct <= 0) return 'Club Admins can only give the discounts on the list. Ask the Project Manager for anything else.';
    return 'A Club Admin can give up to ' . jcDiscountPctText($pct) . ($discountBase > 0 ? ' (₱' . number_format(round($discountBase * $pct / 100, 2), 2) . ')' : '')
         . ' off this price without a listed discount. Pick one from the list, or ask the Project Manager.';
}

/**
 * Saves which listed discount (or custom %) a payment got — payments.discount_id / discount_percent,
 * once includes/discounts.php added them. $adj = jcReadAdjustment()'s result. Call it in the same
 * transaction that saved the adjustment.
 */
function jcSaveDiscountCols(int $paymentId, array $adj): void {
    require_once __DIR__ . '/discounts.php';
    if ($paymentId <= 0 || !jcDiscountsReady()) return;
    $isDiscount = round((float)($adj['amount'] ?? 0), 2) < 0;
    Database::getInstance()->query("UPDATE payments SET discount_id = :d, discount_percent = :p WHERE payment_id = :id")
        ->bind(':d', $isDiscount && !empty($adj['discount_id']) ? (int)$adj['discount_id'] : null)
        ->bind(':p', $isDiscount && isset($adj['percent']) && $adj['percent'] !== null ? round((float)$adj['percent'], 2) : null)
        ->bind(':id', $paymentId)->execute();
}

/** "the plan price plus the one-time sign-up fees less a ₱200.00 discount" */
function jcPriceOfLabel(string $priceOf, float $fee, float $adj): string {
    if ($fee > 0)     $priceOf .= ' plus the one-time sign-up fees';
    if ($adj < 0)     $priceOf .= ' less a ₱' . number_format(-$adj, 2) . ' discount';
    elseif ($adj > 0) $priceOf .= ' plus a ₱' . number_format($adj, 2) . ' extra charge';
    return $priceOf;
}

/**
 * Reads and checks the discount / extra charge a staff member chose (includes/ui_adjust.php posts):
 *   discount_id         a listed discount — its % of $discountBase, always allowed in full
 *   discount_percent    "Other discount" as a % of $discountBase
 *   adjustment_amount   signed ₱: a custom ₱ discount (< 0) or an extra charge (> 0); blank/0 = none
 *   adjustment_reason   the words — required for anything that isn't on the list
 * A % is worked out again here, so a listed or % discount ignores the posted ₱.
 * $base = the amount before the adjustment (price + one-time fees); $discountBase = the plan /
 * package price a % comes off (null = $base). $capped: true for a Brand Ambassador — a discount
 * that isn't on the list can be up to max_ba_discount_pct of $discountBase. $for = 'membership' |
 * 'pt': which listed discounts apply.
 * Returns ['ok' => true, 'amount' => signed float, 'reason' => ?string (stored escaped),
 *          'discount_id' => ?int, 'percent' => ?float] or ['ok' => false, 'message' => …].
 */
function jcReadAdjustment(array $src, float $base, bool $capped = true, ?float $discountBase = null, string $for = 'membership'): array {
    require_once __DIR__ . '/discounts.php';
    $none     = ['ok' => true, 'amount' => 0.0, 'reason' => null, 'discount_id' => null, 'percent' => null];
    $fail     = fn(string $m) => ['ok' => false, 'message' => $m];
    $notReady = 'Discounts aren\'t set up on this database yet — reload the page in a minute and try again.';
    $dBase    = round($discountBase !== null ? $discountBase : $base, 2);
    $reason   = trim((string)preg_replace('/\s+/u', ' ', (string)($src['adjustment_reason'] ?? '')));
    $clean    = fn(string $s) => htmlspecialchars(strip_tags($s), ENT_QUOTES, 'UTF-8');   // stored escaped, like payment notes (sanitize())
    $whole    = 'The discount can\'t be the whole price (₱' . number_format($base, 2) . ').';

    // 1. A discount from the list: its own name and % — no limit, no typed reason
    $did = (int)($src['discount_id'] ?? 0);
    if ($did > 0) {
        if (!jcAdjustmentsReady() || !jcDiscountsReady()) return $fail($notReady);
        $d = jcDiscount($did);
        if (!$d) return $fail('That discount is no longer offered. Choose another one from the list.');
        if (!jcDiscountApplies($d, $for)) return $fail($d['name'] . ' doesn\'t apply to ' . ($for === 'pt' ? 'PT packages' : 'memberships') . '. Choose another discount.');
        if ($dBase <= 0) return $fail('There is no price to take the discount off.');
        $amt = -round($dBase * $d['percent'] / 100, 2);
        if ($amt == 0.0) return $none;
        if ($base + $amt < 1) return $fail($whole);
        return ['ok' => true, 'amount' => $amt, 'reason' => $clean(jcDiscountReasonText($d['name'], $d['percent'])), 'discount_id' => $d['id'], 'percent' => $d['percent']];
    }

    // 2. "Other discount" as a percentage
    $rawPct = str_replace(['%', ' ', ','], '', trim((string)($src['discount_percent'] ?? '')));
    if ($rawPct !== '') {
        if (!is_numeric($rawPct)) return $fail('Enter the discount as a percentage, e.g. 15.');
        $pct = round((float)$rawPct, 2);
        if ($pct > 0) {
            if (!jcAdjustmentsReady()) return $fail($notReady);
            if ($pct > 100) return $fail('A discount can\'t be more than 100%.');
            if ($reason === '') return $fail('Enter the reason for the discount (e.g. the voucher code).');
            $r = $clean($reason);
            if (mb_strlen($r) > JC_ADJ_REASON_MAX) return $fail('Discount reason: ' . JC_ADJ_REASON_MAX . ' characters at most.');
            if ($dBase <= 0) return $fail('There is no price to take the discount off.');
            if ($capped && $pct > jcMaxBaDiscountPct() + 0.0001) return $fail(jcBaDiscountCapMessage($dBase));
            $amt = -round($dBase * $pct / 100, 2);
            if ($amt == 0.0) return $none;
            if ($base + $amt < 1) return $fail($whole);
            return ['ok' => true, 'amount' => $amt, 'reason' => $r, 'discount_id' => null, 'percent' => $pct];
        }
    }

    // 3. A peso amount: a custom ₱ discount (< 0) or an extra charge (> 0)
    $raw = str_replace([',', '₱', ' '], '', trim((string)($src['adjustment_amount'] ?? '')));
    if ($raw === '' || (is_numeric($raw) && round((float)$raw, 2) == 0.0)) return $none;
    if (!is_numeric($raw)) return $fail('Enter the discount or extra charge as an amount in pesos, e.g. 200.');
    $amt = round((float)$raw, 2);
    if (!jcAdjustmentsReady()) return $fail($notReady);
    if ($reason === '') return $fail('Enter the reason for the adjustment (e.g. the voucher code, or "late renewal").');
    $r = $clean($reason);
    if (mb_strlen($r) > JC_ADJ_REASON_MAX) return $fail('Adjustment reason: ' . JC_ADJ_REASON_MAX . ' characters at most.');
    if ($amt < 0) {
        if ($capped && ($dBase <= 0 || -$amt > round($dBase * jcMaxBaDiscountPct() / 100, 2) + 0.004)) return $fail(jcBaDiscountCapMessage($dBase));
        if ($base + $amt < 1) return $fail($whole);
        return ['ok' => true, 'amount' => $amt, 'reason' => $r, 'discount_id' => null, 'percent' => $dBase > 0 ? round(-$amt / $dBase * 100, 2) : null];
    }
    if ($amt > $base) return $fail('An extra charge can\'t be more than the price itself (₱' . number_format($base, 2) . ') — check the amount.');
    return ['ok' => true, 'amount' => $amt, 'reason' => $r, 'discount_id' => null, 'percent' => null];
}

/** "−₱200.00 discount" · "+₱150.00 extra charge" · '' (none). */
function jcAdjustmentText($amount): string {
    $a = round((float)$amount, 2);
    if ($a < 0) return '−₱' . number_format(-$a, 2) . ' discount';
    if ($a > 0) return '+₱' . number_format($a, 2) . ' extra charge';
    return '';
}

/**
 * Audit trail entry for a discount / extra charge added, changed or removed on a payment —
 * its own action, so the Audit trail lists every one with who, how much, why and on what:
 *   PAYMENT_DISCOUNT · PAYMENT_EXTRA_CHARGE · PAYMENT_ADJUSTMENT_REMOVED
 * $ctx: receipt, member, for (plan / package), price (before the adjustment), paid, where
 * ('verify' | 'process' | 'pt_sale' | 'add_member' | 'reactivate' | 'approval'), discount_id +
 * percent (jcReadAdjustment()'s — the listed discount or the custom %). Nothing is written when
 * the adjustment didn't change. Never throws.
 */
function jcLogAdjustment(int $paymentId, float $oldAmt, ?string $oldReason, float $newAmt, ?string $newReason, array $ctx = []): void {
    $oldAmt = round($oldAmt, 2); $newAmt = round($newAmt, 2);
    if (abs($oldAmt - $newAmt) < 0.005 && (string)$oldReason === (string)$newReason) return;
    $action = $newAmt < 0 ? 'PAYMENT_DISCOUNT' : ($newAmt > 0 ? 'PAYMENT_EXTRA_CHARGE' : 'PAYMENT_ADJUSTMENT_REMOVED');
    $plain  = fn($s) => $s === null ? null : html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $new = ['adjustment' => $newAmt, 'type' => $newAmt < 0 ? 'Discount' : ($newAmt > 0 ? 'Extra charge' : 'None'),
            'amount' => abs($newAmt), 'reason' => $plain($newReason)]
         + array_filter(['receipt' => $ctx['receipt'] ?? null, 'member' => $plain($ctx['member'] ?? null), 'for' => $plain($ctx['for'] ?? null),
                         'price_before_adjustment' => isset($ctx['price']) ? round((float)$ctx['price'], 2) : null,
                         'amount_paid' => isset($ctx['paid']) ? round((float)$ctx['paid'], 2) : null, 'where' => $ctx['where'] ?? null,
                         'discount_list' => $newAmt < 0 ? (!empty($ctx['discount_id']) ? 'Yes (id ' . (int)$ctx['discount_id'] . ')' : 'No — typed by staff') : null,
                         'discount_percent' => $newAmt < 0 && isset($ctx['percent']) && $ctx['percent'] !== null ? round((float)$ctx['percent'], 2) : null],
                        fn($v) => $v !== null && $v !== '');
    try {
        logActivity($action, 'payments', $paymentId,
                    ['adjustment' => $oldAmt, 'reason' => $plain($oldReason)], $new);
    } catch (Throwable $e) {
        error_log('jcLogAdjustment: ' . $e->getMessage());
    }
}

/** URL (relative to the site root) that serves a payment's proof through the access-checked endpoint. */
function jcPaymentProofUrl(int $paymentId): string {
    return 'payment_proof.php?payment_id=' . $paymentId;
}