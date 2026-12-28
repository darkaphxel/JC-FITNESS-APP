<?php
// ============================================
// BRAND AMBASSADOR SHELL
// Sidebar + header + the modals every BA page shares. Pages are fragments
// loaded into #content-area by loadContent() — the dashboard itself is
// dashboard_content.php, exactly like the PM shell — so every visit (and
// every return to the dashboard) shows fresh numbers.
// The open page is kept in the URL hash (dashboard.php#payments.php), so a
// browser refresh reopens it instead of jumping back to the dashboard.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/ui_sidebar.php';
require_once '../includes/ui_header.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

$user_id = $session->getUserId();
$db = Database::getInstance();

// Fail closed: every BA page is limited to the session branch, and the shared
// helpers treat a falsy branch as "every branch".
$branch_id = (int)$session->getBranchId();
if ($branch_id <= 0) {
    http_response_code(403);
    exit('Your account is not assigned to a branch. Please contact the Project Manager.');
}

// Ended memberships still marked Active (no expiry cron on this host yet) → Expired, once a day,
// so every count in the portal matches the database (includes/membership_upkeep.php)
require_once '../includes/membership_upkeep.php';
jcMembershipStatusUpkeep();

// The logged-in BA's profile photo for the sidebar profile card
$ba_user = $db->query("SELECT profile_photo FROM users WHERE user_id = :uid")
               ->bind(':uid', $user_id)->single();
$ba_photo_url = '';
if (!empty($ba_user['profile_photo'])) {
    $full = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $ba_user['profile_photo'];
    if (file_exists($full)) {
        $ba_photo_url = BASE_PATH . '/' . $ba_user['profile_photo'] . '?v=' . filemtime($full);
    }
}

