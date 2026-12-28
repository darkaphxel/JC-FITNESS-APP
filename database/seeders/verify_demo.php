<?php
// ============================================================
// JC Fitness — verify the demo data
//
//   C:\xampp\php\php.exe database\seeders\verify_demo.php
//   options: --quick   skip opening all 2,000 PDFs (checks a sample of 100 instead)
//
// Prints every check as PASS/FAIL plus the distribution tables; exit code 0
// only when every check passes.
// ============================================================

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/demo_checks.php';
require_once JC_ROOT . '/includes/registration_pdf.php';
require_once JC_ROOT . '/includes/payment_proofs.php';
require_once JC_ROOT . '/includes/report_functions.php';

$OPT = getopt('', ['quick']);
$TODAY = date('Y-m-d');
$RESULTS = [];

function check(string $name, bool $ok, string $detail = ''): void {
    global $RESULTS;
    $RESULTS[] = [$name, $ok];
    out(sprintf('  [%s] %s%s', $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? '  — ' . $detail : ''));
}
function section(string $t): void { out("\n== $t"); }
function tbl(array $rows): void {
    if (!$rows) { out('    (none)'); return; }
    $cols = array_keys($rows[0]); $w = [];
    foreach ($cols as $c) { $w[$c] = mb_strlen((string)$c); foreach ($rows as $r) $w[$c] = max($w[$c], mb_strlen((string)$r[$c])); }
    $line = fn($r) => '    ' . implode('  ', array_map(fn($c) => str_pad((string)$r[$c], $w[$c] + (strlen((string)$r[$c]) - mb_strlen((string)$r[$c]))), $cols));
    out($line(array_combine($cols, $cols)));
    foreach ($rows as $r) out($line($r));
}
function pct($a, $b): string { return $b ? number_format(100 * $a / $b, 1) . '%' : '—'; }
// The paid period a payment buys = [payment_date, end], end computed with the app's own rule
// (membershipExtendedEnd(): PHP "+N months", so Jan 31 + 1 month = Mar 3, not MySQL's Feb 28).
// Kept in a TEMPORARY table (gone when this script ends).
db()->exec("CREATE TEMPORARY TABLE tmp_periods (member_id INT NOT NULL, pstart DATE NOT NULL, pend DATE NOT NULL, premium TINYINT NOT NULL, INDEX (member_id, pstart))");
$tp = new BatchInsert(db(), 'tmp_periods', ['member_id', 'pstart', 'pend', 'premium'], 2000);
$LAST_END = [];
foreach (rows("SELECT p.member_id, p.payment_date, COALESCE(p.term_months, mp.duration_months) AS months, mp.features
               FROM payments p JOIN membership_plans mp ON mp.plan_id = p.plan_id WHERE p.payment_status = 'Completed' AND p.member_id IS NOT NULL
               ORDER BY p.member_id, p.payment_date, p.payment_id") as $p) {
    $end = membershipExtendedEnd(null, $p['payment_date'], (int)$p['months']);
    $prem = (int)((json_decode($p['features'] ?? '{}', true)['trainer_sessions'] ?? 0) > 0);
    $tp->add(['member_id' => (int)$p['member_id'], 'pstart' => $p['payment_date'], 'pend' => $end, 'premium' => $prem]);
    $LAST_END[(int)$p['member_id']] = $end;
}
$tp->flush();
const PERIOD_SQL = "SELECT 1 FROM tmp_periods tp WHERE tp.member_id = %s AND %s BETWEEN tp.pstart AND tp.pend";

out('JC Fitness — demo data verification  (' . date('Y-m-d H:i:s') . ')');

// ═════════════════════════════════════════════════════════════
section('1. Accounts');
$roles = array_column(rows("SELECT r.role_name, COUNT(u.user_id) AS n FROM roles r LEFT JOIN users u ON u.role_id = r.role_id GROUP BY r.role_name"), 'n', 'role_name');
check('Exactly 1 Project Manager', (int)$roles['project_manager'] === 1, $roles['project_manager'] . ' PM');
check('Exactly 2 Brand Ambassadors', (int)$roles['brand_ambassador'] === 2, $roles['brand_ambassador'] . ' BAs');
$tr = (int)scalar("SELECT COUNT(*) FROM trainers t JOIN users u ON u.user_id = t.user_id WHERE t.is_active = 1 AND u.is_active = 1");
check('Exactly 10 trainers', (int)$roles['trainer'] === 10 && (int)scalar("SELECT COUNT(*) FROM trainers") === 10 && $tr === 10,
      "{$roles['trainer']} trainer accounts, " . scalar("SELECT COUNT(*) FROM trainers") . " trainer rows, $tr active");
$trs = rows("SELECT t.trainer_id, t.trainer_code AS code, CONCAT(u.first_name, ' ', u.last_name) AS trainer, b.branch_name AS branch,
                    (SELECT GROUP_CONCAT(specialization_name ORDER BY proficiency_level, specialization_name SEPARATOR ', ') FROM trainer_specializations s WHERE s.trainer_id = t.trainer_id) AS specialties,
                    (SELECT COUNT(*) FROM members m WHERE m.primary_trainer_id = t.trainer_id) AS members,
                    (SELECT COUNT(*) FROM trainer_availability a WHERE a.trainer_id = t.trainer_id) AS work_days,
                    t.total_sessions_completed AS done_sessions
             FROM trainers t JOIN users u ON u.user_id = t.user_id JOIN branches b ON b.branch_id = t.branch_id ORDER BY t.trainer_code");
tbl(array_map(fn($r) => array_diff_key($r, ['trainer_id' => 1]), $trs));
check('Trainers spread across all branches', count(array_unique(array_column($trs, 'branch'))) === (int)scalar("SELECT COUNT(*) FROM branches WHERE is_active = 1"));
check('Every trainer has specialties and weekly hours', !array_filter($trs, fn($t) => !$t['specialties'] || !$t['work_days']));

// ═════════════════════════════════════════════════════════════
section('2. Dark Aphxel (' . KEEP_MEMBER_EMAIL . ')');
$keep = rows("SELECT m.member_id, m.member_code, u.first_name, u.last_name, m.membership_status, m.membership_end_date,
                     CONCAT(tu.first_name, ' ', tu.last_name) AS trainer
              FROM members m JOIN users u ON u.user_id = m.user_id
              LEFT JOIN trainers t ON t.trainer_id = m.primary_trainer_id LEFT JOIN users tu ON tu.user_id = t.user_id
              WHERE u.email = ?", [KEEP_MEMBER_EMAIL])[0] ?? null;
check('Dark Aphxel still exists', (bool)$keep, $keep ? "member {$keep['member_id']} {$keep['member_code']} {$keep['first_name']} {$keep['last_name']}, {$keep['membership_status']} until {$keep['membership_end_date']}, trainer now {$keep['trainer']}" : '');
$snapFile = __DIR__ . '/cache/kept_snapshot.json';
if ($keep && is_file($snapFile)) {
    $snap = json_decode(file_get_contents($snapFile), true);
    $now = demoKeptCounts(DB_NAME, (int)$keep['member_id']);
    $diff = []; $rowsOut = [];
    foreach ($snap['counts'] as $k => $v) { $rowsOut[] = ['data' => $k, 'before' => $v, 'now' => $now[$k] ?? 'n/a']; if (($now[$k] ?? null) !== $v) $diff[] = $k; }
    tbl($rowsOut);
    check('All of Dark Aphxel\'s data and documents kept (vs ' . $snap['source'] . ')', !$diff, $diff ? 'changed: ' . implode(', ', $diff) : 'every count unchanged');
} else {
    check('Dark Aphxel snapshot available', false, 'cache/kept_snapshot.json missing');
}
$keptCash = (int)scalar("SELECT COUNT(*) FROM payments p JOIN members m ON m.member_id = p.member_id JOIN users u ON u.user_id = m.user_id
                         WHERE u.email = ? AND p.payment_method = 'Debit Card' AND p.reference_number IS NULL", [KEEP_MEMBER_EMAIL]);
out("    note: $keptCash of its old front-desk payments were Cash and are now Debit Card (cashless rule); everything else untouched.");

// ═════════════════════════════════════════════════════════════
section('3. Seeded members');
$nDemo = (int)scalar("SELECT COUNT(*) FROM members WHERE is_demo = 1");
check('1,000 seeded members', $nDemo === 1000, "$nDemo demo members; " . scalar("SELECT COUNT(*) FROM members") . ' members in total');
out('    per branch:');
tbl(rows("SELECT b.branch_name AS branch, COUNT(*) AS members, CONCAT(ROUND(100 * COUNT(*) / $nDemo, 1), '%') AS share
          FROM members m JOIN users u ON u.user_id = m.user_id JOIN branches b ON b.branch_id = u.branch_id WHERE m.is_demo = 1 GROUP BY b.branch_id ORDER BY b.branch_id"));
out('    per join year:');
tbl(rows("SELECT YEAR(created_at) AS year, COUNT(*) AS members, SUM(MONTH(created_at) = 1) AS january, SUM(MONTH(created_at) = 6) AS june,
                 ROUND(COUNT(*) / COUNT(DISTINCT DATE_FORMAT(created_at, '%Y-%m')), 1) AS avg_per_month
          FROM members WHERE is_demo = 1 GROUP BY YEAR(created_at) ORDER BY year"));
$badEmail = (int)scalar("SELECT COUNT(*) FROM users WHERE is_demo = 1 AND email NOT LIKE ?", ['%@' . DEMO_EMAIL_DOMAIN]);
$dupEmail = (int)scalar("SELECT COUNT(*) - COUNT(DISTINCT email) FROM users");
$badPhone = (int)scalar("SELECT COUNT(*) FROM users u JOIN members m ON m.user_id = u.user_id WHERE m.is_demo = 1 AND u.contact_number NOT REGEXP '^09[0-9]{9}$'");
$dupPhone = (int)scalar("SELECT COUNT(*) - COUNT(DISTINCT u.contact_number) FROM users u JOIN members m ON m.user_id = u.user_id WHERE m.is_demo = 1");
check('Unique @' . DEMO_EMAIL_DOMAIN . ' emails and valid unique 09XXXXXXXXX numbers', !$badEmail && !$dupEmail && !$badPhone && !$dupPhone,
      "bad email $badEmail, duplicate email $dupEmail, bad phone $badPhone, duplicate phone $dupPhone");
$ages = rows("SELECT MIN(TIMESTAMPDIFF(YEAR, birthdate, CURDATE())) AS min_age, MAX(TIMESTAMPDIFF(YEAR, birthdate, CURDATE())) AS max_age,
                     MIN(TIMESTAMPDIFF(YEAR, birthdate, DATE(created_at))) AS min_age_at_join,
                     SUM(gender = 'Male') AS male, SUM(gender = 'Female') AS female, SUM(address NOT LIKE '%Cavite%') AS non_cavite
              FROM members WHERE is_demo = 1")[0];
$minors = (int)scalar("SELECT COUNT(*) FROM members m WHERE m.is_demo = 1 AND TIMESTAMPDIFF(YEAR, m.birthdate, DATE(m.created_at)) < 18");
$minorsNoGuardian = (int)scalar("SELECT COUNT(*) FROM members m WHERE m.is_demo = 1 AND TIMESTAMPDIFF(YEAR, m.birthdate, DATE(m.created_at)) < 18
                                 AND NOT EXISTS (SELECT 1 FROM member_guardians g WHERE g.member_id = m.member_id)");
check('Ages 16–60, at least 14 at sign-up; mixed gender; Cavite addresses', $ages['min_age'] >= 16 && $ages['max_age'] <= 60 && $ages['min_age_at_join'] >= 14 && !$ages['non_cavite'] && $ages['male'] && $ages['female'],
      "ages {$ages['min_age']}–{$ages['max_age']}, youngest at sign-up {$ages['min_age_at_join']}, {$ages['male']} male / {$ages['female']} female, non-Cavite {$ages['non_cavite']}");
check('Members who signed up at 14–17 have a guardian on file', $minorsNoGuardian === 0, "$minors signed up as minors, $minorsNoGuardian without a guardian");
$parq = rows("SELECT COUNT(*) AS n, SUM(any_yes) AS yes FROM member_health_declarations h JOIN members m ON m.member_id = h.member_id WHERE m.is_demo = 1")[0];
$terms = (int)scalar("SELECT COUNT(*) FROM member_terms_acceptances a JOIN members m ON m.member_id = a.member_id WHERE m.is_demo = 1");
check('Health declaration + T&C acceptance for every seeded member', (int)$parq['n'] === $nDemo && $terms === $nDemo,
      "{$parq['n']} declarations ({$parq['yes']} with a Yes = " . pct($parq['yes'], $parq['n']) . "), $terms T&C acceptances");

// ═════════════════════════════════════════════════════════════
section('4. Registration documents (DOCUMENTS section of the member record)');
$demoM = rows("SELECT m.member_id, m.created_at, m.approved_at, m.rfid_tag, u.first_name, u.last_name,
                      (SELECT p.amount FROM payments p WHERE p.member_id = m.member_id ORDER BY p.payment_date, p.payment_id LIMIT 1) AS first_amount
               FROM members m JOIN users u ON u.user_id = m.user_id WHERE m.is_demo = 1 ORDER BY m.member_id");
$bad = ['count' => 0, 'labels' => 0, 'order' => 0, 'timing' => 0, 'file' => 0, 'open' => 0, 'content' => 0];
$examples = [];
$deep = isset($OPT['quick']) ? array_flip(array_rand(array_column($demoM, 'member_id', 'member_id'), 100)) : null;
$opened = 0;
foreach ($demoM as $k => $m) {
    $mid = (int)$m['member_id'];
    $docs = jcMemberDocList($mid);
    if (count($docs) !== 2) { $bad['count']++; $examples[] = "$mid has " . count($docs) . ' docs'; continue; }
    $by = array_column($docs, null, 'doc');
    if (!isset($by['registration'], $by['final']) || $by['registration']['label'] !== 'Registration form (submitted)'
        || $by['final']['label'] !== 'Membership agreement (approved)') { $bad['labels']++; continue; }
    $tReg = strtotime($by['registration']['date']); $tFin = strtotime($by['final']['date']);
    if ($tFin <= $tReg || $docs[0]['doc'] !== 'final') $bad['order']++;
    $gap = $tFin - $tReg; $h = (int)date('G', $tReg);
    if (date('Y-m-d', $tReg) !== substr($m['created_at'], 0, 10) || date('Y-m-d', $tFin) !== date('Y-m-d', $tReg)
        || $gap < 300 || $gap > 6 * 3600 + 300 || $h < 5 || $h > 22) { $bad['timing']++; $examples[] = "$mid timing {$by['registration']['date']} → {$by['final']['date']}"; }
    foreach (['registration', 'final'] as $d) {
        $f = jcMemberDocPath($mid, $d);
        $raw = $f ? file_get_contents($f, false, null, 0, 8) : '';
        $tail = $f ? file_get_contents($f, false, null, max(0, filesize($f) - 1024)) : '';
        if (!$f || filesize($f) < 100000 || !str_starts_with($raw, '%PDF-') || !str_contains($tail, '%%EOF')) { $bad['file']++; $examples[] = "$mid/$d file"; continue; }
        if ($deep === null || isset($deep[$mid])) {
            $opened++;
            if (demoPdfPageCount($f) !== 3) { $bad['open']++; $examples[] = "$mid/$d does not open as a 3-page PDF"; }
            $need = [html_entity_decode($m['first_name'] . ' ' . $m['last_name']), '₱' . number_format((float)$m['first_amount'], 2)];
            if ($d === 'final') $need[] = $m['rfid_tag'];
            $has = demoPdfHasText($f, $need);
            if (in_array(false, $has, true)) { $bad['content']++; $examples[] = "$mid/$d missing " . implode(', ', array_keys(array_filter($has, fn($x) => !$x))); }
        }
    }
    if ($k % 100 === 99) progress('documents', $k + 1, count($demoM));
}
check('Every seeded member has exactly 2 documents', !$bad['count'], count($demoM) . ' members checked');
check('Labels: "Registration form (submitted)" + "Membership agreement (approved)"', !$bad['labels']);
check('Agreement approved after the form was submitted (listed newest first)', !$bad['order']);
check('Form submitted on the join date in gym hours; agreement minutes–hours later, same day', !$bad['timing']);
check('Every document points to an existing PDF file (header + %%EOF)', !$bad['file']);
check("Every PDF opens (FPDI, 3 pages) — $opened opened", !$bad['open']);
check('PDFs filled with the member\'s name and sign-up plan price (+ RFID on the agreement)', !$bad['content']);
if ($examples) out('    e.g. ' . implode(' | ', array_slice($examples, 0, 6)));
$span = rows("SELECT MIN(TIMESTAMPDIFF(MINUTE, created_at, approved_at)) AS min_gap, MAX(TIMESTAMPDIFF(MINUTE, created_at, approved_at)) AS max_gap,
                     ROUND(AVG(TIMESTAMPDIFF(MINUTE, created_at, approved_at))) AS avg_gap FROM members WHERE is_demo = 1")[0];
out("    sign-up → approval: {$span['min_gap']}–{$span['max_gap']} min (avg {$span['avg_gap']} min)");

// ═════════════════════════════════════════════════════════════
section('5. Email');
$eq = (int)scalar("SELECT COUNT(*) FROM email_queue");
$eqDemo = (int)scalar("SELECT COUNT(*) FROM email_queue WHERE to_email LIKE ?", ['%@' . DEMO_EMAIL_DOMAIN]);
$pend = (int)scalar("SELECT COUNT(*) FROM notifications WHERE is_demo = 1 AND notification_type IN ('Email', 'SMS') AND status = 'Pending'");
check('No emails sent or queued by the seeder', $eqDemo === 0 && $pend === 0, "email_queue rows for demo addresses: $eqDemo (all rows: $eq); pending Email/SMS notifications: $pend");

// ═════════════════════════════════════════════════════════════
section('6. Membership status');
$st = rows("SELECT SUM(membership_status = 'Active' AND membership_end_date >= CURDATE()) AS active,
                   SUM(membership_status = 'Expired' AND membership_end_date < CURDATE()) AS inactive,
                   SUM(NOT ((membership_status = 'Active' AND membership_end_date >= CURDATE()) OR (membership_status = 'Expired' AND membership_end_date < CURDATE()))) AS inconsistent,
                   SUM(membership_status = 'Expired' AND payment_status <> 'Overdue') + SUM(membership_status = 'Active' AND payment_status <> 'Paid') AS pay_flag_bad
            FROM members WHERE is_demo = 1")[0];
out(sprintf('    active %d (%s) · inactive (Expired) %d (%s)', $st['active'], pct($st['active'], $nDemo), $st['inactive'], pct($st['inactive'], $nDemo)));
check('Members whose last paid period ended are inactive (auto_expire_memberships)', !(int)$st['inconsistent'] && !(int)$st['pay_flag_bad'],
      "inconsistent rows {$st['inconsistent']}, payment-status mismatches {$st['pay_flag_bad']}");
$ip = 100 * $st['inactive'] / max(1, $nDemo);
check('Roughly 25–35% inactive', $ip >= 25 && $ip <= 35, pct($st['inactive'], $nDemo));
$endBad = 0;
foreach (rows("SELECT member_id, membership_end_date FROM members WHERE is_demo = 1") as $m) if (($LAST_END[(int)$m['member_id']] ?? null) !== $m['membership_end_date']) $endBad++;
check('End date = last payment date + its plan length (app rule, membershipExtendedEnd)', $endBad === 0, "$endBad mismatches");

// ═════════════════════════════════════════════════════════════
section('7. Payments');
$mis = (int)scalar("SELECT COUNT(*) FROM payments p JOIN membership_plans mp ON mp.plan_id = p.plan_id WHERE p.term_months IS NULL AND p.amount <> mp.price");
$noPlan = (int)scalar("SELECT COUNT(*) FROM payments WHERE plan_id IS NULL");
check('No payment amount differs from its plan price', $mis === 0 && $noPlan === 0, "$mis mismatches, $noPlan without a plan (all " . scalar("SELECT COUNT(*) FROM payments") . ' payments)');
$cash = (int)scalar("SELECT COUNT(*) FROM payments WHERE payment_method = 'Cash'");
check('No cash payments', $cash === 0, "$cash cash rows");
tbl(rows("SELECT payment_method AS method, COUNT(*) AS payments, FORMAT(SUM(amount), 2) AS amount FROM payments WHERE is_demo = 1 GROUP BY payment_method ORDER BY COUNT(*) DESC"));
$proofMissing = 0; $proofNeeded = 0;
foreach (rows("SELECT payment_method, proof_of_payment FROM payments WHERE is_demo = 1 AND payment_method IN ('GCash', 'Bank Transfer')") as $p) {
    $proofNeeded++; if (!jcPaymentProofFile($p['proof_of_payment'])) $proofMissing++;
}
$noRef = (int)scalar("SELECT COUNT(*) FROM payments WHERE is_demo = 1 AND (reference_number IS NULL OR reference_number = '')");
$dupRef = (int)scalar("SELECT COUNT(*) FROM (SELECT payment_method, LOWER(REPLACE(reference_number, ' ', '')) r, COUNT(*) c FROM payments
                       WHERE reference_number IS NOT NULL AND reference_number <> '' GROUP BY payment_method, r HAVING c > 1) x");
check('GCash/Bank Transfer payments have a proof file; every payment has a unique reference', !$proofMissing && !$noRef && !$dupRef,
      "$proofNeeded proofs needed, $proofMissing missing; $noRef without reference; $dupRef duplicate references");
// one payment = one period; dates line up with period starts
$plans = []; foreach (rows("SELECT plan_id, duration_months, plan_name FROM membership_plans") as $p) $plans[(int)$p['plan_id']] = $p;
$byM = [];
foreach (rows("SELECT p.member_id, p.payment_date, p.plan_id, p.notes, DATE(m.created_at) AS joined, m.membership_start_date
               FROM payments p JOIN members m ON m.member_id = p.member_id WHERE p.is_demo = 1 ORDER BY p.member_id, p.payment_date, p.payment_id") as $p) $byM[$p['member_id']][] = $p;
$align = 0; $firstBad = 0; $startBad = 0; $cont = 0; $gaps = 0; $signupPlanBad = 0;
foreach ($byM as $mid => $ps) {
    if ($ps[0]['payment_date'] !== $ps[0]['joined'] || !str_starts_with((string)$ps[0]['notes'], 'Payment submitted during registration')) $firstBad++;
    $prevEnd = null; $runStart = $ps[0]['payment_date'];
    foreach ($ps as $p) {
        if ($prevEnd !== null) {
            if ($p['payment_date'] < $prevEnd) $align++;
            elseif ($p['payment_date'] === $prevEnd) $cont++;
            else { $gaps++; $runStart = $p['payment_date']; }
        }
        $prevEnd = date('Y-m-d', strtotime('+' . $plans[(int)$p['plan_id']]['duration_months'] . ' months', strtotime($p['payment_date'])));
    }
    if ($runStart !== $ps[count($ps) - 1]['membership_start_date']) $startBad++;
}
check('Each payment buys one period; payment dates line up with period starts', !$align && !$startBad, "$cont back-to-back renewals, $gaps renewals after a gap, $align overlaps, $startBad start-date mismatches");
check('First payment is the sign-up payment on the join date', !$firstBad, "$firstBad mismatches (its plan price is printed on both PDFs — section 4)");
$offerRenew = (int)scalar("SELECT COUNT(*) FROM payments p JOIN payment_configurations pc ON pc.linked_plan_id = p.plan_id AND pc.is_promo = 1
                           WHERE p.is_demo = 1 AND p.notes NOT LIKE 'Payment submitted during registration%'");
check('Special offer (Summer Special) sold to new sign-ups only', $offerRenew === 0, "$offerRenew renewals on the offer");
// revenue report = the payments
require_once JC_ROOT . '/includes/rental_payments.php';
$rep = rptRevenueSummary(DEMO_HISTORY_START, $TODAY);
$byBranch = array_sum(array_column(rptRevenueByBranch(DEMO_HISTORY_START, $TODAY), 'total'));
$byPlan = array_sum(array_column(rptRevenueByPlan(DEMO_HISTORY_START, $TODAY), 'total'));
$seeded = (float)scalar("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE is_demo = 1 AND payment_status = 'Completed'");
$kept = (float)scalar("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE is_demo = 0 AND payment_status = 'Completed' AND payment_date BETWEEN ? AND ?", [DEMO_HISTORY_START, $TODAY]);
$allC = (float)scalar("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_status = 'Completed' AND payment_date BETWEEN ? AND ?", [DEMO_HISTORY_START, $TODAY]);
out(sprintf('    Reports › Revenue %s → %s: ₱%s (%d transactions) · by branch ₱%s · by plan ₱%s', DEMO_HISTORY_START, $TODAY,
    number_format($rep['total_collected'], 2), $rep['transactions'], number_format($byBranch, 2), number_format($byPlan, 2)));
out(sprintf('    seeded payments ₱%s + Dark Aphxel\'s payments ₱%s = ₱%s', number_format($seeded, 2), number_format($kept, 2), number_format($seeded + $kept, 2)));
check('Revenue report totals = sum of the payments (seeded + the kept member\'s)', abs($rep['total_collected'] - ($seeded + $kept)) < 0.005
      && abs($byBranch - $allC) < 0.005 && abs($byPlan - $allC) < 0.005 && abs($allC - ($seeded + $kept)) < 0.005);
tbl(rows("SELECT YEAR(payment_date) AS year, COUNT(*) AS payments, FORMAT(SUM(amount), 2) AS revenue FROM payments WHERE is_demo = 1 GROUP BY YEAR(payment_date) ORDER BY year"));

// ═════════════════════════════════════════════════════════════
section('8. Activity inside active periods');
$att = rows("SELECT COUNT(*) AS n, COUNT(DISTINCT member_id) AS members, MIN(TIME(access_time)) AS earliest, MAX(TIME(access_time)) AS latest
             FROM attendance_logs WHERE is_demo = 1")[0];
$attOut = (int)scalar("SELECT COUNT(*) FROM attendance_logs a WHERE a.is_demo = 1 AND NOT EXISTS (" . sprintf(PERIOD_SQL, 'a.member_id', 'DATE(a.access_time)') . ")");
$attEarly = (int)scalar("SELECT COUNT(*) FROM attendance_logs a JOIN members m ON m.member_id = a.member_id WHERE a.is_demo = 1 AND a.access_time < m.approved_at");
check('No attendance outside active periods', $attOut === 0 && $attEarly === 0, "{$att['n']} rows ({$att['members']} members), $attOut outside a paid period, $attEarly before approval");
check('Check-ins at realistic gym hours', $att['earliest'] >= '05:00:00', "earliest {$att['earliest']}, latest {$att['latest']}");
$freq = rows("SELECT ROUND(MIN(v), 1) AS min_visits_per_week, ROUND(AVG(v), 1) AS avg_visits_per_week, ROUND(MAX(v), 1) AS max_visits_per_week FROM (
                SELECT a.member_id, COUNT(*) / GREATEST(1, DATEDIFF(MAX(a.access_time), MIN(a.access_time)) / 7) AS v
                FROM attendance_logs a WHERE a.is_demo = 1 AND a.access_type = 'Entry' GROUP BY a.member_id HAVING COUNT(*) >= 5) x");
tbl($freq);
$s = rows("SELECT COUNT(*) AS n, SUM(status = 'Completed') AS completed, SUM(status = 'No-Show') AS no_show, SUM(status = 'Cancelled') AS cancelled,
                  SUM(status IN ('Scheduled', 'Confirmed') AND session_date >= CURDATE()) AS upcoming FROM sessions WHERE is_demo = 1")[0];
$sOut = (int)scalar("SELECT COUNT(*) FROM sessions s WHERE s.is_demo = 1 AND NOT EXISTS (" . sprintf(PERIOD_SQL, 's.member_id', 's.session_date') . ")");
$sBasic = (int)scalar("SELECT COUNT(*) FROM sessions s WHERE s.is_demo = 1 AND NOT EXISTS (
    SELECT 1 FROM tmp_periods tp WHERE tp.member_id = s.member_id AND tp.premium = 1 AND s.session_date BETWEEN tp.pstart AND tp.pend)");
$sUpInactive = (int)scalar("SELECT COUNT(*) FROM sessions s JOIN members m ON m.member_id = s.member_id WHERE s.is_demo = 1
    AND s.status IN ('Scheduled', 'Confirmed') AND s.session_date >= CURDATE() AND (m.membership_status <> 'Active' OR m.membership_end_date < s.session_date)");
$sWrongTr = (int)scalar("SELECT COUNT(*) FROM sessions s JOIN members m ON m.member_id = s.member_id WHERE s.is_demo = 1 AND (m.primary_trainer_id IS NULL OR m.primary_trainer_id <> s.trainer_id)");
$sClash = (int)scalar("SELECT COUNT(*) FROM (SELECT member_id, session_date, COUNT(*) c FROM sessions WHERE is_demo = 1 AND status <> 'Cancelled' GROUP BY member_id, session_date HAVING c > 1) x")
        + (int)scalar("SELECT COUNT(*) FROM sessions a JOIN sessions b ON b.trainer_id = a.trainer_id AND b.session_date = a.session_date AND b.session_id > a.session_id
                       AND b.start_time < a.end_time AND b.end_time > a.start_time AND a.status <> 'Cancelled' AND b.status <> 'Cancelled' WHERE a.is_demo = 1 OR b.is_demo = 1")
        + (int)scalar("SELECT COUNT(*) FROM (SELECT s.trainer_id, s.session_date, COUNT(*) c, MAX(t.max_sessions_per_day) mx FROM sessions s JOIN trainers t ON t.trainer_id = s.trainer_id
                       WHERE s.is_demo = 1 GROUP BY s.trainer_id, s.session_date HAVING c > mx) y");
out("    sessions: {$s['n']} — completed {$s['completed']}, no-show {$s['no_show']}, cancelled {$s['cancelled']}, upcoming {$s['upcoming']}");
check('No sessions outside active periods (and only on Premium periods)', $sOut === 0 && $sBasic === 0, "$sOut outside a paid period, $sBasic outside a Premium period");
check('Upcoming sessions only for active members', $sUpInactive === 0, "$sUpInactive violations");
check('Sessions only with the member\'s assigned trainer; no double bookings', $sWrongTr === 0 && $sClash === 0, "$sWrongTr wrong trainer, $sClash clashes/over max");
$gOut = (int)scalar("SELECT COUNT(*) FROM gym_sentiment g WHERE g.is_demo = 1 AND NOT EXISTS (" . sprintf(PERIOD_SQL, 'g.member_id', 'DATE(g.created_at)') . ")");
$gWeek = (int)scalar("SELECT COUNT(*) FROM gym_sentiment WHERE is_demo = 1 AND week_start <> DATE_SUB(DATE(created_at), INTERVAL WEEKDAY(created_at) DAY)");
$rOut = (int)scalar("SELECT COUNT(*) FROM session_ratings r WHERE r.is_demo = 1 AND NOT EXISTS (" . sprintf(PERIOD_SQL, 'r.member_id', 'DATE(r.rated_at)') . ")");
$rBad = (int)scalar("SELECT COUNT(*) FROM session_ratings r JOIN sessions s ON s.session_id = r.session_id JOIN members m ON m.member_id = r.member_id
                     WHERE r.is_demo = 1 AND (s.status <> 'Completed' OR s.member_id <> r.member_id OR s.trainer_id <> r.trainer_id
                       OR m.primary_trainer_id <> r.trainer_id OR r.rated_at < TIMESTAMP(s.session_date, s.end_time))");
check('No ratings outside active periods', $gOut === 0 && $rOut === 0 && $gWeek === 0, "gym $gOut, trainer $rOut outside a paid period; $gWeek wrong week_start");
check('Trainer ratings only from that trainer\'s members, on their completed sessions', $rBad === 0, "$rBad violations");
$prog = rows("SELECT SUM(m.membership_status = 'Active' AND EXISTS (SELECT 1 FROM workout_programs wp WHERE wp.member_id = m.member_id AND wp.is_active = 1)) AS active_with,
                     SUM(m.membership_status = 'Active') AS active, (SELECT COUNT(*) FROM workout_days WHERE is_demo = 1) AS days,
                     (SELECT COUNT(*) FROM workout_exercises WHERE is_demo = 1) AS exercises
              FROM members m WHERE m.is_demo = 1")[0];
$progIncomplete = (int)scalar("SELECT COUNT(*) FROM workout_programs wp WHERE wp.is_demo = 1 AND wp.is_active = 1 AND
                               ((SELECT COUNT(*) FROM workout_days d WHERE d.program_id = wp.program_id) <> 7
                                OR EXISTS (SELECT 1 FROM workout_days d WHERE d.program_id = wp.program_id AND NOT EXISTS (SELECT 1 FROM workout_exercises e WHERE e.day_id = d.day_id)))");
check('Workout program (buildWorkoutProgramFromTemplate) for every active member', (int)$prog['active_with'] === (int)$prog['active'] && !$progIncomplete,
      "{$prog['active_with']}/{$prog['active']} active members, {$prog['days']} days, {$prog['exercises']} exercises, $progIncomplete incomplete");

// ═════════════════════════════════════════════════════════════
section('9. Orphaned rows');
$orph = [];
foreach (rows("SELECT k.TABLE_NAME t, k.COLUMN_NAME c, k.REFERENCED_TABLE_NAME rt, k.REFERENCED_COLUMN_NAME rc FROM information_schema.KEY_COLUMN_USAGE k
               WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL GROUP BY k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME") as $fk) {
    $n = (int)scalar("SELECT COUNT(*) FROM `{$fk['t']}` x WHERE x.`{$fk['c']}` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `{$fk['rt']}` y WHERE y.`{$fk['rc']}` = x.`{$fk['c']}`)");
    if ($n) $orph[] = "{$fk['t']}.{$fk['c']} → {$fk['rt']} ($n)";
}
$fkCount = (int)scalar("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()");
check("No orphaned rows across all $fkCount foreign keys", !$orph, implode('; ', $orph));
// references the schema doesn't enforce
$soft = [
    'notifications → members'  => "SELECT COUNT(*) FROM notifications n WHERE n.is_demo = 1 AND n.reference_type IN ('member_registration', 'approval', 'trainer_assignment') AND NOT EXISTS (SELECT 1 FROM members m WHERE m.member_id = n.reference_id)",
    'notifications → payments' => "SELECT COUNT(*) FROM notifications n WHERE n.is_demo = 1 AND n.reference_type = 'payment' AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.payment_id = n.reference_id)",
    'notifications → sessions' => "SELECT COUNT(*) FROM notifications n WHERE n.is_demo = 1 AND n.reference_type IN ('session', 'session_rating') AND NOT EXISTS (SELECT 1 FROM sessions s WHERE s.session_id = n.reference_id)",
    'staff notifications about removed members' => "SELECT COUNT(*) FROM notifications n JOIN users u ON u.user_id = n.user_id WHERE u.role_id IN (1, 2, 3) AND n.reference_type IN ('member_registration', 'approval', 'trainer_assignment', 'tba') AND NOT EXISTS (SELECT 1 FROM members m WHERE m.member_id = n.reference_id)",
    'member-role users without a member row' => "SELECT COUNT(*) FROM users u JOIN roles r ON r.role_id = u.role_id WHERE r.role_name = 'member' AND NOT EXISTS (SELECT 1 FROM members m WHERE m.user_id = u.user_id)",
    'trainer-role users without a trainer row' => "SELECT COUNT(*) FROM users u JOIN roles r ON r.role_id = u.role_id WHERE r.role_name = 'trainer' AND NOT EXISTS (SELECT 1 FROM trainers t WHERE t.user_id = u.user_id)",
    'testimonials without their rating' => "SELECT COUNT(*) FROM homepage_testimonials WHERE (source = 'trainer' AND (rating_id IS NULL OR trainer_id IS NULL)) OR (source = 'gym' AND gym_sentiment_id IS NULL)",
    'members_primary_trainer_backfill_backup rows' => "SELECT COUNT(*) FROM members_primary_trainer_backfill_backup",
];
$softBad = [];
foreach ($soft as $label => $sql) { $n = (int)scalar($sql); if ($n) $softBad[] = "$label ($n)"; }
check('No dangling soft references (notifications, testimonials, users)', !$softBad, $softBad ? implode('; ', $softBad) : count($soft) . ' checks');

// ═════════════════════════════════════════════════════════════
section('10. Files');
$members = array_flip(array_map('intval', array_column(rows("SELECT member_id FROM members"), 'member_id')));
$demoIds = array_flip(array_map('intval', array_column(rows("SELECT member_id FROM members WHERE is_demo = 1"), 'member_id')));
$orphDirs = 0; $extra = 0; $missingDir = 0;
foreach (glob(JC_MEMBER_DOCS_DIR . '/*', GLOB_ONLYDIR) ?: [] as $d) {
    if (!isset($members[(int)basename($d)])) { $orphDirs++; continue; }
    foreach (glob("$d/*") ?: [] as $f) if (!jcIsMemberDocName(basename($f, '.pdf')) || !str_ends_with($f, '.pdf')) $extra++;
}
foreach ($demoIds as $mid => $_) if (!is_dir(JC_MEMBER_DOCS_DIR . "/$mid")) $missingDir++;
$refProofs = array_flip(array_column(rows("SELECT proof_of_payment FROM payments WHERE proof_of_payment IS NOT NULL"), 'proof_of_payment'));
$orphProofs = 0; foreach (glob(JC_PROOF_DIR . '/*') ?: [] as $f) if (is_file($f) && !isset($refProofs['proofs/' . basename($f)])) $orphProofs++;
$missingKept = array_column(rows("SELECT payment_id, proof_of_payment FROM payments WHERE is_demo = 0 AND proof_of_payment IS NOT NULL"), 'proof_of_payment', 'payment_id');
$missingKept = array_filter($missingKept, fn($p) => !jcPaymentProofFile($p));
$photos = array_flip(array_column(rows("SELECT profile_photo FROM users WHERE profile_photo IS NOT NULL"), 'profile_photo'));
$orphPhotos = 0; foreach (glob(JC_ROOT . '/uploads/profile_photos/*/*') ?: [] as $f) if (!isset($photos['uploads/profile_photos/' . basename(dirname($f)) . '/' . basename($f)])) $orphPhotos++;
$chats = array_flip(array_column(rows("SELECT attachment_path FROM chat_messages WHERE attachment_path IS NOT NULL"), 'attachment_path'));
$orphChat = 0; foreach (glob(JC_ROOT . '/uploads/chat_attachments/*') ?: [] as $f) if (!isset($chats['uploads/chat_attachments/' . basename($f)])) $orphChat++;
$debug = count(glob(JC_ROOT . '/storage/debug/*') ?: []);
$docFiles = count(glob(JC_MEMBER_DOCS_DIR . '/*/*.pdf') ?: []);
$proofFiles = count(glob(JC_PROOF_DIR . '/*') ?: []);
check('No orphaned files', !$orphDirs && !$extra && !$missingDir && !$orphProofs && !$orphPhotos && !$orphChat && !$debug,
      "$docFiles contract PDFs + $proofFiles proof files on disk; orphan doc folders $orphDirs, stray files $extra, missing folders $missingDir, orphan proofs $orphProofs, photos $orphPhotos, chat files $orphChat, debug files $debug");
if ($missingKept) out('    note: proof file(s) already missing before seeding, kept as they were: ' . implode(', ', array_map(fn($k, $v) => "payment $k → $v", array_keys($missingKept), $missingKept)));

// ═════════════════════════════════════════════════════════════
section('11. Ratings and sentiment');
$cols ="COUNT(*) AS n, SUM(f.rating = 5) AS `5★`, SUM(f.rating = 4) AS `4★`, SUM(f.rating = 3) AS `3★`, SUM(f.rating = 2) AS `2★`, SUM(f.rating = 1) AS `1★`,
         CONCAT(ROUND(100 * SUM(f.rating >= 4) / COUNT(*), 1), '%') AS `pos 4-5`, CONCAT(ROUND(100 * SUM(f.rating = 3) / COUNT(*), 1), '%') AS `neu 3`,
         CONCAT(ROUND(100 * SUM(f.rating <= 2) / COUNT(*), 1), '%') AS `neg 1-2`, ROUND(AVG(f.rating), 2) AS avg,
         SUM(f.sentiment_label = 'Positive') AS Positive, SUM(f.sentiment_label = 'Neutral') AS Neutral, SUM(f.sentiment_label = 'Negative') AS Negative";
out('    Gym (weekly check-ins) per branch:');
$gymRows = rows("SELECT b.branch_name AS branch, $cols FROM gym_sentiment f JOIN members m ON m.member_id = f.member_id JOIN users u ON u.user_id = m.user_id
                 JOIN branches b ON b.branch_id = u.branch_id WHERE f.is_demo = 1 GROUP BY b.branch_id ORDER BY b.branch_id");
tbl($gymRows);
out('    Trainers:');
$trRows = rows("SELECT CONCAT(u.first_name, ' ', u.last_name) AS trainer, $cols, CONCAT(ROUND(100 * AVG(f.would_recommend), 0), '%') AS recommend
                FROM session_ratings f JOIN trainers t ON t.trainer_id = f.trainer_id JOIN users u ON u.user_id = t.user_id
                WHERE f.is_demo = 1 GROUP BY t.trainer_id ORDER BY AVG(f.rating) DESC");
tbl($trRows);
foreach (['gym_sentiment' => 'Gym', 'session_ratings' => 'Trainers'] as $tbl => $label) {
    $o = rows("SELECT COUNT(*) n, SUM(rating >= 4) p, SUM(rating = 3) u, SUM(rating <= 2) g FROM $tbl WHERE is_demo = 1")[0];
    $pp = 100 * $o['p'] / max(1, $o['n']); $pu = 100 * $o['u'] / max(1, $o['n']); $pg = 100 * $o['g'] / max(1, $o['n']);
    check("$label overall ≈ 60–65% positive / 20% neutral / 15–20% negative", $pp >= 59 && $pp <= 66 && $pu >= 17 && $pu <= 23 && $pg >= 14 && $pg <= 21,
          sprintf('%d ratings: %.1f%% / %.1f%% / %.1f%%', $o['n'], $pp, $pu, $pg));
}
// no two trainers (or branches) share the same star distribution
$spread = fn($rs) => count(array_unique(array_map(fn($r) => $r['5★'] . '/' . $r['4★'] . '/' . $r['3★'] . '/' . $r['2★'] . '/' . $r['1★'], $rs))) === count($rs);
check('Distributions vary per trainer and per branch', $spread($gymRows) && $spread($trRows));
$mismatch = (int)scalar("SELECT COUNT(*) FROM gym_sentiment f WHERE f.is_demo = 1 AND (f.sentiment_label IS NULL OR f.sentiment_label <> CASE WHEN f.rating >= 4 THEN 'Positive' WHEN f.rating = 3 THEN 'Neutral' ELSE 'Negative' END)")
          + (int)scalar("SELECT COUNT(*) FROM session_ratings f WHERE f.is_demo = 1 AND (f.sentiment_label IS NULL OR f.sentiment_label <> CASE WHEN f.rating >= 4 THEN 'Positive' WHEN f.rating = 3 THEN 'Neutral' ELSE 'Negative' END)");
$unscored = (int)scalar("SELECT COUNT(*) FROM gym_sentiment WHERE is_demo = 1 AND sentiment_run_at IS NULL") + (int)scalar("SELECT COUNT(*) FROM session_ratings WHERE is_demo = 1 AND sentiment_run_at IS NULL");
check('Sentiment (scored by the app\'s ML engine) matches the stars on every rating', $mismatch === 0 && $unscored === 0, "$mismatch mismatches, $unscored not scored by the engine");
$dupText = (int)scalar("SELECT COUNT(*) FROM (SELECT LOWER(TRIM(TRAILING '!' FROM TRIM(TRAILING '.' FROM TRIM(feedback)))) AS t
                        FROM (SELECT feedback FROM gym_sentiment WHERE is_demo = 1 UNION ALL SELECT feedback FROM session_ratings WHERE is_demo = 1) a
                        GROUP BY t HAVING COUNT(*) > 1) d");
$noText = (int)scalar("SELECT COUNT(*) FROM gym_sentiment WHERE is_demo = 1 AND (feedback IS NULL OR feedback = '')") + (int)scalar("SELECT COUNT(*) FROM session_ratings WHERE is_demo = 1 AND (feedback IS NULL OR feedback = '')");
$taglish = (int)scalar("SELECT COUNT(*) FROM (SELECT feedback FROM gym_sentiment WHERE is_demo = 1 UNION ALL SELECT feedback FROM session_ratings WHERE is_demo = 1) a
                        WHERE feedback REGEXP '[[:<:]](ang|ng|sa|yung|na|naman|lang|po|sobrang|hindi|sana|mag|ako|siya|kahit|pag)[[:>:]]'");
$allTexts = (int)scalar("SELECT (SELECT COUNT(*) FROM gym_sentiment WHERE is_demo = 1) + (SELECT COUNT(*) FROM session_ratings WHERE is_demo = 1)");
check('Every rating has review text, no duplicate texts (ignoring case/end punctuation), English + Taglish mix', $dupText === 0 && $noText === 0 && $taglish > 0,
      "$dupText duplicated texts, $noText empty; " . pct($taglish, $allTexts) . ' contain Taglish');
$sus = (int)scalar("SELECT COUNT(*) FROM gym_sentiment WHERE is_demo = 1 AND is_suspicious = 1") + (int)scalar("SELECT COUNT(*) FROM session_ratings WHERE is_demo = 1 AND is_suspicious = 1");
out("    flagged by the app's suspicious-feedback check: $sus");
out('    sample reviews:');
foreach (rows("(SELECT 'gym' AS kind, rating, sentiment_label AS label, feedback FROM gym_sentiment WHERE is_demo = 1 ORDER BY RAND(7) LIMIT 4)
               UNION ALL (SELECT 'trainer', rating, sentiment_label, feedback FROM session_ratings WHERE is_demo = 1 ORDER BY RAND(9) LIMIT 4)") as $x) {
    out(sprintf('      %-7s %d★ %-8s %s', $x['kind'], $x['rating'], $x['label'], $x['feedback']));
}

// ═════════════════════════════════════════════════════════════
section('12. Logins');
$users = rows("SELECT u.email, u.password_hash, u.is_active FROM users u WHERE u.is_demo = 1 AND u.role_id = 3
               UNION ALL (SELECT u.email, u.password_hash, u.is_active FROM users u WHERE u.is_demo = 1 AND u.role_id = 4 ORDER BY RAND(11) LIMIT 25)");
$fail = array_filter($users, fn($u) => !password_verify(DEMO_PASSWORD, $u['password_hash']) || !(int)$u['is_active'] || !str_starts_with($u['password_hash'], '$2y$'));
check('Demo password works (bcrypt, same as sign-up) for all trainers + 25 random members', !$fail, count($users) . ' accounts checked');

// ═════════════════════════════════════════════════════════════
$passed = count(array_filter($RESULTS, fn($r) => $r[1]));
out(sprintf("\n%s  %d/%d checks passed", $passed === count($RESULTS) ? 'ALL GOOD' : 'FAILURES', $passed, count($RESULTS)));
foreach ($RESULTS as [$n, $ok]) if (!$ok) out("  FAIL: $n");
exit($passed === count($RESULTS) ? 0 : 1);
