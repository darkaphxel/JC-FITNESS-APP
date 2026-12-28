<?php
// ============================================================================
// PLAN SYNC — Settings › Payment plans (payment_configurations) is the source
// of truth. These keep the two copies that read from it in step:
//   jcSyncMembershipPlan()  the membership_plans row that payments.plan_id and
//                           members.membership_plan_id point at
//   jcSyncPricingTier()     the plan's tier in the homepage pricing block
// Used by api/payments.php (every plan save) and includes/pricing_schema.php
// (the price-list setup). Neither throws: a failure is logged and never fails
// the payment_configurations write that triggered it.
// Plan metadata (billing, contract, free months…): jcPlanMetaNormalize() in
// includes/plan_pricing.php.
// ============================================================================

require_once __DIR__ . '/page_builder_functions.php';
require_once __DIR__ . '/plan_pricing.php';

/**
 * Keeps the membership_plans row linked to a payment_configurations row in step
 * (creates it and writes the link back when there is none yet).
 * $config: id, name, description, amount, metadata, linked_plan_id[, is_active]
 * Returns the linked membership_plans.plan_id, or null on failure.
 */
function jcSyncMembershipPlan(array $config): ?int {
    try {
        $pdo  = Database::getInstance()->getConnection();
        $meta = jcPlanMetaNormalize($config['metadata'] ?? []);
        $dur  = (int)$meta['duration_months'];
        $prem = $meta['plan_type'] === 'premium';
        // membership_plans.plan_type is a coarse ENUM (Monthly / Quarterly / Annual / Pay-Per-Session)
        $type = $dur >= 12 ? 'Annual' : ($dur > 1 ? 'Quarterly' : 'Monthly');
        $features = json_encode([
            'access'            => $prem ? 'all' : 'gym_floor',
            'locker'            => $prem ? 'premium' : 'basic',
            'classes'           => $prem ? 'unlimited' : 'none',
            'trainer_sessions'  => (int)$meta['trainer_sessions'],
            'billing'           => $meta['billing'],
            'commitment_months' => (int)$meta['commitment_months'],
            'bonus_months'      => (int)$meta['bonus_months'],
        ]);
        $active = array_key_exists('is_active', $config) ? (int)(bool)$config['is_active'] : 1;
        $linked = !empty($config['linked_plan_id']) ? (int)$config['linked_plan_id'] : null;

        if ($linked) {
            $pdo->prepare("UPDATE membership_plans
                           SET plan_name = :name, plan_type = :type, price = :price, duration_months = :dur,
                               description = :descr, features = :feat, payment_config_id = :pcid, is_active = :active
                           WHERE plan_id = :pid")
                ->execute([':name' => $config['name'], ':type' => $type, ':price' => $config['amount'], ':dur' => $dur,
                           ':descr' => $config['description'] ?? null, ':feat' => $features, ':pcid' => $config['id'],
                           ':active' => $active, ':pid' => $linked]);
            return $linked;
        }
        $pdo->prepare("INSERT INTO membership_plans
                           (plan_name, plan_type, price, duration_months, description, features, is_active, payment_config_id)
                       VALUES (:name, :type, :price, :dur, :descr, :feat, :active, :pcid)")
            ->execute([':name' => $config['name'], ':type' => $type, ':price' => $config['amount'], ':dur' => $dur,
                       ':descr' => $config['description'] ?? null, ':feat' => $features, ':active' => $active, ':pcid' => $config['id']]);
        $planId = (int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE payment_configurations SET linked_plan_id = :pid WHERE id = :id")
            ->execute([':pid' => $planId, ':id' => $config['id']]);
        return $planId;
    } catch (Throwable $e) {
        error_log('jcSyncMembershipPlan failed for payment_config ' . ($config['id'] ?? '?') . ': ' . $e->getMessage());
        return null;
    }
}

/** "/month" · "/ 3 months" — the price period a homepage tier shows for a plan. */
function jcPlanTierPeriod($meta): string {
    $meta = jcPlanMetaNormalize($meta);
    if ($meta['billing'] === 'monthly' || (int)$meta['duration_months'] === 1) return '/month';
    return '/ ' . (int)$meta['duration_months'] . ' months';
}

/** Feature lines for a plan's homepage tier, from its metadata (the PM can still edit them on the canvas). */
function jcPlanTierFeatures($meta, float $amount): array {
    $meta = jcPlanMetaNormalize($meta);
    $m = (int)$meta['duration_months']; $c = (int)$meta['commitment_months']; $b = (int)$meta['bonus_months'];
    $lines = [];
    if ($meta['billing'] === 'monthly') {
        $lines[] = $c > 1 ? $c . '-month contract' : 'No contract';
        $lines[] = 'Billed every month';
    } else {
        $lines[] = $b > 0 ? ($m - $b) . ' months + ' . $b . ' free month' . ($b > 1 ? 's' : '') : 'Pay once for ' . $m . ' month' . ($m > 1 ? 's' : '');
        if ($m > 1) $lines[] = '₱' . number_format(round($amount / $m)) . ' a month';
    }
    $lines[] = $meta['plan_type'] === 'premium' ? 'Personal trainer included' : 'Full gym floor access';
    return array_map(fn($t) => ['text' => $t], $lines);
}

/**
 * Puts one plan on (or takes it off) the homepage pricing block and publishes it.
 * One-way: name and price come from Settings; the period, button label, "most popular"
 * flag and features of a tier that already exists are left alone, so canvas edits
 * survive a plan save. Inactive plans and special offers (they have their own strip)
 * are taken off. Other keys of the block (eyebrow, heading, styles) are kept.
 * $config: id, name, amount, is_active, is_promo, metadata?, user_id
 */
function jcSyncPricingTier(array $config): void {
    try {
        $section = getSingletonSection('homepage', 'pricing');
        $data    = $section ? (json_decode($section['block_data'] ?? '{}', true) ?: []) : [];
        $tiers   = is_array($data['tiers'] ?? null) ? $data['tiers'] : [];
        $idx = null;
        foreach ($tiers as $i => $t) {
            if (isset($t['payment_config_id']) && (int)$t['payment_config_id'] === (int)$config['id']) { $idx = $i; break; }
        }
        if (empty($config['is_active']) || !empty($config['is_promo'])) {
            if ($idx === null) return;   // nothing on the homepage to take off
            array_splice($tiers, $idx, 1);
        } else {
            $meta = jcPlanMetaNormalize($config['metadata'] ?? []);
            $tier = [
                'name'              => $config['name'],
                'price'             => number_format((float)$config['amount'], fmod((float)$config['amount'], 1.0) ? 2 : 0),
                'period'            => $idx !== null ? ($tiers[$idx]['period'] ?? jcPlanTierPeriod($meta)) : jcPlanTierPeriod($meta),
                'cta_label'         => $idx !== null ? ($tiers[$idx]['cta_label'] ?? 'Get Started') : 'Get Started',
                'is_featured'       => $idx !== null ? (bool)($tiers[$idx]['is_featured'] ?? false) : false,
                'features'          => $idx !== null ? ($tiers[$idx]['features'] ?? []) : jcPlanTierFeatures($meta, (float)$config['amount']),
                'payment_config_id' => (int)$config['id'],
            ];
            if ($idx !== null) $tiers[$idx] = $tier; else $tiers[] = $tier;
        }
        jcSavePricingBlock($section, $data, $tiers, (int)($config['user_id'] ?? 0));
    } catch (Throwable $e) {
        error_log('jcSyncPricingTier failed for payment_config ' . ($config['id'] ?? '?') . ': ' . $e->getMessage());
    }
}

/** Saves + publishes the homepage pricing block with these tiers (keeps eyebrow, heading and styles). */
function jcSavePricingBlock(?array $section, array $data, array $tiers, int $userId): void {
    if ($userId <= 0) $userId = jcPlanSyncUserId();
    if ($userId <= 0) return;   // page_sections.updated_by needs a real user
    $data['eyebrow'] = $data['eyebrow'] ?? 'Membership Plans';
    $data['heading'] = $data['heading'] ?? 'Choose Your Plan';
    $data['tiers']   = array_values($tiers);
    saveAndPublishSingleSection([
        'section_id'    => $section ? (int)$section['section_id'] : 0,
        'page_slug'     => 'homepage',
        'block_type'    => 'pricing',
        'block_data'    => $data,
        'display_order' => $section ? (int)$section['display_order'] : 35,
        'is_active'     => $section ? (int)$section['is_active'] : 1,
    ], $userId);
}

/** Who a sync with no signed-in user is saved as: the first active Project Manager (0 = none). */
function jcPlanSyncUserId(): int {
    if (!empty($_SESSION['user_id'])) return (int)$_SESSION['user_id'];
    try {
        $row = Database::getInstance()->getConnection()->query(
            "SELECT u.user_id FROM users u JOIN roles r ON r.role_id = u.role_id
             WHERE r.role_name = 'project_manager' AND u.is_active = 1 ORDER BY u.user_id LIMIT 1")->fetch();
        return (int)($row['user_id'] ?? 0);
    } catch (Throwable $e) {
        return 0;
    }
}
