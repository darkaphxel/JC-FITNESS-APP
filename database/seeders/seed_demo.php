<?php
// ============================================================
// JC Fitness — demo data seeder (capstone evaluation)
//
//   C:\xampp\php\php.exe database\seeders\seed_demo.php            full run
//   C:\xampp\php\php.exe database\seeders\seed_demo.php --dry-run  simulate + print stats, write nothing
//   options: --skip-backup   (not recommended)
//
// What it does, in order:
//   1. backs up the database (backups/pre_seed_*.sql) and uploads/documents
//   2. adds is_demo columns, removes any earlier demo data (rows + files)
//   3. cleans the pre-demo data: keeps the PM, the BAs, the member "Dark Aphxel"
//      (dark.aphxel@gmail.com) with all of its data, and all config/content
//   4. creates 10 trainers and 1,000 members with full histories: registration
//      (PARQ, T&C, guardian), contract PDFs from the app's template, payments
//      (cashless, one plan period each, proofs), attendance, trainer sessions,
//      gym + trainer ratings scored by the app's sentiment engine, notifications,
//      workout programs (buildWorkoutProgramFromTemplate), then the app's own
//      expiry procedure and cache rebuilds
// No email or SMS is sent: the seeder never calls the mailer, and every
// notification row it writes is already Read/Sent.
// Same seed → same data. Safe to re-run.
// ============================================================

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/demo_data.php';
require __DIR__ . '/lib/demo_reviews.php';
require __DIR__ . '/lib/demo_cleanup.php';
require_once JC_ROOT . '/includes/registration_rules.php';     // jcAgeOn(), JC_PARQ_FORM_VERSION
require_once JC_ROOT . '/includes/feedback_suspicion.php';

$OPT    = getopt('', ['dry-run', 'skip-backup']);
$DRY    = isset($OPT['dry-run']);
$NOW    = time();
$TODAY  = date('Y-m-d', $NOW);
$NOWDT  = date('Y-m-d H:i:s', $NOW);

out('JC Fitness demo seeder' . ($DRY ? ' — DRY RUN (nothing is written)' : ''));
out("Today: $NOWDT  ·  seed " . DEMO_SEED);

// ── Reference data (read only) ───────────────────────────────
$ROLE = array_column(rows("SELECT role_id, role_name FROM roles"), 'role_id', 'role_name');
$PM_ID = (int)scalar("SELECT MIN(user_id) FROM users WHERE role_id = ? AND is_active = 1", [$ROLE['project_manager']]);
$BRANCHES = rows("SELECT branch_id, branch_code, branch_name FROM branches WHERE is_active = 1 ORDER BY branch_id");
$BA = [];
foreach (rows("SELECT user_id, branch_id FROM users WHERE role_id = ? AND is_active = 1 ORDER BY user_id", [$ROLE['brand_ambassador']]) as $b) {
    $BA[(int)$b['branch_id']] ??= (int)$b['user_id'];
}
foreach ($BRANCHES as $b) $BA[(int)$b['branch_id']] ??= $PM_ID;
$KEEP = rows("SELECT m.member_id, m.user_id FROM members m JOIN users u ON u.user_id = m.user_id WHERE u.email = ?", [KEEP_MEMBER_EMAIL]);
$KEEP_IDS = array_map('intval', array_column($KEEP, 'member_id'));
$TERMS = jcActiveTermsVersion();
if (!$TERMS || empty($TERMS['items'])) throw new RuntimeException('No active Terms & Conditions version with items.');

