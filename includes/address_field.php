<?php
// ============================================================
// Address picker markup — Region → Province → City / municipality → Barangay
// + the "house no., street, subdivision" line. assets/js/jc-address.js composes
// them into ONE text field (members.address = "<street>, <Barangay>, <City>,
// <Province>"), so everything that reads the address (contract PDF, BA / PM
// views, Data Import) works unchanged. Used by BA Add Member, the imported-member
// setup page and the member profile; login.php writes the same data-part markup
// in its own style. The assets load from includes/ui_head.php.
// ============================================================

/**
 * $o: name   — the posted field (default "address")
 *     value  — the address on file
 *     id     — id of the value field; the parts get "{id}Region", "{id}Province",
 *              "{id}City", "{id}Barangay", "{id}Street" (point the label's `for` at "{id}Region")
 *     class  — the host form's input class (.jc-input, .pf-input, …)
 *     base   — path from the page to the site root (pages sit one level down: "../")
 * The markup mounts itself, so it also works inside SPA fragments. A tab opened
 * before jc-address.js had the barangay step (jcAddress.v < 2) keeps its old
 * copy in its <head>; then this loads the current one, which takes over.
 */
function jcAddressField(array $o = []): string {
    $o += ['name' => 'address', 'value' => '', 'id' => 'address', 'class' => 'jc-input', 'base' => '../'];
    $h   = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $id  = $h($o['id']);
    $cls = $h($o['class']);
    $val = html_entity_decode((string)$o['value'], ENT_QUOTES, 'UTF-8');   // older rows were stored escaped
    $asset = function (string $rel) use ($o) {
        $file = __DIR__ . '/../' . $rel;
        return $o['base'] . $rel . (is_file($file) ? '?v=' . filemtime($file) : '');
    };
    $mount = '<script>(function () {'
           . 'var go = function () { var v = document.getElementById(' . json_encode((string)$o['id']) . ');'
           .   ' if (v && window.jcAddress) window.jcAddress.mount(v.closest("[data-jc-addr]")); };'
           . 'if (window.jcAddress && window.jcAddress.v >= 2) { go(); return; }'
           . 'var s = document.querySelector("script[data-jc-addr-js=v2]");'
           . 'if (!s) { var l = document.createElement("link"); l.rel = "stylesheet"; l.href = ' . json_encode($asset('assets/css/jc-address.css')) . '; document.head.appendChild(l);'
           .   ' s = document.createElement("script"); s.src = ' . json_encode($asset('assets/js/jc-address.js')) . '; s.setAttribute("data-jc-addr-js", "v2"); document.head.appendChild(s); }'
           . 's.addEventListener("load", go);'
           . '})();</script>';
    return '<div class="jc-addr" data-jc-addr>'
         . '<input type="text" name="' . $h($o['name']) . '" id="' . $id . '" value="' . $h($val) . '" data-part="value" autocomplete="off" hidden>'
         . '<div class="jc-addr-sel" data-part="selects">'
         .   '<select class="' . $cls . '" id="' . $id . 'Region" data-part="region" aria-label="Region" disabled><option value="">Region</option></select>'
         .   '<select class="' . $cls . '" id="' . $id . 'Province" data-part="province" aria-label="Province" disabled><option value="">Province</option></select>'
         .   '<select class="' . $cls . '" id="' . $id . 'City" data-part="city" aria-label="City or municipality" disabled><option value="">City / municipality</option></select>'
         .   '<select class="' . $cls . '" id="' . $id . 'Barangay" data-part="barangay" aria-label="Barangay" disabled><option value="">Barangay</option></select>'
         . '</div>'
         . '<input type="text" class="' . $cls . '" id="' . $id . 'Street" data-part="street" maxlength="180" autocomplete="address-line1"'
         .   ' placeholder="House no., street, subdivision" aria-label="House number, street and subdivision">'
         . '<p class="jc-addr-hint" data-part="hint" aria-live="polite"></p>'
         . '</div>' . $mount;
}
