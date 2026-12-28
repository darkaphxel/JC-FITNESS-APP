<?php
// ============================================================
// JC Fitness — Data import (BA Settings › Data Import / Import History)
//
// Brings a gym's existing records (Excel .xlsx or CSV) into the system, in
// this order because each type needs the one before it:
//   1 members      → users + members rows (+ the PARQ health declaration)
//   2 payments     → payments rows; they decide each migrated member's dates
//                    and status (jcImportRecomputeMembership, the app's rules)
//   3 attendance   → attendance_logs (Entry + Exit)
//   4 assignments  → members.primary_trainer_id + trainer_assignment_log
//   5 sales        → the gym's sales logbook on its own (Month, Date, First / Last
//                    Name, Remarks, AR/SI No., Transaction, Mode of Payment, Amount,
//                    Sale Person, PT Name): each row a past payment; a person not
//                    in the system becomes a member (one per name); each distinct
//                    Transaction is matched to a plan, a PT package or an "other
//                    sale" (walk-in, fees…) on the upload screen
//
// Flow (brand_ambassador/data_import_api.php drives it):
//   upload   → the file is parsed into rows.json in a private work folder
//              (outside the web root, jcImportBaseDir) — nothing in the DB
//   validate → jcImportValidate(): every row Valid / Warning / Error, saved
//              as plan.json — still nothing in the DB
//   import   → includes/data_import_run.php: one import_batches row, then
//              chunks, each in its own transaction; a failure rolls the whole
//              batch back. The work folder is deleted when it ends.
//
// This file: schema check, storage, file reading, field definitions,
// header matching, value normalizers, validation, templates and the
// "error rows" export. Writing/undoing lives in data_import_run.php.
// Schema: migrations/2026_10_data_import.sql (jcImportSchemaReady heals it).
// ============================================================

require_once __DIR__ . '/registration_rules.php';     // JC_PHONE_REGEX, jcRegistrationOptions, jcNormName, jcAgeOn
require_once __DIR__ . '/registration_content.php';   // JC_PARQ_FORM_VERSION
require_once __DIR__ . '/acquisition_sources.php';
require_once __DIR__ . '/plan_pricing.php';           // jcTermPriceForPlan, jcPaymentTermReady
require_once __DIR__ . '/pt_packages.php';            // the PT catalog (Sales records: PT rows)
require_once __DIR__ . '/discounts.php';              // the Sales records columns (payments.item_label, 'Other', mpp.import_batch_id)
require_once __DIR__ . '/jc_xlsx.php';

const JC_IMPORT_TYPES          = ['members', 'payments', 'attendance', 'assignments', 'sales'];
const JC_IMPORT_MAX_BYTES      = 5242880;   // 5 MB
const JC_IMPORT_MAX_ROWS       = 5000;
const JC_IMPORT_WORK_TTL       = 86400;     // abandoned uploads are deleted after a day
const JC_IMPORT_STALE_MINUTES  = 15;        // a 'running' batch untouched this long = interrupted
const JC_IMPORT_CHUNK          = ['members' => 40, 'payments' => 250, 'attendance' => 400, 'assignments' => 150, 'sales' => 120];
// Sales records: what a Transaction value is, and whether its PT packages still run
const JC_IMPORT_SALE_KINDS     = ['plan' => 'Membership plan', 'pt' => 'PT package', 'other' => 'Other sale', 'skip' => 'Don’t import'];
const JC_IMPORT_PT_DAYS        = [60 => 'Still running if bought in the last 60 days', 30 => 'Still running if bought in the last 30 days',
                                  90 => 'Still running if bought in the last 90 days', 0 => 'All used up (history only)', -1 => 'All still running'];
const JC_IMPORT_EXAMPLE_CODE   = 'OLD-0001';
const JC_IMPORT_EXAMPLE_EMAIL  = 'juan.delacruz@example.com';
const JC_IMPORT_EXAMPLE_RECEIPT = 'SI-000123';                                                        // the Sales records template's example row
const JC_IMPORT_PAY_METHODS    = ['Cash', 'GCash', 'Bank Transfer', 'Credit Card', 'Debit Card'];   // payments.payment_method enum
const JC_IMPORT_GENDERS        = JC_GENDER_OPTIONS;                                                  // = sign-up / BA Add Member (registration_rules.php)

/** The four types, in import order. */
function jcImportTypes(): array {
    return [
        'members'     => ['no' => 1, 'label' => 'Members', 'noun' => 'member', 'icon' => 'fa-users',
                          'desc' => 'Personal details, branch, join date, plan and health declaration answers.'],
        'payments'    => ['no' => 2, 'label' => 'Payments', 'noun' => 'payment', 'icon' => 'fa-receipt',
                          'desc' => 'Membership payments and the periods they paid for. These set each member’s status.'],
        'attendance'  => ['no' => 3, 'label' => 'Attendance', 'noun' => 'check-in', 'icon' => 'fa-clipboard-check',
                          'desc' => 'Check-ins: the date, time in and time out of each visit.'],
        'assignments' => ['no' => 4, 'label' => 'Trainer assignments', 'noun' => 'assignment', 'icon' => 'fa-dumbbell',
                          'desc' => 'Which trainer each member with personal training works with.'],
        'sales'       => ['no' => 5, 'label' => 'Sales records', 'noun' => 'sale', 'icon' => 'fa-cash-register',
                          'desc' => 'Your sales logbook — date, name, AR/SI no., transaction, mode of payment, amount, sale person and PT name. Works on its own.'],
    ];
}

/**
 * True once the Sales records import can run: the discount/sales setup (includes/discounts.php) added
 * payments.item_label, the 'Other' payment type and member_pt_packages.import_batch_id, and
 * import_batches takes 'sales'. $heal adds the 'sales' type when only that is missing (outside a transaction).
 */
function jcImportSalesReady(bool $heal = false): bool {
    if (!jcDiscountsReady() || !jcImportSchemaReady()) return false;
    $db = Database::getInstance();
    try {
        $type = (string)($db->query("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                                     AND TABLE_NAME = 'import_batches' AND COLUMN_NAME = 'import_type'")->single()['COLUMN_TYPE'] ?? '');
        if (stripos($type, "'sales'") !== false) return true;
        if (!$heal || $db->getConnection()->inTransaction()) return false;
        jcDiscountsEnumAdd($db->getConnection(), 'import_batches', 'import_type', 'sales', 'NOT NULL');
        return true;
    } catch (Throwable $e) {
        error_log('jcImportSalesReady: ' . $e->getMessage());
        return false;
    }
}

// ─────────────────────────────────────────────────────────────
// Schema
// ─────────────────────────────────────────────────────────────

/** True once migrations/2026_10_data_import.sql has run; $heal runs it (outside a transaction — DDL commits). */
function jcImportSchemaReady(bool $heal = false): bool {
    static $ready = null;
    if ($ready) return true;
    $db = Database::getInstance();
    try {
        $n = (int)($db->query("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND (
                (TABLE_NAME = 'import_batches' AND COLUMN_NAME IN ('unchanged_count', 'last_activity_at'))
             OR (TABLE_NAME = 'import_batch_rows' AND COLUMN_NAME = 'row_no')
             OR (TABLE_NAME = 'members' AND COLUMN_NAME IN ('is_migrated', 'migration_completed_at', 'import_batch_id', 'legacy_member_code'))
             OR (TABLE_NAME = 'payments' AND COLUMN_NAME IN ('import_batch_id', 'period_start', 'period_end'))
             OR (TABLE_NAME IN ('attendance_logs', 'trainer_assignment_log') AND COLUMN_NAME = 'import_batch_id')
             OR (TABLE_NAME = 'users' AND COLUMN_NAME = 'must_change_password'))")->single()['n'] ?? 0);
        $ready = $n >= 13;
        if (!$ready && $heal && !$db->getConnection()->inTransaction()) {
            $sql = (string)file_get_contents(__DIR__ . '/../migrations/2026_10_data_import.sql');
            $sql = preg_replace('/^\s*--.*$/m', '', $sql);
            foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) as $stmt) {
                if (trim($stmt) !== '') $db->getConnection()->exec($stmt);
            }
            $ready = true;
        }
    } catch (Exception $e) {
        error_log('jcImportSchemaReady: ' . $e->getMessage());
        $ready = false;
    }
    return (bool)$ready;
}

// ─────────────────────────────────────────────────────────────
// Access — BA only, on every page and endpoint
// ─────────────────────────────────────────────────────────────

/**
 * Stops anyone who isn't a signed-in Brand Ambassador with a branch.
 * $json: answer 401/403 JSON (API) instead of a page. Returns [user_id, branch_id].
 */
function jcImportRequireBa(bool $json = true): array {
    $session = Session::getInstance();
    $deny = function (int $code, string $msg) use ($json) {
        http_response_code($code);
        if ($json) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $msg]);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<div class="jc-page"><div class="jc-empty"><i class="fa-solid fa-lock" aria-hidden="true"></i>'
               . '<p class="jc-empty-title">Access denied</p><p class="jc-empty-text">' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p></div></div>';
        }
        exit;
    };
    if (!$session->isLoggedIn()) {
        if ($json) $deny(401, 'Your session has ended. Please sign in again.');
        header('Location: ' . APP_URL . '/login.php');
        exit;
    }
    Auth::getInstance()->requireLogin();   // re-checks a deactivated account / changed password
    if ($session->getUserRole() !== 'brand_ambassador') {
        $deny(403, 'Data import is only available to Club Admins.');
    }
    $branch = (int)$session->getBranchId();
    if ($branch <= 0) $deny(403, 'Your account is not assigned to a branch. Please contact the Project Manager.');
    return [(int)$session->getUserId(), $branch];
}

// ─────────────────────────────────────────────────────────────
// Private work folders (uploads never live in the public web root)
// ─────────────────────────────────────────────────────────────

/** <parent of the web root>/jc_private/imports, or JC_IMPORT_DIR; storage/imports (web access denied) as a fallback. */
function jcImportBaseDir(): string {
    static $dir = null;
    if ($dir !== null) return $dir;
    $env = getenv('JC_IMPORT_DIR');
    $candidates = $env ? [$env] : [dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'jc_private' . DIRECTORY_SEPARATOR . 'imports',
                                   dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'imports'];
    foreach ($candidates as $c) {
        if ((is_dir($c) || @mkdir($c, 0750, true)) && is_writable($c)) return $dir = (realpath($c) ?: $c);
    }
    throw new RuntimeException('There is no writable folder for uploaded import files.');
}

function jcImportReadJson(string $path): ?array {
    if (!is_file($path)) return null;
    $d = json_decode((string)file_get_contents($path), true);
    return is_array($d) ? $d : null;
}

function jcImportWriteJson(string $path, array $data): void {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false || file_put_contents($path, $json, LOCK_EX) === false) throw new RuntimeException('Could not save the import work file.');
}

/** A new work folder for one upload. Returns [token, dir]. */
function jcImportNewWork(array $meta): array {
    $token = bin2hex(random_bytes(16));
    $dir = jcImportBaseDir() . DIRECTORY_SEPARATOR . $token;
    if (!mkdir($dir, 0750, true)) throw new RuntimeException('Could not create the import work folder.');
    jcImportWriteJson($dir . '/meta.json', $meta + ['created' => time()]);
    return [$token, $dir];
}

/** The work folder for $token if it belongs to $uid, else null. */
function jcImportWork(string $token, int $uid): ?array {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) return null;
    $dir = jcImportBaseDir() . DIRECTORY_SEPARATOR . $token;
    $meta = jcImportReadJson($dir . '/meta.json');
    if (!$meta || (int)($meta['owner'] ?? 0) !== $uid) return null;
    return ['token' => $token, 'dir' => $dir, 'meta' => $meta];
}

function jcImportDeleteWork(?string $dir): void {
    if (!$dir || !is_dir($dir)) return;
    $base = jcImportBaseDir();
    $real = realpath($dir);
    if (!$real || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0) return;   // never outside the import folder
    foreach (glob($real . DIRECTORY_SEPARATOR . '*') ?: [] as $f) { if (is_file($f)) @unlink($f); }
    @rmdir($real);
}

/**
 * Deletes abandoned uploads: anyone's older than JC_IMPORT_WORK_TTL, and $owner's own
 * uploads that never started importing and are over an hour old (they left the page).
 */
function jcImportPurgeStale(int $owner = 0): void {
    try {
        foreach (glob(jcImportBaseDir() . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $d) {
            if (!preg_match('/[a-f0-9]{32}$/', $d)) continue;
            $meta = jcImportReadJson($d . '/meta.json');
            $created = (int)($meta['created'] ?? @filemtime($d));
            $mineIdle = $owner && (int)($meta['owner'] ?? 0) === $owner && empty($meta['batch_id']) && $created < time() - 3600;
            if (($created && $created < time() - JC_IMPORT_WORK_TTL) || $mineIdle) jcImportDeleteWork($d);
        }
    } catch (Throwable $e) {
        error_log('jcImportPurgeStale: ' . $e->getMessage());
    }
}

// ─────────────────────────────────────────────────────────────
// Reading .csv / .xlsx
// ─────────────────────────────────────────────────────────────

/** One cell as a trimmed string; drops the "'" formula guard our own error files add. */
function jcImportCell($v): string {
    if ($v === null || is_bool($v)) return $v ? '1' : '';
    if (is_float($v)) $v = (floor($v) == $v && abs($v) < 1e15) ? (string)(int)$v : (string)$v;
    $s = trim(str_replace("\xC2\xA0", ' ', (string)$v));
    if (preg_match("/^'[=+\\-@\t\r]/", $s)) $s = substr($s, 1);
    return $s;
}

/** Spreadsheet column letter for a 0-based index. */
function jcImportColLetter(int $i): string { return JcXlsx::col($i + 1); }

/**
 * Parses an uploaded file. Returns ['ok', 'message', 'headers' => [..], 'rows' => [['n' => rowNo, 'c' => [cells]], …], 'sheet'].
 * Header = the first non-empty row. Blank rows and rows starting with "#" (the template's
 * column guide) are skipped.
 */
function jcImportReadFile(string $path, string $ext): array {
    $fail = fn($m) => ['ok' => false, 'message' => $m, 'headers' => [], 'rows' => [], 'sheet' => null];
    $sheet = null;
    if ($ext === 'xlsx') {
        require_once __DIR__ . '/../vendor/autoload.php';
        $x = \Shuchkin\SimpleXLSX::parse($path);
        if (!$x) return $fail('We couldn’t read this Excel file. Open it in Excel, save it again as .xlsx (or CSV) and upload that.');
        $idx = 0;
        foreach ($x->sheetNames() as $i => $name) {
            if (!preg_match('/instruction|guide|read ?me|help|how to/i', (string)$name)) { $idx = (int)$i; $sheet = (string)$name; break; }
        }
        $grid = [];
        foreach ($x->rows($idx) as $i => $r) $grid[$i + 1] = $r;
    } else {
        $raw = (string)file_get_contents($path);
        if (strncmp($raw, 'PK', 2) === 0) return $fail('This file is an Excel workbook with a .csv name. Save it as .xlsx (or as CSV) and upload it again.');
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0)      $raw = substr($raw, 3);
        elseif (strncmp($raw, "\xFF\xFE", 2) === 0)     $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        elseif (strncmp($raw, "\xFE\xFF", 2) === 0)     $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        elseif (!mb_check_encoding($raw, 'UTF-8'))      $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        if (strpos($raw, "\0") !== false) return $fail('This doesn’t look like a CSV text file. Save the sheet as CSV or .xlsx and try again.');
        $firstLine = strtok($raw, "\n") ?: '';
        $delim = ',';
        foreach ([';', "\t"] as $d) if (substr_count($firstLine, $d) > substr_count($firstLine, $delim)) $delim = $d;
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $raw);
        rewind($fh);
        $grid = [];
        $n = 0;
        while (($r = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
            $n++;
            $grid[$n] = ($r === [null]) ? [] : $r;
            if ($n > JC_IMPORT_MAX_ROWS + 200) break;
        }
        fclose($fh);
    }

    // header row
    $headerAt = null;
    foreach ($grid as $n => $r) {
        foreach ($r as $v) { if (jcImportCell($v) !== '') { $headerAt = $n; break 2; } }
    }
    if ($headerAt === null) return $fail('The file is empty.');
    $rawHeaders = array_map('jcImportCell', $grid[$headerAt]);
    $width = 0;
    foreach ($rawHeaders as $i => $h) if ($h !== '') $width = $i + 1;

    $rows = [];
    foreach ($grid as $n => $r) {
        if ($n <= $headerAt) continue;
        $cells = [];
        $empty = true;
        $first = null;
        foreach ($r as $i => $v) {
            $s = jcImportCell($v);
            if ($s !== '') { $empty = false; if ($first === null) $first = $s; $width = max($width, $i + 1); }
            $cells[$i] = $s;
        }
        if ($empty || ($first !== null && $first[0] === '#')) continue;
        $rows[] = ['n' => $n, 'c' => $cells];
        if (count($rows) > JC_IMPORT_MAX_ROWS) {
            return $fail('This file has more than ' . number_format(JC_IMPORT_MAX_ROWS) . ' rows. Split it into smaller files and import them one after another.');
        }
    }
    if (!$rows) return $fail('The file has a header row but no data rows.');

    $headers = [];
    $seen = [];
    for ($i = 0; $i < $width; $i++) {
        $h = $rawHeaders[$i] ?? '';
        if ($h === '') $h = 'Column ' . jcImportColLetter($i);
        $k = mb_strtolower($h);
        if (isset($seen[$k])) { $seen[$k]++; $h .= ' (' . $seen[$k] . ')'; } else { $seen[$k] = 1; }
        $headers[] = $h;
    }
    foreach ($rows as &$row) {
        $c = [];
        for ($i = 0; $i < $width; $i++) $c[] = $row['c'][$i] ?? '';
        $row['c'] = $c;
    }
    unset($row);
    return ['ok' => true, 'message' => '', 'headers' => $headers, 'rows' => $rows, 'sheet' => $sheet];
}

// ─────────────────────────────────────────────────────────────
// Fields — what each type imports, with header aliases for auto-matching
// ─────────────────────────────────────────────────────────────

