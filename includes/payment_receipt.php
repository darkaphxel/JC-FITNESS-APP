<?php
// ============================================================
// Member payment receipts. Shared by member/payments.php (the receipt drawer
// in Payment history) and member/receipt.php (the downloadable PDF).
//
//   jcReceiptIssuer($userId)  who issues it: the member's branch, with the
//                             settings (company_*) as fallback
//   jcReceiptLines($payment)  line items: the plan, plus one-time sign-up fees
//                             and a staff discount / extra charge, which add up to
//                             payments.amount (= price + fee_amount + adjustment_amount)
//   jcReceiptHasPdf($status)  statuses that get a PDF receipt (paid, or paid then refunded)
//   jcReceiptPdf($rc, $download, $autoprint)  streams the PDF (TCPDF; the logo is an
//                             opaque PNG because the live server has no GD / Imagick)
// ============================================================

const JC_RECEIPT_PDF_STATUSES = ['Completed', 'Refunded', 'Partial'];

/** Text stored HTML-encoded by older forms (sanitize()), decoded for display. */
function jcReceiptText($v): string {
    return trim(html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function jcReceiptHasPdf(?string $status): bool {
    return in_array((string)$status, JC_RECEIPT_PDF_STATUSES, true);
}

/** ['name', 'address', 'phone', 'email']: the member's branch, else the gym's settings. */
function jcReceiptIssuer(int $userId): array {
    $db = Database::getInstance();
    $set = [];
    try {
        foreach ($db->query("SELECT setting_key, setting_value FROM settings
                             WHERE setting_key IN ('company_name', 'company_phone', 'company_address', 'company_email')")->resultSet() as $s) {
            $set[$s['setting_key']] = jcReceiptText($s['setting_value']);
        }
    } catch (Exception $e) { /* defaults below */ }

    $b = null;
    try {
        $b = $db->query("SELECT b.branch_name, b.address, b.city, b.contact_number, b.email
                         FROM users u JOIN branches b ON b.branch_id = u.branch_id
                         WHERE u.user_id = :u")->bind(':u', $userId)->single() ?: null;
    } catch (Exception $e) { /* no branch: the gym's details */ }

    $addr = $b ? implode(', ', array_filter([jcReceiptText($b['address']), jcReceiptText($b['city'])], 'strlen')) : '';
    return [
        'name'    => ($b ? jcReceiptText($b['branch_name']) : '') ?: (($set['company_name'] ?? '') ?: 'JC Fitness'),
        'company' => ($set['company_name'] ?? '') ?: 'JC Fitness',
        'address' => $addr ?: ($set['company_address'] ?? ''),
        'phone'   => ($b ? jcReceiptText($b['contact_number']) : '') ?: ($set['company_phone'] ?? ''),
        'email'   => ($b ? jcReceiptText($b['email']) : '') ?: ($set['company_email'] ?? ''),
    ];
}

/**
 * [label, sub] of the plan line, worded like Payment history: "Premium · 5 months" (an older
 * member-chosen length; needs plan_pricing.php) or the plan's name, e.g. "Paid in full · 3 months"
 * + "Gym membership · 3 months" ("Membership with a personal trainer" on an old Premium plan).
 * No plan (old / imported rows): "Membership payment". PT packages: jcReceiptPtLine().
 */
function jcReceiptPlanLine(?string $planName, $termMonths, bool $premium, int $months): array {
    $name = jcReceiptText($planName ?? '');
    if ($name === '' || $name === '—') return ['Membership payment', ''];
    if ((int)$termMonths > 0) return [jcPaymentPlanLabel($name, $termMonths, $premium), 'Gym membership'];
    return [$name, ($premium ? 'Membership with a personal trainer' : 'Gym membership') . ' · ' . $months . ' month' . ($months > 1 ? 's' : '')];
}

/**
 * [label, sub] of a PT package payment (payments.payment_category = 'PT Package'): "PT package ·
 * 12 sessions" + "Personal training with Ana Reyes". Reads pt_sessions / pt_package_name /
 * pt_trainer_name (includes/pt_packages.php jcPtPayCols()) when the row has them.
 */
function jcReceiptPtLine(array $p): array {
    $n    = (int)($p['pt_sessions'] ?? 0);
    $name = jcReceiptText($p['pt_package_name'] ?? '');
    $t    = jcReceiptText($p['pt_trainer_name'] ?? '');
    return ['PT package' . ($n > 0 ? ' · ' . $n . ' session' . ($n === 1 ? '' : 's') : ($name !== '' ? ' · ' . $name : '')),
            'Personal training' . ($t !== '' ? ' with ' . $t : '')];
}

/**
 * [label, sub] for any payments row: a PT package (jcReceiptPtLine), an other sale — brought in by
 * the Sales records import, payment_category 'Other', its item_label ("Walk-in") — or the plan.
 */
function jcReceiptLineFor(array $p, bool $premium, int $months): array {
    $cat = $p['payment_category'] ?? 'Membership';
    if ($cat === 'PT Package') return jcReceiptPtLine($p);
    if ($cat === 'Other') {
        $label = jcReceiptText($p['item_label'] ?? '');
        return [$label !== '' && $label !== '—' ? $label : 'Other sale', 'From the gym\'s sales records'];
    }
    return jcReceiptPlanLine($p['plan_name'] ?? null, $p['term_months'] ?? null, $premium, $months);
}

/**
 * Line items for a payments row (needs amount; fee_amount / adjustment_amount /
 * adjustment_reason when those columns exist). $planLabel = what the history shows
 * ("Premium · 5 months" or the plan's name), $sub = the line under it.
 * Returns ['lines' => [['label', 'sub', 'amount'], …], 'total' => float].
 */
function jcReceiptLines(array $p, string $planLabel, string $sub = ''): array {
    $total = round((float)($p['amount'] ?? 0), 2);
    $fee   = round((float)($p['fee_amount'] ?? 0), 2);
    $adj   = round((float)($p['adjustment_amount'] ?? 0), 2);
    $base  = round($total - $fee - $adj, 2);
    if ($base <= 0) {   // data that doesn't add up: one line for the whole amount
        return ['lines' => [['label' => $planLabel, 'sub' => $sub, 'amount' => $total]], 'total' => $total];
    }
    $lines = [['label' => $planLabel, 'sub' => $sub, 'amount' => $base]];
    if ($fee > 0) $lines[] = ['label' => 'One-time sign-up fees', 'sub' => '', 'amount' => $fee];
    if ($adj != 0) {
        $lines[] = ['label' => $adj < 0 ? 'Discount' : 'Extra charge',
                    'sub' => jcReceiptText($p['adjustment_reason'] ?? ''), 'amount' => $adj];
    }
    return ['lines' => $lines, 'total' => $total];
}

function jcReceiptPeso(float $n): string {
    return ($n < 0 ? '−' : '') . '₱' . number_format(abs($n), 2);
}

/**
 * Streams the receipt PDF and exits. $rc keys: receipt, status, date, method, ref, verified,
 * verifier, recorder, created, member [name, code, email], issuer (jcReceiptIssuer()),
 * lines + total (jcReceiptLines()), plan.
 */
function jcReceiptPdf(array $rc, bool $download = false, bool $autoprint = false): void {
    require_once __DIR__ . '/registration_pdf_document.php';   // TCPDF + FPDI, without the hidden TCPDF link

    $st = [
        'Completed' => ['PAID',     [47, 158, 68]],
        'Refunded'  => ['REFUNDED', [28, 126, 214]],
        'Partial'   => ['PARTIAL',  [103, 65, 217]],
    ][$rc['status']] ?? ['PAID', [47, 158, 68]];
    $iss = $rc['issuer'];
    $F   = 'dejavusans';
    $ink = [17, 19, 22]; $muted = [107, 114, 128]; $line = [229, 231, 235]; $red = [220, 53, 69];
    $L = 12; $R = 136; $W = $R - $L;   // A5: 148 × 210 mm

    $pdf = new JcMemberPdfDocument('P', 'mm', 'A5', true, 'UTF-8', false);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins($L, 12, 148 - $R);
    $pdf->SetAutoPageBreak(true, 14);
    $pdf->SetTitle('Receipt ' . $rc['receipt']);
    $pdf->SetSubject('Payment receipt');
    $pdf->SetAuthor($iss['company']);
    $pdf->SetCreator($iss['company']);
    $pdf->setCellPaddings(0, 0, 0, 0);
    $pdf->AddPage();

    // ── Letterhead: logo left, branch details right, brand-red rule ──
    $logo = __DIR__ . '/../assets/images/receipt_logo.png';
    if (is_file($logo)) $pdf->Image($logo, $L - 1.5, 9, 31, 0, 'PNG');
    $pdf->SetTextColor(...$ink);
    $pdf->SetFont($F, 'B', 9.5);
    $pdf->SetXY(52, 11.5);
    $pdf->Cell($R - 52, 5, $iss['name'], 0, 1, 'R');
    $pdf->SetFont($F, '', 7.2);
    $pdf->SetTextColor(...$muted);
    $contact = implode('  ·  ', array_filter([$iss['phone'], $iss['email']], 'strlen'));
    foreach (array_filter([$iss['address'], $contact], 'strlen') as $t) {
        $pdf->SetX(52);
        $pdf->MultiCell($R - 52, 3.6, $t, 0, 'R', false, 1);
    }
    $y = max(28.5, $pdf->GetY() + 3);
    $pdf->SetDrawColor(...$red);
    $pdf->SetLineWidth(0.7);
    $pdf->Line($L, $y, $R, $y);

    // ── Title + stamp ──
    $y += 6;
    $pdf->SetXY($L, $y);
    $pdf->SetFont($F, 'B', 7.5);
    $pdf->SetTextColor(...$muted);
    $pdf->setFontSpacing(0.5);
    $pdf->Cell(70, 4, 'PAYMENT RECEIPT', 0, 1);
    $pdf->setFontSpacing(0);
    $pdf->SetFont($F, 'B', 14);
    $pdf->SetTextColor(...$ink);
    $pdf->Cell(80, 7, $rc['receipt'], 0, 1);

    // stamp: a rotated, rounded box in the status colour
    $sw = 34; $sh = 13; $sx = $R - $sw - 2; $sy = $y - 1;
    $pdf->StartTransform();
    $pdf->Rotate(8, $sx + $sw / 2, $sy + $sh / 2);
    $pdf->SetDrawColor(...$st[1]);
    $pdf->SetLineWidth(0.6);
    $pdf->RoundedRect($sx, $sy, $sw, $sh, 2, '1111', 'D');
    $pdf->SetLineWidth(0.25);
    $pdf->RoundedRect($sx + 1, $sy + 1, $sw - 2, $sh - 2, 1.4, '1111', 'D');
    $pdf->SetTextColor(...$st[1]);
    $pdf->SetFont($F, 'B', strlen($st[0]) > 5 ? 10.5 : 13);
    $pdf->SetXY($sx, $sy + 1.6);
    $pdf->Cell($sw, 6, $st[0], 0, 1, 'C');
    $pdf->SetFont($F, '', 6.3);
    $pdf->SetX($sx);
    $pdf->Cell($sw, 3.4, $rc['date'], 0, 1, 'C');
    $pdf->StopTransform();

    // ── Amount ──
    $y += 16;
    $pdf->SetXY($L, $y);
    $pdf->SetFont($F, '', 7.5);
    $pdf->SetTextColor(...$muted);
    $pdf->Cell($W, 4, $rc['status'] === 'Refunded' ? 'Amount paid (refunded)' : 'Amount paid', 0, 1);
    $pdf->SetFont($F, 'B', 22);
    $pdf->SetTextColor(...$ink);
    $pdf->Cell($W, 10, jcReceiptPeso((float)$rc['total']), 0, 1);

    // ── Billed to | Payment ──
    $y = $pdf->GetY() + 5;
    $colW = ($W - 8) / 2; $c2 = $L + $colW + 8;
    $label = function ($x, $yy, $t) use ($pdf, $F, $muted, $colW) {
        $pdf->SetXY($x, $yy);
        $pdf->SetFont($F, 'B', 6.8);
        $pdf->SetTextColor(...$muted);
        $pdf->setFontSpacing(0.35);
        $pdf->Cell($colW, 4, mb_strtoupper($t), 0, 1);
        $pdf->setFontSpacing(0);
    };
    $label($L, $y, 'Billed to');
    $pdf->SetFont($F, 'B', 9.5);
    $pdf->SetTextColor(...$ink);
    $pdf->SetX($L);
    $pdf->MultiCell($colW, 4.6, $rc['member']['name'], 0, 'L', false, 1);
    $pdf->SetFont($F, '', 8);
    $pdf->SetTextColor(...$muted);
    foreach (array_filter([$rc['member']['code'] ? 'Member code ' . $rc['member']['code'] : '', $rc['member']['email']], 'strlen') as $t) {
        $pdf->SetX($L);
        $pdf->MultiCell($colW, 4, $t, 0, 'L', false, 1);
    }
    $yLeft = $pdf->GetY();

    $label($c2, $y, 'Payment');
    $rows = array_filter([
        ['Date', $rc['date']],
        ['Method', $rc['method']],
        $rc['ref'] !== '' ? ['Reference no.', $rc['ref']] : null,
    ]);
    $pdf->SetY($y + 4.4);
    foreach ($rows as [$k, $v]) {
        $yy = $pdf->GetY();
        $pdf->SetFont($F, '', 8);
        $pdf->SetTextColor(...$muted);
        $pdf->SetXY($c2, $yy);
        $pdf->Cell(22, 4.6, $k, 0, 0);
        $pdf->SetFont($F, 'B', 8);
        $pdf->SetTextColor(...$ink);
        $pdf->MultiCell($colW - 22, 4.6, $v, 0, 'R', false, 1, $c2 + 22, $yy);
    }
    $y = max($yLeft, $pdf->GetY()) + 6;

    // ── Line items ──
    $amtW = 32; $descW = $W - $amtW;
    $pdf->SetFillColor(243, 244, 246);
    $pdf->SetXY($L, $y);
    $pdf->SetFont($F, 'B', 6.8);
    $pdf->SetTextColor(...$muted);
    $pdf->setCellPaddings(3, 0, 3, 0);
    $pdf->Cell($descW, 7, 'DESCRIPTION', 0, 0, 'L', true);
    $pdf->Cell($amtW, 7, 'AMOUNT', 0, 1, 'R', true);
    $pdf->SetDrawColor(...$line);
    $pdf->SetLineWidth(0.2);
    foreach ($rc['lines'] as $ln) {
        $yy = $pdf->GetY() + 2.4;
        $pdf->SetFont($F, 'B', 8.8);
        $pdf->SetTextColor(...$ink);
        $pdf->MultiCell($descW, 4.6, $ln['label'], 0, 'L', false, 1, $L, $yy);
        if ($ln['sub'] !== '') {
            $pdf->SetFont($F, '', 7.4);
            $pdf->SetTextColor(...$muted);
            $pdf->MultiCell($descW, 3.8, $ln['sub'], 0, 'L', false, 1, $L);
        }
        $yEnd = $pdf->GetY();
        $pdf->SetFont($F, $ln['amount'] < 0 ? '' : 'B', 8.8);
        $pdf->SetTextColor(...($ln['amount'] < 0 ? [47, 158, 68] : $ink));
        $pdf->SetXY($L + $descW, $yy);
        $pdf->Cell($amtW, 4.6, jcReceiptPeso((float)$ln['amount']), 0, 1, 'R');
        $yEnd = max($yEnd, $pdf->GetY()) + 2.4;
        $pdf->Line($L, $yEnd, $R, $yEnd);
        $pdf->SetY($yEnd);
    }
    // total
    $yy = $pdf->GetY() + 1.5;
    $pdf->SetFillColor(253, 236, 238);
    $pdf->SetXY($L, $yy);
    $pdf->SetFont($F, 'B', 8.5);
    $pdf->SetTextColor(...$ink);
    $pdf->Cell($descW, 10, $rc['status'] === 'Refunded' ? 'Total paid (refunded)' : 'Total paid', 0, 0, 'L', true);
    $pdf->SetFont($F, 'B', 11.5);
    $pdf->SetTextColor(...$red);
    $pdf->Cell($amtW, 10, jcReceiptPeso((float)$rc['total']), 0, 1, 'R', true);
    $pdf->setCellPaddings(0, 0, 0, 0);

    // ── Verification + notes ──
    $y = $pdf->GetY() + 6;
    $pdf->SetXY($L, $y);
    $pdf->SetFont($F, '', 7.8);
    $pdf->SetTextColor(...$muted);
    if ($rc['verified'] !== '') {
        $who = 'Verified ' . $rc['verified'] . ($rc['verifier'] !== '' ? ' by ' . $rc['verifier'] : '');
    } elseif ($rc['recorder'] !== '') {
        $who = 'Recorded at the front desk by ' . $rc['recorder'] . ($rc['created'] !== '' ? ' · ' . $rc['created'] : '');
    } else {
        $who = 'Payment confirmed by ' . $iss['company'];
    }
    $pdf->MultiCell($W, 4, $who, 0, 'L', false, 1);
    if ($rc['status'] === 'Refunded') {
        $pdf->SetTextColor(...$st[1]);
        $pdf->MultiCell($W, 4, 'This payment has been refunded.', 0, 'L', false, 1, $L);
    } elseif ($rc['status'] === 'Partial') {
        $pdf->SetTextColor(...$st[1]);
        $pdf->MultiCell($W, 4, 'Partial payment: the balance is settled at the front desk.', 0, 'L', false, 1, $L);
    }

    // ── Thank-you footer ──
    $y = max($pdf->GetY() + 10, 168);
    $pdf->SetDrawColor(209, 213, 219);
    $pdf->SetLineStyle(['width' => 0.3, 'dash' => '1.2,1.2', 'color' => [209, 213, 219]]);
    $pdf->Line($L, $y, $R, $y);
    $pdf->SetLineStyle(['width' => 0.2, 'dash' => 0]);
    $pdf->SetXY($L, $y + 4);
    $pdf->SetFont($F, 'B', 9.5);
    $pdf->SetTextColor(...$ink);
    $pdf->Cell($W, 5, 'Thank you for training with ' . $iss['company'] . '!', 0, 1, 'C');
    $pdf->SetFont($F, '', 6.8);
    $pdf->SetTextColor(...$muted);
    $pdf->MultiCell($W, 3.5, 'System-generated payment receipt · issued ' . date('M j, Y · g:i A')
        . "\nKeep this receipt for your records. Questions? Contact the front desk"
        . ($iss['phone'] !== '' ? ' at ' . $iss['phone'] : '') . '.', 0, 'C', false, 1, $L);

    if ($autoprint) $pdf->IncludeJS('print(true);');

    if (ob_get_level()) ob_end_clean();
    $name = 'JC-Fitness-Receipt-' . preg_replace('/[^A-Za-z0-9-]/', '', $rc['receipt']) . '.pdf';
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    $pdf->Output($name, $download ? 'D' : 'I');
    exit();
}