// Sidebar badge: pending registrations (same rows as getPendingMembers($branch_id))
$pending_count = (int)($db->query("SELECT COUNT(*) AS c FROM members m JOIN users u ON m.user_id = u.user_id
                                   WHERE m.membership_status = 'Pending' AND u.branch_id = :bid")
                          ->bind(':bid', $branch_id)->single()['c'] ?? 0);

// Announcement count for the sidebar badge
$announcement_count = 0;
try {
    $ann_count_row = $db->query("SELECT COUNT(*) as cnt FROM announcements WHERE branch_id = :bid AND (expires_at IS NULL OR expires_at > NOW())")
                       ->bind(':bid', $branch_id)->single();
    $announcement_count = (int)($ann_count_row['cnt'] ?? 0);
} catch (Exception $e) { /* table may not exist yet */ }

// Website inquiries not replied yet (inquiries.php: this branch's + those sent without a branch)
$inquiry_open_count = 0;
try {
    $inquiry_open_count = (int)($db->query("SELECT COUNT(*) AS c FROM contact_inquiries
                                            WHERE (branch_id = :bid OR branch_id IS NULL) AND (status IS NULL OR status <> 'Replied')")
                                   ->bind(':bid', $branch_id)->single()['c'] ?? 0);
} catch (Exception $e) { /* created with the first inquiry */ }

// Gym feedback waiting for a reply, last 30 days — the Gym Sentiment badge; the same rows as
// gym_sentiment.php?rs=needs and the dashboard's "Gym feedback to answer" tile
$gym_to_answer = 0;
try {
    require_once '../includes/gym_feedback.php';
    $gym_to_answer = gfNeedsReplyCount($branch_id);
} catch (Throwable $e) { error_log('BA shell gym_to_answer: ' . $e->getMessage()); }

// ── Notification bell: unread in-app notifications for the BA ──
$notif_bell_items  = [];
$notif_unread_count = 0;
try {
    $notif_rows = $db->query("
        SELECT n.notification_id, n.subject, n.message, n.reference_type, n.reference_id,
               n.status, n.created_at
        FROM notifications n
        WHERE n.user_id = :uid
          AND n.notification_type = 'In-App'
        ORDER BY n.created_at DESC
        LIMIT 12
    ")->bind(':uid', $user_id)->resultSet();

    $notif_bell_items  = $notif_rows;
    foreach ($notif_rows as $nr) {
        if ($nr['status'] !== 'Read') $notif_unread_count++;
    }
} catch (Exception $e) { /* notifications table may vary */ }
?>
<!DOCTYPE html>
<html lang="en" class="jc-staff" data-theme="light">
<head>
<script>
// SESSION GUARD — installed before anything can fetch. When the session ends (idle timeout,
// logout or another login in a second tab) requireRole() 302s every BA request to login.php
// and fetch() follows it silently, so a page load, a live refresh or a modal could render the
// login page inside the shell, and JSON callers choked on its HTML. Any same-origin response
// that was bounced out of brand_ambassador/, or came back 401 (the *_ajax.php endpoints),
// shows the Session-expired notice and takes the whole tab to login. The caller's promise
// never settles, so nothing half-renders while the browser leaves.
(function () {
    if (window.__jcSessionGuard || !window.fetch) return;
    window.__jcSessionGuard = true;
    var nativeFetch = window.fetch;
    var loginUrl = <?= json_encode(APP_URL . '/login.php') ?>;
    window.fetch = function () {
        return nativeFetch.apply(window, arguments).then(function (r) {
            var u;
            try { u = new URL(r.url); } catch (e) { return r; }
            if (u.origin !== window.location.origin) return r;
            var bounced = r.redirected && u.pathname.indexOf('/brand_ambassador/') === -1;
            if (!bounced && r.status !== 401) return r;
            var to = bounced ? r.url : loginUrl;
            if (typeof window.jcSessionExpired === 'function') window.jcSessionExpired(to);
            else window.location.replace(to);
            return new Promise(function () {});
        });
    };
})();
</script>
    <?php include __DIR__ . '/../includes/ui_head.php'; /* pinned libraries + jc-ui tokens/theme */ ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Branch Dashboard - JC Fitness</title>
    <link rel="icon" type="image/png" href="../assets/images/logo3.png">
    <link rel="stylesheet" href="../assets/css/reports-shared.css?v=<?= filemtime(__DIR__ . '/../assets/css/reports-shared.css') ?>">

<style>
/* Shell only — sidebar, header and bell panel are the shared .jc-sidebar / .jc-header
   (includes/ui_sidebar.php, ui_header.php, assets/css/jc-ui.css); pages use jc-ui.css components.
   .main-col is a plain block beside the fixed sidebar (its margin-left), so the header and the
   page always span the full width — it is never sized by the page's content. */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { scroll-behavior: smooth; }
body { overflow-x: hidden; font-variant-numeric: tabular-nums; }

#page-loader {
    position: fixed; top: 0; left: 0; z-index: 9999;
    width: 0%; height: 3px; border-radius: 0 2px 2px 0;
    background: var(--jc-brand);
    transition: width .3s ease, opacity .3s ease;
}
#page-loader.loading { width: 75%; }
#page-loader.done { width: 100%; opacity: 0; }

/* No overflow here: an overflow container would trap position:sticky table heads and
   Bootstrap's fixed modal backdrop. The window scrolls, as in the PM shell. */
.content-area { flex: 1 0 auto; padding: 24px; min-width: 0; }
@media (max-width: 767.98px) { .content-area { padding: 16px; } }

/* The page on screen stays (dimmed) while the next one loads; first load shows the spinner. */
#dynamic-content { min-width: 0; }
#dynamic-content.is-leaving { opacity: .45; pointer-events: none; transition: opacity .15s ease .12s; }
#dynamic-content.is-entering { animation: baFadeIn .22s ease both; }
@keyframes baFadeIn { from { opacity: 0; } to { opacity: 1; } }   /* opacity only: a transform would trap fixed modals */
.content-loader { display: none; flex-direction: column; align-items: center; justify-content: center; gap: 14px; padding: 80px 20px; color: var(--jc-muted); font-size: var(--jc-fs-sm); }
.content-loader.visible { display: flex; }
.spin-ring { width: 36px; height: 36px; border: 3px solid var(--jc-border); border-top-color: var(--jc-brand); border-radius: 50%; animation: spin .7s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
</style>
</head>
<body>

<div id="page-loader"></div>

<?= jcRenderSidebar(jcMenuBA($pending_count, (int)$announcement_count, $inquiry_open_count, $gym_to_answer), [
    'role' => 'ba', 'roleLabel' => 'Club Admin', 'userName' => (string)$session->getUserName(), 'photoUrl' => $ba_photo_url,
]) ?>

<!-- MAIN COLUMN -->
<div class="main-col">
    <?= jcRenderHeader([
        'title' => 'JC Fitness Gym Management Information System',
        'unread' => $notif_unread_count,
        'bellPanel' => jcBellPanelHtml($notif_bell_items, $notif_unread_count, [
            'interactive' => true,
            'linkFor' => function ($ref, $nid = 0, $row = []) {
                // an announcement opens in Announcements › History with its details showing
                if ($ref === 'announcement') return ['notifications.php?tab=history&open=' . (int)($row['reference_id'] ?? 0), 'Announcements'];
                if ($ref === 'inquiry') return ['inquiries.php?open=' . (int)($row['reference_id'] ?? 0), 'Inquiries'];
                // a member wrote back about their gym feedback: open that (anonymous) conversation
                if ($ref === 'gym_feedback_followup') return ['gym_sentiment.php?ticket=' . (int)($row['reference_id'] ?? 0), 'Gym Sentiment'];
                if ($ref === 'member_registration') return ['approve_members.php', 'Approve Members'];   // the application + its payment
                if ($ref === 'approval' || $ref === 'workout_needed') return ['members.php', 'Members'];
                if ($ref === 'timeoff' || $ref === 'availability') return ['sessions.php', 'Sessions'];
                return ['payments.php', 'Payments'];
            },
            'footerLabel' => 'View all announcements', 'footerUrl' => 'notifications.php?tab=history', 'footerTitle' => 'Announcements',
        ]),
    ]) ?>

    <main class="content-area" id="content-area">
        <div class="content-loader visible" id="contentLoader" role="status">
            <div class="spin-ring" aria-hidden="true"></div>
            <span>Loading…</span>
        </div>
    </main>
</div>

<!-- ================================================================
     SHARED MODALS — defined once here, outside the page content
================================================================ -->

<!-- EDIT MEMBER (opened from the View Member modal's Edit button) -->
<div class="modal fade" id="editMemberModal" tabindex="-1" aria-hidden="true" aria-labelledby="editMemberTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="editMemberTitle">Edit member</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body">
                <input type="hidden" id="em_member_id">
                <div class="jc-form-grid">
                    <div class="jc-form-group"><label class="jc-label" for="em_first_name">First name <span class="jc-required">*</span></label><input type="text" class="jc-input" id="em_first_name" maxlength="50"></div>
                    <div class="jc-form-group"><label class="jc-label" for="em_last_name">Last name <span class="jc-required">*</span></label><input type="text" class="jc-input" id="em_last_name" maxlength="50"></div>
                    <div class="jc-form-group"><label class="jc-label" for="em_contact">Contact number</label><input type="tel" class="jc-input" id="em_contact" maxlength="11" placeholder="09XXXXXXXXX"></div>
                    <div class="jc-form-group"><label class="jc-label" for="em_emergency_phone">Emergency contact number</label><input type="tel" class="jc-input" id="em_emergency_phone" maxlength="11" placeholder="09XXXXXXXXX"></div>
                    <div class="jc-form-group"><label class="jc-label" for="em_relationship">Emergency contact relationship</label>
                        <select class="jc-input" id="em_relationship">
                            <option value="">Not set</option>
                            <?php require_once '../includes/registration_rules.php';
                            foreach (jcRegistrationOptions()['relationship'] as $rel): ?>
                            <option value="<?php echo htmlspecialchars($rel); ?>"><?php echo htmlspecialchars($rel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="jc-form-group"><label class="jc-label" for="em_referral">How did they find us?</label>
                        <select class="jc-input" id="em_referral" onchange="document.getElementById('em_referral_other_wrap').style.display = this.value === 'Other' ? '' : 'none'">
                            <option value="">Not recorded</option>
                            <?php require_once '../includes/acquisition_sources.php';
                            foreach (JC_ACQUISITION_SOURCES as $src): ?>
                            <option value="<?php echo htmlspecialchars($src); ?>"><?php echo htmlspecialchars($src); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="jc-form-group" id="em_referral_other_wrap" style="display:none"><label class="jc-label" for="em_referral_other">Other — please specify</label><input type="text" class="jc-input" id="em_referral_other" maxlength="<?php echo JC_ACQUISITION_OTHER_MAX; ?>" placeholder="Optional"></div>
                    <div class="jc-form-group jc-full-width"><label class="jc-label" for="em_address">Address</label><textarea class="jc-input" id="em_address" rows="2" maxlength="255"></textarea></div>
                </div>
                <p class="jc-help jc-edit-note">Membership status and signed contract PDFs are not changed here.</p>
            </div>
            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="jc-btn jc-btn--primary" id="em_save_btn" onclick="submitEditMember()">Save changes</button>
            </div>
        </div>
    </div>
</div>

<!-- VIEW MEMBER / VIEW TRAINER + SCHEDULE / VIEW PAYMENT — shared master-template partials (same IDs as PM) -->
<?php include __DIR__ . '/../includes/ui_modals/member_view.php'; ?>
<?php include __DIR__ . '/../includes/ui_modals/trainer_view.php'; ?>
<?php include __DIR__ . '/../includes/ui_modals/payment_view.php'; ?>
<script>
// ============================================
// PAGE LOADING
// ============================================

var _currentMemberData = null;
var BA_HOME = 'dashboard_content.php';

// Sidebar (includes/ui_sidebar.php + jc-ui.js): every item loads its page; the drawer closes on navigation.
jcSidebarInit({ navigate: function (url, title) { loadContent(url, title); }, initial: BA_HOME });
function openSidebar() { jcSidebarOpen(); }
function closeSidebar() { jcSidebarClose(); }

// Logout: [data-jc-logout] (sidebar) → jcLogout() in jc-ui.js
function showLogoutConfirmation() { jcLogout(); }

// Session-expired notice: a page request that got redirected to login.php
window.jcSessionExpired = function (loginUrl) {
    if (window._jcSessExpShown) return;
    window._jcSessExpShown = true;
    // the reason travels as login.php?message=… (Auth::enforceAccountActive)
    var why = (String(loginUrl).match(/[?&]message=([a-z_]+)/) || [])[1];
    var says = why === 'access_changed' ? ['Access updated', 'A Project Manager changed your access. Please log in again to continue.', 'fa-user-shield']
             : why === 'deactivated'    ? ['Account switched off', 'Your account was switched off, so you were signed out.', 'fa-user-slash']
             : ['Session expired', 'You were signed out due to inactivity. Please log in to continue.', 'fa-clock'];
    jcAlert({ title: says[0], text: says[1], icon: says[2], variant: 'warning', confirmText: 'Log in' })
        .then(function () { window.location.href = loginUrl; });
    setTimeout(function () { window.location.href = loginUrl; }, 3000);
};

// Only same-folder page fragments can be loaded (or reopened from the URL hash); a #fragment is dropped
function _baPageUrl(u) {
    u = String(u || '').split('#')[0];
    return /^[a-z0-9_]+\.php(\?.*)?$/i.test(u) && !/^dashboard\.php/i.test(u) ? u : null;
}

var _loadContentController = null;
var _loadSeq = 0;

/**
 * Load a page fragment into #content-area. pageTitle is optional: without it the
 * header shows the matching sidebar item's title (deep links, data-jc-nav links).
 */
function loadContent(url, pageTitle) {
    url = _baPageUrl(url) || BA_HOME;
    if (_loadContentController) _loadContentController.abort();
    _loadContentController = window.AbortController ? new AbortController() : null;
    var seq = ++_loadSeq;

    // Close any open modal and clear stuck backdrops
    document.querySelectorAll('.modal.show').forEach(function (el) {
        var inst = bootstrap.Modal.getInstance(el);
        if (inst) inst.hide();
    });
    document.querySelectorAll('.modal-backdrop').forEach(function (el) { el.remove(); });
    document.body.classList.remove('modal-open');
    document.body.style.overflow = '';
    document.body.style.paddingRight = '';

    // Clear per-page init guards so re-injected scripts don't skip
    Object.keys(window).filter(function (k) { return k.startsWith('_pageInit_'); })
        .forEach(function (k) { delete window[k]; });

    var contentArea = document.getElementById('content-area');
    var loader = document.getElementById('contentLoader');
    var topLoader = document.getElementById('page-loader');
    var current = document.getElementById('dynamic-content');

    // One active-state rule for the whole sidebar (jc-ui.js) — deep links like
    // payments.php?status=Pending still light up Payments.
    var item = jcNavActivate(url);
    // The header keeps the fixed system name; the page's own <h2> shows what page it is.
    // The page title is still used for the browser tab.
    var title = pageTitle || (item && item.getAttribute('data-title')) || '';
    if (title) document.title = title + ' - JC Fitness';

    topLoader.className = 'loading';
    if (current) current.classList.add('is-leaving'); else loader.classList.add('visible');

    var done = function () {
        topLoader.className = 'done';
        setTimeout(function () { if (seq === _loadSeq) topLoader.className = ''; }, 400);
    };
    var bust = url + (url.indexOf('?') > -1 ? '&' : '?') + '_t=' + Date.now();
    fetch(bust, { credentials: 'same-origin', signal: _loadContentController ? _loadContentController.signal : undefined })
        .then(function (r) {
            // requireRole() redirects a dead session to login.php: never inject that page
            if (r.redirected) { jcSessionExpired(r.url); throw new Error('redirected'); }
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.text();
        })
        .then(function (html) {
            if (seq !== _loadSeq) return;
            _loadContentController = null;
            loader.classList.remove('visible');
            done();
            var stale = document.getElementById('dynamic-content');
            if (stale) stale.remove();

            var wrapper = document.createElement('div');
            wrapper.id = 'dynamic-content';
            wrapper.className = 'is-entering';
            wrapper.addEventListener('animationend', function () { wrapper.classList.remove('is-entering'); }, { once: true });
            wrapper.innerHTML = html;
            contentArea.appendChild(wrapper);
            wrapper.querySelectorAll('script').forEach(function (oldScript) {
                var s = document.createElement('script');
                Array.from(oldScript.attributes).forEach(function (attr) { s.setAttribute(attr.name, attr.value); });
                s.textContent = oldScript.textContent;
                document.body.appendChild(s);
                document.body.removeChild(s);
            });
            window.scrollTo({ top: 0, behavior: 'instant' });
            try { history.replaceState(null, '', location.pathname + (url === BA_HOME ? '' : '#' + url)); } catch (e) {}
        })
        .catch(function (err) {
            if (err && (err.name === 'AbortError' || err.message === 'redirected')) return;
            if (seq !== _loadSeq) return;
            loader.classList.remove('visible');
            done();
            var stale = document.getElementById('dynamic-content');
            if (stale) stale.remove();
            var wrapper = document.createElement('div');
            wrapper.id = 'dynamic-content';
            wrapper.innerHTML = '<div class="jc-empty"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><p class="jc-empty-title">Failed to load content</p><p class="jc-empty-text">' + jcEsc(err.message) + '</p>'
                + '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" onclick="loadContent(' + jcEsc(JSON.stringify(url)) + ')">Try again</button></div>';
            contentArea.appendChild(wrapper);
        });

    closeSidebar();
}

// Older callers
function showDashboard() { loadContent(BA_HOME, 'Branch Dashboard'); }

// First page: the one in the URL hash (browser refresh), else the dashboard
document.addEventListener('DOMContentLoaded', function () {
    var hash = location.hash.slice(1), start = null;
    try { start = _baPageUrl(decodeURIComponent(hash)); } catch (e) { start = _baPageUrl(hash); }
    loadContent(start || BA_HOME);
});

// ============================================
// MEMBER FUNCTIONS
// ============================================

// View Member (members.php rows, dashboard widgets): shared master-template modal
// (includes/ui_modals/member_view.php) with the full record from members.php?ajax=get_member.
function openViewMemberModal(memberOrId) {
    var memberId = (memberOrId && typeof memberOrId === 'object') ? memberOrId.member_id : memberOrId;
    if (!memberId) return;
    document.getElementById('viewMemberTitle').textContent = 'Member';
    jcMemberViewLoading();
    jcShowMemberView();
    // Always fetch the full record — the row/widget data alone doesn't carry
    // RFID, health notes, fitness goal, or activity stats.
    fetch('members.php?ajax=get_member&id=' + encodeURIComponent(memberId))
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) { jcMemberViewError(data.message || 'Member not found.'); return; }
            var m = data.member;
            var isPrem = !!m.has_trainer_access;   // PT sessions left, or an old Premium plan
            var hasTrainer = m.trainer_name && m.trainer_name.trim().length > 1;
            _currentMemberData = m;
            jcRenderMemberView(m, {
                stats: data.stats || {}, upcoming: data.upcoming, parq: data.parq, premium: isPrem, contract: true, showPrice: true,
                onEdit: switchToEditFromView,
                onAssign: (isPrem && !hasTrainer && m.membership_status === 'Active' && typeof window.openAssignFromView === 'function') ? window.openAssignFromView : null
            });
        })
        .catch(function () { jcMemberViewError('Error loading member details.'); });
}

function switchToEditFromView() {
    bootstrap.Modal.getInstance(document.getElementById('viewMemberModal')).hide();
    setTimeout(function () { openEditMemberModal(_currentMemberData); }, 300);
}

function openEditMemberModal(m) {
    if (!m) return;
    _currentMemberData = m;
    // Names/contact are stored HTML-encoded (legacy sanitize()); show them decoded for editing.
    var dec = function (s) { var t = document.createElement('textarea'); t.innerHTML = s == null ? '' : String(s); return t.value; };
    document.getElementById('em_member_id').value       = m.member_id;
    document.getElementById('em_first_name').value     = dec(m.first_name);
    document.getElementById('em_last_name').value      = dec(m.last_name);
    document.getElementById('em_contact').value        = dec(m.contact_number);
    document.getElementById('em_emergency_phone').value = dec(m.emergency_contact_number);
    document.getElementById('em_relationship').value   = m.emergency_contact_relationship || '';
    document.getElementById('em_address').value        = m.address || '';
    // "How did you find us?": an unlisted old answer opens as Other + its text, so saving never drops it
    var refSel = document.getElementById('em_referral'), refSrc = String(m.referral_source || '').trim(), refMatch = '';
    Array.prototype.forEach.call(refSel.options, function (o) { if (o.value && o.value.toLowerCase() === refSrc.toLowerCase()) refMatch = o.value; });
    refSel.value = refMatch || (refSrc ? 'Other' : '');
    document.getElementById('em_referral_other').value = m.referral_source_other || (refSrc && !refMatch ? dec(refSrc) : '');
    document.getElementById('em_referral_other_wrap').style.display = refSel.value === 'Other' ? '' : 'none';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('editMemberModal')).show();
}

// Saves through members.php?edit_member (POST + CSRF, own branch; status is never editable here).
function submitEditMember() {
    var fn = document.getElementById('em_first_name').value.trim();
    var ln = document.getElementById('em_last_name').value.trim();
    if (!fn || !ln) { jcToast('First and last name are required.', 'error'); return; }

    var data = new FormData();
    data.append('edit_member', '1');
    data.append('csrf_token', <?php echo json_encode(csrf_token()); ?>);
    data.append('member_id', document.getElementById('em_member_id').value);
    data.append('first_name', fn);
    data.append('last_name', ln);
    data.append('contact_number', document.getElementById('em_contact').value.trim());
    data.append('emergency_contact_number', document.getElementById('em_emergency_phone').value.trim());
    data.append('emergency_contact_relationship', document.getElementById('em_relationship').value);
    data.append('address', document.getElementById('em_address').value.trim());
    data.append('referral_source', document.getElementById('em_referral').value);
    data.append('referral_source_other', document.getElementById('em_referral').value === 'Other' ? document.getElementById('em_referral_other').value.trim() : '');

    var btn = document.getElementById('em_save_btn');
    jcBtnLoading(btn, true);
    fetch('members.php', { method: 'POST', body: data })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            jcBtnLoading(btn, false);
            if (!res.success) { jcAlert({ title: 'Not saved', text: res.message, variant: 'warning' }); return; }
            var el = document.getElementById('editMemberModal'); el._jcSubmitted = true;
            bootstrap.Modal.getInstance(el).hide();
            jcToast(res.message || 'Member updated.', 'success');
            // Refresh whichever page is open in place (Members list, dashboard…)
            baRefreshPage();
        })
        .catch(function () { jcBtnLoading(btn, false); jcToast('Network error. Please try again.', 'error'); });
}
// Approval confirms the payment, so it happens on the Approve Members screen
// (payment details + the 'I checked this payment' tick): open that member's dialog there.
// Also used by Payments for a sign-up's payment ("Review application").
function confirmApproveMember(memberId) {
    loadContent('approve_members.php?review=' + encodeURIComponent(memberId), 'Approve Members');
}

