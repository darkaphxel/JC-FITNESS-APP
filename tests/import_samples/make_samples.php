<?php
// ============================================================
// Builds the data-import test files in this folder (fake people only:
// @example.com addresses, 0917-555/0917-111 numbers). Run from the CLI:
//   php tests/import_samples/make_samples.php
// Dates are fixed around 2026-10-09 (when the feature was built), so which
// members come out Active / Expired depends on the day you import them.
// Branch: JC Fitness - Main Branch. Trainers: the Main branch demo trainers.
// ============================================================
require_once __DIR__ . '/../../includes/jc_xlsx.php';
$dir = __DIR__;

function writeCsv(string $path, array $rows): void {
    $fh = fopen($path, 'w');
    fwrite($fh, "\xEF\xBB\xBF");
    foreach ($rows as $r) fputcsv($fh, $r);
    fclose($fh);
}

// ── 1. Members — clean (12 people, old codes JCX-1001…1012) ──
$mHead = ['Member code', 'First name', 'Last name', 'Email', 'Mobile number', 'Birthdate', 'Gender', 'Address', 'Branch', 'Join date', 'Plan',
          'Emergency contact name', 'Emergency contact number', 'Emergency contact relationship', 'Health conditions',
          'Health Q1', 'Health Q2', 'Health Q3', 'Health Q4', 'Health Q5', 'Health Q6', 'Health Q7', 'How did you find us?', 'Notes'];
$N = array_fill(0, 7, 'No');
$members = [
    ['JCX-1001', 'Andrea', 'Reyes', 'andrea.reyes@example.com', '09171110001', '04/12/1996', 'Female', 'Blk 3 Lot 5, Salitran II, Dasmariñas, Cavite', 'Main', '03/03/2025', 'Basic Monthly', 'Lorna Reyes', '09181110001', 'Parent', '', ...$N, ...['Facebook', '']],
    ['JCX-1002', 'Benjie', 'Santos', 'benjie.santos@example.com', '09171110002', '08/21/1990', 'Male', '12 Aguinaldo Hwy, Dasmariñas, Cavite', 'Main', '11/15/2024', 'Premium Monthly', 'Liza Santos', '09181110002', 'Spouse', 'Old knee injury', 'No', 'No', 'No', 'No', 'Yes', 'No', 'No', 'Friend/Referral', ''],
    ['JCX-1003', 'Carmela', 'Villanueva', 'carmela.villanueva@example.com', '09171110003', '01/30/1999', 'Female', '7 Mabini St, Paliparan, Dasmariñas', 'Main', '06/01/2025', 'Basic Quarterly', 'Rod Villanueva', '09181110003', 'Sibling', '', ...$N, ...['Instagram', '']],
    ['JCX-1004', 'Dennis', 'Ocampo', 'dennis.ocampo@example.com', '09171110004', '12/05/1985', 'Male', '88 Burol Main, Dasmariñas', 'Main', '01/10/2025', 'Premium Quarterly', 'Grace Ocampo', '09181110004', 'Spouse', 'Hypertension, maintained', 'No', 'No', 'No', 'No', 'No', 'Yes', 'No', 'Walk-in', ''],
    ['JCX-1005', 'Erika', 'Mendoza', 'erika.mendoza@example.com', '09171110005', '07/17/2001', 'Female', '21 Zone 4, Sampaloc, Dasmariñas', 'Main', '02/20/2026', 'Basic Monthly', 'Mila Mendoza', '09181110005', 'Parent', '', ...$N, ...['TikTok', '']],
    ['JCX-1006', 'Francis', 'Lim', 'francis.lim@example.com', '09171110006', '03/09/1993', 'Male', '5 Emerald St, Langkaan, Dasmariñas', 'Main', '09/05/2025', 'Premium Monthly', 'Joy Lim', '09181110006', 'Sibling', '', ...$N, ...['Google/Search', '']],
    ['JCX-1007', 'Gina', 'Bautista', 'gina.bautista@example.com', '09171110007', '10/25/1988', 'Female', '40 San Agustin, Dasmariñas', 'Main', '05/18/2024', 'Basic Monthly', 'Ben Bautista', '09181110007', 'Spouse', '', ...$N, ...['Facebook', '']],
    ['JCX-1008', 'Hector', 'Ramos', 'hector.ramos@example.com', '09171110008', '05/02/1997', 'Male', '3 Victoria Reyes, Dasmariñas', 'Main', '01/07/2026', 'Premium Monthly', 'Ana Ramos', '09181110008', 'Parent', '', ...$N, ...['Friend/Referral', '']],
    ['JCX-1009', 'Ivy', 'Castillo', 'ivy.castillo@example.com', '09171110009', '03/15/2010', 'Female', '17 Fatima III, Dasmariñas', 'Main', '06/01/2026', 'Basic Monthly', 'Rhea Castillo', '09181110009', 'Parent', '', ...$N, ...['Instagram', 'Minor — guardian consent on paper form']],
    ['JCX-1010', 'Jerome', 'Navarro', '', '09171110010', '11/11/1992', 'Male', '9 Datu Esmael, Dasmariñas', 'Main', '08/08/2025', 'Basic Quarterly', 'Tess Navarro', '09181110010', 'Parent', '', ...$N, ...['Walk-in', 'No email on file']],
    ['JCX-1011', 'Karla', 'Domingo', 'karla.domingo@example.com', '09171110011', '02/28/1995', 'Female', '61 Salawag, Dasmariñas', 'Main', '04/04/2026', 'Premium Monthly', 'Noel Domingo', '09181110011', 'Spouse', '', ...$N, ...['Facebook', '']],
    ['JCX-1012', 'Leo', 'Fernandez', 'leo.fernandez@example.com', '09171110012', '06/06/1989', 'Male', '2 Sabang, Dasmariñas', 'Main', '12/12/2025', 'Basic Monthly', 'Rina Fernandez', '09181110012', 'Sibling', '', ...$N, ...['Walk-in', 'Never paid online']],
];
writeCsv("$dir/members_clean.csv", array_merge([$mHead], $members));

