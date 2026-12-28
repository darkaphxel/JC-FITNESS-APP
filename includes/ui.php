<?php
// ============================================================
// JC UI — PHP helpers for the PM + BA design system.
// Markup matches assets/css/jc-ui.css + assets/js/jc-ui.js (see
// docs/ui_progress.md for the component API). Only PM/BA pages
// require this file; getStatusBadge() in functions.php is untouched
// for trainer/member pages.
// ============================================================

if (!function_exists('jcE')) {
    function jcE($s): string { return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }
}

// ── Formats ────────────────────────────────────────────────────────────────
/** "₱1,200.00" */
function jcMoney($n): string {
    $n = (float)$n;
    return ($n < 0 ? '-₱' : '₱') . number_format(abs($n), 2);
}
/** "₱12.4k" — chart axes only */
function jcMoneyCompact($n): string {
    $n = (float)$n; $a = abs($n); $s = $n < 0 ? '-₱' : '₱';
    if ($a >= 1e6) return $s . rtrim(rtrim(number_format($a / 1e6, 1), '0'), '.') . 'M';
    if ($a >= 1e3) return $s . rtrim(rtrim(number_format($a / 1e3, 1), '0'), '.') . 'k';
    return $s . number_format($a, 0);
}
/** "Sep 29, 2026" (— when empty) */
function jcDate($d): string {
    if (!$d || $d === '0000-00-00' || $d === '0000-00-00 00:00:00') return '—';
    $t = is_numeric($d) ? (int)$d : strtotime((string)$d);
    return $t ? date('M j, Y', $t) : '—';
}
/** "Sep 29, 2026 · 7:04 AM" */
function jcDateTime($d): string {
    if (!$d || $d === '0000-00-00 00:00:00') return '—';
    $t = is_numeric($d) ? (int)$d : strtotime((string)$d);
    return $t ? date('M j, Y', $t) . ' · ' . date('g:i A', $t) : '—';
}
/** "7:04 AM" */
function jcTime($d): string {
    if (!$d) return '—';
    $t = is_numeric($d) ? (int)$d : strtotime((string)$d);
    return $t ? date('g:i A', $t) : '—';
}
/** Initials for avatars: "Patricia Flores" → "PF" */
function jcInitials($first, $last = ''): string {
    $i = mb_strtoupper(mb_substr(trim((string)$first), 0, 1) . mb_substr(trim((string)$last), 0, 1));
    return $i !== '' ? $i : '?';
}

// ── Status badges ─────────────────────────────────────────────────────────
/** Maps any status word to a .jc-badge modifier. */
function jcBadgeVariant($status): string {
    $s = strtolower(trim((string)$status));
    $s = str_replace([' ', '_'], '-', $s);
    static $map = [
        'active' => 'active', 'completed' => 'completed', 'verified' => 'verified', 'positive' => 'positive',
        'paid' => 'success', 'approved' => 'success', 'granted' => 'success', 'present' => 'success', 'confirmed' => 'success',
        'assigned' => 'success', 'success' => 'success', 'resolved' => 'success', 'published' => 'success', 'sent' => 'success', 'replied' => 'success', 'read' => 'neutral',
        'pending' => 'pending', 'awaiting' => 'pending', 'processing' => 'pending', 'warning' => 'warning', 'tba' => 'pending', 'under-review' => 'pending', 'unread' => 'pending', 'open' => 'pending',
        'expired' => 'expired', 'failed' => 'failed', 'negative' => 'negative', 'rejected' => 'danger', 'overdue' => 'danger',
        'cancelled' => 'danger', 'canceled' => 'danger', 'denied' => 'danger', 'no-show' => 'danger', 'suspicious' => 'danger', 'flagged' => 'danger', 'danger' => 'danger', 'blocked' => 'danger',
        'inactive' => 'inactive', 'terminated' => 'terminated', 'neutral' => 'neutral', 'refunded' => 'neutral',
        'unassigned' => 'neutral', 'draft' => 'neutral', 'archived' => 'neutral', 'hidden' => 'neutral', 'none' => 'neutral', 'exit' => 'neutral',
        'scheduled' => 'info', 'rescheduled' => 'info', 'renewal' => 'renewal', 'info' => 'info', 'entry' => 'info', 'in-progress' => 'info', 'upcoming' => 'info',
    ];
    return $map[$s] ?? 'neutral';
}
/** <span class="jc-badge jc-badge--active">Active</span> — dot comes from CSS. */
function jcStatusBadge($status, $label = null, string $extraClass = ''): string {
    $label = $label ?? (string)$status;
    if ($label === '') $label = '—';
    return '<span class="jc-badge jc-badge--' . jcBadgeVariant($status) . ($extraClass ? ' ' . jcE($extraClass) : '') . '">' . jcE($label) . '</span>';
}

