<?php
// ============================================================
// JC Fitness — filled-in membership contract PDF (3 pages)
//
// Overlays the member's data on the contract template: page 1 registration
// form + Risk & Release + Parental Consent, page 2 PARQ, page 3 the 12 Terms
// & Conditions. Imports storage/templates/Jc_fpdi.pdf (the FPDI-readable copy
// of Jc.pdf — see storage/templates/make_fpdi_template.php) with FPDI + TCPDF
// (includes/lib/), then draws text and tick marks on top.
//
//   jcGenerateMemberPdf($memberId, 'registration'|'final', $opts) -> path|null
//     'registration': everything the member entered; access card, coach and
//                     staff show "Pending".
//     'final':        + RFID access card, assigned coach (or "TBA"), staff =
//                     the approving/reactivating staff member.
//     $opts: renewal (bool, ticks RENEWAL instead of NEW; page 1 date/time = the
//            renewal, 'renewed_at' or now), staff_user_id (int),
//            payment_method (string; default = latest payment, else none printed).
//   Saved to storage/member_docs/{member_id}/{mode}.pdf; a renewal ('final' +
//   renewal) goes to renewal_YYYY-MM-DD[_N].pdf so no earlier contract is
//   overwritten (web access denied; staff download through member_document.php).
//
// Wording (PARQ, Risk & Release, consent) is printed on the template itself;
// the terms version the member accepted comes from jcActiveTermsVersion()'s
// table (terms_version_items). Coordinates: points, origin top-left, all in
// JC_MEMBER_PDF_LAYOUT. 'base' = text baseline (measured from the template).
// ============================================================

// TCPDF/FPDI are loaded lazily in jcRenderMemberPdf() (includes/registration_pdf_document.php),
// so pages that only check for a saved document don't parse the PDF libraries.
const JC_MEMBER_PDF_TEMPLATE = __DIR__ . '/../storage/templates/Jc_fpdi.pdf';
const JC_MEMBER_DOCS_DIR     = __DIR__ . '/../storage/member_docs';

