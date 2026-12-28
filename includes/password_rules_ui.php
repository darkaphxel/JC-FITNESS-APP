<?php
// ============================================================
// Password requirements box — the live checklist under every "set a password"
// form: sign-up (login.php), forgot-password + every account-setup link
// (reset_password.php), the imported-member setup (member/complete_registration.php),
// Trainer › My Profile and PM › Settings. (Member › Profile › Security has its
// own chips, built from the same rules.)
// Rules: includes/password_policy.php — the same ones the server enforces.
// Behaviour: assets/js/jc-password.js; look: assets/css/jc-password.css.
// ============================================================
require_once __DIR__ . '/password_policy.php';

/**
 * $forId     id of the new-password input
 * $confirmId id of the confirmation input (adds "Both passwords match"), or null
 * $o: id    — the box's id (default "{forId}Rules")
 *     base  — path from the page to the site root: '../' for pages in a folder, '' at the root
 *     note  — the small line under the list (false = none)
 * The box mounts itself, so it also works inside SPA fragments; a tab opened
 * before jc-password.js existed loads it on the spot.
 */
function jcPasswordRulesBox(string $forId, ?string $confirmId = null, array $o = []): string {
    $o += ['id' => $forId . 'Rules', 'base' => '../',
           'note' => 'Tip: use 12 or more characters to make it Strong.'];
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $items = '';
    foreach (jcPasswordRules() as $key => [$label]) {
        $items .= '<li class="jc-pwr-item" data-rule="' . $h($key) . '">' . $h($label) . '<span class="jc-pwr-sr"></span></li>';
    }
    if ($confirmId) $items .= '<li class="jc-pwr-item" data-rule="match">Both passwords match<span class="jc-pwr-sr"></span></li>';

    $asset = function (string $rel) use ($o) {
        $file = __DIR__ . '/../' . $rel;
        return $o['base'] . $rel . (is_file($file) ? '?v=' . filemtime($file) : '');
    };
    $mount = '<script>(function () {'
           . 'var go = function () { var b = document.getElementById(' . json_encode((string)$o['id']) . '); if (b && window.jcPasswordRules) window.jcPasswordRules.mount(b); };'
           . 'if (window.jcPasswordRules) { go(); return; }'
           . 'var s = document.querySelector("script[data-jc-pwr-js]");'
           . 'if (!s) { var l = document.createElement("link"); l.rel = "stylesheet"; l.href = ' . json_encode($asset('assets/css/jc-password.css')) . '; document.head.appendChild(l);'
           .   ' s = document.createElement("script"); s.src = ' . json_encode($asset('assets/js/jc-password.js')) . '; s.setAttribute("data-jc-pwr-js", ""); document.head.appendChild(s); }'
           . 's.addEventListener("load", go);'
           . '})();</script>';

    return '<div class="jc-pwr" id="' . $h($o['id']) . '" data-jc-pwr data-for="' . $h($forId) . '"'
         . ($confirmId ? ' data-confirm="' . $h($confirmId) . '"' : '')
         . ' data-policy="' . $h(json_encode(jcPasswordClientRules())) . '" data-level="0">'
         . '<div class="jc-pwr-head"><span class="jc-pwr-title">Your password needs</span>'
         .   '<span class="jc-pwr-meter" aria-hidden="true"><i></i><i></i><i></i><i></i></span>'
         .   '<span class="jc-pwr-level" aria-live="polite"></span></div>'
         . '<ul class="jc-pwr-list">' . $items . '</ul>'
         . ($o['note'] ? '<p class="jc-pwr-note">' . $h($o['note']) . '</p>' : '')
         . '</div>' . $mount;
}