function jcImportMemberKeyFields(): array {
    return [
        'member_code'  => ['label' => 'Member code', 'req' => 'member',
                           'aliases' => ['member code', 'code', 'member id', 'member no', 'member number', 'membership no', 'membership number', 'id no', 'id number', 'client id', 'customer id', 'mem code', 'old code'],
                           'help' => 'The member’s code: the app’s MEM-YYYY-NNNN code or the code from your old system (imported with the member).',
                           'format' => 'Text, e.g. MEM-2026-0123 or OLD-0001', 'example' => JC_IMPORT_EXAMPLE_CODE],
        'member_email' => ['label' => 'Member email', 'req' => 'member',
                           'aliases' => ['member email', 'email', 'e-mail', 'email address', 'mail'],
                           'help' => 'Used to find the member when there is no member code.',
                           'format' => 'name@example.com', 'example' => JC_IMPORT_EXAMPLE_EMAIL],
        'member_phone' => ['label' => 'Member mobile', 'req' => 'member',
                           'aliases' => ['member mobile', 'member phone', 'mobile', 'mobile no', 'mobile number', 'phone', 'phone number', 'contact', 'contact no', 'contact number', 'cellphone', 'cp no', 'cp number', 'cell no'],
                           'help' => 'Used when there is no code or email. A number shared by two members needs the code.',
                           'format' => '09XXXXXXXXX (+63 9XX… also accepted)', 'example' => '09171234567'],
        'member_name'  => ['label' => 'Member name', 'req' => false,
                           'aliases' => ['member name', 'name', 'full name', 'member', 'client name', 'customer name', 'complete name'],
                           'help' => 'Only to double-check the match — a different name shows a warning.',
                           'format' => 'First Last', 'example' => 'Juan Dela Cruz'],
    ];
}

/**
 * Field definitions per type, in template order.
 * req: true = required · 'name' = first + last or full name · 'member' = one of code/email/mobile · false = optional.
 */
function jcImportFields(string $type): array {
    $parq = jcRegistrationContent()['parq_questions'];
    $parqAliases = [
        1 => ['heart condition', 'heart'], 2 => ['chest pain activity', 'chest pain during activity', 'chest pain'],
        3 => ['chest pain rest', 'chest pain not active', 'chest pain at rest'], 4 => ['dizziness', 'balance', 'lose consciousness'],
        5 => ['bone joint', 'bone or joint', 'joint problem'], 6 => ['blood pressure', 'bp medication', 'heart medication'],
        7 => ['other reason', 'any other reason'],
    ];
    switch ($type) {
        case 'members':
            $f = [
                'member_code'  => ['label' => 'Member code', 'req' => false,
                                   'aliases' => ['member code', 'code', 'member id', 'member no', 'member number', 'membership no', 'membership number', 'id no', 'id number', 'client id', 'customer id', 'old code'],
                                   'help' => 'The code from your old system. It is kept as the member’s old code (the app gives a new MEM-YYYY-NNNN code), so later files can use it.',
                                   'format' => 'Text, up to 50 characters', 'example' => JC_IMPORT_EXAMPLE_CODE],
                'full_name'    => ['label' => 'Full name (split into first + last)', 'req' => 'name',
                                   'aliases' => ['full name', 'name', 'member name', 'complete name', 'member', 'client name', 'customer name', 'fullname'],
                                   'help' => 'Use when there are no separate first / last name columns. "Juan Dela Cruz" and "Dela Cruz, Juan" both work.',
                                   'format' => 'First Last or Last, First', 'example' => '', 'template' => false],
                'first_name'   => ['label' => 'First name', 'req' => 'name', 'aliases' => ['first name', 'firstname', 'given name', 'fname', 'first'],
                                   'help' => 'Required (or a full name column).', 'format' => 'Text, up to 50 characters', 'example' => 'Juan'],
                'last_name'    => ['label' => 'Last name', 'req' => 'name', 'aliases' => ['last name', 'lastname', 'surname', 'family name', 'lname', 'last'],
                                   'help' => 'Required (or a full name column).', 'format' => 'Text, up to 50 characters', 'example' => 'Dela Cruz'],
                'email'        => ['label' => 'Email', 'req' => false, 'aliases' => ['email', 'e-mail', 'email address', 'mail', 'gmail'],
                                   'help' => 'Their sign-in email. Without one the member gets a sign-in address on their login slip and can add a real one on first login.',
                                   'format' => 'name@example.com', 'example' => JC_IMPORT_EXAMPLE_EMAIL],
                'contact_number' => ['label' => 'Mobile number', 'req' => false,
                                   'aliases' => ['mobile number', 'mobile', 'mobile no', 'contact number', 'contact no', 'contact', 'phone', 'phone number', 'cellphone', 'cellphone number', 'cell no', 'cp no', 'cp number', 'tel', 'telephone'],
                                   'help' => 'Saved as 09XXXXXXXXX.', 'format' => '09XXXXXXXXX, 9XXXXXXXXX or +63 9XX XXX XXXX', 'example' => '09171234567'],
                'birthdate'    => ['label' => 'Birthdate', 'req' => false, 'aliases' => ['birthdate', 'birthday', 'date of birth', 'dob', 'birth date', 'bday'],
                                   'help' => 'Members must be at least 14.', 'format' => 'MM/DD/YYYY, YYYY-MM-DD, Mar 14, 1995 or an Excel date', 'example' => '03/14/1995'],
                'gender'       => ['label' => 'Gender', 'req' => false, 'aliases' => ['gender', 'sex'],
                                   'help' => '', 'format' => implode(', ', JC_IMPORT_GENDERS) . ' (M / F accepted)', 'example' => 'Male'],
                'address'      => ['label' => 'Address', 'req' => false, 'aliases' => ['address', 'home address', 'complete address', 'residence', 'home'],
                                   'help' => '', 'format' => 'Text, up to 255 characters', 'example' => '123 Rizal St., Brgy. Salitran, Dasmariñas, Cavite'],
                'branch'       => ['label' => 'Branch', 'req' => false, 'aliases' => ['branch', 'branch name', 'gym branch', 'location', 'site'],
                                   'help' => 'Leave blank for your branch. You can only import members of your own branch.',
                                   'format' => 'Your branch’s name or code', 'example' => '{branch}'],
                'join_date'    => ['label' => 'Join date', 'req' => true,
                                   'aliases' => ['join date', 'date joined', 'joined', 'joined on', 'membership date', 'date registered', 'registration date', 'date of registration', 'member since', 'date enrolled', 'enrolled', 'enrollment date', 'signup date', 'sign up date'],
                                   'help' => 'When they first joined the gym.', 'format' => 'MM/DD/YYYY, YYYY-MM-DD, Jan 15, 2024 or an Excel date', 'example' => '01/15/2024'],
                'plan'         => ['label' => 'Plan', 'req' => false, 'aliases' => ['plan', 'membership plan', 'membership', 'membership type', 'plan name', 'package', 'subscription', 'plan type'],
                                   'help' => 'Their current plan. If blank it is taken from their latest imported payment.',
                                   'format' => 'A plan name from the list below', 'example' => '{plan}'],
                'rfid_tag'     => ['label' => 'RFID card no.', 'req' => false, 'aliases' => ['rfid', 'rfid tag', 'rfid no', 'rfid number', 'card no', 'card number', 'access card', 'access card no', 'card'],
                                   'help' => 'The number on their existing access card. If blank a new one is issued, as when a member is approved.',
                                   'format' => 'Text, up to 50 characters', 'example' => ''],
                'emergency_contact_name'   => ['label' => 'Emergency contact name', 'req' => false,
                                   'aliases' => ['emergency contact name', 'emergency contact', 'emergency name', 'contact person', 'in case of emergency', 'incase of emergency', 'ice name'],
                                   'help' => '', 'format' => 'Text, up to 100 characters', 'example' => 'Maria Dela Cruz'],
                'emergency_contact_number' => ['label' => 'Emergency contact number', 'req' => false,
                                   'aliases' => ['emergency contact number', 'emergency number', 'emergency no', 'emergency phone', 'emergency contact no', 'emergency mobile', 'emergency cp', 'emergency cp no', 'contact person number', 'contact person no', 'ice number', 'ice no'],
                                   'help' => '', 'format' => '09XXXXXXXXX', 'example' => '09181234567'],
                'emergency_contact_relationship' => ['label' => 'Emergency contact relationship', 'req' => false,
                                   'aliases' => ['emergency contact relationship', 'relationship', 'relation', 'emergency relationship', 'relationship to member'],
                                   'help' => 'Mother/father = Parent, wife/husband = Spouse, brother/sister = Sibling. Anything else is saved as Other.',
                                   'format' => implode(', ', jcRegistrationOptions()['relationship']), 'example' => 'Parent'],
                'health_conditions' => ['label' => 'Health conditions', 'req' => false,
                                   'aliases' => ['health conditions', 'medical conditions', 'health notes', 'medical notes', 'conditions', 'allergies', 'medical history', 'health condition'],
                                   'help' => 'Free text the trainers see.', 'format' => 'Text', 'example' => 'None'],
            ];
            foreach ($parq as $i => $q) {
                $no = $i + 1;
                $f['parq_' . $no] = ['label' => 'Health Q' . $no, 'req' => false,
                    'aliases' => array_merge(['parq ' . $no, 'parq' . $no, 'q' . $no, 'health q' . $no, 'health question ' . $no, 'question ' . $no, 'par q ' . $no], $parqAliases[$no]),
                    'help' => $q, 'format' => 'Yes / No (Y, N, Oo, Hindi accepted). Fill all 7 or none.', 'example' => 'No', 'parq' => true];
            }
            $f['referral_source'] = ['label' => 'How did you find us?', 'req' => false,
                                     'aliases' => ['how did you find us', 'how did you hear about us', 'referral source', 'referral', 'source', 'referred by', 'heard from', 'how they found us', 'lead source'],
                                     'help' => 'Anything not on the list is saved as Other with their words.', 'format' => implode(', ', JC_ACQUISITION_SOURCES), 'example' => 'Facebook'];
            $f['notes'] = ['label' => 'Notes', 'req' => false, 'aliases' => ['notes', 'note', 'remarks', 'comments', 'comment'],
                           'help' => 'Staff notes.', 'format' => 'Text', 'example' => ''];
            return $f;

        case 'payments':
            return jcImportMemberKeyFields() + [
                'payment_date'  => ['label' => 'Payment date', 'req' => true,
                                    'aliases' => ['payment date', 'date paid', 'date of payment', 'paid on', 'date', 'transaction date', 'or date', 'paid date'],
                                    'help' => '', 'format' => 'MM/DD/YYYY, YYYY-MM-DD, Jan 15, 2024 or an Excel date', 'example' => '01/15/2024'],
                'amount'        => ['label' => 'Amount', 'req' => true, 'aliases' => ['amount', 'amount paid', 'paid', 'total', 'payment', 'fee', 'price', 'php', 'peso', 'amount php'],
                                    'help' => 'Old prices are fine — a different amount from today’s plan price is only a warning.',
                                    'format' => '1200, 1,200.00 or ₱1,200', 'example' => '1200'],
                'plan'          => ['label' => 'Plan', 'req' => false, 'aliases' => ['plan', 'membership plan', 'membership', 'membership type', 'plan name', 'package', 'subscription'],
                                    'help' => 'Needed unless the member already has a plan on file.', 'format' => 'A plan name from the list below', 'example' => '{plan}'],
                'period_start'  => ['label' => 'Period start', 'req' => false,
                                    'aliases' => ['period start', 'start date', 'valid from', 'from', 'coverage start', 'start', 'membership start', 'date from'],
                                    'help' => 'First day the payment covered. Blank = the payment date (or the day after their previous period, as the app does).',
                                    'format' => 'A date', 'example' => '01/15/2024'],
                'period_end'    => ['label' => 'Period end', 'req' => false,
                                    'aliases' => ['period end', 'end date', 'valid until', 'until', 'to', 'expiry', 'expiry date', 'expiration', 'expiration date', 'coverage end', 'end', 'membership end', 'date to', 'due date'],
                                    'help' => 'Last day the payment covered. Blank = worked out from the plan’s length.',
                                    'format' => 'A date', 'example' => '02/15/2024'],
                'payment_method' => ['label' => 'Payment method', 'req' => true,
                                    'aliases' => ['payment method', 'method', 'mode of payment', 'mop', 'payment type', 'paid via', 'payment mode', 'mode'],
                                    'help' => 'Kept as recorded, including Cash (these payments already happened).',
                                    'format' => implode(', ', JC_IMPORT_PAY_METHODS), 'example' => 'Cash'],
                'reference_number' => ['label' => 'Reference no.', 'req' => false,
                                    'aliases' => ['reference no', 'reference number', 'reference', 'ref no', 'ref', 'ref number', 'transaction id', 'transaction no', 'gcash ref', 'gcash reference'],
                                    'help' => 'GCash / bank reference, if any.', 'format' => 'Text, up to 100 characters', 'example' => ''],
                'receipt_number' => ['label' => 'Receipt no.', 'req' => false,
                                    'aliases' => ['receipt no', 'receipt number', 'receipt', 'or no', 'or number', 'official receipt', 'or'],
                                    'help' => 'Must be unique. Blank = a new receipt number.', 'format' => 'Text, up to 50 characters', 'example' => 'OR-10234'],
                'payment_status' => ['label' => 'Payment status', 'req' => false, 'aliases' => ['payment status', 'status'],
                                    'help' => 'Blank = Paid. Refunded payments are kept but don’t count toward the membership.',
                                    'format' => 'Paid, Completed or Refunded', 'example' => 'Paid'],
                'notes'         => ['label' => 'Notes', 'req' => false, 'aliases' => ['notes', 'note', 'remarks', 'comments'], 'help' => '', 'format' => 'Text', 'example' => ''],
            ];

        case 'attendance':
            return jcImportMemberKeyFields() + [
                'visit_date' => ['label' => 'Date', 'req' => true,
                                 'aliases' => ['date', 'visit date', 'attendance date', 'check in date', 'checkin date', 'day', 'log date'],
                                 'help' => 'A date with a time (e.g. 01/16/2024 6:30 AM) also works — then Time in can be left out.',
                                 'format' => 'MM/DD/YYYY, YYYY-MM-DD, Jan 16, 2024 or an Excel date', 'example' => '01/16/2024'],
                'time_in'    => ['label' => 'Time in', 'req' => false,
                                 'aliases' => ['time in', 'in', 'check in', 'checkin', 'check in time', 'checkin time', 'login', 'log in', 'arrival', 'time arrived', 'in time'],
                                 'help' => 'Required, unless the Date column already has the time (e.g. 01/16/2024 6:30 AM).', 'format' => '6:30 AM, 06:30 or 18:30', 'example' => '6:30 AM'],
                'time_out'   => ['label' => 'Time out', 'req' => false,
                                 'aliases' => ['time out', 'out', 'check out', 'checkout', 'check out time', 'checkout time', 'logout', 'log out', 'departure', 'out time'],
                                 'help' => 'Optional. Must be later than time in.', 'format' => '8:00 AM, 08:00 or 20:00', 'example' => '8:00 AM'],
                'branch'     => ['label' => 'Branch', 'req' => false, 'aliases' => ['branch', 'branch name', 'location', 'site', 'gym branch'],
                                 'help' => 'Leave blank for your branch. Only your own branch’s check-ins can be imported.', 'format' => 'Your branch’s name or code', 'example' => '{branch}'],
            ];

        case 'assignments':
            return jcImportMemberKeyFields() + [
                'trainer'       => ['label' => 'Trainer', 'req' => true,
                                    'aliases' => ['trainer', 'trainer name', 'coach', 'coach name', 'assigned trainer', 'personal trainer', 'pt', 'trainer code', 'trainer email', 'instructor'],
                                    'help' => 'An active trainer of your branch: name, trainer code or email.', 'format' => 'e.g. {trainer}', 'example' => '{trainer}'],
                'assigned_date' => ['label' => 'Assigned date', 'req' => false,
                                    'aliases' => ['assigned date', 'date assigned', 'assigned on', 'since', 'start date', 'date', 'assignment date'],
                                    'help' => 'Blank = today.', 'format' => 'A date', 'example' => '01/15/2024'],
                'notes'         => ['label' => 'Notes', 'req' => false, 'aliases' => ['notes', 'note', 'remarks', 'comments'], 'help' => '', 'format' => 'Text', 'example' => ''],
            ];

        case 'sales':   // the gym's sales logbook, columns in its own order
            return [
                'month'          => ['label' => 'Month', 'req' => false, 'aliases' => ['month', 'mo', 'month of', 'sales month', 'billing month'],
                                     'help' => 'Needed when the Date is only a day number (15); otherwise used to double-check the date.',
                                     'format' => 'October, Oct 2026, 10/2026 (Filipino month names work too)', 'example' => 'October 2026'],
                'sale_date'      => ['label' => 'Date', 'req' => true,
                                     'aliases' => ['date', 'sale date', 'sales date', 'transaction date', 'payment date', 'date paid', 'or date', 'si date', 'ar date', 'day'],
                                     'help' => 'The day of the sale. A day number alone (15) takes its month and year from the Month column.',
                                     'format' => 'MM/DD/YYYY, YYYY-MM-DD, Oct 15, 2026, an Excel date — or 15 with a Month column', 'example' => '10/15/2026'],
                'full_name'      => ['label' => 'Full name (split into first + last)', 'req' => 'name',
                                     'aliases' => ['full name', 'name', 'member name', 'client name', 'customer name', 'complete name', 'member', 'client', 'customer', 'fullname'],
                                     'help' => 'Use when there are no separate first / last name columns. "Juan Dela Cruz" and "Dela Cruz, Juan" both work.',
                                     'format' => 'First Last or Last, First', 'example' => '', 'template' => false],
                'first_name'     => ['label' => 'First name', 'req' => 'name', 'aliases' => ['first name', 'firstname', 'given name', 'fname', 'first'],
                                     'help' => 'With the last name it finds the member — someone not in the system yet is added as a new member.', 'format' => 'Text', 'example' => 'Juan'],
                'last_name'      => ['label' => 'Last name', 'req' => 'name', 'aliases' => ['last name', 'lastname', 'surname', 'family name', 'lname', 'last'],
                                     'help' => '', 'format' => 'Text', 'example' => 'Dela Cruz'],
                'remarks'        => ['label' => 'Remarks', 'req' => false, 'aliases' => ['remarks', 'remark', 'notes', 'note', 'comments', 'comment', 'details'],
                                     'help' => 'Saved as the payment\'s notes.', 'format' => 'Text', 'example' => ''],
                'receipt_number' => ['label' => 'AR/SI number', 'req' => false,
                                     'aliases' => ['ar si number', 'ar si no', 'arsi', 'ar no', 'ar number', 'si no', 'si number', 'acknowledgement receipt', 'acknowledgment receipt', 'sales invoice',
                                                   'invoice no', 'invoice number', 'or no', 'or number', 'official receipt', 'receipt no', 'receipt number', 'receipt'],
                                     'help' => 'Must be unique — a sale whose number is already in the system (e.g. the same file uploaded twice) is refused. Blank = a new receipt number, and duplicates are then checked by name, date and amount.',
                                     'format' => 'Text, up to 50 characters', 'example' => JC_IMPORT_EXAMPLE_RECEIPT],
                'transaction'    => ['label' => 'Transaction', 'req' => true,
                                     'aliases' => ['transaction', 'transaction type', 'type', 'item', 'items', 'particulars', 'description', 'availed', 'package', 'plan', 'service', 'product', 'kind'],
                                     'help' => 'What was sold. On the upload screen you match each different value to a membership plan, a PT package or an other sale (walk-in, fees…).',
                                     'format' => 'e.g. Monthly 6-month contract, PT 12 sessions, Walk-in', 'example' => '{plan}'],
                'payment_method' => ['label' => 'Mode of payment', 'req' => true,
                                     'aliases' => ['mode of payment', 'mop', 'payment method', 'method', 'payment mode', 'paid via', 'payment type', 'mode', 'paid thru', 'paid through'],
                                     'help' => 'Kept as recorded, including cash (these sales already happened).', 'format' => implode(', ', JC_IMPORT_PAY_METHODS), 'example' => 'Cash'],
                'amount'         => ['label' => 'Amount', 'req' => true, 'aliases' => ['amount', 'amount paid', 'paid', 'total', 'price', 'php', 'peso', 'payment', 'sales amount'],
                                     'help' => 'What was paid. Old prices and promo prices are fine.', 'format' => '1200, 1,200.00 or ₱1,200', 'example' => '2100'],
                'sale_person'    => ['label' => 'Sale person', 'req' => false,
                                     'aliases' => ['sale person', 'sales person', 'salesperson', 'sold by', 'cashier', 'staff', 'agent', 'ba', 'brand ambassador', 'club admin', 'encoded by', 'processed by', 'in charge', 'sales agent'],
                                     'help' => 'A staff account of your branch is linked to the payment; any other name is kept in its notes.', 'format' => 'A name', 'example' => ''],
                'pt_name'        => ['label' => 'PT name', 'req' => false,
                                     'aliases' => ['pt name', 'pt', 'trainer', 'trainer name', 'personal trainer', 'coach', 'pt coach', 'coach name', 'pt trainer'],
                                     'help' => 'The trainer of a PT sale — one of your branch\'s trainers.', 'format' => 'e.g. {trainer}', 'example' => ''],
            ];
    }
    return [];
}

