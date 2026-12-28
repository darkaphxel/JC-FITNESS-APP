<?php
// ============================================================
// Staff download of a member's contract PDF
//   member_document.php?member_id=123&doc=registration|final|renewal_YYYY-MM-DD[_N]
//
// The files live in storage/member_docs/{member_id}/ (web access denied by
// storage/.htaccess); this endpoint is the only way to fetch them.
// Access: Project Manager — any member; Brand Ambassador — only members of
// their own branch (branch from the session, never from the request).
// Everyone else is refused by requireRole().
// ============================================================
require_once 'includes/session.php';
require_once 'includes/auth.php';
require_once 'includes/functions.php';
require_once 'includes/registration_pdf.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['project_manager', 'brand_ambassador']);

$memberId = (int)($_GET['member_id'] ?? 0);
$doc      = (string)($_GET['doc'] ?? '');
$deny = function (int $code, string $msg) { http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); exit($msg); };

if ($memberId <= 0 || !jcIsMemberDocName($doc)) $deny(400, 'Invalid request.');

$member = Database::getInstance()->query("SELECT m.member_code, u.branch_id FROM members m JOIN users u ON u.user_id = m.user_id
                                          WHERE m.member_id = :m")->bind(':m', $memberId)->single();
if (!$member) $deny(404, 'Document not found.');

if ($session->getUserRole() === 'brand_ambassador') {
    $baBranch = (int)$session->getBranchId();
    if ($baBranch <= 0 || (int)$member['branch_id'] !== $baBranch) $deny(403, 'You can only open documents for members of your branch.');
}

$path = jcMemberDocPath($memberId, $doc);
if (!$path) $deny(404, 'Document not found.');

logActivity('DOWNLOAD_MEMBER_DOCUMENT', 'members', $memberId);
$code = preg_replace('/[^A-Za-z0-9-]/', '', html_entity_decode((string)$member['member_code'], ENT_QUOTES, 'UTF-8')) ?: $memberId;
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="JC-Fitness-' . $code . '-' . $doc . '.pdf"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($path);
