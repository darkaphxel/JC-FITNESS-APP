<?php
// ============================================================
// Membership contract PDF — layout debugging (CLI only)
//
//   php tests/registration_pdf_debug.php                 grid + samples from the built-in fixture
//   php tests/registration_pdf_debug.php --member=123    grid + samples from member 123 (read-only)
//
// Writes to storage/debug/ (web access denied):
//   template_grid.pdf        the template with a 20 pt grid (numbers = pt from the
//                            top-left) and a red marker + name at every coordinate
//                            in JC_MEMBER_PDF_LAYOUT — tune the layout against this.
//   sample_registration.pdf  'registration' mode
//   sample_final.pdf         'final' mode
//   sample_renewal.pdf       'final' mode with RENEWAL ticked
// The built-in fixture uses deliberately long values (name, email, 120-character
// address, guardian, coach) to show the fit rule: shrink to 6 pt, then "…".
// ============================================================
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
ob_start();
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/registration_pdf.php';
require_once __DIR__ . '/../includes/registration_pdf_document.php';
ob_end_clean();

$out = __DIR__ . '/../storage/debug';
if (!is_dir($out)) mkdir($out, 0750, true);
$memberId = null;
foreach ($argv as $a) if (preg_match('/^--member=(\d+)$/', $a, $m)) $memberId = (int)$m[1];

// ── 1. Grid ──
$L = JC_MEMBER_PDF_LAYOUT;
$pdf = new JcMemberPdfDocument('P', 'pt', 'LETTER', true, 'UTF-8', false);
$pdf->setPrintHeader(false); $pdf->setPrintFooter(false); $pdf->SetMargins(0, 0, 0); $pdf->SetAutoPageBreak(false, 0);
$pdf->setSourceFile(JC_MEMBER_PDF_TEMPLATE);
$marks = [   // page => [label => [x, base]]
    1 => [], 2 => [], 3 => [],
];
foreach (['p1' => 1, 'p2' => 2, 'p3' => 3] as $key => $pg) {
    foreach ($L[$key] as $name => $c) {
        if (isset($c['x'], $c['base'])) $marks[$pg][$name] = [$c['x'], $c['base']];
        elseif (isset($c['cx'], $c['base'])) $marks[$pg][$name] = [$c['cx'], $c['base']];
        elseif (is_array($c)) foreach ($c as $k2 => $v) if (is_array($v) && count($v) >= 2 && is_numeric($v[0])) {
            if ($name === 'answers') { $marks[$pg]["q" . ($k2 + 1) . " yes"] = [$v[0], $v[2]]; $marks[$pg]["q" . ($k2 + 1) . " no"] = [$v[1], $v[2]]; }
            elseif ($name === 'tc_boxes') $marks[$pg]["tc" . ($k2 + 1)] = [$v[0], $v[1] + 11.3];
            else $marks[$pg]["$name $k2"] = [$v[0], $v[1]];
        }
    }
}
for ($pg = 1; $pg <= 3; $pg++) {
    $pdf->AddPage(); $pdf->useTemplate($pdf->importPage($pg));
    $pdf->SetFont('dejavusans', '', 5);
    for ($v = 0; $v <= 792; $v += 20) {
        $major = $v % 100 === 0;
        $pdf->SetDrawColor($major ? 90 : 170, $major ? 140 : 200, 255); $pdf->SetLineWidth($major ? 0.35 : 0.15);
        if ($v <= 612) { $pdf->Line($v, 0, $v, 792); $pdf->SetTextColor(40, 90, 200); $pdf->Text($v + 0.5, 1, (string)$v); }
        $pdf->Line(0, $v, 612, $v); $pdf->SetTextColor(40, 90, 200); $pdf->Text(0.5, $v + 0.5, (string)$v);
    }
    $pdf->SetDrawColor(220, 30, 45); $pdf->SetTextColor(220, 30, 45); $pdf->SetLineWidth(0.4);
    foreach ($marks[$pg] as $label => [$x, $base]) {
        $pdf->Line($x - 3, $base, $x + 3, $base); $pdf->Line($x, $base - 3, $x, $base + 3);   // + at the value's baseline start
        $pdf->Text($x + 2, $base + 1, $label);
    }
}
$pdf->Output(realpath($out) . '/template_grid.pdf', 'F');
echo "grid:   " . realpath($out . '/template_grid.pdf') . "\n";

// ── 2. Samples ──
if ($memberId) {
    $reg = jcMemberPdfData($memberId, []);
    $fin = jcMemberPdfData($memberId, ['staff_user_id' => 1]);
    if (!$reg) exit("member $memberId not found\n");
} else {
    // Built-in fixture — long values to prove the fit rule (shrink to 6 pt, then "…"):
    // 16, guardian, PARQ q3 = Yes, Cash, Basic Monthly, 120-character address.
    $name    = ['Ma. Concepcion', 'Dela Cruz-Villanueva Jr.'];
    $full    = $name[0] . ' ' . $name[1];
    $address = 'Unit 203, Tower B, The Residences at Greenbelt, 2210 Don Chino Roces Avenue corner Pasay Road, Brgy. San Lorenzo, Makati';
    if (mb_strlen($address) !== 120) exit("fixture address must be 120 characters\n");
    $guardian = 'Ma. Teresita Dela Cruz-Villanueva';
    $signed   = date('Y-m-d H:i:s', strtotime('-30 days'));   // original sign-up; the renewal sample is dated now
    $reg = [
        'member_id' => 0, 'member_code' => 'MEM-2026-SAMPLE', 'rfid_tag' => null, 'created_at' => $signed,
        'birthdate' => date('Y-m-d', strtotime('-16 years -40 days')), 'address' => $address,
        'emergency_contact_number' => '09171234568', 'emergency_contact_relationship' => 'Grandparent',
        'first_name' => $name[0], 'last_name' => $name[1], 'email' => 'maria.clara.delos.santos.fitness@example.invalid',
        'contact_number' => '09171234567', 'username' => 'ma.concepcion',
        'plan_name' => 'Basic Monthly', 'price' => 1200.00, 'duration_months' => 1, 'coach_name' => '',
        'guardian' => ['guardian_name' => $guardian, 'guardian_phone' => '09179876543', 'signed_name' => $guardian, 'signed_at' => $signed],
        'parq' => ['q1' => 0, 'q2' => 0, 'q3' => 1, 'q4' => 0, 'q5' => 0, 'q6' => 0, 'q7' => 0, 'any_yes' => 1, 'signed_name' => $full, 'signed_at' => $signed],
        'terms' => ['terms_version_id' => 0, 'signed_name' => $full, 'signed_at' => $signed, 'item_count' => 12],
        'payment_method' => 'Cash', 'staff_name' => '', 'renewal' => false,
    ];
    $fin = array_merge($reg, ['rfid_tag' => 'RFID1790000000123', 'coach_name' => 'Christopher Alexander Montemayor', 'staff_name' => 'Maria Santos']);
}
file_put_contents($out . '/sample_registration.pdf', jcRenderMemberPdf($reg, 'registration'));
file_put_contents($out . '/sample_final.pdf', jcRenderMemberPdf($fin, 'final'));
file_put_contents($out . '/sample_renewal.pdf', jcRenderMemberPdf(array_merge($fin, ['renewal' => true, 'form_datetime' => date('Y-m-d H:i:s')]), 'final'));
echo "sample: " . realpath($out . '/sample_registration.pdf') . "\n";
echo "sample: " . realpath($out . '/sample_final.pdf') . "\n";
echo "sample: " . realpath($out . '/sample_renewal.pdf') . "\n";
