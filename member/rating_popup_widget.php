<?php
// ============================================
// MEMBER - Pending Rating Popup Widget (RS-1 / C1)
// Place in: /JC/member/rating_popup_widget.php
//
// Self-contained: markup + CSS + JS. Renders NOTHING until its own JS
// confirms (via trainer_session_rating.php?action=pending_ratings) that
// this member has unrated Completed sessions — so including it is always
// safe, for premium and non-premium members alike (non-premium get an
// empty list from the API and never see the popup).
//
// INTEGRATION (one line in member/dashboard.php, inside the logged-in
// layout, e.g. right next to the gym sentiment widget include):
//     include __DIR__ . '/rating_popup_widget.php';   (inside a php block)
//
// Behavior (spec: "member automatically receives a rating popup"):
//   - On dashboard load, if N unrated Completed sessions exist, ONE popup
//     lists them all (oldest first) — modals never stack.
//   - "Rate now" on a session → deep-links into the rating modal that
//     already lives in my_schedule.php (sessionStorage handoff).
//   - "Later" hides the popup for the rest of the DAY, then it returns —
//     until every session is rated, after which it stays silent.
//   - Also covers the notification use case: whether or not the member
//     taps the "⭐ Rate Your Session" notification, they get prompted here.
// ============================================
?>
<!-- RS-1: Pending Rating Popup -->
<div id="rpModal" class="rp-overlay" onclick="if(event.target===this)rpLater()">
    <div class="rp-box">
        <div class="rp-head">
            <h3 class="rp-title"><i class="fas fa-star" style="color:#f59e0b;"></i> Rate Your Sessions</h3>
            <button class="rp-close" onclick="rpLater()"><i class="fas fa-times"></i></button>
        </div>
        <div class="rp-body">
            <p class="rp-lead" id="rpLead">You have completed trainer sessions waiting for your rating.</p>
            <div id="rpList"></div>
            <button class="rp-later" onclick="rpLater()">Maybe later</button>
            <p class="rp-note">Totally optional — skipping a rating never affects your account or membership. You can also rate anytime from My Schedule.</p>
        </div>
    </div>
</div>

<style>
/* ── RS-1 rating popup (namespaced rp-) ── */
.rp-overlay {
    display: none; position: fixed; inset: 0; z-index: 10040;
    background: rgba(0,0,0,.5); backdrop-filter: blur(4px);
    align-items: center; justify-content: center; padding: 16px;
}
.rp-box {
    width: 100%; max-width: 430px; background: var(--surface, #fff);
    border-radius: 18px; overflow: hidden; box-shadow: 0 20px 60px rgba(0,0,0,.3);
}
.rp-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 16px 20px; border-bottom: 1px solid var(--border, #e9ecef);
}
.rp-title { font-size: 16px; font-weight: 700; margin: 0; color: var(--text, #212529); }
.rp-close {
    width: 32px; height: 32px; border-radius: 50%; border: 1px solid var(--border, #e9ecef);
    background: var(--surface-2, #f3f4f6); color: var(--text-muted, #6c757d); cursor: pointer;
    display: flex; align-items: center; justify-content: center; font-size: 13px;
    transition: all .15s;
}
.rp-close:hover { background: var(--red-soft, #fff1f2); color: var(--red, #dc3545); border-color: var(--red-mid, #fecdd3); }
.rp-body { padding: 18px 20px; }
.rp-lead { font-size: 13px; color: var(--text-muted, #6c757d); margin: 0 0 12px; }
.rp-item {
    display: flex; align-items: center; justify-content: space-between; gap: 10px;
    border: 1px solid var(--border, #e9ecef); border-radius: 10px;
    padding: 10px 14px; margin-bottom: 8px;
}
.rp-item-info b { font-size: 13.5px; color: var(--text, #212529); display: block; }
.rp-item-info span { font-size: 12px; color: var(--text-muted, #6c757d); }
.rp-go {
    flex-shrink: 0; padding: 7px 14px; font-size: 12px; font-weight: 700;
    color: #fff; background: #f59e0b; border: none; border-radius: 20px; cursor: pointer;
}
.rp-go:hover { background: #d97706; }
.rp-later {
    width: 100%; margin-top: 6px; padding: 9px;
    font-size: 13px; font-weight: 600; color: var(--text-muted, #6c757d);
    background: transparent; border: 1px solid var(--border, #e9ecef);
    border-radius: 10px; cursor: pointer;
}
.rp-note {
    margin: 10px 0 0; font-size: 12px; line-height: 1.5;
    color: var(--text-muted, #6c757d); text-align: center;
}
</style>

<script>
(function(){
    function rpTodayKey() {
        var d = new Date();
        return 'rp_dismiss_' + d.getFullYear() + '-' + (d.getMonth()+1) + '-' + d.getDate();
    }

    function rpEsc(s) {
        var el = document.createElement('div');
        el.textContent = (s == null ? '' : String(s));
        return el.innerHTML;
    }

    // Server decides everything: non-premium members and fully-rated members
    // both get an empty list, so the popup never appears for them.
    fetch('trainer_session_rating.php?action=pending_ratings', {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(function(r){ return r.json(); })
    .then(function(res){
        if (!res.success || !res.pending || !res.pending.length) return;
        try { if (localStorage.getItem(rpTodayKey())) return; } catch(e) {}
        // Don't stack on top of the membership countdown modal (dashboard.php)
        if (document.body.classList.contains('acc-open')) return;

        var lead = document.getElementById('rpLead');
        lead.textContent = res.pending.length === 1
            ? 'You have 1 completed session waiting for your rating.'
            : 'You have ' + res.pending.length + ' completed sessions waiting for your rating.';

        var html = '';
        res.pending.forEach(function(s){
            html += '<div class="rp-item">' +
                '<div class="rp-item-info"><b>' + rpEsc(s.trainer_name) + '</b>' +
                '<span>' + rpEsc(s.session_date) + '</span></div>' +
                '<button class="rp-go" onclick="rpRate(' + parseInt(s.session_id, 10) + ')">' +
                '<i class="fas fa-star"></i> Rate now</button>' +
            '</div>';
        });
        document.getElementById('rpList').innerHTML = html;
        document.getElementById('rpModal').style.display = 'flex';
    })
    .catch(function(){ /* status unavailable — stay silent */ });

    window.rpRate = function(sessionId) {
        try { sessionStorage.setItem('jc_rate_session', String(sessionId)); } catch(e) {}
        document.getElementById('rpModal').style.display = 'none';
        // my_schedule.php auto-opens the rating modal from the sessionStorage
        // handoff. Prefer the SPA navigator; fall back to a full page load
        // (my_schedule.php is SPA-compatible and renders standalone too).
        if (typeof loadContent === 'function') {
            loadContent('my_schedule.php', 'My Schedule');
        } else if (window.parent && typeof window.parent.loadContent === 'function') {
            window.parent.loadContent('my_schedule.php', 'My Schedule');
        } else {
            window.location.href = 'my_schedule.php';
        }
    };

    window.rpLater = function() {
        try { localStorage.setItem(rpTodayKey(), '1'); } catch(e) {}
        document.getElementById('rpModal').style.display = 'none';
    };

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && document.getElementById('rpModal').style.display === 'flex') {
            rpLater();
        }
    });
})();
</script>