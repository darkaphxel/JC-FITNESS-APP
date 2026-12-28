<?php
// ============================================================================
// PLAN PRICING — which plans are on sale to whom, what a plan means (billing,
// contract, free months), and each member's contract. Shared by member
// payments (member/payments.php, the dashboard's renewal card, the expiry
// emails), staff payment screens, the sign-up form, the homepage and Reports.
//
// The price list (2026-10-18, includes/pricing_schema.php sets it up):
//   Monthly plans   paid every month while a contract runs (6 or 12 months)
//                   — metadata billing 'monthly', commitment_months
//   Paid in full    one payment for duration_months, free months included
//                   ("6+1") — billing 'full', bonus_months
//   One-time fees   joining fee + access card on a new member's first payment
//   PT packages     trainer sessions, sold apart (includes/pt_packages.php)
//
// Contracts (members.contract_*): when a membership payment is completed,
// jcContractApply() records what it started — a monthly plan's contract (its
// length and monthly rate), or a paid-in-full plan's term. While a monthly
// contract runs and months are still unpaid, the member can only pay that
// plan at that rate (jcContractLock()) — "nobody pays ₱1,800 for one month
// and leaves". The member's profile shows the progress.
//
// Special offers = payment_configurations.is_promo = 1, shown until
// promo_end_date, for new sign-ups only (sign-up form, BA Add Member, the
// homepage strip); existing members never pay one.
//
// Member-chosen lengths (payments.term_months, jcTermQuote) are from the old
// tier price list; payments made that way still verify and extend correctly.
// ============================================================================

require_once __DIR__ . '/pricing_schema.php';   // applies the price list to a database that doesn't have it yet (end of this file)

const JC_TERM_MAX_MONTHS     = 12;
const JC_OFFER_LIVE_SQL      = '(pc.promo_end_date IS NULL OR pc.promo_end_date >= CURDATE())';   // alias pc
const JC_OFFER_NEW_ONLY_MSG  = 'Special offers are for new sign-ups only. Choose one of the regular plans.';

function jcPlanJson($v): array {
    return is_array($v) ? $v : (json_decode((string)$v, true) ?: []);
}

/**
 * Clean, complete plan metadata. Unknown keys are kept.
 *   billing            'monthly' = paid every month while a contract runs · 'full' = paid in full
 *   duration_months    months one payment buys (monthly plans: 1)
 *   commitment_months  contract length (monthly: e.g. 6 / 12; paid in full: = duration)
 *   bonus_months       free months included in duration_months ("6+1" = 1)
 *   trainer_sessions   > 0 only on the old Premium plans; plan_type premium | basic
 */
function jcPlanMetaNormalize($meta): array {
    $meta    = jcPlanJson($meta);
    $billing = ($meta['billing'] ?? '') === 'monthly' ? 'monthly' : 'full';
    $months  = max(1, min(36, (int)($meta['duration_months'] ?? 1)));
    if ($billing === 'monthly') {
        $months = 1;
        $commit = max(1, min(36, (int)($meta['commitment_months'] ?? 1)));
        $bonus  = 0;
    } else {
        $bonus  = max(0, min($months - 1, (int)($meta['bonus_months'] ?? 0)));
        $commit = $months;
    }
    $sessions = max(0, (int)($meta['trainer_sessions'] ?? 0));
    $premium  = ($meta['plan_type'] ?? '') === 'premium' || $sessions > 0;
    if ($premium && $sessions === 0) $sessions = 2;   // the old Premium rule: a plan with a personal trainer
    return array_merge($meta, [
        'billing'           => $billing,
        'duration_months'   => $months,
        'commitment_months' => $commit,
        'bonus_months'      => $bonus,
        'trainer_sessions'  => $sessions,
        'plan_type'         => $premium ? 'premium' : 'basic',
    ]);
}

/** The plan fields every list shares, from a plan's metadata (+ its duration_months). */
function jcPlanShape(array $meta, $durationMonths = null): array {
    if ($durationMonths !== null && (int)$durationMonths > 0 && ($meta['billing'] ?? '') !== 'monthly') $meta['duration_months'] = (int)$durationMonths;
    $n = jcPlanMetaNormalize($meta);
    return [
        'months'      => (int)$n['duration_months'],
        'billing'     => $n['billing'],
        'commitment'  => (int)$n['commitment_months'],
        'bonus'       => (int)$n['bonus_months'],
        'contract'    => $n['billing'] === 'monthly' && (int)$n['commitment_months'] > 1,
        'premium'     => $n['plan_type'] === 'premium',
        'sessions'    => (int)$n['trainer_sessions'],
        'catalog_key' => (string)($n['catalog_key'] ?? ''),
    ];
}

