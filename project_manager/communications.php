<?php
// ============================================
// PROJECT MANAGER - COMMUNICATIONS
// Compose · History (every announcement, PM + brand ambassadors) · Inbox.
// The page itself is includes/comms_page.php — shared with the Brand
// Ambassador's Announcements (brand_ambassador/notifications.php), which is
// the same page limited to the BA's branch.
// Shared logic: includes/comms_helpers.php · templates:
// includes/announcement_template_library.php · inbox rows:
// project_manager/notification_helpers.php (same rows as the bell).
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';

if (!isset($auth)) {
    if (class_exists('Auth') && method_exists('Auth', 'getInstance')) {
        $auth = Auth::getInstance();
    } elseif (class_exists('Auth')) {
        $auth = new Auth();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Authentication service unavailable.');
    }
}
$auth->requireRole(['project_manager']);
if (!isset($session)) {
    $session = Session::getInstance();
}

$cmRole  = 'pm';
$cmSelf  = 'communications.php';
$cmTitle = 'Communications';
require __DIR__ . '/../includes/comms_page.php';
