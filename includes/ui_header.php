<?php
// ============================================================
// Shared 64px header for the PM and BA shells:
//   hamburger (below 992px) · title (#headerTitle) [+ subtitle] ·
//   bell (fa-bell, dropdown panel supplied by the shell) · theme toggle ·
//   today's date and time (jcHeaderClockHtml — the trainer and member
//   shells use it too). Name, role and Logout live in the sidebar.
// Dropdowns use jc-ui.js [data-jc-dd] (class "open" on the panel).
// ============================================================

if (!function_exists('jcE')) {
    function jcE($s): string { return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }
}

/** Relative age for the bell list: "Just now", "5m ago", "3h ago", "2d ago", "Sep 29". */
function jcAgoLabel(string $datetime): string {
    $t = strtotime($datetime); $d = time() - $t;
    if ($d < 60) return 'Just now';
    if ($d < 3600) return floor($d / 60) . 'm ago';
    if ($d < 86400) return floor($d / 3600) . 'h ago';
    if ($d < 604800) return floor($d / 86400) . 'd ago';
    return date('M j', $t);
}

/**
 * Notification panel content for #notifDropdown.
 * $items: rows (notification_id, subject, message, reference_type, status, created_at [, priority]).
 * $o: interactive (mark read / delete handlers from the shell: BA dashboard.php, PM dashboard.php),
 *     select (bool, default true — multi-select mode; PM turns it off),
 *     linkFor (callable (ref_type, notification_id, row) → [page, title]), iconFor (callable ref_type → fa icon),
 *     footerLabel, footerUrl, footerTitle.
 */
function jcBellPanelHtml(array $items, int $unread, array $o = []): string {
    $interactive = !empty($o['interactive']);
    $selectable  = $interactive && ($o['select'] ?? true);
    $icons = ['announcement' => 'fa-bullhorn', 'approval' => 'fa-user-plus', 'workout_needed' => 'fa-dumbbell', 'member_registration' => 'fa-user-clock', 'inquiry' => 'fa-inbox'];
    $h = '<div class="notif-dd-header" id="notifDdHeaderNormal"><div class="notif-dd-title">Notifications'
       . ($unread > 0 ? '<span class="jc-badge jc-badge--danger jc-badge--nodot" id="notifNewChip">' . $unread . ' new</span>' : '') . '</div>'
       . '<div class="notif-dd-actions">';
    if ($selectable && $items) $h .= '<button type="button" class="notif-dd-select-toggle" onclick="toggleNotifSelectMode(event)">Select</button>';
    if ($interactive && $unread > 0) $h .= '<button type="button" class="notif-dd-markall" onclick="markAllNotifsRead(event)">Mark all read</button>';
    $h .= '</div></div>';
    if ($selectable) {
        $h .= '<div class="notif-dd-header" id="notifDdHeaderSelect" style="display:none;"><div class="notif-dd-title"><span id="notifSelCount">0</span> selected</div>'
            . '<div class="notif-dd-actions"><button type="button" class="notif-dd-markall" onclick="deleteSelectedNotifs(event)">Delete</button>'
            . '<button type="button" class="notif-dd-select-toggle" onclick="toggleNotifSelectMode(event)">Cancel</button></div></div>';
    }
    $h .= '<div class="notif-dd-list" id="notifDdList">';
    if (!$items) {
        $h .= '<div class="notif-dd-empty jc-empty jc-empty--compact"><i class="fa-solid fa-bell" aria-hidden="true"></i><p class="jc-empty-title">You\'re all caught up</p><p class="jc-empty-text">New notifications appear here.</p></div>';
    }
    foreach ($items as $ni) {
        $id = (int)$ni['notification_id'];
        $ref = (string)($ni['reference_type'] ?? '');
        $icon = isset($o['iconFor']) ? ($o['iconFor'])($ref) : ($icons[$ref] ?? (str_contains($ref, 'payment') ? 'fa-credit-card' : 'fa-bell'));
        $unreadRow = ($ni['status'] ?? '') !== 'Read';
        $msg = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)$ni['message']), ENT_QUOTES, 'UTF-8')));
        $prio = (string)($ni['priority'] ?? '');
        $prioChip = in_array($prio, ['Urgent', 'Important'], true)
            ? ' <span class="jc-badge jc-badge--' . ($prio === 'Urgent' ? 'danger' : 'warning') . ' jc-badge--nodot notif-dd-prio">' . $prio . '</span>' : '';
        $body = '<div class="notif-dd-icon"><i class="fa-solid ' . jcE($icon) . '" aria-hidden="true"></i></div>'
              . '<div class="notif-dd-body"><div class="notif-dd-subject">' . jcE(html_entity_decode(strip_tags((string)$ni['subject']), ENT_QUOTES, 'UTF-8')) . '</div>'
              . '<div class="notif-dd-msg">' . jcE(mb_substr($msg, 0, 80)) . (mb_strlen($msg) > 80 ? '…' : '') . '</div>'
              . '<div class="notif-dd-time">' . jcE(jcAgoLabel((string)$ni['created_at'])) . $prioChip . '</div></div>';
        if ($interactive) {
            [$page, $title] = isset($o['linkFor']) ? ($o['linkFor'])($ref, $id, $ni) : ['notifications.php', 'Notifications'];
            $h .= '<div class="notif-dd-item' . ($unreadRow ? ' unread' : '') . '" data-id="' . $id . '" role="button" tabindex="0"'
                . ' onkeydown="if(event.target===this&&(event.key===\'Enter\'||event.key===\' \')){event.preventDefault();this.click();}"'
                . ' onclick="handleNotifClick(' . $id . ', ' . jcE(json_encode($page)) . ', ' . jcE(json_encode($title)) . ', this)">'
                . ($selectable ? '<input type="checkbox" class="notif-dd-checkbox" aria-label="Select notification" onclick="event.stopPropagation()" onchange="toggleNotifSelect(' . $id . ', this.checked)">' : '')
                . ($unreadRow ? '<span class="notif-dd-dot"></span>' : '') . $body
                . '<button type="button" class="notif-dd-delete" onclick="deleteSingleNotif(event, ' . $id . ')" aria-label="Delete notification" data-jc-tip="Delete"><i class="fa-solid fa-trash-can" aria-hidden="true"></i></button></div>';
        } else {
            $h .= '<div class="notif-dd-item' . ($unreadRow ? ' unread' : '') . '">' . ($unreadRow ? '<span class="notif-dd-dot"></span>' : '') . $body . '</div>';
        }
    }
    $h .= '</div>';
    if (!empty($o['footerLabel'])) {
        $h .= '<div class="notif-dd-footer"><a href="#" onclick="closeNotifDropdown(); loadContent(' . jcE(json_encode($o['footerUrl'])) . ', ' . jcE(json_encode($o['footerTitle'] ?? '')) . '); return false;">' . jcE($o['footerLabel']) . '</a></div>';
    }
    return $h;
}