// ── Stars: fa-star ×5 (warning filled, faint empty) + "4.5" ─────────────────
function jcStars($rating, int $max = 5, bool $showNumber = true): string {
    if ($rating === null || $rating === '') {
        return '<span class="jc-stars"><span class="jc-stars-num jc-text-muted">—</span></span>';
    }
    $r = (float)$rating; $on = (int)round($r);
    $icons = '';
    for ($i = 1; $i <= $max; $i++) $icons .= '<i class="fa-solid fa-star' . ($i <= $on ? ' is-on' : '') . '"></i>';
    return '<span class="jc-stars" title="' . jcE(number_format($r, 1) . ' out of ' . $max) . '"><span class="jc-stars-icons" aria-hidden="true">' . $icons . '</span>'
         . ($showNumber ? '<span class="jc-stars-num">' . number_format($r, 1) . '</span>' : '') . '</span>';
}

// ── Empty state ───────────────────────────────────────────────────────────
/** $action: optional HTML (e.g. a "Clear filters" secondary button). */
function jcEmpty(string $title, string $text = '', string $icon = 'fa-inbox', string $action = '', string $extraClass = ''): string {
    return '<div class="jc-empty' . ($extraClass ? ' ' . jcE($extraClass) : '') . '"><i class="fa-solid ' . jcE($icon) . '" aria-hidden="true"></i>'
         . '<p class="jc-empty-title">' . jcE($title) . '</p>'
         . ($text !== '' ? '<p class="jc-empty-text">' . jcE($text) . '</p>' : '')
         . $action . '</div>';
}
/** Full-width empty row for a .jc-table body. */
function jcEmptyRow(int $colspan, string $title, string $text = 'Try a different search or filter.', string $icon = 'fa-magnifying-glass', string $action = ''): string {
    return '<tr class="jc-table-empty"><td colspan="' . $colspan . '">' . jcEmpty($title, $text, $icon, $action) . '</td></tr>';
}

// ── Stat tile ─────────────────────────────────────────────────────────────
/**
 * jcStat(['icon'=>'fa-users','label'=>'Active members','value'=>'1,204',
 *         'variant'=>'brand|success|warning|info|neutral',
 *         'delta'=>3.2 (null = none), 'deltaLabel'=>'vs last month', 'deltaGoodWhenDown'=>false,
 *         'sub'=>'optional muted caption (HTML-escaped)', 'subHtml'=>'…raw…',
 *         'onclick'=>'js…', 'href'=>'#', 'attrs'=>'extra attributes', 'id'=>'…'])
 * value is printed raw (callers pass formatted, escaped text) so <small> units work.
 */
