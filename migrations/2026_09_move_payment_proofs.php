<?php
// ============================================================
// Move payment proofs from uploads/proofs/ (web-reachable) to storage/proofs/
// (denied; served by payment_proof.php) and normalize payments.proof_of_payment
// to one format: 'proofs/<file>' (relative to storage/).
//
//   php migrations/2026_09_move_payment_proofs.php            dry run (prints the plan)
//   php migrations/2026_09_move_payment_proofs.php --apply    move files + update rows
//
// Old DB formats: 'uploads/proofs/<file>' and 'proofs/<file>' (both pointed at
// uploads/proofs/). Idempotent: a row whose file is already in storage/proofs/
// is left alone. Files in uploads/proofs/ that no row references are moved too
// (so no proof stays web-reachable). Rows whose file exists nowhere are listed.
// Every move is written to storage/proof_migration_<date>.csv (old → new).
// ============================================================
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/payment_proofs.php';

$apply = in_array('--apply', $argv, true);
$root  = realpath(__DIR__ . '/..');
$old   = $root . '/uploads/proofs';
$new   = JC_PROOF_DIR;
$db    = Database::getInstance();
$pdo   = $db->getConnection();

if ($apply && !is_dir($new) && !mkdir($new, 0755, true)) exit("cannot create storage/proofs\n");
$log = []; $filesMoved = 0; $rowsUpdated = 0; $missing = []; $already = 0;

// Safe target name in storage/proofs/ (keeps the old name when it is safe and free).
$target = function (string $base) use ($new) {
    $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $base);
    if ($safe === '' || $safe[0] === '.') $safe = 'proof_' . $safe;
    $name = $safe; $i = 2;
    while (file_exists("$new/$name")) { $name = pathinfo($safe, PATHINFO_FILENAME) . "_$i." . pathinfo($safe, PATHINFO_EXTENSION); $i++; }
    return $name;
};

$rows = $pdo->query("SELECT payment_id, proof_of_payment FROM payments WHERE proof_of_payment IS NOT NULL AND proof_of_payment <> '' ORDER BY payment_id")->fetchAll(PDO::FETCH_ASSOC);
$moved = [];   // old absolute path => new name (a file shared by two rows moves once)
foreach ($rows as $r) {
    $dbPath = $r['proof_of_payment'];
    $base   = basename(str_replace('\\', '/', $dbPath));
    $inNew  = preg_match('#^proofs/[A-Za-z0-9._-]+$#', $dbPath) && is_file("$new/$base");
    if ($inNew) { $already++; continue; }

    $src = is_file("$old/$base") ? "$old/$base" : null;
    if (!$src && !isset($moved["$old/$base"])) {
        $missing[] = "payment_id={$r['payment_id']} path={$dbPath}";
        $newPath = 'proofs/' . preg_replace('/[^A-Za-z0-9._-]/', '_', $base);   // normalized anyway
    } else {
        $name = $moved["$old/$base"] ?? $target($base);
        if ($src && $apply) {
            if (!rename($src, "$new/$name")) exit("move failed for payment_id={$r['payment_id']}\n");
            $log[] = ["uploads/proofs/$base", "storage/proofs/$name", $r['payment_id']];
        }
        if ($src) { $moved["$old/$base"] = $name; $filesMoved++; }
        $newPath = 'proofs/' . $name;
    }
    if ($newPath !== $dbPath) {
        if ($apply) $pdo->prepare("UPDATE payments SET proof_of_payment = ? WHERE payment_id = ?")->execute([$newPath, $r['payment_id']]);
        $rowsUpdated++;
    }
    echo ($apply ? '' : '[dry] ') . "payment {$r['payment_id']}: {$dbPath} -> {$newPath}\n";
}

// Unreferenced files still in uploads/proofs/ — move them too (nothing may stay web-reachable).
$orphans = 0;
foreach (is_dir($old) ? scandir($old) : [] as $f) {
    if ($f === '.' || $f === '..' || $f === '.htaccess' || !is_file("$old/$f") || isset($moved["$old/$f"])) continue;
    $name = $target($f);
    if ($apply) {
        if (!rename("$old/$f", "$new/$name")) exit("move failed for unreferenced file\n");
        $log[] = ["uploads/proofs/$f", "storage/proofs/$name", ''];
    }
    $orphans++;
}

if ($apply && $log) {
    $fh = fopen($root . '/storage/proof_migration_' . date('Y-m-d_His') . '.csv', 'w');
    fputcsv($fh, ['old', 'new', 'payment_id']);
    foreach ($log as $l) fputcsv($fh, $l);
    fclose($fh);
}

echo "\n" . ($apply ? 'APPLIED' : 'DRY RUN (use --apply)') . "\n";
echo "rows with a proof:        " . count($rows) . "\n";
echo "rows already migrated:    $already\n";
echo "rows updated (path):      $rowsUpdated\n";
echo "files moved (referenced): $filesMoved\n";
echo "files moved (unreferenced): $orphans\n";
echo "rows whose file is missing: " . count($missing) . "\n";
foreach ($missing as $m) echo "  - $m\n";
