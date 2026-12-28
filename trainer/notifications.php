<?php
// ============================================
// TRAINER NOTIFICATIONS — the trainer's inbox (an SPA fragment dashboard.php
// loads into #content-area) and the JSON endpoints it and the header bell use.
// Rows are built in notification_helpers.php. Announcements are posted from
// project_manager/communications.php and brand_ambassador/notifications.php.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once __DIR__ . '/notification_helpers.php';

$session = Session::getInstance();
$auth    = Auth::getInstance();
$auth->requireRole(['trainer']);

$user_id = $session->getUserId();
$db      = Database::getInstance();

// Actions post ids as "4,7,9" (a lone notification_id is a list of one).
// Every query they feed is also scoped to this user, so foreign ids simply
// match nothing.
function jcNotifIdList($raw) {
    return array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$raw)))));
}
// Runs "$sql AND notification_id IN (…)" with :uid and each id bound.
function jcNotifRunForIds($db, $sql, $user_id, array $ids) {
    $q = $db->query($sql . " AND notification_id IN (" .
        implode(',', array_map(function($i) { return ":id{$i}"; }, array_keys($ids))) . ")");
    $q->bind(':uid', $user_id);
    foreach ($ids as $i => $id) { $q->bind(":id{$i}", $id); }
    return $q->execute();
}

