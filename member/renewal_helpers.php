<?php
// ============================================================================
// MEMBERSHIP RENEWAL — shared by the dashboard's renewal card, its bell
// reminder and access modal, the expiry emails, and My Payments
// (payments.php). Because they share it, the plan, amount and "active until"
// date a member sees on the dashboard are exactly what the payment sheet
// charges and BA approval applies. Read-only except jcRenewalRemind().
//
// Since the 2026-10-18 price list a member renews on a PLAN (includes/plan_pricing.php):
//   - a monthly contract still running → its next month, at the locked rate
//     (jcContractLock); nothing else can be paid until it ends;
//   - otherwise their own plan if it's still sold, else the closest one
//     ("swapped"), with a paid-in-full plan suggested when it's cheaper per month.
// Special offers are never offered here — they're for new sign-ups only.
//
// Access state (expiring / grace / locked) is decided by membership_gate.php.
// The extension rule is membershipExtendedEnd() in includes/functions.php,
// the same rule approval uses.
// ============================================================================

require_once __DIR__ . '/membership_gate.php';
require_once __DIR__ . '/../includes/plan_pricing.php';
require_once __DIR__ . '/../includes/rental_payments.php';   // jcRentalReady(): payments.payment_category

// Regular plans on sale (never special offers), each with what it means for
// this member. `amount` is what one payment costs; payments.php prices the
// member's pick again server-side and never trusts the form.
//   term — "Billed monthly · 6-month contract" / "Paid once · 6 + 1 free month"
//   save — a paid-in-full plan with free months vs its monthly contract
//   end  — Y-m-d the membership would run to if approved today
function jcRenewalPlans(Database $db, array $member): array {
    $plans   = jcPlansOnSale('none');
    $today   = date('Y-m-d');
    $end     = !empty($member['membership_end_date']) ? date('Y-m-d', strtotime($member['membership_end_date'])) : null;
    $current = (int)($member['membership_plan_id'] ?? 0);
    $out     = [];
    foreach ($plans as $p) {
        $out[] = $p + [
            'term'      => jcPlanTermText($p),
            'current'   => $current > 0 && $p['plan_id'] === $current,
            'per_month' => round($p['amount'] / max(1, $p['months']), 2),
            'save'      => jcPlanSaving($p, $plans),
            'end'       => membershipExtendedEnd($end, $today, $p['months']),
        ];
    }
    return $out;
}

// One renewal option: a plan at its price (or a contract's locked rate), and the date the
// membership would run to if approved today.
function jcRenewalPlanOption(array $plan, ?string $memberEnd, ?float $rate = null, string $term = ''): array {
    $end    = $memberEnd ? date('Y-m-d', strtotime($memberEnd)) : null;
    $amount = round($rate !== null && $rate > 0 ? $rate : (float)$plan['amount'], 2);
    $months = max(1, (int)$plan['months']);
    return [
        'plan_id'   => (int)$plan['plan_id'],
        'name'      => $plan['name'],
        'amount'    => $amount,
        'months'    => $months,
        'term'      => $term !== '' ? $term : jcPlanTermText($plan),
        'premium'   => !empty($plan['premium']),
        'contract'  => !empty($plan['contract']),
        'per_month' => round($amount / $months, 2),
        'end'       => membershipExtendedEnd($end, date('Y-m-d'), $months),
    ];
}