/** Lower-case letters and digits only — "Contact No." → "contactno". */
function jcImportNorm(string $s): string {
    $s = mb_strtolower(html_entity_decode($s, ENT_QUOTES, 'UTF-8'), 'UTF-8');
    $s = strtr($s, ['ñ' => 'n', 'é' => 'e', 'á' => 'a', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', '&' => 'and']);
    return preg_replace('/[^a-z0-9]/', '', $s) ?? '';
}

/** Headers we never auto-map (our own error-file column, row numbers, statuses). */
const JC_IMPORT_IGNORE_HEADERS = ['importproblems', 'problems', 'row', 'rowno', 'no', 'number', 'status', 'membershipstatus', 'active'];

/** Best field for each header: [column index => field key | '']. */
function jcImportAutoMap(string $type, array $headers): array {
    $fields = jcImportFields($type);
    $cands = [];
    foreach ($fields as $key => $f) {
        $list = array_merge([$f['label'], str_replace('_', ' ', $key)], $f['aliases']);
        $cands[$key] = array_values(array_unique(array_filter(array_map('jcImportNorm', $list))));
    }
    $scores = [];
    foreach ($headers as $i => $h) {
        $hn = jcImportNorm((string)$h);
        if ($hn === '') continue;
        $ignoreStatus = $type === 'payments' && $hn === 'status';   // payments: "Status" = payment status
        if (in_array($hn, JC_IMPORT_IGNORE_HEADERS, true) && !$ignoreStatus) continue;
        foreach ($cands as $key => $list) {
            $best = 0;
            foreach ($list as $c) {
                if ($hn === $c) { $best = 100; break; }
                if (strlen($c) >= 5 && strpos($hn, $c) !== false) $best = max($best, min(95, 60 + strlen($c)));
                elseif (strlen($hn) >= 5 && strpos($c, $hn) !== false) $best = max($best, min(90, 50 + strlen($hn)));
                else {
                    similar_text($hn, $c, $pct);
                    if ($pct >= 85 && strlen($hn) >= 4) $best = max($best, (int)$pct - 15);
                }
            }
            if ($best >= 60) $scores[] = [$best, $i, $key];
        }
    }
    usort($scores, fn($a, $b) => $b[0] <=> $a[0] ?: $a[1] <=> $b[1]);
    $map = array_fill(0, count($headers), '');
    $used = [];
    foreach ($scores as [$s, $i, $key]) {
        if ($map[$i] !== '' || isset($used[$key])) continue;
        $map[$i] = $key;
        $used[$key] = true;
    }
    // A full name column is only needed when first + last aren't both there
    if (isset($used['full_name'], $used['first_name'], $used['last_name'])) {
        $map[array_search('full_name', $map, true)] = '';
    }
    return $map;
}

/**
 * jcImportAutoMap(), then a look at the values: in an attendance file, a column
 * matched as "Time in" whose values carry a date too ("10/01/2026 6:00 AM") is the
 * Date column — its time is the time in.
 */
function jcImportAutoMapRows(string $type, array $headers, array $rows): array {
    $map = jcImportAutoMap($type, $headers);
    if ($type === 'attendance' && !in_array('visit_date', $map, true)) {
        foreach ($map as $i => $k) {
            if ($k !== 'time_in') continue;
            $seen = 0; $dated = 0;
            foreach (array_slice($rows, 0, 25) as $r) {
                $v = (string)($r['c'][$i] ?? '');
                if ($v === '') continue;
                $seen++;
                if (preg_match('/\d{1,2}:\d{2}/', $v) && jcImpDate($v)) $dated++;
            }
            if ($seen && $dated * 2 >= $seen) $map[$i] = 'visit_date';
        }
    }
    return $map;
}

/** Missing required fields for a mapping ([col => key]), as readable messages. */
function jcImportMappingErrors(string $type, array $map): array {
    $fields = jcImportFields($type);
    $have = array_flip(array_filter($map));
    $out = [];
    foreach ($fields as $key => $f) {
        if ($f['req'] === true && !isset($have[$key])) $out[] = $f['label'] . ' is required — choose the column that holds it.';
    }
    if (in_array($type, ['members', 'sales'], true) && !isset($have['full_name']) && !(isset($have['first_name']) && isset($have['last_name']))) {
        $out[] = 'Choose a First name and a Last name column, or one Full name column to split.';
    }
    if (!in_array($type, ['members', 'sales'], true) && !isset($have['member_code']) && !isset($have['member_email']) && !isset($have['member_phone'])) {
        $out[] = 'Choose at least one column that identifies the member: Member code, Member email or Member mobile.';
    }
    return $out;
}

// ─────────────────────────────────────────────────────────────
// Value normalizers
// ─────────────────────────────────────────────────────────────

/** Two-digit year → four (00–current+1 = 2000s, else 1900s). */
function jcImpYear(string $y): int {
    $y = (int)$y;
    if ($y >= 100) return $y;
    return 2000 + $y <= (int)date('Y') + 1 ? 2000 + $y : 1900 + $y;
}

function jcImpMonth(string $m): ?int {
    $k = substr(mb_strtolower($m), 0, 3);
    $map = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
            // Filipino month names (Enero, Pebrero, Abril, Hunyo, Hulyo, Agosto, Setyembre, Oktubre, Nobyembre, Disyembre)
            'ene' => 1, 'peb' => 2, 'abr' => 4, 'hun' => 6, 'hul' => 7, 'ago' => 8, 'set' => 9, 'okt' => 10, 'nob' => 11, 'dis' => 12];
    return $map[$k] ?? null;
}

/**
 * A Month cell → [month 1–12 | null, year | null]: "October", "Oct 2026", "Oktubre", "10/2026",
 * "2026-10", "10", or a whole date / Excel date (its month and year).
 */
function jcImpMonthYear(string $v): array {
    $v = trim($v);
    if ($v === '') return [null, null];
    if (preg_match('/^\d{4,5}(\.\d+)?$/', $v) && ($d = jcImpDate($v))) return [(int)substr($d, 5, 2), (int)substr($d, 0, 4)];   // an Excel date shown as a month
    if (preg_match('/^(\d{1,2})\s*[\/\-.]\s*(\d{4}|\d{2})$/', $v, $m) && (int)$m[1] >= 1 && (int)$m[1] <= 12) return [(int)$m[1], jcImpYear($m[2])];
    if (preg_match('/^(\d{4})\s*[\/\-.]\s*(\d{1,2})$/', $v, $m) && (int)$m[2] >= 1 && (int)$m[2] <= 12) return [(int)$m[2], (int)$m[1]];
    if (preg_match('/^(\p{L}{3,})\.?(?:[\s,\-\/\']+(\d{4}|\d{2}))?$/u', $v, $m) && ($mm = jcImpMonth($m[1]))) return [$mm, isset($m[2]) && $m[2] !== '' ? jcImpYear($m[2]) : null];
    if (ctype_digit($v) && (int)$v >= 1 && (int)$v <= 12) return [(int)$v, null];
    $d = jcImpDate($v);
    return $d ? [(int)substr($d, 5, 2), (int)substr($d, 0, 4)] : [null, null];
}

/**
 * A date in any of the accepted Philippine formats → 'Y-m-d'.
 * Returns null for a blank cell, false when it can't be read. $note gets a
 * remark when the reading is a guess (day-first dates).
 * MM/DD/YYYY is the default (PH usage); 13/05/2024 can only be day-first.
 */
function jcImpDate(string $v, ?string &$note = null) {
    $note = null;
    $v = trim($v);
    if ($v === '') return null;
    $ok = fn($y, $m, $d) => ($y >= 1900 && $y <= 2100 && checkdate($m, $d, $y)) ? sprintf('%04d-%02d-%02d', $y, $m, $d) : false;
    // Excel serial date (a number) — also what an unformatted date cell gives
    if (preg_match('/^\d{4,5}(\.\d+)?$/', $v) && (float)$v >= 1 && (float)$v < 73051) {
        $ts = ((int)floor((float)$v) - 25569) * 86400;
        return gmdate('Y-m-d', $ts);
    }
    if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $m)) return $ok((int)$m[1], (int)$m[2], (int)$m[3]);
    // drop a trailing time ("Jan 5, 2024 8:30 AM", "2024-01-05 00:00:00", "2024-01-05T08:30")
    $v = preg_replace('/[\sT]+\d{1,2}:\d{2}(:\d{2}(\.\d+)?)?\s*([ap]\.?\s*m\.?)?$/i', '', $v);
    $v = trim($v, " \t,");
    if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $v, $m)) return $ok((int)$m[1], (int)$m[2], (int)$m[3]);
    if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})$/', $v, $m)) {
        $a = (int)$m[1]; $b = (int)$m[2]; $y = jcImpYear($m[3]);
        if ($a > 12 && $b <= 12) {
            $r = $ok($y, $b, $a);
            if ($r) $note = 'Read "' . $v . '" as day/month/year (' . date('M j, Y', strtotime($r)) . ').';
            return $r;
        }
        return $ok($y, $a, $b);
    }
    $mon = '([a-z]{3,9})\.?';
    if (preg_match('/^' . $mon . '[\s\-\/]+(\d{1,2})(?:st|nd|rd|th)?,?[\s\-\/]+(\d{2,4})$/i', $v, $m) && ($mo = jcImpMonth($m[1]))) return $ok(jcImpYear($m[3]), $mo, (int)$m[2]);
    if (preg_match('/^(\d{1,2})(?:st|nd|rd|th)?[\s\-\/]+' . $mon . ',?[\s\-\/]+(\d{2,4})$/i', $v, $m) && ($mo = jcImpMonth($m[2]))) return $ok(jcImpYear($m[3]), $mo, (int)$m[1]);
    if (preg_match('/^(\d{4})[\s\-\/]+' . $mon . '[\s\-\/]+(\d{1,2})$/i', $v, $m) && ($mo = jcImpMonth($m[2]))) return $ok((int)$m[1], $mo, (int)$m[3]);
    return false;
}