/** Re-load the live page on screen in place (keeps its filters); false when the page isn't live. */
function baRefreshPage() {
    var root = document.querySelector('#dynamic-content [data-jc-live]');
    return !!(root && window.jcLiveRefresh && jcLiveRefresh(root));
}

// After an approval: lower the sidebar pending-approval badge and, when the
// dashboard is on screen, its "Members pending approval" tile.
function _decrementPendingBadge() {
    var badge = document.querySelector('#nav-approve .sb-badge');
    if (badge) {
        var count = (parseInt(badge.textContent, 10) || 0) - 1;
        if (count <= 0) badge.remove(); else badge.textContent = count;
    }

    var tile = document.getElementById('baAttnPendingMembers');
    var countEl = tile && tile.querySelector('.jc-stat-value');
    if (countEl) {
        var n = Math.max(0, (parseInt(countEl.textContent.replace(/,/g, ''), 10) || 0) - 1);
        countEl.textContent = n.toLocaleString('en-US');
        if (n === 0) { tile.classList.remove('jc-stat--' + (tile.dataset.variant || 'warning')); tile.classList.add('jc-stat--neutral'); }
    }
}

// ============================================
// TRAINER FUNCTIONS
// ============================================

// View Trainer: shared partial (includes/ui_modals/trainer_view.php); an id fetches trainers.php?ajax=get_trainer
function openViewTrainerModal(t) { if (t) jcOpenTrainerView(t); }

