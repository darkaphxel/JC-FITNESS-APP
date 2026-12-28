<?php
// ============================================================================
// PT PACKAGES — personal-training sessions sold apart from the membership
// (the price list's "Step 2": 1 / 12 / 30 / 60 sessions), each with the
// trainer who coaches them.
//
//   pt_packages         the catalog (Settings › Payment plans › PT packages)
//   member_pt_packages  what a member bought: package, trainer, sessions used,
//                       the payment (payments.payment_category = 'PT Package')
//   sessions.pt_package_id  the package a completed session used
//
// Life of a purchase:
//   Pending    a member bought online (GCash / bank) — waits for the BA to
//              verify the payment on Payments; rejecting it cancels it
//   Active     paid (counter sale, or verified): the trainer becomes the
//              member's trainer and books their sessions
//   Completed  every session used · Expired  past its use-by date ·
//   Cancelled  the payment was rejected
// A completed session (SessionService::completeSessionEffects) uses one session
// of the member's oldest active package — the same trainer's first.
//
// Trainer access — Sessions, trainer chat, ratings, unlimited plan refreshes —
// used to come only with a Premium plan (features.trainer_sessions > 0). Since
// the 2026-10-18 price list it comes from an active PT package with sessions
// left; members still on an old Premium plan keep it until that plan ends.
// jcTrainerAccessSql() / jcMemberHasTrainerAccess() are that one rule.
// ============================================================================

require_once __DIR__ . '/plan_pricing.php';   // sets up the tables (pricing_schema.php) and the plan helpers
require_once __DIR__ . '/discounts.php';      // member_pt_packages.validity_days / import_batch_id (set up there)

const JC_PT_STATUSES = ['Pending', 'Active', 'Completed', 'Expired', 'Cancelled'];
const JC_PT_LOW_LEFT = 2;   // "sessions running low" notice at this many left
const JC_PT_MAX_MONTHS = 12;            // the counter sells a package for 1–12 months at once
const JC_PT_MAX_CUSTOM_SESSIONS = 200;  // …or any number of sessions up to this

