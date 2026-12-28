<?php
// ============================================
// INQUIRIES (BA) — questions sent from the website's contact form, answered
// by Email (from the gym's Gmail account) or SMS. Laid out like a mail app:
// the list (search + All / Needs reply / Replied) and the conversation with
// a reply box. One inbox shared by the branch's BAs; the loading, sending and
// status rules live in includes/inquiry_helpers.php.
//
// POST (CSRF) action=open | reply | mark_replied | reopen | delete, id=…
// GET ?open=ID opens that inquiry (the bell links here).
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/inquiry_helpers.php';

$session = Session::getInstance();
$auth    = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

$user_id   = (int)$session->getUserId();
$branch_id = (int)$session->getBranchId();
$db        = Database::getInstance();
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
$out = function (array $data, int $code = 200) use ($jsonFlags) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data, $jsonFlags);
    exit;
};

// Fail closed, like the shell: without a branch only the branchless inquiries would match
if ($branch_id <= 0) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') $out(['success' => false, 'message' => 'Your account is not assigned to a branch.'], 403);
    http_response_code(403);
    exit('Your account is not assigned to a branch. Please contact the Project Manager.');
}

$schema_ok = inqEnsureSchema();

// ── Actions ──────────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requirePostWithCsrf();
    if (!$schema_ok) $out(['success' => false, 'message' => 'Inquiries need a database update first. Please contact the Project Manager.'], 500);

    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    $inq    = $id > 0 ? inqFind($id, $branch_id) : null;
    if (!$inq) $out(['success' => false, 'gone' => true, 'message' => 'This inquiry was deleted.'], 404);
    $item = function () use ($branch_id, $id) { $rows = inqLoad($branch_id, $id); return $rows[0] ?? null; };

    try {
        switch ($action) {
            case 'open':
                $db->query("UPDATE contact_inquiries SET status = 'Read'
                            WHERE inquiry_id = :id AND (status = 'New' OR status = '' OR status IS NULL)")
                   ->bind(':id', $id)->execute();
                $bell = inqNotifsRead($id, $user_id, false);
                $out(['success' => true, 'item' => $item(), 'bell' => $bell]);

            case 'reply':
                $channel = ($_POST['channel'] ?? '') === 'SMS' ? 'SMS' : 'Email';
                $text = trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST['message'] ?? '')));
                $stored = $channel === 'SMS' ? inqSmsBody($text) : $text;
                if ($stored === '') $out(['success' => false, 'message' => 'Write your reply first.'], 422);
                if ($channel === 'Email' && mb_strlen($text) > INQ_EMAIL_MAX) {
                    $out(['success' => false, 'message' => 'This reply is too long (more than ' . number_format(INQ_EMAIL_MAX) . ' characters).'], 422);
                }
                if ($channel === 'SMS' && commsSmsSegments(inqSmsFull($stored)) > INQ_SMS_SEGMENTS) {
                    $out(['success' => false, 'message' => 'This is too long for ' . INQ_SMS_SEGMENTS . ' texts. Shorten it, or send it by email.'], 422);
                }
                // A double click, or another BA sending the same words a moment ago
                $dup = $db->query("SELECT 1 FROM contact_inquiry_replies
                                   WHERE inquiry_id = :id AND channel = :ch AND message = :msg AND created_at >= NOW() - INTERVAL 2 MINUTE LIMIT 1")
                          ->bind(':id', $id)->bind(':ch', $channel)->bind(':msg', $stored)->single();
                if ($dup) $out(['success' => false, 'message' => 'This reply was already sent.', 'item' => $item()], 409);

                $sender = inqSender($user_id, $branch_id);
                // Gmail / the SMS gateway can take a few seconds: don't hold this BA's other requests (bell, pages) meanwhile
                session_write_close();
                $res = inqDeliver($inq, $channel, $text, $sender);
                if (!$res['ok']) $out(['success' => false, 'message' => $res['message']], 422);

                $sentMsg = $channel === 'SMS' ? 'SMS sent to ' . inqPhoneLabel($res['to']) . '.' : 'Email sent to ' . $res['to'] . '.';
                try {
                    inqRecordReply($id, $channel, $res['to'], $res['stored'], $user_id);
                    $bell = inqNotifsRead($id, $user_id, true);   // answered: clears it from every BA's bell
                } catch (Throwable $e) {
                    // It already went out — say so, rather than invite a second send
                    error_log("inquiries.php reply {$id}: sent, but not recorded: " . $e->getMessage());
                    $out(['success' => true, 'item' => $item(), 'message' => $sentMsg . ' It could not be saved to this conversation.']);
                }
                try { logActivity('REPLY_INQUIRY', 'contact_inquiries', $id, null, ['channel' => $channel]); }
                catch (Throwable $e) { error_log("logActivity failed after REPLY_INQUIRY ({$id}): " . $e->getMessage()); }
                $out(['success' => true, 'item' => $item(), 'bell' => $bell, 'message' => $sentMsg]);

            case 'mark_replied':
                inqSetReplied($id, $user_id, true);
                $bell = inqNotifsRead($id, $user_id, true);
                $out(['success' => true, 'item' => $item(), 'bell' => $bell, 'message' => 'Marked as replied.']);

            case 'reopen':
                inqSetReplied($id, $user_id, false);
                $out(['success' => true, 'item' => $item(), 'message' => 'Moved back to Needs reply.']);

            case 'delete':
                $bell = inqDelete($id, $branch_id, $user_id);
                try { logActivity('DELETE_INQUIRY', 'contact_inquiries', $id); }
                catch (Throwable $e) { error_log("logActivity failed after DELETE_INQUIRY ({$id}): " . $e->getMessage()); }
                $out(['success' => true, 'bell' => $bell, 'message' => 'Inquiry deleted.']);
        }
        $out(['success' => false, 'message' => 'Unknown action.'], 400);
    } catch (Throwable $e) {
        error_log("inquiries.php {$action} {$id}: " . $e->getMessage());
        $out(['success' => false, 'message' => 'Something went wrong. Please try again.'], 500);
    }
}

