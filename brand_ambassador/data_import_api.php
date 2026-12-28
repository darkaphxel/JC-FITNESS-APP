<?php
// ============================================
// BRAND AMBASSADOR — DATA IMPORT API (Settings › Data Import / Import History)
// JSON + file downloads for brand_ambassador/settings.php. Brand Ambassadors
// only: anyone else gets 401 / 403 (jcImportRequireBa). Every POST needs the
// session's CSRF token. Engine: includes/data_import.php + data_import_run.php.
//
//   GET  ?action=template&type=&format=xlsx|csv   template download
//   GET  ?action=errors&token=&format=            the checked file's error rows
//   GET  ?action=batch&id=                        batch detail (Import History)
//   GET  ?action=batch_rows&id=&format=           a batch's skipped rows
//   GET  ?action=slips&batch=&format=csv|print    login slips (this session only)
//   POST action=upload (file, type) · validate (token, map, existing; sales: txmap, pt_days) · start · chunk · finish · cancel (token)
//   POST action=values (token, col, amount_col)   sales records: the Transaction column's different values + first guesses
//   POST action=undo (batch_id) · reset_login (member_id)
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/data_import_run.php';

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');
$isDownload = in_array($action, ['template', 'errors', 'batch_rows', 'slips'], true);
[$uid, $branchId] = jcImportRequireBa(!$isDownload || $action === '');

$db = Database::getInstance();
$json = function (array $data, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$fail = fn(string $msg, int $code = 400, array $extra = []) => $json(['success' => false, 'message' => $msg] + $extra, $code);
$denyFile = function (string $msg, int $code = 404) {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
};

if (!jcImportSchemaReady(true)) {
    $isDownload ? $denyFile('Data import is not set up on this database yet (migrations/2026_10_data_import.sql).', 503)
                : $fail('Data import is not set up on this database yet (migrations/2026_10_data_import.sql).', 503);
}

$type = (string)($_GET['type'] ?? $_POST['type'] ?? '');
$format = ($_GET['format'] ?? '') === 'csv' ? 'csv' : 'xlsx';

// ─────────────────────────────── downloads (GET) ───────────────────────────────
if ($action === 'template') {
    if (!in_array($type, JC_IMPORT_TYPES, true)) $denyFile('Unknown import type.');
    jcImportSendFile(jcImportTemplate($type, $format, jcImportContext($branchId, $uid)));
    exit;
}

if ($action === 'errors') {
    $work = jcImportWork((string)($_GET['token'] ?? ''), $uid);
    $plan = $work ? jcImportReadJson($work['dir'] . '/plan.json') : null;
    if (!$plan) $denyFile('This upload is no longer available. Upload the file again.');
    $cells = jcImportCellsByRow($work);
    $rows = [];
    foreach ($plan['rows'] as $r) {
        if ($r['status'] !== 'error') continue;
        $rows[] = ['n' => $r['row'], 'c' => $cells[$r['row']] ?? [], 'msg' => implode(' ', $r['errors'])];
    }
    $base = pathinfo((string)$work['meta']['file_name'], PATHINFO_FILENAME);
    jcImportSendFile(jcImportRowsFile($work['meta']['headers'], $rows, $format, preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) . '-rows-to-fix'));
    exit;
}

if ($action === 'batch_rows') {
    $b = jcImportBatch((int)($_GET['id'] ?? 0), $branchId);
    if (!$b) $denyFile('Import not found.');
    $opts = json_decode((string)$b['options'], true) ?: [];
    $rows = [];
    foreach ($db->query("SELECT row_no, message, raw_data FROM import_batch_rows WHERE batch_id = :b AND outcome = 'skipped' ORDER BY row_no")
                ->bind(':b', (int)$b['batch_id'])->resultSet() as $r) {
        $rows[] = ['n' => (int)$r['row_no'], 'c' => json_decode((string)$r['raw_data'], true) ?: [], 'msg' => (string)$r['message']];
    }
    jcImportSendFile(jcImportRowsFile($opts['headers'] ?? [], $rows, $format, 'import-' . (int)$b['batch_id'] . '-skipped-rows'));
    exit;
}