// What "Renew" means for this member ($member = a members row, m.*):
//   option   the plan + amount the payment sheet pre-picks (null = nothing on sale)
//   swapped  their own plan isn't sold any more, so option is the closest one
//   better   a paid-in-full plan that costs less per month than option (save_vs = the
//            difference over its length), offered when no contract is running
//   locked   the running contract (jcContractLock) when the next payment is its month
function jcRenewalFor(array $member, ?array $plans = null): array {
    $plans = $plans ?? jcRenewalPlans(Database::getInstance(), $member);
    $end   = $member['membership_end_date'] ?? null;
    if ($lock = jcContractLock($member)) {
        $next = min((int)$lock['months'], (int)$lock['paid'] + 1);
        return ['option' => jcRenewalPlanOption($lock['plan'], $end, $lock['rate'], 'Month ' . $next . ' of your ' . (int)$lock['months'] . '-month contract'),
                'swapped' => false, 'better' => null, 'locked' => $lock];
    }
    $regular = array_values(array_filter($plans, fn($p) => empty($p['offer'])));
    if (!$regular) return ['option' => null, 'swapped' => false, 'better' => null, 'locked' => null];

    $ownId = (int)($member['membership_plan_id'] ?? 0);
    $own   = null;
    foreach ($regular as $p) if ($p['plan_id'] === $ownId) $own = $p;
    $swapped = $own === null;
    if (!$own) {
        // their plan stopped selling (the old price list): the plan closest in length — monthly
        // plans count as 1 month; a tie goes to the shorter contract, then the lower price
        $info   = jcPlanInfo($ownId);
        $months = $info ? max(1, (int)$info['months']) : 1;
        usort($regular, fn($a, $b) => abs($a['months'] - $months) <=> abs($b['months'] - $months)
                                      ?: ((int)$a['commitment'] <=> (int)$b['commitment'])
                                      ?: ($a['amount'] <=> $b['amount']));
        $own = $regular[0];
    }
    $opt = jcRenewalPlanOption($own, $end);

    $better = null;
    $rate   = $opt['amount'] / $opt['months'];
    foreach ($regular as $p) {
        if (($p['billing'] ?? 'full') !== 'full' || $p['plan_id'] === $opt['plan_id'] || $p['months'] <= $opt['months']) continue;
        $save = round($rate * $p['months'] - $p['amount']);
        if ($save < 1) continue;
        // strictly better per month, so the shortest length wins a tie
        if (!$better || $save / $p['months'] > $better['save_vs'] / $better['months'] + 0.004) {
            $better = jcRenewalPlanOption($p, $end) + ['save_vs' => $save];
        }
    }
    return ['option' => $opt, 'swapped' => $swapped, 'better' => $better, 'locked' => null];
}