// ── AJAX: Mark notification(s) read ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_notif_read') {
    header('Content-Type: application/json');
    try {
        if (!empty($_POST['all'])) {
            $db->query("UPDATE notifications SET status='Read', read_at=NOW()
                        WHERE user_id=:uid AND notification_type='In-App' AND status != 'Read'")
               ->bind(':uid', $user_id)->execute();
        } else {
            $ids = jcNotifIdList($_POST['ids'] ?? ($_POST['notification_id'] ?? ''));
            if (!empty($ids)) {
                jcNotifRunForIds($db, "UPDATE notifications SET status='Read', read_at=NOW()
                                       WHERE user_id=:uid AND notification_type='In-App' AND status != 'Read'", $user_id, $ids);
            }
        }
        echo json_encode(['success'=>true]);
    } catch (Exception $e) {
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

// ── AJAX: Delete notification(s) ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_notif') {
    header('Content-Type: application/json');
    try {
        $ids = jcNotifIdList($_POST['ids'] ?? ($_POST['notification_id'] ?? ''));
        if (!empty($ids)) {
            jcNotifRunForIds($db, "DELETE FROM notifications WHERE user_id=:uid AND notification_type='In-App'", $user_id, $ids);
        }
        echo json_encode(['success'=>true]);
    } catch (Exception $e) {
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

// ── AJAX: Pulse — the header bell's cheap 60s "anything new?" check ──────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'poll_unread') {
    header('Content-Type: application/json');
    try {
        $pulse = jcTrainerNotifPulse($db, $user_id);
        echo json_encode(['success'=>true, 'unread_count'=>$pulse['unread'], 'latest_id'=>$pulse['latest']]);
    } catch (Exception $e) {
        echo json_encode(['success'=>false]);
    }
    exit;
}

// ── AJAX: Feed — rows for the inbox's live poll and the bell's list ──────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'feed') {
    header('Content-Type: application/json');
    try {
        $pulse = jcTrainerNotifPulse($db, $user_id);
        echo json_encode([
            'success'   => true,
            'items'     => jcTrainerInbox($db, $user_id, (int)($_GET['limit'] ?? 200)),
            'unread'    => $pulse['unread'],
            'latest_id' => $pulse['latest'],
            'now'       => time(),
            'today'     => date('Y-m-d'),
            'yesterday' => date('Y-m-d', strtotime('-1 day')),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Exception $e) {
        echo json_encode(['success'=>false]);
    }
    exit;
}

// ── Page data ────────────────────────────────────────────────────────────
// Nothing is auto-marked read on load; opening a row (or its action) does that.
$tn_json = json_encode([
    'items'     => jcTrainerInbox($db, $user_id),
    'cats'      => jcTrainerNotifCategories(),
    'now'       => time(),
    'today'     => date('Y-m-d'),
    'yesterday' => date('Y-m-d', strtotime('-1 day')),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
?>

<!-- ═══════════════════════════════════════════════════════════
     TRAINER VIEW — notification inbox
     Rows are rendered client-side from $tn_json (jcTrainerInbox(); the
     live poll gets the same shape from ?action=feed). The SPA re-injects
     this fragment on every visit, so ids are tn-prefixed and every
     listener is delegated to #tnRoot.
     ═══════════════════════════════════════════════════════════ -->
<div class="tn" id="tnRoot">
    <header class="tn-head">
        <div class="tn-head-text">
            <div class="tn-head-ico">
                <i class="fas fa-bell"></i>
                <span class="tn-head-badge" id="tnHeadBadge" hidden></span>
            </div>
            <div>
                <h2 class="tn-title">Notifications <span class="tn-live" title="New notifications appear here automatically"><i></i>Live</span></h2>
                <p class="tn-sub" id="tnSub">&nbsp;</p>
            </div>
        </div>
        <div class="tn-head-acts">
            <button type="button" class="tn-btn" data-act="mark-all"><i class="fas fa-check-double"></i><span>Mark all read</span></button>
            <button type="button" class="tn-btn" data-act="select-mode" aria-pressed="false"><i class="far fa-square-check"></i><span>Select</span></button>
        </div>
    </header>

    <div class="tn-cats" id="tnCats" role="group" aria-label="Filter notifications"></div>

    <section class="tn-panel" aria-label="Notification list">
        <div class="tn-bar">
            <label class="tn-search">
                <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" id="tnSearch" placeholder="Search notifications" autocomplete="off" aria-label="Search notifications">
            </label>
            <div class="tn-seg" role="group" aria-label="Sort notifications">
                <button type="button" data-sort="new" aria-pressed="true"><i class="fas fa-arrow-down-wide-short"></i>Newest</button>
                <button type="button" data-sort="old" aria-pressed="false"><i class="fas fa-arrow-up-wide-short"></i>Oldest</button>
                <button type="button" data-sort="type" aria-pressed="false"><i class="fas fa-layer-group"></i>By type</button>
            </div>
        </div>
        <div class="tn-selbar">
            <label class="tn-selall">
                <input type="checkbox" id="tnSelAll" aria-label="Select all shown">
                <span id="tnSelCount">Select all</span>
            </label>
            <div class="tn-selbar-acts">
                <button type="button" class="tn-btn tn-btn-sm" data-act="sel-read" aria-label="Mark selected as read"><i class="fas fa-check"></i><span>Mark read</span></button>
                <button type="button" class="tn-btn tn-btn-sm is-danger" data-act="sel-del" aria-label="Delete selected"><i class="fas fa-trash-can"></i><span>Delete</span></button>
                <button type="button" class="tn-btn tn-btn-sm is-ghost" data-act="sel-done">Done</button>
            </div>
        </div>
        <div class="tn-list" id="tnList"></div>
    </section>
    <div class="tn-sr" id="tnAnnounce" aria-live="polite"></div>
</div>

<style>
.tn {
    --tn-red: var(--red, #dc3545);        --tn-red-bg: var(--red-soft, #fff1f0);
    --tn-blue: #1c7ed6;                   --tn-blue-bg: #e7f5ff;
    --tn-orange: #e8590c;                 --tn-orange-bg: #fff4e6;
    --tn-green: #2f9e44;                  --tn-green-bg: #ebfbee;
    --tn-purple: #6741d9;                 --tn-purple-bg: #f3f0ff;
    --tn-teal: #0c8599;                   --tn-teal-bg: #e3fafc;
    --tn-track: rgba(16,24,40,.07);
    padding-bottom: 64px; /* clear the floating chat button */
}
[data-theme="dark"] .tn {
    --tn-red: #ff6b6b;    --tn-red-bg: rgba(255,107,107,.13);
    --tn-blue: #74c0fc;   --tn-blue-bg: rgba(116,192,252,.13);
    --tn-orange: #ffa94d; --tn-orange-bg: rgba(255,169,77,.13);
    --tn-green: #69db7c;  --tn-green-bg: rgba(105,219,124,.13);
    --tn-purple: #b197fc; --tn-purple-bg: rgba(177,151,252,.15);
    --tn-teal: #66d9e8;   --tn-teal-bg: rgba(102,217,232,.13);
    --tn-track: rgba(255,255,255,.09);
}
.tn [data-tone="ink"]    { --tone: var(--text);       --tone-bg: var(--surface-2); }
.tn [data-tone="red"]    { --tone: var(--tn-red);     --tone-bg: var(--tn-red-bg); }
.tn [data-tone="blue"]   { --tone: var(--tn-blue);    --tone-bg: var(--tn-blue-bg); }
.tn [data-tone="orange"] { --tone: var(--tn-orange);  --tone-bg: var(--tn-orange-bg); }
.tn [data-tone="green"]  { --tone: var(--tn-green);   --tone-bg: var(--tn-green-bg); }
.tn [data-tone="purple"] { --tone: var(--tn-purple);  --tone-bg: var(--tn-purple-bg); }
.tn [data-tone="teal"]   { --tone: var(--tn-teal);    --tone-bg: var(--tn-teal-bg); }
.tn [data-tone="gray"]   { --tone: var(--text-muted); --tone-bg: var(--surface-2); }
.tn-sr {
    position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px;
    overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; border: 0;
}

/* ── Header ── */
.tn-head {
    display: flex; align-items: center; justify-content: space-between;
    gap: var(--jc-space-4); flex-wrap: wrap; margin-bottom: var(--jc-space-5);
}
.tn-head-text { display: flex; align-items: center; gap: 14px; min-width: 0; }
.tn-head-ico {
    position: relative; width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--tn-red-bg); color: var(--tn-red); font-size: 18px;
}
.tn-head-badge {
    position: absolute; top: -6px; right: -7px;
    min-width: 20px; height: 20px; padding: 0 5px; border-radius: 10px;
    display: flex; align-items: center; justify-content: center;
    background: var(--tn-red); color: #fff; border: 2px solid var(--bg);
    font-size: 10.5px; font-weight: 700; font-variant-numeric: tabular-nums;
}
.tn-head-badge[hidden] { display: none; }
.tn-title {
    display: flex; align-items: center; gap: 10px;
    font-size: var(--jc-fs-h2); font-weight: 700; color: var(--text); line-height: 1.2; margin: 0 0 2px;
}
.tn-live {
    display: inline-flex; align-items: center; gap: 6px;
    height: 22px; padding: 0 9px; border-radius: 11px;
    background: var(--tn-green-bg); color: var(--tn-green);
    font-size: 11px; font-weight: 700; letter-spacing: .02em;
}
.tn-live i { width: 6px; height: 6px; border-radius: 50%; background: currentColor; animation: tnPulse 2s ease-in-out infinite; }
@keyframes tnPulse { 0%,100% { opacity: 1; } 50% { opacity: .3; } }
.tn-sub { font-size: 13px; color: var(--text-muted); margin: 0; }
.tn-sub b { color: var(--text); font-weight: 600; }
.tn-sub .tn-sub-new { color: var(--tn-red); font-weight: 600; }
.tn-head-acts { display: flex; gap: var(--jc-space-2); }

.tn-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    height: 38px; padding: 0 14px; border-radius: 10px;
    border: 1px solid var(--border); background: var(--surface); color: var(--text);
    font: inherit; font-size: 13px; font-weight: 600; white-space: nowrap; cursor: pointer;
    transition: background .15s ease, border-color .15s ease, color .15s ease, opacity .15s ease;
}
.tn-btn i { font-size: 12.5px; color: var(--text-muted); transition: color .15s ease; }
.tn-btn:hover:not(:disabled) { background: var(--surface-2); border-color: var(--border-strong, var(--border)); }
.tn-btn:disabled { opacity: .45; cursor: default; }
.tn-btn[aria-pressed="true"] { background: var(--text); border-color: var(--text); color: var(--surface); }
.tn-btn[aria-pressed="true"] i { color: inherit; }
.tn-btn-sm { height: 34px; padding: 0 12px; font-size: 12.5px; }
.tn-btn.is-danger:not(:disabled) { background: var(--tn-red); border-color: var(--tn-red); color: #fff; }
.tn-btn.is-danger:not(:disabled) i { color: inherit; }
.tn-btn.is-danger:hover:not(:disabled) { background: var(--red-dark, #c82333); border-color: var(--red-dark, #c82333); }
.tn-btn.is-ghost { border-color: transparent; background: transparent; }
.tn-btn:focus-visible, .tn-cat:focus-visible, .tn-seg button:focus-visible,
.tn-ibtn:focus-visible, .tn-cta:focus-visible { outline: 2px solid var(--tn-red); outline-offset: 2px; }

/* ── Category tiles (filters) ── */
.tn-cats {
    display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 10px; margin-bottom: var(--jc-space-4);
}
.tn-cat {
    position: relative; min-width: 0;
    display: flex; flex-direction: column; align-items: flex-start; gap: 10px;
    padding: 12px 14px; border-radius: 14px;
    border: 1px solid var(--border); background: var(--surface); color: var(--text);
    font: inherit; text-align: left; cursor: pointer;
    transition: border-color .15s ease, background .15s ease, box-shadow .15s ease, transform .15s ease;
}
.tn-cat:hover { transform: translateY(-1px); box-shadow: var(--shadow-sm); }
.tn-cat-ico {
    width: 32px; height: 32px; border-radius: 9px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--tone-bg); color: var(--tone); font-size: 13px;
    transition: background .15s ease, color .15s ease;
}
.tn-cat-txt { display: flex; flex-direction: column; gap: 2px; min-width: 0; max-width: 100%; line-height: 1.15; }
.tn-cat-txt b { font-size: 20px; font-weight: 700; font-variant-numeric: tabular-nums; }
.tn-cat-txt small { font-size: 12px; font-weight: 500; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tn-cat-new {
    position: absolute; top: 12px; right: 12px;
    height: 20px; padding: 0 8px; border-radius: 10px;
    display: flex; align-items: center;
    background: var(--tn-red); color: #fff; font-size: 10.5px; font-weight: 700; white-space: nowrap;
}
.tn-cat[aria-pressed="true"] { border-color: var(--tone); background: var(--tone-bg); box-shadow: 0 0 0 1px var(--tone) inset; }
.tn-cat[aria-pressed="true"] .tn-cat-ico { background: var(--tone); color: var(--surface); }
.tn-cat[data-tone="ink"][aria-pressed="true"] { box-shadow: none; }
.tn-cat-bar {
    display: flex; gap: 2px; width: 100%; height: 5px; margin-top: 2px;
    border-radius: 3px; overflow: hidden; background: var(--tn-track);
}
.tn-cat-bar i { display: block; height: 100%; border-radius: 3px; background: var(--tone); transition: width .3s ease; }
.tn-cat-bar.is-stack i { flex: 1 1 0; min-width: 5px; }

/* ── Panel + toolbar ── */
.tn-panel { background: var(--surface); border: 1px solid var(--border); border-radius: 16px; box-shadow: var(--shadow-sm); }
.tn-bar, .tn-selbar {
    display: flex; align-items: center; gap: var(--jc-space-3);
    padding: 12px; border-bottom: 1px solid var(--border);
}
.tn-search {
    flex: 1; min-width: 0; display: flex; align-items: center; gap: 10px;
    height: 40px; padding: 0 14px; margin: 0; border-radius: 10px;
    background: var(--surface-2); border: 1px solid transparent; cursor: text;
    transition: border-color .15s ease, background .15s ease, box-shadow .15s ease;
}
.tn-search:focus-within { background: var(--surface); border-color: var(--tn-red); box-shadow: 0 0 0 3px var(--tn-red-bg); }
.tn-search i { font-size: 13px; color: var(--text-light); }
.tn-search input {
    flex: 1; min-width: 0; border: 0; outline: 0; background: transparent; padding: 0;
    font: inherit; font-size: 13.5px; color: var(--text);
}
.tn-search input::placeholder { color: var(--text-light); }
.tn-seg { display: inline-flex; gap: 2px; padding: 3px; border-radius: 10px; background: var(--surface-2); flex-shrink: 0; }
.tn-seg button {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    height: 34px; padding: 0 12px; border: 0; border-radius: 8px; background: transparent;
    font: inherit; font-size: 12.5px; font-weight: 600; color: var(--text-muted); white-space: nowrap; cursor: pointer;
    transition: background .15s ease, color .15s ease, box-shadow .15s ease;
}
.tn-seg button i { font-size: 11.5px; }
.tn-seg button:hover { color: var(--text); }
.tn-seg button[aria-pressed="true"] { background: var(--surface); color: var(--text); box-shadow: 0 1px 2px rgba(16,24,40,.08), 0 1px 3px rgba(16,24,40,.06); }

.tn-selbar {
    display: none; justify-content: space-between;
    position: sticky; top: 0; z-index: 5;
    background: var(--surface); border-radius: 16px 16px 0 0;
}
.tn.is-selecting .tn-bar { display: none; }
.tn.is-selecting .tn-selbar { display: flex; }
.tn-selall { display: flex; align-items: center; gap: 10px; margin: 0; padding-left: 6px; font-size: 13.5px; font-weight: 600; color: var(--text); cursor: pointer; font-variant-numeric: tabular-nums; }
.tn-selall input, .tn-check input { width: 18px; height: 18px; margin: 0; accent-color: var(--tn-red); cursor: pointer; }
.tn-selbar-acts { display: flex; gap: var(--jc-space-2); }

/* ── List ── */
.tn-list { border-radius: 0 0 16px 16px; overflow: hidden; }
.tn-group-h {
    display: flex; align-items: center; gap: 8px; margin: 0;
    padding: 16px 18px 6px;
    font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted);
}
.tn-group-h span { font-weight: 600; letter-spacing: 0; color: var(--text-light); font-variant-numeric: tabular-nums; }

.tn-row {
    position: relative; display: flex; align-items: flex-start; gap: 14px;
    padding: 14px 18px; cursor: pointer;
    transition: background .15s ease, opacity .2s ease, transform .2s ease;
}
.tn-row + .tn-row::before {
    content: ''; position: absolute; top: 0; left: 72px; right: 18px;
    height: 1px; background: var(--border);
}
.tn.is-selecting .tn-row + .tn-row::before { left: 104px; }
.tn-row:hover { background: var(--surface-2); }
.tn-row.is-unread { background: linear-gradient(90deg, var(--tn-red-bg), transparent 45%); }
.tn-row.is-unread:hover { background: var(--tn-red-bg); }
.tn-row.is-unread::after {
    content: ''; position: absolute; left: 0; top: 14px; bottom: 14px;
    width: 3px; border-radius: 0 3px 3px 0; background: var(--tn-red);
}
.tn-row.is-sel { background: var(--tn-red-bg); }
.tn-row.is-leaving { opacity: 0; transform: translateX(24px); }
.tn-row.is-new { animation: tnNew 1.8s ease; }
@keyframes tnNew { 0%, 35% { background: var(--tn-red-bg); } }

.tn-check { display: none; align-items: center; height: 40px; margin: 0; flex-shrink: 0; cursor: pointer; }
.tn.is-selecting .tn-check { display: flex; }
.tn-ico {
    width: 40px; height: 40px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--tone-bg); color: var(--tone); font-size: 15px;
}
.tn-body { flex: 1; min-width: 0; }
.tn-main {
    display: block; width: 100%; padding: 0; margin: 0; border: 0; background: none;
    font: inherit; color: inherit; text-align: left; cursor: pointer;
}
.tn-main:focus-visible { outline: 2px solid var(--tn-red); outline-offset: 4px; border-radius: 6px; }
.tn-line { display: flex; align-items: baseline; gap: 12px; }
.tn-subj {
    flex: 1; min-width: 0; font-size: 14px; font-weight: 600; color: var(--text);
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.tn-row.is-unread .tn-subj { font-weight: 700; }
.tn-time { flex-shrink: 0; font-size: 12px; color: var(--text-light); font-variant-numeric: tabular-nums; }
.tn-row.is-unread .tn-time { color: var(--tn-red); font-weight: 600; }
.tn-msg {
    display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
    margin-top: 3px; font-size: 13px; line-height: 1.5; color: var(--text-muted);
    overflow-wrap: anywhere;
}
.tn-row.is-open .tn-subj { white-space: normal; }
.tn-row.is-open .tn-msg { display: block; white-space: pre-line; color: var(--text-2, var(--text)); }
.tn-meta { display: flex; align-items: center; flex-wrap: wrap; gap: 6px 10px; margin-top: 8px; }
.tn-tag {
    display: inline-flex; align-items: center; gap: 5px; height: 22px; padding: 0 9px; border-radius: 20px;
    background: var(--tone-bg); color: var(--tone); font-size: 11.5px; font-weight: 600;
}
.tn-tag i { font-size: 10px; }
.tn-tag.is-prio { font-weight: 700; }
.tn-tag.is-prio[data-tone="red"] { background: var(--tone); color: #fff; }
.tn-from { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: var(--text-muted); }
.tn-av {
    width: 20px; height: 20px; border-radius: 50%; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--tn-red); color: #fff; font-size: 9px; font-weight: 700; letter-spacing: .02em;
}
.tn-note { display: inline-flex; align-items: center; gap: 5px; font-size: 11.5px; color: var(--text-muted); }
.tn-note i { font-size: 10px; color: var(--text-light); }
.tn-cta {
    display: inline-flex; align-items: center; gap: 6px; margin-left: auto;
    height: 28px; padding: 0 12px; border-radius: 8px;
    border: 1px solid var(--tone); background: transparent; color: var(--tone);
    font: inherit; font-size: 12px; font-weight: 600; white-space: nowrap; cursor: pointer;
    transition: background .15s ease, color .15s ease;
}
.tn-cta i { font-size: 10.5px; transition: transform .15s ease; }
.tn-cta:hover { background: var(--tone); color: var(--surface); }
.tn-cta:hover i { transform: translateX(2px); }

/* Floating mini-toolbar over the timestamp, so rows stay aligned. */
.tn-acts {
    position: absolute; top: 9px; right: 12px; z-index: 1;
    display: flex; gap: 2px; padding: 2px; border-radius: 10px;
    background: var(--surface); border: 1px solid var(--border); box-shadow: var(--shadow-sm);
    opacity: 0; pointer-events: none; transition: opacity .15s ease;
}
.tn-row:hover .tn-acts, .tn-row:focus-within .tn-acts, .tn-row.is-open .tn-acts { opacity: 1; pointer-events: auto; }
.tn-row:hover .tn-time, .tn-row:focus-within .tn-time, .tn-row.is-open .tn-time { visibility: hidden; }
.tn.is-selecting .tn-row .tn-time { visibility: visible; }
.tn.is-selecting .tn-acts { display: none; }
.tn-ibtn {
    width: 32px; height: 32px; border-radius: 8px; border: 1px solid transparent;
    display: flex; align-items: center; justify-content: center;
    background: transparent; color: var(--text-muted); font-size: 12.5px; cursor: pointer;
    transition: background .15s ease, color .15s ease, border-color .15s ease;
}
.tn-ibtn:hover { background: var(--surface-2); color: var(--text); }
.tn-ibtn.is-danger:hover { color: var(--tn-red); }

.tn-foot {
    display: flex; align-items: center; justify-content: center; gap: 6px;
    padding: 12px 18px 14px; border-top: 1px solid var(--border);
    font-size: 12.5px; color: var(--text-muted);
}
.tn-foot b { color: var(--text); }
.tn-link { border: 0; background: none; padding: 0; font: inherit; font-weight: 600; color: var(--tn-red); cursor: pointer; }
.tn-link:hover { text-decoration: underline; }

.tn-empty { text-align: center; padding: 56px 20px 60px; }
.tn-empty-ico {
    width: 64px; height: 64px; margin: 0 auto 14px; border-radius: 20px;
    display: flex; align-items: center; justify-content: center;
    background: var(--tn-red-bg); color: var(--tn-red); font-size: 24px;
}
.tn-empty h4 { font-size: 16px; font-weight: 700; color: var(--text); margin: 0 0 4px; }
.tn-empty p { font-size: 13px; color: var(--text-muted); margin: 0 auto; max-width: 360px; }
.tn-empty .tn-btn { margin-top: 16px; }

@media (max-width: 640px) {
    .tn-head { margin-bottom: var(--jc-space-4); }
    .tn-head-acts { width: 100%; }
    .tn-head-acts .tn-btn { flex: 1; }
    .tn-cats { display: flex; overflow-x: auto; padding-top: 6px; margin-top: -6px; scrollbar-width: none; }
    .tn-cats::-webkit-scrollbar { display: none; }
    .tn-cat { flex: 0 0 auto; flex-direction: row; align-items: center; padding: 7px 12px 7px 7px; border-radius: 12px; gap: 8px; }
    .tn-cat:hover { transform: none; }
    .tn-cat-ico { width: 28px; height: 28px; border-radius: 8px; font-size: 12px; }
    .tn-cat-txt { flex-direction: row-reverse; align-items: baseline; gap: 6px; }
    .tn-cat-txt b { font-size: 14px; }
    .tn-cat-txt small { font-size: 13px; font-weight: 600; color: var(--text); }
    .tn-cat-new { top: -6px; right: -4px; height: 18px; padding: 0 6px; }
    .tn-cat-new-l { display: none; }
    .tn-cat-bar { display: none; }
    .tn-bar { flex-direction: column; align-items: stretch; }
    .tn-seg { display: flex; }
    .tn-seg button { flex: 1; padding: 0 8px; }
    .tn-selbar .tn-btn span { display: none; }
    .tn-selbar .tn-btn { width: 34px; padding: 0; }
    .tn-selbar .tn-btn.is-ghost { width: auto; padding: 0 10px; }
    .tn-group-h { padding: 14px 14px 6px; }
    .tn-row { padding: 12px 14px; gap: 12px; }
    .tn-row + .tn-row::before { left: 62px; right: 14px; }
    .tn.is-selecting .tn-row + .tn-row::before { left: 92px; }
    .tn-ico { width: 36px; height: 36px; border-radius: 10px; font-size: 14px; }
    .tn-check { height: 36px; }
    .tn-acts { display: none; }
    .tn-row.is-open .tn-acts { display: flex; }
    .tn-cta { margin-left: 0; }
}
@media (prefers-reduced-motion: reduce) {
    .tn-row, .tn-cat { transition: none; }
    .tn-row.is-new, .tn-live i { animation: none; }
    .tn-cat:hover { transform: none; }
}
</style>

<script>
(function () {
    var root = document.getElementById('tnRoot');
    if (!root) return;

    var DATA  = <?= $tn_json ?>;
    var CATS  = DATA.cats;
    var items = DATA.items;
    var skew  = Date.now() - DATA.now * 1000;   // client clock minus server clock
    var SORT_KEY = 'jcf-trainer-notif-sort';
    var PRIO_TILE = { label: 'Priority', icon: 'fa-triangle-exclamation', tone: 'orange' };

    var state = {
        filter: 'all',     // 'all' | 'unread' | 'priority' | a category key
        sort: 'new',       // 'new' | 'old' | 'type'
        q: '',
        selecting: false,
        selected: {},      // k => true
        open: {}           // k => true
    };
    try {
        var saved = localStorage.getItem(SORT_KEY);
        if (saved === 'new' || saved === 'old' || saved === 'type') state.sort = saved;
    } catch (e) {}

    var els = {
        sub:      root.querySelector('#tnSub'),
        badge:    root.querySelector('#tnHeadBadge'),
        cats:     root.querySelector('#tnCats'),
        list:     root.querySelector('#tnList'),
        search:   root.querySelector('#tnSearch'),
        announce: root.querySelector('#tnAnnounce'),
        markAll:  root.querySelector('[data-act="mark-all"]'),
        select:   root.querySelector('[data-act="select-mode"]'),
        selAll:   root.querySelector('#tnSelAll'),
        selCount: root.querySelector('#tnSelCount'),
        selRead:  root.querySelector('[data-act="sel-read"]'),
        selDel:   root.querySelector('[data-act="sel-del"]')
    };

    // ── helpers ────────────────────────────────────────────────────
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function plural(n, word) { return n + ' ' + word + (n === 1 ? '' : 's'); }
    function initials(name) {
        return name.split(/\s+/).filter(Boolean).slice(0, 2).map(function (w) { return w[0]; }).join('').toUpperCase();
    }
    function nowSec() { return (Date.now() - skew) / 1000; }
    function byK(k) { for (var i = 0; i < items.length; i++) if (items[i].k === k) return items[i]; return null; }
    function unreadCount() { return items.filter(function (n) { return n.unread; }).length; }
    function selectedItems() { return items.filter(function (n) { return state.selected[n.k]; }); }
    function keysOf(list) { return list.map(function (n) { return n.k; }); }

    function relTime(n) {
        var s = Math.max(0, nowSec() - n.ts);
        if (s < 60)     return 'Just now';
        if (s < 3600)   return Math.floor(s / 60) + 'm ago';
        if (s < 86400)  return Math.floor(s / 3600) + 'h ago';
        if (s < 604800) return Math.floor(s / 86400) + 'd ago';
        return n.date;
    }
    function period(n) {
        if (n.day === DATA.today)     return 'Today';
        if (n.day === DATA.yesterday) return 'Yesterday';
        if (nowSec() - n.ts < 604800) return 'This week';
        return 'Earlier';
    }

    function post(fields) {
        var fd = new FormData();
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        return fetch('notifications.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            }).then(function (d) {
                if (!d.success) throw new Error(d.message || 'Request failed');
                return d;
            });
    }

    function toast(message, isError) {
        if (!window.Swal) return;
        Swal.fire({
            toast: true, position: 'top-end', icon: isError ? 'error' : 'success', title: message,
            showConfirmButton: false, timer: 2200, timerProgressBar: true,
            background: 'var(--surface)', color: 'var(--text)'
        });
    }
    function confirmDanger(title, text, confirmText) {
        if (!window.Swal) return Promise.resolve(window.confirm(text));
        return Swal.fire({
            title: title, text: text, icon: 'question', iconHtml: window.JC_CONFIRM_ICON,
            showCancelButton: true, confirmButtonColor: '#dc3545', cancelButtonColor: '#6c757d',
            confirmButtonText: confirmText, cancelButtonText: 'Cancel',
            background: 'var(--surface)', color: 'var(--text)'
        }).then(function (r) { return r.isConfirmed; });
    }

    // Keep the header bell, its dropdown and the sidebar badge in step.
    function syncShell(readIds, deletedIds) {
        if (typeof window.syncNotifState === 'function') {
            window.syncNotifState(unreadCount(), readIds, deletedIds);
        } else if (typeof window.refreshNotifBadge === 'function') {
            window.refreshNotifBadge();
        }
    }

    function go(page, title) {
        if (typeof window.loadContent === 'function') window.loadContent(page, title);
        else window.location.href = page;
    }

    // ── filtering / grouping ───────────────────────────────────────
    function visible() {
        var q = state.q.trim().toLowerCase();
        return items.filter(function (n) {
            if (state.filter === 'unread' && !n.unread) return false;
            if (state.filter === 'priority' && !n.prio) return false;
            if (CATS[state.filter] && n.cat !== state.filter) return false;
            if (q && [n.subject, n.message, CATS[n.cat].label, n.from, n.prio].join(' ').toLowerCase().indexOf(q) === -1) return false;
            return true;
        });
    }

    function grouped(list) {
        var sorted = list.slice().sort(function (a, b) {
            return state.sort === 'old' ? a.ts - b.ts || a.k - b.k : b.ts - a.ts || b.k - a.k;
        });
        var groups = [], at = {};
        sorted.forEach(function (n) {
            var key = state.sort === 'type' ? n.cat : period(n);
            if (!(key in at)) {
                at[key] = groups.length;
                groups.push({ key: key, label: state.sort === 'type' ? CATS[key].label : key, items: [] });
            }
            groups[at[key]].items.push(n);
        });
        if (state.sort === 'type') {
            var order = Object.keys(CATS);
            groups.sort(function (a, b) { return order.indexOf(a.key) - order.indexOf(b.key); });
        }
        return groups;
    }

    // ── rendering ──────────────────────────────────────────────────
    function renderHead() {
        var total = items.length, unread = unreadCount();
        els.sub.innerHTML = total === 0
            ? 'Nothing here yet'
            : '<b>' + plural(total, 'notification') + '</b> &middot; ' +
              (unread ? '<span class="tn-sub-new">' + unread + ' unread</span>' : 'all caught up');
        els.badge.textContent = unread > 99 ? '99+' : unread;
        els.badge.hidden = unread === 0;
        els.markAll.disabled = unread === 0;
        els.select.disabled = total === 0;
        els.select.setAttribute('aria-pressed', state.selecting ? 'true' : 'false');
        root.classList.toggle('is-selecting', state.selecting);
    }

    function renderCats() {
        var count = {}, fresh = {}, prio = 0, prioFresh = 0;
        items.forEach(function (n) {
            count[n.cat] = (count[n.cat] || 0) + 1;
            if (n.unread) fresh[n.cat] = (fresh[n.cat] || 0) + 1;
            if (n.prio) { prio++; if (n.unread) prioFresh++; }
        });
        var tiles = [
            { key: 'all',    label: 'All',    icon: 'fa-inbox',    tone: 'ink', count: items.length },
            { key: 'unread', label: 'Unread', icon: 'fa-envelope', tone: 'red', count: unreadCount() }
        ];
        if (prio) tiles.push({ key: 'priority', label: PRIO_TILE.label, icon: PRIO_TILE.icon, tone: PRIO_TILE.tone, count: prio, fresh: prioFresh });
        Object.keys(CATS).forEach(function (c) {
            if (count[c]) tiles.push({ key: c, label: CATS[c].label, icon: CATS[c].icon, tone: CATS[c].tone, count: count[c], fresh: fresh[c] || 0 });
        });
        // A tile whose last item was just deleted falls back to All.
        if (!tiles.some(function (t) { return t.key === state.filter; })) state.filter = 'all';

        // Each tile carries a share-of-inbox bar; the All tile's bar is the
        // category mix, stacked in category colours.
        var total = items.length;
        var present = Object.keys(CATS).filter(function (c) { return count[c]; });
        function barHtml(t) {
            if (t.key === 'all') {
                return '<span class="tn-cat-bar is-stack" aria-hidden="true">' + present.map(function (c) {
                    return '<i data-tone="' + CATS[c].tone + '" style="flex-grow:' + count[c] + '"></i>';
                }).join('') + '</span>';
            }
            var pct = total ? t.count / total * 100 : 0;
            return '<span class="tn-cat-bar" aria-hidden="true"><i style="width:' + (t.count ? Math.max(pct, 4) : 0) + '%"></i></span>';
        }
        function tipOf(t) {
            if (t.key === 'all') {
                return plural(total, 'notification') + (present.length ? ': ' + present.map(function (c) { return count[c] + ' ' + CATS[c].label; }).join(', ') : '');
            }
            var pct = total ? Math.round(t.count / total * 100) : 0;
            if (t.key === 'unread')   return t.count + ' of ' + total + ' unread (' + pct + '%)';
            if (t.key === 'priority') return t.count + ' marked Urgent or Important';
            return t.count + ' of ' + plural(total, 'notification') + ' (' + pct + '%)';
        }

        els.cats.innerHTML = tiles.map(function (t) {
            return '<button type="button" class="tn-cat" data-cat="' + t.key + '" data-tone="' + t.tone + '" aria-pressed="' + (t.key === state.filter) + '"' +
                    ' title="' + esc(tipOf(t)) + '">' +
                '<span class="tn-cat-ico"><i class="fas ' + t.icon + '"></i></span>' +
                '<span class="tn-cat-txt"><b>' + t.count + '</b><small>' + esc(t.label) + '</small></span>' +
                barHtml(t) +
                (t.fresh ? '<span class="tn-cat-new" title="' + plural(t.fresh, 'unread notification') + '">' + t.fresh + '<span class="tn-cat-new-l">&nbsp;new</span></span>' : '') +
            '</button>';
        }).join('');
    }

    function rowHtml(n) {
        var cat  = CATS[n.cat];
        var open = !!state.open[n.k], sel = !!state.selected[n.k];
        var meta = '';
        if (n.prio) {
            var urgent = n.prio === 'Urgent';
            meta += '<span class="tn-tag is-prio" data-tone="' + (urgent ? 'red' : 'orange') + '">' +
                        '<i class="fas ' + (urgent ? 'fa-bolt' : 'fa-circle-exclamation') + '"></i>' + esc(n.prio) + '</span>';
        }
        meta += '<span class="tn-tag">' + esc(cat.label) + '</span>';
        if (n.from) meta += '<span class="tn-from"><span class="tn-av" aria-hidden="true">' + esc(initials(n.from)) + '</span>' + esc(n.from) + '</span>';
        if (open)   meta += '<span class="tn-note"><i class="far fa-clock"></i>' + esc(n.when) + '</span>';
        if (n.cta)  meta += '<button type="button" class="tn-cta" data-cta>' + esc(n.cta.label) + '<i class="fas fa-arrow-right"></i></button>';

        return '<article class="tn-row' + (n.unread ? ' is-unread' : '') + (open ? ' is-open' : '') + (sel ? ' is-sel' : '') + (n.isNew ? ' is-new' : '') + '"' +
                ' data-k="' + n.k + '" data-tone="' + cat.tone + '">' +
            '<label class="tn-check"><input type="checkbox"' + (sel ? ' checked' : '') + ' aria-label="Select: ' + esc(n.subject) + '"></label>' +
            '<div class="tn-ico" aria-hidden="true"><i class="fas ' + n.icon + '"></i></div>' +
            '<div class="tn-body">' +
                '<button type="button" class="tn-main" aria-expanded="' + open + '">' +
                    '<span class="tn-line">' +
                        '<span class="tn-subj">' + (n.unread ? '<span class="tn-sr">Unread: </span>' : '') + esc(n.subject) + '</span>' +
                        '<time class="tn-time" title="' + esc(n.when) + '">' + esc(relTime(n)) + '</time>' +
                    '</span>' +
                    '<span class="tn-msg">' + esc(n.message) + '</span>' +
                '</button>' +
                '<div class="tn-meta">' + meta + '</div>' +
            '</div>' +
            '<div class="tn-acts">' +
                (n.unread ? '<button type="button" class="tn-ibtn" data-act="read" title="Mark as read" aria-label="Mark as read"><i class="fas fa-check"></i></button>' : '') +
                '<button type="button" class="tn-ibtn is-danger" data-act="del" title="Delete" aria-label="Delete"><i class="fas fa-trash-can"></i></button>' +
            '</div>' +
        '</article>';
    }

    function emptyHtml(icon, title, text, withReset) {
        return '<div class="tn-empty">' +
            '<div class="tn-empty-ico"><i class="fas ' + icon + '"></i></div>' +
            '<h4>' + title + '</h4><p>' + text + '</p>' +
            (withReset ? '<button type="button" class="tn-btn" data-act="reset"><i class="fas fa-inbox"></i>Show all notifications</button>' : '') +
        '</div>';
    }

    function renderList() {
        var list = visible();
        var shown = {};
        list.forEach(function (n) { shown[n.k] = true; });
        Object.keys(state.selected).forEach(function (k) { if (!shown[k]) delete state.selected[k]; });

        if (!items.length) {
            els.list.innerHTML = emptyHtml('fa-bell-slash', 'No notifications yet',
                'Announcements from management, new member assignments and schedule updates will show up here.', false);
        } else if (!list.length) {
            els.list.innerHTML = state.filter === 'unread' && !state.q.trim()
                ? emptyHtml('fa-circle-check', 'You’re all caught up', 'No unread notifications right now.', true)
                : emptyHtml('fa-magnifying-glass', 'No matches', 'Nothing fits that search or filter.', true);
        } else {
            els.list.innerHTML = grouped(list).map(function (g) {
                return '<section class="tn-group">' +
                    '<h3 class="tn-group-h">' + esc(g.label) + '<span>' + g.items.length + '</span></h3>' +
                    g.items.map(rowHtml).join('') +
                '</section>';
            }).join('') +
            (list.length < items.length
                ? '<div class="tn-foot">Showing <b>' + list.length + '</b> of ' + items.length + ' &middot; <button type="button" class="tn-link" data-act="reset">Show all</button></div>'
                : '');
        }
        renderSelBar(list);
    }

    function renderSelBar(list) {
        list = list || visible();
        var sel = selectedItems();
        els.selCount.textContent = sel.length ? sel.length + ' selected' : 'Select all';
        els.selAll.checked = list.length > 0 && sel.length === list.length;
        els.selAll.indeterminate = sel.length > 0 && sel.length < list.length;
        els.selRead.disabled = !sel.some(function (n) { return n.unread; });
        els.selDel.disabled = sel.length === 0;
    }

    function renderSort() {
        root.querySelectorAll('[data-sort]').forEach(function (b) {
            b.setAttribute('aria-pressed', b.dataset.sort === state.sort ? 'true' : 'false');
        });
    }

    function render() { renderCats(); renderHead(); renderList(); }

    function focusRow(k) {
        var btn = els.list.querySelector('.tn-row[data-k="' + k + '"] .tn-main');
        if (btn) btn.focus({ preventScroll: true });
    }

    // ── actions ────────────────────────────────────────────────────
    function markRead(list) {
        list = list.filter(function (n) { return n.unread; });
        if (!list.length) return;
        var ids = keysOf(list);
        list.forEach(function (n) { n.unread = false; });
        render();
        syncShell(ids, []);
        post({ action: 'mark_notif_read', ids: ids.join(',') }).catch(function () {
            list.forEach(function (n) { n.unread = true; });
            render();
            syncShell([], []);
            toast('Couldn’t update notifications', true);
        });
    }

    function markAll() {
        post({ action: 'mark_notif_read', all: '1' }).then(function () {
            var list = items.filter(function (n) { return n.unread; });
            list.forEach(function (n) { n.unread = false; });
            render();
            syncShell(keysOf(list), []);
            toast('All caught up');
        }).catch(function () { toast('Couldn’t mark notifications as read', true); });
    }

    function remove(list) {
        var ids = keysOf(list);
        return post({ action: 'delete_notif', ids: ids.join(',') }).then(function () {
            var gone = {};
            list.forEach(function (n) {
                gone[n.k] = true;
                delete state.selected[n.k];
                delete state.open[n.k];
                var row = els.list.querySelector('.tn-row[data-k="' + n.k + '"]');
                if (row) row.classList.add('is-leaving');
            });
            return new Promise(function (resolve) {
                setTimeout(function () {
                    items = items.filter(function (n) { return !gone[n.k]; });
                    if (!items.length || !Object.keys(state.selected).length) state.selecting = false;
                    render();
                    syncShell([], ids);
                    resolve(list.length);
                }, 200);
            });
        });
    }

    // Re-rendering drops focus; hand it back for keyboard users only.
    function toggleOpen(n, fromKeyboard) {
        if (state.open[n.k]) {
            delete state.open[n.k];
            renderList();
        } else {
            state.open[n.k] = true;
            if (n.unread) markRead([n]); else renderList();
        }
        if (fromKeyboard) focusRow(n.k);
    }

    function setSelected(n, on) {
        if (on) state.selected[n.k] = true; else delete state.selected[n.k];
        var row = els.list.querySelector('.tn-row[data-k="' + n.k + '"]');
        if (row) {
            row.classList.toggle('is-sel', on);
            row.querySelector('.tn-check input').checked = on;
        }
        renderSelBar();
    }

    function runAction(act, n) {
        switch (act) {
            case 'read':
                if (n) markRead([n]);
                break;
            case 'del':
                if (n) remove([n]).then(function () { toast('Notification deleted'); })
                                  .catch(function () { toast('Couldn’t delete that notification', true); });
                break;
            case 'mark-all':
                markAll();
                break;
            case 'select-mode':
            case 'sel-done':
                state.selecting = act === 'select-mode' ? !state.selecting : false;
                state.selected = {};
                render();
                if (!state.selecting) els.select.focus();
                break;
            case 'sel-read':
                markRead(selectedItems());
                break;
            case 'sel-del':
                var sel = selectedItems();
                if (!sel.length) return;
                confirmDanger('Delete ' + plural(sel.length, 'notification') + '?', 'This can’t be undone.', 'Yes, delete')
                    .then(function (ok) {
                        if (!ok) return;
                        remove(sel).then(function (c) { toast(plural(c, 'notification') + ' deleted'); })
                                   .catch(function () { toast('Couldn’t delete notifications', true); });
                    });
                break;
            case 'reset':
                state.filter = 'all';
                state.q = '';
                els.search.value = '';
                render();
                break;
        }
    }

    // ── events (delegated: the fragment is re-rendered on every visit) ──
    root.addEventListener('click', function (e) {
        var t = e.target;

        var cat = t.closest('[data-cat]');
        if (cat) { state.filter = cat.dataset.cat; render(); return; }

        var sort = t.closest('[data-sort]');
        if (sort) {
            state.sort = sort.dataset.sort;
            try { localStorage.setItem(SORT_KEY, state.sort); } catch (err) {}
            renderSort();
            renderList();
            return;
        }

        var rowEl = t.closest('.tn-row');
        var n = rowEl ? byK(+rowEl.dataset.k) : null;

        var act = t.closest('[data-act]');
        if (act) { runAction(act.dataset.act, n); return; }

        if (!n || t.closest('.tn-check')) return;
        if (t.closest('[data-cta]')) {
            markRead([n]);
            go(n.cta.page, n.cta.title);
            return;
        }
        if (state.selecting) { setSelected(n, !state.selected[n.k]); return; }
        if (String(window.getSelection ? window.getSelection() : '').length) return; // selecting text
        toggleOpen(n, e.detail === 0); // detail 0 = Enter/Space on the button
    });

    root.addEventListener('change', function (e) {
        var t = e.target;
        if (t === els.selAll) {
            visible().forEach(function (n) {
                if (t.checked) state.selected[n.k] = true; else delete state.selected[n.k];
            });
            renderList();
            return;
        }
        var rowEl = t.closest('.tn-check') && t.closest('.tn-row');
        if (rowEl) setSelected(byK(+rowEl.dataset.k), t.checked);
    });

    els.search.addEventListener('input', function () { state.q = this.value; renderList(); });
    els.search.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && this.value) { this.value = ''; state.q = ''; renderList(); }
    });

    // ── header bell → this page ────────────────────────────────────
    // Expand one row, clear anything hiding it, and bring it into view.
    function focusItem(k) {
        var n = byK(k);
        if (!n) return false;
        state.filter = 'all';
        state.q = '';
        els.search.value = '';
        state.selecting = false;
        state.selected = {};
        state.open[k] = true;
        if (n.unread) markRead([n]); else render();
        var row = els.list.querySelector('.tn-row[data-k="' + k + '"]');
        if (row) {
            row.classList.add('is-new');
            row.scrollIntoView({ block: 'center' });
            var main = row.querySelector('.tn-main');
            if (main) main.focus({ preventScroll: true });
        }
        return true;
    }

    // dashboard.php's bell calls this while the page is open: "Mark all read"
    // there, or a click on one of its items (handled here without a reload).
    // Each visit re-registers it; a stale copy steps aside.
    function fromBell(msg) {
        if (!root.isConnected) {
            if (window.jcNotifPageSync === fromBell) window.jcNotifPageSync = null;
            return false;
        }
        if (msg.readAll) {
            items.forEach(function (n) { n.unread = false; });
            render();
            return true;
        }
        return msg.focus ? focusItem(msg.focus) : false;
    }
    window.jcNotifPageSync = fromBell;

    // ── live updates ───────────────────────────────────────────────
    // Pulls the same shaped rows the page was rendered from and slides any
    // new ones in (the bell's list refreshes from the same payload). One
    // timer per window: a revisit replaces it, and it stops itself once the
    // SPA has swapped this fragment out.
    if (window._tnPollTimer) clearInterval(window._tnPollTimer);
    window._tnPollTimer = setInterval(function () {
        if (!root.isConnected) { clearInterval(window._tnPollTimer); window._tnPollTimer = null; return; }
        if (document.hidden) return;
        els.list.querySelectorAll('.tn-row').forEach(function (row) {   // keep "5m ago" honest
            var n = byK(+row.dataset.k), t = row.querySelector('.tn-time');
            if (n && t) t.textContent = relTime(n);
        });
        fetch('notifications.php?action=feed', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || !d.success || !root.isConnected) return;
                var have = {};
                items.forEach(function (n) { have[n.k] = true; });
                var fresh = d.items.filter(function (n) { return !have[n.k]; });
                if (!fresh.length) return;
                fresh.forEach(function (n) { n.isNew = true; });
                items = fresh.concat(items);
                skew = Date.now() - d.now * 1000;
                DATA.today = d.today;
                DATA.yesterday = d.yesterday;
                render();
                if (typeof window.jcBellFeed === 'function') window.jcBellFeed(d);
                else syncShell([], []);
                fresh.forEach(function (n) { n.isNew = false; });
                els.announce.textContent = plural(fresh.length, 'new notification');
            }).catch(function () {});
    }, 30000);

    renderSort();
    render();

    // Opened from a bell item: that row starts expanded.
    var fromBellK = +window.jcNotifFocus || 0;
    window.jcNotifFocus = null;
    if (fromBellK) focusItem(fromBellK);
})();
</script>