if ($action === 'slips') {
    $bid = (int)($_GET['batch'] ?? 0);
    $b = jcImportBatch($bid, $branchId);
    $slips = $_SESSION['jc_import_slips'][$bid]['rows'] ?? null;
    if (!$b || !$slips) $denyFile('Login slips are only kept until you sign out. Use “New temporary password” on a member in the import’s details instead.');
    if (($_GET['format'] ?? '') === 'print') {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $branchName = html_entity_decode(getBranchName($branchId), ENT_QUOTES, 'UTF-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Login slips — import #' . $bid . '</title><style>'
           . 'body{font-family:Inter,Arial,sans-serif;margin:16px;color:#111}h1{font-size:16px;margin:0 0 4px}p.note{font-size:12px;color:#555;margin:0 0 16px}'
           . '.grid{display:grid;grid-template-columns:repeat(2,1fr);gap:10px}.slip{border:1px dashed #999;border-radius:6px;padding:12px 14px;break-inside:avoid;font-size:12.5px}'
           . '.slip b{font-size:14px}.slip dl{display:grid;grid-template-columns:auto 1fr;gap:3px 10px;margin:8px 0}.slip dt{color:#666}.slip dd{margin:0;font-family:Consolas,monospace;font-size:13px}'
           . '.slip small{color:#555}@media print{button{display:none}body{margin:0}}</style></head><body>'
           . '<button onclick="window.print()" style="float:right;padding:6px 14px">Print</button><h1>JC Fitness — member login slips</h1>'
           . '<p class="note">' . $e($branchName) . ' · import #' . $bid . ' · ' . count($slips) . ' members. Cut along the dashed lines and hand each member their own slip. Passwords are temporary: members must change them when they first sign in.</p><div class="grid">';
        foreach ($slips as $s) {
            echo '<div class="slip"><b>' . $e($s['name']) . '</b> <small>' . $e($s['code']) . '</small><dl>'
               . '<dt>Website</dt><dd>' . $e(APP_URL . '/login.php') . '</dd><dt>Sign-in email</dt><dd>' . $e($s['email']) . '</dd>'
               . '<dt>Temporary password</dt><dd>' . $e($s['password']) . '</dd></dl>'
               . '<small>On first sign-in you’ll set your own password, answer the health questions and sign the membership agreement.</small></div>';
        }
        echo '</div></body></html>';
        exit;
    }
    $out = fopen('php://temp', 'r+');
    fputcsv($out, ['Member code', 'Name', 'Old code', 'Mobile', 'Sign-in email', 'Temporary password', 'Sign in at']);
    foreach ($slips as $s) {
        fputcsv($out, array_map('jcImportCsvSafe', [$s['code'], $s['name'], $s['old_code'] ?? '', $s['phone'] ?? '', $s['email'], $s['password'], APP_URL . '/login.php']));
    }
    rewind($out);
    jcImportSendFile(['name' => 'import-' . $bid . '-login-slips.csv', 'mime' => 'text/csv; charset=utf-8', 'body' => "\xEF\xBB\xBF" . stream_get_contents($out)]);
    exit;
}

if ($action === 'batch') {
    $b = jcImportBatch((int)($_GET['id'] ?? 0), $branchId);
    if (!$b) $fail('Import not found.', 404);
    $id = (int)$b['batch_id'];
    $total = (int)($db->query("SELECT COUNT(*) AS n FROM import_batch_rows WHERE batch_id = :b")->bind(':b', $id)->single()['n'] ?? 0);
    $rows = $db->query("SELECT row_no, outcome, entity_id, member_id, label, message FROM import_batch_rows WHERE batch_id = :b ORDER BY row_no LIMIT 500")
               ->bind(':b', $id)->resultSet();
    $pending = [];
    if (in_array($b['import_type'], ['members', 'sales'], true) && $b['status'] !== 'undone') {   // a sales import adds members too
        $pending = $db->query("SELECT m.member_id, m.member_code, u.first_name, u.last_name, u.email, u.must_change_password
                               FROM members m JOIN users u ON u.user_id = m.user_id
                               WHERE m.import_batch_id = :b AND (m.migration_completed_at IS NULL OR u.must_change_password = 1)
                               ORDER BY m.member_id LIMIT 300")->bind(':b', $id)->resultSet();
        foreach ($pending as &$p) {
            $p['name'] = trim(html_entity_decode($p['first_name'] . ' ' . $p['last_name'], ENT_QUOTES, 'UTF-8'));
            $p['member_code'] = html_entity_decode((string)$p['member_code'], ENT_QUOTES, 'UTF-8');
            unset($p['first_name'], $p['last_name']);
        }
        unset($p);
    }
    $state = jcImportBatchState($b);
    $blockers = jcImportUndoBlockers($b);
    $json(['success' => true,
        'batch' => ['id' => $id, 'type' => $b['import_type'], 'type_label' => jcImportTypes()[$b['import_type']]['label'], 'file' => $b['file_name'],
                    'size' => (int)$b['file_size'], 'state' => $state, 'ran_by' => trim(html_entity_decode((string)$b['ran_by'], ENT_QUOTES, 'UTF-8')),
                    'started' => $b['started_at'], 'finished' => $b['finished_at'], 'undone_at' => $b['undone_at'],
                    'undone_by' => trim(html_entity_decode((string)$b['undone_by_name'], ENT_QUOTES, 'UTF-8')),
                    'total_rows' => (int)$b['total_rows'], 'valid_rows' => (int)$b['valid_rows'], 'warning_rows' => (int)$b['warning_rows'], 'error_rows' => (int)$b['error_rows'],
                    'inserted' => (int)$b['inserted_count'], 'updated' => (int)$b['updated_count'], 'unchanged' => (int)$b['unchanged_count'], 'skipped' => (int)$b['skipped_count'],
                    'error_message' => $b['error_message']],
        'rows' => $rows, 'rows_total' => $total, 'blockers' => $blockers, 'can_undo' => !$blockers,
        'has_slips' => !empty($_SESSION['jc_import_slips'][$id]['rows']), 'pending_logins' => $pending]);
}

// ─────────────────────────────── changes (POST + CSRF) ───────────────────────────────
requirePostWithCsrf();

if ($action === 'upload') {
    if (!in_array($type, JC_IMPORT_TYPES, true)) $fail('Choose what you are importing first.');
    if ($type === 'sales' && !jcImportSalesReady(true)) $fail('Sales records can’t be imported on this database yet (migrations/2026_10_discounts_sales_import.sql). Try again in a few minutes.', 503);
    jcImportPurgeStale($uid);
    $f = $_FILES['file'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $codes = [UPLOAD_ERR_INI_SIZE => 'The file is larger than the server allows.', UPLOAD_ERR_FORM_SIZE => 'The file is too large.',
                  UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Try again.', UPLOAD_ERR_NO_FILE => 'Choose a file to upload.'];
        $fail($codes[$f['error'] ?? UPLOAD_ERR_NO_FILE] ?? 'The upload failed. Try again.');
    }
    if (!is_uploaded_file($f['tmp_name'])) $fail('The upload failed. Try again.');
    if ((int)$f['size'] > JC_IMPORT_MAX_BYTES) $fail('The file is larger than ' . (JC_IMPORT_MAX_BYTES / 1048576) . ' MB. Split it into smaller files.');
    if ((int)$f['size'] === 0) $fail('The file is empty.');
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', (string)$f['name'])));
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['csv', 'xlsx'], true)) {
        $fail($ext === 'xls' ? 'Old .xls workbooks aren’t supported. In Excel, use File › Save As › Excel Workbook (.xlsx) or CSV.' : 'Upload a .xlsx or .csv file.');
    }
    // Check the content, not just the name
    $head = (string)file_get_contents($f['tmp_name'], false, null, 0, 4);
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if ($ext === 'xlsx' && ($head !== "PK\x03\x04" || !in_array($mime, ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/octet-stream'], true))) {
        $fail('This file isn’t a valid Excel .xlsx workbook.');
    }
    if ($ext === 'csv' && !in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'text/x-csv', 'application/vnd.ms-excel', 'text/comma-separated-values', 'application/octet-stream', 'text/x-comma-separated-values'], true)) {
        $fail('This file isn’t a CSV text file.');
    }
    try {
        [$token, $dir] = jcImportNewWork(['owner' => $uid, 'branch_id' => $branchId, 'type' => $type, 'file_name' => mb_substr($name, 0, 200), 'file_size' => (int)$f['size'], 'ext' => $ext]);
        $src = $dir . DIRECTORY_SEPARATOR . 'source.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $src)) throw new RuntimeException('move failed');
        $parsed = jcImportReadFile($src, $ext);
        @unlink($src);   // the parsed rows are all that's kept, and only until the import ends
        if (!$parsed['ok']) { jcImportDeleteWork($dir); $fail($parsed['message']); }
        jcImportWriteJson($dir . '/rows.json', ['headers' => $parsed['headers'], 'rows' => $parsed['rows']]);
        $meta = jcImportReadJson($dir . '/meta.json');
        $meta['headers'] = $parsed['headers'];
        $meta['sheet'] = $parsed['sheet'];
        $meta['total'] = count($parsed['rows']);
        jcImportWriteJson($dir . '/meta.json', $meta);
    } catch (Throwable $e) {
        if (!empty($dir)) jcImportDeleteWork($dir);
        error_log('Data import upload: ' . $e->getMessage());
        $fail('The file could not be saved for checking. Try again.', 500);
    }
    // Up to 3 sample values per column, for the matching screen
    $samples = array_fill(0, count($parsed['headers']), []);
    foreach ($parsed['rows'] as $r) {
        foreach ($r['c'] as $i => $v) if ($v !== '' && count($samples[$i]) < 3 && !in_array($v, $samples[$i], true)) $samples[$i][] = mb_substr($v, 0, 60);
    }
    $fields = [];
    foreach (jcImportFieldsFilled($type, jcImportContext($branchId, $uid)) as $k => $fd) $fields[] = ['key' => $k, 'label' => $fd['label'], 'req' => $fd['req'], 'help' => $fd['help'], 'format' => $fd['format']];
    $json(['success' => true, 'token' => $token, 'file' => $meta['file_name'], 'size' => $meta['file_size'], 'sheet' => $parsed['sheet'],
           'total' => $meta['total'], 'headers' => $parsed['headers'], 'samples' => $samples, 'map' => jcImportAutoMapRows($type, $parsed['headers'], $parsed['rows']), 'fields' => $fields]);
}

$work = null;
if (in_array($action, ['validate', 'values', 'start', 'chunk', 'finish', 'cancel'], true)) {
    $work = jcImportWork((string)($_POST['token'] ?? ''), $uid);
    if (!$work) $fail('This upload is no longer available (uploads are kept for a day). Upload the file again.', 410);
    if ((int)$work['meta']['branch_id'] !== $branchId) $fail('This upload belongs to another branch.', 403);
}

if ($action === 'cancel') {
    if (!empty($work['meta']['batch_id'])) {
        $b = jcImportBatch((int)$work['meta']['batch_id'], $branchId);
        if ($b && $b['status'] === 'running') $fail('The import is running — let it finish, then use Undo if you need to.');
    }
    jcImportDeleteWork($work['dir']);
    $json(['success' => true]);
}

if ($action === 'validate') {
    if (!empty($work['meta']['batch_id'])) $fail('This file was already imported. Upload it again to start over.');
    $type = (string)$work['meta']['type'];
    $headers = $work['meta']['headers'];
    $fields = jcImportFields($type);
    $raw = json_decode((string)($_POST['map'] ?? '[]'), true);
    if (!is_array($raw) || count($raw) !== count($headers)) $fail('The column choices didn’t arrive. Reload the page and try again.');
    $map = [];
    $used = [];
    foreach (array_values($raw) as $i => $k) {
        $k = (string)$k;
        if ($k === '' || !isset($fields[$k])) { $map[$i] = ''; continue; }
        if (isset($used[$k])) $fail('"' . $fields[$k]['label'] . '" is chosen for more than one column.');
        $used[$k] = true;
        $map[$i] = $k;
    }
    $mapErrors = jcImportMappingErrors($type, $map);
    if ($mapErrors) $fail(implode(' ', $mapErrors), 422, ['map_errors' => $mapErrors]);
    $opts = ['existing' => ($_POST['existing'] ?? '') === 'update' ? 'update' : 'skip'];
    @set_time_limit(300);
    $rowsFile = jcImportReadJson($work['dir'] . '/rows.json');
    $ctx = jcImportContext($branchId, $uid);
    if ($type === 'sales') {   // what each Transaction value is + whether recent PT packages still run
        if (!jcImportSalesReady(true)) $fail('Sales records can’t be imported on this database yet. Try again in a few minutes.', 503);
        $tx = json_decode((string)($_POST['txmap'] ?? '{}'), true);
        $opts['txmap'] = jcImportSaleMap(is_array($tx) ? $tx : [], $ctx);
        $days = (int)($_POST['pt_days'] ?? 60);
        $opts['pt_days'] = array_key_exists($days, JC_IMPORT_PT_DAYS) ? $days : 60;
    }
    $result = jcImportValidate($type, $rowsFile['rows'] ?? [], $map, $opts, $ctx);
    jcImportWriteJson($work['dir'] . '/plan.json', ['type' => $type, 'map' => $map, 'opts' => $opts, 'summary' => $result['summary'],
                                                    'rows' => $result['rows'], 'validated_at' => date('c')]);
    $out = [];
    foreach ($result['rows'] as $r) {
        $out[] = ['row' => $r['row'], 'status' => $r['status'], 'action' => $r['action'], 'errors' => $r['errors'], 'warnings' => $r['warnings'],
                  'notes' => $r['notes'] ?? [], 'show' => $r['show']];
    }
    $json(['success' => true, 'summary' => $result['summary'], 'columns' => jcImportPreviewColumns($type), 'rows' => $out]);
}

if ($action === 'values') {
    if ((string)$work['meta']['type'] !== 'sales') $fail('Only sales records have transaction types to match.');
    $headers = $work['meta']['headers'];
    $col = (int)($_POST['col'] ?? -1);
    $amtCol = (int)($_POST['amount_col'] ?? -1);
    if ($col < 0 || $col >= count($headers)) $fail('Choose the Transaction column first.');
    if ($amtCol < 0 || $amtCol >= count($headers)) $amtCol = -1;
    $rowsFile = jcImportReadJson($work['dir'] . '/rows.json');
    $ctx = jcImportContext($branchId, $uid);
    $values = jcImportSaleValues($rowsFile['rows'] ?? [], $col, $amtCol, $ctx);
    if (count($values) > 300) $fail('That column has ' . number_format(count($values)) . ' different values — is it really the Transaction column?');
    $plans = [];
    foreach ($ctx['plans'] as $p) {
        $plans[] = ['id' => (int)$p['plan_id'], 'name' => html_entity_decode((string)$p['plan_name'], ENT_QUOTES, 'UTF-8'), 'price' => (float)$p['price'],
                    'months' => (int)$p['duration_months'], 'active' => (int)$p['is_active'] === 1];
    }
    $packages = array_map(fn($p) => ['id' => $p['package_id'], 'name' => $p['name'], 'sessions' => $p['sessions'], 'price' => $p['price'], 'active' => $p['active']],
                          jcPtPackagesOnSale(true));
    $json(['success' => true, 'values' => $values, 'plans' => $plans, 'packages' => $packages,
           'kinds' => array_map(fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(JC_IMPORT_SALE_KINDS), JC_IMPORT_SALE_KINDS),
           'pt_days' => array_map(fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(JC_IMPORT_PT_DAYS), JC_IMPORT_PT_DAYS)]);
}

if ($action === 'start') {
    $r = jcImportStart($work, $uid, $branchId);
    if (!$r['ok']) $fail($r['message']);
    $plan = jcImportReadJson($work['dir'] . '/plan.json');
    $json(['success' => true, 'batch_id' => (int)$r['batch']['batch_id'], 'total' => count(jcImportQueue($plan))]);
}

if ($action === 'chunk' || $action === 'finish') {
    $b = jcImportBatch((int)($_POST['batch_id'] ?? 0), $branchId);
    if (!$b || (int)($work['meta']['batch_id'] ?? 0) !== (int)$b['batch_id']) $fail('Import not found.', 404);
    if ($action === 'chunk') {
        $ctx = jcImportContext($branchId, $uid);
        $r = jcImportChunk($b, $work, $ctx);
        if (!$r['ok']) {
            if (!empty($r['failed'])) jcImportDeleteWork($work['dir']);
            $fail($r['message'], !empty($r['busy']) ? 409 : 500, ['failed' => !empty($r['failed'])]);
        }
        if ($r['slips']) {
            // Kept in this session only (never in the database), for the one-time login slips download
            $slips = $_SESSION['jc_import_slips'] ?? [];
            $slips[(int)$b['batch_id']]['rows'] = array_merge($slips[(int)$b['batch_id']]['rows'] ?? [], $r['slips']);
            $slips[(int)$b['batch_id']]['at'] = time();
            if (count($slips) > 5) { uasort($slips, fn($x, $y) => $y['at'] <=> $x['at']); $slips = array_slice($slips, 0, 5, true); }
            $_SESSION['jc_import_slips'] = $slips;
        }
        $json(['success' => true, 'processed' => $r['processed'], 'total' => $r['total'], 'done' => $r['done']]);
    }
    // finish: everything processed?
    $plan = jcImportReadJson($work['dir'] . '/plan.json');
    $recorded = (int)($db->query("SELECT COUNT(*) AS n FROM import_batch_rows WHERE batch_id = :b")->bind(':b', (int)$b['batch_id'])->single()['n'] ?? 0);
    if ($recorded < count($plan['rows'] ?? [])) $fail('Some rows haven’t been imported yet.', 409);
    $done = jcImportFinish($b);
    jcImportDeleteWork($work['dir']);
    $json(['success' => true, 'batch' => ['id' => (int)$done['batch_id'], 'type' => $done['import_type'], 'inserted' => (int)$done['inserted_count'],
           'updated' => (int)$done['updated_count'], 'unchanged' => (int)$done['unchanged_count'], 'skipped' => (int)$done['skipped_count']],
           'has_slips' => !empty($_SESSION['jc_import_slips'][(int)$done['batch_id']]['rows'])]);
}

if ($action === 'undo') {
    $b = jcImportBatch((int)($_POST['batch_id'] ?? 0), $branchId);
    if (!$b) $fail('Import not found.', 404);
    $r = jcImportUndo($b, $uid);
    if (!$r['ok']) $fail($r['message'], 409, ['blockers' => $r['blockers']]);
    $json(['success' => true, 'message' => $r['message']]);
}

if ($action === 'reset_login') {
    $r = jcImportResetLogin((int)($_POST['member_id'] ?? 0), $branchId);
    if (!$r['ok']) $fail($r['message']);
    $json(['success' => true, 'message' => $r['message'], 'slip' => $r['slip']]);
}

$fail('Unknown action.', 404);