function jcStat(array $o): string {
    $variant = $o['variant'] ?? 'brand';
    $cls = 'jc-stat' . ($variant !== 'brand' ? ' jc-stat--' . $variant : '');
    $foot = '';
    if (array_key_exists('delta', $o) && $o['delta'] !== null) {
        $d = (float)$o['delta'];
        $good = !empty($o['deltaGoodWhenDown']) ? $d < 0 : $d > 0;
        $dir = $d == 0 ? 'flat' : ($good ? 'up' : 'down');
        $icon = $d > 0 ? 'fa-arrow-up' : ($d < 0 ? 'fa-arrow-down' : 'fa-minus');
        $num = $o['deltaText'] ?? (($d > 0 ? '+' : '') . rtrim(rtrim(number_format($d, 1), '0'), '.') . '%');
        $foot .= '<span class="jc-delta jc-delta--' . $dir . '"><i class="fa-solid ' . $icon . '" aria-hidden="true"></i>' . jcE($num) . '</span>';
        if (!empty($o['deltaLabel'])) $foot .= '<span>' . jcE($o['deltaLabel']) . '</span>';
    }
    if (!empty($o['sub']))     $foot .= '<span>' . jcE($o['sub']) . '</span>';
    if (!empty($o['subHtml'])) $foot .= $o['subHtml'];
    $inner = '<div class="jc-stat-top"><span class="jc-stat-icon"><i class="fa-solid ' . jcE($o['icon'] ?? 'fa-chart-line') . '" aria-hidden="true"></i></span>'
           . '<span class="jc-stat-label">' . jcE($o['label'] ?? '') . '</span></div>'
           . '<div class="jc-stat-value">' . ($o['value'] ?? '—') . '</div>'
           . ($foot !== '' ? '<div class="jc-stat-foot">' . $foot . '</div>' : '');
    $attrs = (!empty($o['id']) ? ' id="' . jcE($o['id']) . '"' : '') . (!empty($o['attrs']) ? ' ' . $o['attrs'] : '');
    if (!empty($o['onclick']) || !empty($o['href'])) {
        return '<a href="' . jcE($o['href'] ?? '#') . '" class="' . $cls . '"' . $attrs
             . (!empty($o['onclick']) ? ' onclick="' . jcE($o['onclick']) . '"' : '') . '>' . $inner . '</a>';
    }
    return '<div class="' . $cls . '"' . $attrs . '>' . $inner . '</div>';
}

// ── Tables — server mode ──────────────────────────────────────────────────
/**
 * Reads q, page, per_page, sort, dir from GET.
 * $sortable = ['name' => 'u.last_name', …] (key → SQL expression, whitelisted).
 * Returns ['q','page','per_page','sort','dir','offset','order_sql'].
 */
