<?php
// ============================================
// LIVE SESSION STATUS
// Tiny read-only endpoint: "is a staff session active right now, and as
// what role?" Used by index.php's logout prompt so that check is never
// baked into a page's initial HTML (which a browser could still show from
// a stale cache) — it always reflects the session as it exists at the
// moment this is actually requested.
// ============================================
require_once __DIR__ . '/session.php';

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$staffRoles = ['project_manager', 'brand_ambassador', 'trainer'];
$role = $session->isLoggedIn() ? $session->getUserRole() : null;

echo json_encode([
    'active' => in_array($role, $staffRoles, true),
    'role'   => in_array($role, $staffRoles, true) ? $role : null,
]);
