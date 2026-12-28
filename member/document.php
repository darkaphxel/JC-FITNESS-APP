<?php
// ============================================================
// MEMBER — download your OWN membership agreement PDFs
//   member/document.php?doc=registration|final|renewal_YYYY-MM-DD[_N]
//
// The files live in storage/member_docs/{member_id}/ (web access denied) and are
// made by includes/registration_pdf.php at sign-up, approval, renewal and the
// imported-member setup. The member comes from the session, never the request,
// so nobody can open another member's documents. Staff use member_document.php.
// Linked from My Profile › Account Details › Membership. Not membership-gated:
// a lapsed member can still keep a copy of what they signed.
// ============================================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/registration_pdf.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['member']);

$deny = function (int $code, string $msg) { http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); exit($msg); };
$doc  = (string)($_GET['doc'] ?? '');
if (!jcIsMemberDocName($doc)) $deny(400, 'Invalid request.');

$member = Database::getInstance()->query("SELECT member_id, member_code FROM members WHERE user_id = :u")
                                 ->bind(':u', (int)$session->getUserId())->single();
if (!$member) $deny(404, 'Document not found.');

$path = jcMemberDocPath((int)$member['member_id'], $doc);
if (!$path) $deny(404, 'Document not found.');

$code = preg_replace('/[^A-Za-z0-9-]/', '', html_entity_decode((string)$member['member_code'], ENT_QUOTES, 'UTF-8')) ?: (int)$member['member_id'];
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="JC-Fitness-' . $code . '-' . $doc . '.pdf"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($path);
