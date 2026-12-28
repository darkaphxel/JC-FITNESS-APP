<?php
// ============================================
// PM NOTIFICATIONS — rows shared by the header bell (dashboard.php,
// notifications_api.php?action=panel) and Communications › Inbox, so the
// two always show the same thing. When a new reference_type starts
// reaching project managers, add it to pmNotifMeta()/pmNotifLink().
// ============================================

/** [icon, label] for a reference_type. */
function pmNotifMeta(string $ref): array {
    $map = [
        'announcement'       => ['fa-bullhorn',   'Announcement'],
        'tba'                => ['fa-user-tag',   'Trainer assignment'],
        'trainer_assignment' => ['fa-user-tag',   'Trainer assignment'],
        'inactive_trainer'   => ['fa-user-clock', 'Trainer reassignment'],
        'staff_account'      => ['fa-user-shield', 'Staff account'],   // PM access given / taken away (staff.php)
    ];
    if (isset($map[$ref])) return $map[$ref];
    if (strpos($ref, 'payment') !== false) return ['fa-credit-card', 'Payment'];
    return ['fa-bell', 'Notification'];
}

/** Where opening a notification takes the PM: [page, title] for loadContent(). */
function pmNotifLink(string $ref, int $notifId): array {
    switch ($ref) {
        case 'tba':
        case 'trainer_assignment': return ['members.php', 'Members'];
        case 'inactive_trainer':   return ['trainers.php', 'Trainers'];
        case 'staff_account':      return ['staff.php', 'Staff Accounts'];
    }
    if (strpos($ref, 'payment') !== false) return ['payments.php', 'Payments'];
    // Announcements (and anything without a page of its own) open in the Inbox, expanded
    return ['communications.php?tab=inbox&focus=' . $notifId, 'Communications'];
}

/** The PM's latest in-app notifications, with the announcement's priority/sender when there is one. */
function pmNotifRows(int $uid, int $limit = 12): array {
    try {
        return Database::getInstance()->query("
            SELECT n.notification_id, n.subject, n.message, n.reference_type, n.reference_id, n.status, n.created_at,
                   a.priority, a.image_url, CONCAT(au.first_name, ' ', au.last_name) AS sender
            FROM notifications n
            LEFT JOIN announcements a ON n.reference_type = 'announcement' AND a.announcement_id = n.reference_id
            LEFT JOIN users au ON au.user_id = a.created_by
            WHERE n.user_id = :uid AND n.notification_type = 'In-App'
            ORDER BY n.created_at DESC, n.notification_id DESC
            LIMIT :lim
        ")->bind(':uid', $uid)->bind(':lim', max(1, $limit), PDO::PARAM_INT)->resultSet();
    } catch (Throwable $e) {
        error_log('pmNotifRows: ' . $e->getMessage());
        return [];
    }
}

/** Unread count + newest id — the bell polls this and only re-renders when it changes. */
function pmNotifPulse(int $uid): array {
    try {
        $r = Database::getInstance()->query("
            SELECT SUM(status IS NULL OR status <> 'Read') AS unread, MAX(notification_id) AS latest, COUNT(*) AS total
            FROM notifications WHERE user_id = :uid AND notification_type = 'In-App'
        ")->bind(':uid', $uid)->single();
        return ['unread' => (int)($r['unread'] ?? 0), 'latest' => (int)($r['latest'] ?? 0), 'total' => (int)($r['total'] ?? 0)];
    } catch (Throwable $e) {
        return ['unread' => 0, 'latest' => 0, 'total' => 0];
    }
}

/** Bell panel HTML (shared jcBellPanelHtml in includes/ui_header.php, PM options). */
function pmBellPanel(array $rows, int $unread): string {
    return jcBellPanelHtml($rows, $unread, [
        'interactive' => true,
        'select'      => false,
        'linkFor'     => function (string $ref, int $id) { return pmNotifLink($ref, $id); },
        'iconFor'     => function (string $ref) { return pmNotifMeta($ref)[0]; },
        'footerLabel' => 'View all notifications',
        'footerUrl'   => 'communications.php?tab=inbox',
        'footerTitle' => 'Communications',
    ]);
}
