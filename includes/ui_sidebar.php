<?php
// ============================================================
// Shared sidebar for the PM and BA shells (built so trainer/member can adopt
// it later). Rendered from a per-role menu array:
//   ['section' => 'Label']                                        section label
//   ['label','icon','url','title','id','page','badge','badgeId',  item
//    'children' => [ [label,url,title], … ]]                      group (sub-menu)
// Behaviour (active state, groups, drawer) lives in assets/js/jc-ui.js
// (jcSidebarInit / jcNavActivate). Styles: .jc-sidebar in jc-ui.css.
// ============================================================

if (!function_exists('jcE')) {
    function jcE($s): string { return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('jcAssetUrl')) {
    /** ../assets/... URL for pages one level below the root, with ?v=filemtime (same rule as ui_head.php). */
    function jcAssetUrl(string $rel): string {
        $file = __DIR__ . '/../' . $rel;
        return '../' . $rel . (is_file($file) ? '?v=' . filemtime($file) : '');
    }
}

/** Project Manager menu — same items and URLs as before the sprint. */
function jcMenuPM(): array {
    return [
        ['section' => 'Overview'],
        ['label' => 'Dashboard', 'icon' => 'fa-gauge-high', 'url' => 'dashboard_content.php', 'title' => 'Dashboard'],
        ['section' => 'Management'],
        ['label' => 'Branches', 'icon' => 'fa-building', 'url' => 'branches.php', 'title' => 'Branches'],
        ['label' => 'Members', 'icon' => 'fa-users', 'id' => 'members', 'children' => [
            ['label' => 'All members', 'url' => 'members.php', 'title' => 'Members'],
            ['label' => 'Active', 'url' => 'members.php?status=Active', 'title' => 'Active Members'],
            ['label' => 'Expired', 'url' => 'members.php?status=Expired', 'title' => 'Expired Members'],
        ]],
        // Staff accounts = who can sign in to the PM / branch portals (several people per access; a new
        // branch's first manager is still added with the branch itself) + the trainer list, one group
        ['label' => 'Staff', 'icon' => 'fa-id-badge', 'id' => 'staff', 'children' => [
            ['label' => 'Staff accounts', 'url' => 'staff.php', 'title' => 'Staff Accounts'],
            ['label' => 'Trainers', 'url' => 'trainers.php', 'title' => 'Trainers'],
        ]],
        ['label' => 'Payments', 'icon' => 'fa-credit-card', 'url' => 'payments.php', 'title' => 'Payments'],
        ['section' => 'Feedback'],
        ['label' => 'Feedback & Ratings', 'icon' => 'fa-star', 'id' => 'feedback', 'children' => [
            ['label' => 'Gym Sentiment', 'url' => 'gym_sentiment.php', 'title' => 'Gym Sentiment'],
            ['label' => 'Trainer Sentiment', 'url' => 'trainer_sentiment.php', 'title' => 'Trainer Sentiment'],
        ]],
        ['section' => 'Insights'],
        ['label' => 'Reports', 'icon' => 'fa-chart-line', 'url' => 'reports.php', 'title' => 'Reports'],
        ['label' => 'Analytics', 'icon' => 'fa-chart-pie', 'url' => 'analytics.php', 'title' => 'Analytics'],
        ['section' => 'Communication'],
        ['label' => 'Communications', 'icon' => 'fa-envelope', 'url' => 'communications.php', 'title' => 'Communications'],
        ['section' => 'Content'],
        ['label' => 'Visual Page Builder', 'icon' => 'fa-layer-group', 'url' => 'page_builder.php', 'title' => 'Visual Page Builder'],
        ['section' => 'System'],
        ['label' => 'Settings', 'icon' => 'fa-gear', 'url' => 'settings.php', 'title' => 'Settings'],
        ['label' => 'Audit Trail', 'icon' => 'fa-clock-rotate-left', 'url' => 'audit_trail.php', 'title' => 'Audit Trail'],
    ];
}

/**
 * Brand Ambassador menu — mirrors the PM layout: Trainers and Feedback & Ratings
 * are groups, Reports + Analytics sit under Insights. Every page is limited to the
 * BA's own branch (session branch). 'also' = sub-pages that light up the item.
 * $gymToAnswer: gym feedback waiting for a reply (gfNeedsReplyCount(), last 30 days) —
 * the Gym Sentiment badge, which its reply window keeps current (#nav-gym-sentiment).
 */
function jcMenuBA(int $pendingApprovals = 0, int $announcements = 0, int $inquiries = 0, int $gymToAnswer = 0): array {
    return [
        ['section' => 'Overview'],
        ['label' => 'Dashboard', 'icon' => 'fa-gauge-high', 'url' => 'dashboard_content.php', 'page' => 'dashboard', 'title' => 'Branch Dashboard'],
        ['section' => 'Members'],
        ['label' => 'Members', 'icon' => 'fa-users', 'url' => 'members.php', 'page' => 'members', 'title' => 'Members', 'also' => 'assign_trainer.php manual_assign.php'],
        ['label' => 'Approve Members', 'icon' => 'fa-user-clock', 'url' => 'approve_members.php', 'page' => 'approve_members', 'title' => 'Approve Members', 'id' => 'nav-approve', 'badge' => $pendingApprovals],
        ['section' => 'Operations'],
        ['label' => 'Trainers', 'icon' => 'fa-dumbbell', 'id' => 'trainers', 'children' => [
            ['label' => 'Trainer list', 'url' => 'trainers.php', 'page' => 'trainers', 'title' => 'Trainers', 'also' => 'trainer_schedule.php'],
            ['label' => 'Trainer availability', 'url' => 'trainer_availability.php', 'page' => 'trainer_availability', 'title' => 'Trainer Availability'],
        ]],
        ['label' => 'Sessions', 'icon' => 'fa-calendar-check', 'url' => 'sessions.php', 'page' => 'sessions', 'title' => 'Sessions'],
        ['label' => 'Attendance', 'icon' => 'fa-clipboard-check', 'url' => 'attendance.php', 'page' => 'attendance', 'title' => 'Attendance', 'also' => 'upload_attendance.php'],
        ['label' => 'Payments', 'icon' => 'fa-credit-card', 'url' => 'payments.php', 'page' => 'payments', 'title' => 'Payments'],
        ['section' => 'Feedback'],
        ['label' => 'Feedback & Ratings', 'icon' => 'fa-star', 'id' => 'feedback', 'children' => [
            ['label' => 'Gym Sentiment', 'url' => 'gym_sentiment.php', 'page' => 'gym_sentiment', 'title' => 'Gym Sentiment', 'id' => 'nav-gym-sentiment', 'badge' => $gymToAnswer],
            ['label' => 'Trainer Sentiment', 'url' => 'trainer_sentiment.php', 'page' => 'trainer_sentiment', 'title' => 'Trainer Sentiment'],
        ]],
        ['section' => 'Insights'],
        ['label' => 'Reports', 'icon' => 'fa-chart-line', 'url' => 'reports.php', 'page' => 'reports', 'title' => 'Reports'],
        ['label' => 'Analytics', 'icon' => 'fa-chart-pie', 'url' => 'analytics.php', 'page' => 'analytics', 'title' => 'Analytics'],
        ['section' => 'Communication'],
        ['label' => 'Announcements', 'icon' => 'fa-bullhorn', 'url' => 'notifications.php', 'page' => 'notifications', 'title' => 'Announcements', 'badge' => $announcements],
        // Website contact-form inquiries; badge = not replied yet (inquiries.php keeps it current)
        ['label' => 'Inquiries', 'icon' => 'fa-inbox', 'url' => 'inquiries.php', 'page' => 'inquiries', 'title' => 'Inquiries', 'id' => 'nav-inquiries', 'badge' => $inquiries],
        // Settings › Data Import / Import History (brand_ambassador/settings.php) — same place as the PM's Settings
        ['section' => 'System'],
        ['label' => 'Settings', 'icon' => 'fa-gear', 'url' => 'settings.php', 'page' => 'settings', 'title' => 'Settings'],
    ];
}

function jcSidebarItemHtml(array $it, bool $child = false): string {
    $attrs = ' href="#" data-url="' . jcE($it['url']) . '" data-title="' . jcE($it['title'] ?? $it['label']) . '"'
           . (!empty($it['page']) ? ' data-page="' . jcE($it['page']) . '"' : '')
           . (!empty($it['also']) ? ' data-also="' . jcE($it['also']) . '"' : '')
           . (!empty($it['id']) ? ' id="' . jcE($it['id']) . '"' : '');
    $badge = !empty($it['badge']) ? '<span class="jc-sb-badge sb-badge">' . (int)$it['badge'] . '</span>' : '';
    if ($child) {
        return '<a class="jc-sb-item jc-sb-child"' . $attrs . '><span class="jc-sb-label">' . jcE($it['label']) . '</span>' . $badge . '</a>';
    }
    return '<a class="jc-sb-item"' . $attrs . '><i class="fa-solid ' . jcE($it['icon']) . ' jc-sb-icon" aria-hidden="true"></i><span class="jc-sb-label">' . jcE($it['label']) . '</span>' . $badge . '</a>';
}

/**
 * $o: role ('pm'|'ba' — used as the key for remembered groups), roleLabel, userName, photoUrl (optional).
 * Who is signed in shows once, in the profile card under the logo (the header shows the date and time
 * instead); Logout stays at the bottom.
 */
function jcRenderSidebar(array $menu, array $o): string {
    $role = $o['role'] ?? 'staff';
    $nav = '';
    foreach ($menu as $it) {
        if (isset($it['section'])) { $nav .= '<div class="jc-sb-section">' . jcE($it['section']) . '</div>'; continue; }
        if (!empty($it['children'])) {
            $gid = 'jcSbGroup-' . jcE($it['id'] ?? strtolower($it['label']));
            $kids = '';
            foreach ($it['children'] as $c) $kids .= jcSidebarItemHtml($c, true);
            $nav .= '<div class="jc-sb-group" data-group="' . jcE($it['id'] ?? strtolower($it['label'])) . '">'
                  . '<button type="button" class="jc-sb-item jc-sb-parent" aria-expanded="false" aria-controls="' . $gid . '">'
                  . '<i class="fa-solid ' . jcE($it['icon']) . ' jc-sb-icon" aria-hidden="true"></i><span class="jc-sb-label">' . jcE($it['label']) . '</span>'
                  . '<i class="fa-solid fa-chevron-down jc-sb-chev" aria-hidden="true"></i></button>'
                  . '<div class="jc-sb-children" id="' . $gid . '" role="group"><div class="jc-sb-children-inner">' . $kids . '</div></div></div>';
            continue;
        }
        $nav .= jcSidebarItemHtml($it);
    }
    // Names saved through the legacy sanitize() are HTML-encoded: decode once, escape once.
    $name = trim(html_entity_decode((string)($o['userName'] ?? ''), ENT_QUOTES, 'UTF-8'));
    $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
    $initials = $words ? mb_strtoupper(mb_substr($words[0], 0, 1) . (count($words) > 1 ? mb_substr(end($words), 0, 1) : '')) : '?';
    $avatar = !empty($o['photoUrl'])
        ? '<img src="' . jcE($o['photoUrl']) . '" alt="" data-initials="' . jcE($initials) . '" onerror="jcAvatarFallback(this)">'
        : '<span>' . jcE($initials) . '</span>';
    // Logos live in assets/images/ (there is no root logo.png): email_logo.png is the
    // light-background version, logo2.png the dark-background one.
    return '<aside class="jc-sidebar" id="jcSidebar" data-role="' . jcE($role) . '" aria-label="Main navigation">'
         . '<div class="jc-sb-logo">'
         .   '<img src="' . jcE(jcAssetUrl('assets/images/email_logo.png')) . '" alt="JC Fitness" class="jc-sb-logo-img jc-logo-light">'
         .   '<img src="' . jcE(jcAssetUrl('assets/images/logo2.png')) . '" alt="JC Fitness" class="jc-sb-logo-img jc-logo-dark">'
         .   '<button type="button" class="jc-btn jc-btn--icon jc-sb-close" data-jc-sb-close aria-label="Close navigation"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>'
         . '</div>'
         . '<div class="jc-sb-profile">'
         .   '<span class="jc-sb-avatar">' . $avatar . '</span>'
         .   '<span class="jc-sb-user-text"><span class="jc-sb-user-name" title="' . jcE($name) . '">' . jcE($name) . '</span><span class="jc-sb-user-role">' . jcE($o['roleLabel'] ?? '') . '</span></span>'
         . '</div>'
         . '<nav class="jc-sb-nav">' . $nav . '</nav>'
         . '<div class="jc-sb-footer">'
         .   '<a class="jc-sb-item" href="#" data-jc-logout><i class="fa-solid fa-right-from-bracket jc-sb-icon" aria-hidden="true"></i><span class="jc-sb-label">Logout</span></a>'
         . '</div>'
         . '</aside><div class="jc-sb-overlay" id="jcSbOverlay" data-jc-sb-close></div>';
}