// The membership payment a renewal is waiting on. This mirrors My Payments' side card:
// any Pending payment wins ("under review"). Otherwise the latest decides: Failed means
// rejected (the reason comes from the BA's note) and Completed means paid. PT packages
// and venue rentals are other payments, so they never count here.
// `months` = the length the member chose, else the plan's duration.
function jcRenewalPayment(Database $db, int $member_id): array {
    $termSql   = jcPaymentTermReady() ? 'p.term_months' : 'NULL';
    $monthsSql = jcPaymentMonthsSql();
    $catSql    = jcRentalReady() ? " AND p.payment_category = 'Membership'" : '';
    $row = $db->query("
        SELECT p.payment_id, p.amount, p.payment_date, p.payment_status, p.payment_method,
               p.receipt_number, p.notes, p.created_at, p.plan_id, mp.plan_name, mp.features,
               {$termSql} AS term_months, {$monthsSql} AS duration_months,
               (SELECT COUNT(*) FROM payments x
                 WHERE x.member_id = p.member_id AND x.payment_status = 'Pending'" . str_replace('p.', 'x.', $catSql) . ") AS pending_n
        FROM payments p
        LEFT JOIN membership_plans mp ON mp.plan_id = p.plan_id
        WHERE p.member_id = :mid{$catSql}
        ORDER BY (p.payment_status = 'Pending') DESC, p.payment_date DESC, p.created_at DESC, p.payment_id DESC
        LIMIT 1
    ")->bind(':mid', $member_id)->single();
    if (!$row) return ['state' => 'none'];
    $premium = (int)(jcPlanJson($row['features'])['trainer_sessions'] ?? 0) > 0;

    $state  = ['Pending' => 'review', 'Failed' => 'rejected', 'Completed' => 'paid'][$row['payment_status']] ?? 'other';
    $reason = '';
    // brand_ambassador/payments.php appends "\nRejected: <reason>" to notes.
    if ($state === 'rejected' && ($pos = strrpos((string)$row['notes'], 'Rejected:')) !== false) {
        $reason = trim(substr((string)$row['notes'], $pos + 9));
    }
    return [
        'state'     => $state,
        'status'    => $row['payment_status'],
        'id'        => (int)$row['payment_id'],
        'plan_id'   => (int)$row['plan_id'],
        'amount'    => (float)$row['amount'],
        'date'      => $row['payment_date'],
        'submitted' => $row['created_at'] ?: $row['payment_date'],
        'method'    => (string)$row['payment_method'],
        'receipt'   => (string)$row['receipt_number'],
        'plan'      => jcPaymentPlanLabel($row['plan_name'] ?: 'Membership', $row['term_months'], $row['term_months'] ? $premium : null),
        'premium'   => $premium,
        'months'    => max(1, (int)$row['duration_months']),
        'reason'    => $reason,
        'pending_n' => (int)$row['pending_n'],
    ];
}

// Where the member is in the renewal cycle; drives the card's tone and copy
// and the bell reminder.
//   blocked   suspended / terminated: front desk only, no online renewal
//   review    a payment is waiting for staff approval
//   signup    never admitted (status Pending) and nothing submitted
//   rejected  the latest payment was rejected
//   expired   locked: past the grace period, or Inactive
//   grace     ended, still inside the grace period
//   due       ends within JC_WARN_DAYS: the strip, countdown modal, bell
//             reminder and emails all start here
//   active    nothing to do yet
function jcRenewalStage(array $access, array $pay): string {
    $reason = $access['reason'];
    if (in_array($reason, ['suspended', 'terminated'], true)) return 'blocked';
    if ($pay['state'] === 'review')      return 'review';
    if ($reason === 'pending')           return 'signup';
    if ($pay['state'] === 'rejected')    return 'rejected';
    if ($access['state'] === 'locked')   return 'expired';
    if ($access['state'] === 'grace')    return 'grace';
    return $access['state'] === 'expiring' ? 'due' : 'active';
}

// Adds one in-app renewal reminder per stage per membership term, created when
// the member opens the dashboard. The expiry cron only sends Email/SMS, so
// without this nothing reaches the bell. It uses its own reference_type so the
// cron's same-day dedupe on expiry_warning/expiry never mistakes it for an
// email that already went out. Returns true when a row was added.
function jcRenewalRemind(Database $db, int $user_id, int $member_id, string $stage, array $access, string $plan, ?array $option): bool {
    $end = $access['end_date'] ? date('Y-m-d', strtotime($access['end_date'])) : null;
    if (!$end) return false;
    $end_fmt = date('F j, Y', strtotime($end));
    $price   = !$option ? '' : ' for ₱' . number_format($option['amount'])
             . ($option['name'] !== $plan ? " ({$option['name']})" : '');

    switch ($stage) {
        case 'due':
            $since   = date('Y-m-d', strtotime($end . ' -' . JC_WARN_DAYS . ' days'));
            $subject = 'Time to renew your membership';
            $message = "Your {$plan} plan ends on {$end_fmt}. Renew online{$price} to keep training without a break. "
                     . "Your new term starts right after the current one, so you won't lose any days.";
            break;
        case 'grace':
            $since   = date('Y-m-d', strtotime($end . ' +1 day'));
            $subject = 'Your membership has ended';
            $message = "Your {$plan} plan ended on {$end_fmt}. You're in a " . JC_GRACE_DAYS . '-day grace period. Renew'
                     . "{$price} before " . date('F j', strtotime($access['locks_on'])) . ' to keep your access.';
            break;
        case 'expired':
            if ($access['reason'] !== 'expired') return false;
            $since   = $access['locks_on'];
            $subject = 'Your membership has expired';
            $message = "Your {$plan} plan ended on {$end_fmt} and the grace period is over. Renew{$price} "
                     . 'to unlock your workouts, schedule and progress again.';
            break;
        default:
            return false;
    }

    try {
        $seen = $db->query("
            SELECT 1 FROM notifications
            WHERE user_id = :uid AND notification_type = 'In-App' AND reference_type = 'renewal_reminder'
              AND subject = :subject AND created_at >= :since
            LIMIT 1
        ")->bind(':uid', $user_id)->bind(':subject', $subject)->bind(':since', $since)->single();
        if ($seen) return false;

        $db->query("
            INSERT INTO notifications
                (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
            VALUES (:uid, 'In-App', :subject, :message, 'renewal_reminder', :mid, 'Pending', NOW())
        ")->bind(':uid', $user_id)->bind(':subject', $subject)->bind(':message', $message)
          ->bind(':mid', $member_id)->execute();
        return true;
    } catch (Exception $e) {
        error_log('renewal reminder: ' . $e->getMessage());
        return false;
    }
}