// Every coordinate in one place. x = left edge, base = baseline (pt from top).
// box = [x, base] of a template tick box (the tick is drawn inside it).
// w = max text width: from x up to the box border / the end of the fill-in line
// (measured from the template, ~1 pt inside). A longer value shrinks down to
// 'min_size', then is cut with "…" — nothing crosses a border.
// wrap = names/signatures (legal fields): free space in pt above the baseline up
// to the nearest printed template content (measured, minus ~2 pt). These wrap to
// 2 lines (line 2 on the line, line 1 above it) before shrinking; both lines
// shrink together to 'min_size'; only 2 lines at min_size that still don't fit are cut.
const JC_MEMBER_PDF_LAYOUT = [
    'font'      => 'dejavusans',
    'tick'      => ['char' => '✔', 'size' => 9],
    'value'     => ['size' => 9, 'min_size' => 6],
    'p1' => [
        'type_box'        => ['NEW' => [34.8, 34.8], 'RENEWAL' => [34.8, 48.2], 'TRANSFER' => [34.8, 61.7]],
        'signup_datetime' => ['x' => 338.0, 'base' => 45.0, 'size' => 8, 'w' => 98],    // below "Date and Time of Sign Up:" (border 438.3)
        'coach'           => ['x' => 393.5, 'base' => 58.4, 'size' => 8, 'w' => 43],    // right of "Assigned Coach:" (border 438.3)
        'access_card'     => ['x' => 456.1, 'base' => 48.0, 'size' => 10, 'w' => 128],  // below "ACCESS CARD NUMBER" (border 586.3)
        'name'            => ['x' => 55.0,  'base' => 88.8,  'w' => 381],   // right of "Name:" (border 438.4)
        'contact'         => ['x' => 515.5, 'base' => 90.6,  'w' => 69],    // right of "Contact Number:" (border 586.4)
        'address'         => ['x' => 66.5,  'base' => 124.8, 'w' => 518],   // right of "Address:" (border 586.3)
        'birthdate'       => ['x' => 83.0,  'base' => 153.4, 'w' => 62],    // right of "Date of Birth:" (border 147.0)
        'email'           => ['x' => 184.5, 'base' => 155.3, 'w' => 181],   // right of "Email:" (border 367.5)
        'emergency_phone' => ['x' => 383.0, 'base' => 166.0, 'w' => 103],   // below "Emergency Contact Number" (border 488.0)
        'relationship'    => ['x' => 542.0, 'base' => 168.1, 'w' => 42],    // right of "Relationship:" (border 586.4)
        'pif_box'         => [3 => [120.0, 214.6], 6 => [121.1, 241.3], 12 => [121.9, 268.2]],
        'others'          => ['x' => 246.0, 'base' => 266.8, 'w' => 52],    // on the OTHERS line (border 299.8)
        'pay_box'         => ['CARD' => [318.6, 214.2], 'BANK TRANSFER' => [318.6, 239.3], 'GCASH' => [318.6, 264.4]],
        'cash_label'      => ['x' => 333.6, 'base' => 277.5, 'size' => 9.5, 'w' => 103],  // just below GCASH (border 438.3)
        'fee'             => ['x' => 515.0, 'base' => 213.2, 'w' => 54],    // Membership Fee line (ends 570.1)
        'total'           => ['x' => 471.0, 'base' => 274.1, 'w' => 89],    // Total line (ends 561.6)
        'risk_signature'  => ['x' => 99.0,  'base' => 595.5, 'w' => 140, 'size' => 10, 'wrap' => 26],   // line ends 240.9; text above ends 567.3
        'risk_date'       => ['x' => 391.0, 'base' => 595.5, 'w' => 63,  'size' => 9],    // line ends 455.8
        'guardian_name'   => ['x' => 67.0,  'base' => 759.8, 'w' => 96,  'size' => 8, 'wrap' => 16],     // line ends 164.8; text above ends 741.5
        'guardian_sign'   => ['x' => 283.5, 'base' => 759.8, 'w' => 96,  'size' => 8, 'wrap' => 28],     // line ends 381.2; text above ends 729.5
        'guardian_date'   => ['x' => 418.0, 'base' => 759.8, 'w' => 57,  'size' => 8],    // line ends 476.8
        'guardian_phone'  => ['x' => 523.0, 'base' => 759.8, 'w' => 61,  'size' => 8],    // border 586.3
    ],
    'p2' => [
        'full_name' => ['cx' => 199.0, 'base' => 153.3, 'w' => 180, 'size' => 11, 'wrap' => 60],   // centred on the line above "(Full Name)" (108.0–289.9); logo above ends 82
        // [centre x between the "[ ]" of Yes, same for No, baseline] per question
        'answers'   => [[78.3, 153.1, 312.1], [78.3, 150.3, 343.5], [78.3, 150.3, 375.0], [78.3, 150.3, 406.4],
                        [78.3, 150.3, 437.6], [78.3, 150.3, 469.1], [78.3, 150.3, 500.5]],
        'tick_size' => 7,   // fits the ~5 pt gap between the brackets
        'signature' => ['x' => 76.0,  'base' => 671.0, 'w' => 182, 'size' => 11, 'wrap' => 60],   // line ends 259.9; text above ends 597.6
        'date'      => ['x' => 376.0, 'base' => 671.0, 'w' => 118, 'size' => 11],   // line ends 495.0
    ],
    'p3' => [
        // top-left corner of each 12.3 x 11.3 pt tick box, items 1–12
        'tc_boxes'  => [[32.0, 91.9], [31.7, 126.4], [32.0, 196.3], [32.0, 256.8], [31.7, 301.2], [32.0, 358.0],
                        [31.7, 389.9], [32.0, 435.1], [34.4, 497.0], [32.9, 552.2], [31.7, 585.1], [32.5, 624.6]],
        'staff'     => ['x' => 91.0,  'base' => 730.2, 'w' => 87, 'size' => 8.5],   // line ends 179.4
        'member'    => ['x' => 266.0, 'base' => 730.2, 'w' => 87, 'size' => 8.5, 'wrap' => 27],   // line ends 354.2; text above ends 700.5
        'date'      => ['x' => 449.0, 'base' => 730.2, 'w' => 71, 'size' => 8.5],   // line ends 521.0
    ],
];