/** A time ("6:30 AM", "18:30", "0630", an Excel time fraction or date-time) → 'H:i:s'; null = blank, false = unreadable. */
function jcImpTime(string $v) {
    $v = trim($v);
    if ($v === '') return null;
    $fmt = fn($h, $i, $s = 0) => ($h >= 0 && $h < 24 && $i >= 0 && $i < 60 && $s >= 0 && $s < 60) ? sprintf('%02d:%02d:%02d', $h, $i, $s) : false;
    if (preg_match('/^0?\.\d+$/', $v) || $v === '0') {   // Excel time fraction
        $sec = (int)round((float)$v * 86400);
        if ($sec >= 86400) $sec = 86399;
        return sprintf('%02d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60);
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}[ T](\d{1,2}):(\d{2})(?::(\d{2}))?/', $v, $m)) return $fmt((int)$m[1], (int)$m[2], (int)($m[3] ?? 0));
    $v = strtolower(str_replace(' ', '', $v));
    if (preg_match('/^(\d{1,2})[:.](\d{2})(?::(\d{2}))?([ap])\.?m?\.?$/', $v, $m) || preg_match('/^(\d{1,2})()()([ap])\.?m?\.?$/', $v, $m)) {
        $h = (int)$m[1];
        if ($h < 1 || $h > 12) return false;
        $h = $h % 12 + ($m[4] === 'p' ? 12 : 0);
        return $fmt($h, (int)($m[2] !== '' ? $m[2] : 0), (int)($m[3] ?? 0));
    }
    if (preg_match('/^(\d{1,2})[:.](\d{2})(?::(\d{2}))?$/', $v, $m)) return $fmt((int)$m[1], (int)$m[2], (int)($m[3] ?? 0));
    if (preg_match('/^(\d{1,2})(\d{2})$/', $v, $m)) return $fmt((int)$m[1], (int)$m[2]);
    return false;
}

/** A Philippine mobile number → '09XXXXXXXXX'; null = blank, false = not a valid PH mobile. */
function jcImpPhone(string $v) {
    $v = trim($v);
    if ($v === '') return null;
    $d = preg_replace('/\D/', '', $v);
    if (strlen($d) === 12 && strncmp($d, '639', 3) === 0) $d = '0' . substr($d, 2);
    elseif (strlen($d) === 10 && $d[0] === '9') $d = '0' . $d;
    return preg_match(JC_PHONE_REGEX, $d) ? $d : false;
}

/** null = blank, false = invalid, else the lower-cased address. */
function jcImpEmail(string $v) {
    $v = strtolower(trim(preg_replace('/^mailto:/i', '', trim($v))));
    if ($v === '') return null;
    return (filter_var($v, FILTER_VALIDATE_EMAIL) && strlen($v) <= 100) ? $v : false;
}

/** "₱1,200.00" → 1200.0; null = blank, false = not an amount. */
function jcImpMoney(string $v) {
    $v = trim($v);
    if ($v === '') return null;
    $s = preg_replace('/^(php|p|₱)\s*/iu', '', str_replace(['₱', ',', ' '], '', $v));
    if (!preg_match('/^-?\d+(\.\d{1,2})?$/', (string)$s)) return false;
    return round((float)$s, 2);
}

/** Yes/No answers: 1 / 0; null = blank, false = something else. */
function jcImpYesNo(string $v) {
    $k = mb_strtolower(trim($v));
    if ($k === '') return null;
    if (in_array($k, ['yes', 'y', '1', 'true', 'oo', 'opo', '✓', '✔', 'x', 'check'], true)) return 1;
    if (in_array($k, ['no', 'n', '0', 'false', 'hindi', 'none', '-', '—'], true)) return 0;
    return false;
}

/** Tidy a name: single spaces; ALL CAPS / all lower → Title Case. */
function jcImpName(string $v): string {
    $v = trim(preg_replace('/\s+/u', ' ', html_entity_decode($v, ENT_QUOTES, 'UTF-8')));
    if ($v === '') return '';
    if ($v === mb_strtoupper($v, 'UTF-8') || $v === mb_strtolower($v, 'UTF-8')) {
        $v = mb_convert_case(mb_strtolower($v, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }
    return $v;
}

/**
 * Split a full name into [first, last]. "Dela Cruz, Juan" = last, first.
 * Otherwise the last word is the last name, together with surname particles
 * before it (de, dela, del, delos, san, sta…) and a suffix after it (Jr., III).
 */
function jcImpSplitName(string $full): array {
    $full = jcImpName($full);
    if ($full === '') return ['', ''];
    if (strpos($full, ',') !== false) {
        [$last, $first] = array_map('trim', explode(',', $full, 2));
        // "Dela Cruz, Juan Jr." → move a trailing suffix to the last name
        if (preg_match('/\s+(jr\.?|sr\.?|ii|iii|iv)$/i', $first, $m)) { $first = trim(substr($first, 0, -strlen($m[0]))); $last .= ' ' . $m[1]; }
        return [$first, $last];
    }
    $w = explode(' ', $full);
    if (count($w) === 1) return [$w[0], ''];
    $suffix = '';
    if (count($w) > 2 && preg_match('/^(jr\.?|sr\.?|ii|iii|iv)$/i', end($w))) { $suffix = ' ' . array_pop($w); }
    $last = [array_pop($w)];
    $particles = ['de', 'dela', 'del', 'della', 'delos', 'los', 'las', 'la', 'san', 'santa', 'sta', 'sta.', 'sto', 'sto.', 'santo', 'van', 'von', 'di', 'da', 'mac', 'mc', 'y'];
    while (count($w) > 1 && in_array(mb_strtolower(end($w)), $particles, true)) array_unshift($last, array_pop($w));
    return [implode(' ', $w), implode(' ', $last) . $suffix];
}

function jcImpGender(string $v) {
    $k = mb_strtolower(trim($v));
    if ($k === '') return null;
    $map = ['m' => 'Male', 'male' => 'Male', 'lalaki' => 'Male', 'man' => 'Male', 'f' => 'Female', 'female' => 'Female', 'babae' => 'Female', 'woman' => 'Female',
            'other' => 'Other', 'o' => 'Other', 'prefer not to say' => 'Prefer not to say', 'n/a' => 'Prefer not to say'];
    return $map[$k] ?? false;
}

/** [value, exact?] — anything unlisted becomes Other. */
function jcImpRelationship(string $v): array {
    $k = mb_strtolower(trim($v));
    if ($k === '') return [null, true];
    foreach (jcRegistrationOptions()['relationship'] as $opt) if ($k === mb_strtolower($opt)) return [$opt, true];
    $map = ['Parent' => ['mother', 'father', 'mom', 'dad', 'mama', 'papa', 'nanay', 'tatay', 'inay', 'itay', 'guardian', 'parents', 'mommy', 'daddy'],
            'Spouse' => ['wife', 'husband', 'asawa', 'partner', 'fiance', 'fiancee'],
            'Sibling' => ['sister', 'brother', 'ate', 'kuya', 'sis', 'bro', 'siblings'],
            'Child' => ['son', 'daughter', 'anak', 'kid'],
            'Friend' => ['friends', 'kaibigan', 'bestfriend', 'best friend', 'classmate']];
    foreach ($map as $opt => $words) if (in_array($k, $words, true)) return [$opt, true];
    return ['Other', false];
}

/** Payment method as recorded → the payments enum; [value, note] or [false, null]. */
function jcImpMethod(string $v): array {
    $k = mb_strtolower(trim(preg_replace('/\s+/', ' ', $v)));
    if ($k === '') return [null, null];
    $k2 = str_replace(['-', ' ', '_'], '', $k);
    if ($k2 === 'cash' || $k2 === 'cashpayment') return ['Cash', null];
    if (in_array($k2, ['gcash', 'gcashpayment', 'gcashtransfer'], true)) return ['GCash', null];
    if (in_array($k2, ['banktransfer', 'bank', 'bankdeposit', 'deposit', 'onlinebanking', 'instapay', 'pesonet', 'bdo', 'bpi', 'metrobank', 'landbank', 'unionbank', 'securitybank', 'onlinetransfer'], true)) return ['Bank Transfer', null];
    if (in_array($k2, ['creditcard', 'credit', 'visa', 'mastercard', 'amex'], true)) return ['Credit Card', null];
    if (in_array($k2, ['debitcard', 'debit'], true)) return ['Debit Card', null];
    if (in_array($k2, ['card', 'cardpayment', 'pos'], true)) return ['Credit Card', 'Payment method "' . trim($v) . '" saved as Credit Card.'];
    return [false, null];
}

/**
 * Best candidate for $value among [id => [names…]]: [id, null] exact, [id, note] close
 * (a small misspelling, unique), [null, 'ambiguous'|'none'].
 */
function jcImpMatch(string $value, array $cands) {
    $n = jcImportNorm($value);
    if ($n === '') return [null, 'none'];
    $sorted = function (string $s) { $t = preg_split('/\s+/', mb_strtolower(trim($s))); sort($t); return jcImportNorm(implode(' ', $t)); };
    $ns = $sorted($value);
    $exact = [];
    foreach ($cands as $id => $names) {
        foreach ($names as $nm) {
            if ($nm === '' || $nm === null) continue;
            if (jcImportNorm((string)$nm) === $n || $sorted((string)$nm) === $ns) { $exact[$id] = true; break; }
        }
    }
    if (count($exact) === 1) return [array_key_first($exact), null];
    if (count($exact) > 1) return [null, 'ambiguous'];
    $best = null; $bestD = PHP_INT_MAX; $tie = false;
    foreach ($cands as $id => $names) {
        foreach ($names as $nm) {
            $c = jcImportNorm((string)$nm);
            if (strlen($c) < 4) continue;
            $d = levenshtein($n, $c);
            if ($d < $bestD) { $bestD = $d; $best = $id; $tie = false; }
            elseif ($d === $bestD && $id !== $best) $tie = true;
        }
    }
    $limit = max(1, intdiv(strlen($n), 6));
    if ($best !== null && $bestD <= $limit && !$tie) return [$best, 'close'];
    return [null, 'none'];
}

/** Whole months covered by start..end (Jan 15 – Feb 15 = 1). */
function jcImpMonthsBetween(string $start, string $end): int {
    $a = new DateTime($start);
    $b = new DateTime($end);
    $m = ((int)$b->format('Y') - (int)$a->format('Y')) * 12 + (int)$b->format('n') - (int)$a->format('n');
    if ((int)$b->format('j') < (int)$a->format('j') - 3) $m--;   // a few days short still counts as the month
    return max(1, $m);
}

// ─────────────────────────────────────────────────────────────
// Lookups — loaded once per request
// ─────────────────────────────────────────────────────────────

function jcImportContext(int $branchId, int $uid): array {
    $db = Database::getInstance();
    $ctx = ['branch_id' => $branchId, 'uid' => $uid, 'today' => date('Y-m-d')];
    $ctx['branches'] = [];
    foreach ($db->query("SELECT branch_id, branch_code, branch_name, city, is_active FROM branches")->resultSet() as $b) {
        $ctx['branches'][(int)$b['branch_id']] = $b;
    }
    $ctx['branch'] = $ctx['branches'][$branchId] ?? ['branch_id' => $branchId, 'branch_name' => 'your branch', 'branch_code' => ''];
    $ctx['plans'] = [];
    foreach ($db->query("SELECT plan_id, plan_name, plan_type, price, duration_months, features, is_active FROM membership_plans ORDER BY is_active DESC, price")->resultSet() as $p) {
        $p['premium'] = (int)(jcPlanJson($p['features'])['trainer_sessions'] ?? 0) > 0;
        $ctx['plans'][(int)$p['plan_id']] = $p;
    }
    $ctx['trainers'] = [];
    foreach ($db->query("SELECT t.trainer_id, t.trainer_code, t.branch_id, t.is_active, u.first_name, u.last_name, u.email, u.is_active AS user_active
                         FROM trainers t JOIN users u ON u.user_id = t.user_id")->resultSet() as $t) {
        $t['name'] = trim(html_entity_decode($t['first_name'] . ' ' . $t['last_name'], ENT_QUOTES, 'UTF-8'));
        $ctx['trainers'][(int)$t['trainer_id']] = $t;
    }
    return $ctx;
}

/** Every member + every user email, indexed for matching (built on first use). */
function jcImportMemberIndex(array &$ctx): void {
    if (isset($ctx['m'])) return;
    $db = Database::getInstance();
    $idx = ['rows' => [], 'code' => [], 'email' => [], 'phone' => []];
    $rows = $db->query("SELECT m.member_id, m.user_id, m.member_code, m.legacy_member_code, m.membership_status, m.membership_end_date,
                               m.is_migrated, m.migration_completed_at, m.primary_trainer_id, m.assignment_status, m.membership_plan_id, m.rfid_tag,
                               u.email, u.contact_number, u.first_name, u.last_name, u.branch_id
                        FROM members m JOIN users u ON u.user_id = m.user_id")->resultSet();
    foreach ($rows as $r) {
        $id = (int)$r['member_id'];
        $r['name'] = trim(html_entity_decode($r['first_name'] . ' ' . $r['last_name'], ENT_QUOTES, 'UTF-8'));
        $idx['rows'][$id] = $r;
        foreach ([$r['member_code'], $r['legacy_member_code']] as $c) {
            $k = mb_strtolower(trim(html_entity_decode((string)$c, ENT_QUOTES, 'UTF-8')));
            if ($k !== '') $idx['code'][$k][$id] = true;
        }
        $e = strtolower(trim((string)$r['email']));
        if ($e !== '') $idx['email'][$e] = $id;
        $p = jcImpPhone((string)$r['contact_number']);
        if ($p) $idx['phone'][$p][$id] = true;
    }
    $idx['users'] = [];   // email → role (staff/trainer accounts can't become members)
    foreach ($db->query("SELECT LOWER(u.email) AS email, r.role_name FROM users u JOIN roles r ON r.role_id = u.role_id")->resultSet() as $u) {
        $idx['users'][$u['email']] = $u['role_name'];
    }
    $idx['rfid'] = [];
    foreach ($rows as $r) if (!empty($r['rfid_tag'])) $idx['rfid'][mb_strtolower($r['rfid_tag'])] = (int)$r['member_id'];
    $ctx['m'] = $idx;
}

/** Is the name in the file the same person as $row? */
function jcImportNameMatches(string $name, array $row): bool {
    $tok = fn($s) => array_values(array_filter(preg_split('/[^a-z]+/', jcImportAscii($s))));
    $file = $tok($name);
    $first = $tok(html_entity_decode((string)$row['first_name'], ENT_QUOTES, 'UTF-8'));
    $last = $tok(html_entity_decode((string)$row['last_name'], ENT_QUOTES, 'UTF-8'));
    if (!$file || !$first || !$last) return true;
    if (in_array($first[0], $file, true) && in_array(end($last), $file, true)) return true;
    similar_text(implode('', $file), implode('', array_merge($first, $last)), $pct);
    return $pct >= 85;
}

function jcImportAscii(string $s): string {
    return strtr(mb_strtolower(html_entity_decode($s, ENT_QUOTES, 'UTF-8'), 'UTF-8'), ['ñ' => 'n', 'é' => 'e', 'á' => 'a', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
}

/** "Juan Dela Cruz (MEM-2026-0123)" */
function jcImportMemberLabel(array $row): string {
    return ($row['name'] ?? trim(html_entity_decode(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''), ENT_QUOTES, 'UTF-8')))
         . ' (' . html_entity_decode((string)$row['member_code'], ENT_QUOTES, 'UTF-8') . ')';
}

/**
 * Finds the member a payments / attendance / assignments row is about.
 * Rule: member code (the app's or the old one) → email → mobile number (a
 * mobile shared by several members needs the name to pick one).
 * Returns [member row|null, errors[], warnings[]].
 */
function jcImportResolveMember(array $d, array &$ctx): array {
    jcImportMemberIndex($ctx);
    $idx = $ctx['m'];
    $code = trim((string)($d['member_code'] ?? ''));
    $email = jcImpEmail((string)($d['member_email'] ?? ''));
    $phone = jcImpPhone((string)($d['member_phone'] ?? ''));
    $name = trim((string)($d['member_name'] ?? ''));
    $errors = []; $warnings = [];
    if ($code === '' && !$email && !$phone) {
        return [null, [$email === false || $phone === false ? 'The member’s email or mobile number isn’t valid, and there is no member code.' : 'No member code, email or mobile number — we can’t tell which member this is.'], []];
    }
    $found = null;
    if ($code !== '') {
        $ids = array_keys($idx['code'][mb_strtolower($code)] ?? []);
        if (count($ids) === 1) $found = $ids[0];
        elseif (count($ids) > 1) return [null, ['Member code "' . $code . '" matches more than one member.'], []];
        elseif (!$email && !$phone) return [null, ['No member has the code "' . $code . '". Import the member first (Members file).'], []];
    }
    if (!$found && $email) $found = $idx['email'][$email] ?? null;
    if (!$found && $phone) {
        $ids = array_keys($idx['phone'][$phone] ?? []);
        if ($name !== '' && count($ids) > 1) $ids = array_values(array_filter($ids, fn($id) => jcImportNameMatches($name, $idx['rows'][$id])));
        if (count($ids) === 1) $found = $ids[0];
        elseif (count($ids) > 1) return [null, ['Mobile number ' . $phone . ' belongs to more than one member — add the member code.'], []];
    }
    if (!$found) {
        $by = $code !== '' ? 'code "' . $code . '"' : ($email ? 'email ' . $email : 'mobile ' . $phone);
        return [null, ['No member found with ' . $by . '. Import the member first (Members file).'], []];
    }
    $row = $idx['rows'][$found];
    if ((int)$row['branch_id'] !== (int)$ctx['branch_id']) {
        $b = $ctx['branches'][(int)$row['branch_id']]['branch_name'] ?? 'another branch';
        return [null, [jcImportMemberLabel($row) . ' is a member of ' . html_entity_decode($b, ENT_QUOTES, 'UTF-8') . ' — only your branch’s members can be imported.'], []];
    }
    if ($code !== '' && empty($idx['code'][mb_strtolower($code)])) {
        $warnings[] = 'Member code "' . $code . '" wasn’t found — matched ' . jcImportMemberLabel($row) . ' by ' . ($email && ($idx['email'][$email] ?? 0) === $found ? 'email' : 'mobile number') . '.';
    }
    if ($name !== '' && !jcImportNameMatches($name, $row)) {
        $warnings[] = 'The name in the file ("' . $name . '") differs from the member found: ' . jcImportMemberLabel($row) . '.';
    }
    return [$row, $errors, $warnings];
}

function jcImportBranchCands(array $ctx): array {
    $out = [];
    foreach ($ctx['branches'] as $id => $b) {
        $name = html_entity_decode((string)$b['branch_name'], ENT_QUOTES, 'UTF-8');
        $short = trim(preg_replace(['/^jc\s*fitness\s*[-–—:]?\s*/i', '/\s*branch$/i'], '', $name));
        $out[$id] = [$b['branch_code'], $name, $short, $short . ' branch'];
    }
    return $out;
}

/** Branch cell → [branch_id|null, errors, warnings]; blank = the BA's branch. */
function jcImportResolveBranch(string $v, array $ctx): array {
    if (trim($v) === '') return [$ctx['branch_id'], [], []];
    [$id, $how] = jcImpMatch($v, jcImportBranchCands($ctx));
    $mine = html_entity_decode((string)$ctx['branch']['branch_name'], ENT_QUOTES, 'UTF-8');
    if (!$id) return [null, ['Unknown branch "' . $v . '". Leave it blank or use ' . $mine . '.'], []];
    if ((int)$id !== (int)$ctx['branch_id']) {
        return [null, ['Branch "' . $v . '" is not your branch — you can only import for ' . $mine . '.'], []];
    }
    return [$id, [], $how === 'close' ? ['Branch "' . $v . '" read as ' . $mine . '.'] : []];
}

/** Plan cell → [plan_id|null, errors, warnings]. */
function jcImportResolvePlan(string $v, array $ctx): array {
    $v = trim($v);
    if ($v === '') return [null, [], []];
    if (ctype_digit($v) && isset($ctx['plans'][(int)$v])) return [(int)$v, [], []];
    $cands = [];
    foreach ($ctx['plans'] as $id => $p) $cands[$id] = [html_entity_decode($p['plan_name'], ENT_QUOTES, 'UTF-8')];
    [$id, $how] = jcImpMatch($v, $cands);
    if (!$id) {
        $names = implode(', ', array_map(fn($p) => html_entity_decode($p['plan_name'], ENT_QUOTES, 'UTF-8'), array_filter($ctx['plans'], fn($p) => (int)$p['is_active'] === 1)));
        return [null, [($how === 'ambiguous' ? 'Plan "' . $v . '" matches more than one plan' : 'Unknown plan "' . $v . '"') . '. Use one of: ' . $names . '.'], []];
    }
    $label = html_entity_decode($ctx['plans'][$id]['plan_name'], ENT_QUOTES, 'UTF-8');
    return [$id, [], $how === 'close' ? ['Plan "' . $v . '" read as ' . $label . '.'] : []];
}

/** Trainer cell → [trainer row|null, errors, warnings] — active trainers of the BA's branch. */
function jcImportResolveTrainer(string $v, array $ctx): array {
    $v = trim(preg_replace('/^(coach|trainer|sir|ma\'?am|maam|mr\.?|ms\.?|mrs\.?)\s+/i', '', trim($v)));
    if ($v === '') return [null, ['Trainer is missing.'], []];
    $cands = [];
    foreach ($ctx['trainers'] as $id => $t) {
        $cands[$id] = [$t['trainer_code'], $t['email'], $t['name'], html_entity_decode($t['last_name'] . ', ' . $t['first_name'], ENT_QUOTES, 'UTF-8')];
    }
    [$id, $how] = jcImpMatch($v, $cands);
    if (!$id) {   // a first name alone, when only one trainer of the branch has it
        $hits = array_keys(array_filter($ctx['trainers'], fn($t) => (int)$t['branch_id'] === (int)$ctx['branch_id']
            && jcImportNorm(html_entity_decode($t['first_name'], ENT_QUOTES, 'UTF-8')) === jcImportNorm($v)));
        if (count($hits) === 1) { $id = $hits[0]; $how = 'close'; }
    }
    if (!$id) return [null, ['Unknown trainer "' . $v . '". Use a trainer’s name, trainer code or email from your branch.'], []];
    $t = $ctx['trainers'][$id];
    if ((int)$t['branch_id'] !== (int)$ctx['branch_id']) return [null, [$t['name'] . ' is not a trainer of your branch.'], []];
    if (!(int)$t['is_active'] || !(int)$t['user_active']) return [null, [$t['name'] . ' is not an active trainer.'], []];
    return [$t, [], $how === 'close' ? ['Trainer "' . $v . '" read as ' . $t['name'] . ' (' . $t['trainer_code'] . ').'] : []];
}

// ─────────────────────────────────────────────────────────────
// Validation
// ─────────────────────────────────────────────────────────────

/**
 * Checks every row. $map = [column index => field key]; $opts['existing'] =
 * 'skip' | 'update' (members already in the system). Nothing is written.
 * Each result: row, status (valid|warning|error), action (insert|update|skip|
 * unchanged|null), errors[], warnings[], data (normalized values to save),
 * show (preview cells).
 */
function jcImportValidate(string $type, array $rows, array $map, array $opts, array &$ctx): array {
    $results = [];
    $seen = [];
    if ($type === 'sales') {
        $opts['txmap'] = $opts['txmap'] ?? [];
        jcImportSalesPrepass($rows, $map, $opts, $ctx);
    }
    foreach ($rows as $r) {
        $d = [];
        foreach ($map as $col => $key) {
            if ($key !== '' && $key !== null) $d[$key] = trim((string)($r['c'][$col] ?? ''));
        }
        // notes: what will simply happen (a new member, a walk-in…) — shown, but the row stays Valid
        $res = ['row' => (int)$r['n'], 'status' => 'valid', 'action' => null, 'errors' => [], 'warnings' => [], 'notes' => [], 'data' => [], 'show' => []];
        switch ($type) {
            case 'members':     jcImportCheckMember($d, $res, $ctx, $seen, $opts); break;
            case 'payments':    jcImportCheckPayment($d, $res, $ctx, $seen); break;
            case 'attendance':  jcImportCheckAttendance($d, $res, $ctx, $seen); break;
            case 'assignments': jcImportCheckAssignment($d, $res, $ctx, $seen); break;
            case 'sales':       jcImportCheckSale($d, $res, $ctx, $seen, $opts); break;
        }
        if ($res['errors']) { $res['status'] = 'error'; $res['action'] = null; }
        elseif ($res['warnings']) $res['status'] = 'warning';
        $results[] = $res;
    }
    $sum = ['total' => count($results), 'valid' => 0, 'warning' => 0, 'error' => 0, 'insert' => 0, 'update' => 0, 'skip' => 0, 'unchanged' => 0];
    foreach ($results as $x) {
        $sum[$x['status']]++;
        if ($x['action']) $sum[$x['action']]++;
    }
    return ['rows' => $results, 'summary' => $sum];
}

/** The template's own example row (members: its code + name, or its email). */
function jcImportIsExampleRow(array $d): bool {
    $email = strtolower(trim($d['email'] ?? $d['member_email'] ?? ''));
    if ($email === JC_IMPORT_EXAMPLE_EMAIL) return true;
    return strcasecmp(trim($d['member_code'] ?? ''), JC_IMPORT_EXAMPLE_CODE) === 0;
}

function jcImportCheckMember(array $d, array &$r, array &$ctx, array &$seen, array $opts): void {
    jcImportMemberIndex($ctx);
    $idx = $ctx['m'];
    $err = function ($m) use (&$r) { $r['errors'][] = $m; };
    $warn = function ($m) use (&$r) { $r['warnings'][] = $m; };
    if (jcImportIsExampleRow($d)) { $err('This is the example row from the template — delete it before importing.'); return; }

    // Name
    $first = jcImpName($d['first_name'] ?? '');
    $last = jcImpName($d['last_name'] ?? '');
    $full = trim($d['full_name'] ?? '');
    if (($first === '' || $last === '') && $full !== '') {
        [$f2, $l2] = jcImpSplitName($full);
        $first = $first !== '' ? $first : $f2;
        $last = $last !== '' ? $last : $l2;
    }
    if ($first === '' && $last === '') $err('Name is missing.');
    elseif ($last === '') $err('Last name is missing' . ($full !== '' ? ' ("' . $full . '" has only one word).' : '.'));
    elseif ($first === '') $err('First name is missing.');
    if (mb_strlen($first) > 50 || mb_strlen($last) > 50) $err('First and last name can be up to 50 characters each.');
    if (preg_match('/\d/', $first . $last)) $err('"' . trim($full !== '' ? $full : $first . ' ' . $last) . '" doesn’t look like a name (it has numbers) — is it a totals or notes row?');
    elseif (preg_match('/[=+@<>{}\[\]|\\\\"();:!?#$%^*_~`]/u', $first . $last)) $err('"' . trim($full !== '' ? $full : $first . ' ' . $last) . '" has characters a name can’t have.');

    // Join date (required for a new member, not in the future)
    $join = null;
    $soft = [];   // missing optional details: only worth a warning for a NEW member
    $joinMissing = ($d['join_date'] ?? '') === '';
    if (!$joinMissing) {
        $join = jcImpDate($d['join_date'], $note);
        if ($join === false) { $err('Join date "' . $d['join_date'] . '" isn’t a date we can read (use MM/DD/YYYY, YYYY-MM-DD or Jan 15, 2024).'); $join = null; }
        elseif ($join > $ctx['today']) { $err('Join date ' . date('M j, Y', strtotime($join)) . ' is in the future.'); $join = null; }
        elseif ($note) $warn('Join date: ' . $note);
    }

    // Birthdate (optional): 14 or older, as at sign-up
    $birth = null;
    if (($d['birthdate'] ?? '') !== '') {
        $birth = jcImpDate($d['birthdate'], $note);
        if ($birth === false) { $err('Birthdate "' . $d['birthdate'] . '" isn’t a date we can read.'); $birth = null; }
        elseif ($birth >= $ctx['today']) { $err('Birthdate is in the future.'); $birth = null; }
        else {
            $age = jcAgeOn($birth, $ctx['today']);
            if ($age < JC_MIN_AGE) { $err('Members must be at least ' . JC_MIN_AGE . ' (birthdate ' . date('M j, Y', strtotime($birth)) . ').'); $birth = null; }
            elseif ($age > 110) { $err('Birthdate ' . date('M j, Y', strtotime($birth)) . ' doesn’t look right.'); $birth = null; }
            if ($note) $warn('Birthdate: ' . $note);
        }
    }

    // Email (optional) and mobile (optional)
    $email = jcImpEmail($d['email'] ?? '');
    if ($email === false) { $err('Email "' . $d['email'] . '" isn’t a valid email address.'); $email = null; }
    elseif ($email === null) $soft[] = 'No email — the member signs in with the sign-in address on their login slip and can add their email on first login.';
    elseif (jcIsNoEmailAddress($email)) { $err('That email address is reserved for members without one.'); $email = null; }
    $phone = jcImpPhone($d['contact_number'] ?? '');
    if ($phone === false) { $warn('Mobile number "' . $d['contact_number'] . '" isn’t a valid PH mobile (09XXXXXXXXX) — not saved.'); $phone = null; }
    elseif ($phone === null) $soft[] = 'No mobile number.';

    // Branch + plan
    [$branchId, $e, $w] = jcImportResolveBranch($d['branch'] ?? '', $ctx);
    foreach ($e as $m) $err($m);
    foreach ($w as $m) $warn($m);
    [$planId, $e, $w] = jcImportResolvePlan($d['plan'] ?? '', $ctx);
    foreach ($e as $m) $err($m);
    foreach ($w as $m) $warn($m);
    if (($d['plan'] ?? '') === '') $soft[] = 'No plan — it is taken from their latest payment when you import payments.';

    // Profile extras
    $gender = jcImpGender($d['gender'] ?? '');
    if ($gender === false) { $warn('Gender "' . $d['gender'] . '" isn’t one of ' . implode(', ', JC_IMPORT_GENDERS) . ' — not saved.'); $gender = null; }
    $address = trim(preg_replace('/\s+/u', ' ', $d['address'] ?? ''));
    if (mb_strlen($address) > 255) { $warn('Address is longer than 255 characters — shortened.'); $address = mb_substr($address, 0, 255); }
    $ecName = jcImpName($d['emergency_contact_name'] ?? '');
    if (mb_strlen($ecName) > 100) $ecName = mb_substr($ecName, 0, 100);
    $ecPhone = jcImpPhone($d['emergency_contact_number'] ?? '');
    if ($ecPhone === false) { $warn('Emergency contact number "' . $d['emergency_contact_number'] . '" isn’t a valid PH mobile — not saved.'); $ecPhone = null; }
    [$ecRel, $relExact] = jcImpRelationship($d['emergency_contact_relationship'] ?? '');
    if (!$relExact) $warn('Relationship "' . $d['emergency_contact_relationship'] . '" saved as Other.');
    $health = trim($d['health_conditions'] ?? '');
    $notes = trim($d['notes'] ?? '');
    $rfid = trim($d['rfid_tag'] ?? '');
    if (mb_strlen($rfid) > 50) { $err('RFID card number can be up to 50 characters.'); $rfid = ''; }
    $code = trim($d['member_code'] ?? '');
    if (mb_strlen($code) > 50) { $err('Member code can be up to 50 characters.'); $code = ''; }

    // "How did you find us?" — unlisted answers become Other + their words
    $src = null; $srcOther = null;
    if (($d['referral_source'] ?? '') !== '') {
        $raw = trim($d['referral_source']);
        foreach (JC_ACQUISITION_SOURCES as $s) if (jcImportNorm($s) === jcImportNorm($raw)) $src = $s;
        if (!$src) {
            $alias = ['fb' => 'Facebook', 'facebookpage' => 'Facebook', 'ig' => 'Instagram', 'google' => 'Google/Search', 'search' => 'Google/Search',
                      'friend' => 'Friend/Referral', 'referral' => 'Friend/Referral', 'referred' => 'Friend/Referral', 'family' => 'Friend/Referral', 'walkin' => 'Walk-in'];
            $src = $alias[jcImportNorm($raw)] ?? null;
        }
        if (!$src) { $src = JC_ACQUISITION_OTHER; $srcOther = mb_substr($raw, 0, JC_ACQUISITION_OTHER_MAX); $warn('"How did you find us?" answer "' . $raw . '" saved as Other.'); }
    }

    // Health declaration: all 7 answered → saved; some → the member answers it on first login
    $parq = [];
    $parqGiven = 0;
    for ($i = 1; $i <= 7; $i++) {
        $v = jcImpYesNo($d['parq_' . $i] ?? '');
        if (($d['parq_' . $i] ?? '') !== '') $parqGiven++;
        if ($v === null || $v === false) { $parq = null; continue; }
        if (is_array($parq)) $parq[$i] = $v;
    }
    if ($parqGiven > 0 && !$parq) $warn('Health declaration is incomplete (all 7 Yes/No answers are needed) — the member answers it on first login.');
    if ($parqGiven === 0) $parq = null;

    // Duplicates inside the file
    $keys = [];
    if ($email) $keys['e:' . $email] = 'email';
    if ($code !== '') $keys['c:' . mb_strtolower($code)] = 'member code';
    if ($phone && $last !== '') $keys['p:' . $phone . '|' . jcImportNorm($last)] = 'mobile number and last name';
    if ($first !== '' && $last !== '' && $birth) $keys['n:' . jcImportNorm($first . $last) . '|' . $birth] = 'name and birthdate';
    foreach ($keys as $k => $what) {
        if (isset($seen[$k])) { $err('Duplicate of row ' . $seen[$k] . ' (same ' . $what . ').'); break; }
    }
    foreach ($keys as $k => $what) if (!isset($seen[$k])) $seen[$k] = $r['row'];

    // Already in the system? code (app or old) → email → mobile + last name
    $found = null; $via = '';
    if ($code !== '') {
        $ids = array_keys($idx['code'][mb_strtolower($code)] ?? []);
        if (count($ids) === 1) { $found = $ids[0]; $via = 'member code'; }
    }
    if (!$found && $email && isset($idx['email'][$email])) { $found = $idx['email'][$email]; $via = 'email'; }
    if (!$found && $email && isset($idx['users'][$email]) && $idx['users'][$email] !== 'member') {
        $err('Email ' . $email . ' belongs to a staff or trainer account.');
    }
    if (!$found && $phone && $last !== '') {
        $ids = array_values(array_filter(array_keys($idx['phone'][$phone] ?? []), fn($id) => jcImportNorm(html_entity_decode($idx['rows'][$id]['last_name'], ENT_QUOTES, 'UTF-8')) === jcImportNorm($last)));
        if (count($ids) === 1) { $found = $ids[0]; $via = 'mobile number and last name'; }
    }
    if ($rfid !== '' && isset($idx['rfid'][mb_strtolower($rfid)]) && $idx['rfid'][mb_strtolower($rfid)] !== $found) {
        $err('RFID card ' . $rfid . ' is already used by ' . jcImportMemberLabel($idx['rows'][$idx['rfid'][mb_strtolower($rfid)]]) . '.');
    }
    if ($found && $email && isset($idx['email'][$email]) && $idx['email'][$email] !== $found) {
        $err('Email ' . $email . ' belongs to a different member: ' . jcImportMemberLabel($idx['rows'][$idx['email'][$email]]) . '.');
    }

    $r['data'] = [
        'first' => $first, 'last' => $last, 'email' => $email, 'phone' => $phone, 'birthdate' => $birth, 'gender' => $gender,
        'address' => $address !== '' ? $address : null, 'branch_id' => $branchId, 'join_date' => $join, 'plan_id' => $planId,
        'rfid' => $rfid !== '' ? $rfid : null, 'ec_name' => $ecName !== '' ? $ecName : null, 'ec_phone' => $ecPhone, 'ec_rel' => $ecRel,
        'health' => $health !== '' ? $health : null, 'parq' => $parq, 'src' => $src, 'src_other' => $srcOther,
        'notes' => $notes !== '' ? $notes : null, 'code' => $code !== '' ? $code : null, 'existing_id' => $found,
    ];
    $r['show'] = [
        'name' => trim($first . ' ' . $last) ?: ($full !== '' ? $full : '—'),
        'email' => $email ?? '', 'phone' => $phone ?? '', 'join' => $join ? date('M j, Y', strtotime($join)) : ($d['join_date'] ?? ''),
        'plan' => $planId ? html_entity_decode($ctx['plans'][$planId]['plan_name'], ENT_QUOTES, 'UTF-8') : ($d['plan'] ?? ''),
        'parq' => $parq ? (array_sum($parq) > 0 ? 'Yes to ' . array_sum($parq) : 'All No') : '',
        'split' => $full !== '' && ($d['first_name'] ?? '') === '' ? $full : '',
    ];
    if (!$found) {
        if ($joinMissing) $err('Join date is missing.');
        foreach ($soft as $m) $warn($m);
    }
    if ($r['errors']) return;

    if ($found) {
        $row = $idx['rows'][$found];
        if ((int)$row['branch_id'] !== (int)$ctx['branch_id']) {
            $b = html_entity_decode($ctx['branches'][(int)$row['branch_id']]['branch_name'] ?? 'another branch', ENT_QUOTES, 'UTF-8');
            $err('Already a member of ' . $b . ' (' . jcImportMemberLabel($row) . ') — only that branch can update them.');
            return;
        }
        $r['show']['existing'] = html_entity_decode((string)$row['member_code'], ENT_QUOTES, 'UTF-8');
        $label = jcImportMemberLabel($row);
        if (($opts['existing'] ?? 'skip') === 'update') {
            $changes = jcImportMemberChanges($found, $r['data']);
            if (!$changes['fields']) {
                $r['action'] = 'unchanged';
                $warn('Already in the system as ' . $label . ' (matched by ' . $via . ') — nothing new to update.');
            } else {
                $r['action'] = 'update';
                $warn('Already in the system as ' . $label . ' (matched by ' . $via . ') — will update: ' . implode(', ', $changes['fields']) . '.');
            }
        } else {
            $r['action'] = 'skip';
            $warn('Already in the system as ' . $label . ' (matched by ' . $via . ') — will be skipped.');
        }
        return;
    }
    $r['action'] = 'insert';
}

/**
 * What an "Update existing" changes on $memberId: only fields given in the file,
 * never blanking anything; login email only replaces a no-email sign-in address;
 * code / RFID / plan / health declaration only fill blanks.
 * Returns ['users' => [col => value], 'members' => [col => value], 'parq' => bool, 'fields' => [labels], 'current' => row].
 */
function jcImportMemberChanges(int $memberId, array $d): array {
    $db = Database::getInstance();
    $cur = $db->query("SELECT u.user_id, u.first_name, u.last_name, u.contact_number, u.email, u.email_verified, m.member_code,
                              m.birthdate, m.gender, m.address, m.emergency_contact_name, m.emergency_contact_number, m.emergency_contact_relationship,
                              m.health_conditions, m.referral_source, m.referral_source_other, m.notes, m.legacy_member_code, m.rfid_tag, m.membership_plan_id,
                              (SELECT COUNT(*) FROM member_health_declarations h WHERE h.member_id = m.member_id) AS parq_count
                       FROM members m JOIN users u ON u.user_id = m.user_id WHERE m.member_id = :m")->bind(':m', $memberId)->single();
    $out = ['users' => [], 'members' => [], 'parq' => false, 'fields' => [], 'current' => $cur ?: []];
    if (!$cur) return $out;
    $dec = fn($v) => html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8');
    $set = function (string $table, string $col, $new, string $label) use (&$out) {
        $out[$table][$col] = $new;
        if (!in_array($label, $out['fields'], true)) $out['fields'][] = $label;
    };
    if ($d['first'] !== '' && $dec($cur['first_name']) !== $d['first']) $set('users', 'first_name', sanitize($d['first']), 'first name');
    if ($d['last'] !== '' && $dec($cur['last_name']) !== $d['last']) $set('users', 'last_name', sanitize($d['last']), 'last name');
    if ($d['phone'] && $cur['contact_number'] !== $d['phone']) $set('users', 'contact_number', $d['phone'], 'mobile');
    if ($d['email'] && jcIsNoEmailAddress((string)$cur['email']) && strtolower($cur['email']) !== $d['email']) {
        $taken = $db->query("SELECT 1 FROM users WHERE email = :e")->bind(':e', $d['email'])->single();
        if (!$taken) { $set('users', 'email', $d['email'], 'email'); $out['users']['email_verified'] = 1; }
    }
    if ($d['birthdate'] && $cur['birthdate'] !== $d['birthdate']) $set('members', 'birthdate', $d['birthdate'], 'birthdate');
    if ($d['gender'] && $cur['gender'] !== $d['gender']) $set('members', 'gender', $d['gender'], 'gender');
    if ($d['address'] && $cur['address'] !== $d['address']) $set('members', 'address', $d['address'], 'address');
    if ($d['ec_name'] && $dec($cur['emergency_contact_name']) !== $d['ec_name']) $set('members', 'emergency_contact_name', sanitize($d['ec_name']), 'emergency contact');
    if ($d['ec_phone'] && $cur['emergency_contact_number'] !== $d['ec_phone']) $set('members', 'emergency_contact_number', $d['ec_phone'], 'emergency contact');
    if ($d['ec_rel'] && $cur['emergency_contact_relationship'] !== $d['ec_rel']) $set('members', 'emergency_contact_relationship', $d['ec_rel'], 'emergency contact');
    if ($d['health'] && $dec($cur['health_conditions']) !== $d['health']) $set('members', 'health_conditions', sanitize($d['health']), 'health conditions');
    if ($d['src'] && ($cur['referral_source'] !== $d['src'] || (string)$cur['referral_source_other'] !== (string)$d['src_other'])) {
        $set('members', 'referral_source', $d['src'], 'how they found us');
        $out['members']['referral_source_other'] = $d['src_other'];
    }
    if ($d['notes'] && $dec($cur['notes']) !== $d['notes']) $set('members', 'notes', sanitize($d['notes']), 'notes');
    if ($d['code'] && trim((string)$cur['legacy_member_code']) === '') $set('members', 'legacy_member_code', $d['code'], 'old member code');
    if ($d['rfid'] && trim((string)$cur['rfid_tag']) === '') $set('members', 'rfid_tag', $d['rfid'], 'RFID card');
    if ($d['plan_id'] && empty($cur['membership_plan_id'])) $set('members', 'membership_plan_id', (int)$d['plan_id'], 'plan');
    if ($d['parq'] && (int)$cur['parq_count'] === 0) { $out['parq'] = true; $out['fields'][] = 'health declaration'; }
    return $out;
}

function jcImportCheckPayment(array $d, array &$r, array &$ctx, array &$seen): void {
    $err = function ($m) use (&$r) { $r['errors'][] = $m; };
    $warn = function ($m) use (&$r) { $r['warnings'][] = $m; };
    if (jcImportIsExampleRow($d) && strcasecmp(trim($d['member_code'] ?? ''), JC_IMPORT_EXAMPLE_CODE) === 0) { $err('This is the example row from the template — delete it before importing.'); return; }
    [$m, $e, $w] = jcImportResolveMember($d, $ctx);
    foreach ($e as $x) $err($x);
    foreach ($w as $x) $warn($x);

    $date = null;
    if (($d['payment_date'] ?? '') === '') $err('Payment date is missing.');
    else {
        $date = jcImpDate($d['payment_date'], $note);
        if ($date === false) { $err('Payment date "' . $d['payment_date'] . '" isn’t a date we can read (use MM/DD/YYYY, YYYY-MM-DD or Jan 15, 2024).'); $date = null; }
        elseif ($date > $ctx['today']) { $err('Payment date ' . date('M j, Y', strtotime($date)) . ' is in the future.'); $date = null; }
        elseif ($note) $warn('Payment date: ' . $note);
    }
    $amount = jcImpMoney($d['amount'] ?? '');
    if ($amount === null) $err('Amount is missing.');
    elseif ($amount === false) { $err('Amount "' . $d['amount'] . '" isn’t a number.'); $amount = null; }
    elseif ($amount <= 0) { $err('Amount must be more than ₱0.'); $amount = null; }
    elseif ($amount > 1000000) { $err('Amount ' . number_format($amount, 2) . ' looks wrong.'); $amount = null; }

    [$method, $mNote] = jcImpMethod($d['payment_method'] ?? '');
    if ($method === null) $err('Payment method is missing (' . implode(', ', JC_IMPORT_PAY_METHODS) . ').');
    elseif ($method === false) { $err('Payment method "' . $d['payment_method'] . '" isn’t supported — use ' . implode(', ', JC_IMPORT_PAY_METHODS) . '.'); $method = null; }
    elseif ($mNote) $warn($mNote);

    $status = 'Completed';
    $st = mb_strtolower(trim($d['payment_status'] ?? ''));
    if ($st !== '') {
        if (in_array($st, ['paid', 'completed', 'complete', 'ok', 'yes', 'done', 'confirmed', 'verified', 'success'], true)) $status = 'Completed';
        elseif (in_array($st, ['refunded', 'refund'], true)) { $status = 'Refunded'; $warn('Refunded payment — kept for the record, but it doesn’t count toward the membership.'); }
        else $err('Payment status "' . $d['payment_status'] . '" can’t be imported — only paid or refunded payments (these already happened).');
    }

    // Plan: the file's, else the member's current plan
    [$planId, $e, $w] = jcImportResolvePlan($d['plan'] ?? '', $ctx);
    foreach ($e as $x) $err($x);
    foreach ($w as $x) $warn($x);
    if (!$planId && ($d['plan'] ?? '') === '' && $m) {
        if (!empty($m['membership_plan_id']) && isset($ctx['plans'][(int)$m['membership_plan_id']])) {
            $planId = (int)$m['membership_plan_id'];
            $warn('No plan in the file — used the member’s plan, ' . html_entity_decode($ctx['plans'][$planId]['plan_name'], ENT_QUOTES, 'UTF-8') . '.');
        } else {
            $err('Plan is missing and the member has no plan on file.');
        }
    }

    // Period: as recorded, else worked out by the app's rule
    $ps = null; $pe = null; $months = null;
    if (($d['period_start'] ?? '') !== '') {
        $ps = jcImpDate($d['period_start'], $note);
        if ($ps === false) { $err('Period start "' . $d['period_start'] . '" isn’t a date we can read.'); $ps = null; }
    }
    if (($d['period_end'] ?? '') !== '') {
        $pe = jcImpDate($d['period_end'], $note);
        if ($pe === false) { $err('Period end "' . $d['period_end'] . '" isn’t a date we can read.'); $pe = null; }
    }
    $plan = $planId ? $ctx['plans'][$planId] : null;
    $planMonths = $plan ? max(1, (int)$plan['duration_months']) : 1;
    if ($pe && !$ps) $ps = $date;
    if ($ps && $pe && $pe <= $ps) { $err('Period end is not after period start.'); $pe = null; }
    if ($ps && !$pe && $plan) $pe = membershipExtendedEnd(null, $ps, $planMonths);
    if ($ps && $pe) {
        $months = jcImpMonthsBetween($ps, $pe);
        if ($months > 36) { $err('The period is longer than 3 years — check the dates.'); }
    }
    $termMonths = ($months && $months !== $planMonths && $months <= 255) ? $months : null;

    // Amount vs today's price — old prices are allowed
    if ($plan && $amount) {
        $expected = $termMonths ? (jcTermPriceForPlan((int)$planId, $termMonths) ?? (float)$plan['price'] * $termMonths / $planMonths) : (float)$plan['price'];
        if (abs($expected - $amount) > 0.009) {
            $warn('Amount ₱' . number_format($amount, 2) . ' differs from today’s ' . html_entity_decode($plan['plan_name'], ENT_QUOTES, 'UTF-8')
                . ($termMonths ? ' price for ' . $termMonths . ' months' : ' price') . ' (₱' . number_format($expected, 2) . ') — fine for an old payment.');
        }
    }

    $ref = trim($d['reference_number'] ?? '');
    if (mb_strlen($ref) > 100) { $err('Reference no. can be up to 100 characters.'); $ref = ''; }
    $rcpt = trim($d['receipt_number'] ?? '');
    if (mb_strlen($rcpt) > 50) { $err('Receipt no. can be up to 50 characters.'); $rcpt = ''; }
    $db = Database::getInstance();
    if ($rcpt !== '') {
        if (isset($seen['r:' . mb_strtolower($rcpt)])) $err('Receipt ' . $rcpt . ' is also on row ' . $seen['r:' . mb_strtolower($rcpt)] . '.');
        elseif ($db->query("SELECT 1 FROM payments WHERE receipt_number = :r")->bind(':r', $rcpt)->single()) $err('Receipt ' . $rcpt . ' is already in the system.');
        $seen['r:' . mb_strtolower($rcpt)] = $seen['r:' . mb_strtolower($rcpt)] ?? $r['row'];
    }
    if ($m && $date && $amount) {
        $k = 'p:' . $m['member_id'] . '|' . $date . '|' . $amount . '|' . mb_strtolower($ref);
        if (isset($seen[$k])) $err('Duplicate of row ' . $seen[$k] . ' (same member, date and amount).');
        else $seen[$k] = $r['row'];
        $dup = $db->query("SELECT receipt_number FROM payments WHERE member_id = :m AND payment_date = :d AND amount = :a
                           AND payment_status IN ('Completed','Refunded','Pending') LIMIT 1")
                  ->bind(':m', (int)$m['member_id'])->bind(':d', $date)->bind(':a', $amount)->single();
        if ($dup) $err('A ₱' . number_format($amount, 2) . ' payment on ' . date('M j, Y', strtotime($date)) . ' is already recorded for this member (receipt ' . $dup['receipt_number'] . ').');
        if ($ref !== '' && $method && $db->query("SELECT 1 FROM payments WHERE payment_method = :pm AND reference_number = :r LIMIT 1")->bind(':pm', $method)->bind(':r', $ref)->single()) {
            $err($method . ' reference ' . $ref . ' is already on another payment.');
        }
    }
    if ($m && !(int)$m['is_migrated']) $warn('This member registered in the app — the payment is saved as history; their current membership dates don’t change.');
    elseif ($m && in_array($m['membership_status'], ['Suspended', 'Terminated', 'Pending'], true)) $warn('Member is ' . $m['membership_status'] . ' — saved as history; their status doesn’t change.');

    $r['data'] = ['member_id' => $m ? (int)$m['member_id'] : null, 'date' => $date, 'amount' => $amount, 'plan_id' => $planId, 'term_months' => $termMonths,
                  'period_start' => $ps, 'period_end' => $pe, 'method' => $method, 'reference' => $ref !== '' ? $ref : null,
                  'receipt' => $rcpt !== '' ? $rcpt : null, 'status' => $status, 'notes' => trim($d['notes'] ?? '') ?: null];
    $r['show'] = ['member' => $m ? jcImportMemberLabel($m) : trim(($d['member_name'] ?? '') . ' ' . ($d['member_code'] ?? '')),
                  'date' => $date ? date('M j, Y', strtotime($date)) : ($d['payment_date'] ?? ''),
                  'amount' => $amount ? '₱' . number_format($amount, 2) : ($d['amount'] ?? ''),
                  'plan' => $plan ? html_entity_decode($plan['plan_name'], ENT_QUOTES, 'UTF-8') . ($termMonths ? ' · ' . $termMonths . ' months' : '') : ($d['plan'] ?? ''),
                  'period' => $ps && $pe ? date('M j, Y', strtotime($ps)) . ' – ' . date('M j, Y', strtotime($pe)) : 'From the plan',
                  'method' => $method ?: ($d['payment_method'] ?? '')];
    if (!$r['errors']) $r['action'] = 'insert';
}

function jcImportCheckAttendance(array $d, array &$r, array &$ctx, array &$seen): void {
    $err = function ($m) use (&$r) { $r['errors'][] = $m; };
    $warn = function ($m) use (&$r) { $r['warnings'][] = $m; };
    if (jcImportIsExampleRow($d) && strcasecmp(trim($d['member_code'] ?? ''), JC_IMPORT_EXAMPLE_CODE) === 0) { $err('This is the example row from the template — delete it before importing.'); return; }
    [$m, $e, $w] = jcImportResolveMember($d, $ctx);
    foreach ($e as $x) $err($x);
    foreach ($w as $x) $warn($x);
    [, $e, $w] = jcImportResolveBranch($d['branch'] ?? '', $ctx);
    foreach ($e as $x) $err($x);
    foreach ($w as $x) $warn($x);

    $date = null;
    $in = null;
    if (($d['visit_date'] ?? '') === '') $err('Date is missing.');
    else {
        $date = jcImpDate($d['visit_date'], $note);
        if ($date === false) { $err('Date "' . $d['visit_date'] . '" isn’t a date we can read.'); $date = null; }
        elseif ($note) $warn('Date: ' . $note);
        // "01/16/2024 6:30 AM" in the date column carries the time in
        if ($date && ($d['time_in'] ?? '') === '' && preg_match('/\d{1,2}:\d{2}/', $d['visit_date']) && !preg_match('/^\d{4}-\d{2}-\d{2} 00:00:00$/', $d['visit_date'])) {
            $in = jcImpTime(preg_replace('/^.*?(\d{1,2}:\d{2}(?::\d{2})?\s*([ap]\.?\s*m\.?)?)\s*$/i', '$1', $d['visit_date']));
        }
    }
    if ($in === null) {
        if (($d['time_in'] ?? '') === '') $err('Time in is missing.');
        else {
            $in = jcImpTime($d['time_in']);
            if ($in === false) { $err('Time in "' . $d['time_in'] . '" isn’t a time we can read (e.g. 6:30 AM or 18:30).'); $in = null; }
        }
    }
    $out = null;
    if (($d['time_out'] ?? '') !== '') {
        $out = jcImpTime($d['time_out']);
        if ($out === false) { $err('Time out "' . $d['time_out'] . '" isn’t a time we can read.'); $out = null; }
        elseif ($in && $out <= $in) { $err('Time out (' . date('g:i A', strtotime($out)) . ') is not later than time in (' . date('g:i A', strtotime($in)) . ').'); $out = null; }
    }
    $entry = ($date && $in) ? $date . ' ' . $in : null;
    $exit = ($date && $out) ? $date . ' ' . $out : null;
    if ($entry && $entry > date('Y-m-d H:i:s')) { $err('The check-in ' . date('M j, Y g:i A', strtotime($entry)) . ' is in the future.'); $entry = null; }
    if ($m && $entry) {
        $k = $m['member_id'] . '|' . $entry;
        if (isset($seen[$k])) $err('Duplicate of row ' . $seen[$k] . ' (same member, date and time in).');
        else $seen[$k] = $r['row'];
        $dup = Database::getInstance()->query("SELECT 1 FROM attendance_logs WHERE member_id = :m AND branch_id = :b AND access_type = 'Entry' AND access_time = :t")
                 ->bind(':m', (int)$m['member_id'])->bind(':b', (int)$ctx['branch_id'])->bind(':t', $entry)->single();
        if ($dup) $err('This check-in (' . date('M j, Y g:i A', strtotime($entry)) . ') is already recorded.');
    }
    if (!$out && !$r['errors']) $warn('No time out — only the check-in is saved.');
    $r['data'] = ['member_id' => $m ? (int)$m['member_id'] : null, 'entry' => $entry, 'exit' => $exit, 'rfid' => $m['rfid_tag'] ?? null];
    $r['show'] = ['member' => $m ? jcImportMemberLabel($m) : trim(($d['member_name'] ?? '') . ' ' . ($d['member_code'] ?? '')),
                  'date' => $date ? date('M j, Y', strtotime($date)) : ($d['visit_date'] ?? ''),
                  'in' => $in ? date('g:i A', strtotime($in)) : ($d['time_in'] ?? ''), 'out' => $out ? date('g:i A', strtotime($out)) : ($d['time_out'] ?? '')];
    if (!$r['errors']) $r['action'] = 'insert';
}

function jcImportCheckAssignment(array $d, array &$r, array &$ctx, array &$seen): void {
    $err = function ($m) use (&$r) { $r['errors'][] = $m; };
    $warn = function ($m) use (&$r) { $r['warnings'][] = $m; };
    if (jcImportIsExampleRow($d) && strcasecmp(trim($d['member_code'] ?? ''), JC_IMPORT_EXAMPLE_CODE) === 0) { $err('This is the example row from the template — delete it before importing.'); return; }
    [$m, $e, $w] = jcImportResolveMember($d, $ctx);
    foreach ($e as $x) $err($x);
    foreach ($w as $x) $warn($x);
    [$t, $e, $w] = jcImportResolveTrainer($d['trainer'] ?? '', $ctx);
    foreach ($e as $x) $err($x);
    foreach ($w as $x) $warn($x);
    $date = null;
    if (($d['assigned_date'] ?? '') !== '') {
        $date = jcImpDate($d['assigned_date'], $note);
        if ($date === false) { $err('Assigned date "' . $d['assigned_date'] . '" isn’t a date we can read.'); $date = null; }
        elseif ($date > $ctx['today']) { $err('Assigned date is in the future.'); $date = null; }
    }
    $action = 'insert';
    if ($m) {
        if (isset($seen['m:' . $m['member_id']])) $err('This member is also on row ' . $seen['m:' . $m['member_id']] . ' — a member has one trainer.');
        else $seen['m:' . $m['member_id']] = $r['row'];
        // the same rule the import run applies (isMemberPremium): PT sessions left, or an old Premium plan
        if (!isMemberPremium((int)$m['member_id'])) {
            $err('Only members with personal training can have a trainer — ' . jcImportMemberLabel($m) . ' has no PT package (or older plan with a trainer). Sell them a PT package first.');
        }
        if (in_array($m['membership_status'], ['Pending', 'Terminated', 'Suspended'], true)) $err('Member is ' . $m['membership_status'] . ' — a trainer can’t be assigned.');
        if ($t && !$r['errors']) {
            $cur = (int)$m['primary_trainer_id'];
            if ($cur === (int)$t['trainer_id']) { $action = 'unchanged'; $warn('Already assigned to ' . $t['name'] . ' — nothing to change.'); }
            elseif ($cur && isset($ctx['trainers'][$cur])) {
                $action = 'update';
                $warn('Replaces their current trainer, ' . $ctx['trainers'][$cur]['name'] . ' (their upcoming sessions with them are cancelled, as when you reassign in the app).');
            } else {
                $action = 'update';
            }
            if ($m['membership_status'] === 'Expired' || (!empty($m['membership_end_date']) && $m['membership_end_date'] < $ctx['today'])) {
                $warn('Membership has expired — saved as Needs Reassignment, as the app does for expired members.');
            }
        }
    }
    $r['data'] = ['member_id' => $m ? (int)$m['member_id'] : null, 'trainer_id' => $t ? (int)$t['trainer_id'] : null, 'date' => $date,
                  'notes' => trim($d['notes'] ?? '') ?: null];
    $r['show'] = ['member' => $m ? jcImportMemberLabel($m) : trim(($d['member_name'] ?? '') . ' ' . ($d['member_code'] ?? '')),
                  'trainer' => $t ? $t['name'] : ($d['trainer'] ?? ''), 'since' => $date ? date('M j, Y', strtotime($date)) : 'Today'];
    if (!$r['errors']) $r['action'] = $action;
}

// ─────────────────────────────────────────────────────────────
// Sales records — the gym's sales logbook (type 'sales')
// ─────────────────────────────────────────────────────────────

/**
 * A sales row's date: the Date cell, or a day number + the Month cell (the year from the month,
 * else the most recent past one). Returns [Y-m-d | null, error | null, warning | null].
 */
function jcImportSaleDate(array $d, string $today): array {
    $raw = trim((string)($d['sale_date'] ?? ''));
    $rawMonth = trim((string)($d['month'] ?? ''));
    if ($raw === '') return [null, 'Date is missing.', null];
    $warn = null;
    if (preg_match('/^\d{1,2}$/', $raw) && (int)$raw >= 1 && (int)$raw <= 31) {   // a day number: the month comes from the Month column
        [$mm, $yy] = jcImpMonthYear($rawMonth);
        if (!$mm) return [null, 'Date "' . $raw . '" is only a day — add the month (a Month column such as "October 2026").', null];
        $dd = (int)$raw;
        $guessed = !$yy;
        if ($guessed) {   // no year: the most recent past date with this month and day
            $yy = (int)substr($today, 0, 4);
            if (sprintf('%04d-%02d-%02d', $yy, $mm, $dd) > $today) $yy--;
        }
        if (!checkdate($mm, $dd, $yy)) return [null, 'Day ' . $dd . ' doesn’t exist in ' . date('F Y', mktime(0, 0, 0, $mm, 1, $yy)) . '.', null];
        $date = sprintf('%04d-%02d-%02d', $yy, $mm, $dd);
        if ($guessed) $warn = 'No year given — read as ' . date('M j, Y', strtotime($date)) . '.';
    } else {
        $date = jcImpDate($raw, $note);
        if ($date === false) return [null, 'Date "' . $raw . '" isn’t a date we can read (use MM/DD/YYYY, YYYY-MM-DD or Oct 15, 2026).', null];
        if ($note) $warn = 'Date: ' . $note;
        if ($rawMonth !== '') {
            [$mm] = jcImpMonthYear($rawMonth);
            if ($mm && (int)substr($date, 5, 2) !== $mm) $warn = trim(($warn ? $warn . ' ' : '') . 'The Month column says "' . $rawMonth . '" but the date is ' . date('M j, Y', strtotime($date)) . ' — the date was used.');
        }
    }
    if ($date > $today) return [null, 'Date ' . date('M j, Y', strtotime($date)) . ' is in the future.', null];
    return [$date, null, $warn];
}

/** A sales row's name: [first, last] from First + Last name, else split from Full name. */
function jcImportSaleName(array $d): array {
    $first = jcImpName((string)($d['first_name'] ?? ''));
    $last  = jcImpName((string)($d['last_name'] ?? ''));
    if (($first === '' || $last === '') && trim((string)($d['full_name'] ?? '')) !== '') {
        [$f2, $l2] = jcImpSplitName((string)$d['full_name']);
        if ($first === '') $first = $f2;
        if ($last === '') $last = $l2;
    }
    return [$first, $last];
}

/** The key two spellings of the same person share: "Dela Cruz" = "delacruz". */
function jcImportSaleNameKey(string $first, string $last): string {
    return jcImportNorm(jcImportAscii($first)) . '|' . jcImportNorm(jcImportAscii($last));
}

/**
 * The distinct Transaction values of an upload (for the "Match transaction types" table), each with
 * its rows, total and a first guess. $txCol / $amtCol = column indexes (amount -1 = not mapped).
 * Returns [['key', 'value', 'rows', 'total', 'guess' => ['kind', 'plan_id', 'package_id', 'sessions', 'label']], …].
 */
function jcImportSaleValues(array $rows, int $txCol, int $amtCol, array $ctx): array {
    $vals = [];
    foreach ($rows as $r) {
        $v = trim((string)($r['c'][$txCol] ?? ''));
        if ($v === '') continue;
        $k = jcImportNorm($v);
        if ($k === '') continue;
        if (!isset($vals[$k])) $vals[$k] = ['key' => $k, 'value' => $v, 'rows' => 0, 'total' => 0.0, 'amounts' => []];
        $vals[$k]['rows']++;
        $a = $amtCol >= 0 ? jcImpMoney((string)($r['c'][$amtCol] ?? '')) : null;
        if (is_float($a) && $a > 0) { $vals[$k]['total'] += $a; $vals[$k]['amounts'][(string)$a] = ($vals[$k]['amounts'][(string)$a] ?? 0) + 1; }
    }
    uasort($vals, fn($a, $b) => $b['rows'] <=> $a['rows'] ?: strcmp($a['value'], $b['value']));
    $out = [];
    foreach ($vals as $v) {
        arsort($v['amounts']);
        $v['guess'] = jcImportSaleGuess($v['value'], array_map('floatval', array_keys($v['amounts'])), $ctx);
        $v['total'] = round($v['total'], 2);
        unset($v['amounts']);
        $out[] = $v;
    }
    return $out;
}

/**
 * First guess of what a Transaction value is (the BA can change it): a PT package ("PT 12 sessions",
 * a PT price), an other sale (walk-in, fees, locker…), or a membership plan (its name, or its price).
 * $amounts = the amounts seen with it, most common first.
 */
function jcImportSaleGuess(string $value, array $amounts, array $ctx): array {
    $v = mb_strtolower(trim($value));
    $out = ['kind' => 'other', 'plan_id' => null, 'package_id' => null, 'sessions' => null, 'label' => jcImpName($value)];
    $common = $amounts[0] ?? null;
    if (preg_match('/\b(walk[\s-]?in|day pass|daily|guest|locker|towel|water|drinks?|supplements?|protein|merch|shirt|t-shirt|tumbler|joining|registration|access card|rfid|id card|key ?card|fee)\b/u', $v)) {
        return $out;
    }
    $pt = preg_match('/\b(pt|p\.t\.|personal|sessions?|coach(ing)?|trainer)\b/u', $v);
    $packages = jcPtPackagesOnSale(true);
    if ($pt) {
        $out['kind'] = 'pt';
        if (preg_match('/(\d{1,3})\s*(sessions?|sess|x)?/u', $v, $m) && (int)$m[1] > 0) {
            foreach ($packages as $p) if ($p['sessions'] === (int)$m[1]) { $out['package_id'] = $p['package_id']; return $out; }
            $out['sessions'] = (int)$m[1];   // a session count no package has: kept as that many sessions
            return $out;
        }
        if ($common !== null) foreach ($packages as $p) if (abs($p['price'] - $common) < 0.5) { $out['package_id'] = $p['package_id']; return $out; }
        if ($packages) $out['package_id'] = $packages[0]['package_id'];
        return $out;
    }
    // a plan: by name (a close spelling counts), else by price
    $cands = [];
    foreach ($ctx['plans'] as $id => $p) $cands[$id] = [html_entity_decode($p['plan_name'], ENT_QUOTES, 'UTF-8')];
    [$id] = jcImpMatch($value, $cands);
    if ($id) return ['kind' => 'plan', 'plan_id' => (int)$id] + $out;
    $months = preg_match('/(\d{1,2})\s*(\+\s*\d\s*)?(months?|mos?\.?|mo)\b/u', $v, $m) ? (int)$m[1] : null;
    $isMember = preg_match('/\b(member(ship)?|monthly|renew(al)?|contract|paid in full|pif|annual|yearly|quarterly|plan)\b/u', $v);
    if ($common !== null || $isMember) {
        $best = null;
        foreach ($ctx['plans'] as $pid => $p) {
            if (!(int)$p['is_active']) continue;
            $score = 0;
            if ($common !== null && abs((float)$p['price'] - $common) < 0.5) $score += 2;
            if ($months && (int)$p['duration_months'] === $months) $score += 1;
            $name = mb_strtolower(html_entity_decode($p['plan_name'], ENT_QUOTES, 'UTF-8'));
            if ($isMember && strpos($v, 'monthly') !== false && strpos($name, 'monthly') !== false) $score += 1;
            if ($score > 0 && (!$best || $score > $best[0])) $best = [$score, (int)$pid];
        }
        if ($best) return ['kind' => 'plan', 'plan_id' => $best[1]] + $out;
        if ($isMember) {   // a membership word but no price match: the first plan on sale, for the BA to check
            foreach ($ctx['plans'] as $pid => $p) if ((int)$p['is_active']) return ['kind' => 'plan', 'plan_id' => (int)$pid] + $out;
        }
    }
    return $out;
}

/** Cleans the posted transaction matches ([key => mapping]) against the catalog. */
function jcImportSaleMap(array $raw, array $ctx): array {
    $packages = [];
    foreach (jcPtPackagesOnSale(true) as $p) $packages[$p['package_id']] = $p;
    $out = [];
    foreach ($raw as $k => $m) {
        if (!is_array($m)) continue;
        $key = jcImportNorm((string)$k);
        $kind = isset(JC_IMPORT_SALE_KINDS[$m['kind'] ?? '']) ? $m['kind'] : 'other';
        $x = ['kind' => $kind, 'plan_id' => null, 'package_id' => null, 'sessions' => null, 'label' => null];
        if ($kind === 'plan') {
            $pid = (int)($m['plan_id'] ?? 0);
            if (!isset($ctx['plans'][$pid])) continue;   // no plan chosen: the row asks for one
            $x['plan_id'] = $pid;
        } elseif ($kind === 'pt') {
            $pk = (int)($m['package_id'] ?? 0);
            $n  = (int)($m['sessions'] ?? 0);
            if (isset($packages[$pk])) $x['package_id'] = $pk;
            elseif ($n >= 1 && $n <= 999) $x['sessions'] = $n;
            else continue;
        } elseif ($kind === 'other') {
            $x['label'] = mb_substr(trim(strip_tags((string)($m['label'] ?? ''))), 0, 120) ?: null;
        }
        $out[$key] = $x;
    }
    return $out;
}

/** Staff of the branch (and Project Managers) by name, for the Sale person column: [user_id => [names]]. */
function jcImportSaleStaff(array &$ctx): array {
    if (isset($ctx['saleStaff'])) return $ctx['saleStaff'];
    $rows = Database::getInstance()->query("SELECT u.user_id, u.first_name, u.last_name, u.username, r.role_name FROM users u JOIN roles r ON r.role_id = u.role_id
                                            WHERE (r.role_name = 'brand_ambassador' AND u.branch_id = :b) OR r.role_name = 'project_manager'")
                                       ->bind(':b', (int)$ctx['branch_id'])->resultSet();
    $out = [];
    foreach ($rows as $u) {
        $f = html_entity_decode((string)$u['first_name'], ENT_QUOTES, 'UTF-8'); $l = html_entity_decode((string)$u['last_name'], ENT_QUOTES, 'UTF-8');
        $out[(int)$u['user_id']] = array_values(array_filter([trim($f . ' ' . $l), $l . ', ' . $f, (string)$u['username']]));
    }
    return $ctx['saleStaff'] = $out;
}

/** Members of the branch by name key (for the sales rows): [key => [member_id…]] + close-match candidates. */
function jcImportSaleMemberNames(array &$ctx): array {
    if (isset($ctx['saleNames'])) return $ctx['saleNames'];
    jcImportMemberIndex($ctx);
    $keys = []; $cands = [];
    foreach ($ctx['m']['rows'] as $id => $r) {
        if ((int)$r['branch_id'] !== (int)$ctx['branch_id']) continue;
        $f = html_entity_decode((string)$r['first_name'], ENT_QUOTES, 'UTF-8'); $l = html_entity_decode((string)$r['last_name'], ENT_QUOTES, 'UTF-8');
        $keys[jcImportSaleNameKey($f, $l)][] = (int)$id;
        $cands[(int)$id] = [trim($f . ' ' . $l)];
    }
    return $ctx['saleNames'] = ['keys' => $keys, 'cands' => $cands];
}

/**
 * Before the rows are checked: each person's first sale date in the file (a new member's join
 * date), and who buys a plan or PT somewhere in the file (their other sales link to that member).
 */
function jcImportSalesPrepass(array $rows, array $map, array $opts, array &$ctx): void {
    $first = []; $buys = [];
    foreach ($rows as $r) {
        $d = [];
        foreach ($map as $col => $key) if ($key !== '' && $key !== null) $d[$key] = trim((string)($r['c'][$col] ?? ''));
        [$f, $l] = jcImportSaleName($d);
        if ($f === '' || $l === '') continue;
        $k = jcImportSaleNameKey($f, $l);
        $kind = $opts['txmap'][jcImportNorm((string)($d['transaction'] ?? ''))]['kind'] ?? null;
        if ($kind === 'skip') continue;
        if ($kind === 'plan' || $kind === 'pt') $buys[$k] = true;
        [$date] = jcImportSaleDate($d, $ctx['today']);
        if ($date && (!isset($first[$k]) || $date < $first[$k])) $first[$k] = $date;
    }
    $ctx['saleJoin'] = $first;
    $ctx['saleBuys'] = $buys;
}

/** The template's example row (its AR/SI number and name). */
function jcImportIsSaleExampleRow(array $d): bool {
    if (strcasecmp(trim((string)($d['receipt_number'] ?? '')), JC_IMPORT_EXAMPLE_RECEIPT) !== 0) return false;
    [$f, $l] = jcImportSaleName($d);
    return jcImportSaleNameKey($f, $l) === jcImportSaleNameKey('Juan', 'Dela Cruz');
}

/**
 * One sales row. $opts['txmap'] = the transaction matches (jcImportSaleMap), $opts['pt_days'] = how a
 * PT package's status is decided (JC_IMPORT_PT_DAYS). Nothing is written.
 */
function jcImportCheckSale(array $d, array &$r, array &$ctx, array &$seen, array $opts): void {
    $err = function ($m) use (&$r) { $r['errors'][] = $m; };
    $warn = function ($m) use (&$r) { $r['warnings'][] = $m; };
    $info = function ($m) use (&$r) { $r['notes'][] = $m; };   // an expected outcome, not a problem to check
    $db = Database::getInstance();
    if (jcImportIsSaleExampleRow($d)) { $err('This is the example row from the template — delete it before importing.'); return; }

    // What was sold: the match chosen for this Transaction value
    $tx = trim((string)($d['transaction'] ?? ''));
    $sale = null;
    if ($tx === '') $err('Transaction is missing.');
    else {
        $sale = $opts['txmap'][jcImportNorm($tx)] ?? null;
        if (!$sale) $err('Choose what "' . $tx . '" is in "Match transaction types" (a plan, a PT package or an other sale).');
    }
    if ($sale && $sale['kind'] === 'skip') {
        $r['action'] = 'skip';
        $info('Not imported — "' . $tx . '" is set to Don’t import.');
        [$sd] = jcImportSaleDate($d, $ctx['today']);
        $sa = jcImpMoney((string)($d['amount'] ?? ''));
        $r['show'] = ['date' => $sd ? date('M j, Y', strtotime($sd)) : ($d['sale_date'] ?? ''), 'name' => trim(implode(' ', jcImportSaleName($d))), 'what' => $tx . ' · not imported',
                      'amount' => is_float($sa) ? '₱' . number_format($sa, 2) : ($d['amount'] ?? ''), 'method' => $d['payment_method'] ?? '', 'receipt' => $d['receipt_number'] ?? ''];
        $r['data'] = ['kind' => 'skip'];
        return;
    }
    $kind = $sale['kind'] ?? null;

    [$date, $dErr, $dWarn] = jcImportSaleDate($d, $ctx['today']);
    if ($dErr) $err($dErr);
    if ($dWarn) $warn($dWarn);

    $amount = jcImpMoney((string)($d['amount'] ?? ''));
    if ($amount === null) $err('Amount is missing.');
    elseif ($amount === false) { $err('Amount "' . $d['amount'] . '" isn’t a number.'); $amount = null; }
    elseif ($amount <= 0) { $err('Amount must be more than ₱0.'); $amount = null; }
    elseif ($amount > 1000000) { $err('Amount ' . number_format($amount, 2) . ' looks wrong.'); $amount = null; }

    [$method, $mNote] = jcImpMethod((string)($d['payment_method'] ?? ''));
    if ($method === null) $err('Mode of payment is missing (' . implode(', ', JC_IMPORT_PAY_METHODS) . ').');
    elseif ($method === false) { $err('Mode of payment "' . $d['payment_method'] . '" isn’t supported — use ' . implode(', ', JC_IMPORT_PAY_METHODS) . '.'); $method = null; }
    elseif ($mNote) $warn($mNote);

    // Who: a member of this branch with that name, or a new member (walk-in / other sales stay walk-ins)
    [$first, $last] = jcImportSaleName($d);
    $member = null; $newKey = null; $payer = null;
    if ($first === '' || $last === '') $err('A first and a last name are both needed.');
    elseif (mb_strlen($first) > 50 || mb_strlen($last) > 50) $err('First and last name: 50 characters each at most.');
    else {
        $names = jcImportSaleMemberNames($ctx);
        $key = jcImportSaleNameKey($first, $last);
        $ids = $names['keys'][$key] ?? [];
        if (count($ids) > 1) {
            $err('More than one member of your branch is named ' . $first . ' ' . $last . ', so this row can’t tell which one. Import it with the Payments type and the member code.');
        } elseif (count($ids) === 1) {
            $member = $ctx['m']['rows'][$ids[0]];
        } else {
            // the same name split another way ("Juan Carlos | Dela Cruz"), or a close spelling
            [$cid, $how] = jcImpMatch($first . ' ' . $last, $names['cands']);
            if ($cid) {
                $member = $ctx['m']['rows'][$cid];
                if ($how === 'close') $warn('"' . $first . ' ' . $last . '" read as ' . jcImportMemberLabel($member) . ' (a close spelling) — if it’s someone else, correct the name in the file.');
            } elseif ($kind === 'other' && empty($ctx['saleBuys'][$key])) {
                $payer = $first . ' ' . $last;
                $info('No member named ' . $payer . ' — saved as a walk-in sale.');
            } elseif ($kind) {
                $newKey = $key;
                $info('New member: ' . $first . ' ' . $last . ' isn’t in the system yet, so they’re added (once, however many rows they have) and get a login slip.');
            }
        }
    }
    if ($member && !(int)$member['is_migrated'] && $kind === 'plan') $warn('This member registered in the app — the sale is saved as history; their membership dates don’t change.');

    // AR/SI number: unique (the same file uploaded twice is caught here)
    $rcpt = trim((string)($d['receipt_number'] ?? ''));
    if (mb_strlen($rcpt) > 50) { $err('AR/SI number can be up to 50 characters.'); $rcpt = ''; }
    if ($rcpt !== '') {
        $rk = 'r:' . mb_strtolower($rcpt);
        if (isset($seen[$rk])) $err('AR/SI ' . $rcpt . ' is also on row ' . $seen[$rk] . '.');
        elseif ($db->query("SELECT 1 FROM payments WHERE receipt_number = :r")->bind(':r', $rcpt)->single()) $err('AR/SI ' . $rcpt . ' is already in the system — this sale was imported before.');
        $seen[$rk] = $seen[$rk] ?? $r['row'];
    } else {
        $info('No AR/SI number — a new receipt number is given.');
    }
    if ($date && $amount && $first !== '' && $last !== '') {   // the same sale twice in the file, or already saved
        $k = 's:' . jcImportSaleNameKey($first, $last) . '|' . $date . '|' . $amount . '|' . jcImportNorm($tx);
        if ($rcpt === '' && isset($seen[$k])) $err('Same name, date, amount and transaction as row ' . $seen[$k] . '.');
        $seen[$k] = $seen[$k] ?? $r['row'];
        if ($rcpt === '') {
            $dup = $member
                ? $db->query("SELECT receipt_number FROM payments WHERE member_id = :m AND payment_date = :d AND amount = :a AND payment_status IN ('Completed','Refunded','Pending') LIMIT 1")
                     ->bind(':m', (int)$member['member_id'])->bind(':d', $date)->bind(':a', $amount)->single()
                : ($payer ? $db->query("SELECT receipt_number FROM payments WHERE member_id IS NULL AND payer_name = :n AND payment_date = :d AND amount = :a LIMIT 1")
                               ->bind(':n', sanitize($payer))->bind(':d', $date)->bind(':a', $amount)->single() : null);
            if ($dup) $err('A ₱' . number_format($amount, 2) . ' payment on ' . date('M j, Y', strtotime($date)) . ' is already recorded for ' . ($member ? jcImportMemberLabel($member) : $payer) . ' (receipt ' . $dup['receipt_number'] . ').');
        }
    }

    // Sale person: a staff account of the branch, else kept in the notes
    $soldBy = trim((string)($d['sale_person'] ?? ''));
    $processedBy = null;
    if ($soldBy !== '') {
        [$sid] = jcImpMatch($soldBy, jcImportSaleStaff($ctx));
        if ($sid) $processedBy = (int)$sid;
        else $warn('Sale person "' . $soldBy . '" isn’t a staff account here — kept in the payment\'s notes.');
    }
    $notes = trim(implode(' · ', array_filter([trim((string)($d['remarks'] ?? '')), $soldBy !== '' && !$processedBy ? 'Sold by ' . $soldBy : ''])));

    // What was sold, in detail
    $planId = null; $ps = null; $pe = null; $pkg = null; $sessions = null; $pkgName = null; $trainerId = null; $ptStatus = null; $expires = null; $validity = null; $label = null; $what = $tx;
    if ($kind === 'plan' && $sale) {
        $plan = $ctx['plans'][$sale['plan_id']];
        $planId = (int)$plan['plan_id'];
        $planName = html_entity_decode($plan['plan_name'], ENT_QUOTES, 'UTF-8');
        $what = $planName;
        if ($date) { $ps = $date; $pe = membershipExtendedEnd(null, $date, max(1, (int)$plan['duration_months'])); }
        if ($amount && abs((float)$plan['price'] - $amount) > 0.009) $warn('Amount ₱' . number_format($amount, 2) . ' differs from today’s ' . $planName . ' price (₱' . number_format((float)$plan['price'], 2) . ') — fine for an old or promo sale.');
    } elseif ($kind === 'pt' && $sale) {
        if ($sale['package_id']) {
            $pkg = jcPtPackage((int)$sale['package_id'], true);
            $sessions = $pkg['sessions']; $pkgName = $pkg['name'];
            if ($amount && $pkg['price'] > 0) {   // a whole number of months of the package (₱23,200 = 12 sessions × 2)
                $k = (int)round($amount / $pkg['price']);
                if ($k >= 2 && $k <= JC_PT_MAX_MONTHS && abs($amount - $k * $pkg['price']) < 1) { $sessions = $pkg['sessions'] * $k; $pkgName = $pkg['name'] . ' × ' . $k . ' months'; }
            }
        } else {
            $sessions = (int)$sale['sessions']; $pkgName = jcPtSessionsText($sessions);
        }
        $what = 'PT · ' . jcPtSessionsText((int)$sessions);
        $t = trim((string)($d['pt_name'] ?? ''));
        if ($t === '') {
            $warn('No PT name — the package is saved without a trainer.');
        } else {
            $tv = trim(preg_replace('/^(coach|trainer|sir|ma\'?am|maam|mr\.?|ms\.?|mrs\.?)\s+/i', '', $t));
            $cands = [];
            foreach ($ctx['trainers'] as $id => $tr) if ((int)$tr['branch_id'] === (int)$ctx['branch_id']) $cands[$id] = [$tr['trainer_code'], $tr['email'], $tr['name']];
            [$tid, $how] = jcImpMatch($tv, $cands);
            if (!$tid) {   // a first name alone, when only one trainer of the branch has it
                $hits = array_keys(array_filter($ctx['trainers'], fn($tr) => (int)$tr['branch_id'] === (int)$ctx['branch_id']
                    && jcImportNorm(html_entity_decode($tr['first_name'], ENT_QUOTES, 'UTF-8')) === jcImportNorm($tv)));
                if (count($hits) === 1) { $tid = $hits[0]; $how = 'close'; }
            }
            if (!$tid) $warn('PT name "' . $t . '" isn’t a trainer of your branch — the package is saved without a trainer.');
            else {
                $trainerId = (int)$tid;
                $tr = $ctx['trainers'][$tid];
                $what .= ' · ' . $tr['name'];
                if ($how === 'close') $warn('PT name "' . $t . '" read as ' . $tr['name'] . '.');
                if (!(int)$tr['is_active'] || !(int)$tr['user_active']) $warn($tr['name'] . ' is no longer an active trainer — kept for the record.');
            }
        }
        // still running, or used up (the option under "Match transaction types")
        $days = (int)($opts['pt_days'] ?? 60);
        $active = $date && ($days === -1 || ($days > 0 && $date >= date('Y-m-d', strtotime($ctx['today'] . ' -' . $days . ' days'))));
        $validity = $pkg && $pkg['validity_days'] ? (int)$pkg['validity_days'] * max(1, (int)round($sessions / max(1, $pkg['sessions']))) : null;
        if ($active && $validity && $date && date('Y-m-d', strtotime($date . ' +' . $validity . ' days')) < $ctx['today']) {
            $ptStatus = 'Expired'; $expires = date('Y-m-d', strtotime($date . ' +' . $validity . ' days'));
            $warn('PT package expired on ' . date('M j, Y', strtotime($expires)) . ' (use within ' . $validity . ' days) — saved as history.');
        } elseif ($active) {
            $ptStatus = 'Active'; $expires = $validity && $date ? date('Y-m-d', strtotime($date . ' +' . $validity . ' days')) : null;
            // an existing member with another trainer keeps them (changing trainers cancels their booked sessions)
            $cur = $member ? (int)$member['primary_trainer_id'] : 0;
            $keeps = $trainerId && $cur && $cur !== $trainerId;
            $info('PT package starts active: ' . jcPtSessionsText((int)$sessions) . ' to use' . ($trainerId ? ' with ' . $ctx['trainers'][$trainerId]['name']
                . ($keeps ? '' : ($cur === $trainerId ? ' (already their trainer)' : ' (they become the member’s trainer)')) : '') . '.');
            if ($keeps) {
                $warn('They already have a trainer, ' . ($ctx['trainers'][$cur]['name'] ?? 'someone else') . ', who stays — the package is saved with '
                    . $ctx['trainers'][$trainerId]['name'] . '. Reassign from Members if ' . html_entity_decode($ctx['trainers'][$trainerId]['first_name'], ENT_QUOTES, 'UTF-8') . ' coaches them now.');
            }
        } else {
            $ptStatus = 'Completed';
        }
    } elseif ($kind === 'other' && $sale) {
        $label = $sale['label'] ?: jcImpName($tx);
        $what = $label . ' (other sale)';
    }

    $r['data'] = ['kind' => $kind, 'member_id' => $member ? (int)$member['member_id'] : null, 'new_key' => $newKey, 'first' => $first, 'last' => $last,
                  'join_date' => $newKey ? ($ctx['saleJoin'][$newKey] ?? $date) : null, 'payer' => $payer,
                  'date' => $date, 'amount' => $amount, 'method' => $method, 'receipt' => $rcpt !== '' ? $rcpt : null, 'notes' => $notes !== '' ? $notes : null,
                  'processed_by' => $processedBy, 'plan_id' => $planId, 'period_start' => $ps, 'period_end' => $pe,
                  'package_id' => $pkg ? (int)$pkg['package_id'] : null, 'sessions' => $sessions, 'package_name' => $pkgName, 'trainer_id' => $trainerId,
                  'pt_status' => $ptStatus, 'expires_on' => $expires, 'validity_days' => $validity, 'label' => $label];
    $r['show'] = ['date' => $date ? date('M j, Y', strtotime($date)) : ($d['sale_date'] ?? ''),
                  'name' => $member ? jcImportMemberLabel($member) : trim($first . ' ' . $last) . ($newKey ? ' (new member)' : ($payer ? ' (walk-in)' : '')),
                  'what' => $what, 'amount' => $amount ? '₱' . number_format($amount, 2) : ($d['amount'] ?? ''),
                  'method' => $method ?: ($d['payment_method'] ?? ''), 'receipt' => $rcpt !== '' ? $rcpt : 'New number'];
    if (!$r['errors']) $r['action'] = 'insert';
}

/** Preview table columns per type: key => label (keys of a result's 'show'). */
function jcImportPreviewColumns(string $type): array {
    switch ($type) {
        case 'members':     return ['name' => 'Name', 'email' => 'Email', 'phone' => 'Mobile', 'join' => 'Joined', 'plan' => 'Plan', 'parq' => 'Health'];
        case 'payments':    return ['member' => 'Member', 'date' => 'Paid on', 'amount' => 'Amount', 'plan' => 'Plan', 'period' => 'Period', 'method' => 'Method'];
        case 'attendance':  return ['member' => 'Member', 'date' => 'Date', 'in' => 'Time in', 'out' => 'Time out'];
        case 'assignments': return ['member' => 'Member', 'trainer' => 'Trainer', 'since' => 'Since'];
        case 'sales':       return ['date' => 'Date', 'name' => 'Name', 'what' => 'Sold', 'amount' => 'Amount', 'method' => 'Paid by', 'receipt' => 'AR/SI no.'];
    }
    return [];
}

// ─────────────────────────────────────────────────────────────
// Templates (.xlsx with a Data + an Instructions sheet, or .csv)
// ─────────────────────────────────────────────────────────────

/** jcImportFields() with the {branch}/{plan}/{trainer} examples filled in from this branch (the upload screen, templates). */
function jcImportFieldsFilled(string $type, array $ctx): array {
    $plan = '';
    foreach ($ctx['plans'] as $p) if ((int)$p['is_active'] === 1 && !jcIsSpecialOfferPlan((int)$p['plan_id'])) { $plan = html_entity_decode($p['plan_name'], ENT_QUOTES, 'UTF-8'); break; }
    $trainer = '';
    foreach ($ctx['trainers'] as $t) if ((int)$t['branch_id'] === (int)$ctx['branch_id'] && (int)$t['is_active'] === 1) { $trainer = $t['name']; break; }
    $fill = ['{branch}' => html_entity_decode((string)$ctx['branch']['branch_name'], ENT_QUOTES, 'UTF-8'), '{plan}' => $plan, '{trainer}' => $trainer];
    $out = [];
    foreach (jcImportFields($type) as $k => $f) {
        $f['example'] = strtr((string)$f['example'], $fill);
        $f['format'] = strtr((string)$f['format'], $fill);
        $out[$k] = $f;
    }
    return $out;
}

/** Template columns: [field key => def], examples filled in (jcImportFieldsFilled), without the upload-only ones. */
function jcImportTemplateFields(string $type, array $ctx): array {
    $out = array_filter(jcImportFieldsFilled($type, $ctx), fn($f) => ($f['template'] ?? true) !== false);
    if ($type !== 'members' && isset($out['member_name'])) $out['member_name']['example'] = 'Juan Dela Cruz';
    return $out;
}

/** Accepted values listed at the bottom of the Instructions sheet. */
function jcImportTemplateLists(string $type, array $ctx): array {
    $lists = [];
    $plans = array_map(fn($p) => html_entity_decode($p['plan_name'], ENT_QUOTES, 'UTF-8') . ' — ₱' . number_format((float)$p['price'], 2) . ' / ' . (int)$p['duration_months'] . ' mo' . ($p['premium'] ? ' · older plan (includes a trainer)' : ''),
                       array_filter($ctx['plans'], fn($p) => (int)$p['is_active'] === 1));
    if (in_array($type, ['members', 'payments', 'sales'], true)) $lists['Plans'] = array_values($plans);
    if (in_array($type, ['members', 'attendance'], true)) $lists['Branch'] = [html_entity_decode((string)$ctx['branch']['branch_name'], ENT_QUOTES, 'UTF-8') . ' (' . $ctx['branch']['branch_code'] . ') — or leave blank'];
    if ($type === 'sales') {
        $lists['PT packages'] = array_values(array_map(fn($p) => $p['name'] . ' — ₱' . number_format($p['price'], 2), jcPtPackagesOnSale()));
        $lists['Other sales (examples)'] = ['Walk-in / day pass', 'Joining or membership fee', 'Locker, towel, drinks — kept under their own name'];
    }
    if (in_array($type, ['payments', 'sales'], true)) $lists['Payment methods'] = JC_IMPORT_PAY_METHODS;
    if (in_array($type, ['assignments', 'sales'], true)) {
        $lists['Trainers'] = array_values(array_map(fn($t) => $t['name'] . ' — ' . $t['trainer_code'], array_filter($ctx['trainers'], fn($t) => (int)$t['branch_id'] === (int)$ctx['branch_id'] && (int)$t['is_active'] === 1)));
    }
    if ($type === 'members') {
        $lists['Relationship'] = jcRegistrationOptions()['relationship'];
        $lists['Gender'] = JC_IMPORT_GENDERS;
        $lists['How did you find us?'] = JC_ACQUISITION_SOURCES;
    }
    return $lists;
}

function jcImportTemplateNotes(string $type): array {
    $common = [
        'Keep the header row (row 1). One row per ' . jcImportTypes()[$type]['noun'] . '. Column order doesn’t matter, and you can rename columns — you match them on the upload screen.',
        'Delete the example row (row 2) before you import.',
        'Dates: MM/DD/YYYY, YYYY-MM-DD, "Jan 15, 2024" or a normal Excel date. Mobile numbers: 09XXXXXXXXX (+63 is fine).',
    ];
    $byType = [
        'members' => ['Required: a name (First + Last, or one Full name column) and the Join date. Everything else is optional.',
                      'A member who is already in the system (same member code, email, or mobile + last name) is skipped or updated — you choose when you upload.',
                      'Don’t include a status column: each member’s status is worked out from the payments you import next.'],
        'payments' => ['Import members first. Each row is found by Member code (the app’s or your old one), else email, else mobile number.',
                       'Required: payment date, amount, payment method and a plan (or a member who already has one).',
                       'Old prices are fine. Cash payments are kept as recorded — new payments in the app stay cashless.'],
        'attendance' => ['Import members first. Each row is found by Member code, else email, else mobile number.',
                         'One row per visit: the date and time in (time out is optional). Only your branch’s check-ins.'],
        'assignments' => ['Import members and payments first. Only members with personal training (a PT package, or an older plan with a trainer) can have a trainer.',
                          'One row per member: the trainer’s name, trainer code or email (active trainers of your branch).'],
        'sales' => ['This file works on its own — no need to import members first. Each name is matched to a member of your branch; a name that isn’t found becomes a new member (once, however many rows they have) with a login slip. Walk-ins and other sales by someone not in the system stay walk-ins.',
                    'Required: Date, a name, Transaction, Mode of payment and Amount. The Date can be a day number (15) when the Month column has the month (October 2026).',
                    'On the upload screen you match each different Transaction to a membership plan, a PT package, an other sale (walk-in, fees…) or Don’t import.',
                    'AR/SI numbers must be unique: a sale whose number is already in the system is refused, so the same file can’t be imported twice.'],
    ];
    return array_merge($common, $byType[$type] ?? []);
}

/** Builds a template. Returns ['name', 'mime', 'body']. */
function jcImportTemplate(string $type, string $format, array $ctx): array {
    $fields = jcImportTemplateFields($type, $ctx);
    $label = jcImportTypes()[$type]['label'];
    $base = 'JC-Fitness-Import-' . str_replace(' ', '-', $label) . '-Template';
    $req = fn($f) => $f['req'] === true ? 'Required' : ($f['req'] === 'name' ? 'Required (name)' : ($f['req'] === 'member' ? 'One of code / email / mobile' : 'Optional'));
    if ($format === 'csv') {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_map(fn($f) => $f['label'], array_values($fields)));
        fputcsv($out, array_map(fn($f) => $f['example'], array_values($fields)));
        fputcsv($out, []);
        fputcsv($out, ['# COLUMN GUIDE — rows that start with # are ignored when you upload this file']);
        foreach (jcImportTemplateNotes($type) as $n) fputcsv($out, ['# ' . $n]);
        fputcsv($out, ['# Column', 'Required?', 'What to enter', 'Accepted formats / values', 'Example']);
        foreach ($fields as $f) fputcsv($out, ['# ' . $f['label'], $req($f), $f['help'], $f['format'], $f['example']]);
        foreach (jcImportTemplateLists($type, $ctx) as $title => $vals) fputcsv($out, ['# ' . $title . ': ' . implode(' | ', $vals)]);
        rewind($out);
        $body = "\xEF\xBB\xBF" . stream_get_contents($out);
        fclose($out);
        return ['name' => $base . '.csv', 'mime' => 'text/csv; charset=utf-8', 'body' => $body];
    }

    $x = new JcXlsx(['title' => 'JC Fitness — ' . $label . ' import template']);
    $head = ['b' => 1, 'color' => 'FFFFFF', 'fill' => 'DC3545', 'border' => ['b' => 'thin:B02A37'], 'v' => 'center'];
    $sh = $x->sheet('Data', ['tab' => 'DC3545']);
    $col = 1;
    foreach ($fields as $f) {
        $sh->set(1, $col, $f['label'], $head);
        $sh->set(2, $col, (string)$f['example'], ['color' => '6C757D', 'i' => 1]);
        $sh->width($col, max(12, min(40, mb_strlen($f['label']) + 4, mb_strlen((string)$f['example']) + 3)));
        $col++;
    }
    $sh->height(1, 22)->freeze(2, 1);

    $ins = $x->sheet('Instructions', ['tab' => '6C757D']);
    $ins->set(1, 1, 'JC Fitness — ' . $label . ' import template', ['b' => 1, 'sz' => 14]);
    $r = 3;
    foreach (jcImportTemplateNotes($type) as $n) { $ins->set($r, 1, '• ' . $n, ['wrap' => 1, 'v' => 'top']); $ins->merge($r, 1, $r, 5); $ins->height($r, 30); $r++; }
    $r++;
    $ins->row($r, 1, ['Column', 'Required?', 'What to enter', 'Accepted formats / values', 'Example'], ['b' => 1, 'fill' => 'F3F4F6', 'border' => ['b' => 'thin:D1D5DB']]);
    $r++;
    foreach ($fields as $f) {
        $isReq = $f['req'] !== false;
        $ins->row($r, 1, [$f['label'], $req($f), $f['help'], $f['format'], (string)$f['example']],
                  [['b' => 1, 'v' => 'top'], $isReq ? ['b' => 1, 'color' => 'B02A37', 'v' => 'top'] : ['color' => '6C757D', 'v' => 'top'],
                   ['wrap' => 1, 'v' => 'top'], ['wrap' => 1, 'v' => 'top'], ['color' => '6C757D', 'v' => 'top', 'wrap' => 1]]);
        $r++;
    }
    $r++;
    foreach (jcImportTemplateLists($type, $ctx) as $title => $vals) {
        $ins->set($r, 1, $title, ['b' => 1, 'v' => 'top']);
        $ins->set($r, 2, implode("\n", $vals), ['wrap' => 1, 'v' => 'top']);
        $ins->merge($r, 2, $r, 5);
        $ins->height($r, max(15, 15 * count($vals)));
        $r++;
    }
    $ins->widths([30, 22, 48, 42, 26])->freeze(1, 1);
    return ['name' => $base . '.xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'body' => $x->build()];
}

// ─────────────────────────────────────────────────────────────
// Error-row files (fix and re-upload)
// ─────────────────────────────────────────────────────────────

/** Formula-injection guard for exported cells: =, +, -, @, tab, CR at the start get a leading apostrophe. */
function jcImportCsvSafe($v): string {
    $s = (string)$v;
    return preg_match("/^[=+\\-@\t\r]/", $s) ? "'" . $s : $s;
}

/**
 * The file's own columns for the given rows + an "Import problems" column, so the
 * fixed file can be uploaded again with the same mapping.
 * $rows: [['n' => row no, 'c' => cells, 'msg' => text], …]. Returns ['name', 'mime', 'body'].
 */
function jcImportRowsFile(array $headers, array $rows, string $format, string $baseName): array {
    $head = array_merge($headers, ['Import problems']);
    if ($format === 'csv') {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_map('jcImportCsvSafe', $head));
        foreach ($rows as $row) {
            $cells = [];
            foreach ($headers as $i => $h) $cells[] = jcImportCsvSafe($row['c'][$i] ?? '');
            $cells[] = jcImportCsvSafe('Row ' . $row['n'] . ': ' . $row['msg']);
            fputcsv($out, $cells);
        }
        rewind($out);
        $body = "\xEF\xBB\xBF" . stream_get_contents($out);
        fclose($out);
        return ['name' => $baseName . '.csv', 'mime' => 'text/csv; charset=utf-8', 'body' => $body];
    }
    $x = new JcXlsx(['title' => 'Rows to fix']);
    $sh = $x->sheet('Rows to fix', ['tab' => 'DC3545']);
    $sh->row(1, 1, array_map('jcImportCsvSafe', $head), ['b' => 1, 'fill' => 'F3F4F6', 'border' => ['b' => 'thin:D1D5DB']]);
    $r = 2;
    foreach ($rows as $row) {
        foreach ($headers as $i => $h) $sh->set($r, $i + 1, jcImportCsvSafe($row['c'][$i] ?? ''));
        $sh->set($r, count($headers) + 1, jcImportCsvSafe('Row ' . $row['n'] . ': ' . $row['msg']), ['color' => 'B02A37', 'wrap' => 1, 'v' => 'top']);
        $r++;
    }
    foreach ($headers as $i => $h) $sh->width($i + 1, max(10, min(32, mb_strlen($h) + 4)));
    $sh->width(count($headers) + 1, 70)->freeze(2, 1);
    return ['name' => $baseName . '.xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'body' => $x->build()];
}

/** Sends a built file as a download. */
function jcImportSendFile(array $f): void {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: ' . $f['mime']);
    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $f['name']) . '"');
    header('Content-Length: ' . strlen($f['body']));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $f['body'];
}
