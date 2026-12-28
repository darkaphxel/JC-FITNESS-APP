<?php
// ============================================================
// Branches — location list, naming rule and schema (PM Branches page).
//
// Location: Philippine regions → cities / municipalities from the PSGC, in
// assets/data/ph_locations.json. The browser reads the same file for the
// branch form's Region → City picker; the server re-checks every pick here
// and takes the region from the list, never from the form.
//   place = ['city' => 'Dasmariñas', 'province' => 'Cavite',
//            'region' => 'CALABARZON', 'region_code' => 'Region IV-A', 'is_city' => true]
//
// Naming: every branch is "JC Fitness <city>", plus an optional area /
// landmark when a city has more than one branch ("JC Fitness Dasmariñas
// Salitran"). The JS in project_manager/branches.php builds the same name.
//
// Each branch has a branch manager (role_id 2 — the Brand Ambassador account
// that runs that branch), managed from the branch itself.
// ============================================================

const JC_BRANCH_BRAND = 'JC Fitness';

/** Adds branches.province / branches.region (migrations/2026_10_branch_location.sql) once per DB. */
function jcBranchEnsureSchema(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $db = Database::getInstance();
    try {
        $cols = [];
        foreach ($db->query("SHOW COLUMNS FROM branches")->resultSet() as $c) $cols[$c['Field']] = true;
        if (!isset($cols['province'])) $db->query("ALTER TABLE branches ADD COLUMN IF NOT EXISTS province VARCHAR(100) NULL DEFAULT NULL AFTER city")->execute();
        if (!isset($cols['region']))   $db->query("ALTER TABLE branches ADD COLUMN IF NOT EXISTS region VARCHAR(100) NULL DEFAULT NULL AFTER province")->execute();
        $ok = true;
    } catch (Exception $e) {
        error_log('jcBranchEnsureSchema: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

function jcPhData(): array {
    static $data = null;
    if ($data === null) {
        $raw  = @file_get_contents(__DIR__ . '/../assets/data/ph_locations.json');
        $data = ($raw ? json_decode($raw, true) : null) ?: [];
        $data += ['regions' => [], 'places' => []];
    }
    return $data;
}

/** Comparable form of a place name: lower case, no accents (Dasmariñas = dasmarinas). */
function jcPhKey(string $s): string {
    $s = mb_strtolower(trim(html_entity_decode($s, ENT_QUOTES, 'UTF-8')), 'UTF-8');
    $s = strtr($s, ['ñ' => 'n', 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
    return preg_replace('/\s+/', ' ', $s);
}

/**
 * The listed place called $city (in $province, when given). Without a province
 * the name must be unique nationwide — Dasmariñas is, San Juan is not → null.
 */
function jcPhFindPlace(string $city, string $province = ''): ?array {
    static $byName = null;
    $d = jcPhData();
    if ($byName === null) {
        $byName = [];
        foreach ($d['places'] as $p) $byName[jcPhKey($p[0])][] = $p;
    }
    $hits = $byName[jcPhKey($city)] ?? [];
    if ($province !== '') {
        $pk = jcPhKey($province);
        $hits = array_values(array_filter($hits, fn($p) => jcPhKey($p[1]) === $pk));
    }
    if (count($hits) !== 1) return null;
    $p = $hits[0];
    $r = $d['regions'][$p[2]] ?? ['code' => '', 'name' => ''];
    return ['city' => $p[0], 'province' => $p[1], 'region' => $r['name'], 'region_code' => $r['code'], 'is_city' => (bool)$p[3]];
}

/** "JC Fitness Dasmariñas" (+ " Salitran"). */
function jcBranchName(string $city, string $area = ''): string {
    return trim(JC_BRANCH_BRAND . ' ' . trim($city) . (trim($area) !== '' ? ' ' . trim($area) : ''));
}

/**
 * The area / landmark part of a branch name, so the form can rebuild it:
 * "JC Fitness Dasmariñas Salitran" → "Salitran". Names from before the rule
 * keep what follows the brand: "JC Fitness - Annex" → "Annex".
 */
function jcBranchArea(string $name, string $city): string {
    $name = trim(html_entity_decode($name, ENT_QUOTES, 'UTF-8'));
    $full = jcBranchName(html_entity_decode($city, ENT_QUOTES, 'UTF-8'));
    if ($city !== '' && mb_strtolower(mb_substr($name, 0, mb_strlen($full))) === mb_strtolower($full)) {
        return trim(mb_substr($name, mb_strlen($full)));
    }
    if (mb_strtolower(mb_substr($name, 0, mb_strlen(JC_BRANCH_BRAND))) === mb_strtolower(JC_BRANCH_BRAND)) {
        $name = mb_substr($name, mb_strlen(JC_BRANCH_BRAND));
    }
    return preg_replace('/^[\s\-–—:|,]+|[\s\-–—:|,]+$/u', '', $name);
}
