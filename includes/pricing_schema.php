<?php
// ============================================================================
// PRICE LIST + PT PACKAGES — database setup that applies itself, once per
// database (2026-10-18, the gym's "Flex & Fit" price board):
//
//   One-time fees (new members)  Joining fee ₱1,000 · Access card ₱1,500
//   Monthly, paid every month    6-month contract ₱2,100/mo · 12-month contract ₱1,800/mo
//   Paid in full                 3 months ₱6,000 · 6+1 months ₱12,600 · 12+2 months ₱21,600
//   PT packages (+ a trainer)    1 session ₱1,500 · 12 ₱11,600 · 30 ₱26,000 · 60 ₱48,000
//
// includes/plan_pricing.php calls jcPricingEnsure() when it loads. On a database
// that isn't set up yet it runs jcPricingMigrate() — outside any transaction
// (ALTER TABLE commits implicitly), one request at a time (GET_LOCK):
//   1. columns and tables, all IF NOT EXISTS (safe to repeat):
//        payments  fee_amount, adjustment_amount/_reason, adjusted_by/_at
//                  (discounts / extra charges), list_price (the price when it
//                  was sold), term_months; payment_category += 'PT Package'
//        membership_fees, pt_packages, member_pt_packages,
//        sessions.pt_package_id, members.contract_* (the plan contract)
//   2. every payment still waiting for verification keeps the price it was
//      sold at (list_price), so changing the plans can't block verifying it;
//   3. the fees, PT packages and plans above; the old plans stop selling
//      (members on them keep them until they renew); the homepage price table
//      shows the new plans;
//   4. settings.pricing_schema_version — it never runs again on this database.
// A failure is logged and retried after 10 minutes; until then the app works
// as before. migrations/2026_10_price_list_pt_packages.sql is the same schema
// for running by hand in phpMyAdmin.
// ============================================================================

const JC_PRICING_VERSION = '2026-10-18.1';

const JC_PRICE_LIST_FEES = [
    ['name' => 'Joining fee', 'amount' => 1000.00],
    ['name' => 'Access card', 'amount' => 1500.00],
];
// key = payment_configurations.metadata.catalog_key, so a re-run finds the same rows
const JC_PRICE_LIST_PLANS = [
    ['key' => 'monthly_6',  'name' => 'Monthly · 6-month contract',  'amount' => 2100.00,  'billing' => 'monthly', 'duration' => 1,  'commitment' => 6,  'bonus' => 0,
     'desc' => 'Paid every month for 6 months'],
    ['key' => 'monthly_12', 'name' => 'Monthly · 12-month contract', 'amount' => 1800.00,  'billing' => 'monthly', 'duration' => 1,  'commitment' => 12, 'bonus' => 0,
     'desc' => 'Paid every month for 12 months'],
    ['key' => 'pif_3',      'name' => 'Paid in full · 3 months',     'amount' => 6000.00,  'billing' => 'full',    'duration' => 3,  'commitment' => 3,  'bonus' => 0,
     'desc' => '3 months, paid once'],
    ['key' => 'pif_6_1',    'name' => 'Paid in full · 6+1 months',   'amount' => 12600.00, 'billing' => 'full',    'duration' => 7,  'commitment' => 7,  'bonus' => 1,
     'desc' => '7 months for the price of 6, paid once'],
    ['key' => 'pif_12_2',   'name' => 'Paid in full · 12+2 months',  'amount' => 21600.00, 'billing' => 'full',    'duration' => 14, 'commitment' => 14, 'bonus' => 2,
     'desc' => '14 months for the price of 12, paid once'],
];
const JC_PRICE_LIST_PT = [
    ['name' => '1 session',   'sessions' => 1,  'price' => 1500.00],
    ['name' => '12 sessions', 'sessions' => 12, 'price' => 11600.00],
    ['name' => '30 sessions', 'sessions' => 30, 'price' => 26000.00],
    ['name' => '60 sessions', 'sessions' => 60, 'price' => 48000.00],
];