function jcTableParams(array $sortable = [], string $defaultSort = '', string $defaultDir = 'asc', int $defaultPer = 10, array $perOptions = [10, 25, 50]): array {
    $q    = trim((string)($_GET['q'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $per  = (int)($_GET['per_page'] ?? $defaultPer);
    if (!in_array($per, $perOptions, true)) $per = $defaultPer;
    $sort = (string)($_GET['sort'] ?? $defaultSort);
    if (!isset($sortable[$sort])) $sort = $defaultSort;
    $dir  = strtolower((string)($_GET['dir'] ?? $defaultDir)) === 'desc' ? 'desc' : 'asc';
    $order = ($sort !== '' && isset($sortable[$sort])) ? $sortable[$sort] . ' ' . strtoupper($dir) : '';
    return ['q' => $q, 'page' => $page, 'per_page' => $per, 'sort' => $sort, 'dir' => $dir,
            'offset' => ($page - 1) * $per, 'order_sql' => $order, 'per_options' => $perOptions];
}
/** Clamp a page number once the total is known (keeps offset consistent). */
function jcTableClamp(array &$p, int $total): void {
    $pages = max(1, (int)ceil($total / max(1, $p['per_page'])));
    if ($p['page'] > $pages) { $p['page'] = $pages; $p['offset'] = ($pages - 1) * $p['per_page']; }
}
/** Current page file + GET merged with $overrides (null removes a key); drops the SPA cache-buster. */
function jcUrl(array $overrides = [], ?string $file = null): string {
    $params = $_GET;
    unset($params['_t'], $params['ajax']);
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') unset($params[$k]); else $params[$k] = $v;
    }
    $file = $file ?? basename($_SERVER['SCRIPT_NAME']);
    $qs = http_build_query($params);
    return $file . ($qs !== '' ? '?' . $qs : '');
}
/**
 * Toolbar for a .jc-table card (client or server mode).
 * $o: title, count (int), noun ('member'), nouns ('members'),
 *     search (bool, default true), q (server), placeholder,
 *     filters (raw HTML of <select class="jc-select" name=… / data-jc-filter=…>),
 *     actions (raw HTML: primary button), server (bool), keep (GET keys to preserve as hidden inputs),
 *     file (target page for server mode, default current script),
 *     view (server mode on a live page: a key for this toolbar's shape, e.g. the tab — when a live
 *           swap brings a toolbar with another key, it replaces this one instead of being re-synced).
 */
function jcTableToolbar(array $o): string {
    $server = !empty($o['server']);
    $count  = $o['count'] ?? null;
    $noun   = $o['noun'] ?? 'result';
    $nouns  = $o['nouns'] ?? $noun . 's';
    $countHtml = $count === null ? '' : '<span class="jc-table-count" data-jc-count data-noun="' . jcE($noun) . '" data-nouns="' . jcE($nouns) . '">'
               . number_format((int)$count) . ' ' . jcE((int)$count === 1 ? $noun : $nouns) . '</span>';
    $h = '<div class="jc-table-heading">' . (!empty($o['title']) ? '<h3 class="jc-table-title">' . jcE($o['title']) . '</h3>' : '') . $countHtml . '</div>';
    $tools = '';
    if (($o['search'] ?? true) !== false) {
        $q = $server ? (string)($o['q'] ?? '') : '';
        $label = $o['placeholder'] ?? 'Search…';
        $tools .= '<label class="jc-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>'
                . '<input type="search" ' . ($server ? 'name="q" ' : '') . 'data-jc-search value="' . jcE($q) . '" placeholder="' . jcE($label) . '" aria-label="' . jcE($o['searchLabel'] ?? 'Search') . '" autocomplete="off">'
                . '<button type="button" class="jc-search-clear" aria-label="Clear search"' . ($q === '' ? ' hidden' : '') . '><i class="fa-solid fa-xmark"></i></button></label>';
    }
    if (!empty($o['filters'])) $tools .= '<div class="jc-table-filters">' . $o['filters'] . (!empty($o['actions']) ? $o['actions'] : '') . '</div>';
    elseif (!empty($o['actions'])) $tools .= '<div class="jc-table-filters">' . $o['actions'] . '</div>';
    $h .= '<div class="jc-table-tools">' . $tools . '</div>';
    if (!$server) return '<div class="jc-table-toolbar">' . $h . '</div>';
    $hidden = '';
    foreach (($o['keep'] ?? []) as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '' && !is_array($_GET[$k])) $hidden .= '<input type="hidden" name="' . jcE($k) . '" value="' . jcE($_GET[$k]) . '">';
    }
    foreach (['sort', 'dir', 'per_page'] as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '' && !is_array($_GET[$k])) $hidden .= '<input type="hidden" name="' . $k . '" value="' . jcE($_GET[$k]) . '">';
    }
    $file = $o['file'] ?? basename($_SERVER['SCRIPT_NAME']);
    $view = isset($o['view']) ? ' data-jc-view="' . jcE($o['view']) . '"' : '';
    return '<form class="jc-table-toolbar" method="get" action="' . jcE($file) . '" data-jc-server' . $view . ' role="search">' . $hidden . $h . '</form>';
}
/** Sortable <th> for server mode. $align: '' | 'jc-num'. */
function jcSortTh(string $label, string $key, array $p, string $class = '', string $attrs = ''): string {
    $on  = ($p['sort'] ?? '') === $key;
    $dir = $on && ($p['dir'] ?? 'asc') === 'asc' ? 'desc' : 'asc';
    $icon = $on ? (($p['dir'] ?? 'asc') === 'asc' ? 'fa-arrow-up' : 'fa-arrow-down') : 'fa-sort';
    $aria = $on ? (($p['dir'] ?? 'asc') === 'asc' ? 'ascending' : 'descending') : 'none';
    $href = jcUrl(['sort' => $key, 'dir' => $dir, 'page' => null]);
    return '<th class="is-sortable' . ($on ? ' is-sorted' : '') . ($class ? ' ' . jcE($class) : '') . '" aria-sort="' . $aria . '"' . ($attrs ? ' ' . $attrs : '') . '>'
         . '<a class="jc-sort" href="' . jcE($href) . '" data-jc-nav>' . jcE($label) . '<i class="fa-solid ' . $icon . ' jc-sort-icon" aria-hidden="true"></i></a></th>';
}
/** Up to 5 page numbers with ellipsis (same as jc-ui.js). */
function jcPageList(int $cur, int $total): array {
    if ($total <= 5) return range(1, max(1, $total));
    if ($cur <= 3) return [1, 2, 3, 4, '…', $total];
    if ($cur >= $total - 2) return [1, '…', $total - 3, $total - 2, $total - 1, $total];
    return [1, '…', $cur - 1, $cur, $cur + 1, '…', $total];
}
/** Footer: "Showing 1–10 of 590" + Rows select + pager. Links preserve every other GET param. $attrs: raw extra attributes. */
function jcPagination(int $total, array $p, string $attrs = ''): string {
    $per = max(1, (int)$p['per_page']); $cur = max(1, (int)$p['page']);
    $pages = max(1, (int)ceil($total / $per)); if ($cur > $pages) $cur = $pages;
    $from = $total ? ($cur - 1) * $per + 1 : 0; $to = min($total, $cur * $per);
    $link = function (int $pg, string $label, string $cls, string $aria = '') use ($pages) {
        if ($pg < 1 || $pg > $pages) return '<span class="jc-pg ' . $cls . ' is-disabled" aria-hidden="true">' . $label . '</span>';
        return '<a class="jc-pg ' . $cls . '" href="' . jcE(jcUrl(['page' => $pg > 1 ? $pg : null])) . '" data-jc-nav' . ($aria ? ' aria-label="' . $aria . '"' : '') . '>' . $label . '</a>';
    };
    $pager = $link($cur - 1, '<i class="fa-solid fa-chevron-left"></i>', 'jc-pg-prev', 'Previous page');
    foreach (jcPageList($cur, $pages) as $pg) {
        if ($pg === '…') { $pager .= '<span class="jc-pg-gap">…</span>'; continue; }
        $pager .= $pg === $cur ? '<span class="jc-pg jc-pg-num is-current" aria-current="page">' . $pg . '</span>'
                               : $link($pg, (string)$pg, 'jc-pg-num', 'Page ' . $pg);
    }
    $pager .= '<span class="jc-pager-compact">Page ' . $cur . ' of ' . $pages . '</span>';
    $pager .= $link($cur + 1, '<i class="fa-solid fa-chevron-right"></i>', 'jc-pg-next', 'Next page');
    $opts = '';
    foreach (($p['per_options'] ?? [10, 25, 50]) as $o) $opts .= '<option value="' . $o . '"' . ($o === $per ? ' selected' : '') . '>' . $o . '</option>';
    $perUrl = str_replace('%5F%5FPER%5F%5F', '__PER__', jcUrl(['per_page' => '__PER__', 'page' => null]));
    return '<div class="jc-table-footer"' . ($attrs !== '' ? ' ' . $attrs : '') . '><div class="jc-table-info">Showing ' . number_format($from) . '–' . number_format($to) . ' of ' . number_format($total) . '</div>'
         . '<div class="jc-table-nav"><label class="jc-rows">Rows <select class="jc-select" data-jc-per-page="' . jcE($perUrl) . '">' . $opts . '</select></label>'
         . '<nav class="jc-pager" aria-label="Pagination">' . $pager . '</nav></div></div>';
}