/** Everything the PDF needs for one member, decoded for print. Null if the member doesn't exist. */
function jcMemberPdfData(int $memberId, array $opts = []): ?array {
    $db = Database::getInstance();
    $m = $db->query("SELECT m.member_id, m.member_code, m.rfid_tag, m.created_at, m.birthdate, m.address,
                            m.emergency_contact_number, m.emergency_contact_relationship,
                            u.first_name, u.last_name, u.email, u.contact_number, u.username,
                            mp.plan_name, mp.price, mp.duration_months,
                            CONCAT(tu.first_name, ' ', tu.last_name) AS coach_name
                     FROM members m
                     JOIN users u ON u.user_id = m.user_id
                     LEFT JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
                     LEFT JOIN trainers t ON t.trainer_id = m.primary_trainer_id
                     LEFT JOIN users tu ON tu.user_id = t.user_id
                     WHERE m.member_id = :m")->bind(':m', $memberId)->single();
    if (!$m) return null;

    // Older columns were HTML-encoded on save (sanitize()); the new contract fields are stored raw.
    $dec = fn($v) => $v === null ? '' : html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    foreach (['member_code', 'first_name', 'last_name', 'email', 'contact_number', 'username', 'emergency_contact_number', 'plan_name', 'coach_name'] as $k) {
        $m[$k] = $dec($m[$k]);
    }

    $m['guardian'] = $db->query("SELECT guardian_name, guardian_phone, signed_name, signed_at FROM member_guardians
                                 WHERE member_id = :m ORDER BY guardian_id DESC LIMIT 1")->bind(':m', $memberId)->single() ?: null;
    $m['parq'] = $db->query("SELECT q1, q2, q3, q4, q5, q6, q7, any_yes, signed_name, signed_at FROM member_health_declarations
                             WHERE member_id = :m ORDER BY declaration_id DESC LIMIT 1")->bind(':m', $memberId)->single() ?: null;
    $m['terms'] = $db->query("SELECT a.terms_version_id, a.signed_name, a.signed_at,
                                     (SELECT COUNT(*) FROM terms_version_items i WHERE i.version_id = a.terms_version_id) AS item_count
                              FROM member_terms_acceptances a WHERE a.member_id = :m
                              ORDER BY a.acceptance_id DESC LIMIT 1")->bind(':m', $memberId)->single() ?: null;

    $pay = $db->query("SELECT payment_method FROM payments WHERE member_id = :m ORDER BY payment_id DESC LIMIT 1")
              ->bind(':m', $memberId)->single();
    // No payment row (older sign-ups): print no payment method. Old Cash payments still print CASH.
    $m['payment_method'] = $opts['payment_method'] ?? ($pay['payment_method'] ?? '');

    $m['staff_name'] = '';
    if (!empty($opts['staff_user_id'])) {
        $s = $db->query("SELECT first_name, last_name FROM users WHERE user_id = :u")->bind(':u', (int)$opts['staff_user_id'])->single();
        if ($s) $m['staff_name'] = $dec($s['first_name']) . ' ' . $dec($s['last_name']);
    }
    $m['renewal'] = !empty($opts['renewal']);
    // Page 1 "Date and Time of Sign Up": the renewal itself on a renewal form, else the
    // original sign-up. Signature dates (Risk & Release, PARQ, T&C, guardian) always stay
    // the ORIGINAL signing dates from the records they come from.
    $m['form_datetime'] = $m['renewal'] ? ($opts['renewed_at'] ?? date('Y-m-d H:i:s')) : $m['created_at'];
    return $m;
}

/** Renders the 3-page PDF for $data ($mode 'registration'|'final') and returns the PDF bytes. */
function jcRenderMemberPdf(array $data, string $mode): string {
    require_once __DIR__ . '/registration_pdf_document.php';
    $L = JC_MEMBER_PDF_LAYOUT;
    $final = $mode === 'final';
    $pending = 'Pending';
    $date = fn($ts) => $ts ? date('M j, Y', strtotime($ts)) : '';
    $peso = fn($v) => '₱' . number_format((float)$v, 2);

    $pdf = new JcMemberPdfDocument('P', 'pt', 'LETTER', true, 'UTF-8', false);
    $pdf->setPrintHeader(false); $pdf->setPrintFooter(false);
    $pdf->SetMargins(0, 0, 0); $pdf->SetAutoPageBreak(false, 0);
    $pdf->setCellPaddings(0, 0, 0, 0); $pdf->setCellHeightRatio(1.0);
    $pdf->SetCreator('JC Fitness'); $pdf->SetTitle('JC Fitness Membership Agreement — ' . $data['member_code']);
    $pdf->setSourceFile(JC_MEMBER_PDF_TEMPLATE);

    // Draw $text with its baseline at $base, never wider than $w. $center: $x is the centre.
    // Plain fields: shrink the font down to min_size, then cut with "…".
    // $wrap (pt free above the baseline — names/signatures): at each size try one
    // line, then two (line 2 on the baseline, line 1 above) before shrinking; both
    // lines shrink together; only two lines at min_size that still don't fit are cut.
    $put = function ($x, $base, $text, $size = null, $w = null, $style = '', $center = false, $wrap = null) use ($pdf, $L) {
        $text = trim(preg_replace('/\s+/u', ' ', (string)$text)); if ($text === '') return;
        $size = $size ?: $L['value']['size'];
        $min  = min($size, $L['value']['min_size']);
        $font = $L['font'];
        $width = function ($s) use ($pdf) { return $pdf->GetStringWidth($s); };
        $lead  = fn($sz) => 1.15 * $sz;
        $cut = function ($s) use ($w, $width) {   // shorten with "…" until it fits $w
            if ($width($s) <= $w) return $s;
            $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
            do { array_pop($chars); $s = rtrim(implode('', $chars), " ,.-") . '…'; } while ($chars && $width($s) > $w);
            return $s;
        };
        // Best 2-line split (after a space or a hyphen) = the one with the narrower wider line.
        $split = function ($s) use ($width) {
            $best = null;
            preg_match_all('/(?<= )|(?<=-)(?=\S)/u', $s, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [, $pos]) {
                $a = rtrim(substr($s, 0, $pos)); $b = ltrim(substr($s, $pos));
                if ($a === '' || $b === '') continue;
                $wid = max($width($a), $width($b));
                if (!$best || $wid < $best[2]) $best = [$a, $b, $wid];
            }
            return $best;
        };
        $twoFit = fn($sz) => $wrap && $lead($sz) + $pdf->getFontAscent($font, $style, $sz) <= $wrap;   // vertical room for line 1

        $lines = null;
        for ($sz = $size; ; $sz = max($min, $sz - 0.25)) {
            $pdf->SetFont($font, $style, $sz);
            if (!$w || $width($text) <= $w) { $lines = [$text]; break; }
            if ($twoFit($sz) && ($sp = $split($text)) && $sp[2] <= $w) { $lines = [$sp[0], $sp[1]]; break; }
            if ($sz <= $min) break;
        }
        if (!$lines) {   // doesn't fit even at min_size: cut (2 lines when there's room for them)
            $sp = $twoFit($sz) ? $split($text) : null;
            $lines = $sp ? [$cut($sp[0]), $cut($sp[1])] : [$cut($text)];
        }
        // TCPDF puts the baseline ~0.075 × size above (top + ascent); correct for it so
        // 'base' in the layout is the real baseline (verified by re-extracting the output).
        $off = $pdf->getFontAscent($font, $style, $sz) - 0.075 * $sz;
        foreach (array_reverse($lines) as $i => $line) {   // last line on the baseline, the first above it
            $lx = $center ? $x - $width($line) / 2 : $x;
            $pdf->Text($lx, $base - $i * $lead($sz) - $off, $line);
        }
    };
    $f = fn(array $c, $text, $style = '') => isset($c['cx'])
        ? $put($c['cx'], $c['base'], $text, $c['size'] ?? null, $c['w'] ?? null, $style, true, $c['wrap'] ?? null)
        : $put($c['x'], $c['base'], $text, $c['size'] ?? null, $c['w'] ?? null, $style, false, $c['wrap'] ?? null);
    $tick = fn($x, $base, $size = null) => $put($x, $base, $L['tick']['char'], $size ?: $L['tick']['size']);
    $sig = 'I';   // typed signatures in italics

    // ── Page 1: registration form, Risk & Release, Parental Consent ──
    $pdf->AddPage(); $pdf->useTemplate($pdf->importPage(1));
    $p = $L['p1'];
    [$bx, $bb] = $p['type_box'][$data['renewal'] ? 'RENEWAL' : 'NEW']; $tick($bx, $bb);
    $formAt = $data['form_datetime'] ?? $data['created_at'];
    $f($p['signup_datetime'], $formAt ? date('M j, Y g:i A', strtotime($formAt)) : '');
    $f($p['coach'], $final ? ($data['coach_name'] !== '' && trim($data['coach_name']) !== '' ? $data['coach_name'] : 'TBA') : $pending);
    $f($p['access_card'], $final ? ($data['rfid_tag'] ?: $pending) : $pending);
    $f($p['name'], trim($data['first_name'] . ' ' . $data['last_name']));
    $f($p['contact'], $data['contact_number']);
    $f($p['address'], (string)$data['address']);
    $f($p['birthdate'], $date($data['birthdate']));
    $f($p['email'], $data['email']);
    $f($p['emergency_phone'], $data['emergency_contact_number']);
    $f($p['relationship'], (string)$data['emergency_contact_relationship']);

    $months = (int)$data['duration_months'];
    if (isset($p['pif_box'][$months])) { [$x, $b] = $p['pif_box'][$months]; $tick($x, $b); }
    elseif ($months > 0)               { $f($p['others'], $months . ' MONTH' . ($months === 1 ? '' : 'S')); }

    $method = strtoupper((string)$data['payment_method']);
    $box = ['CREDIT CARD' => 'CARD', 'DEBIT CARD' => 'CARD', 'CARD' => 'CARD', 'BANK TRANSFER' => 'BANK TRANSFER', 'GCASH' => 'GCASH'][$method] ?? null;
    if ($box) { [$x, $b] = $p['pay_box'][$box]; $tick($x, $b); }
    elseif ($method === 'CASH') { $f($p['cash_label'], 'CASH', 'B'); }

    if ($data['price'] !== null) { $f($p['fee'], $peso($data['price'])); $f($p['total'], $peso($data['price'])); }

    $memberSig = $data['terms']['signed_name'] ?? ($data['parq']['signed_name'] ?? '');
    $signedOn  = $date($data['terms']['signed_at'] ?? ($data['parq']['signed_at'] ?? null));
    $f($p['risk_signature'], $memberSig, $sig);
    $f($p['risk_date'], $signedOn);

    if (!empty($data['guardian'])) {   // 14–17 only
        $g = $data['guardian'];
        $f($p['guardian_name'], $g['guardian_name']);
        $f($p['guardian_sign'], $g['signed_name'], $sig);
        $f($p['guardian_date'], $date($g['signed_at']));
        $f($p['guardian_phone'], $g['guardian_phone']);
    }

    // ── Page 2: PARQ ──
    $pdf->AddPage(); $pdf->useTemplate($pdf->importPage(2));
    $p = $L['p2'];
    $f($p['full_name'], trim($data['first_name'] . ' ' . $data['last_name']));
    if (!empty($data['parq'])) {
        $pdf->SetFont($L['font'], '', $p['tick_size']);
        $tw = $pdf->GetStringWidth($L['tick']['char']);
        foreach ($p['answers'] as $i => [$yesX, $noX, $base]) {
            $cx = (int)$data['parq']['q' . ($i + 1)] === 1 ? $yesX : $noX;
            $tick($cx - $tw / 2, $base, $p['tick_size']);
        }
        $f($p['signature'], $data['parq']['signed_name'], $sig);
        $f($p['date'], $date($data['parq']['signed_at']));
    }

    // ── Page 3: Terms & Conditions ──
    $pdf->AddPage(); $pdf->useTemplate($pdf->importPage(3));
    $p = $L['p3'];
    if (!empty($data['terms'])) {
        // tick every item of the accepted version (all are required at sign-up)
        $pdf->SetFont($L['font'], '', $L['tick']['size']);
        $tw = $pdf->GetStringWidth($L['tick']['char']);
        foreach (array_slice($p['tc_boxes'], 0, (int)$data['terms']['item_count']) as [$x, $top]) {
            $tick($x + (12.3 - $tw) / 2, $top + 9.4);
        }
        $f($p['member'], $data['terms']['signed_name'], $sig);
        $f($p['date'], $date($data['terms']['signed_at']));
    }
    $f($p['staff'], $final ? ($data['staff_name'] ?: $pending) : $pending, $final ? $sig : '');

    return $pdf->Output('', 'S');
}

/**
 * Builds and saves storage/member_docs/{id}/{mode}.pdf. Returns the file path,
 * or null on failure (logged with the member id only — no personal data).
 * Never throws: registration/approval must not fail because of the PDF.
 */
function jcGenerateMemberPdf(int $memberId, string $mode, array $opts = []): ?string {
    try {
        if (!in_array($mode, ['registration', 'final'], true)) throw new InvalidArgumentException("bad mode");
        $data = jcMemberPdfData($memberId, $opts);
        if (!$data) throw new RuntimeException('member not found');
        $bytes = jcRenderMemberPdf($data, $mode);
        $dir = JC_MEMBER_DOCS_DIR . '/' . $memberId;
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('cannot create storage folder');
        if ($mode === 'final' && $data['renewal']) {
            // Renewals never overwrite an earlier contract: renewal_YYYY-MM-DD.pdf,
            // then _2, _3... on the same day ('x' = create only, fails if taken).
            $base = 'renewal_' . date('Y-m-d');
            for ($n = 1, $fh = false; !$fh && $n <= 100; $n++) {
                $path = "$dir/$base" . ($n > 1 ? "_$n" : '') . '.pdf';
                $fh = @fopen($path, 'x');
            }
            if (!$fh) throw new RuntimeException('cannot create renewal file');
            $ok = fwrite($fh, $bytes) === strlen($bytes);
            fclose($fh);
            if (!$ok) { @unlink($path); throw new RuntimeException('cannot write file'); }
            return realpath($path) ?: $path;
        }
        $path = "$dir/$mode.pdf";
        if (file_put_contents($path, $bytes, LOCK_EX) === false) throw new RuntimeException('cannot write file');
        return realpath($path) ?: $path;
    } catch (Throwable $e) {
        error_log("jcGenerateMemberPdf failed: member_id={$memberId} mode={$mode} (" . get_class($e) . ')');
        return null;
    }
}

/** Valid document names: 'registration', 'final', 'renewal_YYYY-MM-DD' or 'renewal_YYYY-MM-DD_N'. */
function jcIsMemberDocName(string $doc): bool {
    return in_array($doc, ['registration', 'final'], true) || preg_match('/^renewal_\d{4}-\d{2}-\d{2}(_[1-9]\d{0,2})?$/', $doc) === 1;
}

/** Path of a member's saved document, or null if it doesn't exist. $doc: see jcIsMemberDocName(). */
function jcMemberDocPath(int $memberId, string $doc): ?string {
    if (!jcIsMemberDocName($doc)) return null;
    $p = JC_MEMBER_DOCS_DIR . '/' . $memberId . '/' . $doc . '.pdf';
    return is_file($p) ? $p : null;
}

/**
 * Original times of documents copied from another server: storage/member_docs/.mtimes.json,
 * {"<member_id>/<doc>.pdf": [unix_time, bytes]}, written when the files were packaged.
 * Uploading/unzipping resets a file's time to "now", and documents are dated by file time.
 */
function jcMemberDocOriginalTimes(): array {
    static $times = null;
    if ($times === null) {
        $raw   = @file_get_contents(JC_MEMBER_DOCS_DIR . '/.mtimes.json');
        $times = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    }
    return $times;
}

/**
 * All of a member's saved documents, newest first:
 * [['doc' => 'renewal_2026-09-29_2', 'label' => 'Renewal agreement', 'date' => 'Y-m-d H:i:s'], ...]
 */
function jcMemberDocList(int $memberId): array {
    $list = [];
    foreach (glob(JC_MEMBER_DOCS_DIR . '/' . $memberId . '/*.pdf') ?: [] as $f) {
        $doc = basename($f, '.pdf');
        if (!jcIsMemberDocName($doc)) continue;
        $label = $doc === 'registration' ? 'Registration form (submitted)'
               : ($doc === 'final' ? 'Membership agreement (approved)' : 'Renewal agreement');
        // Sort key: file time, then contract order (registration < final < renewals by day and _N).
        $order = $doc === 'registration' ? '0' : ($doc === 'final' ? '1' : '2' . preg_replace_callback('/_(\d+)$/', fn($m) => sprintf('_%03d', $m[1]), substr($doc, 8)));
        $mtime = filemtime($f);
        // A copied file gets its original time back, once. Same size only, so a PDF
        // regenerated on this server since (new contents) keeps its own time.
        // > 2s: zip files store times to the even second.
        $orig = jcMemberDocOriginalTimes()[$memberId . '/' . $doc . '.pdf'] ?? null;
        if (is_array($orig) && abs($mtime - (int)$orig[0]) > 2 && filesize($f) === (int)$orig[1] && @touch($f, (int)$orig[0])) {
            $mtime = (int)$orig[0];
        }
        $list[] = ['doc' => $doc, 'label' => $label, 'mtime' => $mtime, 'order' => $order];
    }
    usort($list, fn($a, $b) => [$b['mtime'], $b['order']] <=> [$a['mtime'], $a['order']]);   // newest first
    return array_map(fn($d) => ['doc' => $d['doc'], 'label' => $d['label'], 'date' => date('Y-m-d H:i:s', $d['mtime'])], $list);
}