/**
 * Plans on sale: active payment configurations linked to a membership plan, in
 * display order. $offers: 'none' = regular plans only; 'live' = plus special
 * offers that haven't ended. `amount` is what gets charged (monthly plans: per month).
 * Row: pc_id, plan_id, name, description, amount, months, billing, commitment, bonus,
 *      contract, premium, sessions, catalog_key, offer, offer_end (Y-m-d|null), features, meta.
 * jcPlansOnSale('__reset') clears the per-request list (after the plans changed).
 */
function jcPlansOnSale(string $offers = 'none'): array {
    static $cache = [];
    if ($offers === '__reset') { $cache = []; return []; }
    if (isset($cache[$offers])) return $cache[$offers];
    $which = $offers === 'live' ? '(pc.is_promo = 0 OR ' . JC_OFFER_LIVE_SQL . ')' : 'pc.is_promo = 0';
    try {
        $rows = Database::getInstance()->query("
            SELECT pc.id, pc.name, pc.description, pc.amount, pc.metadata, pc.is_promo, pc.promo_end_date,
                   pc.linked_plan_id, mp.features, mp.duration_months
            FROM payment_configurations pc
            JOIN membership_plans mp ON mp.plan_id = pc.linked_plan_id
            WHERE pc.is_active = 1 AND {$which}
            ORDER BY pc.display_order ASC, pc.amount ASC
        ")->resultSet();
    } catch (Exception $e) {
        return [];
    }
    $plans = [];
    foreach ($rows as $r) {
        $meta     = jcPlanJson($r['metadata']);
        $features = jcPlanJson($r['features']);
        // membership_plans.duration_months is what approval extends by
        $shape    = jcPlanShape($meta + $features, $r['duration_months'] ?: ($meta['duration_months'] ?? 1));
        $plans[] = [
            'pc_id'       => (int)$r['id'],
            'plan_id'     => (int)$r['linked_plan_id'],
            'name'        => $r['name'],
            'description' => (string)($r['description'] ?? ''),
            'amount'      => (float)$r['amount'],
            'offer'       => (int)$r['is_promo'] === 1,
            'offer_end'   => $r['promo_end_date'] ?: null,
            'features'    => $features,
            'meta'        => $meta,
        ] + $shape;
    }
    return $cache[$offers] = $plans;
}

/** Special offers still running, for the sign-up form and the homepage. */
function jcLiveSpecialOffers(): array {
    return array_values(array_filter(jcPlansOnSale('live'), fn($p) => $p['offer']));
}

/** True when any configuration selling this membership plan is ticked as a special offer. */
function jcIsSpecialOfferPlan(int $planId): bool {
    if ($planId <= 0) return false;
    return (bool)Database::getInstance()->query("SELECT 1 FROM payment_configurations
                                                 WHERE linked_plan_id = :p AND is_promo = 1 LIMIT 1")
                                         ->bind(':p', $planId)->single();
}

/**
 * One plan, on sale or not (a contract's plan, a member's old plan): the jcPlansOnSale()
 * row shape + on_sale (bool). Null when the plan doesn't exist.
 */
function jcPlanInfo(int $planId): ?array {
    static $cache = [];
    if ($planId <= 0) return null;
    if (array_key_exists($planId, $cache)) return $cache[$planId];
    $r = Database::getInstance()->query("
        SELECT mp.plan_id, mp.plan_name, mp.price, mp.duration_months, mp.features, mp.is_active AS mp_active,
               pc.id AS pc_id, pc.name AS pc_name, pc.description, pc.amount, pc.metadata, pc.is_active AS pc_active,
               pc.is_promo, pc.promo_end_date
        FROM membership_plans mp
        LEFT JOIN payment_configurations pc ON pc.linked_plan_id = mp.plan_id
        WHERE mp.plan_id = :p
        ORDER BY pc.is_active DESC, pc.id ASC
        LIMIT 1")->bind(':p', $planId)->single();
    if (!$r) return $cache[$planId] = null;
    $meta = jcPlanJson($r['metadata']); $features = jcPlanJson($r['features']);
    return $cache[$planId] = [
        'pc_id'       => $r['pc_id'] !== null ? (int)$r['pc_id'] : null,
        'plan_id'     => (int)$r['plan_id'],
        'name'        => (string)($r['pc_name'] ?: $r['plan_name']),
        'description' => (string)($r['description'] ?? ''),
        'amount'      => (float)($r['amount'] ?? $r['price']),
        'offer'       => (int)($r['is_promo'] ?? 0) === 1,
        'offer_end'   => $r['promo_end_date'] ?: null,
        'on_sale'     => (int)($r['pc_active'] ?? 0) === 1,
        'features'    => $features,
        'meta'        => $meta,
    ] + jcPlanShape($meta + $features, $r['duration_months'] ?: null);
}

/** "Billed monthly · 6-month contract" · "Paid once · 6 + 1 free month" · "Paid once · 3 months" */
function jcPlanTermText(array $plan): string {
    if (($plan['billing'] ?? 'full') === 'monthly') {
        return 'Billed monthly · ' . ((int)$plan['commitment'] > 1 ? (int)$plan['commitment'] . '-month contract' : 'no contract');
    }
    $m = (int)($plan['months'] ?? 1); $b = (int)($plan['bonus'] ?? 0);
    if ($m <= 1) return '1 month';
    return 'Paid once · ' . ($b > 0 ? ($m - $b) . ' + ' . $b . ' free month' . ($b > 1 ? 's' : '') : $m . ' months');
}

/** "/ month" or "/ 7 months" — next to a plan's price. */
function jcPlanPer(array $plan): string {
    $m = (int)($plan['months'] ?? 1);
    return ($plan['billing'] ?? 'full') === 'monthly' || $m <= 1 ? '/ month' : '/ ' . $m . ' months';
}

/**
 * What a paid-in-full plan with free months saves against its monthly contract (the monthly plan
 * whose contract is as long as the paid months): "6+1" at ₱12,600 vs 7 × ₱2,100 = ₱2,100.
 * 0 when there's nothing to compare with.
 */
function jcPlanSaving(array $plan, array $plans): float {
    if (($plan['billing'] ?? 'full') !== 'full' || (int)($plan['bonus'] ?? 0) <= 0) return 0.0;
    $base = (int)$plan['months'] - (int)$plan['bonus'];
    foreach ($plans as $p) {
        if (($p['billing'] ?? '') === 'monthly' && (int)$p['commitment'] === $base && !$p['offer'] && $p['premium'] === $plan['premium']) {
            return max(0.0, round($p['amount'] * (int)$plan['months'] - $plan['amount'], 2));
        }
    }
    return 0.0;
}

/**
 * Why this plan can't be taken as a special offer, or null when it can (or isn't an offer).
 * An offer is open while it runs: active, and its end date today or later. Once it ends —
 * "End it now" sets the end date to yesterday — or is switched off, nobody can take it any
 * more. The only exception is someone who already signed up for it while it ran
 * ($claimedOn on or before the end date): their approval and sign-up payment still go through.
 *   $claimedOn  Y-m-d the person signed up (members.created_at); today for a new sign-up
 */
function jcOfferClaimError(int $planId, string $claimedOn, string $next = 'Choose one of the regular plans.'): ?string {
    if ($planId <= 0) return null;
    $o = Database::getInstance()->query("
        SELECT MIN(name) AS name, MAX(is_active) AS active,
               IF(MAX(promo_end_date IS NULL) = 1, NULL, MAX(promo_end_date)) AS ends
        FROM payment_configurations
        WHERE linked_plan_id = :p AND is_promo = 1")->bind(':p', $planId)->single();
    if (!$o || $o['name'] === null) return null;   // not a special offer
    $today  = date('Y-m-d');
    $active = (int)$o['active'] === 1;
    $ends   = $o['ends'] ?: null;
    if ($active && (!$ends || $ends >= $today)) return null;              // still running
    // signed up while it ran (switched off with no end date: any earlier sign-up counts)
    if ($claimedOn < $today && ($ends ? $claimedOn <= $ends : !$active)) return null;
    return $active && $ends
        ? 'The ' . $o['name'] . ' special offer ended on ' . date('M j, Y', strtotime($ends)) . ', so it can no longer be taken. ' . $next
        : 'The ' . $o['name'] . ' special offer is no longer available. ' . $next;
}

// ── Contracts ───────────────────────────────────────────────────────────

/** Months between two Y-m-d dates, rounded (a term's length). */
function jcMonthsRound(string $from, string $to): int {
    if ($to <= $from) return 0;
    return (int)round((strtotime($to) - strtotime($from)) / 86400 / (365.25 / 12));
}

/** Whole months from $from up to $to, counted the way payments extend a membership (+1 month each). */
function jcMonthsElapsed(string $from, string $to): int {
    if ($to <= $from) return 0;
    $k = 0;
    while ($k < 600 && date('Y-m-d', strtotime('+' . ($k + 1) . ' months', strtotime($from))) <= $to) $k++;
    return $k;
}

/**
 * The member's plan contract, for the profile tracker, payments and renewals. $m = a members
 * row (m.* — contract_*, membership_* and membership_plan_id). Null with no plan or dates.
 *   kind        'contract' (a monthly plan's contract) · 'term' (paid in full / older plans)
 *   plan        jcPlanInfo() of the contract's plan · name
 *   start, end  Y-m-d; end = the first day after it
 *   months      its length · rate (monthly contract price) · paid_through (membership end)
 *   paid        months paid so far (monthly) · month_no (which month of it today is)
 *   days_total, days_done, days_left
 *   locked      a monthly contract still running with unpaid months: the next payment must be it
 *   fulfilled   every month paid · ended (its end date has passed)
 *   on_file     false = no contract recorded (older members): the current membership term
 */
function jcMemberContract(array $m): ?array {
    $today   = date('Y-m-d');
    $onFile  = !empty($m['contract_plan_id']) && !empty($m['contract_start']) && !empty($m['contract_end']);
    $planId  = $onFile ? (int)$m['contract_plan_id'] : (int)($m['membership_plan_id'] ?? 0);
    $plan    = jcPlanInfo($planId);
    $paidTo  = !empty($m['membership_end_date']) ? date('Y-m-d', strtotime($m['membership_end_date'])) : null;
    if (!$plan) return null;
    if ($onFile) {
        $start = date('Y-m-d', strtotime($m['contract_start']));
        $end   = date('Y-m-d', strtotime($m['contract_end']));
        $kind  = $plan['contract'] ? 'contract' : 'term';
        $months = max(1, (int)($m['contract_months'] ?: ($plan['contract'] ? $plan['commitment'] : $plan['months'])));
    } else {
        if (!$paidTo) return null;
        $end   = $paidTo;
        $start = !empty($m['membership_start_date']) ? date('Y-m-d', strtotime($m['membership_start_date'])) : date('Y-m-d', strtotime('-' . $plan['months'] . ' months', strtotime($end)));
        if ($start >= $end) $start = date('Y-m-d', strtotime('-' . $plan['months'] . ' months', strtotime($end)));
        $kind  = 'term';
        $months = max(1, jcMonthsRound($start, $end));
    }
    $daysTotal = max(1, (int)round((strtotime($end) - strtotime($start)) / 86400));
    $daysDone  = max(0, min($daysTotal, (int)floor((strtotime($today) - strtotime($start)) / 86400)));
    $paid      = $kind === 'contract' && $paidTo ? max(0, min($months, jcMonthsElapsed($start, min($paidTo, $end)))) : null;
    $monthNo   = max(1, min($months, jcMonthsElapsed($start, $today) + 1));
    $ended     = $today >= $end;
    $fulfilled = $kind === 'contract' ? ($paidTo !== null && $paidTo >= $end) : true;
    $rate      = (float)($m['contract_rate'] ?? 0);
    return [
        'kind'         => $kind,
        'on_file'      => $onFile,
        'plan'         => $plan,
        'name'         => $plan['name'],
        'start'        => $start,
        'end'          => $end,
        'months'       => $months,
        'rate'         => $kind === 'contract' ? ($rate > 0 ? $rate : (float)$plan['amount']) : null,
        'paid_through' => $paidTo,
        'paid'         => $paid,
        'month_no'     => $kind === 'contract' ? $monthNo : null,
        'days_total'   => $daysTotal,
        'days_done'    => $daysDone,
        'days_left'    => max(0, $daysTotal - $daysDone),
        'ended'        => $ended,
        'fulfilled'    => $fulfilled,
        'locked'       => $kind === 'contract' && !$ended && !$fulfilled,
    ];
}

/** The contract that decides the member's next payment (jcMemberContract() with locked), or null. */
function jcContractLock(array $m): ?array {
    if (!jcPricingReady()) return null;
    $c = jcMemberContract($m);
    return $c && $c['locked'] ? $c : null;
}

/**
 * Why the member can't pay $planId right now (a monthly contract is still running), or null.
 * $who: 'member' ("You're on…") or 'staff' ("This member is on…").
 */
function jcContractLockError(array $m, int $planId, string $who = 'staff'): ?string {
    $c = jcContractLock($m);
    if (!$c || (int)$c['plan']['plan_id'] === $planId) return null;
    return ($who === 'member' ? 'You\'re' : 'This member is') . ' on the ' . $c['name'] . ' until ' . date('M j, Y', strtotime($c['end']))
         . ' (' . (int)$c['paid'] . ' of ' . (int)$c['months'] . ' months paid). Until then each payment is the monthly ₱'
         . number_format($c['rate'], 2) . ' of that contract.';
}

/**
 * What one payment of $planId costs this member: the contract's locked monthly rate while
 * their contract on that plan runs, else the plan's price. Null when the plan doesn't exist.
 */
function jcMemberPlanPrice(array $m, int $planId): ?float {
    $c = jcContractLock($m);
    if ($c && (int)$c['plan']['plan_id'] === $planId && $c['rate'] > 0) return round($c['rate'], 2);
    $p = jcPlanInfo($planId);
    return $p ? round($p['amount'], 2) : null;
}

/**
 * Records what a completed membership payment started (call it inside the payment's
 * transaction, after the membership dates moved):
 *   a monthly contract plan → its contract (length + monthly rate), unless the member is
 *     already in that contract — then this payment is just its next month;
 *   anything else → its term: the period this payment paid for.
 * $periodStart / $periodEnd = the period the payment paid for; $rate = what it cost.
 */
function jcContractApply(int $memberId, int $planId, string $periodStart, string $periodEnd, ?float $rate = null): void {
    if (!jcPricingReady() || $memberId <= 0 || $planId <= 0) return;
    $plan = jcPlanInfo($planId);
    if (!$plan) return;
    $db  = Database::getInstance();
    $cur = $db->query("SELECT contract_plan_id, contract_end FROM members WHERE member_id = :m")->bind(':m', $memberId)->single();
    if ($plan['contract']) {
        if ($cur && (int)$cur['contract_plan_id'] === $planId && !empty($cur['contract_end']) && $cur['contract_end'] > $periodStart) return;
        $end = date('Y-m-d', strtotime('+' . (int)$plan['commitment'] . ' months', strtotime($periodStart)));
        $db->query("UPDATE members SET contract_plan_id = :p, contract_months = :n, contract_rate = :r, contract_start = :s, contract_end = :e
                    WHERE member_id = :m")
           ->bind(':p', $planId)->bind(':n', (int)$plan['commitment'])->bind(':r', $rate !== null && $rate > 0 ? round($rate, 2) : $plan['amount'])
           ->bind(':s', $periodStart)->bind(':e', $end)->bind(':m', $memberId)->execute();
        return;
    }
    $db->query("UPDATE members SET contract_plan_id = :p, contract_months = :n, contract_rate = NULL, contract_start = :s, contract_end = :e
                WHERE member_id = :m")
       ->bind(':p', $planId)->bind(':n', max(1, min(255, jcMonthsRound($periodStart, $periodEnd) ?: (int)$plan['months'])))
       ->bind(':s', $periodStart)->bind(':e', $periodEnd)->bind(':m', $memberId)->execute();
}

/** Ends the member's contract (termination): nothing locks their next payment any more. */
function jcContractClear(int $memberId): void {
    if (!jcPricingReady() || $memberId <= 0) return;
    Database::getInstance()->query("UPDATE members SET contract_plan_id = NULL, contract_months = NULL, contract_rate = NULL,
                                           contract_start = NULL, contract_end = NULL WHERE member_id = :m")
        ->bind(':m', $memberId)->execute();
}

// ── Member-chosen lengths (the old tier price list) ─────────────────────

/**
 * Cheapest way to buy exactly $months months of a tier from its regular plans
 * ($plans = jcPlansOnSale() rows; special offers and monthly contract plans are never
 * mixed in — a contract's rate only applies inside the contract). Null when no mix adds up
 * to $months. The anchor = the longest plan in the mix: it becomes the payment's plan_id
 * and its name is the quote's name when it covers the whole term.
 */
function jcTermQuote(array $plans, bool $premium, int $months): ?array {
    if ($months < 1 || $months > JC_TERM_MAX_MONTHS) return null;
    $units = [];   // months => cheapest regular plan of that length
    foreach ($plans as $p) {
        if ($p['offer'] || $p['premium'] !== $premium || $p['amount'] <= 0 || $p['months'] > JC_TERM_MAX_MONTHS || !empty($p['contract'])) continue;
        if (!isset($units[$p['months']]) || $p['amount'] < $units[$p['months']]['amount']) $units[$p['months']] = $p;
    }
    if (!$units) return null;
    krsort($units);   // longer plans first, so equal-cost mixes keep the fewest parts

    // best[n] = [cost, parts used, [plan months => qty]]
    $best = [0 => [0.0, 0, []]];
    for ($n = 1; $n <= $months; $n++) {
        foreach ($units as $m => $u) {
            if ($m > $n || !isset($best[$n - $m])) continue;
            [$cost, $count, $parts] = $best[$n - $m];
            $cost += $u['amount'];
            $count++;
            if (isset($best[$n]) && ($cost > $best[$n][0] + 0.004 || (abs($cost - $best[$n][0]) <= 0.004 && $count >= $best[$n][1]))) continue;
            $parts[$m] = ($parts[$m] ?? 0) + 1;
            $best[$n] = [$cost, $count, $parts];
        }
    }
    if (!isset($best[$months])) return null;

    [$total, , $parts] = $best[$months];
    krsort($parts);
    $anchor  = $units[array_key_first($parts)];
    $whole   = $anchor['months'] === $months;
    $monthly = isset($units[1]) ? $units[1]['amount'] : null;
    $term    = $months . ' month' . ($months > 1 ? 's' : '');
    $tier    = $premium ? 'Membership + trainer' : 'Membership';   // old plans only — the price list sells PT apart
    return [
        'tier'        => $premium ? 'premium' : 'basic',
        'tier_label'  => $tier,
        'premium'     => $premium,
        'months'      => $months,
        'term'        => $term,
        'amount'      => round($total, 2),
        'per_month'   => round($total / $months, 2),
        'monthly'     => $monthly,
        'save'        => $monthly !== null ? max(0.0, round($monthly * $months - $total, 2)) : 0.0,
        'plan_id'     => $anchor['plan_id'],
        'pc_id'       => $anchor['pc_id'],
        'term_months' => $whole ? null : $months,
        'name'        => $whole ? $anchor['name'] : $tier . ' · ' . $term,
        'parts'       => array_map(fn($m, $qty) => ['name' => $units[$m]['name'], 'months' => $m, 'amount' => $units[$m]['amount'], 'qty' => $qty],
                                   array_keys($parts), $parts),
        'features'    => $anchor['features'],
        'meta'        => $anchor['meta'],
        'sessions'    => $anchor['sessions'],
    ];
}

/** jcTermQuote for every length 1..JC_TERM_MAX_MONTHS: [months => quote], lengths no mix reaches left out. */
function jcTermTable(array $plans, bool $premium): array {
    $out = [];
    for ($m = 1; $m <= JC_TERM_MAX_MONTHS; $m++) {
        if ($q = jcTermQuote($plans, $premium, $m)) $out[$m] = $q;
    }
    return $out;
}

/** "Premium Quarterly ×1 + Premium Monthly ×2" */
function jcTermPartsText(array $quote): string {
    return implode(' + ', array_map(fn($p) => $p['name'] . ($p['qty'] > 1 ? ' ×' . $p['qty'] : ''), $quote['parts']));
}

/**
 * Price of a member-chosen term on this plan's tier (verifying an older payment that has no
 * list_price): today's regular plans of that tier, or — once the tier stopped selling — the
 * same tier's retired plans at their last prices. Null when it can't be priced.
 */
function jcTermPriceForPlan(int $planId, int $months): ?float {
    $info = jcPlanInfo($planId);
    if (!$info) return null;
    $q = jcTermQuote(jcPlansOnSale('none'), $info['premium'], $months);
    if ($q) return $q['amount'];
    try {   // the tier's retired plans (the price list changed after the payment was made)
        $rows = Database::getInstance()->query("SELECT pc.id, pc.name, pc.amount, pc.metadata, pc.linked_plan_id, mp.features, mp.duration_months
                                                FROM payment_configurations pc JOIN membership_plans mp ON mp.plan_id = pc.linked_plan_id
                                                WHERE pc.is_promo = 0")->resultSet();
    } catch (Throwable $e) {
        return null;
    }
    $old = [];
    foreach ($rows as $r) {
        $meta = jcPlanJson($r['metadata']); $features = jcPlanJson($r['features']);
        $old[] = ['pc_id' => (int)$r['id'], 'plan_id' => (int)$r['linked_plan_id'], 'name' => $r['name'], 'amount' => (float)$r['amount'],
                  'offer' => false, 'features' => $features, 'meta' => $meta] + jcPlanShape($meta + $features, $r['duration_months']);
    }
    $q = jcTermQuote($old, $info['premium'], $months);
    return $q ? $q['amount'] : null;
}

/**
 * True once payments.term_months exists (migrations/2026_10_payment_term_months.sql).
 * $heal: add it now if missing — only outside a transaction, because ALTER TABLE
 * commits implicitly. Readers just check and fall back to the plan's duration.
 */
function jcPaymentTermReady(bool $heal = false): bool {
    static $ready = null;
    if ($ready) return true;
    $db = Database::getInstance();
    try {
        $ready = (bool)$db->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'term_months'")->single();
        if (!$ready && $heal && !$db->getConnection()->inTransaction()) {
            $db->getConnection()->exec("ALTER TABLE payments ADD COLUMN IF NOT EXISTS term_months TINYINT UNSIGNED NULL DEFAULT NULL
                COMMENT 'Months bought when they differ from the plan''s duration_months (member-chosen term); NULL = plan duration' AFTER plan_id");
            $ready = true;
        }
    } catch (Exception $e) {
        error_log('jcPaymentTermReady: ' . $e->getMessage());
        $ready = false;
    }
    return $ready;
}

/** SQL for the months a payment buys (alias p + mp = membership_plans). */
function jcPaymentMonthsSql(): string {
    return jcPaymentTermReady() ? 'COALESCE(p.term_months, mp.duration_months)' : 'mp.duration_months';
}

/**
 * How a payment's plan reads in lists: the plan name, plus the length when the
 * member chose a different one. $premium given (member side, an older payment)
 * → "Membership · 5 months" ("Membership + trainer" when that old plan included
 * one); otherwise "Premium Quarterly · 5 months" (staff see the rate plan).
 */
function jcPaymentPlanLabel(string $planName, $termMonths, ?bool $premium = null): string {
    $t = (int)$termMonths;
    if ($t <= 0) return $planName;
    $term = $t . ' month' . ($t > 1 ? 's' : '');
    return ($premium === null ? $planName : ($premium ? 'Membership + trainer' : 'Membership')) . ' · ' . $term;
}

// ── One-time sign-up fees (membership_fees) ─────────────────────────────
/**
 * One-time sign-up fees switched on in membership_fees (joining fee, access card…),
 * in display order. Row: fee_id, name, amount. Empty while every fee is switched off —
 * or while the table doesn't exist yet — so sign-up keeps charging just the plan.
 * jcSignupFees(true) clears the per-request list (after Settings changed the fees).
 */
function jcSignupFees(bool $reset = false): array {
    static $fees = null;
    if ($reset) { $fees = null; return []; }
    if ($fees !== null) return $fees;
    try {
        $rows = Database::getInstance()->query("
            SELECT fee_id, fee_name, amount
            FROM membership_fees
            WHERE is_active = 1 AND amount > 0
            ORDER BY display_order ASC, fee_id ASC
        ")->resultSet();
    } catch (Throwable $e) {
        error_log('jcSignupFees: ' . $e->getMessage());
        return $fees = [];
    }
    $fees = [];
    foreach ($rows as $r) {
        $fees[] = ['fee_id' => (int)$r['fee_id'], 'name' => (string)$r['fee_name'], 'amount' => round((float)$r['amount'], 2)];
    }
    return $fees;
}

/** Sum of the fees in jcSignupFees() (0.0 when none are on). */
function jcSignupFeesTotal(): float {
    return round(array_sum(array_column(jcSignupFees(), 'amount')), 2);
}

/** "Joining fee ₱1,000 + Access card ₱1,500" ('' when no fee is on). */
function jcSignupFeesText(): string {
    return implode(' + ', array_map(fn($f) => $f['name'] . ' ₱' . number_format($f['amount'], fmod($f['amount'], 1.0) ? 2 : 0), jcSignupFees()));
}

// Last, so every constant above exists: set this database up if it isn't yet (pricing_schema.php).
jcPricingEnsure();