// ── Period pills (text only) ──────────────────────────────────────────────
/**
 * Shared period switch. $options = ['last_3' => 'Last 3 months', …]; $hrefFor(key) builds each link.
 * A 'custom' option reveals From/To + Apply; $custom = ['from','to','param_from','param_to','hidden' => [k=>v]].
 */
function jcPeriodPills(array $options, string $current, callable $hrefFor, ?array $custom = null, string $label = 'Period'): string {
    $h = '<div class="jc-period"><nav class="jc-pills" aria-label="' . jcE($label) . '">';
    foreach ($options as $k => $text) {
        if ($k === 'custom' && $custom !== null) {
            $h .= '<button type="button" class="jc-pill" aria-pressed="' . ($k === $current ? 'true' : 'false') . '" data-jc-custom-toggle>' . jcE($text) . '</button>';
            continue;
        }
        $h .= '<a class="jc-pill" href="' . jcE($hrefFor($k)) . '" data-jc-nav aria-pressed="' . ($k === $current ? 'true' : 'false') . '">' . jcE($text) . '</a>';
    }
    $h .= '</nav>';
    if ($custom !== null) {
        $hidden = '';
        foreach (($custom['hidden'] ?? []) as $k => $v) $hidden .= '<input type="hidden" name="' . jcE($k) . '" value="' . jcE($v) . '">';
        $h .= '<form class="jc-period-custom" method="get" action="' . jcE($custom['action'] ?? basename($_SERVER['SCRIPT_NAME'])) . '" data-jc-period-custom' . ($current === 'custom' ? '' : ' hidden') . '>'
            . $hidden
            . '<label class="jc-period-field"><span>From</span><input type="date" class="jc-field" name="' . jcE($custom['param_from'] ?? 'from') . '" value="' . jcE($custom['from'] ?? '') . '" max="' . date('Y-m-d') . '"></label>'
            . '<label class="jc-period-field"><span>To</span><input type="date" class="jc-field" name="' . jcE($custom['param_to'] ?? 'to') . '" value="' . jcE($custom['to'] ?? '') . '" max="' . date('Y-m-d') . '"></label>'
            . '<button type="submit" class="jc-btn jc-btn--secondary">Apply</button></form>';
    }
    return $h . '</div>';
}

