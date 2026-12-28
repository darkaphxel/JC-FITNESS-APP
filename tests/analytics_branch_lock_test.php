<?php
// ============================================================
// BA Analytics branch-lock test (CLI only; talks to the running site over HTTP)
//
//   php tests/analytics_branch_lock_test.php [base_url]
//   default base_url: http://localhost/JC
//
// Logs in with the demo accounts (login.php demo panel) and checks:
//   1. A BA request carrying ANOTHER branch's id (GET and POST) returns only
//      the BA's own branch — every BA tab, and the CSV export of every tab.
//   2. BA numbers for branch X = PM numbers filtered to branch X (every tab
//      both pages share). Satisfaction moved to Feedback & Ratings (2026-10-01):
//      the old tab falls back to Revenue, and the BA Gym / Trainer Sentiment
//      pages get the same branch-lock check.
//   3. Logged-out, PM, trainer and member users can't reach the BA analytics
//      page or its export (redirect, no analytics content).
// Read-only: only GET/POST to pages that don't write. Exit code 1 on any FAIL.
// ============================================================

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$BASE = rtrim($argv[1] ?? 'http://localhost/JC', '/');
$ACCOUNTS = [
    'ba'      => ['supervisor.main@jcfitness.com', 'TestPass123!'],
    'pm'      => ['manager@jcfitness.com', 'password'],
    'trainer' => ['trainer.joyce@jcfitness.com', 'password'],
    'member'  => ['daphxel@gmail.com', 'JCFitness@123'],
];
$OTHER_BRANCH = 2;   // the BA under test is branch 1 (Main); every request injects branch 2

$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
ob_start();
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/analytics_functions.php';
ob_end_clean();

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results;
    $results[] = [$name, $ok];
    printf("[%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? " — $detail" : '');
}

function http(string $url, ?string $jar, array $post = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => false, CURLOPT_TIMEOUT => 60]);
    if ($jar) { curl_setopt($ch, CURLOPT_COOKIEJAR, $jar); curl_setopt($ch, CURLOPT_COOKIEFILE, $jar); }
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $body = curl_exec($ch);
    $info = curl_getinfo($ch);
    curl_close($ch);
    return ['code' => (int)$info['http_code'], 'body' => (string)$body, 'location' => (string)($info['redirect_url'] ?? '')];
}

function login(string $who): string {
    global $BASE, $ACCOUNTS;
    $jar = tempnam(sys_get_temp_dir(), 'jcjar');
    $page = http("$BASE/login.php", $jar);
    if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) { fwrite(STDERR, "No CSRF token on login page\n"); exit(1); }
    [$email, $pass] = $ACCOUNTS[$who];
    http("$BASE/login.php", $jar, ['csrf_token' => $m[1], 'form_type' => 'login', 'email' => $email, 'password' => $pass]);
    return $jar;
}

/** CSV rows minus the title row and the Generated timestamp (they legitimately differ). */
function csvData(string $csv): array {
    $rows = array_map('str_getcsv', preg_split('/\r?\n/', trim(preg_replace('/^\xEF\xBB\xBF/', '', $csv))));
    return array_values(array_filter(array_slice($rows, 1), fn($r) => ($r[0] ?? '') !== 'Generated'));
}
function kpis(string $html): array { preg_match_all('/class="jc-stat-value">([^<]*)</', $html, $m); return $m[1]; }
function filterLine(string $html): string { return preg_match('/id="anFilterLine">([^<]*)</', $html, $m) ? html_entity_decode($m[1]) : ''; }

$own   = rptBranchName(1);
$other = rptBranchName($OTHER_BRANCH);
$baTabs = ['revenue', 'members', 'attendance', 'trainers'];
$shared = ['revenue', 'members', 'attendance', 'trainers'];
$q = fn(array $p) => http_build_query($p + ['range' => 'last_3', 'compare' => 'previous']);
// the export defaults to an Excel workbook; format=csv is the same numbers as plain CSV (what this test compares)
$qx = fn(array $p) => $q($p + ['format' => 'csv']);

// ── 1. Branch lock: every tab + export, with another branch injected ──
$ba = login('ba');
$probe = http("$BASE/brand_ambassador/analytics.php?tab=revenue", $ba);
check('BA login reaches BA analytics', $probe['code'] === 200 && strpos($probe['body'], 'id="anRoot"') !== false, "HTTP {$probe['code']}");