// Same people as an Excel workbook: real date cells and numeric phone cells (Excel drops the leading 0),
// plus an Instructions sheet the reader must skip. Different codes/emails so both can be imported.
$x = new JcXlsx(['title' => 'Members (Excel)']);
$sh = $x->sheet('Members');
$sh->row(1, 1, $mHead, ['b' => 1]);
$dateCol = array_flip(['Birthdate', 'Join date']);
foreach ($members as $i => $r) {
    $r[0] = str_replace('JCX-', 'XLS-', $r[0]);
    $r[3] = $r[3] !== '' ? str_replace('@example.com', '.xls@example.com', $r[3]) : '';
    foreach ($r as $c => $v) {
        $h = $mHead[$c];
        if (isset($dateCol[$h]) && $v !== '') {
            [$mm, $dd, $yy] = explode('/', $v);
            $sh->set($i + 2, $c + 1, JcXlsx::date(sprintf('%04d-%02d-%02d', $yy, $mm, $dd)), ['fmt' => 'mm/dd/yyyy']);
        } elseif (($h === 'Mobile number' || $h === 'Emergency contact number') && $v !== '') {
            $sh->set($i + 2, $c + 1, (int)$v);   // 9171110001 — the leading zero is gone, as in real Excel sheets
        } else {
            $sh->set($i + 2, $c + 1, $v);
        }
    }
}
$x->sheet('Instructions')->set(1, 1, 'This sheet is ignored by the importer.');
file_put_contents("$dir/members_clean.xlsx", $x->build());