// ── Row actions ───────────────────────────────────────────────────────────
/** 32px icon button with tooltip. $attrs: raw attributes (onclick=…, data-…). */
function jcIconBtn(string $icon, string $label, string $attrs = '', string $extraClass = ''): string {
    return '<button type="button" class="jc-btn jc-btn--icon' . ($extraClass ? ' ' . jcE($extraClass) : '') . '" data-jc-tip="' . jcE($label) . '" aria-label="' . jcE($label) . '" ' . $attrs . '>'
         . '<i class="fa-solid ' . jcE($icon) . '" aria-hidden="true"></i></button>';
}
/**
 * Kebab menu. $items = [['label'=>'Edit','icon'=>'fa-pen-to-square','attrs'=>'onclick="…"'],
 *                       'divider', ['label'=>'Delete','icon'=>'fa-trash-can','danger'=>true,'attrs'=>…]]
 */
function jcRowMenu(array $items, string $label = 'More actions'): string {
    $h = '';
    foreach ($items as $it) {
        if ($it === 'divider') { $h .= '<div class="jc-menu-divider" role="separator"></div>'; continue; }
        $h .= '<button type="button" role="menuitem" class="jc-menu-item' . (!empty($it['danger']) ? ' jc-menu-item--danger' : '') . '" ' . ($it['attrs'] ?? '') . '>'
            . (!empty($it['icon']) ? '<i class="fa-solid ' . jcE($it['icon']) . '" aria-hidden="true"></i>' : '') . jcE($it['label']) . '</button>';
    }
    return '<div class="jc-menu"><button type="button" class="jc-btn jc-btn--icon" data-jc-menu aria-haspopup="menu" aria-expanded="false" aria-label="' . jcE($label) . '" data-jc-tip="' . jcE($label) . '">'
         . '<i class="fa-solid fa-ellipsis-vertical" aria-hidden="true"></i></button><div class="jc-menu-list" role="menu">' . $h . '</div></div>';
}