// Global exports
window.loadContent = loadContent;
window.showDashboard = showDashboard;
window.baRefreshPage = baRefreshPage;
window.openViewMemberModal = openViewMemberModal;
window.openViewTrainerModal = openViewTrainerModal;
window.openEditMemberModal = openEditMemberModal;
window.confirmApproveMember = confirmApproveMember;
window.submitEditMember = submitEditMember;
window.switchToEditFromView = switchToEditFromView;
window._decrementPendingBadge = _decrementPendingBadge;

// ── Notification Bell ────────────────────────────────────────────────────────
(function() {
    var bellBtn  = document.getElementById('notifBellBtn');
    var dropdown = document.getElementById('notifDropdown');
    var badge    = document.getElementById('notifBadge');
    var unreadCount = parseInt(badge?.textContent) || 0;
    var selectMode = false;
    var selectedNotifIds = new Set();

    function toggleNotifDropdown(e) {
        e.stopPropagation();
        dropdown.classList.toggle('open');
    }

    function closeNotifDropdown() {
        dropdown.classList.remove('open');
        if (bellBtn) bellBtn.setAttribute('aria-expanded', 'false');
    }

    // Close when clicking outside
    document.addEventListener('click', function(e) {
        if (!document.getElementById('notifBellWrap')?.contains(e.target)) {
            closeNotifDropdown();
        }
    });

    // Mark a single notification read + navigate
    function handleNotifClick(notifId, page, title, el) {
        if (selectMode) {
            var cb = el.querySelector('.notif-dd-checkbox');
            if (cb) {
                cb.checked = !cb.checked;
                toggleNotifSelect(notifId, cb.checked);
            }
            return;
        }
        closeNotifDropdown();
        // Optimistically remove unread styling
        if (el.classList.contains('unread')) {
            el.classList.remove('unread');
            var dot = el.querySelector('.notif-dd-dot');
            if (dot) dot.remove();
            unreadCount = Math.max(0, unreadCount - 1);
            updateBadge();
            // Fire & forget — mark read server-side
            var fd = new FormData();
            fd.append('action', 'mark_notif_read');
            fd.append('notification_id', notifId);
            fetch('notifications.php', { method: 'POST', body: fd }).catch(function(){});
        }
        loadContent(page, title);
    }

    // Mark all read
    function markAllNotifsRead(e) {
        e.stopPropagation();
        document.querySelectorAll('.notif-dd-item.unread').forEach(function(item) {
            item.classList.remove('unread');
            var dot = item.querySelector('.notif-dd-dot');
            if (dot) dot.remove();
        });
        unreadCount = 0;
        updateBadge();
        // Hide the "new" chip and "Mark all read" button
        var newChip = document.getElementById('notifNewChip');
        if (newChip) newChip.style.display = 'none';
        var markAllBtn = document.querySelector('.notif-dd-markall');
        if (markAllBtn) markAllBtn.style.display = 'none';
        // Server-side mark all
        var fd = new FormData();
        fd.append('action', 'mark_notif_read');
        fd.append('all', '1');
        fetch('notifications.php', { method: 'POST', body: fd }).catch(function(){});
    }

    // ── Select mode (multi-select) ─────────────────────────────────
    function toggleNotifSelectMode(e) {
        if (e) e.stopPropagation();
        selectMode = !selectMode;
        if (dropdown) dropdown.classList.toggle('select-mode', selectMode);
        var normalHeader = document.getElementById('notifDdHeaderNormal');
        var selectHeader  = document.getElementById('notifDdHeaderSelect');
        if (normalHeader) normalHeader.style.display = selectMode ? 'none' : 'flex';
        if (selectHeader)  selectHeader.style.display  = selectMode ? 'flex' : 'none';
        if (!selectMode) {
            selectedNotifIds.clear();
            document.querySelectorAll('.notif-dd-checkbox').forEach(function(cb) { cb.checked = false; });
        }
        updateNotifSelCount();
    }

    function toggleNotifSelect(id, checked) {
        if (checked) selectedNotifIds.add(id); else selectedNotifIds.delete(id);
        updateNotifSelCount();
    }

    function updateNotifSelCount() {
        var el = document.getElementById('notifSelCount');
        if (el) el.textContent = selectedNotifIds.size;
    }

    function checkEmptyState() {
        var list = document.getElementById('notifDdList');
        if (list && list.querySelectorAll('.notif-dd-item').length === 0) {
            list.innerHTML = '<div class="notif-dd-empty jc-empty jc-empty--compact"><i class="fa-solid fa-bell" aria-hidden="true"></i><p class="jc-empty-title">You\'re all caught up</p><p class="jc-empty-text">New notifications appear here.</p></div>';
        }
    }

    // Delete one notification (per-item trash icon)
    function deleteSingleNotif(e, id) {
        e.stopPropagation();
        var item = document.querySelector('.notif-dd-item[data-id="' + id + '"]');
        var wasUnread = item && item.classList.contains('unread');
        if (item) item.remove();
        selectedNotifIds.delete(id);
        if (wasUnread) {
            unreadCount = Math.max(0, unreadCount - 1);
            updateBadge();
        }
        checkEmptyState();
        var fd = new FormData();
        fd.append('action', 'delete_notif');
        fd.append('notification_id', id);
        fetch('notifications.php', { method: 'POST', body: fd }).catch(function(){});
    }

    // Delete every checked notification
    function deleteSelectedNotifs(e) {
        e.stopPropagation();
        if (selectedNotifIds.size === 0) return;
        var ids = Array.from(selectedNotifIds);
        var removedUnread = 0;
        ids.forEach(function(id) {
            var item = document.querySelector('.notif-dd-item[data-id="' + id + '"]');
            if (item) {
                if (item.classList.contains('unread')) removedUnread++;
                item.remove();
            }
        });
        unreadCount = Math.max(0, unreadCount - removedUnread);
        updateBadge();
        checkEmptyState();
        var fd = new FormData();
        fd.append('action', 'delete_notif');
        fd.append('ids', ids.join(','));
        fetch('notifications.php', { method: 'POST', body: fd }).catch(function(){});
        toggleNotifSelectMode();
    }

    function updateBadge() {
        if (!badge) return;
        if (unreadCount <= 0) {
            badge.style.display = 'none';
        } else {
            badge.style.display = 'flex';
            badge.textContent = unreadCount > 9 ? '9+' : unreadCount;
        }
        // Also update sidebar badge (announcement count chip)
        var sbBadge = document.querySelector('[data-page="notifications"] .sb-badge');
        if (sbBadge && unreadCount <= 0) sbBadge.style.display = 'none';
    }

    // Expose to global scope (called from inline onclick handlers in PHP-rendered HTML)
    window.toggleNotifDropdown = toggleNotifDropdown;
    window.closeNotifDropdown  = closeNotifDropdown;
    window.handleNotifClick    = handleNotifClick;
    window.markAllNotifsRead   = markAllNotifsRead;
    window.toggleNotifSelectMode = toggleNotifSelectMode;
    window.toggleNotifSelect     = toggleNotifSelect;
    window.deleteSingleNotif     = deleteSingleNotif;
    window.deleteSelectedNotifs  = deleteSelectedNotifs;

    // Pages that change this BA's notifications themselves (inquiries.php: opening, answering
    // or deleting an inquiry) bring the bell up to date: o.read / o.removed = notification ids,
    // o.unread = the new unread count from the server.
    window.baBellSync = function (o) {
        if (!o) return;
        (o.read || []).forEach(function (id) {
            var item = document.querySelector('.notif-dd-item[data-id="' + id + '"]');
            if (!item) return;
            item.classList.remove('unread');
            var dot = item.querySelector('.notif-dd-dot'); if (dot) dot.remove();
        });
        (o.removed || []).forEach(function (id) {
            var item = document.querySelector('.notif-dd-item[data-id="' + id + '"]');
            if (item) item.remove();
            selectedNotifIds.delete(id);
        });
        if (o.removed && o.removed.length) { checkEmptyState(); updateNotifSelCount(); }
        if (typeof o.unread === 'number') {
            unreadCount = Math.max(0, o.unread);
            updateBadge();
            var chip = document.getElementById('notifNewChip');
            if (chip) { chip.textContent = unreadCount + ' new'; chip.style.display = unreadCount ? '' : 'none'; }
            var markAll = document.querySelector('#notifDdHeaderNormal .notif-dd-markall');
            if (markAll && !unreadCount) markAll.style.display = 'none';
        }
    };

    // Poll for new notifications every 60s (lightweight: just count) — only while the
    // tab is visible, so a BA who walked away still times out. It also runs as soon as the
    // tab comes back into view: if the session died meanwhile, the session guard shows the
    // Session-expired notice right away instead of on the BA's next click.
    function pollUnread() {
        if (document.visibilityState !== 'visible') return;
        fetch('notifications.php?action=poll_unread', { method: 'GET' })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data && typeof data.unread_count !== 'undefined') {
                var serverCount = parseInt(data.unread_count) || 0;
                if (serverCount > unreadCount) {
                    unreadCount = serverCount;
                    updateBadge();
                    // Subtle pulse to draw attention
                    if (bellBtn) {
                        bellBtn.style.color = 'var(--jc-brand)';
                        setTimeout(function(){ bellBtn.style.color = ''; }, 2000);
                    }
                }
            }
        }).catch(function(){});
    }
    setInterval(pollUnread, 60000);
    document.addEventListener('visibilitychange', pollUnread);
})();
// ── End Notification Bell ────────────────────────────────────────────────────
</script>
</body>
</html>