/**
 * Today's date and time for a shell header, in the gym's time zone (APP_TIMEZONE):
 * a date badge (month · day) beside the time over the weekday. The server renders
 * the current values so the first paint is right; jc-ui.js ([data-jc-clock]) keeps
 * them current, turning over on each new minute.
 *   'staff'  (PM, BA, trainer): calendar tile after a hairline divider
 *   'member': a pill with a brand-gradient badge
 */
function jcHeaderClockHtml(string $variant = 'staff'): string {
    $tz  = date_default_timezone_get();
    $now = new DateTime('now', new DateTimeZone($tz));
    return '<div class="jc-clock' . ($variant === 'member' ? ' jc-clock--member' : '') . '" data-jc-clock data-jc-clock-tz="' . jcE($tz) . '">'
         .   '<span class="jc-clock-cal" aria-hidden="true"><span class="jc-clock-mon" data-jc-clock-part="mon">' . $now->format('M') . '</span>'
         .     '<span class="jc-clock-day" data-jc-clock-part="day">' . $now->format('j') . '</span></span>'
         .   '<span class="jc-clock-text">'
         .     '<time class="jc-clock-time" data-jc-clock-part="time" datetime="' . $now->format('Y-m-d\TH:i') . '">' . $now->format('g:i A') . '</time>'
         .     '<span class="jc-clock-date" data-jc-clock-part="weekday" aria-hidden="true">' . $now->format('l') . '</span>'
         .     '<span class="jc-sr-only" data-jc-clock-part="full">' . $now->format('l, F j, Y') . '</span>'
         .   '</span>'
         . '</div>';
}

/**
 * $o: title, subtitle (optional), unread (int), bellPanel (raw HTML placed inside #notifDropdown).
 */
function jcRenderHeader(array $o): string {
    $unread = (int)($o['unread'] ?? 0);
    return '<header class="jc-header" id="jcHeader">'
         . '<button type="button" class="jc-btn jc-btn--icon jc-hamburger" id="hamburgerBtn" data-jc-sb-open aria-label="Open navigation" aria-controls="jcSidebar" aria-expanded="false"><i class="fa-solid fa-bars" aria-hidden="true"></i></button>'
         . '<div class="jc-header-title"><h1 id="headerTitle">' . jcE($o['title'] ?? '') . '</h1>'
         .   (isset($o['subtitle']) ? '<p id="headerSubtitle">' . jcE($o['subtitle']) . '</p>' : '') . '</div>'
         . '<div class="jc-header-actions">'
         .   '<div class="jc-dd-wrap notif-bell-wrap" id="notifBellWrap">'
         .     '<button type="button" class="jc-btn jc-btn--icon" id="notifBellBtn" data-jc-dd="notifDropdown" aria-haspopup="true" aria-expanded="false" aria-label="Notifications" data-jc-tip="Notifications">'
         .       '<i class="fa-solid fa-bell" aria-hidden="true"></i>'
         .       '<span class="jc-header-badge notif-badge" id="notifBadge"' . ($unread > 0 ? '' : ' style="display:none;"') . '>' . ($unread > 9 ? '9+' : $unread) . '</span>'
         .     '</button>'
         .     '<div class="jc-dd notif-dropdown" id="notifDropdown">' . ($o['bellPanel'] ?? '') . '</div>'
         .   '</div>'
         .   '<button type="button" class="jc-btn jc-btn--icon" id="themeToggle" aria-label="Toggle dark mode" data-jc-tip="Toggle dark mode"><i class="fa-solid fa-moon" id="themeIcon" aria-hidden="true"></i></button>'
         .   jcHeaderClockHtml()
         . '</div>'
         . '</header>';
}