// ── 2. Members — messy (real-world spreadsheet: other headers, mixed formats, typos, gaps, duplicates) ──
writeCsv("$dir/members_messy.csv", [
    ['Full Name', 'Date Joined', 'Contact No.', 'E-mail', 'Birthday', 'Membership Type', 'Status', 'Branch', 'Emergency Contact', 'Emergency No.', 'Relationship', 'Q1', 'Q2', 'Q3', 'Q4', 'Q5', 'Q6', 'Q7', 'Remarks'],
    ['MARCO POLO REYES', 'Jan 5, 2025', '+63 917 555 0101', 'marco.reyes@example.com', '05/14/1994', 'Basic Monthly', 'Active', 'Main', 'Rosa Reyes', '0917 555 0201', 'Mother', 'N', 'N', 'N', 'N', 'N', 'N', 'N', ''],
    ['Dela Cruz, Pedro', '2025-02-14', '0917-555-0102', 'pedro.delacruz@example.com', '1991-09-09', 'basic montly', 'active', '', 'Ana Dela Cruz', '09175550202', 'Wife', 'Yes', 'No', 'No', 'No', 'No', 'No', 'No', 'Plan name typed wrong'],
    ['lourdes santos', '3/7/2025', '9175550103', '', '7/4/1988', 'Premum Monthly', 'Expired', 'JC Fitness - Main Branch', '', '', '', '', '', '', '', '', '', '', 'No email'],
    ['Ramon Garcia', '13/04/2025', '09175550104', 'ramon.garcia@example.com', '', 'Basic Quarterly', '', '', 'Celia Garcia', '09175550204', 'Tita', '', '', '', '', '', '', '', 'Day-first date'],
    ['Teresa Lim', '', '09175550105', 'teresa.lim@example.com', '1990-01-01', 'Basic Monthly', 'Active', '', '', '', '', '', '', '', '', '', '', '', 'No join date'],
    ['Victor Cruz', '02/30/2025', '09175550106', 'victor.cruz@example.com', '1987-03-03', 'Basic Monthly', 'Active', '', '', '', '', '', '', '', '', '', '', '', 'Impossible date'],
    ['Carlo Mendoza', '2025-05-01', '', 'carlo@@example', '1992-02-02', 'Basic Monthly', '', '', '', '', '', '', '', '', '', '', '', '', 'Bad email'],
    ['Marco Polo Reyes', 'Jan 5 2025', '+639175550101', 'MARCO.REYES@EXAMPLE.COM', '05/14/1994', 'Basic Monthly', 'Active', 'Main', '', '', '', '', '', '', '', '', '', '', 'Typed twice'],
    ['Madonna', '2025-06-01', '09175550109', 'madonna@example.com', '1990-08-16', 'Basic Monthly', '', '', '', '', '', '', '', '', '', '', '', '', 'One name only'],
    ['Grace Tan', '2025-07-15', '09175550110', 'grace.tan@example.com', '1994-04-04', 'Gold Plan', '', '', '', '', '', '', '', '', '', '', '', '', 'Plan we never had'],
    ['Paolo Rivera', '2025-08-01', '09175550111', 'paolo.rivera@example.com', '1993-05-05', 'Basic Monthly', '', 'Annex', '', '', '', '', '', '', '', '', '', '', 'Other branch'],
    ['Bea Junior', '2025-09-01', '09175550112', 'bea.junior@example.com', '2015-01-01', 'Basic Monthly', '', '', '', '', '', '', '', '', '', '', '', '', 'Too young'],
    ['Nina Flores', 'Sept 3, 2025', '0917 555 0113', 'nina.flores@example.com', '1998-12-12', 'Premium Quarterly', '', 'Main', '', '', '', 'Y', 'N', '', '', '', '', '', 'Half-filled health form'],
    ['Oscar Aquino', '2025-10-10', '(02) 8123 4567', 'oscar.aquino@example.com', '1980-10-10', 'Basic Monthly', '', '', '', '', '', '', '', '', '', '', '', '', 'Landline only'],
    ['', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', ''],
    ['TOTAL MEMBERS: 14', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', ''],
]);

// ── 3. Members already in the system (Skip / Update test) ──
writeCsv("$dir/members_existing.csv", [
    ['Member code', 'First name', 'Last name', 'Email', 'Mobile number', 'Address', 'Join date', 'Plan', 'Emergency contact name', 'Emergency contact number', 'Emergency contact relationship', 'Notes'],
    // demo member 102 of the Main branch — new address and emergency contact
    ['', 'Katrina', 'Reyes', 'katrinareyes96@demo.jcfitness.test', '', '45 Mabini St, Burol I, Dasmariñas', '01/15/2023', 'Premium Monthly', 'Arnel Reyes', '09185550301', 'Parent', 'Updated from the old register'],
    // demo member 105 — nothing new
    ['', 'Roselle', 'Magbanua', 'roselle.magbanua@demo.jcfitness.test', '', '', '02/01/2023', '', '', '', '', ''],
    // demo member 106 belongs to the Annex branch — must be refused
    ['', 'Bea', 'Cortez', 'bea.cortez@demo.jcfitness.test', '', '', '02/01/2023', '', '', '', '', ''],
    // imported in members_clean.csv — matched by the old code, new mobile number
    ['JCX-1001', 'Andrea', 'Reyes', '', '09171119991', '', '03/03/2025', '', '', '', '', ''],
    // not in the system yet
    ['JCX-1013', 'Miguel', 'Torres', 'miguel.torres@example.com', '09171110013', '14 Pala-pala, Dasmariñas', '07/07/2025', 'Basic Monthly', 'Lea Torres', '09181110013', 'Parent', ''],
]);

// ── 4. Payments — clean (sets the members' periods: some active, some expired, one never paid) ──
writeCsv("$dir/payments_clean.csv", [
    ['Member code', 'Member email', 'Member mobile', 'Member name', 'Payment date', 'Amount', 'Plan', 'Period start', 'Period end', 'Payment method', 'Reference no.', 'Receipt no.', 'Payment status', 'Notes'],
    ['JCX-1001', '', '', 'Andrea Reyes', '08/03/2026', '1200', 'Basic Monthly', '08/03/2026', '09/03/2026', 'Cash', '', 'OR-1001', 'Paid', ''],
    ['JCX-1001', '', '', 'Andrea Reyes', '09/03/2026', '1200', 'Basic Monthly', '09/03/2026', '10/03/2026', 'Cash', '', 'OR-1002', 'Paid', ''],
    ['JCX-1001', '', '', 'Andrea Reyes', '10/02/2026', '1200', 'Basic Monthly', '10/03/2026', '11/03/2026', 'GCash', 'GC-77812001', 'OR-1003', 'Paid', 'Paid a day early'],
    ['', 'benjie.santos@example.com', '', 'Benjie Santos', '11/15/2024', '1500', 'Premium Monthly', '11/15/2024', '12/15/2024', 'Cash', '', 'OR-0901', 'Paid', 'Old price'],
    ['', 'benjie.santos@example.com', '', 'Benjie Santos', '09/15/2026', '1800', 'Premium Monthly', '09/15/2026', '10/15/2026', 'Debit Card', '', 'OR-1004', 'Paid', ''],
    ['JCX-1003', '', '', 'Carmela Villanueva', '06/01/2026', '3400', 'Basic Quarterly', '06/01/2026', '09/01/2026', 'Bank Transfer', 'BDO-551201', 'OR-1005', 'Paid', ''],
    ['JCX-1004', '', '', 'Dennis Ocampo', '08/10/2026', '5000', 'Premium Quarterly', '', '', 'Cash', '', 'OR-1006', 'Paid', 'No period on the receipt'],
    ['JCX-1005', '', '', 'Erika Mendoza', '09/20/2026', '1200', 'Basic Monthly', '09/20/2026', '10/20/2026', 'GCash', 'GC-77812002', 'OR-1007', 'Paid', ''],
    ['JCX-1006', '', '', 'Francis Lim', '09/05/2026', '1800', 'Premium Monthly', '09/05/2026', '10/05/2026', 'Cash', '', 'OR-1008', 'Paid', ''],
    ['JCX-1007', '', '', 'Gina Bautista', '06/18/2026', '1200', 'Basic Monthly', '06/18/2026', '07/18/2026', 'Cash', '', 'OR-1009', 'Paid', ''],
    ['JCX-1008', '', '', 'Hector Ramos', '09/25/2026', '1800', 'Premium Monthly', '09/25/2026', '10/25/2026', 'Credit Card', '', 'OR-1010', 'Paid', ''],
    ['JCX-1009', '', '', 'Ivy Castillo', '10/01/2026', '1200', 'Basic Monthly', '10/01/2026', '11/01/2026', 'Cash', '', 'OR-1011', 'Paid', ''],
    ['', '', '0917-111-0010', 'Jerome Navarro', '08/08/2026', '3400', 'Basic Quarterly', '08/08/2026', '11/08/2026', 'Bank Transfer', 'BPI-90012', 'OR-1012', 'Paid', 'Found by mobile number'],
    ['JCX-1011', '', '', 'Karla Domingo', '10/04/2026', '1800', 'Premium Monthly', '10/04/2026', '11/04/2026', 'Debit Card', '', 'OR-1013', 'Paid', ''],
]);

// ── 5. Payments — messy ──
writeCsv("$dir/payments_messy.csv", [
    ['Code', 'Member', 'Date Paid', 'Amount', 'Package', 'Mode of Payment', 'Ref #', 'OR No.', 'Status'],
    ['JCX-1005', 'Erika Mendoza', 'Aug 20, 2026', '₱1,200.00', 'Basic Monthly', 'cash', '', 'OR-2001', 'Paid'],
    ['JCX-1005', 'Erika Mendoza', '2026-07-20', '1000', 'basic monthly', 'G-Cash', 'GC-2002', 'OR-2002', ''],
    ['JCX-9999', 'Unknown Person', '2026-07-01', '1200', 'Basic Monthly', 'Cash', '', 'OR-2003', 'Paid'],
    ['JCX-1007', 'Gina Bautista', '06/18/2026', '1200', 'Basic Monthly', 'Cash', '', 'OR-2004', 'Paid'],
    ['JCX-1008', 'Hector Ramos', '2026-12-01', '1800', 'Premium Monthly', 'Cash', '', 'OR-2005', 'Paid'],
    ['JCX-1008', 'Hector Ramos', '2026-08-25', '', 'Premium Monthly', 'Cash', '', 'OR-2006', 'Paid'],
    ['JCX-1003', 'Carmela Villanueva', '2026-03-01', '3400', 'Basic Quarterly', 'Cheque', '', 'OR-2007', 'Paid'],
    ['JCX-1003', 'Carmela Villanueva', '12/01/2025', '3400', 'Basic Quarterly', 'card', '', 'OR-2008', 'Paid'],
    ['', 'Pedro Dela Cruz', '2026-05-05', '1200', 'Basic Monthly', 'Cash', '', 'OR-2009', 'Paid'],
    ['JCX-1002', 'Benjie Santos', '2026-04-15', '1800', 'Premium Monthly', 'Debit', '', 'OR-2010', 'Refunded'],
    ['JCX-1004', 'Dennis Ocampo', '05/10/2026', '5000', 'Premium Quarterly', 'Bank', 'BDO-778899', 'OR-2011', 'Paid'],
    ['JCX-1004', 'Dennis Ocampo', '05/10/2026', '5000', 'Premium Quarterly', 'Bank', 'BDO-778899', 'OR-2012', 'Paid'],
    ['JCX-1012', 'Leo Fernandez', '2026-02-02', '1200', 'Basic Monthly', 'Pending', '', 'OR-2013', 'Pending'],
]);

// ── 6. Attendance — clean ──
$att = [['Member code', 'Member name', 'Date', 'Time in', 'Time out', 'Branch']];
$visits = [['JCX-1001', 'Andrea Reyes'], ['JCX-1002', 'Benjie Santos'], ['JCX-1004', 'Dennis Ocampo'], ['JCX-1005', 'Erika Mendoza'], ['JCX-1008', 'Hector Ramos']];
$days = ['09/28/2026', '09/30/2026', '10/02/2026', '10/05/2026', '10/07/2026'];
$times = [['6:30 AM', '8:00 AM'], ['5:45 PM', '7:10 PM'], ['07:15', '08:40'], ['12:05 PM', '1:20 PM'], ['19:00', '20:30']];
foreach ($visits as $vi => [$code, $name]) foreach ($days as $di => $d) {
    [$in, $out] = $times[($vi + $di) % 5];
    $att[] = [$code, $name, $d, $in, $di === 4 && $vi === 0 ? '' : $out, $di % 2 ? 'Main' : ''];
}
writeCsv("$dir/attendance_clean.csv", $att);

// ── 7. Attendance — messy ──
writeCsv("$dir/attendance_messy.csv", [
    ['Code', 'Name', 'Check-in', 'Check-out'],
    ['JCX-1006', 'Francis Lim', '10/01/2026 6:00 AM', '7:30 AM'],
    ['JCX-1006', 'Francis Lim', '10/01/2026 6:00 AM', '7:30 AM'],
    ['JCX-1003', 'Carmela Villanueva', '2026-08-15 18:00', '17:00'],
    ['JCX-0000', 'Nobody', '2026-08-16 08:00', '09:00'],
    ['JCX-1007', 'Gina Bautista', 'yesterday', ''],
    ['JCX-1009', 'Ivy Castillo', 'Oct 3, 2026 4:15 PM', '5:45 PM'],
]);

// ── 8. Trainer assignments — clean (Premium members) and messy ──
writeCsv("$dir/assignments_clean.csv", [
    ['Member code', 'Member name', 'Trainer', 'Assigned date', 'Notes'],
    ['JCX-1002', 'Benjie Santos', 'Mark Bautista', '11/20/2024', ''],
    ['JCX-1004', 'Dennis Ocampo', 'TRN-MAIN-003', '01/15/2025', 'By trainer code'],
    ['JCX-1008', 'Hector Ramos', 'Coach Jasmine Aquino', '01/10/2026', ''],
    ['JCX-1011', 'Karla Domingo', 'alex.mercado@demo.jcfitness.test', '04/10/2026', 'By trainer email'],
    ['JCX-1006', 'Francis Lim', 'Carlo Manalo', '09/10/2025', 'Expired member'],
]);
writeCsv("$dir/assignments_messy.csv", [
    ['Code', 'Member', 'Coach'],
    ['JCX-1001', 'Andrea Reyes', 'Mark Bautista'],
    ['JCX-1002', 'Benjie Santos', 'Coach Nobody'],
    ['JCX-1008', 'Hector Ramos', 'Paul Fernandez'],
    ['JCX-1011', 'Karla Domingo', 'David Ramos'],
    ['JCX-1011', 'Karla Domingo', 'Mike Tolentino'],
]);
echo "Sample files written to $dir\n";
