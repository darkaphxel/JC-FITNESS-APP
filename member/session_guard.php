<?php
// ============================================
// MEMBER SESSION GUARD
// Include as the FIRST thing inside <head> of every full member page
// (dashboard.php and the standalone shells). Not for AJAX fragments —
// those run inside a page that already has it.
// ============================================
//
// When the session ends (SESSION_TIMEOUT idle, logout/login in another tab,
// account deactivated) every member endpoint rejects the next request:
//   - requireRole() pages 302 to login.php. fetch() follows that silently,
//     so page loaders injected the whole login page into the shell and JSON
//     callers choked on HTML.
//   - JSON endpoints (workout_api.php etc.) answer 401.
// This wraps fetch() once so either case sends the whole tab to the login
// page instead. The pending promise never settles, so callers don't render
// or toast anything while the browser is navigating away.
?>
<script>
(function () {
    if (window.__jcSessionGuard || !window.fetch) return;
    window.__jcSessionGuard = true;

    var nativeFetch = window.fetch;
    var loginUrl = <?= json_encode(APP_URL . '/login.php') ?>;
    var leaving = false;

    function leave(to) {
        if (!leaving) { leaving = true; window.location.replace(to); }
        return new Promise(function () {});
    }

    window.fetch = function () {
        return nativeFetch.apply(window, arguments).then(function (r) {
            var url;
            try { url = new URL(r.url); } catch (e) { return r; }
            if (url.origin !== window.location.origin) return r;
            // Bounced out of member/ (login.php, logout.php, another role's dashboard),
            // or to the first-login steps of an imported member (includes/migrated_member.php)
            if (r.redirected && (url.pathname.indexOf('/member/') === -1 || /\/complete_registration\.php$/.test(url.pathname))) return leave(r.url);
            if (r.status === 401) return leave(loginUrl);
            return r;
        });
    };
})();
</script>