// ── Page ─────────────────────────────────────────────────────
$items  = $schema_ok ? inqLoad($branch_id) : [];
$sender = inqSender($user_id, $branch_id);
$counts = ['all' => count($items), 'open' => 0, 'replied' => 0];
foreach ($items as $it) $counts[$it['status'] === 'Replied' ? 'replied' : 'open']++;
$cfg = [
    'items'    => $items,
    'open'     => (int)($_GET['open'] ?? 0),
    'csrf'     => csrf_token(),
    'sig'      => ['Email' => $sender['first'] . ' · ' . $sender['branch'], 'SMS' => inqSmsSignature()],
    'smsMax'   => INQ_SMS_SEGMENTS,
    'emailMax' => INQ_EMAIL_MAX,
];
?>
<div class="jc-page iq-page" id="iqRoot" data-json="<?= jcE(json_encode($cfg, $jsonFlags)) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Inquiries</h2>
            <p class="jc-page-sub">Website contact form · <?= jcE($sender['branch']) ?></p>
        </div>
    </div>

    <?php if (!$schema_ok): ?>
    <div class="jc-alert jc-alert--warning" role="alert">
        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
        <div>Inquiries need a database update (migrations/2026_10_inquiry_replies.sql). Please contact the Project Manager.</div>
    </div>
    <?php endif; ?>

    <section class="jc-card iq-box" id="iqBox">
        <div class="iq-pane iq-pane--list">
            <div class="iq-list-head">
                <label class="jc-search">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <input type="search" id="iqSearch" placeholder="Search name, email or message" aria-label="Search inquiries" autocomplete="off">
                    <button type="button" class="jc-search-clear" data-iq-act="clear-search" aria-label="Clear search" hidden><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                </label>
                <div class="jc-pills iq-filters" role="tablist" aria-label="Show">
                    <button type="button" class="jc-pill" role="tab" data-iq-filter="all" aria-selected="true">All <span class="jc-tabbar-count" data-iq-count="all"><?= number_format($counts['all']) ?></span></button>
                    <button type="button" class="jc-pill" role="tab" data-iq-filter="open" aria-selected="false">Needs reply <span class="jc-tabbar-count" data-iq-count="open"><?= number_format($counts['open']) ?></span></button>
                    <button type="button" class="jc-pill" role="tab" data-iq-filter="replied" aria-selected="false">Replied <span class="jc-tabbar-count" data-iq-count="replied"><?= number_format($counts['replied']) ?></span></button>
                </div>
            </div>
            <div class="iq-list" id="iqList" role="listbox" aria-label="Inquiries"></div>
        </div>
        <div class="iq-pane iq-pane--read" id="iqRead"></div>
    </section>
</div>

<style>
/* Inquiries — list + conversation in one card that fills the window (each pane scrolls) */
.iq-box { display: grid; grid-template-columns: minmax(280px, 340px) minmax(0, 1fr); height: calc(100vh - 188px); min-height: 520px; overflow: hidden; }
@supports (height: 100dvh) { .iq-box { height: calc(100dvh - 188px); } }
.iq-pane { display: flex; flex-direction: column; min-width: 0; min-height: 0; }
.iq-pane--list { border-right: 1px solid var(--jc-border); }
.iq-list-head { display: flex; flex-direction: column; gap: 10px; padding: 12px; border-bottom: 1px solid var(--jc-border); }
.iq-list-head .jc-search { width: 100%; }
.iq-filters { display: flex; width: 100%; }
.iq-filters .jc-pill { flex: 1 1 auto; justify-content: center; padding: 0 8px; }
.iq-list { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; }

