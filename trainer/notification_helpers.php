<?php
// ============================================================================
// Shared trainer-notification helpers — the Notifications page
// (notifications.php and its ?action=feed live poll) and the header bell in
// dashboard.php all build their rows here, so a notification reads, looks and
// links the same everywhere. Read-only: no output, no writes.
// ============================================================================

// Filter tiles, "By type" grouping and each row's colour, in display order.
if (!function_exists('jcTrainerNotifCategories')) {
    function jcTrainerNotifCategories(): array {
        return [
            'announcements' => ['label' => 'Announcements', 'icon' => 'fa-bullhorn',       'tone' => 'purple'],
            'members'       => ['label' => 'Members',       'icon' => 'fa-user-group',     'tone' => 'green'],
            'schedule'      => ['label' => 'Schedule',      'icon' => 'fa-calendar-check', 'tone' => 'blue'],
            'messages'      => ['label' => 'Messages',      'icon' => 'fa-comment-dots',   'tone' => 'teal'],
            'other'         => ['label' => 'Other',         'icon' => 'fa-bell',           'tone' => 'gray'],
        ];
    }
}

// The trainer's In-App notifications, newest first, shaped for display.
if (!function_exists('jcTrainerInbox')) {
    function jcTrainerInbox($db, $user_id, int $limit = 200): array {
        // reference_type => [category, icon, action [label, page, page title] or null].
        // A new reference_type that starts reaching trainers belongs here, or it
        // falls into "Other".
        $map = [
            'announcement'       => ['announcements', 'fa-bullhorn',       null],
            'workout_needed'     => ['members',       'fa-dumbbell',       ['Plan workout',    'create_routine.php',    'Workout Planner']],
            'trainer_assignment' => ['members',       'fa-user-plus',      ['View members',    'my_members.php',        'My Members']],
            'timeoff'            => ['schedule',      'fa-umbrella-beach', ['My availability', 'availability.php',      'My Availability']],
            'availability'       => ['schedule',      'fa-clock',          ['My availability', 'availability.php',      'My Availability']],
            'session'            => ['schedule',      'fa-calendar-check', ['Open session',    'schedule_calendar.php', 'Sessions']],
            'chat_message'       => ['messages',      'fa-comment-dots',   ['Open chat',       'messages.php',          'Messages']],
        ];

        // chat_message rows resolve reference_id → conversation → member, so the
        // action opens that thread.
        $rows = $db->query("
            SELECT n.notification_id, n.subject, n.message, n.status, n.created_at,
                   n.reference_type, n.reference_id, a.priority,
                   CONCAT(u2.first_name, ' ', u2.last_name) AS sender_name,
                   c.member_id AS chat_member_id
            FROM notifications n
            LEFT JOIN announcements a ON n.reference_type = 'announcement' AND a.announcement_id = n.reference_id
            LEFT JOIN users u2        ON u2.user_id = a.created_by
            LEFT JOIN conversations c ON n.reference_type = 'chat_message' AND c.conversation_id = n.reference_id
            WHERE n.user_id = :uid AND n.notification_type = 'In-App'
            ORDER BY n.created_at DESC, n.notification_id DESC
            LIMIT :lim
        ")->bind(':uid', $user_id)->bind(':lim', max(1, min(200, $limit)))->resultSet();

        $items = [];
        foreach ($rows as $r) {
            $id  = (int)$r['notification_id'];
            $ts  = strtotime($r['created_at']);
            $ref = strtolower(trim((string)($r['reference_type'] ?? '')));
            $rid = (int)($r['reference_id'] ?? 0);

            // Subjects often lead with an emoji (some stored as a bare "?" by a
            // non-utf8mb4 connection); the row icon already says it. Announcement
            // text went through sanitize(), so decode it before the JS escapes it.
            $raw     = trim(html_entity_decode(strip_tags((string)$r['subject']), ENT_QUOTES, 'UTF-8'));
            $subject = preg_replace('/^[^\p{L}\p{N}]+/u', '', $raw);
            if ($subject === null) $subject = $raw; // invalid UTF-8
            if ($subject === '')   $subject = 'Notification';
            $message = trim(html_entity_decode(strip_tags((string)$r['message']), ENT_QUOTES, 'UTF-8'));

            if (isset($map[$ref]))                     [$cat, $icon, $link] = $map[$ref];
            elseif (strpos($ref, 'session') !== false) [$cat, $icon, $link] = $map['session'];
            elseif (strpos($ref, 'member') !== false)  [$cat, $icon, $link] = $map['trainer_assignment'];
            else                                       [$cat, $icon, $link] = ['other', 'fa-bell', null];

            if ($ref === 'timeoff') {
                if (stripos($subject, 'approved') !== false)     $icon = 'fa-calendar-check';
                elseif (stripos($subject, 'rejected') !== false) $icon = 'fa-calendar-xmark';
            }

            $cta = null;
            if ($link) {
                $page = $link[1];
                if ($ref === 'workout_needed' && $rid)                       $page .= '?member_id=' . $rid;
                // session notices open that session's drawer on Sessions (schedule_calendar.php?session=ID)
                if ($cat === 'schedule' && $rid && strpos($ref, 'session') !== false) $page .= '?session=' . $rid;
                if ($ref === 'chat_message' && !empty($r['chat_member_id'])) $page .= '?member_id=' . (int)$r['chat_member_id'];
                $cta = ['label' => $link[0], 'page' => $page, 'title' => $link[2]];
            }

            $items[] = [
                'k'       => $id,
                // Same rule as getUnreadCount(): anything but 'Read' (NULL aside).
                'unread'  => isset($r['status']) && $r['status'] !== 'Read',
                'cat'     => $cat,
                'icon'    => $icon,
                'subject' => $subject,
                'message' => $message,
                // Only flag what needs attention; "Normal" on every row is noise.
                'prio'    => in_array($r['priority'] ?? '', ['Urgent', 'Important'], true) ? $r['priority'] : null,
                'from'    => $ref === 'announcement' ? trim((string)($r['sender_name'] ?? '')) : '',
                'ts'      => $ts,
                'day'     => date('Y-m-d', $ts),
                'date'    => date(date('Y', $ts) === date('Y') ? 'M j' : 'M j, Y', $ts),
                'when'    => date('D, M j, Y · g:i A', $ts),
                'cta'     => $cta,
            ];
        }
        return $items;
    }
}

// Unread count + newest id — the bell's cheap "has anything changed?" check.
if (!function_exists('jcTrainerNotifPulse')) {
    function jcTrainerNotifPulse($db, $user_id): array {
        $row = $db->query("SELECT COALESCE(SUM(status != 'Read'), 0) AS unread,
                                  COALESCE(MAX(notification_id), 0) AS latest
                           FROM notifications
                           WHERE user_id = :uid AND notification_type = 'In-App'")
                  ->bind(':uid', $user_id)->single();
        return ['unread' => (int)($row['unread'] ?? 0), 'latest' => (int)($row['latest'] ?? 0)];
    }
}