// ── Sparkline (SVG, same colours + values tag as jcChart) ─────────────────
/**
 * jcSparkline([12,18,9,…], ['id'=>'heroRevenue','type'=>'line|bar','labels'=>['₱1,200', …],'width'=>480,'height'=>48])
 * Rendered inside a .jc-card: jc-ui.js adds the values tag to that card's header.
 */
function jcSparkline(array $values, array $o = []): string {
    $values = array_map('floatval', array_values($values));
    $n = count($values);
    if ($n === 0) return '';
    $w = (int)($o['width'] ?? 480); $h = (int)($o['height'] ?? 48);
    $id = $o['id'] ?? ('spark' . substr(md5(json_encode($values)), 0, 8));
    $labels = $o['labels'] ?? [];
    $max = max($values); $min = min(0, min($values)); if ($max == $min) $max = $min + 1;
    $padT = 14; $padB = 3; $padX = 4;
    $uw = $w - $padX * 2; $uh = $h - $padT - $padB;
    $svg = '<svg class="jc-spark" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" role="img" aria-label="' . jcE($o['label'] ?? 'Trend') . '">';
    $isBar = ($o['type'] ?? 'line') === 'bar';
    $pts = [];
    if ($isBar) {
        $gap = 3; $bw = max(2, ($uw - $gap * ($n - 1)) / $n);
        foreach ($values as $i => $v) {
            $bh = max(2, ($v - $min) / ($max - $min) * $uh);
            $svg .= sprintf('<rect class="jc-spark-bar%s" x="%.1f" y="%.1f" width="%.1f" height="%.1f"/>', $i === $n - 1 ? ' is-last' : '', $padX + $i * ($bw + $gap), $padT + $uh - $bh, $bw, $bh);
            $pts[] = [$padX + $i * ($bw + $gap) + $bw / 2, $padT + $uh - $bh];
        }
    } else {
        foreach ($values as $i => $v) $pts[] = [$padX + ($n === 1 ? $uw / 2 : $i / ($n - 1) * $uw), $padT + $uh - ($v - $min) / ($max - $min) * $uh];
        $line = implode(' ', array_map(fn($p) => sprintf('%.1f,%.1f', $p[0], $p[1]), $pts));
        $area = sprintf('%.1f,%.1f ', $pts[0][0], $padT + $uh) . $line . sprintf(' %.1f,%.1f', $pts[$n - 1][0], $padT + $uh);
        $svg .= '<polygon class="jc-spark-area" points="' . $area . '"/>';
        $svg .= '<polyline class="jc-spark-line" points="' . $line . '"/>';
    }
    $svg .= '</svg>';
    // dots + value labels are HTML overlays (the SVG stretches horizontally; text/dots must not)
    $over = '';
    $step = $n > 12 ? (int)ceil($n / 12) : 1;
    foreach ($pts as $i => $p) {
        $labeled = $i % $step === 0 || $i === $n - 1;
        $left = sprintf('%.3f%%', $p[0] / $w * 100);
        if (!$isBar && ($labeled || $i === $n - 1)) {
            $over .= '<span class="jc-spark-pt' . ($i === $n - 1 ? '' : ' is-extra') . '" style="left:' . $left . ';top:' . round($p[1], 1) . 'px"></span>';
        }
        if ($labels && count($labels) === $n && $labeled) {
            $pos = $i === 0 ? ' is-first' : ($i === $n - 1 ? ' is-last' : '');
            $over .= '<span class="jc-spark-lbl' . $pos . '" style="left:' . $left . ';top:' . round(max(10, $p[1] - 4), 1) . 'px">' . jcE($labels[$i]) . '</span>';
        }
    }
    return '<div class="jc-spark-wrap" data-jc-spark="' . jcE($id) . '" style="height:' . $h . 'px">' . $svg . $over . '</div>';
}