$PLANS = [];
foreach (rows("SELECT mp.plan_id, mp.plan_name, mp.price, mp.duration_months, mp.features,
                      COALESCE(MAX(pc.is_promo), 0) AS is_promo
               FROM membership_plans mp LEFT JOIN payment_configurations pc ON pc.linked_plan_id = mp.plan_id
               WHERE mp.is_active = 1 GROUP BY mp.plan_id") as $p) {
    $f = json_decode($p['features'] ?? '{}', true) ?: [];
    $prem = (int)($f['trainer_sessions'] ?? 0) > 0;
    $key = $p['is_promo'] ? 'SS' : ($prem ? 'P' : 'B') . ((int)$p['duration_months'] >= 3 ? 'Q' : 'M');
    $PLANS[$key] = ['plan_id' => (int)$p['plan_id'], 'name' => html_entity_decode($p['plan_name']), 'price' => (float)$p['price'],
                    'months' => (int)$p['duration_months'], 'premium' => $prem, 'credits' => (int)($f['trainer_sessions'] ?? 0), 'key' => $key];
}
foreach (['BM', 'BQ', 'PM', 'PQ'] as $k) if (!isset($PLANS[$k])) throw new RuntimeException("Plan $k not found");
$OFFER_FROM = '2026-08-01';   // the special offer (Summer Special) has been on sale since its plan was created
$MATRIX = [];
foreach (rows("SELECT fitness_goal, required_specialization FROM goal_specialization_matrix") as $g) $MATRIX[$g['fitness_goal']][] = $g['required_specialization'];
$TRAINERS = ddTrainers();
out(sprintf('Branches: %s · BAs: %s · PM: %d · kept member(s): %s · T&C v%d',
    implode(', ', array_column($BRANCHES, 'branch_name')), json_encode($BA), $PM_ID, json_encode($KEEP_IDS), $TERMS['version_id']));

// ═════════════════════════════════════════════════════════════
// SIMULATION (pure PHP — nothing touches the DB until it's done)
// ═════════════════════════════════════════════════════════════
step('Simulating 1,000 members');
$M = simulateMembers();
printSimStats($M);
if ($DRY) { out("\nDry run finished."); exit(0); }

// ═════════════════════════════════════════════════════════════
// WRITE PHASE
// ═════════════════════════════════════════════════════════════
if (!isset($OPT['skip-backup'])) { step('Backup'); demoBackup(); }
step('Schema: is_demo columns');            demoEnsureColumns();
step('Removing earlier demo data');         demoPrintCounts(demoRemove(true));
step('Cleanup A: members other than Dark Aphxel'); demoPrintCounts(demoLegacyCleanupMembers($KEEP_IDS));
step('Trainers (10)');                      $T = upsertTrainers();
step('Cleanup B: previous trainers (Dark Aphxel re-pointed)'); demoPrintCounts(demoLegacyCleanupTrainers($KEEP_IDS, $T));
step('Cleanup C: logs, tokens, queues, sessions'); demoPrintCounts(demoLegacyCleanupMisc($KEEP_IDS));
finalizeTrainerCodes($T);
step('Cleanup D: orphaned files');          demoPrintCounts(demoSweepOrphanFiles());

$MAILQ0 = (int)scalar("SELECT COALESCE(MAX(email_id), 0) FROM email_queue");
step('Members, accounts, registration records, payments'); insertMembers($M, $T);
step('Payment proofs (storage/proofs)');    writeProofs($M);
step('Registration documents (contract PDFs)'); writeContractPdfs($M, $T);
step('Attendance');                          insertAttendance($M);
step('Trainer sessions');                    $S = insertSessions($M, $T);
step('Ratings + sentiment (gym and trainers)'); insertRatings($M, $T, $S);
step('Notifications');                       insertNotifications($M, $T, $S);
step('Workout programs (buildWorkoutProgramFromTemplate)'); generatePrograms($M);
step('Membership status (auto_expire_memberships)'); db()->exec("CALL auto_expire_memberships()");
step('Homepage testimonials re-linked');     relinkTestimonials($T);
step('Caches: trainer ratings, capacity, feedback summaries'); rebuildCaches($T);
$mailed = (int)scalar("SELECT COUNT(*) FROM email_queue WHERE email_id > ?", [$MAILQ0]);
step('Done');
out("  email_queue rows added during seeding: $mailed");
out('  Next: php database\\seeders\\verify_demo.php');

// ═════════════════════════════════════════════════════════════
// Simulation
// ═════════════════════════════════════════════════════════════

function simulateMembers(): array {
    global $NOW, $TODAY, $BRANCHES, $PLANS, $OFFER_FROM, $TRAINERS, $MATRIX;
    // Join dates: Jan 2023 → today, growing over time, January and June spikes
    $season = [1 => 1.75, 2 => 1.15, 3 => 1.0, 4 => 1.0, 5 => 1.05, 6 => 1.55, 7 => 1.1, 8 => 0.95, 9 => 0.95, 10 => 0.95, 11 => 0.9, 12 => 0.72];
    $months = []; $d = new DateTime(DEMO_HISTORY_START); $i = 0;
    while ($d->format('Y-m') <= date('Y-m', $NOW)) {
        $w = (1 + 0.055 * $i) * $season[(int)$d->format('n')];
        if ($d->format('Y-m') === date('Y-m', $NOW)) $w *= ((int)date('j', $NOW) - 0.5) / (int)$d->format('t');
        $months[$d->format('Y-m')] = $w; $d->modify('+1 month'); $i++;
    }
    $r = rng('join');
    $hourW = [6 => 2, 7 => 5, 8 => 6, 9 => 5, 10 => 4, 11 => 4, 12 => 5, 13 => 4, 14 => 3, 15 => 3, 16 => 4, 17 => 6, 18 => 8, 19 => 9, 20 => 7, 21 => 3];
    // Sign-ups per month = expected share of 1,000 (largest remainder), so the trend and the spikes aren't lost in noise
    $sum = array_sum($months); $alloc = []; $rem = [];
    foreach ($months as $ym => $w) { $x = $w / $sum * DEMO_MEMBER_COUNT; $alloc[$ym] = (int)floor($x); $rem[$ym] = $x - floor($x); }
    arsort($rem);
    foreach (array_slice(array_keys($rem), 0, DEMO_MEMBER_COUNT - array_sum($alloc)) as $ym) $alloc[$ym]++;
    $joins = [];
    foreach ($alloc as $ym => $cnt) {
        for ($k = 0; $k < $cnt; $k++) {
            do {
                $dim = $ym === date('Y-m', $NOW) ? (int)date('j', $NOW) : (int)date('t', strtotime("$ym-01"));
                $date = sprintf('%s-%02d', $ym, rint($r, 1, $dim));
                $ts = strtotime(sprintf('%s %02d:%02d:%02d', $date, wpick($r, $hourW), rint($r, 0, 59), rint($r, 0, 59)));
            } while ($date > $TODAY || $ts > $NOW - 3 * 3600);
            $joins[] = $ts;
        }
    }
    sort($joins);

    $emails = []; $phones = []; $usernames = [];
    $branchW = []; foreach ($BRANCHES as $bi => $b) $branchW[(int)$b['branch_id']] = $bi === 0 ? 58 : 42 / max(1, count($BRANCHES) - 1);
    $out = [];
    foreach ($joins as $idx => $signTs) {
        $id = DEMO_FIRST_MEMBER_ID + $idx;
        $r = rng('person', $id);
        $m = ['idx' => $idx, 'member_id' => $id, 'user_id' => DEMO_FIRST_USER_ID + $idx, 'signup_ts' => $signTs];
        $m['branch'] = (int)wpick($r, $branchW);
        $m['gender'] = chance($r, 0.52) ? 'Male' : 'Female';
        $m['first'] = pick($r, $m['gender'] === 'Male' ? DD_MALE : DD_FEMALE);
        $m['last'] = pick($r, DD_LAST);
        $joinDate = date('Y-m-d', $signTs);
        // Age 16–60 today, at least 14 when they signed up
        do {
            $band = wpick($r, ['16-17' => 3, '18-21' => 14, '22-25' => 20, '26-30' => 21, '31-35' => 15, '36-40' => 10, '41-45' => 7, '46-50' => 5, '51-55' => 3, '56-60' => 2]);
            [$lo, $hi] = array_map('intval', explode('-', $band));
            $age = rint($r, $lo, $hi);
            $bd = date('Y-m-d', strtotime($TODAY . " -$age years -" . rint($r, 0, 364) . ' days'));
            $ageAtJoin = jcAgeOn($bd, $joinDate);
        } while ($ageAtJoin < 14 || jcAgeOn($bd, $TODAY) > 60 || jcAgeOn($bd, $TODAY) < 16);
        $m['birthdate'] = $bd; $m['age_join'] = $ageAtJoin; $m['age'] = jcAgeOn($bd, $TODAY);

        // Email / username / phone (unique)
        $fa = ddAscii($m['first']); $la = ddAscii($m['last']); $yy = substr($bd, 2, 2);
        $tries = 0;
        do {
            $local = match (wpick($r, ['dot' => 30, 'yy' => 22, 'init' => 14, 'under' => 10, 'num' => 24])) {
                'dot' => "$fa.$la", 'yy' => "$fa$la$yy", 'init' => substr($fa, 0, 1) . $la, 'under' => "{$fa}_{$la}",
                default => "$fa.$la" . rint($r, 1, 999),
            };
            if ($tries++ > 2) $local .= rint($r, 10, 99);
        } while (isset($emails[$local]));
        $emails[$local] = true;
        $m['email'] = $local . '@' . DEMO_EMAIL_DOMAIN;
        $base = strtolower(preg_replace('/[^a-z0-9]/i', '', $fa . '.' . $la));   // Auth::generateUsername()
        $u = $base; $n = 1; while (isset($usernames[$u])) $u = $base . $n++;
        $usernames[$u] = true; $m['username'] = $u;
        do { $ph = pick($r, DD_MOBILE_PREFIX) . sprintf('%07d', rint($r, 0, 9999999)); } while (isset($phones[$ph]));
        $phones[$ph] = true; $m['phone'] = $ph;

        // Address
        $city = wpick($r, array_map(fn($c) => $c[0], DD_CITIES));
        [, $zip, $brgys] = DD_CITIES[$city];
        $cityLabel = in_array($city, ['Dasmariñas', 'Imus', 'Bacoor', 'General Trias', 'Trece Martires'], true) && chance($r, 0.5) ? "$city City" : $city;
        $brgy = pick($r, $brgys);
        $m['address'] = match (wpick($r, ['subd' => 55, 'street' => 30, 'phase' => 15])) {
            'subd'   => sprintf('Blk %d Lot %d, %s, Brgy. %s, %s, Cavite %s', rint($r, 1, 45), rint($r, 1, 32), pick($r, DD_SUBDIVISIONS), $brgy, $cityLabel, $zip),
            'street' => sprintf('%d %s, Brgy. %s, %s, Cavite', rint($r, 3, 2899), pick($r, DD_STREETS), $brgy, $cityLabel),
            default  => sprintf('Phase %d, Blk %d Lot %d, %s, %s, %s, Cavite', rint($r, 1, 6), rint($r, 1, 40), rint($r, 1, 28), pick($r, DD_SUBDIVISIONS), $brgy, $cityLabel),
        };

        // Emergency contact (+ guardian for 14–17 at sign-up)
        $a = $m['age_join'];
        $rel = wpick($r, $a < 25 ? ['Parent' => 65, 'Sibling' => 20, 'Friend' => 10, 'Other' => 5]
                    : ($a <= 40 ? ['Spouse' => 35, 'Parent' => 30, 'Sibling' => 22, 'Friend' => 9, 'Other' => 4]
                                : ['Spouse' => 55, 'Child' => 20, 'Sibling' => 15, 'Friend' => 6, 'Other' => 4]));
        $relFemale = $rel === 'Spouse' ? $m['gender'] === 'Male' : chance($r, $rel === 'Parent' ? 0.6 : 0.5);
        $relFirst = pick($r, $relFemale ? DD_FEMALE : DD_MALE);
        $relLast = in_array($rel, ['Parent', 'Sibling', 'Child', 'Spouse'], true) ? $m['last'] : pick($r, DD_LAST);
        $m['em_rel'] = $rel; $m['em_name'] = "$relFirst $relLast";
        do { $eph = pick($r, DD_MOBILE_PREFIX) . sprintf('%07d', rint($r, 0, 9999999)); } while ($eph === $ph);
        $m['em_phone'] = $eph;
        $m['guardian'] = null;
        if ($a < 18) {
            $gName = $rel === 'Parent' ? $m['em_name'] : pick($r, DD_FEMALE) . ' ' . $m['last'];
            $m['guardian'] = ['name' => $gName, 'phone' => $rel === 'Parent' ? $eph : pick($r, DD_MOBILE_PREFIX) . sprintf('%07d', rint($r, 0, 9999999))];
            if ($rel !== 'Parent') { $m['em_rel'] = 'Parent'; $m['em_name'] = $gName; $m['em_phone'] = $m['guardian']['phone']; }
        }

        // Body + goals (goals limited to the five a workout program can be built for)
        $male = $m['gender'] === 'Male';
        $h = round(rnorm($r, $male ? 168 : 157, $male ? 6 : 5.5, $male ? 155 : 145, $male ? 188 : 175) * 2) / 2;
        $bmi = rnorm($r, $male ? 25 : 23.5, 3.2, 17.5, 34);
        $m['height'] = $h; $m['weight'] = round($bmi * ($h / 100) ** 2, 1);
        $m['goal'] = wpick($r, ['weight_loss' => 32 + ($bmi > 26 ? 15 : 0), 'muscle_gain' => $male ? 34 : 18, 'toning' => $male ? 6 : 26, 'strength' => $male ? 16 : 8, 'endurance' => 12]);
        $m['level'] = wpick($r, ['beginner' => 55, 'intermediate' => 35, 'advanced' => 10]);
        $m['exp'] = ucfirst($m['level']);
        $m['wdays'] = (int)wpick($r, [2 => 10, 3 => 34, 4 => 28, 5 => 20, 6 => 8]);
        $m['wtime'] = (int)wpick($r, [45 => 14, 60 => 50, 75 => 16, 90 => 16, 120 => 4]);
        $m['pref_time'] = wpick($r, ['' => 8, 'Morning (6AM-9AM)' => 22, 'Mid-Morning (9AM-12PM)' => 8, 'Afternoon (12PM-3PM)' => 6,
                                     'Late Afternoon (3PM-6PM)' => 14, 'Evening (6PM-9PM)' => 34, 'Late Evening (9PM-12AM)' => 8]);
        $yr = (int)date('Y', $signTs);
        $src = wpick($r, ['Facebook' => 30, 'Friend/Referral' => 21, 'Walk-in' => 14, 'TikTok' => 4 + 5 * ($yr - 2023), 'Instagram' => 8, 'Google/Search' => 10, 'Other' => 5]);
        $m['ref'] = $src; $m['ref_other'] = $src === 'Other' && chance($r, 0.8) ? pick($r, DD_OTHER_SOURCES) : null;

        // PARQ: mostly No, a realistic minority with at least one Yes
        $parq = array_fill(1, 7, 0);
        if (chance($r, 0.12)) { $parq[(int)wpick($r, DD_PARQ_YES_WEIGHT)] = 1; if (chance($r, 0.2)) $parq[(int)wpick($r, DD_PARQ_YES_WEIGHT)] = 1; }
        $m['parq'] = $parq;
        $m['health'] = '';
        if (array_sum($parq) && chance($r, 0.75)) { $q = array_search(1, $parq, true); $m['health'] = pick($r, DD_HEALTH_NOTES[$q]); }
        $m['ip'] = pick($r, DD_IP_PREFIX) . '.' . rint($r, 1, 254) . '.' . rint($r, 1, 254);

        // Approval: minutes to a few hours after sign-up, same day, before the BA's 11 PM cut-off
        $appr = $signTs + 60 * (int)wpick($r, [rint($r, 5, 30) => 35, rint($r, 31, 90) => 30, rint($r, 91, 240) => 35]);
        $dayEnd = strtotime(date('Y-m-d', $signTs) . ' 22:59:00');
        $appr = min($appr, $dayEnd, $NOW - 600);
        if ($appr < $signTs + 300) $appr = $signTs + 300;
        $m['approve_ts'] = $appr + rint($r, 0, 59);
        $m['rfid'] = 'RFID' . $m['approve_ts'] . rint($r, 100, 999);

        // Tier, first plan, payment habits, behaviour
        $prem = chance($r, in_array($m['goal'], ['muscle_gain', 'strength'], true) ? 0.42 : 0.30);
        $joinD = date('Y-m-d', $signTs);
        if ($prem) {
            $first = isset($PLANS['SS']) && $joinD >= $OFFER_FROM && chance($r, 0.35) ? 'SS' : (chance($r, 0.66) ? 'PM' : 'PQ');
        } else {
            $first = chance($r, 0.68) ? 'BM' : 'BQ';
        }
        $m['type'] = wpick($r, ['loyal' => 52, 'regular' => 32, 'flaky' => 16]);
        $m['engage'] = ['loyal' => rnorm($r, 0.78, 0.12, 0.45, 1.0), 'regular' => rnorm($r, 0.58, 0.14, 0.3, 0.9), 'flaky' => rnorm($r, 0.38, 0.12, 0.15, 0.7)][$m['type']];
        $m['session_use'] = rnorm($r, 0.82, 0.15, 0.4, 1.0);
        $m['gym_rate_p'] = chance($r, 0.40) ? rnorm($r, 0.13, 0.08, 0.02, 0.40) : 0.0;
        $m['tr_rate_p'] = chance($r, 0.75) ? rnorm($r, 0.30, 0.15, 0.05, 0.75) : 0.0;
        $m['writes'] = wpick($r, ['en' => 45, 'mix' => 55]);

        simHistory($m, $first, rng('hist', $id));
        $out[] = $m;
    }
    assignTrainers($out);
    return $out;
}

/** Periods + payments: every payment buys one plan period at the plan's price. */
function simHistory(array &$m, string $firstKey, \Random\Randomizer $r): void {
    global $PLANS, $TODAY, $NOW;
    $mt = $m['type'];
    $pStop = ['loyal' => 0.006, 'regular' => 0.025, 'flaky' => 0.08][$mt];
    $pGap  = ['loyal' => 0.04,  'regular' => 0.12,  'flaky' => 0.25][$mt];
    $start = date('Y-m-d', $m['signup_ts']);
    $key = $firstKey; $periods = []; $n = 0; $channel = 'signup';
    while (true) {
        $p = $PLANS[$key];
        $end = date('Y-m-d', strtotime("+{$p['months']} months", strtotime($start)));
        $periods[] = ['start' => $start, 'end' => $end, 'plan' => $key, 'n' => $n, 'channel' => $channel];
        if ($end >= $TODAY) break;                         // still running today
        $stop = $pStop * ($p['months'] >= 3 ? 2.0 : 1.0) + ($n === 0 ? 0.05 : 0.0);
        if (chance($r, $stop)) break;                      // stopped coming
        $next = $end;
        if (chance($r, $pGap)) {
            $gap = (int)wpick($r, [rint($r, 3, 14) => 40, rint($r, 15, 45) => 35, rint($r, 46, 120) => 20, rint($r, 121, 300) => 5]);
            $next = date('Y-m-d', strtotime("$end +$gap days"));
            if ($next > $TODAY) break;                     // lapsed, hasn't come back (yet)
        }
        // Renewal: online (member pays, BA verifies) or a card at the desk (PM "Process payment",
        // which keeps the member's plan). Premium renews Premium (offers are sign-up only); Basic may upgrade.
        $channel = chance($r, 0.18) ? 'desk' : 'online';
        if ($channel === 'desk') {
            if ($key === 'SS') $key = 'PM';
        } elseif ($PLANS[$key]['premium']) {
            $key = $key === 'SS' ? (chance($r, 0.75) ? 'PM' : 'PQ') : ($key === 'PM' ? (chance($r, 0.08) ? 'PQ' : 'PM') : (chance($r, 0.10) ? 'PM' : 'PQ'));
        } else {
            $key = chance($r, 0.02) ? (chance($r, 0.7) ? 'PM' : 'PQ') : ($key === 'BM' ? (chance($r, 0.08) ? 'BQ' : 'BM') : (chance($r, 0.10) ? 'BM' : 'BQ'));
        }
        $start = $next; $n++;
    }
    // A renewal today can't be later than now
    $m['periods'] = $periods;

    // Payments: sign-up (online, verified at approval) then renewals (online + BA verify, or card at the desk)
    $pays = [];
    foreach ($periods as $i => $per) {
        $plan = $PLANS[$per['plan']];
        if ($i === 0) {
            $method = chance($r, 0.68) ? 'GCash' : 'Bank Transfer';
            $created = $m['signup_ts'] + rint($r, 20, 300);
            $pays[] = ['period' => $i, 'kind' => 'signup', 'method' => $method, 'date' => $per['start'], 'plan' => $per['plan'],
                       'amount' => $plan['price'], 'created_ts' => $created, 'verified_ts' => $m['approve_ts']];
            continue;
        }
        $desk = $per['channel'] === 'desk';
        $method = $desk ? (chance($r, 0.45) ? 'Credit Card' : 'Debit Card') : (chance($r, 0.6) ? 'GCash' : 'Bank Transfer');
        $hour = (int)wpick($r, [7 => 3, 8 => 5, 9 => 5, 10 => 4, 11 => 4, 12 => 6, 13 => 4, 14 => 3, 15 => 3, 16 => 4, 17 => 5, 18 => 7, 19 => 8, 20 => 7, 21 => 4]);
        $created = strtotime(sprintf('%s %02d:%02d:%02d', $per['start'], $hour, rint($r, 0, 59), rint($r, 0, 59)));
        if ($per['start'] === $TODAY && $created > $NOW - 3600) $created = max(strtotime("$TODAY 00:05:00"), $NOW - rint($r, 3600, 7200));
        $verified = $desk ? $created : min($created + 60 * rint($r, 8, 240), strtotime($per['start'] . ' 23:10:00'), $NOW - 300);
        if ($verified < $created) $verified = $created + 60;
        $pays[] = ['period' => $i, 'kind' => $desk ? 'desk' : 'online', 'method' => $method, 'date' => $per['start'], 'plan' => $per['plan'],
                   'amount' => $plan['price'], 'created_ts' => $created, 'verified_ts' => $verified];
    }
    $m['payments'] = $pays;
    $last = end($periods);
    $m['active'] = $last['end'] >= $TODAY;
    // membership_start_date: the period run the latest payment belongs to (extendMembershipFromPayment: reset only after a lapse)
    $runStart = $periods[0]['start'];
    foreach ($periods as $i => $per) if ($i > 0 && $per['start'] > $periods[$i - 1]['end']) $runStart = $per['start'];
    $m['run_start'] = $runStart;
    // Premium from: first period on a Premium plan
    $m['premium_from'] = null;
    foreach ($periods as $per) if ($PLANS[$per['plan']]['premium']) { $m['premium_from'] = $per['start']; break; }
}

/** Premium members get a trainer: same branch, hired by then, matching the goal when possible; uneven popularity. */
function assignTrainers(array &$M): void {
    global $TRAINERS, $MATRIX, $PLANS;
    foreach ($M as &$m) {
        $m['trainer'] = null; $m['assign_ts'] = null; $m['assign_kind'] = null;
        if (!$m['premium_from']) continue;
        $r = rng('assign', $m['member_id']);
        $at = $m['premium_from'] === date('Y-m-d', $m['signup_ts']) ? $m['approve_ts'] + 1
            : strtotime($m['premium_from'] . ' ' . sprintf('%02d:%02d:00', rint($r, 9, 19), rint($r, 0, 59)));
        $date = date('Y-m-d', $at);
        $want = $MATRIX[$m['goal']] ?? [];
        $cands = []; $fallback = [];
        foreach ($TRAINERS as $ti => $t) {
            if ($t['branch'] !== $m['branch'] || $t['hire'] > $date) continue;
            $fallback[$ti] = $t['weight'];
            if (array_intersect(array_keys($t['specs']), $want)) $cands[$ti] = $t['weight'];
        }
        $pool = $cands ?: $fallback;
        if (!$pool) continue;
        $m['trainer'] = (int)wpick($r, $pool);
        $m['assign_ts'] = $at;
        $m['assign_kind'] = $m['premium_from'] === date('Y-m-d', $m['signup_ts']) ? 'Auto Assign' : 'Manual Assign';
    }
}

function printSimStats(array $M): void {
    global $PLANS, $TODAY;
    $act = count(array_filter($M, fn($m) => $m['active']));
    $byBranch = []; $byYear = []; $pays = 0; $rev = 0; $methods = []; $plans = []; $prem = 0; $periods = 0; $gaps = 0;
    foreach ($M as $m) {
        $byBranch[$m['branch']] = ($byBranch[$m['branch']] ?? 0) + 1;
        $y = date('Y', $m['signup_ts']); $byYear[$y] = ($byYear[$y] ?? 0) + 1;
        foreach ($m['payments'] as $p) { $pays++; $rev += $p['amount']; $methods[$p['method']] = ($methods[$p['method']] ?? 0) + 1; $plans[$p['plan']] = ($plans[$p['plan']] ?? 0) + 1; }
        if ($m['premium_from']) $prem++;
        $periods += count($m['periods']);
        foreach ($m['periods'] as $i => $p) if ($i && $p['start'] > $m['periods'][$i - 1]['end']) $gaps++;
    }
    ksort($byYear);
    out(sprintf('  members %d · active %d (%.1f%%) · inactive %d (%.1f%%) · premium %d', count($M), $act, 100 * $act / count($M),
        count($M) - $act, 100 * (count($M) - $act) / count($M), $prem));
    out('  per branch ' . json_encode($byBranch) . ' · per join year ' . json_encode($byYear));
    out(sprintf('  periods %d (gaps %d) · payments %d · revenue ₱%s', $periods, $gaps, $pays, number_format($rev, 2)));
    out('  methods ' . json_encode($methods) . ' · plans ' . json_encode($plans));
    $monthly = [];
    foreach ($M as $m) { $k = date('Y-m', $m['signup_ts']); $monthly[$k] = ($monthly[$k] ?? 0) + 1; }
    out('  sign-ups per month ' . json_encode($monthly));
    $visits = 0; $days = 0; $wk = 0; $tr = 0;
    foreach ($M as $m) { $n = count(activeDays($m)); $days += $n; $visits += $n * visitsPerWeek($m) / 7; $wk += $n / 7 * 5 / 7 * $m['gym_rate_p']; if ($m['trainer'] !== null) $tr++; }
    out(sprintf('  est. active days %s · visits ~%s (~%s attendance rows) · gym ratings ~%d · members with a trainer %d',
        number_format($days), number_format($visits), number_format($visits * 2), $wk, $tr));
}

// ═════════════════════════════════════════════════════════════
// Trainers
// ═════════════════════════════════════════════════════════════

function upsertTrainers(): array {
    global $TRAINERS, $ROLE, $BA, $BRANCHES;
    $hash = password_hash(DEMO_PASSWORD, PASSWORD_DEFAULT);
    $out = [];
    foreach ($TRAINERS as $i => $t) {
        $r = rng('trainer', $i);
        $email = ddAscii($t['first']) . '.' . ddAscii($t['last']) . '@' . DEMO_EMAIL_DOMAIN;
        $created = $t['hire'] . ' 09:' . sprintf('%02d:%02d', rint($r, 0, 59), rint($r, 0, 59));
        $ex = rows("SELECT u.user_id, t.trainer_id FROM users u LEFT JOIN trainers t ON t.user_id = u.user_id WHERE u.email = ?", [$email])[0] ?? null;
        $ba = $BA[$t['branch']];
        if (!$ex) {
            $want = DEMO_FIRST_TRAINER_USER_ID + $i;
            $uid = scalar("SELECT 1 FROM users WHERE user_id = ?", [$want]) ? null : $want;
            $username = ddAscii($t['first']) . '.' . ddAscii($t['last']) . rint($r, 100, 9999);   // BA Add Trainer rule
            exec_sql("INSERT INTO users (user_id, username, email, password_hash, first_name, last_name, contact_number, role_id, branch_id,
                                         is_active, email_verified, created_by, created_at, is_demo)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, ?, ?, 1)",
                     [$uid, $username, $email, $hash, $t['first'], $t['last'], $t['phone'], $ROLE['trainer'], $t['branch'], $ba, $created]);
            $uid = $uid ?: (int)db()->lastInsertId();
            exec_sql("INSERT INTO trainers (user_id, trainer_code, branch_id, certifications, bio, years_experience, hire_date,
                                            max_sessions_per_day, hourly_rate, is_active, created_at, is_demo)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, 1)",
                     [$uid, 'TMP-' . $i, $t['branch'], sanitize($t['certs']), sanitize($t['bio']), $t['years'], $t['hire'], $t['max'], $t['rate'], $created]);
            $tid = (int)db()->lastInsertId();
        } else {
            $uid = (int)$ex['user_id']; $tid = (int)$ex['trainer_id'];
            exec_sql("UPDATE users SET first_name = ?, last_name = ?, contact_number = ?, branch_id = ?, is_active = 1, email_verified = 1,
                             password_hash = ?, is_demo = 1 WHERE user_id = ?", [$t['first'], $t['last'], $t['phone'], $t['branch'], $hash, $uid]);
            exec_sql("UPDATE trainers SET branch_id = ?, certifications = ?, bio = ?, years_experience = ?, hire_date = ?, max_sessions_per_day = ?,
                             hourly_rate = ?, is_active = 1, total_sessions_completed = 0, total_members_trained = 0, last_session_date = NULL, is_demo = 1
                      WHERE trainer_id = ?", [$t['branch'], sanitize($t['certs']), sanitize($t['bio']), $t['years'], $t['hire'], $t['max'], $t['rate'], $tid]);
        }
        exec_sql("DELETE FROM trainer_specializations WHERE trainer_id = ?", [$tid]);
        exec_sql("DELETE FROM trainer_availability WHERE trainer_id = ?", [$tid]);
        foreach ($t['specs'] as $spec => $lvl) {
            exec_sql("INSERT INTO trainer_specializations (trainer_id, specialization_name, proficiency_level, created_at, is_demo) VALUES (?, ?, ?, ?, 1)",
                     [$tid, $spec, $lvl, $created]);
        }
        foreach ($t['hours'] as $dow => [$s, $e]) {
            exec_sql("INSERT INTO trainer_availability (trainer_id, day_of_week, start_time, end_time, is_available, updated_by, created_at, is_demo)
                      VALUES (?, ?, ?, ?, 1, ?, ?, 1)", [$tid, $dow, strlen($s) === 5 ? "$s:00" : $s, strlen($e) === 5 ? "$e:00" : $e, $ba, $created]);
        }
        $out[$i] = ['trainer_id' => $tid, 'user_id' => $uid, 'first' => $t['first'], 'last' => $t['last'], 'branch' => $t['branch'], 'email' => $email] + $t;
        out(sprintf('  %-18s #%d  %s', $t['first'] . ' ' . $t['last'], $tid, $email));
    }
    return $out;
}

/** Final codes TRN-<branch>-NNN in hire order, once the old trainers (and their codes) are gone. */
function finalizeTrainerCodes(array $T): void {
    global $BRANCHES;
    $suffix = [];
    foreach ($BRANCHES as $b) $suffix[(int)$b['branch_id']] = preg_replace('/[^A-Z0-9]/', '', strtoupper(preg_replace('/^JCF-/i', '', $b['branch_code'])));
    foreach ($T as $t) exec_sql("UPDATE trainers SET trainer_code = ? WHERE trainer_id = ?", ['TMP-' . $t['trainer_id'], $t['trainer_id']]);
    $byBranch = [];
    foreach ($T as $t) $byBranch[$t['branch']][] = $t;
    foreach ($byBranch as $b => $list) {
        usort($list, fn($x, $y) => strcmp($x['hire'], $y['hire']));
        foreach ($list as $n => $t) exec_sql("UPDATE trainers SET trainer_code = ? WHERE trainer_id = ?", [sprintf('TRN-%s-%03d', $suffix[$b], $n + 1), $t['trainer_id']]);
    }
}

// ═════════════════════════════════════════════════════════════
// Members, registration records, payments
// ═════════════════════════════════════════════════════════════

function insertMembers(array &$M, array $T): void {
    global $ROLE, $BA, $PLANS, $TERMS, $PM_ID, $TODAY;
    $pdo = db();
    $clash = (int)scalar("SELECT COUNT(*) FROM users WHERE user_id BETWEEN ? AND ?", [DEMO_FIRST_USER_ID, DEMO_FIRST_USER_ID + count($M) - 1])
           + (int)scalar("SELECT COUNT(*) FROM members WHERE member_id BETWEEN ? AND ?", [DEMO_FIRST_MEMBER_ID, DEMO_FIRST_MEMBER_ID + count($M) - 1]);
    if ($clash) throw new RuntimeException("Demo id range is not free ($clash rows in the way).");

    // One bcrypt hash per account, exactly like sign-up (password_hash PASSWORD_DEFAULT)
    out('  hashing passwords…');
    $hashes = [];
    foreach ($M as $i => $m) { $hashes[$i] = password_hash(DEMO_PASSWORD, PASSWORD_DEFAULT); if ($i % 100 === 99) progress('passwords', $i + 1, count($M)); }

    // Payment ids in chronological order, receipts + references unique
    $all = [];
    foreach ($M as $mi => $m) foreach ($m['payments'] as $pi => $p) $all[] = [$p['created_ts'], $mi, $pi];
    usort($all, fn($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
    $nextPay = (int)scalar("SELECT COALESCE(MAX(payment_id), 0) + 1 FROM payments");
    $usedReceipts = array_flip(array_column(rows("SELECT receipt_number FROM payments"), 'receipt_number'));
    $usedRefs = [];
    foreach (rows("SELECT payment_method, reference_number FROM payments WHERE reference_number IS NOT NULL") as $x) $usedRefs[$x['payment_method'] . '|' . jcNormalizeReference($x['reference_number'])] = 1;
    $r = rng('receipts');
    $banks = ['BDO' => 10, 'BPI' => 10, 'MBTC' => 10, 'UB' => 12, 'SECB' => 10, 'LBP' => 10];
    foreach ($all as [, $mi, $pi]) {
        $p = &$M[$mi]['payments'][$pi];
        $p['payment_id'] = $nextPay++;
        $y = date('Y', $p['created_ts']);
        do {
            $rc = match ($p['kind']) {
                'signup' => 'RCT-' . $y . '-' . str_pad((string)rint($r, 1, 9999), 4, '0', STR_PAD_LEFT),   // Auth::register()
                'online' => 'RCT-' . $y . '-' . rint($r, 10000, 99999),                                      // member/payments.php
                default  => 'RCP' . strtoupper(substr(rhex($r, 4), 0, 7)),                                   // project_manager/payments.php
            };
        } while (isset($usedReceipts[$rc]));
        $usedReceipts[$rc] = 1; $p['receipt'] = $rc;
        do {
            $ref = match ($p['method']) {
                'GCash'         => (string)rint($r, 1, 9) . sprintf('%06d%06d', rint($r, 0, 999999), rint($r, 0, 999999)),
                'Bank Transfer' => ($bk = wpick($r, $banks)) . '-' . rint($r, 1, 9) . substr(sprintf('%012d', rint($r, 0, 999999) * 1000000 + rint($r, 0, 999999)), 1 - $banks[$bk] + 12),
                default         => sprintf('%06d', rint($r, 0, 999999)),   // card terminal approval code
            };
        } while (isset($usedRefs[$p['method'] . '|' . jcNormalizeReference($ref)]));
        $usedRefs[$p['method'] . '|' . jcNormalizeReference($ref)] = 1; $p['ref'] = $ref;
        $p['proof'] = in_array($p['method'], ['GCash', 'Bank Transfer'], true) ? 'proofs/' . rhex($r, 16) . '.pdf' : null;
        unset($p);
    }

    $pdo->beginTransaction();
    $bu = new BatchInsert($pdo, 'users', ['user_id', 'username', 'email', 'password_hash', 'auth_provider', 'first_name', 'last_name', 'contact_number',
        'role_id', 'branch_id', 'is_active', 'email_verified', 'terms_accepted_at', 'terms_version_id', 'last_login', 'created_at', 'updated_at', 'is_demo'], 300);
    $bm = new BatchInsert($pdo, 'members', ['member_id', 'user_id', 'member_code', 'rfid_tag', 'membership_plan_id', 'primary_trainer_id', 'assignment_status',
        'assigned_at', 'assigned_by', 'last_assignment_note', 'membership_start_date', 'membership_end_date', 'membership_status', 'payment_status',
        'last_payment_date', 'next_payment_due', 'emergency_contact_name', 'emergency_contact_number', 'emergency_contact_relationship', 'address',
        'birthdate', 'gender', 'health_conditions', 'fitness_goals', 'experience_level', 'preferred_workout_time', 'referral_source',
        'referral_source_other', 'approved_by', 'approved_at', 'registered_from', 'height', 'weight', 'fitness_level', 'fitness_goal',
        'workout_days', 'workout_time', 'created_at', 'updated_at', 'is_demo'], 200);
    $bh = new BatchInsert($pdo, 'member_health_declarations', ['member_id', 'q1', 'q2', 'q3', 'q4', 'q5', 'q6', 'q7', 'any_yes', 'signed_name', 'signed_at', 'ip_address', 'form_version', 'created_at', 'is_demo']);
    $bt = new BatchInsert($pdo, 'member_terms_acceptances', ['member_id', 'terms_version_id', 'signed_name', 'signed_at', 'ip_address', 'created_at', 'is_demo']);
    $bg = new BatchInsert($pdo, 'member_guardians', ['member_id', 'guardian_name', 'guardian_phone', 'signed_name', 'signed_at', 'created_at', 'is_demo']);
    $bp = new BatchInsert($pdo, 'payments', ['payment_id', 'member_id', 'payment_category', 'receipt_number', 'amount', 'payment_date', 'payment_method',
        'payment_status', 'proof_of_payment', 'plan_id', 'term_months', 'reference_number', 'notes', 'processed_by', 'created_by', 'verified_by', 'verified_at', 'created_at', 'is_demo'], 400);
    $bl = new BatchInsert($pdo, 'trainer_assignment_log', ['member_id', 'old_trainer_id', 'new_trainer_id', 'action_type', 'reason', 'performed_by', 'performed_at', 'is_demo']);
    $bm->after($bu);
    foreach ([$bh, $bt, $bg, $bp, $bl] as $child) $child->after($bm);
    $noteR = rng('pay-notes');
    foreach ($M as $i => &$m) {
        $ba = $BA[$m['branch']];
        $signed = date('Y-m-d H:i:s', $m['signup_ts']);
        $approved = date('Y-m-d H:i:s', $m['approve_ts']);
        $last = end($m['periods']);
        $lastPay = end($m['payments']);
        $lastOnline = null; foreach ($m['payments'] as $p) if ($p['kind'] === 'online') $lastOnline = $p;
        $tr = $m['trainer'] !== null ? $T[$m['trainer']] : null;
        $m['code'] = 'MEM-' . date('Y', $m['signup_ts']) . '-' . str_pad((string)$m['member_id'], 4, '0', STR_PAD_LEFT);
        $lastLogin = $m['active'] ? date('Y-m-d H:i:s', $GLOBALS['NOW'] - rint(rng('login', $m['member_id']), 600, 6 * 86400))
                                  : date('Y-m-d H:i:s', strtotime($last['end'] . ' 19:00:00') - rint(rng('login', $m['member_id']), 0, 20 * 86400));
        if (strtotime($lastLogin) < $m['approve_ts']) $lastLogin = $approved;
        $bu->add(['user_id' => $m['user_id'], 'username' => $m['username'], 'email' => $m['email'], 'password_hash' => $hashes[$i], 'auth_provider' => 'local',
            'first_name' => $m['first'], 'last_name' => $m['last'], 'contact_number' => $m['phone'], 'role_id' => $ROLE['member'], 'branch_id' => $m['branch'],
            'is_active' => 1, 'email_verified' => 1, 'terms_accepted_at' => $signed, 'terms_version_id' => $TERMS['version_id'],
            'last_login' => $lastLogin, 'created_at' => $signed, 'updated_at' => $lastLogin, 'is_demo' => 1]);
        $bm->add(['member_id' => $m['member_id'], 'user_id' => $m['user_id'], 'member_code' => $m['code'], 'rfid_tag' => $m['rfid'],
            'membership_plan_id' => $PLANS[$last['plan']]['plan_id'],
            'primary_trainer_id' => $tr ? $tr['trainer_id'] : null, 'assignment_status' => $tr ? 'Assigned' : 'TBA',
            'assigned_at' => $tr ? date('Y-m-d H:i:s', $m['assign_ts']) : null, 'assigned_by' => $tr ? $ba : null,
            'last_assignment_note' => $tr ? ($m['assign_kind'] === 'Auto Assign' ? 'System auto-assignment based on specialization and load balancing'
                                                                                 : 'Assigned by the Brand Ambassador after the upgrade to Premium') : null,
            'membership_start_date' => $m['run_start'], 'membership_end_date' => $last['end'], 'membership_status' => 'Active', 'payment_status' => 'Paid',
            // only the BA's Verify writes last_payment_date (approval and the PM's desk payment don't)
            'last_payment_date' => $lastOnline ? date('Y-m-d', $lastOnline['verified_ts']) : null, 'next_payment_due' => $last['end'],
            'emergency_contact_name' => $m['em_name'], 'emergency_contact_number' => $m['em_phone'], 'emergency_contact_relationship' => $m['em_rel'],
            'address' => $m['address'], 'birthdate' => $m['birthdate'], 'gender' => $m['gender'], 'health_conditions' => $m['health'], 'fitness_goals' => '',
            'experience_level' => $m['exp'], 'preferred_workout_time' => $m['pref_time'], 'referral_source' => $m['ref'], 'referral_source_other' => $m['ref_other'],
            'approved_by' => $ba, 'approved_at' => $approved, 'registered_from' => 'online', 'height' => $m['height'], 'weight' => $m['weight'],
            'fitness_level' => $m['level'], 'fitness_goal' => $m['goal'], 'workout_days' => $m['wdays'], 'workout_time' => $m['wtime'],
            'created_at' => $signed, 'updated_at' => date('Y-m-d H:i:s', $lastPay['verified_ts']), 'is_demo' => 1]);
        $sig = $m['first'] . ' ' . $m['last'];
        $q = $m['parq'];
        $bh->add(['member_id' => $m['member_id'], 'q1' => $q[1], 'q2' => $q[2], 'q3' => $q[3], 'q4' => $q[4], 'q5' => $q[5], 'q6' => $q[6], 'q7' => $q[7],
            'any_yes' => (int)(array_sum($q) > 0), 'signed_name' => $sig, 'signed_at' => $signed, 'ip_address' => $m['ip'],
            'form_version' => JC_PARQ_FORM_VERSION, 'created_at' => $signed, 'is_demo' => 1]);
        $bt->add(['member_id' => $m['member_id'], 'terms_version_id' => $TERMS['version_id'], 'signed_name' => $sig, 'signed_at' => $signed,
            'ip_address' => $m['ip'], 'created_at' => $signed, 'is_demo' => 1]);
        if ($m['guardian']) $bg->add(['member_id' => $m['member_id'], 'guardian_name' => $m['guardian']['name'], 'guardian_phone' => $m['guardian']['phone'],
            'signed_name' => $m['guardian']['name'], 'signed_at' => $signed, 'created_at' => $signed, 'is_demo' => 1]);
        foreach ($m['payments'] as $p) {
            $plan = $PLANS[$p['plan']];
            $created = date('Y-m-d H:i:s', $p['created_ts']); $ver = date('Y-m-d H:i:s', $p['verified_ts']);
            [$notes, $proc, $crBy] = match ($p['kind']) {
                'signup' => ["Payment submitted during registration. Awaiting verification.\nConfirmed by the Brand Ambassador on member approval.", null, null],
                'online' => [chance($noteR, 0.12) ? pick($noteR, ['Renewal for ' . date('F', strtotime($p['date'])), 'Paid via my sister\'s GCash',
                              'Same plan please', 'Thank you!', 'Renewal po', 'Sent from my BPI app']) : '', $m['user_id'], null],
                default  => ['', $GLOBALS['PM_ID'], $GLOBALS['PM_ID']],
            };
            $bp->add(['payment_id' => $p['payment_id'], 'member_id' => $m['member_id'], 'payment_category' => 'Membership', 'receipt_number' => $p['receipt'],
                'amount' => number_format($p['amount'], 2, '.', ''), 'payment_date' => $p['date'], 'payment_method' => $p['method'], 'payment_status' => 'Completed',
                'proof_of_payment' => $p['proof'], 'plan_id' => $plan['plan_id'], 'term_months' => null, 'reference_number' => $p['ref'], 'notes' => $notes,
                'processed_by' => $proc, 'created_by' => $crBy, 'verified_by' => $p['kind'] === 'desk' ? $GLOBALS['PM_ID'] : $ba,
                'verified_at' => $ver, 'created_at' => $created, 'is_demo' => 1]);
        }
        if ($tr) $bl->add(['member_id' => $m['member_id'], 'old_trainer_id' => null, 'new_trainer_id' => $tr['trainer_id'], 'action_type' => $m['assign_kind'],
            'reason' => $m['assign_kind'] === 'Auto Assign' ? 'System auto-assignment based on specialization and load balancing' : 'Upgraded to Premium — trainer assigned',
            'performed_by' => $ba, 'performed_at' => date('Y-m-d H:i:s', $m['assign_ts']), 'is_demo' => 1]);
        if ($i % 100 === 99) progress('members', $i + 1, count($M));
    }
    unset($m);
    foreach ([$bu, $bm, $bh, $bt, $bg, $bp, $bl] as $b) $b->flush();
    $pdo->commit();
    out(sprintf('  users %d · members %d · PARQ %d · T&C %d · guardians %d · payments %d · assignment log %d',
        $bu->total, $bm->total, $bh->total, $bt->total, $bg->total, $bp->total, $bl->total));
}

/** A small receipt PDF for every GCash / Bank Transfer payment (online sign-ups and renewals require one). */
function writeProofs(array $M): void {
    require_once JC_ROOT . '/includes/lib/tcpdf/tcpdf.php';
    if (!is_dir(JC_PROOF_DIR)) mkdir(JC_PROOF_DIR, 0755, true);
    $todo = [];
    foreach ($M as $m) foreach ($m['payments'] as $p) if ($p['proof']) $todo[] = [$m, $p];
    $bankNames = ['BDO' => 'BDO Online', 'BPI' => 'BPI Online', 'MBTC' => 'Metrobank Online', 'UB' => 'UnionBank Online', 'SECB' => 'Security Bank Online', 'LBP' => 'LANDBANK iAccess'];
    foreach ($todo as $k => [$m, $p]) {
        $pdf = new TCPDF('P', 'pt', [288, 430], true, 'UTF-8', false);
        $pdf->setPrintHeader(false); $pdf->setPrintFooter(false); $pdf->SetMargins(22, 22, 22); $pdf->SetAutoPageBreak(false);
        $pdf->SetCreator($p['method'] === 'GCash' ? 'GCash' : 'Mobile Banking'); $pdf->SetTitle('Transaction receipt');
        $pdf->AddPage();
        $when = date('M j, Y g:i A', $p['created_ts'] - 120);
        $amt = 'PHP ' . number_format($p['amount'], 2);
        if ($p['method'] === 'GCash') {
            $pdf->SetFillColor(0, 125, 254); $pdf->Rect(0, 0, 288, 70, 'F');
            $pdf->SetTextColor(255, 255, 255); $pdf->SetFont('helvetica', 'B', 22); $pdf->SetXY(22, 20); $pdf->Cell(0, 26, 'GCash', 0, 1);
            $pdf->SetFont('helvetica', '', 10); $pdf->SetXY(22, 44); $pdf->Cell(0, 14, 'Express Send', 0, 1);
            $ref = substr($p['ref'], 0, 4) . ' ' . substr($p['ref'], 4, 3) . ' ' . substr($p['ref'], 7);
            $lines = [['Sent to', 'JC FITNESS GYM'], ['Mobile No.', '+63 908 748 ••••'], ['Amount', $amt], ['Total Amount Sent', $amt],
                      ['Sender', $m['first'] . ' ' . mb_substr($m['last'], 0, 1) . '.'], ['Ref No.', $ref], ['Date', $when]];
        } else {
            $bk = explode('-', $p['ref'])[0];
            $pdf->SetFillColor(18, 52, 86); $pdf->Rect(0, 0, 288, 70, 'F');
            $pdf->SetTextColor(255, 255, 255); $pdf->SetFont('helvetica', 'B', 16); $pdf->SetXY(22, 18); $pdf->Cell(0, 22, $bankNames[$bk] ?? 'Online Banking', 0, 1);
            $pdf->SetFont('helvetica', '', 10); $pdf->SetXY(22, 44); $pdf->Cell(0, 14, 'Fund Transfer (InstaPay) — Successful', 0, 1);
            $lines = [['Transfer to', 'JC Fitness Gym'], ['Account', '•••• •••• 4409'], ['Amount', $amt], ['Service fee', 'PHP 0.00'],
                      ['From', $m['first'] . ' ' . mb_substr($m['last'], 0, 1) . '.'], ['Reference No.', $p['ref']], ['Date', $when]];
        }
        $pdf->SetTextColor(40, 40, 40); $y = 92;
        foreach ($lines as [$label, $val]) {
            $pdf->SetFont('helvetica', '', 9); $pdf->SetXY(22, $y); $pdf->Cell(110, 14, $label, 0, 0);
            $pdf->SetFont('helvetica', 'B', 10); $pdf->SetXY(120, $y); $pdf->Cell(146, 14, $val, 0, 0, 'R');
            $pdf->SetDrawColor(225, 225, 225); $pdf->Line(22, $y + 22, 266, $y + 22);
            $y += 34;
        }
        $pdf->SetFont('helvetica', 'I', 8); $pdf->SetTextColor(120, 120, 120); $pdf->SetXY(22, 392);
        $pdf->Cell(0, 12, 'Keep this receipt as proof of your payment.', 0, 0, 'C');
        $file = JC_PROOF_DIR . '/' . substr($p['proof'], 7);
        file_put_contents($file, $pdf->Output('', 'S'));
        touch($file, $p['created_ts'] + 30);
        if ($k % 250 === 249 || $k === count($todo) - 1) progress('proof PDFs', $k + 1, count($todo));
    }
}

/**
 * Both registration documents with the app's own template (jcMemberPdfData + jcRenderMemberPdf):
 * registration.pdf as submitted at sign-up, final.pdf as approved (RFID, coach, approving BA).
 * The record page lists them by file time, so each file gets its real timestamp.
 */
function writeContractPdfs(array $M, array $T): void {
    global $PLANS, $BA;
    $n = 0; $total = count($M) * 2;
    foreach ($M as $m) {
        $first = $m['payments'][0];
        $plan = $PLANS[$first['plan']];
        $data = jcMemberPdfData($m['member_id'], ['payment_method' => $first['method'], 'staff_user_id' => $BA[$m['branch']]]);
        if (!$data) throw new RuntimeException("PDF data missing for member {$m['member_id']}");
        // The member row now holds their latest plan/trainer — print what was true on the sign-up day
        $data['plan_name'] = $plan['name']; $data['price'] = $plan['price']; $data['duration_months'] = $plan['months'];
        $atApproval = $m['trainer'] !== null && $m['assign_kind'] === 'Auto Assign' ? $T[$m['trainer']] : null;
        $data['coach_name'] = $atApproval ? $atApproval['first'] . ' ' . $atApproval['last'] : '';
        $dir = JC_MEMBER_DOCS_DIR . '/' . $m['member_id'];
        if (!is_dir($dir)) mkdir($dir, 0750, true);
        foreach (['registration' => $m['signup_ts'] + 2, 'final' => $m['approve_ts'] + 3] as $mode => $ts) {
            $path = "$dir/$mode.pdf";
            if (file_put_contents($path, jcRenderMemberPdf($data, $mode), LOCK_EX) === false) throw new RuntimeException("Cannot write $path");
            touch($path, $ts);
            $n++;
            if ($n % 50 === 0 || $n === $total) progress('contract PDFs', $n, $total);
        }
    }
    clearstatcache();
}

// ═════════════════════════════════════════════════════════════
// Attendance
// ═════════════════════════════════════════════════════════════

/** Days a member could walk in: inside a paid period, up to now. */
function activeDays(array $m): array {
    global $TODAY;
    $days = [];
    foreach ($m['periods'] as $p) {
        $d = $p['start']; $end = min($p['end'], $TODAY);
        while ($d <= $end) { $days[$d] = true; $d = date('Y-m-d', strtotime("$d +1 day")); }
    }
    return $days;
}

/** How often a member actually shows up: their planned days × how engaged they are (most people come less than planned). */
function visitsPerWeek(array $m): float { return max(0.3, min(5.5, $m['wdays'] * $m['engage'] * 0.7)); }

function prefWindow(string $pref): ?array {
    $w = parsePreferredTimeWindow($pref);
    return $w ? [$w['start_hour'], $w['end_hour']] : null;
}

function insertAttendance(array $M): void {
    global $NOW;
    $pdo = db();
    $pdo->beginTransaction();
    $b = new BatchInsert($pdo, 'attendance_logs', ['member_id', 'branch_id', 'access_type', 'access_time', 'rfid_used', 'gate', 'status', 'reason_denied', 'synced_at', 'is_demo'], 1500);
    $dowF = [1 => 1.15, 2 => 1.1, 3 => 1.05, 4 => 1.0, 5 => 0.9, 6 => 0.95, 7 => 0.65];
    $monF = [1 => 1.12, 2 => 1.0, 3 => 1.0, 4 => 0.95, 5 => 0.95, 6 => 1.05, 7 => 1.0, 8 => 1.0, 9 => 0.98, 10 => 1.0, 11 => 0.95, 12 => 0.78];
    $hourW = [5 => 3, 6 => 7, 7 => 7, 8 => 5, 9 => 4, 10 => 3, 11 => 2, 12 => 3, 13 => 2, 14 => 2, 15 => 3, 16 => 5, 17 => 8, 18 => 10, 19 => 9, 20 => 7, 21 => 4, 22 => 2];
    foreach ($M as $k => $m) {
        $r = rng('att', $m['member_id']);
        $perWeek = visitsPerWeek($m);
        $win = prefWindow($m['pref_time']);
        $joinD = date('Y-m-d', $m['signup_ts']);
        foreach (activeDays($m) as $d => $_) {
            $t = strtotime($d);
            $weeksIn = ($t - $m['signup_ts']) / 604800;
            $p = $perWeek / 7 * $dowF[(int)date('N', $t)] * $monF[(int)date('n', $t)] * ($weeksIn < 4 ? 1.2 : max(0.75, 1 - $weeksIn / 400));
            if (!chance($r, $p)) continue;
            if ($win && chance($r, 0.75)) { $h = rint($r, $win[0], max($win[0], min(22, $win[1] - 1))); }
            else { $h = (int)wpick($r, $hourW); }
            $in = strtotime(sprintf('%s %02d:%02d:%02d', $d, $h, rint($r, 0, 59), rint($r, 0, 59)));
            if ($d === $joinD && $in < $m['approve_ts'] + 600) continue;       // no card before approval
            if ($in > $NOW) continue;
            $outT = $in + 60 * ($m['wtime'] + rint($r, 8, 40));
            if (date('Y-m-d', $outT) !== $d) $outT = strtotime("$d 23:58:" . sprintf('%02d', rint($r, 0, 59)));
            $gate = chance($r, 0.6) ? 'Main Gate' : 'Side Gate';
            $b->add(['member_id' => $m['member_id'], 'branch_id' => $m['branch'], 'access_type' => 'Entry', 'access_time' => date('Y-m-d H:i:s', $in),
                'rfid_used' => $m['rfid'], 'gate' => $gate, 'status' => 'Granted', 'reason_denied' => null,
                'synced_at' => date('Y-m-d H:i:s', $in + rint($r, 5, 300)), 'is_demo' => 1]);
            if ($outT <= $NOW) {
                $b->add(['member_id' => $m['member_id'], 'branch_id' => $m['branch'], 'access_type' => 'Exit', 'access_time' => date('Y-m-d H:i:s', $outT),
                    'rfid_used' => $m['rfid'], 'gate' => $gate, 'status' => 'Granted', 'reason_denied' => null,
                    'synced_at' => date('Y-m-d H:i:s', $outT + rint($r, 5, 300)), 'is_demo' => 1]);
            }
        }
        if ($k % 100 === 99) progress('attendance', $k + 1, count($M));
    }
    $b->flush();
    $pdo->commit();
    out('  attendance rows: ' . number_format($b->total));
}

// ═════════════════════════════════════════════════════════════
// Trainer sessions (booked by the trainer; completed / no-show / cancelled / upcoming)
// ═════════════════════════════════════════════════════════════

function insertSessions(array &$M, array $T): array {
    global $NOW, $TODAY, $PLANS;
    $pdo = db();
    // Slots already taken (kept members' sessions)
    $busy = []; $perDay = []; $memberDay = [];
    foreach (rows("SELECT member_id, trainer_id, session_date, start_time FROM sessions WHERE trainer_id IS NOT NULL") as $s) {
        $busy[$s['trainer_id'] . '|' . $s['session_date'] . '|' . substr($s['start_time'], 0, 5)] = true;
        $perDay[$s['trainer_id'] . '|' . $s['session_date']] = ($perDay[$s['trainer_id'] . '|' . $s['session_date']] ?? 0) + 1;
    }
    $nextId = (int)scalar("SELECT COALESCE(MAX(session_id), 0) + 1 FROM sessions");
    $cancelM = ['Member requested to cancel — work schedule conflict', 'Member is sick', 'Member is out of town', 'Member asked to move it to next week',
                'Family emergency', 'Heavy rain / flooding in the area'];
    $cancelT = ['Trainer on sick leave', 'Trainer has a seminar that day', 'Gym maintenance in the area'];
    $noteBank = ['Bring a towel and water', 'Focus: lower body', 'Focus: upper body push', 'Assessment session', 'Deload week — lighter loads',
                 'Check knee alignment on squats', 'Core + mobility', 'Form check on deadlift', 'Conditioning circuit', 'Progress photos + measurements'];
    $sessions = [];
    foreach ($M as &$m) {
        if ($m['trainer'] === null) continue;
        $t = $T[$m['trainer']];
        $r = rng('sess', $m['member_id']);
        $win = prefWindow($m['pref_time']);
        foreach ($m['periods'] as $per) {
            $plan = $PLANS[$per['plan']];
            if (!$plan['premium'] || $per['end'] < date('Y-m-d', $m['assign_ts'])) continue;
            $blocks = max(1, $plan['months']);
            for ($bi = 0; $bi < $blocks; $bi++) {
                $bStart = date('Y-m-d', strtotime("+$bi months", strtotime($per['start'])));
                $bEnd = min($per['end'], date('Y-m-d', strtotime('+' . ($bi + 1) . ' months -1 day', strtotime($per['start']))));
                $bStart = max($bStart, date('Y-m-d', $m['assign_ts'] + 86400));
                if ($bStart > $bEnd) continue;
                $credits = 2;
                for ($c = 0; $c < $credits; $c++) {
                    if (!chance($r, $m['session_use'])) continue;
                    for ($try = 0; $try < 14; $try++) {
                        $span = (strtotime($bEnd) - strtotime($bStart)) / 86400;
                        $d = date('Y-m-d', strtotime($bStart) + 86400 * rint($r, 0, (int)$span));
                        if ($d > date('Y-m-d', $NOW + 21 * 86400)) break;           // not booked that far ahead yet
                        $dow = date('l', strtotime($d));
                        if (!isset($t['hours'][$dow])) continue;
                        [$hs, $he] = $t['hours'][$dow];
                        $h0 = (int)substr($hs, 0, 2); $h1 = (int)substr($he, 0, 2) - 1;
                        $hours = range($h0, max($h0, $h1));
                        if ($win) { $pref = array_values(array_filter($hours, fn($h) => $h >= $win[0] && $h < $win[1])); if ($pref && chance($r, 0.8)) $hours = $pref; }
                        $h = pick($r, $hours);
                        $st = sprintf('%02d:00', $h);
                        $key = $t['trainer_id'] . '|' . $d . '|' . $st;
                        if (isset($busy[$key]) || ($perDay[$t['trainer_id'] . '|' . $d] ?? 0) >= $t['max'] || isset($memberDay[$m['member_id'] . '|' . $d])) continue;
                        $startTs = strtotime("$d $st:00");
                        if ($startTs < $m['assign_ts'] + 86400) continue;
                        $busy[$key] = true; $perDay[$t['trainer_id'] . '|' . $d] = ($perDay[$t['trainer_id'] . '|' . $d] ?? 0) + 1; $memberDay[$m['member_id'] . '|' . $d] = true;
                        $endTs = $startTs + 3600;
                        $booked = max($m['assign_ts'] + 3600, $startTs - 86400 * rint($r, 1, 10) - 60 * rint($r, 0, 600));
                        if ($booked > $NOW) $booked = $NOW - rint($r, 3600, 86400);
                        $note = chance($r, 0.4) ? pick($r, $noteBank) : '';
                        if ($endTs + 1800 < $NOW) {
                            $st2 = wpick($r, ['Completed' => 85, 'No-Show' => 6, 'Cancelled' => 9]);
                        } elseif ($startTs > $NOW) {
                            $st2 = chance($r, 0.35) ? 'Confirmed' : 'Scheduled';
                        } else {
                            $st2 = 'Confirmed';   // happening right now
                        }
                        // a session must sit inside a paid period (cancellations are irrelevant; upcoming only for active members)
                        if ($startTs > $NOW && !$m['active']) { unset($busy[$key]); $perDay[$t['trainer_id'] . '|' . $d]--; unset($memberDay[$m['member_id'] . '|' . $d]); break; }
                        $s = ['session_id' => 0, 'member_id' => $m['member_id'], 'trainer_id' => $t['trainer_id'], 'trainer_idx' => $m['trainer'],
                              'session_date' => $d, 'start_time' => "$st:00", 'end_time' => date('H:i:s', $endTs), 'status' => $st2,
                              'notes' => $note, 'created_by' => $t['user_id'], 'created_ts' => $booked, 'completed_ts' => null, 'cancel' => null,
                              'start_ts' => $startTs, 'end_ts' => $endTs, 'updated_ts' => $booked];
                        if ($st2 === 'Completed') {
                            $s['completed_ts'] = min($NOW - 60, $endTs + 60 * rint($r, 3, 90));
                            $s['notes'] = $note . "\nSession recorded on $d" . (chance($r, 0.05) ? ' (Partial session)' : '');
                            $s['updated_ts'] = $s['completed_ts'];
                        } elseif ($st2 === 'No-Show') {
                            $s['completed_ts'] = min($NOW - 60, $endTs + 60 * rint($r, 10, 60)); $s['updated_ts'] = $s['completed_ts'];
                        } elseif ($st2 === 'Cancelled') {
                            $s['cancel'] = chance($r, 0.8) ? pick($r, $cancelM) : pick($r, $cancelT);
                            $s['updated_ts'] = max($booked + 600, $startTs - 3600 * rint($r, 2, 48));
                        }
                        $sessions[] = $s;
                        break;
                    }
                }
            }
        }
    }
    unset($m);
    usort($sessions, fn($a, $b) => $a['start_ts'] <=> $b['start_ts'] ?: $a['member_id'] <=> $b['member_id']);
    $pdo->beginTransaction();
    $b = new BatchInsert($pdo, 'sessions', ['session_id', 'member_id', 'trainer_id', 'session_date', 'start_time', 'end_time', 'session_type', 'workout_day_id',
        'status', 'session_credit_used', 'completed_at', 'cancellation_reason', 'notes', 'created_by', 'created_at', 'updated_at', 'is_demo'], 600);
    foreach ($sessions as &$s) {
        $s['session_id'] = $nextId++;
        $b->add(['session_id' => $s['session_id'], 'member_id' => $s['member_id'], 'trainer_id' => $s['trainer_id'], 'session_date' => $s['session_date'],
            'start_time' => $s['start_time'], 'end_time' => $s['end_time'], 'session_type' => 'Personal Training', 'workout_day_id' => null,
            'status' => $s['status'], 'session_credit_used' => 0, 'completed_at' => $s['completed_ts'] ? date('Y-m-d H:i:s', $s['completed_ts']) : null,
            'cancellation_reason' => $s['cancel'], 'notes' => $s['notes'], 'created_by' => $s['created_by'], 'created_at' => date('Y-m-d H:i:s', $s['created_ts']),
            'updated_at' => date('Y-m-d H:i:s', $s['updated_ts']), 'is_demo' => 1]);
    }
    unset($s);
    $b->flush();

    // Counters the completion flow keeps (SessionService::completeSessionEffects + record_session.php)
    $byMember = []; $byTrainer = [];
    foreach ($sessions as $s) {
        if ($s['status'] !== 'Completed') continue;
        $byMember[$s['member_id']][] = $s['session_date'];
        $byTrainer[$s['trainer_id']]['n'] = ($byTrainer[$s['trainer_id']]['n'] ?? 0) + 1;
        $byTrainer[$s['trainer_id']]['last'] = max($byTrainer[$s['trainer_id']]['last'] ?? '', $s['session_date']);
        $byTrainer[$s['trainer_id']]['members'][$s['member_id']] = true;
    }
    foreach ($byMember as $mid => $dates) {
        sort($dates); $cur = 1; $best = 1;
        for ($i = 1; $i < count($dates); $i++) {
            $cur = (strtotime($dates[$i]) - strtotime($dates[$i - 1]) === 86400) ? $cur + 1 : ($dates[$i] === $dates[$i - 1] ? $cur : 1);
            $best = max($best, $cur);
        }
        exec_sql("UPDATE members SET total_workouts_completed = ?, current_streak = ?, longest_streak = ?, last_workout_date = ? WHERE member_id = ?",
                 [count($dates), $cur, $best, end($dates), $mid]);
    }
    foreach ($T as $t) {
        $x = $byTrainer[$t['trainer_id']] ?? null;
        exec_sql("UPDATE trainers SET total_sessions_completed = ?, last_session_date = ?, total_members_trained = ? WHERE trainer_id = ?",
                 [$x['n'] ?? 0, $x['last'] ?? null, $x ? count($x['members']) : 0, $t['trainer_id']]);
    }
    // Booked hours per trainer-week (ajax_trainer_actions schedule adds 1 h, a cancellation takes it back)
    $cap = [];
    foreach ($sessions as $s) {
        if ($s['status'] === 'Cancelled') continue;
        $wk = date('Y-m-d', strtotime('monday this week', $s['start_ts']));
        $cap[$s['trainer_id'] . '|' . $wk] = ($cap[$s['trainer_id'] . '|' . $wk] ?? 0) + 1;
    }
    foreach (rows("SELECT trainer_id, session_date FROM sessions WHERE is_demo = 0 AND trainer_id IS NOT NULL AND status <> 'Cancelled'") as $s) {
        $wk = date('Y-m-d', strtotime('monday this week', strtotime($s['session_date'])));
        $cap[$s['trainer_id'] . '|' . $wk] = ($cap[$s['trainer_id'] . '|' . $wk] ?? 0) + 1;
    }
    exec_sql("DELETE FROM trainer_capacity WHERE trainer_id IN (" . demoIdList(array_column($T, 'trainer_id')) . ")");
    $bc = new BatchInsert($pdo, 'trainer_capacity', ['trainer_id', 'week_start_date', 'max_hours_per_week', 'current_booked_hours', 'last_calculated', 'is_demo']);
    foreach ($cap as $k => $h) { [$tid, $wk] = explode('|', $k); $bc->add(['trainer_id' => (int)$tid, 'week_start_date' => $wk, 'max_hours_per_week' => 40,
        'current_booked_hours' => number_format($h, 2, '.', ''), 'last_calculated' => min($wk . ' 23:00:00', $GLOBALS['NOWDT']), 'is_demo' => 1]); }
    $bc->flush();
    $pdo->commit();
    $stat = array_count_values(array_column($sessions, 'status'));
    out('  sessions: ' . count($sessions) . ' ' . json_encode($stat) . ' · trainer-weeks ' . count($cap));
    return $sessions;
}

// ═════════════════════════════════════════════════════════════
// Ratings: weekly gym check-ins (per branch) + trainer session ratings
// ═════════════════════════════════════════════════════════════

function insertRatings(array $M, array $T, array $S): void {
    global $NOW, $BRANCHES;
    $pdo = db();
    $byId = []; foreach ($M as $m) $byId[$m['member_id']] = $m;

    // ── Who rates what, when, and how many stars ──
    $want = [];   // each: type, member, time, target sentiment, stars, ctx
    $branchDist = [];
    foreach ($BRANCHES as $i => $b) $branchDist[(int)$b['branch_id']] = $i === 0 ? [0.66, 0.19, 0.15] : [0.63, 0.20, 0.17];
    foreach ($M as $m) {
        if ($m['gym_rate_p'] <= 0) continue;
        $r = rng('gymrate', $m['member_id']);
        $days = activeDays($m);
        $weeks = [];
        foreach ($days as $d => $_) {
            $dow = (int)date('N', strtotime($d));
            if ($dow < 3) continue;                                       // the check-in opens on Wednesday
            $wk = date('Y-m-d', strtotime('monday this week', strtotime($d)));
            $weeks[$wk][] = $d;
        }
        foreach ($weeks as $wk => $ds) {
            $p = $m['gym_rate_p'] * ($wk < '2024-01-01' ? 0.6 : 1.0);
            if (!chance($r, $p)) continue;
            $d = pick($r, $ds);
            $ts = strtotime($d . sprintf(' %02d:%02d:%02d', (int)wpick($r, [7 => 2, 9 => 2, 12 => 3, 18 => 4, 19 => 4, 20 => 4, 21 => 3, 22 => 2]), rint($r, 0, 59), rint($r, 0, 59)));
            if ($ts > $NOW - 120) continue;
            $mon = (int)date('n', $ts);
            [$pp, $pn, $pg] = $branchDist[$m['branch']];
            if (in_array($mon, [1, 6], true)) { $pp -= 0.05; $pg += 0.05; }           // January / June rush
            if (in_array($mon, [3, 4, 5], true) && $m['branch'] !== (int)$BRANCHES[0]['branch_id']) { $pp -= 0.04; $pg += 0.04; }   // summer heat at the Annex
            $sent = wpick($r, ['Positive' => $pp, 'Neutral' => $pn, 'Negative' => $pg]);
            $want[] = ['type' => 'gym', 'member' => $m['member_id'], 'ts' => $ts, 'week' => $wk, 'sent' => $sent, 'mon' => $mon,
                       'stars' => $sent === 'Positive' ? (chance($r, 0.56) ? 5 : 4) : ($sent === 'Neutral' ? 3 : (chance($r, 0.58) ? 2 : 1))];
        }
    }
    foreach ($S as $s) {
        if ($s['status'] !== 'Completed') continue;
        $m = $byId[$s['member_id']];
        $r = rng('trrate', $s['session_id']);
        if (!chance($r, $m['tr_rate_p'])) continue;
        $ts = $s['end_ts'] + 60 * (int)wpick($r, [rint($r, 5, 60) => 55, rint($r, 61, 600) => 30, rint($r, 601, 2880) => 15]);
        $periodEnd = null;
        foreach ($m['periods'] as $p) if ($p['start'] <= $s['session_date'] && $p['end'] >= $s['session_date']) $periodEnd = max($periodEnd ?? '', $p['end']);
        $ts = min($ts, strtotime($periodEnd . ' 22:00:00'), $NOW - 120);
        if ($ts < $s['end_ts']) continue;
        $t = $T[$s['trainer_idx']];
        [$pp, $pn, $pg] = $t['quality'];
        $yr = (int)date('Y', $ts);
        if ($t['first'] === 'Carlo' && $yr >= 2026) { $pp += 0.08; $pg -= 0.08; }               // got better this year
        if ($t['first'] === 'Jerome' && $ts > $NOW - 120 * 86400) { $pp -= 0.05; $pg += 0.05; }   // recent punctuality complaints
        $sent = wpick($r, ['Positive' => $pp, 'Neutral' => $pn, 'Negative' => $pg]);
        $want[] = ['type' => 'trainer', 'member' => $s['member_id'], 'ts' => $ts, 'session' => $s, 'trainer' => $s['trainer_idx'], 'sent' => $sent,
                   'stars' => $sent === 'Positive' ? (chance($r, 0.55) ? 5 : 4) : ($sent === 'Neutral' ? 3 : (chance($r, 0.6) ? 2 : 1))];
    }
    usort($want, fn($a, $b) => $a['ts'] <=> $b['ts'] ?: $a['member'] <=> $b['member']);
    out(sprintf('  ratings to write: gym %d · trainer %d', count(array_filter($want, fn($w) => $w['type'] === 'gym')), count(array_filter($want, fn($w) => $w['type'] === 'trainer'))));

    // ── Text whose ML sentiment matches the stars ──
    $cache = new SentimentCache(__DIR__ . '/cache/sentiment_cache.json');
    $online = true;
    $gens = []; $cands = [];
    foreach ($want as $i => $w) $gens[$i] = $w['type'] === 'gym' ? rng("text-gym:{$w['member']}:{$w['week']}") : rng("text-trainer:{$w['member']}:{$w['session']['session_date']}");
    $assigned = []; $usedText = []; $recent = [];
    for ($round = 0; $round < 12 && count($assigned) < count($want); $round++) {
        $batch = [];
        foreach ($want as $i => $w) {
            if (isset($assigned[$i])) continue;
            $per = ($w['sent'] === 'Neutral' ? 2 : 1) + ($round > 0 ? 1 : 0);
            for ($k = 0; $k < $per; $k++) {
                $c = $w['type'] === 'gym' ? drGymCandidate($gens[$i], $w['sent'], gymFocus($byId[$w['member']]['branch'], $w['mon'], $w['sent']))
                                          : drTrainerCandidate($gens[$i], $w['sent'], trainerFocus($T[$w['trainer']], $w['sent']), $T[$w['trainer']]['first'],
                                                               $T[$w['trainer']]['gender'] === 'F' ? 'her' : 'his');
                $cands[$i][] = $c; $batch[] = $c['text'];
            }
        }
        if ($online) {
            $online = $cache->classifyMany($batch, 4, function ($d, $n) use ($round) { if ($d % 100 === 0 || $d === $n) progress("ML round " . ($round + 1), $d, $n); });
            if (!$online) out('  ! sentiment service unavailable — using the intended labels (sentiment_run_at left NULL for the batch job)');
        }
        foreach ($want as $i => $w) {
            if (isset($assigned[$i])) continue;
            foreach ($cands[$i] as $c) {
                $lab = $online ? ($cache->get($c['text'])['label'] ?? null) : $w['sent'];
                // unique ignoring case and end punctuation ("Regular session." = "regular session")
                $key = mb_strtolower(rtrim($c['text'], " .!"));
                if ($lab !== $w['sent'] || isset($usedText[$key])) continue;
                if (drTooSimilar($c['text'], $recent[$w['member']] ?? [])) continue;
                $assigned[$i] = $c; $usedText[$key] = true;
                $recent[$w['member']][] = $c['text']; if (count($recent[$w['member']]) > 6) array_shift($recent[$w['member']]);
                break;
            }
            $cands[$i] = [];
        }
        out(sprintf('  round %d: %d/%d matched (cache %d texts)', $round + 1, count($assigned), count($want), $cache->size()));
    }
    $cache->save();

    // ── Insert ──
    $nextG = (int)scalar("SELECT COALESCE(MAX(gym_sentiment_id), 0) + 1 FROM gym_sentiment");
    $nextR = (int)scalar("SELECT COALESCE(MAX(rating_id), 0) + 1 FROM session_ratings");
    $pdo->beginTransaction();
    $bg = new BatchInsert($pdo, 'gym_sentiment', ['gym_sentiment_id', 'member_id', 'week_start', 'rating', 'rating_cleanliness', 'rating_equipment', 'rating_staff',
        'rating_facility', 'rating_lockers', 'rating_crowdedness', 'feedback', 'suggestions', 'sentiment_label', 'sentiment_score', 'sentiment_run_at',
        'emotion_label', 'emotion_score', 'emotion_run_at', 'created_at', 'is_demo'], 400);
    $br = new BatchInsert($pdo, 'session_ratings', ['rating_id', 'session_id', 'member_id', 'trainer_id', 'rating', 'rating_communication', 'rating_professionalism',
        'rating_knowledge', 'rating_motivation', 'rating_effectiveness', 'rating_punctuality', 'rating_safety', 'would_recommend', 'feedback', 'rated_at',
        'sentiment_label', 'sentiment_score', 'sentiment_run_at', 'emotion_label', 'emotion_score', 'emotion_run_at', 'was_premium', 'is_demo'], 400);
    $written = ['gym' => [], 'trainer' => []];
    $skipped = 0;
    foreach ($want as $i => $w) {
        if (!isset($assigned[$i])) { $skipped++; continue; }
        $c = $assigned[$i];
        $ml = $online ? $cache->get($c['text']) : ['label' => $w['sent'], 'score' => null, 'emotion' => null, 'emotion_score' => null];
        $r = rng('cats-' . $w['type'], $i);
        $runAt = $online ? date('Y-m-d H:i:s', $w['ts'] + rint($r, 1, 4)) : null;
        $s = $w['stars'];
        if ($w['type'] === 'gym') {
            $m = $byId[$w['member']];
            $bias = $m['branch'] === (int)$BRANCHES[0]['branch_id'] ? ['rating_crowdedness' => -0.5, 'rating_equipment' => 0.2] : ['rating_facility' => -0.35, 'rating_staff' => 0.3];
            $topicCat = ['equipment' => 'rating_equipment', 'cleanliness' => 'rating_cleanliness', 'crowding' => 'rating_crowdedness', 'aircon' => 'rating_facility',
                         'staff' => 'rating_staff', 'lockers' => 'rating_lockers'];
            $cats = [];
            foreach (['rating_cleanliness', 'rating_equipment', 'rating_staff', 'rating_facility', 'rating_lockers', 'rating_crowdedness'] as $cat) {
                $v = (int)round($s + ($bias[$cat] ?? 0) + (rf($r) - 0.5) * 1.6);
                $cats[$cat] = max(1, min(5, $v));
            }
            foreach ($c['topics'] as $tp) if (isset($topicCat[$tp])) $cats[$topicCat[$tp]] = $w['sent'] === 'Positive' ? max($cats[$topicCat[$tp]], 4) : ($w['sent'] === 'Negative' ? min($cats[$topicCat[$tp]], 2) : $cats[$topicCat[$tp]]);
            $sug = chance($r, ['Positive' => 0.2, 'Neutral' => 0.45, 'Negative' => 0.6][$w['sent']]) ? pick($r, DR_GYM_SUGGEST) : null;
            $id = $nextG++;
            $bg->add(['gym_sentiment_id' => $id, 'member_id' => $w['member'], 'week_start' => $w['week'], 'rating' => $s] + $cats + [
                'feedback' => $c['text'], 'suggestions' => $sug, 'sentiment_label' => $ml['label'], 'sentiment_score' => $ml['score'], 'sentiment_run_at' => $runAt,
                'emotion_label' => $ml['emotion'], 'emotion_score' => $ml['emotion_score'], 'emotion_run_at' => $ml['emotion'] ? $runAt : null,
                'created_at' => date('Y-m-d H:i:s', $w['ts']), 'is_demo' => 1]);
            $written['gym'][] = $id;
        } else {
            $t = $T[$w['trainer']];
            $cats = [];
            foreach (['rating_communication', 'rating_professionalism', 'rating_knowledge', 'rating_motivation', 'rating_effectiveness', 'rating_punctuality', 'rating_safety'] as $cat) {
                $cats[$cat] = max(1, min(5, (int)round($s + 0.8 * ($t['cat'][$cat] ?? 0) + (rf($r) - 0.5) * 1.4)));
            }
            foreach ($c['topics'] as $tp) {
                $cat = DR_TRAINER_TOPIC_CAT[$tp] ?? null;
                if ($cat) $cats[$cat] = $w['sent'] === 'Positive' ? max($cats[$cat], 4) : ($w['sent'] === 'Negative' ? min($cats[$cat], 2) : $cats[$cat]);
            }
            $rec = $w['sent'] === 'Positive' ? (int)chance($r, 0.96) : ($w['sent'] === 'Neutral' ? (int)chance($r, 0.55) : (int)chance($r, 0.08));
            $id = $nextR++;
            $br->add(['rating_id' => $id, 'session_id' => $w['session']['session_id'], 'member_id' => $w['member'], 'trainer_id' => $t['trainer_id'], 'rating' => $s] + $cats + [
                'would_recommend' => $rec, 'feedback' => $c['text'], 'rated_at' => date('Y-m-d H:i:s', $w['ts']), 'sentiment_label' => $ml['label'],
                'sentiment_score' => $ml['score'], 'sentiment_run_at' => $runAt, 'emotion_label' => $ml['emotion'], 'emotion_score' => $ml['emotion_score'],
                'emotion_run_at' => $ml['emotion'] ? $runAt : null, 'was_premium' => 1, 'is_demo' => 1]);
            $written['trainer'][] = $id;
        }
    }
    $bg->flush(); $br->flush();
    $pdo->commit();
    if ($skipped) out("  ! $skipped ratings skipped (no matching text found)");

    // The app's suspicious-feedback check on every row, exactly as submission runs it
    $flag = 0;
    foreach ([['gym_sentiment', 'gym_sentiment_id', $written['gym']], ['session_ratings', 'rating_id', $written['trainer']]] as [$table, $pk, $ids]) {
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (rows("SELECT $pk AS id, member_id, rating, feedback, sentiment_label FROM $table WHERE $pk IN (" . implode(',', $chunk) . ")") as $row) {
                $ev = fsEvaluate($table, $row, (int)$row['id']);
                if ($ev['is_suspicious']) { fsApplyFlags($table, (int)$row['id'], $ev); $flag++; }
            }
        }
    }
    out(sprintf('  gym ratings %d · trainer ratings %d · flagged suspicious %d', count($written['gym']), count($written['trainer']), $flag));
}

function gymFocus(int $branch, int $mon, string $sent): array {
    global $BRANCHES;
    $f = ['equipment' => 3, 'cleanliness' => 3, 'crowding' => 3, 'aircon' => 2, 'staff' => 2, 'lockers' => 1.5, 'pricing' => 1, 'ambience' => 1.5];
    $main = $branch === (int)$BRANCHES[0]['branch_id'];
    if ($sent === 'Negative') { if ($main) $f['crowding'] += 2; else $f['aircon'] += 2; }
    if ($sent === 'Positive') { if ($main) $f['equipment'] += 1; else $f['staff'] += 1.5; }
    if (in_array($mon, [1, 6], true)) $f['crowding'] += 3;
    if (in_array($mon, [3, 4, 5], true)) $f['aircon'] += 3;
    return $f;
}

function trainerFocus(array $t, string $sent): array {
    $topicCat = DR_TRAINER_TOPIC_CAT;
    $f = [];
    foreach ($topicCat as $topic => $cat) {
        $b = $cat ? ($t['cat'][$cat] ?? 0) : 0;
        $f[$topic] = $sent === 'Positive' ? 2 + 4 * max(0, $b) : ($sent === 'Negative' ? 1.5 + 6 * max(0, -$b) : 2);
    }
    $f['pricing'] = 0.6;
    return $f;
}

// ═════════════════════════════════════════════════════════════
// Notifications (what the app writes along the way; all Read except the last few days)
// ═════════════════════════════════════════════════════════════

function insertNotifications(array $M, array $T, array $S): void {
    global $NOW, $BA, $PLANS;
    $pdo = db();
    $pdo->beginTransaction();
    $b = new BatchInsert($pdo, 'notifications', ['user_id', 'notification_type', 'subject', 'message', 'status', 'sent_at', 'read_at', 'reference_type', 'reference_id', 'created_at', 'is_demo'], 600);
    $add = function (int $uid, string $type, string $subject, string $msg, string $ref, int $refId, int $ts, ?bool $read = null) use ($b, $NOW) {
        $read = $read ?? ($ts < $NOW - 3 * 86400);
        $b->add(['user_id' => $uid, 'notification_type' => $type, 'subject' => $subject, 'message' => $msg,
            'status' => $read ? 'Read' : ($type === 'In-App' ? 'Pending' : 'Sent'), 'sent_at' => $type === 'In-App' ? null : date('Y-m-d H:i:s', $ts),
            'read_at' => $read ? date('Y-m-d H:i:s', min($NOW - 60, $ts + 3600 * 5)) : null, 'reference_type' => $ref, 'reference_id' => $refId,
            'created_at' => date('Y-m-d H:i:s', $ts), 'is_demo' => 1]);
    };
    $recent = $NOW - 120 * 86400;
    $rated = array_flip(array_column(rows("SELECT session_id FROM session_ratings WHERE is_demo = 1"), 'session_id'));
    foreach ($M as $m) {
        $ba = $BA[$m['branch']];
        $tr = $m['trainer'] !== null ? $T[$m['trainer']] : null;
        $add($ba, 'In-App', 'New Member Registration', "New member {$m['first']} signed up online. Check their payment and approve them on Approve Members.",
             'member_registration', $m['member_id'], $m['signup_ts'] + 5, true);
        $firstEnd = $m['periods'][0]['end'];
        $msg = "Your membership has been approved! Your RFID tag is: {$m['rfid']}\nMembership valid until: " . date('F j, Y', strtotime($firstEnd));
        if ($tr && $m['assign_kind'] === 'Auto Assign') $msg .= "\nA trainer has been assigned to you based on your fitness goals.";
        $add($m['user_id'], 'Email', 'Membership Approved!', $msg, 'approval', $m['member_id'], $m['approve_ts'], true);
        if ($tr) {
            $add($m['user_id'], 'In-App', 'Trainer Assigned', "You have been assigned to trainer {$tr['first']} {$tr['last']}. Your trainer will schedule your training sessions with you.",
                 'trainer_assignment', $m['member_id'], $m['assign_ts'] + 1);
            $add($tr['user_id'], 'In-App', 'New member assigned', "{$m['first']} {$m['last']} has been assigned to you. No sessions are booked yet: schedule them from your Schedule Calendar.",
                 'trainer_assignment', $m['member_id'], $m['assign_ts'] + 1);
        }
        foreach ($m['payments'] as $i => $p) {
            if ($i === 0 || $p['created_ts'] < $recent) continue;
            $plan = $PLANS[$p['plan']]; $amt = number_format($p['amount'], 2);
            if ($p['kind'] === 'online') {
                $add($ba, 'In-App', 'Payment Approval Required', "{$m['first']} {$m['last']} submitted a payment of ₱{$amt} for {$plan['name']} via {$p['method']}. Receipt: {$p['receipt']}. Please review and approve or reject.",
                     'payment', $p['payment_id'], $p['created_ts'], true);
                $add($m['user_id'], 'In-App', 'Payment Under Review', "Your payment of ₱{$amt} for {$plan['name']} (Receipt: {$p['receipt']}) has been received and is awaiting approval by your Brand Ambassador.",
                     'payment', $p['payment_id'], $p['created_ts'], true);
            }
            $end = $m['periods'][$p['period']]['end'];
            $add($m['user_id'], 'In-App', 'Payment Verified', "Your payment of ₱{$amt} has been verified. Membership renewed until " . date('F d, Y', strtotime($end)) . '.',
                 'payment', $p['payment_id'], $p['verified_ts']);
        }
    }
    $users = []; foreach ($M as $m) $users[$m['member_id']] = $m['user_id'];
    $tname = []; foreach ($T as $t) $tname[$t['trainer_id']] = $t['first'] . ' ' . $t['last'];
    foreach ($S as $s) {
        if ($s['created_ts'] >= $NOW - 30 * 86400 && $s['status'] !== 'Cancelled') {
            $add($users[$s['member_id']], 'In-App', 'Session Scheduled', 'Your trainer ' . $tname[$s['trainer_id']] . ' has scheduled a session on '
                 . date('F d, Y', $s['start_ts']) . ' at ' . date('h:i A', $s['start_ts']), 'session', $s['session_id'], $s['created_ts'],
                 $s['start_ts'] < $NOW || $s['created_ts'] < $NOW - 2 * 86400);
        }
        if ($s['status'] === 'Completed' && $s['completed_ts'] >= $NOW - 30 * 86400) {
            $add($users[$s['member_id']], 'In-App', '⭐ Rate Your Session', 'Your session with ' . $tname[$s['trainer_id']] . ' on ' . date('F d, Y', $s['start_ts'])
                 . ' is complete! Tap to rate your experience.', 'session_rating', $s['session_id'], $s['completed_ts'], isset($rated[$s['session_id']]));
        }
    }
    $b->flush();
    $pdo->commit();
    out('  notifications: ' . number_format($b->total) . ' (all Read/Sent except the last few days of in-app items)');
}

// ═════════════════════════════════════════════════════════════
// Workout programs, testimonials, caches
// ═════════════════════════════════════════════════════════════

function generatePrograms(array $M): void {
    $active = array_values(array_filter($M, fn($m) => $m['active']));
    $split = [2 => 'full_body', 3 => 'full_body', 4 => 'upper_lower', 5 => 'ppl', 6 => 'bro_split'];
    $ok = 0;
    foreach ($active as $k => $m) {
        // The app's own builder (autoGenerateWorkoutForMember → buildWorkoutProgramFromTemplate), as on approval
        if (autoGenerateWorkoutForMember($m['member_id'], $split[$m['wdays']] ?? null)) $ok++;
        if ($k % 25 === 24 || $k === count($active) - 1) progress('programs', $k + 1, count($active));
    }
    $ids = demoIdList(array_column($M, 'member_id'));
    exec_sql("UPDATE workout_programs SET is_demo = 1 WHERE member_id IN ($ids)");
    exec_sql("UPDATE workout_days wd JOIN workout_programs wp ON wp.program_id = wd.program_id SET wd.is_demo = 1 WHERE wp.member_id IN ($ids)");
    exec_sql("UPDATE workout_exercises we JOIN workout_days wd ON wd.day_id = we.day_id JOIN workout_programs wp ON wp.program_id = wd.program_id
              SET we.is_demo = 1 WHERE wp.member_id IN ($ids)");
    exec_sql("UPDATE member_workout_cycles SET is_demo = 1 WHERE member_id IN ($ids)");
    exec_sql("UPDATE member_workout_status SET is_demo = 1 WHERE member_id IN ($ids)");
    out("  programs built: $ok / " . count($active) . ' active members');
}

/** Published homepage testimonials: point each at a seeded 4–5★ positive rating of the right trainer / branch. */
function relinkTestimonials(array $T): void {
    global $BRANCHES;
    $used = [];
    $byFirst = []; foreach ($T as $t) $byFirst[strtolower($t['first'])] = $t;
    foreach (rows("SELECT testimonial_id, source, trainer_id, rating_id, gym_sentiment_id, display_text FROM homepage_testimonials ORDER BY testimonial_id") as $h) {
        if ($h['source'] === 'trainer' && !$h['rating_id']) {
            $tid = (int)$h['trainer_id'];
            if (!$tid && preg_match('/\b([A-Z][a-z]+)\'s\b/', $h['display_text'], $mm) && isset($byFirst[strtolower($mm[1])])) $tid = $byFirst[strtolower($mm[1])]['trainer_id'];
            if (!$tid) continue;
            $row = rows("SELECT rating_id FROM session_ratings WHERE trainer_id = ? AND is_demo = 1 AND rating >= 4 AND sentiment_label = 'Positive'
                         AND is_hidden = 0 AND rating_id NOT IN (" . demoIdList(array_keys($used)) . ") ORDER BY rating DESC, rated_at DESC LIMIT 1", [$tid]);
            if ($row) { exec_sql("UPDATE homepage_testimonials SET rating_id = ?, trainer_id = ? WHERE testimonial_id = ?", [$row[0]['rating_id'], $tid, $h['testimonial_id']]); $used[$row[0]['rating_id']] = 1; }
        } elseif ($h['source'] === 'gym' && !$h['gym_sentiment_id']) {
            $branch = stripos($h['display_text'], 'annex') !== false ? (int)($BRANCHES[1]['branch_id'] ?? 0) : (stripos($h['display_text'], 'main') !== false ? (int)$BRANCHES[0]['branch_id'] : 0);
            $row = rows("SELECT gs.gym_sentiment_id FROM gym_sentiment gs JOIN members m ON m.member_id = gs.member_id JOIN users u ON u.user_id = m.user_id
                         WHERE gs.is_demo = 1 AND gs.rating = 5 AND gs.sentiment_label = 'Positive' AND (? = 0 OR u.branch_id = ?)
                         AND gs.gym_sentiment_id NOT IN (SELECT COALESCE(gym_sentiment_id, 0) FROM homepage_testimonials)
                         ORDER BY gs.created_at DESC LIMIT 1", [$branch, $branch]);
            if ($row) exec_sql("UPDATE homepage_testimonials SET gym_sentiment_id = ? WHERE testimonial_id = ?", [$row[0]['gym_sentiment_id'], $h['testimonial_id']]);
        }
    }
    out('  ' . scalar("SELECT COUNT(*) FROM homepage_testimonials WHERE (source = 'trainer' AND rating_id IS NOT NULL) OR (source = 'gym' AND gym_sentiment_id IS NOT NULL)")
        . ' / ' . scalar("SELECT COUNT(*) FROM homepage_testimonials") . ' testimonials linked');
}

function rebuildCaches(array $T): void {
    require_once JC_ROOT . '/includes/trainer_performance_functions.php';
    require_once JC_ROOT . '/includes/feedback_intelligence.php';
    $tids = demoIdList(array_column($T, 'trainer_id'));
    exec_sql("DELETE FROM trainer_ratings WHERE trainer_id IN ($tids)");
    $r = recalcAllTrainerRatings();
    exec_sql("UPDATE trainer_ratings SET is_demo = 1 WHERE trainer_id IN ($tids)");
    exec_sql("UPDATE trainer_performance_snapshots SET is_demo = 1 WHERE trainer_id IN ($tids)");
    out('  trainer_ratings recalculated: ' . json_encode($r));
    // Monthly feedback summaries: the cron's two months + the ten before them, so the history isn't empty
    $res = fiGenerateSummariesForActivePeriods();
    $gen = $res['generated']; $err = $res['errors'];
    for ($k = 2; $k <= 11; $k++) {
        $start = date('Y-m-01', strtotime(date('Y-m-01') . " -$k months")); $end = date('Y-m-t', strtotime($start));
        $len = strtotime($end) - strtotime($start);
        $pS = date('Y-m-d', strtotime($start) - $len - 86400); $pE = date('Y-m-d', strtotime($start) - 86400);
        try { fiGenerateAndSaveSummary('gym', null, 'month', $start, $end, 'JC Fitness', fiAggregateGymFeedback($pS, $pE)); $gen++; } catch (Throwable $e) { $err++; }
        foreach ($T as $t) {
            try { fiGenerateAndSaveSummary('trainer', $t['trainer_id'], 'month', $start, $end, $t['first'] . ' ' . $t['last'], fiAggregateTrainerFeedback($t['trainer_id'], $pS, $pE)); $gen++; }
            catch (Throwable $e) { $err++; }
        }
    }
    exec_sql("UPDATE ai_feedback_summaries SET is_demo = 1");
    out("  feedback summaries: $gen generated, $err errors");
}