/** settings.pricing_schema_version on this database ('' = never set up). */
function jcPricingVersion(bool $fresh = false): string {
    static $v = null;
    if ($v !== null && !$fresh) return $v;
    try {
        $row = Database::getInstance()->getConnection()
            ->query("SELECT setting_value FROM settings WHERE setting_key = 'pricing_schema_version' LIMIT 1")->fetch();
        $v = (string)($row['setting_value'] ?? '');
    } catch (Throwable $e) {
        $v = '';
    }
    return $v;
}

/** True once this database has the price-list tables and columns (jcPricingMigrate() finished). */
function jcPricingReady(): bool {
    return jcPricingVersion() !== '' && strcmp(jcPricingVersion(), JC_PRICING_VERSION) >= 0;
}

/**
 * Sets the database up if it isn't yet (see the header). Safe to call on every request:
 * one settings read when it's done. Returns jcPricingReady().
 */
function jcPricingEnsure(): bool {
    static $tried = false;
    if (jcPricingReady() || $tried) return jcPricingReady();
    $tried = true;
    try {
        $pdo = Database::getInstance()->getConnection();
        if ($pdo->inTransaction()) return false;   // DDL would commit the caller's transaction — a later request does it
        $failed = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'pricing_schema_failed_at' LIMIT 1")->fetch();
        if ($failed && strtotime((string)$failed['setting_value']) > time() - 600) return false;   // back off after a failure
        if ((int)$pdo->query("SELECT GET_LOCK('jc_pricing_setup', 3)")->fetchColumn() !== 1) return false;
        try {
            if (strcmp(jcPricingVersion(true), JC_PRICING_VERSION) >= 0) return true;   // another request just did it
            $summary = jcPricingMigrate($pdo);
            $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_type, description)
                           VALUES ('pricing_schema_version', :v, 'text', 'Price list + PT packages setup (includes/pricing_schema.php)')
                           ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([':v' => JC_PRICING_VERSION]);
            $pdo->exec("DELETE FROM settings WHERE setting_key = 'pricing_schema_failed_at'");
            jcPricingVersion(true);
            jcPricingCachesReset();
            error_log('Price list setup done: ' . json_encode($summary));
            return true;
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('jc_pricing_setup')")->fetchColumn();
        }
    } catch (Throwable $e) {
        error_log('Price list setup failed (retrying in 10 minutes): ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
        try {
            $pdo = Database::getInstance()->getConnection();
            if ($pdo->inTransaction()) $pdo->rollBack();
            $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_type) VALUES ('pricing_schema_failed_at', :t, 'text')
                           ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([':t' => date('Y-m-d H:i:s')]);
        } catch (Throwable $ignored) {}
        return false;
    }
}

/** Clears the per-request plan / fee / package lists after the setup changed them. */
function jcPricingCachesReset(): void {
    if (function_exists('jcPlansOnSale')) jcPlansOnSale('__reset');
    if (function_exists('jcSignupFees'))  jcSignupFees(true);
}

/** Does a column exist? (this database) */
function jcPricingHasColumn(PDO $pdo, string $table, string $column): bool {
    $st = $pdo->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c LIMIT 1");
    $st->execute([':t' => $table, ':c' => $column]);
    return (bool)$st->fetchColumn();
}

