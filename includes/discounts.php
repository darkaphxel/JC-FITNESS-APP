<?php
// ============================================================================
// DISCOUNTS — the list staff pick a discount from in every payment dialog
// (PM Settings › Payment plans › Discounts), the Brand Ambassador's limit for a
// discount that isn't on the list, and the database setup of this round (also
// used by the "Sales records" import and "Other" sales):
//
//   payment_discounts                   name + percent + what it is for
//                                       (membership / PT packages / both)
//   payments.discount_id / discount_percent   the listed discount a payment got,
//                                       or the % of a custom one (the ₱ stays in
//                                       adjustment_amount, the words in adjustment_reason)
//   payments.item_label                 what an 'Other' sale was ("Walk-in", "Locker")
//   payments.payment_category           + 'Other'
//   member_pt_packages.validity_days    use-by days of THIS purchase (package × months)
//   member_pt_packages.import_batch_id  the Sales import that created it (Undo)
//   import_batches.import_type          + 'sales'
//   settings.max_ba_discount_pct        default 50 — replaces the ₱500 max_ba_discount
//
// A listed discount always applies in full (the PM put it on the list); a
// Brand Ambassador's own discount ("Other discount") can be up to
// max_ba_discount_pct of the plan / package price. The Project Manager has no limit.
// A percentage is taken off the plan / package price, never the one-time fees.
//
// jcDiscountsEnsure() sets a database up once (settings.discounts_schema_version),
// never inside a transaction, and backs off for 10 minutes after a failure — the same
// way includes/pricing_schema.php does. migrations/2026_10_discounts_sales_import.sql
// is the same DDL for phpMyAdmin.
// ============================================================================

require_once __DIR__ . '/plan_pricing.php';   // the price-list tables this builds on (member_pt_packages, adjustment columns)

const JC_DISCOUNTS_VERSION       = '2026-10-26.1';
const JC_DISCOUNT_FOR            = ['all' => 'Membership and PT', 'membership' => 'Membership only', 'pt' => 'PT packages only'];
const JC_BA_DISCOUNT_PCT_DEFAULT = 50;
// First list on a new database — the Project Manager edits or removes them in Settings
const JC_DISCOUNT_STARTERS = [
    ['name' => 'Promo',          'percent' => 5,  'for' => 'all'],
    ['name' => 'Student',        'percent' => 10, 'for' => 'all'],
    ['name' => 'Senior citizen', 'percent' => 20, 'for' => 'all'],
    ['name' => 'PWD',            'percent' => 20, 'for' => 'all'],
];

/** settings.discounts_schema_version on this database ('' = never set up). */
function jcDiscountsVersion(bool $fresh = false): string {
    static $v = null;
    if ($v !== null && !$fresh) return $v;
    try {
        $row = Database::getInstance()->getConnection()
            ->query("SELECT setting_value FROM settings WHERE setting_key = 'discounts_schema_version' LIMIT 1")->fetch();
        $v = (string)($row['setting_value'] ?? '');
    } catch (Throwable $e) {
        $v = '';
    }
    return $v;
}

/** True once this database has the discount list and the columns above. */
function jcDiscountsReady(): bool {
    return jcDiscountsVersion() !== '' && strcmp(jcDiscountsVersion(), JC_DISCOUNTS_VERSION) >= 0;
}

/** Sets the database up if it isn't yet. Safe on every request (one settings read once done). */
function jcDiscountsEnsure(): bool {
    static $tried = false;
    if (jcDiscountsReady() || $tried) return jcDiscountsReady();
    $tried = true;
    if (!jcPricingReady()) return false;   // the price-list setup comes first; a later request does this
    try {
        $pdo = Database::getInstance()->getConnection();
        if ($pdo->inTransaction()) return false;   // DDL would commit the caller's transaction
        $failed = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'discounts_schema_failed_at' LIMIT 1")->fetch();
        if ($failed && strtotime((string)$failed['setting_value']) > time() - 600) return false;
        if ((int)$pdo->query("SELECT GET_LOCK('jc_discounts_setup', 3)")->fetchColumn() !== 1) return false;
        try {
            if (strcmp(jcDiscountsVersion(true), JC_DISCOUNTS_VERSION) >= 0) return true;   // another request just did it
            $summary = jcDiscountsMigrate($pdo);
            $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_type, description)
                           VALUES ('discounts_schema_version', :v, 'text', 'Discount list + sales import setup (includes/discounts.php)')
                           ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([':v' => JC_DISCOUNTS_VERSION]);
            $pdo->exec("DELETE FROM settings WHERE setting_key = 'discounts_schema_failed_at'");
            jcDiscountsVersion(true);
            error_log('Discounts setup done: ' . json_encode($summary));
            return true;
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('jc_discounts_setup')")->fetchColumn();
        }
    } catch (Throwable $e) {
        error_log('Discounts setup failed (retrying in 10 minutes): ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
        try {
            $pdo = Database::getInstance()->getConnection();
            if ($pdo->inTransaction()) $pdo->rollBack();
            $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_type) VALUES ('discounts_schema_failed_at', :t, 'text')
                           ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([':t' => date('Y-m-d H:i:s')]);
        } catch (Throwable $ignored) {}
        return false;
    }
}

