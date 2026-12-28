<?php
// ============================================================
// JC Fitness demo seeder — shared bootstrap (CLI only)
//
// Loads the app's own config / Database / functions so every seeder uses the
// project's DB settings, and defines the demo constants, the seeded random
// streams and a batched INSERT helper.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

// includes/config.php derives APP_URL from the request; give it a host for CLI
$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';

define('JC_ROOT', realpath(__DIR__ . '/../../..'));
require_once JC_ROOT . '/includes/config.php';
require_once JC_ROOT . '/includes/database.php';
require_once JC_ROOT . '/includes/functions.php';

date_default_timezone_set('Asia/Manila');
ini_set('memory_limit', '2048M');
set_time_limit(0);

// ── Demo constants ────────────────────────────────────────────
const DEMO_SEED           = 20261008;                // fixed seed: same input → same data
const DEMO_PASSWORD       = 'JcDemo#2026';           // every seeded account (members + trainers)
const DEMO_EMAIL_DOMAIN   = 'demo.jcfitness.test';   // .test never delivers
const DEMO_MEMBER_COUNT   = 1000;
const DEMO_HISTORY_START  = '2023-01-01';
const KEEP_MEMBER_EMAIL   = 'jmgdeleon@kld.edu.ph';  // "Dark Aphxel" (member 22) — kept with all of its data. Was
                                                     // dark.aphxel@gmail.com until 2026-10-09; that is now the Main Branch BA's login.
const DEMO_FIRST_USER_ID  = 201;                     // member users: 201…; member ids: 101…
const DEMO_FIRST_MEMBER_ID = 101;
const DEMO_FIRST_TRAINER_USER_ID = 41;

// Every table the seeder writes rows into gets is_demo TINYINT(1) DEFAULT 0.
const DEMO_TABLES = [
    'users', 'members', 'trainers', 'trainer_specializations', 'trainer_availability', 'trainer_capacity',
    'member_health_declarations', 'member_terms_acceptances', 'member_guardians',
    'payments', 'attendance_logs', 'sessions', 'session_ratings', 'gym_sentiment',
    'notifications', 'trainer_assignment_log',
    'workout_programs', 'workout_days', 'workout_exercises', 'member_workout_cycles', 'member_workout_status',
    'ai_feedback_summaries', 'trainer_performance_snapshots', 'trainer_ratings',
];

function demoToday(): string { return date('Y-m-d'); }

function db(): PDO { return Database::getInstance()->getConnection(); }

function out(string $msg = ''): void { fwrite(STDOUT, $msg . PHP_EOL); }

function step(string $title): void {
    static $t0 = null; $t0 = $t0 ?? microtime(true);
    out(sprintf("\n[%6.1fs] ── %s", microtime(true) - $t0, $title));
}

/** One-line progress bar (overwrites itself). */
function progress(string $label, int $done, int $total): void {
    $pct = $total > 0 ? $done / $total : 1;
    $bar = str_repeat('#', (int)round($pct * 30)) . str_repeat('.', 30 - (int)round($pct * 30));
    fwrite(STDOUT, sprintf("\r  %-22s [%s] %5d/%-5d %3d%%", $label, $bar, $done, $total, (int)round($pct * 100)));
    if ($done >= $total) fwrite(STDOUT, PHP_EOL);
}

// ── Seeded randomness ─────────────────────────────────────────
// Independent streams per purpose (+ index), so changing one phase never
// shifts the numbers another phase draws.
function rng(string $stream, int $n = 0): \Random\Randomizer {
    $seed = (DEMO_SEED * 1000003 + crc32($stream) * 7919 + $n * 104729) & 0x7FFFFFFF;
    return new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
}
function rf(\Random\Randomizer $r): float { return $r->getInt(0, 999999999) / 1000000000; }
function chance(\Random\Randomizer $r, float $p): bool { return rf($r) < $p; }
function pick(\Random\Randomizer $r, array $a) { return $a[$r->getInt(0, count($a) - 1)]; }
/** $w: [value => weight] */
function wpick(\Random\Randomizer $r, array $w) {
    $sum = array_sum($w); $x = rf($r) * $sum;
    foreach ($w as $k => $v) { $x -= $v; if ($x < 0) return $k; }
    return array_key_last($w);
}
function rint(\Random\Randomizer $r, int $lo, int $hi): int { return $r->getInt($lo, $hi); }
/** Roughly normal (sum of 3 uniforms), clipped to [lo, hi]. */
function rnorm(\Random\Randomizer $r, float $mean, float $sd, float $lo, float $hi): float {
    $z = (rf($r) + rf($r) + rf($r) - 1.5) * 2.0;   // ~N(0,1)
    return max($lo, min($hi, $mean + $z * $sd));
}
function rhex(\Random\Randomizer $r, int $bytes): string { return bin2hex($r->getBytes($bytes)); }

// ── Batched INSERT helper ─────────────────────────────────────
// Builds multi-row INSERTs with quoted literals and flushes before the
// statement nears max_allowed_packet (1 MB on XAMPP's default config).
final class BatchInsert {
    private array $rows = [];
    private int $bytes = 0;
    private array $parents = [];
    public int $total = 0;
    public function __construct(private PDO $pdo, private string $table, private array $cols,
                                private int $maxRows = 500, private int $maxBytes = 600000) {}
    /** Rows here reference rows buffered in $parents (FK): those are always written first. */
    public function after(BatchInsert ...$parents): self { $this->parents = $parents; return $this; }
    public function add(array $row): void {
        $vals = [];
        foreach ($this->cols as $c) {
            $v = $row[$c] ?? null;
            $vals[] = $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string)$v : $this->pdo->quote((string)$v));
        }
        $line = '(' . implode(',', $vals) . ')';
        $this->rows[] = $line;
        $this->bytes += strlen($line) + 1;
        if (count($this->rows) >= $this->maxRows || $this->bytes >= $this->maxBytes) $this->flush();
    }
    public function flush(): void {
        foreach ($this->parents as $p) $p->flush();
        if (!$this->rows) return;
        $sql = 'INSERT INTO `' . $this->table . '` (`' . implode('`,`', $this->cols) . '`) VALUES ' . implode(',', $this->rows);
        $this->pdo->exec($sql);
        $this->total += count($this->rows);
        $this->rows = []; $this->bytes = 0;
    }
}

function scalar(string $sql, array $params = []) {
    $st = db()->prepare($sql); $st->execute($params);
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}
function rows(string $sql, array $params = []): array {
    $st = db()->prepare($sql); $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function exec_sql(string $sql, array $params = []): int {
    $st = db()->prepare($sql); $st->execute($params);
    return $st->rowCount();
}