.iq-item {
    position: relative; display: flex; gap: 12px; width: 100%; padding: 12px 16px;
    border: 0; border-bottom: 1px solid var(--jc-border); background: transparent;
    color: var(--jc-text); font: inherit; text-align: left; cursor: pointer;
    transition: background-color var(--jc-ease);
}
.iq-item:hover { background: var(--jc-surface-2); }
.iq-item.is-active { background: var(--jc-brand-soft); }
.iq-item.is-active::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 3px; background: var(--jc-brand); }
.iq-avatar { width: 36px; height: 36px; }
.iq-item.is-new .iq-avatar { background: var(--jc-brand-tint); color: var(--jc-brand-text); }
.iq-item-main { display: flex; flex-direction: column; gap: 2px; flex: 1; min-width: 0; }
.iq-item-top { display: flex; align-items: baseline; gap: 8px; min-width: 0; }
.iq-item-name { flex: 1; min-width: 0; font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.iq-item-time { flex-shrink: 0; font-size: var(--jc-fs-xs); color: var(--jc-muted); font-variant-numeric: tabular-nums; }
.iq-item-preview { font-size: var(--jc-fs-sm); color: var(--jc-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.iq-item.is-new .iq-item-name { font-weight: 700; }
.iq-item.is-new .iq-item-time { color: var(--jc-brand-text); font-weight: 600; }
.iq-item.is-new .iq-item-preview { color: var(--jc-text); }
.iq-item-tags { display: flex; gap: 6px; margin-top: 4px; }
.iq-empty { margin: auto 0; }

.iq-pane--read { background: var(--jc-surface); }
.iq-read-empty { flex: 1; display: flex; align-items: center; justify-content: center; padding: 24px; }
.iq-read-head { display: flex; align-items: center; gap: 12px; min-height: 68px; padding: 12px 20px; border-bottom: 1px solid var(--jc-border); }
.iq-read-head .jc-btn.iq-back { display: none; }   /* beats .jc-staff .jc-btn — phones/tablets only, below */
.iq-avatar--lg { width: 40px; height: 40px; font-size: var(--jc-fs-sm); }
.iq-who { flex: 1; min-width: 0; }
.iq-who-name { display: flex; align-items: center; gap: 8px; min-width: 0; font-size: var(--jc-fs-card); font-weight: 600; line-height: 1.4; }
.iq-who-name > span:first-child { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.iq-who-name .jc-badge { flex-shrink: 0; }
.iq-who-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 0 8px; min-width: 0; font-size: var(--jc-fs-sm); color: var(--jc-muted); }
.iq-who-meta a { color: inherit; text-decoration: none; overflow-wrap: anywhere; }
.iq-who-meta a:hover { color: var(--jc-brand-text); text-decoration: underline; }
.iq-sep { color: var(--jc-faint); }
.iq-read-actions { display: flex; align-items: center; gap: 4px; flex-shrink: 0; }

.iq-thread { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; display: flex; flex-direction: column; gap: 12px; padding: 20px 24px; background: var(--jc-bg); }
.iq-day { display: flex; align-items: center; gap: 12px; font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.iq-day::before, .iq-day::after { content: ''; flex: 1; height: 1px; background: var(--jc-border); }
.iq-msg { display: flex; flex-direction: column; gap: 4px; max-width: min(560px, 82%); }
.iq-msg--in { align-self: flex-start; }
.iq-msg--out { align-self: flex-end; align-items: flex-end; }
.iq-bubble { padding: 10px 14px; border: 1px solid transparent; border-radius: 14px; font-size: var(--jc-fs-body); line-height: 1.55; white-space: pre-wrap; overflow-wrap: anywhere; }
.iq-msg--in .iq-bubble { background: var(--jc-surface); border-color: var(--jc-border); border-top-left-radius: 4px; }
.iq-msg--out .iq-bubble { background: var(--jc-brand-soft); border-top-right-radius: 4px; }
.iq-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.iq-msg--out .iq-meta { justify-content: flex-end; text-align: right; }
.iq-note { align-self: center; display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: var(--jc-radius-pill); background: var(--jc-surface-2); font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.iq-note > i { color: var(--jc-success-text); }

.iq-compose { flex: none; display: flex; flex-direction: column; gap: 10px; padding: 12px 20px 16px; border-top: 1px solid var(--jc-border); background: var(--jc-surface); }
.iq-compose-top { display: flex; align-items: center; gap: 12px; min-width: 0; }
.iq-ch { flex-shrink: 0; }
.iq-ch .jc-pill { gap: 6px; }
.iq-ch .jc-pill[aria-disabled="true"] { opacity: .55; cursor: not-allowed; }
.iq-off { font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .02em; }
.iq-to { min-width: 0; font-size: var(--jc-fs-sm); color: var(--jc-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.iq-to b { font-weight: 500; color: var(--jc-text); }
.iq-to .iq-why { color: var(--jc-warning-text); }
.iq-to .iq-why > i { margin-right: 6px; }
.iq-compose textarea.jc-input { min-height: 88px; max-height: 220px; resize: none; line-height: 1.5; }
.iq-compose-foot { display: flex; align-items: center; gap: 12px; min-width: 0; }
.iq-sig { flex: 1; min-width: 0; font-size: var(--jc-fs-xs); color: var(--jc-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.iq-sig > i { margin-right: 6px; color: var(--jc-faint); }
.iq-count { flex-shrink: 0; font-size: var(--jc-fs-xs); color: var(--jc-muted); font-variant-numeric: tabular-nums; white-space: nowrap; }
.iq-count.is-over { color: var(--jc-brand-text); font-weight: 600; }
.iq-compose-foot .jc-btn { flex-shrink: 0; }

/* Tablets and phones: one pane at a time — the list, or the open inquiry with a Back button */
@media (max-width: 991.98px) {
    .iq-box { grid-template-columns: minmax(0, 1fr); }
    .iq-box .iq-pane--read { display: none; }
    .iq-box.is-reading .iq-pane--list { display: none; }
    .iq-box.is-reading .iq-pane--read { display: flex; }
    .iq-pane--list { border-right: 0; }
    .iq-read-head .jc-btn.iq-back { display: inline-flex; margin-left: -8px; }
}
@media (max-width: 767.98px) {
    .iq-box { height: calc(100vh - 192px); min-height: 440px; }   /* the branch name usually wraps the subtitle here */
    @supports (height: 100dvh) { .iq-box { height: calc(100dvh - 192px); } }
    .iq-read-head { padding: 10px 12px; gap: 10px; }
    .iq-read-head .iq-avatar--lg { display: none; }
    .iq-who-meta { flex-direction: column; align-items: flex-start; }
    .iq-sep { display: none; }
    .iq-thread { padding: 16px 12px; }
    .iq-msg { max-width: 92%; }
    .iq-compose { padding: 10px 12px 12px; }
}
@media (max-width: 575.98px) {
    .iq-act-label { display: none; }
    .iq-read-actions .jc-btn.jc-btn--sm { width: 32px; padding: 0; }
    .iq-compose-top { flex-wrap: wrap; gap: 8px; }
    .iq-sig { display: none; }
    .iq-compose-foot { justify-content: flex-end; }
}
</style>

<script>
(function () {
'use strict';
var root = document.getElementById('iqRoot');
if (!root || root._iqInit) return;
root._iqInit = true;

var CFG = {};
try { CFG = JSON.parse(root.getAttribute('data-json') || '{}'); } catch (e) {}
var S = {
    items: CFG.items || [],
    filter: 'all',
    q: '',
    sel: 0,
    drafts: {},    // inquiry id → reply being written (kept while the page is open)
    channel: {},   // inquiry id → 'Email' | 'SMS'
    busy: false
};
var esc = window.jcEsc;
var box = document.getElementById('iqBox'), list = document.getElementById('iqList'), read = document.getElementById('iqRead');
var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

function find(id) { for (var i = 0; i < S.items.length; i++) if (S.items[i].id === id) return S.items[i]; return null; }
function cur() { return S.sel ? find(S.sel) : null; }
function needsReply(it) { return it.status !== 'Replied'; }
function num(n) { return Number(n || 0).toLocaleString('en-US'); }
function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }

function post(fields) {
    var fd = new FormData();
    fd.append('csrf_token', CFG.csrf || '');
    Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
    return fetch('inquiries.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
}
// The shell's bell (brand_ambassador/dashboard.php) follows the notifications this page marks read or deletes
function bell(b) { if (b && typeof window.baBellSync === 'function') window.baBellSync(b); }

// ── Dates ────────────────────────────────────────────────────
function toDate(s) { if (!s) return null; var d = new Date(String(s).replace(' ', 'T')); return isNaN(d) ? null : d; }
function daysAgo(d) {
    var n = new Date();
    return Math.round((new Date(n.getFullYear(), n.getMonth(), n.getDate()) - new Date(d.getFullYear(), d.getMonth(), d.getDate())) / 864e5);
}
function shortWhen(s) {
    var d = toDate(s); if (!d) return '';
    var n = daysAgo(d);
    if (n === 0) return jcFormat.time(d);
    if (n === 1) return 'Yesterday';
    return d.getFullYear() === new Date().getFullYear() ? MON[d.getMonth()] + ' ' + d.getDate() : jcFormat.date(d);
}
function dayLabel(d) { var n = daysAgo(d); return n === 0 ? 'Today' : (n === 1 ? 'Yesterday' : jcFormat.date(d)); }

// ── SMS text (mirrors inqSmsBody() / commsSmsNormalize() in PHP) ──
var SMS_MAP = { '—': '-', '–': '-', '‒': '-', '−': '-', '‘': "'", '’': "'", '‚': "'", '′': "'",
                '“': '"', '”': '"', '„': '"', '″': '"', '…': '...', ' ': ' ', '•': '-', '·': '-', '₱': 'PHP ' };
var SMS_SWAP = /[—–‒−‘’‚′“”„″… •·₱]/g;
var SMS_NOT_GSM = /[^\n\r @£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ!"#¤%&'()*+,\-.\/0-9:;<=>?¡A-ZÄÖÑÜ§¿a-zäöñüà^{}\\\[~\]|€]/g;
function smsLine(s) { return s.replace(SMS_SWAP, function (c) { return SMS_MAP[c]; }).replace(SMS_NOT_GSM, '').replace(/\s+/g, ' ').trim(); }
function smsBody(text) {
    var out = [];
    String(text || '').split(/\r\n|\r|\n/).forEach(function (l) {
        l = smsLine(l);
        if (l === '' && (!out.length || out[out.length - 1] === '')) return;
        out.push(l);
    });
    while (out.length && out[out.length - 1] === '') out.pop();
    return out.join('\n');
}
function smsDrops(text) { return !!String(text || '').replace(SMS_SWAP, function (c) { return SMS_MAP[c]; }).match(SMS_NOT_GSM); }
function smsLen(s) { return Array.from(s).length + (s.match(/[\^{}\\\[~\]|€]/g) || []).length; }
function smsTexts(n) { return n <= 160 ? 1 : Math.ceil(n / 153); }

// ── Pieces ───────────────────────────────────────────────────
function initials(name) {
    var p = String(name || '').trim().split(/\s+/);
    return ((p[0] || '').charAt(0) + (p.length > 1 ? p[p.length - 1].charAt(0) : '')).toUpperCase() || '?';
}
function statusBadge(it) {
    if (it.status === 'Replied') return '<span class="jc-badge jc-badge--success jc-badge--tiny jc-badge--nodot">Replied</span>';
    if (it.status === 'New') return '<span class="jc-badge jc-badge--danger jc-badge--tiny jc-badge--nodot">New</span>';
    return '<span class="jc-badge jc-badge--warning jc-badge--tiny jc-badge--nodot">Needs reply</span>';
}
function emptyHtml(icon, title, text) {
    return '<div class="jc-empty jc-empty--compact iq-empty"><i class="fa-solid ' + icon + '" aria-hidden="true"></i><p class="jc-empty-title">' + esc(title) + '</p>' +
           (text ? '<p class="jc-empty-text">' + esc(text) + '</p>' : '') + '</div>';
}
function greeting(it) { return it.first ? 'Hi ' + it.first + ',\n\n' : ''; }
function draftFor(it) { return S.drafts[it.id] != null ? S.drafts[it.id] : greeting(it); }
function channelFor(it) {
    var c = S.channel[it.id];
    if (c && it.channels[c].ok) return c;
    return it.channels.Email.ok || !it.channels.SMS.ok ? 'Email' : 'SMS';
}

// ── Counts (pills + the sidebar badge, which counts the same: not replied yet) ──
function renderCounts() {
    var c = { all: S.items.length, open: 0, replied: 0 };
    S.items.forEach(function (it) { c[needsReply(it) ? 'open' : 'replied']++; });
    root.querySelectorAll('[data-iq-count]').forEach(function (el) { el.textContent = num(c[el.getAttribute('data-iq-count')]); });
    var nav = document.getElementById('nav-inquiries');
    if (nav) {
        var b = nav.querySelector('.sb-badge');
        if (c.open > 0) {
            if (!b) { b = document.createElement('span'); b.className = 'jc-sb-badge sb-badge'; nav.appendChild(b); }
            b.textContent = c.open;
        } else if (b) b.remove();
    }
}

// ── List ─────────────────────────────────────────────────────
function matches(it) {
    if (S.filter === 'open' && !needsReply(it)) return false;
    if (S.filter === 'replied' && needsReply(it)) return false;
    if (!S.q) return true;
    var hay = (it.name + ' ' + it.email + ' ' + it.phone + ' ' + it.message).toLowerCase();
    return S.q.split(/\s+/).every(function (w) { return hay.indexOf(w) > -1; });
}
function itemHtml(it) {
    var on = it.id === S.sel;
    return '<button type="button" class="iq-item' + (it.status === 'New' ? ' is-new' : '') + (on ? ' is-active' : '') + '" role="option" aria-selected="' + on + '" data-iq-open="' + it.id + '">' +
        '<span class="jc-avatar iq-avatar" aria-hidden="true">' + esc(initials(it.name)) + '</span>' +
        '<span class="iq-item-main">' +
            '<span class="iq-item-top"><span class="iq-item-name">' + esc(it.name) + '</span><span class="iq-item-time">' + esc(shortWhen(it.created)) + '</span></span>' +
            '<span class="iq-item-preview">' + esc(it.message.replace(/\s+/g, ' ')) + '</span>' +
            '<span class="iq-item-tags">' + statusBadge(it) + '</span>' +
        '</span></button>';
}
function renderList() {
    if (!S.items.length) { list.innerHTML = emptyHtml('fa-inbox', 'No inquiries yet', 'Questions sent from the website’s contact form show up here.'); return; }
    var shown = S.items.filter(matches);
    if (!shown.length) {
        list.innerHTML = S.q ? emptyHtml('fa-magnifying-glass', 'No matches', 'Try a different name or word.')
                       : (S.filter === 'open' ? emptyHtml('fa-circle-check', 'All caught up', 'Every inquiry has a reply.') : emptyHtml('fa-inbox', 'Nothing here yet', ''));
        return;
    }
    list.innerHTML = shown.map(itemHtml).join('');
}

// ── Conversation ─────────────────────────────────────────────
function headHtml(it) {
    var meta = [];
    if (it.email) meta.push('<a href="mailto:' + esc(it.email) + '">' + esc(it.email) + '</a>');
    if (it.phone) meta.push('<a href="tel:' + esc(it.phone.replace(/\s+/g, '')) + '">' + esc(it.phone) + '</a>');
    if (!it.branch) meta.push('<span>No branch chosen</span>');
    var main = it.status === 'Replied'
        ? '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-iq-act="reopen" aria-label="Move back to Needs reply" data-jc-tip="Move back to Needs reply"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i><span class="iq-act-label">Reopen</span></button>'
        : '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-iq-act="replied" aria-label="Mark as replied"><i class="fa-solid fa-check" aria-hidden="true"></i><span class="iq-act-label">Mark as replied</span></button>';
    return '<header class="iq-read-head">' +
        '<button type="button" class="jc-btn jc-btn--icon iq-back" data-iq-act="back" aria-label="Back to inquiries"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i></button>' +
        '<span class="jc-avatar iq-avatar iq-avatar--lg" aria-hidden="true">' + esc(initials(it.name)) + '</span>' +
        '<div class="iq-who"><div class="iq-who-name"><span>' + esc(it.name) + '</span>' + statusBadge(it) + '</div>' +
            '<div class="iq-who-meta">' + meta.join('<span class="iq-sep" aria-hidden="true">·</span>') + '</div></div>' +
        '<div class="iq-read-actions">' + main +
            '<button type="button" class="jc-btn jc-btn--icon" data-iq-act="delete" aria-label="Delete inquiry" data-jc-tip="Delete"><i class="fa-solid fa-trash-can" aria-hidden="true"></i></button>' +
        '</div></header>';
}
function threadHtml(it) {
    var ev = [{ t: it.created, html: '<div class="iq-msg iq-msg--in"><div class="iq-bubble">' + esc(it.message) + '</div>' +
                                     '<div class="iq-meta">' + esc(jcFormat.time(it.created)) + ' · Website form</div></div>' }];
    it.replies.forEach(function (r) {
        var sms = r.channel === 'SMS';
        ev.push({ t: r.created, html: '<div class="iq-msg iq-msg--out"><div class="iq-bubble">' + esc(r.message) + '</div>' +
            '<div class="iq-meta"><i class="fa-solid ' + (sms ? 'fa-comment-sms' : 'fa-envelope') + '" aria-hidden="true"></i>' +
            (sms ? 'SMS' : 'Email') + ' to ' + esc(r.to) + ' · ' + esc(r.by) + ' · ' + esc(jcFormat.time(r.created)) + '</div></div>' });
    });
    // Marked as replied without a reply from here (answered by phone, in person…)
    if (it.status === 'Replied' && it.repliedAt) {
        var at = toDate(it.repliedAt);
        var sent = at && it.replies.some(function (r) { var d = toDate(r.created); return d && d >= new Date(at.getTime() - 5000); });
        if (at && !sent) ev.push({ t: it.repliedAt, html: '<div class="iq-note"><i class="fa-solid fa-check" aria-hidden="true"></i>Marked as replied' +
                                                          (it.repliedBy ? ' by ' + esc(it.repliedBy) : '') + ' · ' + esc(jcFormat.time(at)) + '</div>' });
    }
    var html = '', lastDay = '';
    ev.forEach(function (e) {
        var d = toDate(e.t), k = d ? d.toDateString() : '';
        if (d && k !== lastDay) { html += '<div class="iq-day">' + esc(dayLabel(d)) + '</div>'; lastDay = k; }
        html += e.html;
    });
    return html;
}
function composeHtml(it) {
    var pills = ['Email', 'SMS'].map(function (c) {
        var st = it.channels[c];
        return '<button type="button" class="jc-pill" data-iq-ch="' + c + '" aria-pressed="false"' +
               (st.ok ? '' : ' aria-disabled="true" data-jc-tip="' + esc(st.why) + '"') + '>' +
               '<i class="fa-solid ' + (c === 'SMS' ? 'fa-comment-sms' : 'fa-envelope') + '" aria-hidden="true"></i>' + c +
               (st.ok || !st.off ? '' : ' <span class="iq-off">Off</span>') + '</button>';
    }).join('');
    return '<div class="iq-compose">' +
        '<div class="iq-compose-top"><div class="jc-pills iq-ch" role="group" aria-label="Reply by">' + pills + '</div><div class="iq-to" data-iq-to></div></div>' +
        '<textarea class="jc-input" data-iq-text rows="3" aria-label="Your reply" placeholder="Write a reply…"></textarea>' +
        '<div class="iq-compose-foot"><span class="iq-sig" data-iq-sig></span><span class="iq-count" data-iq-count-text></span>' +
            '<button type="button" class="jc-btn jc-btn--primary" data-iq-act="send"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i><span data-iq-send-label>Send</span></button></div>' +
    '</div>';
}
function renderRead() {
    var it = cur();
    box.classList.toggle('is-reading', !!it);
    if (!it) {
        read.innerHTML = '<div class="iq-read-empty">' + (S.items.length ? emptyHtml('fa-envelope-open-text', 'Select an inquiry', 'The message and your replies show here.') : '') + '</div>';
        return;
    }
    read.innerHTML = headHtml(it) + '<div class="iq-thread">' + threadHtml(it) + '</div>' + composeHtml(it);
    var ta = read.querySelector('[data-iq-text]');
    ta.value = draftFor(it);
    autosize(ta);
    var th = read.querySelector('.iq-thread'); th.scrollTop = th.scrollHeight;
    syncComposer();
}
// After a status change: new header + thread, the reply box (and what's typed in it) stays
function refreshRead() {
    var it = cur(), head = read.querySelector('.iq-read-head'), th = read.querySelector('.iq-thread');
    if (!it || !head || !th) { renderRead(); return; }
    head.outerHTML = headHtml(it);
    th.innerHTML = threadHtml(it); th.scrollTop = th.scrollHeight;
    syncComposer();
}
function syncComposer() {
    var it = cur(), ta = read.querySelector('[data-iq-text]');
    if (!it || !ta) return;
    var ch = channelFor(it), st = it.channels[ch];
    read.querySelectorAll('[data-iq-ch]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-iq-ch') === ch ? 'true' : 'false'); });
    read.querySelector('[data-iq-to]').innerHTML = st.ok
        ? 'To <b>' + esc(ch === 'SMS' ? it.phone : st.to) + '</b>'
        : '<span class="iq-why"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>' + esc(st.why) + '</span>';
    read.querySelector('[data-iq-sig]').innerHTML = '<i class="fa-solid fa-signature" aria-hidden="true"></i>' + esc((CFG.sig || {})[ch] || '');
    read.querySelector('[data-iq-send-label]').textContent = ch === 'SMS' ? 'Send SMS' : 'Send email';
    updateCount();
}
function updateCount() {
    var it = cur(), ta = read.querySelector('[data-iq-text]'), out = read.querySelector('[data-iq-count-text]'), btn = read.querySelector('[data-iq-act="send"]');
    if (!it || !ta || !out) return;
    var ch = channelFor(it), over = false, txt = '';
    if (ch === 'SMS') {
        var body = smsBody(ta.value), n = body ? smsLen(body + '\n' + CFG.sig.SMS) : 0, texts = smsTexts(n);
        over = texts > CFG.smsMax;
        txt = over ? 'Too long · ' + n + ' / ' + (CFG.smsMax * 153)
                   : plural(n ? texts : 1, 'text', 'texts') + ' · ' + n + ' / ' + (texts > 1 ? CFG.smsMax * 153 : 160);
        if (smsDrops(ta.value)) txt += ' · emoji/symbols left out';
    } else {
        var len = ta.value.trim().length;
        over = len > CFG.emailMax;
        if (len > CFG.emailMax - 300) txt = num(len) + ' / ' + num(CFG.emailMax);
    }
    out.textContent = txt;
    out.classList.toggle('is-over', over);
    if (btn && !S.busy) btn.disabled = over || !it.channels[ch].ok;
}
function autosize(ta) { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight + 2, 220) + 'px'; }

// ── State changes ────────────────────────────────────────────
function replace(item, full) {
    if (!item) return;
    for (var i = 0; i < S.items.length; i++) if (S.items[i].id === item.id) { S.items[i] = item; break; }
    renderCounts(); renderList();
    if (S.sel === item.id) { if (full) renderRead(); else refreshRead(); }
}
function removeLocal(id) {
    S.items = S.items.filter(function (x) { return x.id !== id; });
    delete S.drafts[id]; delete S.channel[id];
    if (S.sel === id) S.sel = 0;
    renderCounts(); renderList(); renderRead();
}
function select(id) {
    var it = find(id); if (!it) return;
    S.sel = id;
    var wasNew = it.status === 'New';
    if (wasNew) it.status = 'Read';   // shown as opened right away; the server confirms below
    renderCounts(); renderList(); renderRead();
    if (box.classList.contains('is-reading') && window.matchMedia('(max-width: 991.98px)').matches) window.scrollTo({ top: 0, behavior: 'instant' });
    if (!wasNew) return;
    post({ action: 'open', id: id }).then(function (res) {
        if (res.gone) { removeLocal(id); jcToast(res.message, 'warning'); return; }
        if (res.success) { replace(res.item, false); bell(res.bell); }
    }).catch(function () {});
}
function setFilter(f) {
    S.filter = f;
    root.querySelectorAll('[data-iq-filter]').forEach(function (b) { b.setAttribute('aria-selected', b.getAttribute('data-iq-filter') === f ? 'true' : 'false'); });
    renderList();
}
function setChannel(c) {
    var it = cur(); if (!it) return;
    if (!it.channels[c].ok) { jcToast(it.channels[c].why, 'warning'); return; }
    S.channel[it.id] = c;
    syncComposer();
    var ta = read.querySelector('[data-iq-text]'); if (ta) ta.focus();
}
function send(btn) {
    var it = cur(), ta = read.querySelector('[data-iq-text]');
    if (!it || !ta || S.busy) return;
    var ch = channelFor(it), st = it.channels[ch], text = ta.value.trim();
    if (!st.ok) { jcToast(st.why, 'warning'); return; }
    if (!text || text === greeting(it).trim() || (ch === 'SMS' && !smsBody(text))) { jcToast('Write your reply first.', 'warning'); ta.focus(); return; }
    var id = it.id;
    S.busy = true; ta.readOnly = true; jcBtnLoading(btn, true);
    function done() { S.busy = false; ta.readOnly = false; jcBtnLoading(btn, false); updateCount(); }
    post({ action: 'reply', id: id, channel: ch, message: text }).then(function (res) {
        done();
        if (res.gone) { removeLocal(id); jcToast(res.message, 'warning'); return; }
        if (!res.success) { if (res.item) replace(res.item, false); jcToast(res.message || 'The reply could not be sent.', 'error'); return; }
        S.drafts[id] = '';
        replace(res.item, S.sel === id);
        bell(res.bell);
        jcToast(res.message, 'success');
    }).catch(function () {
        done();
        jcToast('No answer from the server — the reply may not have gone out. Reload the page and check the conversation before sending again.', 'error');
    });
}
function setReplied(on, btn) {
    var it = cur(); if (!it) return;
    jcBtnLoading(btn, true);
    post({ action: on ? 'mark_replied' : 'reopen', id: it.id }).then(function (res) {
        jcBtnLoading(btn, false);
        if (res.gone) { removeLocal(it.id); jcToast(res.message, 'warning'); return; }
        if (!res.success) { jcToast(res.message || 'Could not update the inquiry.', 'error'); return; }
        replace(res.item, false); bell(res.bell);
        jcToast(res.message, 'success');
    }).catch(function () { jcBtnLoading(btn, false); jcToast('Network error. Please try again.', 'error'); });
}
function del() {
    var it = cur(); if (!it) return;
    var id = it.id;
    jcConfirm({ title: 'Delete this inquiry?', text: 'It is removed for everyone in your branch, together with its replies. This can’t be undone.',
                confirmText: 'Delete', variant: 'danger' }).then(function (ok) {
        if (!ok) return;
        post({ action: 'delete', id: id }).then(function (res) {
            if (!res.success && !res.gone) { jcToast(res.message || 'Could not delete the inquiry.', 'error'); return; }
            removeLocal(id); bell(res.bell);
            jcToast(res.success ? res.message : 'This inquiry was already deleted.', 'success');
        }).catch(function () { jcToast('Network error. Please try again.', 'error'); });
    });
}

// ── Events (delegated: the panes re-render) ──────────────────
root.addEventListener('click', function (e) {
    var t = e.target.closest('[data-iq-open], [data-iq-filter], [data-iq-ch], [data-iq-act]');
    if (!t || !root.contains(t)) return;
    if (t.hasAttribute('data-iq-open')) { select(parseInt(t.getAttribute('data-iq-open'), 10)); return; }
    if (t.hasAttribute('data-iq-filter')) { setFilter(t.getAttribute('data-iq-filter')); return; }
    if (t.hasAttribute('data-iq-ch')) { setChannel(t.getAttribute('data-iq-ch')); return; }
    var act = t.getAttribute('data-iq-act');
    if (act === 'send') send(t);
    else if (act === 'replied') setReplied(true, t);
    else if (act === 'reopen') setReplied(false, t);
    else if (act === 'delete') del();
    else if (act === 'back') { S.sel = 0; renderList(); renderRead(); }
    else if (act === 'clear-search') { var s = document.getElementById('iqSearch'); s.value = ''; S.q = ''; t.hidden = true; renderList(); s.focus(); }
});
root.addEventListener('input', function (e) {
    if (e.target.hasAttribute('data-iq-text')) {
        var it = cur(); if (it) S.drafts[it.id] = e.target.value;
        autosize(e.target); updateCount();
    } else if (e.target.id === 'iqSearch') {
        S.q = e.target.value.trim().toLowerCase();
        var c = root.querySelector('[data-iq-act="clear-search"]'); if (c) c.hidden = !e.target.value;
        renderList();
    }
});
root.addEventListener('keydown', function (e) {
    // Ctrl/Cmd + Enter sends; ↑ / ↓ move through the list
    if (e.target.hasAttribute && e.target.hasAttribute('data-iq-text') && e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
        e.preventDefault();
        var b = read.querySelector('[data-iq-act="send"]'); if (b && !b.disabled) send(b);
        return;
    }
    var item = e.target.closest && e.target.closest('.iq-item');
    if (item && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
        e.preventDefault();
        var next = e.key === 'ArrowDown' ? item.nextElementSibling : item.previousElementSibling;
        if (next && next.classList.contains('iq-item')) next.focus();
    }
});

renderCounts();
renderList();
if (CFG.open && find(CFG.open)) select(CFG.open); else renderRead();
})();
</script>