foreach ($baTabs as $tab) {
    $clean  = http("$BASE/brand_ambassador/analytics.php?" . $q(['tab' => $tab]), $ba);
    $forged = http("$BASE/brand_ambassador/analytics.php?" . $q(['tab' => $tab, 'branch_id' => $OTHER_BRANCH]), $ba);
    $posted = http("$BASE/brand_ambassador/analytics.php?" . $q(['tab' => $tab]), $ba, ['branch_id' => $OTHER_BRANCH]);
    $fl = filterLine($forged['body']);
    check("lock: $tab page with branch_id=$OTHER_BRANCH (GET) shows own branch only",
          $forged['code'] === 200 && strpos($fl, $own) === 0 && strpos($fl, $other) === false && kpis($forged['body']) === kpis($clean['body']),
          "filter line: $fl");
    check("lock: $tab page with branch_id=$OTHER_BRANCH (POST) shows own branch only",
          $posted['code'] === 200 && strpos(filterLine($posted['body']), $own) === 0 && kpis($posted['body']) === kpis($clean['body']));
    check("lock: $tab page has no branch selector and no Branches tab",
          strpos($forged['body'], 'id="anBranch"') === false && strpos($forged['body'], 'Branch Comparison') === false && !preg_match('/tab=branches/', $forged['body']));

    $eClean  = http("$BASE/brand_ambassador/analytics_export.php?" . $qx(['tab' => $tab]), $ba);
    $eForged = http("$BASE/brand_ambassador/analytics_export.php?" . $qx(['tab' => $tab, 'branch_id' => $OTHER_BRANCH]), $ba);
    $ePosted = http("$BASE/brand_ambassador/analytics_export.php?" . $qx(['tab' => $tab]), $ba, ['branch_id' => $OTHER_BRANCH]);
    $rows = csvData($eForged['body']);
    check("lock: $tab CSV export with branch_id=$OTHER_BRANCH (GET+POST) = own-branch export",
          $eForged['code'] === 200 && strpos($rows[0][1] ?? '', $own) === 0 && csvData($eForged['body']) === csvData($eClean['body']) && csvData($ePosted['body']) === csvData($eClean['body']),
          'Filters row: ' . ($rows[0][1] ?? '?'));
}
$br = http("$BASE/brand_ambassador/analytics.php?" . $q(['tab' => 'branches', 'branch_id' => $OTHER_BRANCH]), $ba);
check('lock: tab=branches is not available to BA (falls back to Revenue)', strpos($br['body'], 'Branch comparison') === false && strpos($br['body'], 'Monthly revenue') !== false);
$bre = http("$BASE/brand_ambassador/analytics_export.php?" . $qx(['tab' => 'branches']), $ba);
check('lock: branches CSV is not available to BA', strpos($bre['body'], 'Branch Comparison') === false);

// ── 2. BA numbers for branch X = PM numbers filtered to branch X ──
$pm = login('pm');
foreach ($shared as $tab) {
    $baCsv = csvData(http("$BASE/brand_ambassador/analytics_export.php?" . $qx(['tab' => $tab]), $ba)['body']);
    $pmCsv = csvData(http("$BASE/project_manager/analytics_export.php?" . $qx(['tab' => $tab, 'branch_id' => 1]), $pm)['body']);
    check("BA = PM(branch 1): $tab CSV (KPIs + every section)", $baCsv !== [] && $baCsv === $pmCsv, count($baCsv) . ' rows compared');
    $baHtml = http("$BASE/brand_ambassador/analytics.php?" . $q(['tab' => $tab]), $ba)['body'];
    $pmHtml = http("$BASE/project_manager/analytics.php?" . $q(['tab' => $tab, 'branch_id' => 1]), $pm)['body'];
    check("BA = PM(branch 1): $tab page KPI strip", kpis($baHtml) === kpis($pmHtml), implode(' | ', array_slice(kpis($baHtml), 0, 5)));
}
// Satisfaction moved to Feedback & Ratings: the old tab falls back to Revenue …
$sat = http("$BASE/brand_ambassador/analytics.php?" . $q(['tab' => 'satisfaction']), $ba);
check('tab=satisfaction is gone from BA analytics (falls back to Revenue)', $sat['code'] === 200 && strpos($sat['body'], 'Monthly revenue') !== false);
// … and the BA sentiment pages are locked to the session branch like every other BA page
foreach (['gym_sentiment.php', 'trainer_sentiment.php'] as $pg) {
    $clean  = http("$BASE/brand_ambassador/$pg?range=last_3", $ba);
    $forged = http("$BASE/brand_ambassador/$pg?range=last_3&branch_id=$OTHER_BRANCH", $ba);
    $sub = preg_match('/data-jc-part="sub">([^<]*)</', $forged['body'], $mm) ? html_entity_decode($mm[1]) : '';
    check("lock: $pg with branch_id=$OTHER_BRANCH shows own branch only",
          $forged['code'] === 200 && strpos($sub, $own) === 0 && strpos($sub, $other) === false && kpis($forged['body']) === kpis($clean['body']),
          "sub: $sub");
}

// ── 3. Non-BA and logged-out users are refused ──
$users = ['logged-out' => null, 'pm' => $pm, 'trainer' => login('trainer'), 'member' => login('member')];
foreach ($users as $who => $jar) {
    foreach (['analytics.php?tab=revenue', 'analytics_export.php?tab=revenue'] as $ep) {
        $r = http("$BASE/brand_ambassador/$ep", $jar);
        $leak = strpos($r['body'], 'anRoot') !== false || strpos($r['body'], 'KPIs') !== false || stripos($r['body'], 'Revenue') !== false;
        check("access: $who → brand_ambassador/$ep refused", $r['code'] >= 300 && $r['code'] < 400 && !$leak, "HTTP {$r['code']} → " . ($r['location'] ?: '-'));
    }
}
$r = http("$BASE/project_manager/analytics_export.php?tab=revenue", $ba);
check('access: BA → project_manager/analytics_export.php refused', $r['code'] >= 300 && $r['code'] < 400 && stripos($r['body'], 'KPIs') === false, "HTTP {$r['code']}");
$r = http("$BASE/tests/analytics_branch_lock_test.php", null);
check('tests/ folder is not web-accessible', $r['code'] === 403, "HTTP {$r['code']}");

$fails = count(array_filter($results, fn($x) => !$x[1]));
printf("\n%d checks, %d passed, %d failed\n", count($results), count($results) - $fails, $fails);
exit($fails ? 1 : 0);