/** Adds $value to an ENUM column when it isn't there yet (keeps every existing value and the default). */
function jcDiscountsEnumAdd(PDO $pdo, string $table, string $column, string $value, string $tail): void {
    $st = $pdo->prepare("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c");
    $st->execute([':t' => $table, ':c' => $column]);
    $type = $st->fetchColumn();
    if ($type === false || !preg_match('/^enum\((.*)\)$/i', (string)$type, $m)) return;   // no such column (an older copy): nothing to do
    if (preg_match("/'" . preg_quote($value, '/') . "'/", $m[1])) return;
    $pdo->exec("ALTER TABLE `$table` MODIFY COLUMN `$column` ENUM(" . $m[1] . ", " . $pdo->quote($value) . ") $tail");
}

/** The schema (each step safe to repeat) and the starter list. Returns a summary for the log. Throws on failure. */
function jcDiscountsMigrate(PDO $pdo): array {
    $summary = ['starters' => 0];
    $pdo->exec("CREATE TABLE IF NOT EXISTS payment_discounts (
        discount_id INT(11) NOT NULL AUTO_INCREMENT,
        discount_name VARCHAR(80) NOT NULL,
        percent DECIMAL(5,2) NOT NULL COMMENT 'Taken off the plan / package price (one-time fees excluded)',
        applies_to ENUM('all','membership','pt') NOT NULL DEFAULT 'all',
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        display_order INT(11) NOT NULL DEFAULT 0,
        created_by INT(11) NULL DEFAULT NULL,
        updated_by INT(11) NULL DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (discount_id),
        KEY idx_pd_active (is_active, display_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Discounts staff pick from (Settings › Payment plans)'");

    $pdo->exec("ALTER TABLE payments
        ADD COLUMN IF NOT EXISTS discount_id INT(11) NULL DEFAULT NULL COMMENT 'payment_discounts row the discount came from (NULL = none / a custom one)' AFTER adjustment_reason,
        ADD COLUMN IF NOT EXISTS discount_percent DECIMAL(5,2) NULL DEFAULT NULL COMMENT 'Percent of the plan / package price taken off' AFTER discount_id,
        ADD COLUMN IF NOT EXISTS item_label VARCHAR(120) NULL DEFAULT NULL COMMENT 'What an Other sale was (imported sales)'");
    jcDiscountsEnumAdd($pdo, 'payments', 'payment_category', 'Other', "NOT NULL DEFAULT 'Membership'");

    $pdo->exec("ALTER TABLE member_pt_packages
        ADD COLUMN IF NOT EXISTS validity_days SMALLINT UNSIGNED NULL DEFAULT NULL COMMENT 'Use-by days of this purchase (package validity × months); NULL = the package''s' AFTER expires_on,
        ADD COLUMN IF NOT EXISTS import_batch_id INT(11) NULL DEFAULT NULL COMMENT 'import_batches row that created it (Sales records import)',
        ADD INDEX IF NOT EXISTS idx_mpp_import_batch (import_batch_id)");

    // the Sales records import (only where the data-import tables exist; their migration file has 'sales' too)
    jcDiscountsEnumAdd($pdo, 'import_batches', 'import_type', 'sales', 'NOT NULL');

    $pdo->prepare("INSERT IGNORE INTO settings (setting_key, setting_value, setting_type, description)
                   VALUES ('max_ba_discount_pct', :v, 'number', 'Largest discount (%) a Club Admin can give that is not on the discount list')")
        ->execute([':v' => (string)JC_BA_DISCOUNT_PCT_DEFAULT]);

    if ((int)$pdo->query("SELECT COUNT(*) FROM payment_discounts")->fetchColumn() === 0) {
        $ins = $pdo->prepare("INSERT INTO payment_discounts (discount_name, percent, applies_to, is_active, display_order) VALUES (:n, :p, :f, 1, :o)");
        foreach (JC_DISCOUNT_STARTERS as $i => $d) {
            $ins->execute([':n' => $d['name'], ':p' => $d['percent'], ':f' => $d['for'], ':o' => $i + 1]);
            $summary['starters']++;
        }
    }
    return $summary;
}

// ── The list ────────────────────────────────────────────────────────────

/** "20%" · "12.5%" */
function jcDiscountPctText($pct): string {
    $p = round((float)$pct, 2);
    return rtrim(rtrim(number_format($p, 2, '.', ''), '0'), '.') . '%';
}

/** What a payment's reason reads for a discount: "Senior citizen (20%)". */
function jcDiscountReasonText(string $name, $pct): string {
    return trim($name) . ' (' . jcDiscountPctText($pct) . ')';
}

/**
 * Discounts in display order. $for: 'membership' | 'pt' = the ones that apply to it; null = all.
 * $all: inactive ones too (Settings). Row: id, name, percent, for, active, order, used (payments).
 */
function jcDiscountList(?string $for = null, bool $all = false): array {
    static $cache = [];
    $k = ($for ?? '*') . '|' . (int)$all;
    if (isset($cache[$k])) return $cache[$k];
    if (!jcDiscountsReady()) return $cache[$k] = [];
    try {
        $rows = Database::getInstance()->query("SELECT discount_id, discount_name, percent, applies_to, is_active, display_order
                                                FROM payment_discounts " . ($all ? '' : 'WHERE is_active = 1 ') . "
                                                ORDER BY display_order ASC, percent ASC, discount_id ASC")->resultSet();
    } catch (Throwable $e) {
        error_log('jcDiscountList: ' . $e->getMessage());
        return $cache[$k] = [];
    }
    $out = [];
    foreach ($rows as $r) {
        if ($for !== null && $r['applies_to'] !== 'all' && $r['applies_to'] !== $for) continue;
        $out[] = [
            'id'      => (int)$r['discount_id'],
            'name'    => html_entity_decode((string)$r['discount_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'percent' => round((float)$r['percent'], 2),
            'for'     => (string)$r['applies_to'],
            'active'  => (int)$r['is_active'] === 1,
            'order'   => (int)$r['display_order'],
        ];
    }
    return $cache[$k] = $out;
}

/** One listed discount by id (active only unless $any), or null. */
function jcDiscount(int $id, bool $any = false): ?array {
    if ($id <= 0 || !jcDiscountsReady()) return null;
    $r = Database::getInstance()->query("SELECT discount_id, discount_name, percent, applies_to, is_active FROM payment_discounts WHERE discount_id = :id")
                                ->bind(':id', $id)->single();
    if (!$r || (!$any && (int)$r['is_active'] !== 1)) return null;
    return ['id' => (int)$r['discount_id'], 'name' => html_entity_decode((string)$r['discount_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'percent' => round((float)$r['percent'], 2), 'for' => (string)$r['applies_to'], 'active' => (int)$r['is_active'] === 1];
}

/** Does a listed discount apply to what is being paid ('membership' | 'pt')? */
function jcDiscountApplies(array $d, string $for): bool {
    return $d['for'] === 'all' || $d['for'] === $for;
}

/**
 * Largest custom discount (% of the plan / package price) a Brand Ambassador may give — one
 * that isn't on the list. 0 = only listed discounts. Before the setup: the default.
 */
function jcMaxBaDiscountPct(): float {
    $v = function_exists('getSetting') ? getSetting('max_ba_discount_pct', JC_BA_DISCOUNT_PCT_DEFAULT) : JC_BA_DISCOUNT_PCT_DEFAULT;
    if ($v === null || $v === '') $v = JC_BA_DISCOUNT_PCT_DEFAULT;
    return max(0.0, min(100.0, round((float)$v, 2)));
}

// Last, so every constant above exists: set this database up if it isn't yet.
jcDiscountsEnsure();
