<?php
// ============================================================
// Height / weight fields with a unit switch (ft·in ⇄ cm, kg ⇄ lb).
// Markup only. Behaviour: assets/js/jc-body-units.js; look:
// assets/css/jc-body-units.css (both loaded by includes/ui_head.php).
//
// The one named field is a hidden text input holding centimetres or
// kilograms: what every handler validates (50–250 cm, 20–300 kg, as in
// includes/registration_rules.php) and stores (members.height / weight).
// It's type=text, not type=hidden, so form.reset() restores it. The visible
// controls have no name, so switching units never counts as an edit.
// The public sign-up form (login.php) has its own copy of this UI.
// ============================================================

/**
 * @param string $kind  'height' | 'weight'
 * @param mixed  $value stored cm / kg, or null
 * @param array  $o     id (of the stored field; default = $kind), name (default = $kind),
 *                      label, input_class, label_class
 */
function jcBodyUnitField(string $kind, $value = null, array $o = []): string {
    $e     = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $id    = $e($o['id'] ?? $kind);
    $name  = $e($o['name'] ?? $kind);
    $label = $e($o['label'] ?? ucfirst($kind));
    $ic    = $e($o['input_class'] ?? '');
    $lc    = $e($o['label_class'] ?? '');
    $val   = (is_numeric($value) && (float)$value > 0) ? $e((float)$value) : '';

    $stored = "<input type=\"text\" name=\"{$name}\" id=\"{$id}\" value=\"{$val}\" data-part=\"value\" hidden>";
    $hint   = '<div class="jc-bu-hint" data-part="hint" aria-live="polite"><i class="fas fa-right-left"></i><span></span></div>';

    if ($kind === 'height') {
        $ft = '<option value="">Feet</option>';
        for ($i = 3; $i <= 7; $i++)  $ft .= "<option value=\"{$i}\">{$i} ft</option>";
        $in = '<option value="">Inches</option>';
        for ($i = 0; $i <= 11; $i++) $in .= "<option value=\"{$i}\">{$i} in</option>";
        return <<<HTML
<div class="jc-bu" data-jc-bu="height">
    <div class="jc-bu-head">
        <label class="{$lc}" for="{$id}Ft">{$label}</label>
        <div class="jc-bu-seg" role="group" aria-label="{$label} unit">
            <button type="button" data-unit="ftin" aria-pressed="true">ft · in</button>
            <button type="button" data-unit="cm" aria-pressed="false">cm</button>
        </div>
    </div>
    <div class="jc-bu-pane jc-bu-ftin" data-pane="ftin">
        <select class="{$ic}" id="{$id}Ft" data-part="ft" aria-label="{$label}, feet">{$ft}</select>
        <select class="{$ic}" data-part="in" aria-label="{$label}, inches">{$in}</select>
    </div>
    <div class="jc-bu-pane jc-bu-affix" data-pane="cm" hidden>
        <input type="text" class="{$ic}" id="{$id}Cm" data-part="cm" inputmode="decimal" autocomplete="off" placeholder="e.g. 170" aria-label="{$label} in centimetres">
        <span>cm</span>
    </div>
    {$stored}
    {$hint}
</div>
HTML;
    }

    return <<<HTML
<div class="jc-bu" data-jc-bu="weight">
    <div class="jc-bu-head">
        <label class="{$lc}" for="{$id}Num">{$label}</label>
        <div class="jc-bu-seg" role="group" aria-label="{$label} unit">
            <button type="button" data-unit="kg" aria-pressed="true">kg</button>
            <button type="button" data-unit="lb" aria-pressed="false">lb</button>
        </div>
    </div>
    <div class="jc-bu-affix">
        <input type="text" class="{$ic}" id="{$id}Num" data-part="num" inputmode="decimal" autocomplete="off" placeholder="e.g. 65">
        <span data-part="tag">kg</span>
    </div>
    {$stored}
    {$hint}
</div>
HTML;
}