/** Schema, then the price list. Returns a summary for the log. Throws on failure. */
function jcPricingMigrate(PDO $pdo): array {
    // ── 1. Schema (each statement is safe to repeat) ─────────────────────
    $pdo->exec("ALTER TABLE payments
        ADD COLUMN IF NOT EXISTS term_months TINYINT UNSIGNED NULL DEFAULT NULL COMMENT 'Months bought when they differ from the plan''s duration_months; NULL = plan duration' AFTER plan_id,
        ADD COLUMN IF NOT EXISTS fee_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'One-time sign-up fees included in amount' AFTER amount,
        ADD COLUMN IF NOT EXISTS adjustment_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'Staff discount (< 0) or extra charge (> 0) included in amount' AFTER fee_amount,
        ADD COLUMN IF NOT EXISTS adjustment_reason VARCHAR(255) NULL DEFAULT NULL AFTER adjustment_amount,
        ADD COLUMN IF NOT EXISTS adjusted_by INT(11) NULL DEFAULT NULL AFTER adjustment_reason,
        ADD COLUMN IF NOT EXISTS adjusted_at DATETIME NULL DEFAULT NULL AFTER adjusted_by,
        ADD COLUMN IF NOT EXISTS list_price DECIMAL(10,2) NULL DEFAULT NULL COMMENT 'Plan / package price when it was sold, before fees and adjustments; NULL = older rows' AFTER adjusted_at");

    // payment_category: + 'PT Package' (only where the venue-rental migration added the column)
    $cat = $pdo->query("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'payment_category'")->fetchColumn();
    if ($cat !== false && stripos((string)$cat, 'PT Package') === false) {
        $pdo->exec("ALTER TABLE payments MODIFY COLUMN payment_category ENUM('Membership','Rental','PT Package') NOT NULL DEFAULT 'Membership'");
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS membership_fees (
        fee_id INT(11) NOT NULL AUTO_INCREMENT,
        fee_name VARCHAR(100) NOT NULL,
        amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        display_order INT(11) NOT NULL DEFAULT 0,
        updated_by INT(11) NULL DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (fee_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='One-time sign-up fees (Settings › Payment plans)'");
    $pdo->exec("ALTER TABLE membership_fees
        ADD COLUMN IF NOT EXISTS is_active TINYINT(1) NOT NULL DEFAULT 1,
        ADD COLUMN IF NOT EXISTS display_order INT(11) NOT NULL DEFAULT 0,
        ADD COLUMN IF NOT EXISTS updated_by INT(11) NULL DEFAULT NULL");

    $pdo->exec("CREATE TABLE IF NOT EXISTS pt_packages (
        package_id INT(11) NOT NULL AUTO_INCREMENT,
        package_name VARCHAR(100) NOT NULL,
        sessions SMALLINT UNSIGNED NOT NULL,
        price DECIMAL(10,2) NOT NULL,
        validity_days SMALLINT UNSIGNED NULL DEFAULT NULL COMMENT 'Days to use the sessions once active; NULL = no expiry',
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        display_order INT(11) NOT NULL DEFAULT 0,
        updated_by INT(11) NULL DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (package_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Personal-training packages (Settings › Payment plans)'");

    $mpp = "CREATE TABLE IF NOT EXISTS member_pt_packages (
        member_package_id INT(11) NOT NULL AUTO_INCREMENT,
        member_id INT(11) NOT NULL,
        trainer_id INT(11) NULL DEFAULT NULL,
        package_id INT(11) NULL DEFAULT NULL,
        package_name VARCHAR(100) NOT NULL,
        sessions_total SMALLINT UNSIGNED NOT NULL,
        sessions_used SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        price DECIMAL(10,2) NOT NULL,
        payment_id INT(11) NULL DEFAULT NULL,
        status ENUM('Pending','Active','Completed','Expired','Cancelled') NOT NULL DEFAULT 'Pending',
        activated_at DATETIME NULL DEFAULT NULL,
        completed_at DATETIME NULL DEFAULT NULL,
        cancelled_at DATETIME NULL DEFAULT NULL,
        expires_on DATE NULL DEFAULT NULL,
        notes VARCHAR(255) NULL DEFAULT NULL,
        created_by INT(11) NULL DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (member_package_id),
        UNIQUE KEY uq_mpp_payment (payment_id),
        KEY idx_mpp_member (member_id, status),
        KEY idx_mpp_trainer (trainer_id, status)%s
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='PT packages members bought'";
    try {
        $pdo->exec(sprintf($mpp, ",
            CONSTRAINT fk_mpp_member  FOREIGN KEY (member_id)  REFERENCES members (member_id)    ON DELETE CASCADE,
            CONSTRAINT fk_mpp_trainer FOREIGN KEY (trainer_id) REFERENCES trainers (trainer_id)  ON DELETE SET NULL,
            CONSTRAINT fk_mpp_package FOREIGN KEY (package_id) REFERENCES pt_packages (package_id) ON DELETE SET NULL,
            CONSTRAINT fk_mpp_payment FOREIGN KEY (payment_id) REFERENCES payments (payment_id)  ON DELETE SET NULL"));
    } catch (Throwable $e) {
        error_log('member_pt_packages: created without foreign keys (' . $e->getMessage() . ')');
        $pdo->exec(sprintf($mpp, ''));
    }

    $pdo->exec("ALTER TABLE sessions
        ADD COLUMN IF NOT EXISTS pt_package_id INT(11) NULL DEFAULT NULL COMMENT 'member_pt_packages row this completed session used' AFTER session_credit_used,
        ADD INDEX IF NOT EXISTS idx_sessions_pt_package (pt_package_id)");

    $pdo->exec("ALTER TABLE members
        ADD COLUMN IF NOT EXISTS contract_plan_id INT(11) NULL DEFAULT NULL COMMENT 'Plan of the current contract / paid-in-full term',
        ADD COLUMN IF NOT EXISTS contract_months TINYINT UNSIGNED NULL DEFAULT NULL COMMENT 'Its length in months',
        ADD COLUMN IF NOT EXISTS contract_rate DECIMAL(10,2) NULL DEFAULT NULL COMMENT 'Monthly price locked in for the contract',
        ADD COLUMN IF NOT EXISTS contract_start DATE NULL DEFAULT NULL,
        ADD COLUMN IF NOT EXISTS contract_end DATE NULL DEFAULT NULL COMMENT 'First day after the contract'");

    // ── 2–3. Data, all or nothing ────────────────────────────────────────
    require_once __DIR__ . '/payment_proofs.php';
    require_once __DIR__ . '/plan_sync.php';
    $summary = ['list_prices' => 0, 'fees' => [], 'pt' => [], 'plans_added' => [], 'plans_retired' => []];
    $pdo->beginTransaction();
    try {
        // 2. Payments waiting for verification keep the price they were sold at (today's catalog)
        $hasCat = jcPricingHasColumn($pdo, 'payments', 'payment_category');
        $rows = $pdo->query("SELECT p.*, m.membership_plan_id FROM payments p JOIN members m ON m.member_id = p.member_id
                             WHERE p.payment_status = 'Pending' AND p.list_price IS NULL"
                             . ($hasCat ? " AND p.payment_category = 'Membership'" : ''))->fetchAll(PDO::FETCH_ASSOC);
        $set = $pdo->prepare("UPDATE payments SET list_price = :lp WHERE payment_id = :id AND list_price IS NULL");
        foreach ($rows as $r) {
            [$price] = jcPaymentRowPrice($r, $r['membership_plan_id']);
            if ($price !== null) { $set->execute([':lp' => $price, ':id' => $r['payment_id']]); $summary['list_prices']++; }
        }

        $uid = jcPlanSyncUserId() ?: null;

        // 3a. One-time fees: the price list's, by name; any other fee stops being charged
        $keepFees = [];
        foreach (JC_PRICE_LIST_FEES as $i => $f) {
            $st = $pdo->prepare("SELECT fee_id FROM membership_fees WHERE LOWER(TRIM(fee_name)) = LOWER(:n) ORDER BY fee_id LIMIT 1");
            $st->execute([':n' => $f['name']]);
            $id = (int)$st->fetchColumn();
            if ($id) {
                $pdo->prepare("UPDATE membership_fees SET amount = :a, is_active = 1, display_order = :o, updated_by = :u WHERE fee_id = :id")
                    ->execute([':a' => $f['amount'], ':o' => $i + 1, ':u' => $uid, ':id' => $id]);
            } else {
                $pdo->prepare("INSERT INTO membership_fees (fee_name, amount, is_active, display_order, updated_by) VALUES (:n, :a, 1, :o, :u)")
                    ->execute([':n' => $f['name'], ':a' => $f['amount'], ':o' => $i + 1, ':u' => $uid]);
                $id = (int)$pdo->lastInsertId();
            }
            $keepFees[] = $id;
            $summary['fees'][] = $f['name'] . ' ₱' . number_format($f['amount']);
        }
        $pdo->exec("UPDATE membership_fees SET is_active = 0 WHERE fee_id NOT IN (" . implode(',', array_map('intval', $keepFees)) . ")");

        // 3b. PT packages, by number of sessions
        foreach (JC_PRICE_LIST_PT as $i => $p) {
            $st = $pdo->prepare("SELECT package_id FROM pt_packages WHERE sessions = :s ORDER BY package_id LIMIT 1");
            $st->execute([':s' => $p['sessions']]);
            $id = (int)$st->fetchColumn();
            if ($id) {
                $pdo->prepare("UPDATE pt_packages SET package_name = :n, price = :p, is_active = 1, display_order = :o, updated_by = :u WHERE package_id = :id")
                    ->execute([':n' => $p['name'], ':p' => $p['price'], ':o' => $i + 1, ':u' => $uid, ':id' => $id]);
            } else {
                $pdo->prepare("INSERT INTO pt_packages (package_name, sessions, price, is_active, display_order, updated_by) VALUES (:n, :s, :p, 1, :o, :u)")
                    ->execute([':n' => $p['name'], ':s' => $p['sessions'], ':p' => $p['price'], ':o' => $i + 1, ':u' => $uid]);
            }
            $summary['pt'][] = $p['name'] . ' ₱' . number_format($p['price']);
        }

        // 3c. Membership plans (payment_configurations + their membership_plans rows)
        $keep = [];
        foreach (JC_PRICE_LIST_PLANS as $i => $p) {
            $meta = jcPlanMetaNormalize([
                'catalog_key' => $p['key'], 'billing' => $p['billing'], 'duration_months' => $p['duration'],
                'commitment_months' => $p['commitment'], 'bonus_months' => $p['bonus'], 'trainer_sessions' => 0, 'plan_type' => 'basic',
            ]);
            $st = $pdo->prepare("SELECT id, linked_plan_id FROM payment_configurations
                                 WHERE JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.catalog_key')) = :k ORDER BY id LIMIT 1");
            $st->execute([':k' => $p['key']]);
            $pc = $st->fetch(PDO::FETCH_ASSOC);
            if ($pc) {
                $pdo->prepare("UPDATE payment_configurations SET name = :n, description = :d, amount = :a, is_active = 1, is_promo = 0,
                                      promo_end_date = NULL, display_order = :o, metadata = :m, updated_at = NOW() WHERE id = :id")
                    ->execute([':n' => $p['name'], ':d' => $p['desc'], ':a' => $p['amount'], ':o' => $i + 1, ':m' => json_encode($meta), ':id' => $pc['id']]);
                $pcId = (int)$pc['id']; $linked = $pc['linked_plan_id'] ? (int)$pc['linked_plan_id'] : null;
            } else {
                $pdo->prepare("INSERT INTO payment_configurations (name, description, amount, currency, payment_type, is_active, display_order, metadata, is_promo, created_by)
                               VALUES (:n, :d, :a, 'PHP', 'membership', 1, :o, :m, 0, :u)")
                    ->execute([':n' => $p['name'], ':d' => $p['desc'], ':a' => $p['amount'], ':o' => $i + 1, ':m' => json_encode($meta), ':u' => $uid]);
                $pcId = (int)$pdo->lastInsertId(); $linked = null;
                $summary['plans_added'][] = $p['name'];
            }
            $planId = jcSyncMembershipPlan(['id' => $pcId, 'name' => $p['name'], 'description' => $p['desc'], 'amount' => $p['amount'],
                                            'metadata' => $meta, 'linked_plan_id' => $linked, 'is_active' => 1]);
            if (!$planId) throw new RuntimeException('Could not create the membership plan for ' . $p['name']);
            $keep[$pcId] = ['name' => $p['name'], 'amount' => $p['amount'], 'meta' => $meta];
        }

        // Every other plan stops selling; members on one keep it until they renew
        $ids = implode(',', array_map('intval', array_keys($keep)));
        $old = $pdo->query("SELECT id, name, linked_plan_id FROM payment_configurations WHERE is_active = 1 AND id NOT IN ($ids)")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($old as $o) {
            $pdo->prepare("UPDATE payment_configurations SET is_active = 0, updated_at = NOW() WHERE id = :id")->execute([':id' => $o['id']]);
            if ($o['linked_plan_id']) $pdo->prepare("UPDATE membership_plans SET is_active = 0 WHERE plan_id = :p")->execute([':p' => $o['linked_plan_id']]);
            $summary['plans_retired'][] = $o['name'];
        }
        // membership_plans rows no configuration sells any more (older data) stop showing in staff lists too
        $pdo->exec("UPDATE membership_plans mp SET mp.is_active = 0
                    WHERE mp.is_active = 1 AND NOT EXISTS (SELECT 1 FROM payment_configurations pc WHERE pc.linked_plan_id = mp.plan_id AND pc.is_active = 1)");

        // payment_audit_logs: the Audit trail's "Payment config" history
        $audit = $pdo->prepare("INSERT INTO payment_audit_logs (payment_config_id, action, new_data, changed_by, ip_address, user_agent)
                                VALUES (:id, :act, :data, :u, :ip, 'price list setup')");
        foreach ($keep as $id => $k) $audit->execute([':id' => $id, ':act' => 'UPDATE', ':data' => json_encode(['name' => $k['name'], 'amount' => $k['amount'], 'metadata' => $k['meta']]), ':u' => $uid, ':ip' => $_SERVER['REMOTE_ADDR'] ?? null]);
        foreach ($old as $o) $audit->execute([':id' => $o['id'], ':act' => 'DELETE', ':data' => json_encode(['name' => $o['name'], 'reason' => 'Replaced by the 2026-10-18 price list']), ':u' => $uid, ':ip' => $_SERVER['REMOTE_ADDR'] ?? null]);

        // The homepage price table: the new plans, in order (eyebrow, heading and styles kept)
        if (function_exists('getSingletonSection')) {
            $section = getSingletonSection('homepage', 'pricing');
            $data    = $section ? (json_decode($section['block_data'] ?? '{}', true) ?: []) : [];
            $tiers   = [];
            foreach ($keep as $id => $k) {
                $tiers[] = ['name' => $k['name'], 'price' => number_format($k['amount']), 'period' => jcPlanTierPeriod($k['meta']),
                            'cta_label' => 'Get Started', 'is_featured' => false,
                            'features' => jcPlanTierFeatures($k['meta'], (float)$k['amount']), 'payment_config_id' => (int)$id];
            }
            jcSavePricingBlock($section, $data, $tiers, (int)$uid);
        }

        $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id, old_data, new_data, ip_address, user_agent)
                       VALUES (:u, 'PRICE_LIST_UPDATE', 'payment_configurations', NULL, :old, :new, :ip, :ua)")
            ->execute([':u' => $uid, ':old' => json_encode(['retired_plans' => $summary['plans_retired']]),
                       ':new' => json_encode(['plans' => array_column($keep, 'name'), 'one_time_fees' => $summary['fees'], 'pt_packages' => $summary['pt'],
                                              'pending_payments_priced' => $summary['list_prices']]),
                       ':ip' => $_SERVER['REMOTE_ADDR'] ?? null, ':ua' => 'price list setup']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $summary;
}