/** True once the PT tables exist and payments can be filed as 'PT Package'. */
function jcPtReady(): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    if (!jcPricingReady()) return $ready = false;
    try {
        $col = Database::getInstance()->query("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
                                               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'payment_category'")->single();
        $ready = $col && stripos((string)$col['COLUMN_TYPE'], 'PT Package') !== false;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

// ── Catalog ─────────────────────────────────────────────────────────────

/**
 * PT packages on sale (or all, for Settings), in display order. Row: package_id, name,
 * sessions, price, per_session, save (vs buying single sessions), validity_days|null, active.
 */
function jcPtPackagesOnSale(bool $all = false): array {
    static $cache = [];
    $k = $all ? 'all' : 'sale';
    if (isset($cache[$k])) return $cache[$k];
    if (!jcPricingReady()) return $cache[$k] = [];
    try {
        $rows = Database::getInstance()->query("SELECT package_id, package_name, sessions, price, validity_days, is_active, display_order
                                                FROM pt_packages " . ($all ? '' : 'WHERE is_active = 1 ') . "
                                                ORDER BY display_order ASC, sessions ASC, package_id ASC")->resultSet();
    } catch (Throwable $e) {
        error_log('jcPtPackagesOnSale: ' . $e->getMessage());
        return $cache[$k] = [];
    }
    $single = null;   // price of one session: the cheapest 1-session package on sale
    foreach ($rows as $r) {
        if ((int)$r['sessions'] === 1 && (int)$r['is_active'] === 1 && ($single === null || (float)$r['price'] < $single)) $single = (float)$r['price'];
    }
    $out = [];
    foreach ($rows as $r) {
        $n = max(1, (int)$r['sessions']); $price = round((float)$r['price'], 2);
        $out[] = [
            'package_id'    => (int)$r['package_id'],
            'name'          => (string)$r['package_name'],
            'sessions'      => $n,
            'price'         => $price,
            'per_session'   => round($price / $n, 2),
            'save'          => $single !== null && $n > 1 ? max(0.0, round($single * $n - $price, 2)) : 0.0,
            'validity_days' => $r['validity_days'] !== null ? (int)$r['validity_days'] : null,
            'active'        => (int)$r['is_active'] === 1,
            'order'         => (int)$r['display_order'],
        ];
    }
    return $cache[$k] = $out;
}

/** One package from the catalog (on sale only unless $any). */
function jcPtPackage(int $packageId, bool $any = false): ?array {
    foreach (jcPtPackagesOnSale($any) as $p) if ($p['package_id'] === $packageId) return $p;
    return null;
}

/** "12 sessions" — how a package reads in a sentence. */
function jcPtSessionsText(int $n): string {
    return $n . ' session' . ($n === 1 ? '' : 's');
}

/**
 * What the counter sells, priced — the one rule for the Sell PT dialog and the server:
 *   a package for N months   sessions = the package's × N, price = its price × N
 *                            ("12 sessions × 3 months" = 36 sessions, ₱34,800)
 *   any number of sessions   priced at the per-session rate of the biggest package on sale with
 *                            that many sessions or fewer (20 sessions at the 12-session rate =
 *                            ₱19,333), rounded to the peso; below the smallest package, its rate
 * A discount then adjusts either (includes/payment_proofs.php jcReadAdjustment).
 * Returns ['package_id' (the package, or the one whose rate was used), 'name', 'sessions', 'price',
 *          'per_session', 'months', 'custom' => bool, 'rate_from' => package name, 'validity_days' => ?int]
 * or null when it can't be sold (no such package on sale, out of range).
 */
function jcPtQuote(int $packageId, int $months = 1, int $customSessions = 0): ?array {
    $list = jcPtPackagesOnSale();
    if ($customSessions > 0) {
        if ($customSessions > JC_PT_MAX_CUSTOM_SESSIONS || !$list) return null;
        $rate = null;
        foreach ($list as $p) {
            if ($p['sessions'] > $customSessions) continue;
            if ($rate === null || $p['sessions'] > $rate['sessions'] || ($p['sessions'] === $rate['sessions'] && $p['per_session'] < $rate['per_session'])) $rate = $p;
        }
        if ($rate === null) foreach ($list as $p) if ($rate === null || $p['sessions'] < $rate['sessions']) $rate = $p;
        $price = (float)round($customSessions * $rate['price'] / $rate['sessions']);
        return ['package_id' => $rate['package_id'], 'name' => jcPtSessionsText($customSessions) . ' (custom)', 'sessions' => $customSessions,
                'price' => $price, 'per_session' => round($price / $customSessions, 2), 'months' => 1, 'custom' => true,
                'rate_from' => $rate['name'], 'validity_days' => $rate['validity_days']];
    }
    $pkg = jcPtPackage($packageId);
    if (!$pkg || $months < 1 || $months > JC_PT_MAX_MONTHS) return null;
    return ['package_id' => $pkg['package_id'], 'name' => $months > 1 ? $pkg['name'] . ' × ' . $months . ' months' : $pkg['name'],
            'sessions' => $pkg['sessions'] * $months, 'price' => round($pkg['price'] * $months, 2), 'per_session' => $pkg['per_session'],
            'months' => $months, 'custom' => false, 'rate_from' => $pkg['name'],
            'validity_days' => $pkg['validity_days'] !== null ? min(65535, $pkg['validity_days'] * $months) : null];
}

/** "PT package · 12 sessions" (+ " · Coach Ana Reyes"). */
function jcPtLabel(?string $packageName, ?int $sessions = null, ?string $trainer = null): string {
    $what = $sessions ? jcPtSessionsText((int)$sessions) : trim((string)$packageName);
    return 'PT package' . ($what !== '' ? ' · ' . $what : '') . ($trainer ? ' · ' . trim($trainer) : '');
}

// ── Branch trainers (the sale dialog, the member's online purchase) ─────

/** Active trainers of a branch: trainer_id, name, photo (users.profile_photo), specialization, years, active_members, on_leave. */
function jcPtBranchTrainers(int $branchId): array {
    if ($branchId <= 0) return [];
    try {
        return Database::getInstance()->query("
            SELECT t.trainer_id, TRIM(CONCAT(u.first_name, ' ', u.last_name)) AS name, t.years_experience AS years, u.profile_photo AS photo,
                   (SELECT GROUP_CONCAT(specialization_name ORDER BY FIELD(proficiency_level,'Primary','Secondary','Certified'), specialization_name SEPARATOR ', ')
                      FROM trainer_specializations WHERE trainer_id = t.trainer_id) AS specialization,
                   (SELECT COUNT(*) FROM members WHERE primary_trainer_id = t.trainer_id AND membership_status = 'Active') AS active_members,
                   ((SELECT COUNT(*) FROM trainer_timeoff_requests
                      WHERE trainer_id = t.trainer_id AND status = 'Approved' AND CURDATE() BETWEEN start_date AND end_date) > 0) AS on_leave
            FROM trainers t
            JOIN users u ON u.user_id = t.user_id
            WHERE t.branch_id = :b AND t.is_active = 1 AND u.is_active = 1
            ORDER BY name")->bind(':b', $branchId)->resultSet();
    } catch (Throwable $e) {
        // trainer_timeoff_requests missing on an old copy: same list without the leave flag
        return Database::getInstance()->query("
            SELECT t.trainer_id, TRIM(CONCAT(u.first_name, ' ', u.last_name)) AS name, t.years_experience AS years, NULL AS photo,
                   NULL AS specialization, 0 AS active_members, 0 AS on_leave
            FROM trainers t JOIN users u ON u.user_id = t.user_id
            WHERE t.branch_id = :b AND t.is_active = 1 ORDER BY name")->bind(':b', $branchId)->resultSet();
    }
}

// ── A member's packages ─────────────────────────────────────────────────

/** SQL (alias $a = member_pt_packages): a package the member can train on now. */
function jcPtActiveSql(string $a = 'mpp'): string {
    return "({$a}.status = 'Active' AND {$a}.sessions_used < {$a}.sessions_total AND ({$a}.expires_on IS NULL OR {$a}.expires_on >= CURDATE()))";
}

/**
 * A member's packages, newest first: member_package_id, package_name, sessions_total, sessions_used,
 * left, price, status (Expired is worked out from expires_on), trainer_id, trainer_name, payment_id,
 * receipt_number, payment_status, activated_at, expires_on, created_at.
 */
function jcMemberPtPackages(int $memberId, ?array $statuses = null): array {
    if (!jcPricingReady() || $memberId <= 0) return [];
    $rows = Database::getInstance()->query("
        SELECT mpp.*, TRIM(CONCAT(tu.first_name, ' ', tu.last_name)) AS trainer_name,
               p.receipt_number, p.payment_status, p.amount AS amount_paid
        FROM member_pt_packages mpp
        LEFT JOIN trainers t ON t.trainer_id = mpp.trainer_id
        LEFT JOIN users tu ON tu.user_id = t.user_id
        LEFT JOIN payments p ON p.payment_id = mpp.payment_id
        WHERE mpp.member_id = :m
        ORDER BY mpp.created_at DESC, mpp.member_package_id DESC")->bind(':m', $memberId)->resultSet();
    $out = [];
    foreach ($rows as $r) {
        $st = $r['status'];
        if ($st === 'Active' && !empty($r['expires_on']) && $r['expires_on'] < date('Y-m-d')) $st = 'Expired';
        if ($statuses !== null && !in_array($st, $statuses, true)) continue;
        $r['status'] = $st;
        $r['left']   = max(0, (int)$r['sessions_total'] - (int)$r['sessions_used']);
        $out[] = $r;
    }
    return $out;
}

/**
 * The member's PT at a glance: active (packages with sessions left), left (total), pending
 * (bought online, waiting for verification), trainer_id / trainer_name (of the newest active
 * package), booked (upcoming sessions already on the calendar), next_expiry (Y-m-d|null).
 */
function jcMemberPtSummary(int $memberId): array {
    $all = jcMemberPtPackages($memberId);
    $active = array_values(array_filter($all, fn($r) => $r['status'] === 'Active' && $r['left'] > 0));
    $pending = array_values(array_filter($all, fn($r) => $r['status'] === 'Pending'));
    $left = array_sum(array_column($active, 'left'));
    $booked = 0;
    if ($memberId > 0) {
        try {
            $booked = (int)Database::getInstance()->query("SELECT COUNT(*) AS c FROM sessions
                WHERE member_id = :m AND status IN ('Scheduled','Confirmed')
                  AND (session_date > CURDATE() OR (session_date = CURDATE() AND end_time > CURTIME()))")->bind(':m', $memberId)->single()['c'];
        } catch (Throwable $e) { $booked = 0; }
    }
    $expiries = array_filter(array_column($active, 'expires_on'));
    sort($expiries);
    return [
        'active'       => $active,
        'pending'      => $pending,
        'history'      => $all,
        'left'         => (int)$left,
        'total'        => (int)array_sum(array_column($active, 'sessions_total')),
        'used'         => (int)array_sum(array_column($active, 'sessions_used')),
        'booked'       => $booked,
        'trainer_id'   => $active ? (int)$active[0]['trainer_id'] : null,
        'trainer_name' => $active ? (string)$active[0]['trainer_name'] : null,
        'next_expiry'  => $expiries ? $expiries[0] : null,
    ];
}

// ── Trainer access (the old "Premium" rule) ─────────────────────────────

/** SQL: the member's plan is an old Premium plan (alias $mp = membership_plans). */
function jcLegacyPremiumSql(string $mp = 'mp'): string {
    return "COALESCE(JSON_EXTRACT({$mp}.features, '$.trainer_sessions'), 0) > 0";
}

/**
 * SQL boolean: the member (alias $m = members, $mp = their membership_plans row, joined
 * by the caller — LEFT JOIN is fine) may train with a trainer: an active PT package with
 * sessions left, or an old Premium plan.
 */
function jcTrainerAccessSql(string $m = 'm', string $mp = 'mp'): string {
    $legacy = jcLegacyPremiumSql($mp);
    if (!jcPricingReady()) return "($legacy)";
    return "($legacy OR EXISTS (SELECT 1 FROM member_pt_packages ta WHERE ta.member_id = {$m}.member_id AND " . jcPtActiveSql('ta') . "))";
}

/**
 * Why the member has a trainer: ['access' => bool, 'via' => 'pt'|'plan'|null, 'left' => sessions left
 * (PT) or null, 'pending' => PT bought online and waiting for verification].
 */
function jcMemberTrainerAccess(int $memberId): array {
    static $cache = [];
    if (isset($cache[$memberId])) return $cache[$memberId];
    $out = ['access' => false, 'via' => null, 'left' => null, 'pending' => 0];
    if ($memberId <= 0) return $out;
    $db = Database::getInstance();
    $row = $db->query("SELECT mp.features FROM members m LEFT JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
                       WHERE m.member_id = :m")->bind(':m', $memberId)->single();
    $legacy = $row && (int)(jcPlanJson($row['features'] ?? null)['trainer_sessions'] ?? 0) > 0;
    if (jcPricingReady()) {
        $pt = $db->query("SELECT COALESCE(SUM(CASE WHEN " . jcPtActiveSql('mpp') . " THEN mpp.sessions_total - mpp.sessions_used END), 0) AS left_n,
                                 COALESCE(SUM(mpp.status = 'Pending'), 0) AS pending_n
                          FROM member_pt_packages mpp WHERE mpp.member_id = :m")->bind(':m', $memberId)->single();
        $left = (int)($pt['left_n'] ?? 0);
        $out['pending'] = (int)($pt['pending_n'] ?? 0);
        if ($left > 0) { $out['access'] = true; $out['via'] = 'pt'; $out['left'] = $left; }
    }
    if (!$out['access'] && $legacy) { $out['access'] = true; $out['via'] = 'plan'; }
    return $cache[$memberId] = $out;
}

function jcMemberHasTrainerAccess(int $memberId): bool {
    return jcMemberTrainerAccess($memberId)['access'];
}

/**
 * Trained with a coach through PT before: a package that was active (Active, Completed or
 * Expired). Once every session is used up the member still keeps their Sessions history and
 * can rate the sessions they had (jcSessionRatable) — only new bookings and chat need PT left.
 */
function jcMemberHadPt(int $memberId): bool {
    if ($memberId <= 0 || !jcPricingReady()) return false;
    try {
        return (bool)Database::getInstance()->query("SELECT 1 AS x FROM member_pt_packages
                                                     WHERE member_id = :m AND status IN ('Active', 'Completed', 'Expired') LIMIT 1")
                                            ->bind(':m', $memberId)->single();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Can the member rate this completed session? With trainer access, any of them; otherwise
 * the ones that used one of their PT sessions (sessions.pt_package_id) — so the session that
 * used up a package can still be rated. $session needs pt_package_id when the schema has it.
 */
function jcSessionRatable(int $memberId, array $session): bool {
    return jcMemberHasTrainerAccess($memberId) || !empty($session['pt_package_id']);
}

// ── Payments lists ──────────────────────────────────────────────────────

/** Joins for a payments list (alias p): the PT package a payment bought and its trainer. '' before setup. */
function jcPtPayJoin(): string {
    return jcPricingReady() ? " LEFT JOIN member_pt_packages mpp ON mpp.payment_id = p.payment_id
                                LEFT JOIN trainers ptt ON ptt.trainer_id = mpp.trainer_id
                                LEFT JOIN users ptu ON ptu.user_id = ptt.user_id" : '';
}
/** Columns that go with jcPtPayJoin(): pt_package_id, pt_package_name, pt_sessions, pt_used, pt_status, pt_trainer_id, pt_trainer_name. */
function jcPtPayCols(): string {
    return jcPricingReady()
        ? ", mpp.member_package_id AS pt_package_id, mpp.package_name AS pt_package_name, mpp.sessions_total AS pt_sessions,
             mpp.sessions_used AS pt_used, mpp.status AS pt_status, mpp.trainer_id AS pt_trainer_id,
             TRIM(CONCAT(ptu.first_name, ' ', ptu.last_name)) AS pt_trainer_name"
        : ", NULL AS pt_package_id, NULL AS pt_package_name, NULL AS pt_sessions, NULL AS pt_used, NULL AS pt_status,
             NULL AS pt_trainer_id, NULL AS pt_trainer_name";
}

// ── Selling a package ───────────────────────────────────────────────────

/** A receipt number not used yet (payments.receipt_number is UNIQUE). */
function jcPtNewReceipt(): string {
    $db = Database::getInstance();
    for ($i = 0; $i < 20; $i++) {
        $r = 'RCT-' . date('Y') . '-' . random_int(100000, 999999);
        if (!$db->query("SELECT 1 FROM payments WHERE receipt_number = :r LIMIT 1")->bind(':r', $r)->single()) return $r;
    }
    return 'RCT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(5)));
}

/**
 * Records a PT package purchase: the payment (category 'PT Package', no plan) and the
 * member's package. No transaction of its own — call it inside one. A Completed payment
 * activates the package at once (jcPtActivate()).
 * $o: member_id, package (jcPtPackage row, or a jcPtQuote() — package × months / custom sessions,
 *     with its own validity_days), trainer_id, method, reference, proof (path|null),
 *     status 'Pending'|'Completed', adjustment ['amount' => signed ₱, 'reason' => ?string],
 *     user_id (who recorded it), payment_date (Y-m-d, default today), notes
 * Returns payment_id, member_package_id, receipt, amount, package.
 */
function jcPtCreatePurchase(array $o): array {
    $db  = Database::getInstance();
    $pkg = $o['package'];
    $adj = round((float)($o['adjustment']['amount'] ?? 0), 2);
    $why = $adj != 0 ? ($o['adjustment']['reason'] ?? null) : null;
    $amount  = round($pkg['price'] + $adj, 2);
    $done    = ($o['status'] ?? 'Pending') === 'Completed';
    $uid     = (int)($o['user_id'] ?? 0) ?: null;
    $receipt = jcPtNewReceipt();
    $db->query("INSERT INTO payments
                    (member_id, payment_category, receipt_number, amount, list_price, fee_amount, adjustment_amount, adjustment_reason,
                     adjusted_by, adjusted_at, payment_date, payment_method, payment_status, proof_of_payment, plan_id,
                     reference_number, notes, processed_by, created_by, verified_by, verified_at, created_at)
                VALUES (:mid, 'PT Package', :rcpt, :amt, :list, 0, :adj, :why,
                        :aby, :aat, :pdate, :method, :status, :proof, NULL,
                        :ref, :notes, :uid, :uid2, :vby, :vat, NOW())")
       ->bind(':mid', (int)$o['member_id'])->bind(':rcpt', $receipt)->bind(':amt', $amount)->bind(':list', $pkg['price'])
       ->bind(':adj', $adj)->bind(':why', $why)->bind(':aby', $adj != 0 ? $uid : null)->bind(':aat', $adj != 0 ? date('Y-m-d H:i:s') : null)
       ->bind(':pdate', $o['payment_date'] ?? date('Y-m-d'))->bind(':method', $o['method'])->bind(':status', $done ? 'Completed' : 'Pending')
       ->bind(':proof', $o['proof'] ?? null)->bind(':ref', ($o['reference'] ?? '') !== '' ? $o['reference'] : null)
       ->bind(':notes', ($o['notes'] ?? '') !== '' ? $o['notes'] : null)->bind(':uid', $uid)->bind(':uid2', $uid)
       ->bind(':vby', $done ? $uid : null)->bind(':vat', $done ? date('Y-m-d H:i:s') : null)
       ->execute();
    $paymentId = (int)$db->lastInsertId();

    $ownValidity = jcDiscountsReady();   // member_pt_packages.validity_days: this purchase's use-by days (package × months)
    $db->query("INSERT INTO member_pt_packages
                    (member_id, trainer_id, package_id, package_name, sessions_total, sessions_used, price, payment_id, status, created_by, created_at"
                    . ($ownValidity ? ', validity_days' : '') . ")
                VALUES (:mid, :tid, :pid, :name, :n, 0, :price, :pay, 'Pending', :uid, NOW()" . ($ownValidity ? ', :vd' : '') . ")")
       ->bind(':mid', (int)$o['member_id'])->bind(':tid', (int)$o['trainer_id'] ?: null)->bind(':pid', $pkg['package_id'])
       ->bind(':name', $pkg['name'])->bind(':n', $pkg['sessions'])->bind(':price', $pkg['price'])->bind(':pay', $paymentId)->bind(':uid', $uid);
    if ($ownValidity) $db->bind(':vd', isset($pkg['validity_days']) && $pkg['validity_days'] !== null ? (int)$pkg['validity_days'] : null);
    $db->execute();
    $mppId = (int)$db->lastInsertId();
    if ($done) jcPtActivate($paymentId, (int)$uid);
    return ['payment_id' => $paymentId, 'member_package_id' => $mppId, 'receipt' => $receipt, 'amount' => $amount, 'package' => $pkg];
}

/**
 * Activates the package a payment bought, once it's paid (counter sale, or verified on
 * Payments): Active from today (+ its use-by date), the package's trainer becomes the
 * member's trainer (their other active sessions move along with them), and the member and
 * the trainer are told. No transaction of its own. Returns the package row, or null when the
 * payment bought no package (or it's no longer Pending).
 */
function jcPtActivate(int $paymentId, int $byUserId): ?array {
    $db = Database::getInstance();
    // the purchase's own use-by days (package × months) when it has them, else the package's
    $validity = jcDiscountsReady() ? 'COALESCE(mpp.validity_days, pk.validity_days)' : 'pk.validity_days';
    $pk = $db->query("SELECT mpp.*, {$validity} AS validity_days, m.user_id AS member_user_id, m.primary_trainer_id,
                             TRIM(CONCAT(mu.first_name, ' ', mu.last_name)) AS member_name
                      FROM member_pt_packages mpp
                      JOIN members m ON m.member_id = mpp.member_id
                      JOIN users mu ON mu.user_id = m.user_id
                      LEFT JOIN pt_packages pk ON pk.package_id = mpp.package_id
                      WHERE mpp.payment_id = :p FOR UPDATE")->bind(':p', $paymentId)->single();
    if (!$pk || $pk['status'] !== 'Pending') return null;
    $expires = !empty($pk['validity_days']) ? date('Y-m-d', strtotime('+' . (int)$pk['validity_days'] . ' days')) : null;
    $db->query("UPDATE member_pt_packages SET status = 'Active', activated_at = NOW(), expires_on = :e WHERE member_package_id = :id")
       ->bind(':e', $expires)->bind(':id', (int)$pk['member_package_id'])->execute();
    $pk['status'] = 'Active'; $pk['expires_on'] = $expires;

    $trainerName = '';
    if (!empty($pk['trainer_id'])) {
        $t = $db->query("SELECT t.user_id, TRIM(CONCAT(u.first_name, ' ', u.last_name)) AS name FROM trainers t JOIN users u ON u.user_id = t.user_id
                         WHERE t.trainer_id = :t")->bind(':t', (int)$pk['trainer_id'])->single();
        $trainerName = (string)($t['name'] ?? '');
        $changed = (int)$pk['primary_trainer_id'] !== (int)$pk['trainer_id'];
        if ($changed) {
            // the after_trainer_assignment trigger tells the new trainer ("New member assigned")
            jcPtAssignTrainer((int)$pk['member_id'], (int)$pk['trainer_id'], $byUserId,
                              'PT package: ' . jcPtSessionsText((int)$pk['sessions_total']), (int)$pk['primary_trainer_id'] ?: null);
        }
        // one trainer at a time: the member's other active sessions go with them to this trainer
        $db->query("UPDATE member_pt_packages SET trainer_id = :t WHERE member_id = :m AND member_package_id <> :id AND " . jcPtActiveSql('member_pt_packages'))
           ->bind(':t', (int)$pk['trainer_id'])->bind(':m', (int)$pk['member_id'])->bind(':id', (int)$pk['member_package_id'])->execute();
        if ($t && !$changed) {
            jcPtNotify((int)$t['user_id'], 'New PT client: ' . $pk['member_name'],
                $pk['member_name'] . ' bought ' . jcPtSessionsText((int)$pk['sessions_total']) . ' of personal training with you'
                . ($expires ? ' (use by ' . date('M j, Y', strtotime($expires)) . ')' : '') . '. Book their first session from My Members.',
                'trainer_assignment', (int)$pk['member_id']);
        }
    }
    jcPtNotify((int)$pk['member_user_id'], 'Your PT package is active',
        'You have ' . jcPtSessionsText((int)$pk['sessions_total']) . ' of personal training' . ($trainerName ? ' with ' . $trainerName : '')
        . '. Your trainer will book your sessions with you' . ($expires ? ' — use them by ' . date('M j, Y', strtotime($expires)) : '') . '.',
        'pt_package', (int)$pk['member_package_id']);
    return $pk;
}

/** A rejected payment cancels the package it would have bought. No transaction of its own. */
function jcPtCancelForPayment(int $paymentId, string $reason = ''): void {
    if (!jcPricingReady()) return;
    Database::getInstance()->query("UPDATE member_pt_packages SET status = 'Cancelled', cancelled_at = NOW(),
                                           notes = TRIM(CONCAT(COALESCE(notes, ''), :n))
                                    WHERE payment_id = :p AND status = 'Pending'")
        ->bind(':n', $reason !== '' ? ' Payment rejected: ' . mb_substr($reason, 0, 180) : ' Payment rejected.')
        ->bind(':p', $paymentId)->execute();
}

/**
 * Makes $trainerId the member's trainer (members.primary_trainer_id), logged like a BA's manual
 * assignment. The after_trainer_assignment trigger cancels upcoming sessions with the old
 * trainer and tells the new one. No transaction of its own.
 */
function jcPtAssignTrainer(int $memberId, int $trainerId, int $byUserId, string $reason, ?int $oldTrainerId): void {
    $db = Database::getInstance();
    $db->query("UPDATE members SET primary_trainer_id = :t, assignment_status = 'Assigned', assigned_by = :u,
                       assigned_at = NOW(), last_assignment_note = :r
                WHERE member_id = :m")
       ->bind(':t', $trainerId)->bind(':u', $byUserId ?: null)->bind(':r', $reason)->bind(':m', $memberId)->execute();
    try {
        $db->query("INSERT INTO trainer_assignment_log (member_id, old_trainer_id, new_trainer_id, action_type, reason, performed_by, performed_at)
                    VALUES (:m, :old, :new, :type, :r, :u, NOW())")
           ->bind(':m', $memberId)->bind(':old', $oldTrainerId)->bind(':new', $trainerId)
           ->bind(':type', $oldTrainerId ? 'Reassign' : 'Manual Assign')->bind(':r', $reason)->bind(':u', $byUserId ?: null)->execute();
    } catch (Throwable $e) {
        error_log('PT trainer assignment log: ' . $e->getMessage());   // the log table's enum may differ on an old copy
    }
}

/** In-app notice (Pending = unread). Never throws. */
function jcPtNotify(int $userId, string $subject, string $message, string $refType, int $refId): void {
    if ($userId <= 0) return;
    try {
        Database::getInstance()->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                                        VALUES (:u, 'In-App', :s, :m, :t, :r, 'Pending', NOW())")
            ->bind(':u', $userId)->bind(':s', $subject)->bind(':m', $message)->bind(':t', $refType)->bind(':r', $refId)->execute();
    } catch (Throwable $e) {
        error_log('PT notice: ' . $e->getMessage());
    }
}

// ── Using sessions ──────────────────────────────────────────────────────

/** sessions_used = the completed sessions linked to the package; Completed once all are used. */
function jcPtRecount(int $memberPackageId): ?array {
    $db = Database::getInstance();
    $db->query("UPDATE member_pt_packages mpp
                SET mpp.sessions_used = LEAST(mpp.sessions_total,
                        (SELECT COUNT(*) FROM sessions s WHERE s.pt_package_id = mpp.member_package_id AND s.status = 'Completed'))
                WHERE mpp.member_package_id = :id")->bind(':id', $memberPackageId)->execute();
    $db->query("UPDATE member_pt_packages SET status = 'Completed', completed_at = COALESCE(completed_at, NOW())
                WHERE member_package_id = :id AND status = 'Active' AND sessions_used >= sessions_total")->bind(':id', $memberPackageId)->execute();
    return $db->query("SELECT * FROM member_pt_packages WHERE member_package_id = :id")->bind(':id', $memberPackageId)->single() ?: null;
}

/**
 * A completed session uses one session of the member's PT package: the oldest active package,
 * this trainer's first. Members on an old Premium plan (no package) use nothing. Called from
 * SessionService::completeSessionEffects() inside its caller's transaction; never throws.
 * Returns ['member_package_id', 'left', 'sessions_total'] or null when nothing was used.
 */
function jcPtUseSession(array $session): ?array {
    if (!jcPricingReady() || empty($session['session_id']) || empty($session['member_id'])) return null;
    try {
        $db  = Database::getInstance();
        $cur = $db->query("SELECT pt_package_id FROM sessions WHERE session_id = :s")->bind(':s', (int)$session['session_id'])->single();
        if (!empty($cur['pt_package_id'])) return null;   // already counted
        $pk = $db->query("SELECT member_package_id FROM member_pt_packages mpp
                          WHERE mpp.member_id = :m AND " . jcPtActiveSql('mpp') . "
                          ORDER BY (mpp.trainer_id = :t) DESC, mpp.activated_at ASC, mpp.member_package_id ASC
                          LIMIT 1 FOR UPDATE")
                    ->bind(':m', (int)$session['member_id'])->bind(':t', (int)($session['trainer_id'] ?? 0))->single();
        if (!$pk) return null;
        $id = (int)$pk['member_package_id'];
        $db->query("UPDATE sessions SET pt_package_id = :p, session_credit_used = 1 WHERE session_id = :s")
           ->bind(':p', $id)->bind(':s', (int)$session['session_id'])->execute();
        $row  = jcPtRecount($id);
        $left = $row ? max(0, (int)$row['sessions_total'] - (int)$row['sessions_used']) : 0;
        if ($row && $left <= JC_PT_LOW_LEFT) {
            $uid = (int)($session['member_user_id'] ?? 0);
            if ($uid <= 0) $uid = (int)($db->query("SELECT user_id FROM members WHERE member_id = :m")->bind(':m', (int)$session['member_id'])->single()['user_id'] ?? 0);
            $others = (int)$db->query("SELECT COALESCE(SUM(sessions_total - sessions_used), 0) AS n FROM member_pt_packages mpp
                                        WHERE mpp.member_id = :m AND mpp.member_package_id <> :id AND " . jcPtActiveSql('mpp'))
                               ->bind(':m', (int)$session['member_id'])->bind(':id', $id)->single()['n'];
            if ($left + $others <= JC_PT_LOW_LEFT) {
                jcPtNotify($uid, $left + $others === 0 ? 'You\'ve used all your PT sessions' : 'PT sessions running low',
                    $left + $others === 0
                        ? 'That was the last session of your ' . jcPtSessionsText((int)$row['sessions_total']) . ' package. Buy another package in My Payments to keep training with your coach.'
                        : 'You have ' . jcPtSessionsText($left + $others) . ' of personal training left. Top up in My Payments so your sessions don\'t stop.',
                    'pt_package', $id);
            }
        }
        return ['member_package_id' => $id, 'left' => $left, 'sessions_total' => (int)($row['sessions_total'] ?? 0)];
    } catch (Throwable $e) {
        error_log('jcPtUseSession: ' . $e->getMessage());
        return null;
    }
}

/**
 * Can the trainer book one more session for this member? null = yes; otherwise why not.
 * Members on PT packages can have as many sessions on the calendar as they have sessions
 * left; old Premium-plan members aren't limited; anyone else needs a package first.
 */
function jcPtBookingError(int $memberId, int $extra = 1): ?string {
    if (!jcPricingReady()) return null;
    $acc = jcMemberTrainerAccess($memberId);
    if ($acc['via'] === 'plan') return null;
    if (!$acc['access']) {
        return $acc['pending'] > 0
            ? 'This member\'s PT package is still waiting for payment verification at the front desk.'
            : 'This member has no PT sessions left. The front desk can sell them a PT package.';
    }
    $s = jcMemberPtSummary($memberId);
    if ($s['booked'] + $extra > $s['left']) {
        return 'All of this member\'s PT sessions are already booked (' . jcPtSessionsText($s['left']) . ' left, '
             . $s['booked'] . ' on the calendar). Finish or cancel one first, or ask the front desk to add a package.';
    }
    return null;
}
