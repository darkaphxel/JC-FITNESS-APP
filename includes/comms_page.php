<?php
// ============================================
// COMMUNICATIONS PAGE — the PM's "Communications" and the Brand Ambassador's
// "Announcements" are this one page:
//   Compose — an email-style composer: To · Title · Message · toolbar · send bar.
//   History — announcements with reach, read rate and email/SMS delivery;
//             details, duplicate, pin, delete.
//   Inbox   — PM only: their own notifications (the header bell's "View all").
//
// The including page signs the user in, then sets:
//   $cmRole   'pm' | 'ba'
//   $cmSelf   its own file name — every AJAX call and link goes back to it
//   $cmTitle  the page title
// For a Brand Ambassador it is the same page, limited to their branch:
//   - To: everyone at the branch, its members by status, its staff (trainers /
//     brand ambassadors — never the Project Manager) or chosen people there;
//   - In-app + Email: texts use paid SMS credits, so SMS stays with the PM;
//   - History: the branch's announcements + those sent to the BA. Only what a
//     brand ambassador of the branch sent can be pinned, deleted or resent, and
//     recipient lists / read rates count people of the branch only;
//   - no Inbox tab (the BA's bell has their notifications).
// The limits are enforced on the server (comms_helpers.php $scope, cmRights()).
//
// Recipients get the in-app notification the moment it's sent. Email/SMS
// copies go into announcement_deliveries and are sent in short, resumable
// chunks (action=deliver), so a big audience can't time out the request.
// Templates: announcement_template_library.php, opened in a library modal
// (Starred · Frequently used · categories · search · preview) and offered in
// the composer's "Start from" row; each sender's stars and use counts live in
// comms_template_prefs (comms_helpers.php).
// ============================================

require_once __DIR__ . '/comms_helpers.php';

if (!isset($cmRole) || !in_array($cmRole, ['pm', 'ba'], true)) {
    http_response_code(500);
    exit('Communications: the page role is not set.');
}
$cmSelf  = $cmSelf  ?? ($cmRole === 'pm' ? 'communications.php' : 'notifications.php');
$cmTitle = $cmTitle ?? ($cmRole === 'pm' ? 'Communications' : 'Announcements');
$session = $session ?? Session::getInstance();
if ($cmRole === 'pm') require_once __DIR__ . '/../project_manager/notification_helpers.php';

$db        = Database::getInstance();
$user_id   = (int)$session->getUserId();
$schema_ok = commsEnsureSchema();
$scope     = $cmRole === 'ba' ? ((int)$session->getBranchId() ?: null) : null;   // a BA's branch: every audience + History
$noBranch  = $cmRole === 'ba' && !$scope;                                       // a BA account without a branch can't send
$scopeName = '';
if ($scope) {
    $scopeName = commsBranches()[$scope] ?? '';
    if ($scopeName === '') {   // an inactive branch isn't in commsBranches()
        $br = $db->query("SELECT branch_name FROM branches WHERE branch_id = :b")->bind(':b', $scope)->single();
        $scopeName = commsText($br['branch_name'] ?? '') ?: 'your branch';
    }
}
$tplLib = require __DIR__ . '/announcement_template_library.php';
$tplIds = array_flip(array_column($tplLib['templates'], 'id'));

if (!defined('CM_JSON')) define('CM_JSON', JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);

// ── Display helpers ─────────────────────────────────────────────────

/** Audience text for History/detail: the stored label, or rebuilt for rows sent before labels existed. */
function cmAudience(array $a): string {
    if (!empty($a['audience_label'])) return commsText($a['audience_label']);
    $branch = commsText($a['branch_name'] ?? '') ?: 'a branch';
    $byBA   = ($a['sender_role'] ?? '') === 'brand_ambassador';   // the old BA page: 'branch' = its trainers, 'all' = the branch
    $status = ['Active' => 'Active', 'Expired' => 'Expired', 'Expiring' => 'Expiring in 7 days'][$a['member_status_filter'] ?? ''] ?? null;
    switch ($a['target_type']) {
        case 'trainer':            return 'Trainer · ' . (commsText($a['target_trainer_name'] ?? '') ?: 'one trainer');
        case 'branch':             return $byBA ? 'Trainers · ' . $branch : 'Everyone at ' . $branch;
        case 'members_only':       return 'Members' . ($status ? ' · ' . $status : '') . ($byBA || !empty($a['branch_id']) ? ' · ' . $branch : '');
        case 'trainers_only':      return 'Trainers';
        case 'branch_ambassadors': return 'Club admins';
        case 'staff':              return 'All staff';
        case 'custom':             return 'Selected people';
        case 'all':                return $byBA ? 'Everyone at ' . $branch : 'Everyone';
        default:                   return 'Announcement';
    }
}

/** Compose fields that recreate an announcement's audience (Duplicate). */
function cmSpecFromRow(array $a, array $recipients): array {
    $bid = !empty($a['branch_id']) ? (int)$a['branch_id'] : '';
    // Only the old BA page (no stored label) used 'branch' for "all trainers" and 'all' for the branch;
    // BA announcements sent from this page store the same target types as the PM's.
    $legacyBA = ($a['sender_role'] ?? '') === 'brand_ambassador' && empty($a['audience_label']);
    $people = function () use ($recipients) {
        return ['audience' => 'people', 'people' => array_map(function ($r) {
            return ['id' => $r['id'], 'name' => $r['name'], 'role' => $r['role'], 'branch' => $r['branch'], 'status' => null, 'email' => true, 'phone' => true];
        }, $recipients)];
    };
    switch ($a['target_type']) {
        case 'members_only':       return ['audience' => 'members', 'member_status' => $a['member_status_filter'] ?? '', 'branch_id' => $bid];
        case 'trainers_only':      return ['audience' => 'staff', 'staff_role' => 'trainer', 'branch_id' => $bid];
        case 'branch_ambassadors': return ['audience' => 'staff', 'staff_role' => 'brand_ambassador', 'branch_id' => $bid];
        case 'staff':              return ['audience' => 'staff', 'staff_role' => 'all', 'branch_id' => $bid];
        case 'branch':             return $legacyBA ? ['audience' => 'staff', 'staff_role' => 'trainer', 'branch_id' => $bid] : ['audience' => 'branch', 'branch_id' => $bid];
        case 'all':                return $legacyBA && $bid ? ['audience' => 'branch', 'branch_id' => $bid] : ['audience' => 'all'];
        default:                   return $people(); // trainer, custom
    }
}

/** The PM's inbox, shaped for the Inbox tab's script. */
function cmInboxItems(int $uid): array {
    $out = [];
    foreach (pmNotifRows($uid, 100) as $n) {
        $ref = (string)($n['reference_type'] ?? '');
        [$icon, $label] = pmNotifMeta($ref);
        [$page, $title] = pmNotifLink($ref, (int)$n['notification_id']);
        $subject = preg_replace('/^[^\p{L}\p{N}]+/u', '', commsText(strip_tags((string)$n['subject']))) ?: $label;
        $out[] = [
            'id'       => (int)$n['notification_id'],
            'subject'  => $subject,
            'message'  => commsText(strip_tags((string)$n['message'])),
            'icon'     => $icon,
            'label'    => $label,
            'unread'   => ($n['status'] ?? '') !== 'Read',
            'at'       => $n['created_at'],
            'priority' => $n['priority'] ?? null,
            'sender'   => commsText($n['sender'] ?? ''),
            'image'    => !empty($n['image_url']) ? UPLOAD_URL . $n['image_url'] : '',
            'link'     => strpos($page, 'communications.php') === 0 ? null : ['page' => $page, 'title' => $title],
        ];
    }
    return $out;
}

/**
 * What a sender may do with one announcement. PM: everything. Brand Ambassador ($scope):
 * see = it belongs to their branch or was sent to them; manage (pin, delete, resend
 * emails) = a brand ambassador of their branch sent it.
 */
function cmRights(int $annId, int $uid, ?int $scope): array {
    if (!$scope) return ['see' => true, 'manage' => true];
    $r = Database::getInstance()->query("SELECT a.branch_id, r.role_name,
                (SELECT 1 FROM notifications n WHERE n.reference_type = 'announcement' AND n.reference_id = a.announcement_id AND n.user_id = :me LIMIT 1) AS got
             FROM announcements a JOIN users u ON u.user_id = a.created_by LEFT JOIN roles r ON r.role_id = u.role_id
             WHERE a.announcement_id = :id")->bind(':me', $uid)->bind(':id', $annId)->single();
    if (!$r) return ['see' => false, 'manage' => false];
    $own = (int)$r['branch_id'] === $scope;
    return ['see' => $own || !empty($r['got']), 'manage' => $own && $r['role_name'] === 'brand_ambassador'];
}

// ════════════════════════════════════════════════════════════════════
// AJAX — POST action=… (csrf) or GET ajax=…
// ════════════════════════════════════════════════════════════════════
$cm_action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : (string)($_GET['ajax'] ?? '');
if ($cm_action !== '') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $out = function (array $a, int $code = 200) {
        http_response_code($code);
        echo json_encode($a, CM_JSON);
        exit;
    };
    if (!$schema_ok) {
        $out(['success' => false, 'message' => 'Announcements need a one-time database update (migrations/2026_10_communications_hub.sql). Nothing was sent.'], 500);
    }
    if ($noBranch) {
        $out(['success' => false, 'message' => 'Your account isn\'t linked to a branch yet, so there is no one to send to. Ask the Project Manager to set your branch in Staff accounts.'], 403);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $out(['success' => false, 'message' => 'This page is out of date. Reload it and try again — nothing was sent.'], 403);
    }
    $annId = (int)($_POST['announcement_id'] ?? $_GET['id'] ?? 0);
    $rights = ['see' => true, 'manage' => true];
    if ($scope && in_array($cm_action, ['deliver', 'retry_failed', 'toggle_pin', 'delete_announcement', 'detail'], true)) {
        $rights = cmRights($annId, $user_id, $scope);
        if ($cm_action === 'detail' ? !$rights['see'] : !$rights['manage']) {
            $out(['success' => false, 'message' => $cm_action === 'detail'
                ? 'This announcement isn\'t available to you.'
                : 'Only announcements a club admin of your branch sent can be changed here.'], 403);
        }
    }

    try {
        switch ($cm_action) {

        // ── Who a draft would reach (Compose summary) ──
        case 'audience_preview':
            $spec = commsAudienceSpec($_POST, $scope);
            $rec  = commsResolveRecipients($spec, $user_id, $scope);
            $out(['success' => true, 'label' => commsAudienceLabel($spec, $rec)] + commsSummary($rec));

        // ── Compose › Preview › Email: the real template, rendered for an iframe ──
        case 'email_preview':
            $title = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($_POST['title'] ?? '')))) ?: 'Your title';
            $body  = trim(str_replace(["\r\n", "\r"], "\n", strip_tags((string)($_POST['message'] ?? '')))) ?: 'Your message will appear here.';
            $prio  = in_array($_POST['priority'] ?? '', ['Normal', 'Important', 'Urgent'], true) ? $_POST['priority'] : 'Normal';
            $first = trim(strip_tags((string)($_POST['first_name'] ?? ''))) ?: 'Juan';
            $img = null; $opts = ['date' => date('M j, Y'), 'preheader' => $body, 'logoSrc' => APP_URL . '/assets/images/email_logo_on_dark.png'];
            $reuse = (string)($_POST['reuse_image'] ?? '');
            if (preg_match('#^announcements/[A-Za-z0-9_.-]+$#', $reuse) && is_file(UPLOAD_PATH . $reuse)) {
                $img = UPLOAD_URL . $reuse;
                if ($dim = @getimagesize(UPLOAD_PATH . $reuse)) { $opts['imageW'] = $dim[0]; $opts['imageH'] = $dim[1]; }
            } elseif (!empty($_POST['local_image'])) {
                $img = '__CM_LOCAL_IMG__';   // the page swaps in the photo it hasn't uploaded yet
                $opts['imageW'] = (int)($_POST['image_w'] ?? 0); $opts['imageH'] = (int)($_POST['image_h'] ?? 0);
            }
            $out(['success' => true, 'subject' => ($prio === 'Urgent' ? '[URGENT] ' : '') . $title,
                  'html' => renderAnnouncementEmail($first, $title, nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')), $prio, $img, $opts)]);

        // ── People picker ──
        case 'search_people':
            $out(['success' => true] + commsSearchPeople($_GET, $user_id, 30, (int)($_GET['offset'] ?? 0), !empty($_GET['all']), $scope));

        // ── Inbox refresh (bell ↔ page) — PM ──
        case 'inbox':
            if ($cmRole !== 'pm') $out(['success' => false, 'message' => 'Unknown action.'], 400);
            $out(['success' => true, 'items' => cmInboxItems($user_id)] + pmNotifPulse($user_id));

        // ── Template stars ──
        case 'tpl_star':
            $tid = (string)($_POST['template_id'] ?? '');
            if (!isset($tplIds[$tid])) $out(['success' => false, 'message' => 'That template no longer exists.'], 404);
            if (!commsTemplateStar($user_id, $tid, ($_POST['starred'] ?? '') === '1')) {
                $out(['success' => false, 'message' => 'Stars can\'t be saved right now. Please try again later.'], 500);
            }
            $out(['success' => true, 'starred' => commsTemplatePrefs($user_id)['starred']]);

        // ── Send ──
        case 'send_announcement':
            // The same token again (double click, retry after a dropped connection)
            // returns the first result instead of sending a second time.
            $token  = substr(preg_replace('/[^A-Za-z0-9-]/', '', (string)($_POST['send_token'] ?? '')), 0, 64);
            $tokens = $_SESSION['cm_send_tokens'] ?? [];
            if ($token !== '' && isset($tokens[$token])) $out($tokens[$token] + ['duplicate' => true]);

            $title = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($_POST['title'] ?? ''))));
            $body  = trim(preg_replace("/\n{3,}/", "\n\n", str_replace(["\r\n", "\r"], "\n", strip_tags((string)($_POST['message'] ?? '')))));
            if ($title === '') throw new InvalidArgumentException('Add a title.');
            if ($body === '')  throw new InvalidArgumentException('Write a message.');
            if (mb_strlen($title) > COMMS_TITLE_MAX) throw new InvalidArgumentException('Keep the title to ' . COMMS_TITLE_MAX . ' characters or fewer.');
            if (mb_strlen($body) > COMMS_BODY_MAX)   throw new InvalidArgumentException('Keep the message to ' . number_format(COMMS_BODY_MAX) . ' characters or fewer.');
            $priority = in_array($_POST['priority'] ?? '', ['Normal', 'Important', 'Urgent'], true) ? $_POST['priority'] : 'Normal';
            $pinned   = ($_POST['is_pinned'] ?? '0') === '1' ? 1 : 0;
            $tplId    = (string)($_POST['template_id'] ?? '');
            $tplId    = isset($tplIds[$tplId]) ? $tplId : '';

            $expires = null;
            $inDays  = (int)($_POST['expires_in'] ?? 0);
            if (in_array($inDays, [1, 3, 7, 30], true)) {
                $expires = date('Y-m-d H:i:s', strtotime("+{$inDays} days"));
            } elseif (!empty($_POST['expires_at'])) {
                $dt = DateTime::createFromFormat('Y-m-d\TH:i', (string)$_POST['expires_at']);
                if (!$dt) throw new InvalidArgumentException('The "Show until" date isn\'t valid.');
                if ($dt->getTimestamp() <= time() + 300) throw new InvalidArgumentException('"Show until" has to be later than now.');
                $expires = $dt->format('Y-m-d H:i:s');
            }

            $wantEmail = ($_POST['channel_email'] ?? '0') === '1';
            $wantSms   = ($_POST['channel_sms'] ?? '0') === '1';
            if ($wantSms && $cmRole !== 'pm')    throw new InvalidArgumentException('Texts are sent by the Project Manager. Send this in-app and by email instead.');
            if ($wantEmail && !isEmailEnabled()) throw new InvalidArgumentException('Email is turned off in Settings. Turn it on there, or send in-app only.');
            if ($wantSms && !isSMSEnabled())     throw new InvalidArgumentException('SMS is turned off in Settings. Turn it on there, or send without SMS.');

            $spec       = commsAudienceSpec($_POST, $scope);
            $recipients = commsResolveRecipients($spec, $user_id, $scope);
            if (!$recipients) throw new InvalidArgumentException('No one matches this audience right now, so there is nobody to send it to.');
            [$targetType, $statusFilter, $branchId] = commsTargetColumns($spec);
            if ($scope) $branchId = $scope;   // a BA's announcements always belong to their branch (History, rights)
            $label = commsAudienceLabel($spec, $recipients);

            // Photo: a new upload, or the one from the announcement being duplicated
            $image = null; $uploaded = false;
            if (!empty($_FILES['image']['name'])) {
                try { $image = handleAnnouncementImageUpload(); } catch (Exception $e) { throw new InvalidArgumentException($e->getMessage()); }
                $uploaded = $image !== null;
            } elseif (preg_match('#^announcements/[A-Za-z0-9_.-]+$#', (string)($_POST['reuse_image'] ?? '')) && is_file(UPLOAD_PATH . $_POST['reuse_image'])) {
                $image = (string)$_POST['reuse_image'];
            }

            $now = date('Y-m-d H:i:s');
            $queue = [];
            foreach ($recipients as $r) {
                if ($wantEmail && filter_var(trim((string)$r['email']), FILTER_VALIDATE_EMAIL)) $queue[] = [0, (int)$r['user_id'], 'Email'];
                if ($wantSms && normalizePhoneNumber($r['contact_number'] ?? '') !== null)    $queue[] = [0, (int)$r['user_id'], 'SMS'];
            }
            $channels = 'In-App' . ($wantEmail ? ', Email' : '') . ($wantSms ? ', SMS' : '');

            $pdo = $db->getConnection();
            try {
                $pdo->beginTransaction();
                $db->query("INSERT INTO announcements
                            (branch_id, created_by, title, body, priority, target_type, member_status_filter, target_id, audience_label,
                             is_pinned, expires_at, delivery_channel, recipient_count, image_url, created_at)
                            VALUES (:bid, :by, :title, :body, :prio, :tt, :msf, NULL, :label, :pin, :exp, :ch, :rc, :img, :now)")
                   ->bind(':bid', $branchId)->bind(':by', $user_id)->bind(':title', $title)->bind(':body', $body)
                   ->bind(':prio', $priority)->bind(':tt', $targetType)->bind(':msf', $statusFilter)->bind(':label', $label)
                   ->bind(':pin', $pinned)->bind(':exp', $expires)->bind(':ch', $channels)->bind(':rc', count($recipients))
                   ->bind(':img', $image)->bind(':now', $now)->execute();
                $newId = (int)$db->lastInsertId();

                commsInsertRows('notifications',
                    ['user_id', 'notification_type', 'subject', 'message', 'reference_type', 'reference_id', 'status', 'created_at'],
                    array_map(function ($r) use ($title, $body, $newId, $now) {
                        return [(int)$r['user_id'], 'In-App', $title, $body, 'announcement', $newId, 'Pending', $now];
                    }, $recipients));
                foreach ($queue as &$q) $q[0] = $newId;
                unset($q);
                commsInsertRows('announcement_deliveries', ['announcement_id', 'user_id', 'channel'], $queue);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($uploaded && $image) @unlink(UPLOAD_PATH . $image);
                error_log('Communications send failed: ' . $e->getMessage());
                $out(['success' => false, 'message' => 'The announcement could not be saved, so nothing was sent. Please try again.'], 500);
            }
            try { logActivity('CREATE_ANNOUNCEMENT', 'announcements', $newId); } catch (Throwable $e) { /* never fail a send over the audit log */ }
            if ($tplId !== '') commsTemplateUsed($user_id, $tplId);   // "Frequently used"

            $qEmail = count(array_filter($queue, function ($q) { return $q[2] === 'Email'; }));
            $qSms   = count($queue) - $qEmail;
            $msg = 'Sent to ' . number_format(count($recipients)) . ' ' . (count($recipients) === 1 ? 'person' : 'people') . '.';
            if ($qEmail || $qSms) $msg .= ' ' . trim(($qEmail ? number_format($qEmail) . ' email' . ($qEmail === 1 ? '' : 's') : '') . ($qEmail && $qSms ? ' and ' : '') . ($qSms ? number_format($qSms) . ' text' . ($qSms === 1 ? '' : 's') : '')) . ' are on the way.';
            $result = ['success' => true, 'announcement_id' => $newId, 'title' => $title, 'recipients' => count($recipients),
                       'label' => $label, 'queued' => ['email' => $qEmail, 'sms' => $qSms], 'message' => $msg, 'template_id' => $tplId];
            if ($token !== '') {
                $tokens[$token] = $result;
                $_SESSION['cm_send_tokens'] = array_slice($tokens, -20, null, true);
            }
            $out($result);

        // ── Send the next chunk of queued emails/texts ──
        case 'deliver':
            // Release the session lock: a 15s chunk must not freeze the sender's other requests
            session_write_close();
            @set_time_limit(90);
            $res = commsDeliverChunk($annId, 15.0);
            if (empty($res['ok'])) $out(['success' => false, 'message' => $res['message'] ?? 'Could not send.'], 404);
            $out(['success' => true, 'counts' => ['Email' => $res['Email'], 'SMS' => $res['SMS']],
                  'paused' => $res['paused'], 'email_left' => $res['email_left']]);

        case 'retry_failed':
            $n = commsRequeueFailed($annId);
            $out(['success' => true, 'requeued' => $n, 'counts' => commsDeliveryCounts([$annId])[$annId]]);

        case 'toggle_pin':
            $db->query("UPDATE announcements SET is_pinned = 1 - is_pinned WHERE announcement_id = :id")->bind(':id', $annId)->execute();
            $row = $db->query("SELECT is_pinned FROM announcements WHERE announcement_id = :id")->bind(':id', $annId)->single();
            if (!$row) $out(['success' => false, 'message' => 'This announcement no longer exists.'], 404);
            try { logActivity('UPDATE_ANNOUNCEMENT', 'announcements', $annId); } catch (Throwable $e) {}
            $out(['success' => true, 'pinned' => (int)$row['is_pinned'] === 1]);

        case 'delete_announcement':
            $row = $db->query("SELECT image_url FROM announcements WHERE announcement_id = :id")->bind(':id', $annId)->single();
            if (!$row) $out(['success' => false, 'message' => 'This announcement was already deleted.'], 404);
            $pdo = $db->getConnection();
            try {
                $pdo->beginTransaction();
                // Every copy in recipients' inboxes (in-app + email/SMS records); the queue and reads cascade
                $db->query("DELETE FROM notifications WHERE reference_type = 'announcement' AND reference_id = :id")->bind(':id', $annId)->execute();
                $db->query("DELETE FROM announcements WHERE announcement_id = :id")->bind(':id', $annId)->execute();
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            if (!empty($row['image_url'])) {
                $still = $db->query("SELECT COUNT(*) c FROM announcements WHERE image_url = :img")->bind(':img', $row['image_url'])->single();
                if ((int)($still['c'] ?? 0) === 0 && is_file(UPLOAD_PATH . $row['image_url'])) @unlink(UPLOAD_PATH . $row['image_url']);
            }
            try { logActivity('DELETE_ANNOUNCEMENT', 'announcements', $annId); } catch (Throwable $e) {}
            $out(['success' => true]);

        // ── History detail ──
        case 'detail':
            $a = $db->query("SELECT a.*, CONCAT(u.first_name, ' ', u.last_name) AS sent_by, r.role_name AS sender_role, b.branch_name,
                                    (SELECT CONCAT(tu.first_name, ' ', tu.last_name) FROM trainers t2 JOIN users tu ON tu.user_id = t2.user_id
                                      WHERE a.target_type = 'trainer' AND t2.trainer_id = a.target_id) AS target_trainer_name
                             FROM announcements a JOIN users u ON u.user_id = a.created_by
                             LEFT JOIN roles r ON r.role_id = u.role_id LEFT JOIN branches b ON b.branch_id = a.branch_id
                             WHERE a.announcement_id = :id")->bind(':id', $annId)->single();
            if (!$a) $out(['success' => false, 'message' => 'This announcement no longer exists.'], 404);
            $manage = $rights['manage'];

            // A BA sees the people of their branch only (an announcement to everyone reaches other branches too)
            $inBranch = $scope ? ' AND u.branch_id = ' . (int)$scope : '';
            $recips = [];
            $readN = 0;
            foreach ($db->query("SELECT n.user_id, n.status, n.read_at, u.first_name, u.last_name, r.role_name, b.branch_name
                                 FROM notifications n JOIN users u ON u.user_id = n.user_id{$inBranch}
                                 LEFT JOIN roles r ON r.role_id = u.role_id LEFT JOIN branches b ON b.branch_id = u.branch_id
                                 WHERE n.reference_type = 'announcement' AND n.reference_id = :id AND n.notification_type = 'In-App'
                                 ORDER BY u.first_name, u.last_name LIMIT 5000")->bind(':id', $annId)->resultSet() as $r) {
                $read = $r['status'] === 'Read';
                if ($read) $readN++;
                $recips[] = ['id' => (int)$r['user_id'], 'name' => commsFullName($r), 'role' => (string)$r['role_name'],
                             'branch' => commsText($r['branch_name'] ?? ''), 'read' => $read, 'read_at' => $r['read_at']];
            }
            $legacy = ['Email' => 0, 'SMS' => 0];
            $failures = [];
            $deliv = ['Email' => null, 'SMS' => null];
            if ($manage) {
                foreach ($db->query("SELECT notification_type t, COUNT(*) c FROM notifications
                                     WHERE reference_type = 'announcement' AND reference_id = :id AND notification_type IN ('Email','SMS')
                                     GROUP BY notification_type")->bind(':id', $annId)->resultSet() as $r) {
                    $legacy[$r['t']] = (int)$r['c'];
                }
                $failures = array_map(function ($r) {
                    return ['name' => commsFullName($r), 'channel' => $r['channel'], 'error' => $r['last_error'] ?: 'Not sent'];
                }, $db->query("SELECT d.channel, d.last_error, u.first_name, u.last_name FROM announcement_deliveries d
                               JOIN users u ON u.user_id = d.user_id
                               WHERE d.announcement_id = :id AND (d.status = 'Failed' OR (d.status = 'Sending' AND d.updated_at < NOW() - INTERVAL 10 MINUTE))
                               ORDER BY u.first_name LIMIT 50")->bind(':id', $annId)->resultSet());
                $deliv = commsDeliveryCounts([$annId])[$annId];
            }

            $out(['success' => true, 'item' => [
                'id'         => (int)$a['announcement_id'],
                'title'      => commsText($a['title']),
                'body'       => commsText($a['body']),
                'priority'   => $a['priority'],
                'pinned'     => (int)$a['is_pinned'] === 1,
                'image'      => !empty($a['image_url']) ? UPLOAD_URL . $a['image_url'] : '',
                'image_path' => (string)($a['image_url'] ?? ''),
                'audience'   => cmAudience($a),
                'channels'   => array_values(array_filter(array_map('trim', explode(',', (string)($a['delivery_channel'] ?: 'In-App'))), function ($c) { return $c !== '' && $c !== 'System'; })) ?: ['In-App'],
                'sent_by'    => commsText($a['sent_by']),
                'sender_role'=> $a['sender_role'],
                'mine'       => (int)$a['created_by'] === $user_id,
                'manage'     => $manage,
                'created'    => $a['created_at'],
                'expires'    => $a['expires_at'],
                'expired'    => !empty($a['expires_at']) && strtotime($a['expires_at']) <= time(),
                'recipient_count' => $manage ? ((int)($a['recipient_count'] ?? count($recips)) ?: count($recips)) : count($recips),
                'read'       => $readN,
                'inbox'      => count($recips),
                'recipients' => $recips,
                'deliv'      => $deliv,
                'legacy'     => $legacy,
                'failures'   => $failures,
                'spec'       => cmSpecFromRow($a, $recips),
            ]]);

        default:
            $out(['success' => false, 'message' => 'Unknown action.'], 400);
        }
    } catch (InvalidArgumentException $e) {
        $out(['success' => false, 'message' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log('Communications [' . $cm_action . ']: ' . $e->getMessage());
        $out(['success' => false, 'message' => 'Something went wrong on our side. Please try again.'], 500);
    }
}

// ════════════════════════════════════════════════════════════════════
// PAGE DATA
// ════════════════════════════════════════════════════════════════════
$cm_tabs  = $cmRole === 'pm' ? ['compose', 'history', 'inbox'] : ['compose', 'history'];
$cm_tab   = in_array($_GET['tab'] ?? '', $cm_tabs, true) ? $_GET['tab'] : 'compose';
$email_on = isEmailEnabled();
$sms_on   = $cmRole === 'pm' && isSMSEnabled();   // texts are the PM's channel
$branches = $scope ? [$scope => $scopeName] : ($schema_ok ? commsBranches() : []);
$history  = [];
$stats    = ['sent' => 0, 'reach' => 0, 'read' => 0, 'queued' => 0, 'failed' => 0];
$counts   = ['all' => 0, 'members' => [], 'staff' => [], 'branch' => []];
$inbox    = $cmRole === 'pm' ? cmInboxItems($user_id) : [];
$pulse    = $cmRole === 'pm' ? pmNotifPulse($user_id) : ['unread' => 0];
$ok       = $schema_ok && !$noBranch;

if ($ok) {
    // Audience sizes for the option cards and pills (sender excluded; same rules as commsResolveRecipients)
    $everyone = commsEveryoneWhere();
    if ($scope) {
        $counts['all'] = (int)($db->query("SELECT COUNT(*) c FROM users u JOIN roles r ON r.role_id = u.role_id LEFT JOIN members m ON m.user_id = u.user_id
                                            WHERE u.is_active = 1 AND u.user_id <> :me AND u.branch_id = :bid AND r.role_name <> 'project_manager' AND {$everyone}")
                                   ->bind(':me', $user_id)->bind(':bid', $scope)->single()['c'] ?? 0);
        $counts['branch'][(string)$scope] = $counts['all'];
        foreach (['' => null, 'Active' => 'Active', 'Expiring' => 'Expiring', 'Expired' => 'Expired'] as $key => $filter) {
            $c = $db->query("SELECT COUNT(*) c FROM users u JOIN members m ON m.user_id = u.user_id
                             WHERE u.is_active = 1 AND u.user_id <> :me AND u.branch_id = :bid AND " . memberStatusWhereClause($filter))
                    ->bind(':me', $user_id)->bind(':bid', $scope)->single();
            $counts['members'][$key] = ['' => (int)($c['c'] ?? 0)];
        }
        $counts['staff'] = ['all' => ['' => 0], 'trainer' => ['' => 0], 'brand_ambassador' => ['' => 0]];
        foreach ($db->query("SELECT r.role_name, COUNT(*) c FROM users u JOIN roles r ON r.role_id = u.role_id
                             WHERE u.is_active = 1 AND u.user_id <> :me AND u.branch_id = :bid AND r.role_name IN ('trainer','brand_ambassador')
                             GROUP BY r.role_name")->bind(':me', $user_id)->bind(':bid', $scope)->resultSet() as $r) {
            $counts['staff'][$r['role_name']][''] = (int)$r['c'];
            $counts['staff']['all'][''] += (int)$r['c'];
        }
    } else {
        $counts['all'] = (int)($db->query("SELECT COUNT(*) c FROM users u JOIN roles r ON r.role_id = u.role_id LEFT JOIN members m ON m.user_id = u.user_id
                                            WHERE u.is_active = 1 AND u.user_id <> :me AND {$everyone}")->bind(':me', $user_id)->single()['c'] ?? 0);
        foreach ($db->query("SELECT u.branch_id, COUNT(*) c FROM users u JOIN roles r ON r.role_id = u.role_id LEFT JOIN members m ON m.user_id = u.user_id
                             WHERE u.is_active = 1 AND u.user_id <> :me AND u.branch_id IS NOT NULL AND {$everyone} GROUP BY u.branch_id")->bind(':me', $user_id)->resultSet() as $r) {
            $counts['branch'][(string)$r['branch_id']] = (int)$r['c'];
        }
        foreach (['' => null, 'Active' => 'Active', 'Expiring' => 'Expiring', 'Expired' => 'Expired'] as $key => $filter) {
            $row = ['' => 0];
            foreach ($db->query("SELECT u.branch_id, COUNT(*) c FROM users u JOIN members m ON m.user_id = u.user_id
                                 WHERE u.is_active = 1 AND u.user_id <> :me AND " . memberStatusWhereClause($filter) . " GROUP BY u.branch_id")->bind(':me', $user_id)->resultSet() as $r) {
                $row[''] += (int)$r['c'];
                if ($r['branch_id'] !== null) $row[(string)$r['branch_id']] = (int)$r['c'];
            }
            $counts['members'][$key] = $row;
        }
        $counts['staff'] = ['all' => ['' => 0], 'trainer' => ['' => 0], 'brand_ambassador' => ['' => 0]];
        foreach ($db->query("SELECT r.role_name, u.branch_id, COUNT(*) c FROM users u JOIN roles r ON r.role_id = u.role_id
                             WHERE u.is_active = 1 AND u.user_id <> :me AND r.role_name IN ('trainer','brand_ambassador','project_manager')
                             GROUP BY r.role_name, u.branch_id")->bind(':me', $user_id)->resultSet() as $r) {
            $b = $r['branch_id'] !== null ? (string)$r['branch_id'] : null;
            foreach (array_unique(['all', $r['role_name']]) as $role) {
                if (!isset($counts['staff'][$role])) continue;
                $counts['staff'][$role][''] += (int)$r['c'];
                if ($b !== null) $counts['staff'][$role][$b] = ($counts['staff'][$role][$b] ?? 0) + (int)$r['c'];
            }
        }
    }

    // Stats — last 30 days (a BA: what the brand ambassadors of their branch sent)
    $ownJoin = $scope ? ' JOIN users su ON su.user_id = a.created_by JOIN roles sr ON sr.role_id = su.role_id' : '';
    $ownOnly = $scope ? " AND a.branch_id = " . (int)$scope . " AND sr.role_name = 'brand_ambassador'" : '';
    $stats['sent'] = (int)($db->query("SELECT COUNT(*) c FROM announcements a{$ownJoin} WHERE a.created_at >= NOW() - INTERVAL 30 DAY{$ownOnly}")->single()['c'] ?? 0);
    $rr = $db->query("SELECT COUNT(*) total, COALESCE(SUM(n.status = 'Read'), 0) readn
                      FROM notifications n JOIN announcements a ON a.announcement_id = n.reference_id{$ownJoin}
                      WHERE n.reference_type = 'announcement' AND n.notification_type = 'In-App' AND a.created_at >= NOW() - INTERVAL 30 DAY{$ownOnly}")->single();
    $stats['reach'] = (int)($rr['total'] ?? 0);
    $stats['read']  = (int)($rr['readn'] ?? 0);
    $dq = $db->query("SELECT COALESCE(SUM(d.status = 'Queued'), 0) queued,
                             COALESCE(SUM(d.status = 'Failed' OR (d.status = 'Sending' AND d.updated_at < NOW() - INTERVAL 10 MINUTE)), 0) failed
                      FROM announcement_deliveries d JOIN announcements a ON a.announcement_id = d.announcement_id{$ownJoin}
                      WHERE 1 = 1{$ownOnly}")->single();
    $stats['queued'] = (int)($dq['queued'] ?? 0);
    $stats['failed'] = (int)($dq['failed'] ?? 0);

    // History (a BA: their branch's announcements + the ones sent to them)
    $histSql = "SELECT a.announcement_id, a.title, a.body, a.priority, a.target_type, a.member_status_filter, a.target_id,
                       a.audience_label, a.is_pinned, a.expires_at, a.delivery_channel, a.recipient_count, a.image_url,
                       a.created_at, a.created_by, a.branch_id,
                       CONCAT(u.first_name, ' ', u.last_name) AS sent_by, r.role_name AS sender_role, b.branch_name,
                       (SELECT CONCAT(tu.first_name, ' ', tu.last_name) FROM trainers t2 JOIN users tu ON tu.user_id = t2.user_id
                         WHERE a.target_type = 'trainer' AND t2.trainer_id = a.target_id) AS target_trainer_name
                FROM announcements a JOIN users u ON u.user_id = a.created_by
                LEFT JOIN roles r ON r.role_id = u.role_id LEFT JOIN branches b ON b.branch_id = a.branch_id"
             . ($scope ? " WHERE a.branch_id = :bid
                           OR EXISTS (SELECT 1 FROM notifications n WHERE n.reference_type = 'announcement' AND n.reference_id = a.announcement_id AND n.user_id = :me)" : '')
             . " ORDER BY a.is_pinned DESC, a.created_at DESC, a.announcement_id DESC LIMIT 200";
    $hq = $db->query($histSql);
    if ($scope) $hq->bind(':bid', $scope)->bind(':me', $user_id);
    $history = $hq->resultSet();
}

// What this sender may change on each row (PM: everything)
$hist_manage = [];
foreach ($history as $a) {
    $hist_manage[(int)$a['announcement_id']] = !$scope || ((int)$a['branch_id'] === $scope && $a['sender_role'] === 'brand_ambassador');
}
$hist_ids = array_keys($hist_manage);
$hist_reads = []; $hist_sent = []; $hist_deliv = [];
if ($hist_ids) {
    $pdo = $db->getConnection();
    $ph  = implode(',', array_fill(0, count($hist_ids), '?'));
    // a BA's reach / read rate count the people of their branch
    $st  = $pdo->prepare("SELECT n.reference_id, n.notification_type, COUNT(*) total, SUM(n.status = 'Read') readn FROM notifications n"
                       . ($scope ? ' JOIN users ru ON ru.user_id = n.user_id AND ru.branch_id = ' . (int)$scope : '')
                       . " WHERE n.reference_type = 'announcement' AND n.reference_id IN ($ph) GROUP BY n.reference_id, n.notification_type");
    $st->execute($hist_ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['notification_type'] === 'In-App') $hist_reads[(int)$r['reference_id']] = ['total' => (int)$r['total'], 'read' => (int)$r['readn']];
        elseif (!empty($hist_manage[(int)$r['reference_id']])) $hist_sent[(int)$r['reference_id']][$r['notification_type']] = (int)$r['total'];
    }
    $hist_deliv = commsDeliveryCounts(array_keys(array_filter($hist_manage)));
}
$has_other_pm = false; $has_pm = false; $has_other_ba = false;
foreach ($history as $a) {
    if ($a['sender_role'] === 'project_manager') { $has_pm = true; if ((int)$a['created_by'] !== $user_id) $has_other_pm = true; }
    if ($a['sender_role'] === 'brand_ambassador' && (int)$a['created_by'] !== $user_id) $has_other_ba = true;
}

// One decimal below 10% so "2 of 589" reads 0.3%, not a misleading 0%
$read_rate = null;
if ($stats['reach'] > 0) {
    $pct = $stats['read'] / $stats['reach'] * 100;
    $read_rate = ($pct > 0 && $pct < 10) ? rtrim(rtrim(number_format($pct, 1), '0'), '.') : (string)round($pct);
}
$attention = $stats['queued'] + $stats['failed'];

$cm_cfg = [
    'role'       => $cmRole,
    'self'       => $cmSelf,
    'title'      => $cmTitle,
    'scope'      => $scope,
    'scopeName'  => $scopeName,
    'csrf'       => csrf_token(),
    'tab'        => $cm_tab,
    'focus'      => (int)($_GET['focus'] ?? 0),
    'open'       => (int)($_GET['open'] ?? 0),
    'compose'    => !empty($_GET['new']),
    'emailOn'    => $email_on,
    'emailAllow' => $ok ? commsEmailAllowance() : ['cap' => 0, 'used' => 0, 'left' => 0, 'next_at' => null],
    'smsOn'      => $sms_on,
    'counts'     => $counts,
    'branches'   => array_map(function ($id, $name) { return ['id' => $id, 'name' => $name]; }, array_keys($branches), array_values($branches)),
    'templates'  => $tplLib['templates'],
    'categories' => $tplLib['categories'],
    'popular'    => array_values(array_filter($tplLib['popular'][$cmRole] ?? [], function ($id) use ($tplIds) { return isset($tplIds[$id]); })),
    'tplPrefs'   => commsTemplatePrefs($user_id),
    'inbox'      => $inbox,
    'titleMax'   => COMMS_TITLE_MAX,
    'bodyMax'    => COMMS_BODY_MAX,
    'pickMax'    => COMMS_PICK_MAX,
    'smsSuffix'  => COMMS_SMS_SUFFIX,
];
$status_opts = ['' => 'All members', 'Active' => 'Active', 'Expiring' => 'Expiring (7 days)', 'Expired' => 'Expired'];
$aud_types = $scope
    ? ['branch' => ['fa-building', 'Everyone'], 'members' => ['fa-users', 'Members'], 'staff' => ['fa-user-tie', 'Staff'], 'people' => ['fa-user-check', 'Specific people']]
    : ['all' => ['fa-globe', 'Everyone'], 'members' => ['fa-users', 'Members'], 'staff' => ['fa-user-tie', 'Staff'], 'branch' => ['fa-building', 'One branch'], 'people' => ['fa-user-check', 'Specific people']];
$aud_default = $scope ? 'branch' : 'all';
?>
<div class="jc-page cm" id="cmRoot">
    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title"><?= jcE($cmTitle) ?></h2>
            <p class="jc-page-sub"><?= $scope ? 'Announcements to ' . jcE($scopeName) : 'Announcements to members and staff' ?></p>
        </div>
        <?php if ($ok): ?>
        <div class="jc-page-actions">
            <button type="button" class="jc-btn jc-btn--primary" data-cm-new><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>New announcement</button>
        </div>
        <?php endif; ?>
    </div>

<?php if (!$schema_ok): ?>
    <div class="jc-alert jc-alert--error">
        <i class="fa-solid fa-database" aria-hidden="true"></i>
        <div><strong>Announcements need a one-time database update.</strong><br>
        Run <code>migrations/2026_10_communications_hub.sql</code> on this database, then reload this page. Nothing can be sent until then.</div>
    </div>
<?php elseif ($noBranch): ?>
    <div class="jc-alert jc-alert--warning">
        <i class="fa-solid fa-building-circle-exclamation" aria-hidden="true"></i>
        <div><strong>Your account isn't linked to a branch yet.</strong><br>Ask the Project Manager to set your branch in Staff accounts, then reload this page.</div>
    </div>
<?php else: ?>

    <div class="jc-tabbar cm-tabs" role="tablist" aria-label="<?= jcE($cmTitle) ?>">
        <button type="button" class="jc-tabbar-item" role="tab" id="cmTab-compose" aria-controls="cmPanel-compose" data-cm-tab="compose" aria-selected="false"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>Compose</button>
        <button type="button" class="jc-tabbar-item" role="tab" id="cmTab-history" aria-controls="cmPanel-history" data-cm-tab="history" aria-selected="false"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>History <span class="jc-tabbar-count"><?= number_format(count($history)) ?></span></button>
        <?php if ($cmRole === 'pm'): ?>
        <button type="button" class="jc-tabbar-item" role="tab" id="cmTab-inbox" aria-controls="cmPanel-inbox" data-cm-tab="inbox" aria-selected="false"><i class="fa-solid fa-inbox" aria-hidden="true"></i>Inbox <span class="cm-tab-badge" id="cmInboxBadge"<?= $pulse['unread'] ? '' : ' hidden' ?>><?= $pulse['unread'] > 99 ? '99+' : $pulse['unread'] ?></span></button>
        <?php endif; ?>
    </div>

    <!-- ═════════════ COMPOSE ═════════════ -->
    <section class="cm-panel" role="tabpanel" id="cmPanel-compose" aria-labelledby="cmTab-compose" data-cm-panel="compose" hidden>
        <div class="jc-alert jc-alert--success cm-banner" id="cmSentBanner" hidden>
            <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
            <div class="cm-banner-text"><strong id="cmSentTitle"></strong><div id="cmSentText"></div></div>
            <div class="cm-banner-actions">
                <button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-cm-view-sent>View in History</button>
                <button type="button" class="jc-btn jc-btn--icon" data-cm-dismiss-banner aria-label="Dismiss" data-jc-tip="Dismiss"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
        </div>
        <div class="jc-alert jc-alert--info cm-banner" id="cmDraftBanner" hidden>
            <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
            <div class="cm-banner-text">Draft restored.</div>
            <div class="cm-banner-actions"><button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" data-cm-discard-draft>Discard</button></div>
        </div>

        <div class="jc-card cm-composer" id="cmComposer">
            <!-- To -->
            <div class="cm-to" id="cmTo">
                <span class="cm-to-label" id="cmToLabel">To</span>
                <div class="cm-to-field">
                    <button type="button" class="cm-aud-btn" id="cmAudBtn" aria-expanded="false" aria-controls="cmAudPanel" aria-describedby="cmToCount">
                        <i class="fa-solid <?= $aud_types[$aud_default][0] ?>" id="cmAudIcon" aria-hidden="true"></i><span id="cmAudText"><?= $scope ? 'Everyone at ' . jcE($scopeName) : 'Everyone' ?></span><i class="fa-solid fa-chevron-down cm-aud-chev" aria-hidden="true"></i>
                    </button>
                    <span class="cm-to-chips" id="cmToChips"></span>
                </div>
                <span class="cm-to-count" id="cmToCount" aria-live="polite"></span>
            </div>

            <div class="cm-aud-panel" id="cmAudPanel" hidden>
                <div class="cm-aud-types" role="radiogroup" aria-label="Send to">
                    <?php foreach ($aud_types as $val => [$icon, $label]): ?>
                    <label class="cm-aud-type"><input type="radio" name="cm_aud" value="<?= $val ?>"<?= $val === $aud_default ? ' checked' : '' ?>>
                        <i class="fa-solid <?= $icon ?>" aria-hidden="true"></i><span><?= $label ?></span><small data-cm-count="<?= $val ?>"></small></label>
                    <?php endforeach; ?>
                </div>

                <div class="cm-sub" data-cm-sub="members" hidden>
                    <div class="cm-field-row">
                        <div class="jc-pills" role="group" aria-label="Membership status">
                            <?php foreach ($status_opts as $k => $l): ?>
                            <button type="button" class="jc-pill" data-cm-mstatus="<?= $k ?>" aria-pressed="<?= $k === '' ? 'true' : 'false' ?>"><?= $l ?> <span class="jc-tabbar-count" data-cm-mcount="<?= $k ?>"></span></button>
                            <?php endforeach; ?>
                        </div>
                        <?php if (!$scope): ?>
                        <select class="jc-input cm-select" id="cmMemberBranch" aria-label="Branch">
                            <option value="">All branches</option>
                            <?php foreach ($branches as $id => $name): ?><option value="<?= (int)$id ?>"><?= jcE($name) ?></option><?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                    </div>
                    <div class="cm-suggest" id="cmSuggest" hidden>
                        <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
                        <span>Suggested template: <strong id="cmSuggestName"></strong></span>
                        <button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" id="cmSuggestUse">Use it</button>
                    </div>
                </div>

                <div class="cm-sub" data-cm-sub="staff" hidden>
                    <div class="cm-field-row">
                        <div class="jc-pills" role="group" aria-label="Who on the team">
                            <?php foreach (['all' => 'All staff', 'trainer' => 'Trainers', 'brand_ambassador' => 'Club admins'] as $k => $l): ?>
                            <button type="button" class="jc-pill" data-cm-srole="<?= $k ?>" aria-pressed="<?= $k === 'all' ? 'true' : 'false' ?>"><?= $l ?> <span class="jc-tabbar-count" data-cm-scount="<?= $k ?>"></span></button>
                            <?php endforeach; ?>
                        </div>
                        <?php if (!$scope): ?>
                        <select class="jc-input cm-select" id="cmStaffBranch" aria-label="Branch">
                            <option value="">All branches</option>
                            <?php foreach ($branches as $id => $name): ?><option value="<?= (int)$id ?>"><?= jcE($name) ?></option><?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if (!$scope): ?>
                <div class="cm-sub" data-cm-sub="branch" hidden>
                    <div class="jc-pills" role="radiogroup" aria-label="Branch">
                        <?php foreach ($branches as $id => $name): ?>
                        <button type="button" class="jc-pill" role="radio" data-cm-branch="<?= (int)$id ?>" aria-checked="false"><?= jcE($name) ?> <span class="jc-tabbar-count"><?= number_format($counts['branch'][(string)$id] ?? 0) ?></span></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <div class="cm-sub" data-cm-sub="people" hidden>
                    <div class="cm-picker-tools">
                        <label class="jc-search cm-picker-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                            <input type="search" id="cmPickQ" placeholder="Search name, email, phone or member code" aria-label="Search people" autocomplete="off">
                            <button type="button" class="jc-search-clear" id="cmPickClearQ" aria-label="Clear search" hidden><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></label>
                        <select class="jc-input cm-select" id="cmPickRole" aria-label="Role">
                            <option value="">Everyone</option><option value="member">Members</option><option value="trainer">Trainers</option>
                            <option value="brand_ambassador">Club admins</option><?php if (!$scope): ?><option value="project_manager">Project managers</option><?php endif; ?>
                        </select>
                        <select class="jc-input cm-select" id="cmPickStatus" aria-label="Membership status" hidden>
                            <option value="">Any status</option><option value="Active">Active</option><option value="Expiring">Expiring (7 days)</option><option value="Expired">Expired</option>
                        </select>
                        <?php if (!$scope): ?>
                        <select class="jc-input cm-select" id="cmPickBranch" aria-label="Branch">
                            <option value="">All branches</option>
                            <?php foreach ($branches as $id => $name): ?><option value="<?= (int)$id ?>"><?= jcE($name) ?></option><?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                    </div>
                    <div class="cm-picker">
                        <div class="cm-picker-head">
                            <span id="cmPickInfo" aria-live="polite">Loading people…</span>
                            <button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" id="cmPickAll" hidden><i class="fa-solid fa-check-double" aria-hidden="true"></i><span>Select all</span></button>
                        </div>
                        <div class="cm-picker-list" id="cmPickList" role="listbox" aria-multiselectable="true" aria-label="People"></div>
                        <button type="button" class="cm-picker-more" id="cmPickMore" hidden>Show more</button>
                    </div>
                </div>

                <div class="cm-aud-foot">
                    <span class="cm-aud-roles" id="cmAudRoles"></span>
                    <button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" id="cmPickClear" hidden>Clear selection</button>
                    <button type="button" class="jc-btn jc-btn--primary jc-btn--sm" id="cmAudDone">Done</button>
                </div>
            </div>

            <!-- Title -->
            <div class="cm-line" id="cmTitleLine">
                <input type="text" class="cm-title" id="cmTitle" maxlength="<?= COMMS_TITLE_MAX ?>" placeholder="Title" aria-label="Title" autocomplete="off">
                <span class="cm-count" id="cmTitleCount" aria-live="polite"></span>
            </div>
            <div class="cm-tpl-note" id="cmTplNote" hidden></div>
            <!-- Start from a template (only while the title and message are empty) -->
            <div class="cm-quick" id="cmQuick" hidden>
                <span class="cm-quick-label"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>Start from</span>
                <div class="cm-quick-list" id="cmQuickList"></div>
                <button type="button" class="cm-quick-all" id="cmQuickAll">All templates<i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
            </div>

            <!-- Message -->
            <div class="cm-editor" id="cmEditor">
                <textarea class="cm-body" id="cmBody" rows="9" maxlength="<?= COMMS_BODY_MAX ?>" placeholder="Write your announcement…" aria-label="Message"></textarea>
                <div class="cm-blanks" id="cmBlanks" hidden>
                    <i class="fa-solid fa-pen" aria-hidden="true"></i><span>Fill in:</span><span class="cm-blank-list" id="cmBlankList"></span>
                </div>
                <div class="cm-attach" id="cmAttach" hidden>
                    <img id="cmAttachImg" src="" alt="Attached photo">
                    <div class="cm-attach-meta"><span id="cmAttachName">Photo</span><small id="cmAttachInfo"></small></div>
                    <button type="button" class="jc-btn jc-btn--icon" id="cmAttachRemove" aria-label="Remove photo" data-jc-tip="Remove photo"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                </div>
            </div>

            <!-- Toolbar -->
            <div class="cm-toolbar" role="toolbar" aria-label="Message options">
                <input type="file" id="cmImage" accept="image/jpeg,image/png,image/gif,image/webp" hidden>
                <button type="button" class="cm-tool" id="cmPhotoBtn"><i class="fa-solid fa-image" aria-hidden="true"></i><span>Photo</span></button>
                <button type="button" class="cm-tool" id="cmTplToggle" aria-haspopup="dialog"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i><span>Templates</span></button>
                <label class="cm-tool cm-tool--select" id="cmPrioWrap"><i class="fa-solid fa-flag" aria-hidden="true"></i>
                    <select id="cmPrio" aria-label="Priority"><option value="Normal">Normal</option><option value="Important">Important</option><option value="Urgent">Urgent</option></select><i class="fa-solid fa-chevron-down cm-tool-chev" aria-hidden="true"></i></label>
                <label class="cm-tool cm-tool--select" id="cmExpiryWrap"><i class="fa-solid fa-clock" aria-hidden="true"></i>
                    <select id="cmExpiry" aria-label="Show until">
                        <option value="">No end date</option><option value="1">Show 24 hours</option><option value="3">Show 3 days</option>
                        <option value="7">Show 1 week</option><option value="30">Show 1 month</option><option value="custom">Show until…</option>
                    </select><i class="fa-solid fa-chevron-down cm-tool-chev" aria-hidden="true"></i></label>
                <input type="datetime-local" class="cm-tool cm-tool--date" id="cmExpiryAt" aria-label="Show until date and time" hidden>
                <button type="button" class="cm-tool" id="cmPin" aria-pressed="false"><i class="fa-solid fa-thumbtack" aria-hidden="true"></i><span>Pin</span></button>
                <span class="cm-count cm-toolbar-count" id="cmBodyCount" aria-live="polite"></span>
            </div>

            <!-- Footer -->
            <div class="cm-foot">
                <div class="cm-channels" role="group" aria-label="Send by">
                    <span class="cm-chan is-on is-locked" title="Always included"><i class="fa-solid fa-bell" aria-hidden="true"></i>In-app <b id="cmChAppN"></b></span>
                    <label class="cm-chan"<?= $email_on ? '' : ' title="Turned off in Settings"' ?>><input type="checkbox" id="cmChEmail"<?= $email_on ? ' checked' : ' disabled' ?>>
                        <i class="fa-solid fa-envelope" aria-hidden="true"></i>Email <b id="cmChEmailN"><?= $email_on ? '' : 'Off' ?></b></label>
                    <?php if ($cmRole === 'pm'): ?>
                    <label class="cm-chan"<?= $sms_on ? '' : ' title="Turned off in Settings"' ?>><input type="checkbox" id="cmChSms"<?= $sms_on ? '' : ' disabled' ?>>
                        <i class="fa-solid fa-comment-sms" aria-hidden="true"></i>SMS <b id="cmChSmsN"><?= $sms_on ? '' : 'Off' ?></b></label>
                    <?php endif; ?>
                    <span class="cm-credits" id="cmCredits" hidden></span>
                    <span class="cm-credits cm-email-note" id="cmEmailNote" hidden></span>
                </div>
                <div class="cm-foot-actions">
                    <button type="button" class="jc-btn jc-btn--ghost" id="cmClear">Clear</button>
                    <button type="button" class="jc-btn jc-btn--secondary" id="cmPreviewBtn"><i class="fa-solid fa-eye" aria-hidden="true"></i>Preview</button>
                    <button type="button" class="jc-btn jc-btn--primary cm-send" id="cmSend"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i><span id="cmSendLabel">Send</span></button>
                </div>
            </div>
        </div>
    </section>

    <!-- Preview -->
    <div class="modal fade" id="cmPreviewModal" tabindex="-1" aria-hidden="true" aria-labelledby="cmPreviewTitle">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
            <div class="modal-content jc-modal">
                <div class="jc-modal-header">
                    <h2 class="jc-modal-title" id="cmPreviewTitle">Preview</h2>
                    <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                </div>
                <div class="jc-modal-body cm-pv-modal">
                    <div class="jc-pills cm-pv-tabs" role="tablist" aria-label="Preview as">
                        <button type="button" class="jc-pill" role="tab" data-pv="app" aria-selected="true">In-app</button>
                        <button type="button" class="jc-pill" role="tab" data-pv="email" aria-selected="false">Email</button>
                        <?php if ($cmRole === 'pm'): ?><button type="button" class="jc-pill" role="tab" data-pv="sms" aria-selected="false">SMS</button><?php endif; ?>
                    </div>
                    <div class="cm-pv-stage" data-pv-body></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Template library -->
    <div class="modal fade" id="cmTplModal" tabindex="-1" aria-hidden="true" aria-labelledby="cmTplTitle">
        <div class="modal-dialog modal-dialog-centered modal-xl modal-fullscreen-sm-down">
            <div class="modal-content jc-modal">
                <div class="jc-modal-header">
                    <h2 class="jc-modal-title" id="cmTplTitle">Templates</h2>
                    <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                </div>
                <div class="jc-modal-body cm-tl" data-tl>
                    <nav class="cm-tl-nav" data-tl-nav aria-label="Template groups"></nav>
                    <div class="cm-tl-main">
                        <div class="cm-tl-tools">
                            <label class="jc-search cm-tl-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                                <input type="search" data-tl-q placeholder="Search templates" aria-label="Search templates" autocomplete="off">
                                <button type="button" class="jc-search-clear" data-tl-clear aria-label="Clear search" hidden><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></label>
                        </div>
                        <div class="cm-tl-head" data-tl-head aria-live="polite"></div>
                        <div class="cm-tl-list" data-tl-list role="listbox" aria-label="Templates"></div>
                    </div>
                    <section class="cm-tl-pv" data-tl-pv aria-label="Template preview"></section>
                </div>
            </div>
        </div>
    </div>

    <!-- ═════════════ HISTORY ═════════════ -->
    <section class="cm-panel" role="tabpanel" id="cmPanel-history" aria-labelledby="cmTab-history" data-cm-panel="history" hidden>
    <div class="jc-stat-grid">
        <?= jcStat(['icon' => 'fa-bullhorn', 'label' => 'Sent · last 30 days', 'value' => number_format($stats['sent']), 'variant' => 'neutral',
                    'sub' => $scope ? 'by your branch' : ($stats['sent'] === 1 ? 'announcement' : 'announcements')]) ?>
        <?= jcStat(['icon' => 'fa-users', 'label' => 'People reached · 30 days', 'value' => number_format($stats['reach']), 'variant' => 'neutral',
                    'sub' => 'in-app deliveries']) ?>
        <?= jcStat(['icon' => 'fa-envelope-open', 'label' => 'Read rate · 30 days', 'value' => $read_rate === null ? '—' : $read_rate . '%',
                    'variant' => $read_rate === null ? 'neutral' : 'success',
                    'sub' => $stats['reach'] ? number_format($stats['read']) . ' of ' . number_format($stats['reach']) . ' opened' : 'Nothing sent yet']) ?>
        <?= jcStat(['icon' => $attention ? 'fa-triangle-exclamation' : 'fa-circle-check', 'label' => 'Email' . ($cmRole === 'pm' ? ' & SMS' : '') . ' delivery',
                    'value' => $attention ? number_format($attention) . ' <small>need attention</small>' : 'All clear',
                    'variant' => $stats['failed'] ? 'warning' : ($attention ? 'info' : 'success'),
                    'sub' => $attention ? trim(($stats['queued'] ? number_format($stats['queued']) . ' waiting' : '') . ($stats['queued'] && $stats['failed'] ? ' · ' : '') . ($stats['failed'] ? number_format($stats['failed']) . ' failed' : '')) : 'Nothing waiting or failed',
                    'href' => '#', 'attrs' => 'data-cm-goto="attention"']) ?>
    </div>

        <div class="jc-card jc-table-card">
            <?php
            $senderOpts = '<option value="">Anyone</option><option value="me">Sent by me</option>';
            if ($scope) {
                $senderOpts .= ($has_other_ba ? '<option value="ba">Other club admins</option>' : '') . ($has_pm ? '<option value="pm">Project Manager</option>' : '');
            } else {
                $senderOpts .= ($has_other_pm ? '<option value="pm">Other project managers</option>' : '') . '<option value="ba">Club admins</option>';
            }
            ?>
            <?= jcTableToolbar([
                'title' => $scope ? 'Announcements' : 'All announcements', 'count' => count($history), 'noun' => 'announcement',
                'placeholder' => 'Search announcements…', 'searchLabel' => 'Search by title, message, audience or sender',
                'filters' => '<select class="jc-select" data-jc-filter="sender" aria-label="Sent by">' . $senderOpts . '</select>'
                           . '<select class="jc-select" data-jc-filter="attention" id="cmHistAttention" aria-label="Delivery status"><option value="">Any delivery status</option><option value="yes">Needs attention</option></select>',
            ]) ?>
            <div class="jc-table-wrap">
                <table class="jc-table" data-jc-table id="cmHistTable" data-per-page="10" data-empty-title="No announcements yet"
                       data-empty-text="<?= $scope ? 'Announcements from your branch and the Project Manager show up here.' : 'Announcements you and the club admins send will show up here.' ?>" data-empty-icon="fa-bullhorn">
                    <thead><tr>
                        <th>Announcement</th>
                        <th>Audience</th>
                        <th class="jc-num" data-priority="mid">Reach</th>
                        <th>Read</th>
                        <th data-nosort data-priority="mid">Delivery</th>
                        <th data-priority="low">Sent</th>
                        <th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($history as $a):
                        $id      = (int)$a['announcement_id'];
                        $manage  = $hist_manage[$id];
                        $reads   = $hist_reads[$id] ?? ['total' => 0, 'read' => 0];
                        $reach   = $reads['total'] ?: ($manage ? (int)($a['recipient_count'] ?? 0) : 0);
                        $pct     = $reads['total'] ? (int)round($reads['read'] / $reads['total'] * 100) : 0;
                        $deliv   = $hist_deliv[$id] ?? ['Email' => null, 'SMS' => null];
                        $channels = $manage ? array_values(array_filter(array_map('trim', explode(',', (string)($a['delivery_channel'] ?: 'In-App'))), function ($c) { return $c === 'Email' || $c === 'SMS'; })) : [];
                        $needs   = false;
                        foreach (['Email', 'SMS'] as $ch) { if (!empty($deliv[$ch]) && ($deliv[$ch]['queued'] + $deliv[$ch]['failed']) > 0) $needs = true; }
                        $sender  = (int)$a['created_by'] === $user_id ? 'me' : ($a['sender_role'] === 'brand_ambassador' ? 'ba' : 'pm');
                        $expired = !empty($a['expires_at']) && strtotime($a['expires_at']) <= time();
                        $prioV   = ['Urgent' => 'danger', 'Important' => 'warning'][$a['priority']] ?? '';
                        $body    = commsText($a['body']);
                        $menu    = [
                            ['label' => 'View details', 'icon' => 'fa-eye', 'attrs' => 'data-cm-act="view" data-id="' . $id . '"'],
                            ['label' => 'Duplicate', 'icon' => 'fa-copy', 'attrs' => 'data-cm-act="duplicate" data-id="' . $id . '"'],
                        ];
                        if ($manage) {
                            $menu[] = ['label' => (int)$a['is_pinned'] ? 'Unpin' : 'Pin to top', 'icon' => 'fa-thumbtack', 'attrs' => 'data-cm-act="pin" data-id="' . $id . '"'];
                            $menu[] = 'divider';
                            $menu[] = ['label' => 'Delete', 'icon' => 'fa-trash-can', 'danger' => true, 'attrs' => 'data-cm-act="delete" data-id="' . $id . '"'];
                        }
                        $who = $sender === 'me' ? 'You' : jcE(commsText($a['sent_by'])) . ($sender === 'ba' && !$scope ? ' · Club Admin' : '') . ($sender === 'pm' && $scope ? ' · Project Manager' : '');
                    ?>
                        <tr class="is-clickable" data-cm-row="<?= $id ?>" data-sender="<?= $sender ?>" data-attention="<?= $needs ? 'yes' : 'no' ?>" data-pinned="<?= (int)$a['is_pinned'] ?>" data-manage="<?= $manage ? '1' : '0' ?>">
                            <td><div class="jc-cell-primary">
                                <?php if (!empty($a['image_url'])): ?><img class="jc-thumb" src="<?= jcE(UPLOAD_URL . $a['image_url']) ?>" alt="" loading="lazy"><?php endif; ?>
                                <div class="jc-cell-text">
                                    <div class="jc-cell-name cm-hist-name"><i class="fa-solid fa-thumbtack cm-pin" data-cm-pin-icon aria-label="Pinned"<?= (int)$a['is_pinned'] ? '' : ' hidden' ?>></i><span><?= jcE(commsText($a['title'])) ?></span></div>
                                    <div class="jc-cell-sub jc-clamp-2"><?= jcE(mb_substr($body, 0, 180)) ?><?= mb_strlen($body) > 180 ? '…' : '' ?></div>
                                    <?php if ($prioV || $expired): ?><div class="jc-chips cm-hist-chips">
                                        <?php if ($prioV): ?><span class="jc-badge jc-badge--<?= $prioV ?>"><?= jcE($a['priority']) ?></span><?php endif; ?>
                                        <?php if ($expired): ?><span class="jc-badge jc-badge--neutral jc-badge--nodot">Ended</span><?php endif; ?>
                                    </div><?php endif; ?>
                                </div>
                            </div></td>
                            <td><?= jcE(cmAudience($a)) ?></td>
                            <td class="jc-num" data-priority="mid"><?= $reach ? number_format($reach) : '—' ?></td>
                            <td data-sort="<?= $pct ?>"><div class="cm-read" title="<?= number_format($reads['read']) ?> of <?= number_format($reads['total']) ?> opened it in the app">
                                <div class="jc-progress"><span class="<?= $pct >= 50 ? 'is-success' : '' ?>" style="width: <?= $pct ?>%"></span></div>
                                <span class="cm-read-num"><?= $reads['total'] ? $pct . '%' : '—' ?></span></div></td>
                            <td data-priority="mid"><div class="cm-dv-list" data-cm-deliv="<?= $id ?>" data-channels="<?= jcE(implode(',', $channels)) ?>"
                                 data-counts="<?= jcE(json_encode($deliv)) ?>" data-legacy="<?= jcE(json_encode($hist_sent[$id] ?? new stdClass())) ?>"></div></td>
                            <td data-priority="low" class="jc-nowrap" data-sort="<?= jcE($a['created_at']) ?>"><div><?= jcE(jcDateTime($a['created_at'])) ?></div><div class="jc-cell-sub"><?= $who ?></div></td>
                            <td class="jc-col-actions"><?= jcRowMenu($menu, 'Announcement actions') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <?php if ($cmRole === 'pm'): ?>
    <!-- ═════════════ INBOX ═════════════ -->
    <section class="cm-panel" role="tabpanel" id="cmPanel-inbox" aria-labelledby="cmTab-inbox" data-cm-panel="inbox" hidden>
        <div class="jc-card" id="cmInbox">
            <div class="jc-card-header">
                <div class="jc-card-heading"><h3 class="jc-card-title">Your notifications</h3></div>
                <div class="jc-card-actions">
                    <div class="jc-pills" role="group" aria-label="Show">
                        <button type="button" class="jc-pill" data-cm-inf="all" aria-pressed="true">All <span class="jc-tabbar-count" id="cmInAll">0</span></button>
                        <button type="button" class="jc-pill" data-cm-inf="unread" aria-pressed="false">Unread <span class="jc-tabbar-count" id="cmInUnread">0</span></button>
                    </div>
                    <button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" id="cmInMarkAll"><i class="fa-solid fa-check-double" aria-hidden="true"></i>Mark all as read</button>
                </div>
            </div>
            <div class="cm-in-list" id="cmInList"></div>
        </div>
    </section>
    <?php endif; ?>

    <!-- Announcement detail -->
    <div class="modal fade" id="cmDetailModal" tabindex="-1" aria-hidden="true" aria-labelledby="cmDetailTitle">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
            <div class="modal-content jc-modal">
                <div class="jc-modal-header">
                    <h2 class="jc-modal-title" id="cmDetailTitle">Announcement</h2>
                    <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                </div>
                <div class="jc-modal-body" id="cmDetailBody"></div>
                <div class="jc-modal-footer cm-detail-foot" id="cmDetailFoot"></div>
            </div>
        </div>
    </div>
<?php endif; ?>
</div>

<style>
/* ── Communications / Announcements (page-scoped: cm-) ─────────────── */
.cm-stack { display: flex; flex-direction: column; gap: 16px; min-width: 0; }
.cm-tab-badge { min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; background: var(--jc-brand); color: var(--jc-on-color);
    font-size: 11px; font-weight: 600; display: inline-flex; align-items: center; justify-content: center; }
.cm-tab-badge[hidden] { display: none; }
.cm-panel { display: flex; flex-direction: column; gap: 16px; min-width: 0; }
.cm-panel[hidden] { display: none; }
.cm-banner { align-items: center; margin: 0; max-width: 980px; width: 100%; margin-inline: auto; }
.cm-banner[hidden] { display: none; }
.cm-banner-text { flex: 1; min-width: 0; }
.cm-banner-actions { display: flex; align-items: center; gap: 4px; flex-shrink: 0; }
.cm-count { font-size: var(--jc-fs-xs); color: var(--jc-faint); font-variant-numeric: tabular-nums; white-space: nowrap; }
.cm-count.is-near { color: var(--jc-warning-text); }
.cm-note { margin: 0; font-size: var(--jc-fs-sm); color: var(--jc-muted); }

/* composer */
.cm-composer { max-width: 980px; width: 100%; margin: 0 auto; }
.cm-to { display: flex; align-items: center; gap: 12px; min-height: 60px; padding: 10px 20px; border-bottom: 1px solid var(--jc-border); }
.cm-to-label { width: 24px; flex-shrink: 0; font-size: var(--jc-fs-sm); font-weight: 500; color: var(--jc-muted); }
.cm-to-field { flex: 1; min-width: 0; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.cm-aud-btn { display: inline-flex; align-items: center; gap: 8px; max-width: 100%; height: 34px; padding: 0 12px; border: 1px solid var(--jc-border);
    border-radius: var(--jc-radius-pill); background: var(--jc-surface-2); color: var(--jc-text); font: 500 var(--jc-fs-sm)/1 var(--jc-font); cursor: pointer;
    transition: border-color var(--jc-ease), box-shadow var(--jc-ease); }
.cm-aud-btn:hover { border-color: var(--jc-faint); }
.cm-aud-btn > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cm-aud-btn > i:first-child { color: var(--jc-brand-text); }
.cm-aud-btn[aria-expanded="true"] { border-color: var(--jc-brand); box-shadow: var(--jc-ring); }
.cm-aud-chev { font-size: 10px; color: var(--jc-muted); transition: transform .15s ease; }
.cm-aud-btn[aria-expanded="true"] .cm-aud-chev { transform: rotate(180deg); }
.cm-to-chips { display: contents; }
.cm-to-count { flex-shrink: 0; font-size: var(--jc-fs-sm); color: var(--jc-muted); white-space: nowrap; font-variant-numeric: tabular-nums; }
.cm-to-count strong { color: var(--jc-text); font-weight: 600; }
.cm-to-count.is-bad { color: var(--jc-brand-text); }
.cm-pchip { display: inline-flex; align-items: center; gap: 2px; max-width: 220px; height: 30px; padding: 0 2px 0 10px; border-radius: var(--jc-radius-pill);
    background: var(--jc-brand-soft); color: var(--jc-brand-text); font-size: var(--jc-fs-sm); }
.cm-pchip > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cm-pchip > button { width: 24px; height: 24px; flex-shrink: 0; border: 0; border-radius: 50%; background: transparent; color: inherit; cursor: pointer;
    display: inline-flex; align-items: center; justify-content: center; font-size: 11px; }
.cm-pchip > button:hover, .cm-pchip > button:focus-visible { background: var(--jc-brand-tint); }
.cm-pchip--more { padding: 0 10px; border: 0; background: var(--jc-surface-2); color: var(--jc-text); cursor: pointer; font: inherit; font-size: var(--jc-fs-sm); }

/* audience panel */
.cm-aud-panel { display: flex; flex-direction: column; gap: 14px; padding: 16px 20px; border-bottom: 1px solid var(--jc-border); background: var(--jc-surface-2); }
.cm-aud-panel[hidden] { display: none; }
.cm-aud-types { display: flex; flex-wrap: wrap; gap: 6px; }
.cm-aud-type { position: relative; display: inline-flex; align-items: center; gap: 8px; height: 36px; padding: 0 14px; margin: 0;
    border: 1px solid var(--jc-border); border-radius: var(--jc-radius-pill); background: var(--jc-surface); color: var(--jc-text);
    font-size: var(--jc-fs-sm); font-weight: 500; cursor: pointer; transition: border-color var(--jc-ease), background-color var(--jc-ease); }
.cm-aud-type > input { position: absolute; opacity: 0; width: 1px; height: 1px; pointer-events: none; }
.cm-aud-type > i { color: var(--jc-muted); font-size: 13px; }
.cm-aud-type small { color: var(--jc-muted); font-weight: 400; font-size: var(--jc-fs-xs); font-variant-numeric: tabular-nums; }
.cm-aud-type small:empty { display: none; }
.cm-aud-type:has(> input:checked) { border-color: var(--jc-brand); background: var(--jc-brand-soft); color: var(--jc-brand-text); }
.cm-aud-type:has(> input:checked) > i, .cm-aud-type:has(> input:checked) small { color: inherit; }
.cm-aud-type:has(> input:focus-visible) { box-shadow: var(--jc-ring); }
.cm-sub { display: flex; flex-direction: column; gap: 12px; min-width: 0; }
.cm-sub[hidden] { display: none; }
.cm-sub .jc-pills { background: var(--jc-surface); }
.cm-field-row { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
.cm-select { width: auto; min-width: 190px; }
#cmAudPanel .cm-field-row .cm-select { width: 220px; flex: 0 0 220px; }
.cm-suggest { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 8px 8px 12px; border-radius: var(--jc-radius-sm);
    background: var(--jc-surface); font-size: var(--jc-fs-sm); }
.cm-suggest[hidden] { display: none; }
.cm-suggest > i { color: var(--jc-brand-text); }
.cm-suggest > span { flex: 1; min-width: 0; }
.cm-aud-foot { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.cm-aud-roles { flex: 1; min-width: 0; font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.cm-aud-roles i { display: inline-block; width: 8px; height: 8px; border-radius: 2px; margin: 0 5px 0 10px; }
.cm-aud-roles i:first-child { margin-left: 0; }
.cm-r-member { background: var(--jc-brand); }
.cm-r-trainer { background: var(--jc-text); }
.cm-r-brand_ambassador { background: var(--jc-warning); }
.cm-r-project_manager { background: var(--jc-faint); }

/* people picker */
.cm-picker-tools { display: flex; gap: 8px; flex-wrap: wrap; }
.cm-picker-tools .jc-search { flex: 1 1 260px; width: auto; }
.cm-picker-tools .cm-select { flex: 0 1 180px; min-width: 150px; }
.cm-picker-tools .cm-select[hidden] { display: none; }
.cm-picker { border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm); background: var(--jc-surface); overflow: hidden; }
.cm-picker-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-height: 40px; padding: 4px 8px 4px 12px;
    border-bottom: 1px solid var(--jc-border); font-size: var(--jc-fs-sm); color: var(--jc-muted); }
.cm-picker-list { max-height: 300px; overflow-y: auto; }
.cm-picker-list .jc-empty { padding: 28px 16px; }
.cm-person { display: flex; align-items: center; gap: 12px; width: 100%; padding: 9px 12px; margin: 0; border: 0; border-bottom: 1px solid var(--jc-border);
    background: transparent; color: var(--jc-text); text-align: left; font: inherit; cursor: pointer; transition: background-color var(--jc-ease); }
.cm-person:last-child { border-bottom: 0; }
.cm-person:hover { background: var(--jc-surface-2); }
.cm-person:focus-visible { outline: 2px solid var(--jc-brand); outline-offset: -2px; }
.cm-person.is-on { background: var(--jc-brand-soft); }
.cm-avatar { width: 32px; height: 32px; border-radius: 50%; flex-shrink: 0; display: inline-flex; align-items: center; justify-content: center;
    background: var(--jc-surface-2); color: var(--jc-muted); font-size: 12px; font-weight: 600; }
.cm-person.is-on .cm-avatar { background: var(--jc-brand-tint); color: var(--jc-brand-text); }
.cm-person-text { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.35; }
.cm-person-name { font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.cm-person-meta { font-size: var(--jc-fs-xs); color: var(--jc-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.cm-person-reach { display: inline-flex; gap: 6px; color: var(--jc-faint); font-size: 12px; flex-shrink: 0; }
.cm-person-st { display: none; }
.cm-person-check { width: 20px; height: 20px; flex-shrink: 0; border-radius: 6px; border: 1.5px solid var(--jc-border);
    display: inline-flex; align-items: center; justify-content: center; color: transparent; font-size: 11px; }
.cm-person.is-on .cm-person-check { background: var(--jc-brand); border-color: var(--jc-brand); color: var(--jc-on-color); }
.cm-picker-more { display: block; width: 100%; padding: 10px; border: 0; border-top: 1px solid var(--jc-border); background: var(--jc-surface);
    color: var(--jc-brand-text); font: 500 var(--jc-fs-sm)/1.4 var(--jc-font); cursor: pointer; }
.cm-picker-more:hover { background: var(--jc-surface-2); }
.cm-picker-more[hidden] { display: none; }

/* title + message */
.cm-line { display: flex; align-items: center; gap: 12px; padding: 0 20px; border-bottom: 1px solid var(--jc-border); }
.cm-title { flex: 1; min-width: 0; height: 56px; padding: 0; border: 0; outline: none; background: transparent; color: var(--jc-text);
    font: 600 19px/1.3 var(--jc-font); }
.cm-title::placeholder { color: var(--jc-faint); font-weight: 500; }
.cm-composer .cm-title:focus, .cm-composer .cm-title:focus-visible, .cm-composer .cm-body:focus, .cm-composer .cm-body:focus-visible { outline: none; box-shadow: none; }
.cm-editor { display: flex; flex-direction: column; gap: 12px; padding: 16px 20px 18px; transition: background-color var(--jc-ease); }
.cm-editor.is-over { background: var(--jc-brand-tint); }
.cm-body { width: 100%; min-height: 230px; padding: 0; border: 0; outline: none; resize: vertical; background: transparent; color: var(--jc-text);
    font: 400 var(--jc-fs-body)/1.7 var(--jc-font); }
.cm-body::placeholder { color: var(--jc-faint); }
.cm-to.is-invalid .cm-aud-btn { border-color: var(--jc-brand); }
.cm-line.is-invalid, .cm-editor.is-invalid { box-shadow: inset 3px 0 0 var(--jc-brand); }
.cm-blanks { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: var(--jc-fs-sm); color: var(--jc-warning-text); }
.cm-blanks[hidden] { display: none; }
.cm-blank-list { display: inline-flex; gap: 6px; flex-wrap: wrap; }
.cm-blank { padding: 2px 10px; border: 1px solid transparent; border-radius: var(--jc-radius-pill); background: var(--jc-warning-tint);
    color: var(--jc-warning-text); font: 500 var(--jc-fs-xs)/1.7 var(--jc-font); cursor: pointer; }
.cm-blank:hover, .cm-blank:focus-visible { border-color: currentColor; outline: none; }
.cm-attach { display: flex; align-items: center; gap: 12px; width: fit-content; max-width: 100%; padding: 8px 8px 8px 8px;
    border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm); background: var(--jc-surface); }
.cm-attach[hidden] { display: none; }
.cm-attach img { width: 64px; height: 64px; flex-shrink: 0; object-fit: cover; border-radius: 6px; }
.cm-attach-meta { display: flex; flex-direction: column; min-width: 0; font-size: var(--jc-fs-sm); }
.cm-attach-meta > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 260px; }
.cm-attach-meta small { color: var(--jc-muted); font-size: var(--jc-fs-xs); }
.cm-tpl-note { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 12px 8px 20px; border-bottom: 1px solid var(--jc-border);
    background: var(--jc-surface-2); font-size: var(--jc-fs-sm); }
.cm-tpl-note[hidden] { display: none; }
.cm-tpl-note > i { color: var(--jc-brand-text); }
.cm-tpl-note > span { flex: 1; min-width: 0; }

/* "Start from": starred → frequently used → popular templates, while the composer is empty */
.cm-quick { display: flex; align-items: flex-start; gap: 8px 12px; flex-wrap: wrap; padding: 12px 20px; border-bottom: 1px solid var(--jc-border); }
.cm-quick[hidden] { display: none; }
.cm-quick-label { display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0; height: 30px; font-size: var(--jc-fs-xs); font-weight: 500; color: var(--jc-muted); }
.cm-quick-label > i { color: var(--jc-brand-text); font-size: 12px; }
.cm-quick-list { display: flex; gap: 6px; flex-wrap: wrap; flex: 1; min-width: 0; }
.cm-qchip { display: inline-flex; align-items: center; gap: 7px; max-width: min(230px, 100%); height: 30px; padding: 0 12px; margin: 0;
    border: 1px solid var(--jc-border); border-radius: var(--jc-radius-pill); background: var(--jc-surface); color: var(--jc-text);
    font: 500 var(--jc-fs-xs)/1 var(--jc-font); cursor: pointer; transition: border-color var(--jc-ease), background-color var(--jc-ease); }
.cm-qchip > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cm-qchip > i { flex-shrink: 0; color: var(--jc-muted); font-size: 11px; }
.cm-qchip.is-star > i { color: var(--jc-warning); }
.cm-qchip:hover { border-color: var(--jc-faint); background: var(--jc-surface-2); }
.cm-qchip:focus-visible { outline: none; border-color: var(--jc-brand); box-shadow: var(--jc-ring); }
.cm-quick-all { display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0; height: 30px; margin-left: auto; padding: 0 4px; border: 0; background: none;
    color: var(--jc-brand-text); font: 500 var(--jc-fs-xs)/1 var(--jc-font); cursor: pointer; }
.cm-quick-all:hover { text-decoration: underline; }
.cm-quick-all:focus-visible { outline: none; box-shadow: var(--jc-ring); border-radius: 6px; }
.cm-quick-all > i { font-size: 10px; }

/* toolbar */
.cm-toolbar { display: flex; align-items: center; gap: 4px; flex-wrap: wrap; padding: 8px 14px; border-top: 1px solid var(--jc-border); }
.cm-tool { display: inline-flex; align-items: center; gap: 7px; height: 34px; padding: 0 11px; margin: 0; border: 1px solid transparent;
    border-radius: var(--jc-radius-sm); background: transparent; color: var(--jc-muted); font: 500 var(--jc-fs-sm)/1 var(--jc-font); cursor: pointer;
    transition: background-color var(--jc-ease), color var(--jc-ease); }
.cm-tool:hover { background: var(--jc-surface-2); color: var(--jc-text); }
.cm-tool:focus-visible, .cm-tool:has(select:focus-visible) { box-shadow: var(--jc-ring); outline: none; }
.cm-tool[aria-pressed="true"], .cm-tool[aria-expanded="true"], .cm-tool.is-set { background: var(--jc-brand-soft); color: var(--jc-brand-text); }
.cm-tool--select { position: relative; padding-right: 10px; }
.cm-tool--select select { height: 32px; padding: 0 14px 0 0; margin-right: -12px; border: 0; outline: none; background: transparent; color: inherit;
    font: inherit; cursor: pointer; appearance: none; -webkit-appearance: none; position: relative; z-index: 1; }
.cm-tool-chev { font-size: 9px; opacity: .75; pointer-events: none; }
.cm-tool--select option { color: var(--jc-text); background: var(--jc-surface); }
.cm-tool--date { border-color: var(--jc-border); color: var(--jc-text); background: var(--jc-surface); }
.cm-tool--date[hidden] { display: none; }
.cm-toolbar-count { margin-left: auto; padding-right: 6px; }
.cm-tpl-icon { width: 32px; height: 32px; flex-shrink: 0; border-radius: var(--jc-radius-sm); display: inline-flex; align-items: center; justify-content: center;
    background: var(--jc-brand-tint); color: var(--jc-brand-text); font-size: 14px; }
.cm-tpl-icon--alerts { background: var(--jc-warning-tint); color: var(--jc-warning-text); }
.cm-tpl-icon--staff { background: var(--jc-surface-2); color: var(--jc-text); }
.cm-tpl-icon--lg { width: 44px; height: 44px; font-size: 18px; border-radius: 12px; }

/* footer */
.cm-foot { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 14px 20px;
    border-top: 1px solid var(--jc-border); background: var(--jc-surface-2); border-radius: 0 0 var(--jc-radius) var(--jc-radius); }
.cm-channels { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.cm-chan { position: relative; display: inline-flex; align-items: center; gap: 7px; height: 34px; padding: 0 12px; margin: 0; border: 1px solid var(--jc-border);
    border-radius: var(--jc-radius-pill); background: var(--jc-surface); color: var(--jc-muted); font-size: var(--jc-fs-sm); font-weight: 500;
    cursor: pointer; user-select: none; transition: border-color var(--jc-ease), background-color var(--jc-ease); }
.cm-chan > input { position: absolute; opacity: 0; width: 1px; height: 1px; pointer-events: none; }
.cm-chan b { font-weight: 600; font-variant-numeric: tabular-nums; }
.cm-chan b:empty { display: none; }
.cm-chan.is-on, .cm-chan:has(> input:checked) { border-color: var(--jc-brand); background: var(--jc-brand-soft); color: var(--jc-brand-text); }
.cm-chan.is-locked { cursor: default; }
.cm-chan:has(> input:disabled) { opacity: .55; cursor: not-allowed; }
.cm-chan:has(> input:focus-visible) { box-shadow: var(--jc-ring); }
.cm-credits { font-size: var(--jc-fs-xs); font-weight: 500; color: var(--jc-brand-text); }
.cm-credits[hidden] { display: none; }
.cm-email-note { color: var(--jc-warning-text); }
.cm-foot-actions { display: flex; align-items: center; gap: 8px; margin-left: auto; }
.cm-send { min-width: 140px; justify-content: center; }

/* preview modal */
.cm-pv-modal { display: flex; flex-direction: column; gap: 16px; }
.cm-pv-tabs { align-self: center; }
.cm-pv-stage { min-height: 200px; padding: 24px 16px; border-radius: var(--jc-radius-sm); background: var(--jc-surface-2); }
.cm-pv-app { display: flex; gap: 12px; max-width: 440px; margin: 0 auto; padding: 14px; border: 1px solid var(--jc-border); border-radius: 14px;
    background: var(--jc-surface); box-shadow: 0 6px 20px rgba(0,0,0,.08); }
.cm-pv-icon { width: 36px; height: 36px; flex-shrink: 0; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center;
    background: var(--jc-brand-tint); color: var(--jc-brand-text); }
.cm-pv-body { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 4px; }
.cm-pv-top { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; }
.cm-pv-title { font-weight: 600; overflow-wrap: anywhere; }
.cm-pv-time { flex-shrink: 0; font-size: var(--jc-fs-xs); color: var(--jc-faint); }
.cm-pv-msg { font-size: var(--jc-fs-sm); color: var(--jc-muted); white-space: pre-wrap; overflow-wrap: anywhere; }
.cm-pv-img { display: block; width: 100%; max-height: 220px; margin-top: 6px; object-fit: cover; border-radius: 8px; }
.cm-pv-subj { max-width: 600px; margin: 0 auto 10px; font-size: var(--jc-fs-sm); color: var(--jc-muted); overflow-wrap: anywhere; }
.cm-pv-subj strong { color: var(--jc-text); }
.cm-pv-frame { display: block; width: 100%; max-width: 640px; height: 640px; margin: 0 auto; border: 0; border-radius: 10px; background: #f1f1f3; }
.cm-pv-phone { max-width: 320px; margin: 0 auto; }
.cm-pv-bubble { max-width: 92%; padding: 10px 14px; border-radius: 18px 18px 18px 4px; background: var(--jc-surface); border: 1px solid var(--jc-border);
    font-size: var(--jc-fs-sm); line-height: 1.5; overflow-wrap: anywhere; }
.cm-pv-meta { margin-top: 10px; font-size: var(--jc-fs-xs); color: var(--jc-muted); text-align: center; }
.cm-pv-off { max-width: 440px; margin: 0 auto 12px; font-size: var(--jc-fs-sm); color: var(--jc-muted); text-align: center; }

/* template library (modal; the modal is moved into <body>, so these rules aren't scoped to #cmRoot) */
.jc-staff .jc-modal-body.cm-tl { display: grid; grid-template-columns: 216px minmax(0, 1fr) minmax(320px, 380px); grid-template-areas: "nav main pv";
    height: min(640px, calc(90vh - 64px)); padding: 0; overflow: hidden; }
.cm-tl-nav { grid-area: nav; display: flex; flex-direction: column; gap: 2px; min-height: 0; padding: 12px 10px; overflow-y: auto;
    border-right: 1px solid var(--jc-border); background: var(--jc-surface-2); }
.cm-tl-nav-item { display: flex; align-items: center; gap: 10px; width: 100%; min-height: 36px; padding: 0 10px; margin: 0; border: 0;
    border-radius: var(--jc-radius-sm); background: transparent; color: var(--jc-text); font: 500 var(--jc-fs-sm)/1.2 var(--jc-font);
    text-align: left; cursor: pointer; transition: background-color var(--jc-ease); }
.cm-tl-nav-item > i { width: 16px; flex-shrink: 0; text-align: center; color: var(--jc-muted); font-size: 13px; }
.cm-tl-nav-item > span { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cm-tl-nav-item > small { flex-shrink: 0; color: var(--jc-faint); font-size: var(--jc-fs-xs); font-variant-numeric: tabular-nums; }
.cm-tl-nav-item:hover { background: var(--jc-surface); }
.cm-tl-nav-item:focus-visible { outline: none; box-shadow: var(--jc-ring); }
.cm-tl-nav-item[aria-current="true"] { background: var(--jc-surface); color: var(--jc-brand-text); box-shadow: inset 3px 0 0 var(--jc-brand); }
.cm-tl-nav-item[aria-current="true"] > i, .cm-tl-nav-item[aria-current="true"] > small { color: var(--jc-brand-text); }
.cm-tl-nav-item[data-tl-view="starred"] > i { color: var(--jc-warning); }
.cm-tl-sep { flex-shrink: 0; height: 1px; margin: 8px 6px; background: var(--jc-border); }
.cm-tl-main { grid-area: main; display: flex; flex-direction: column; min-width: 0; min-height: 0; border-right: 1px solid var(--jc-border); }
.cm-tl-tools { padding: 14px 16px 6px; }
.cm-tl-search { width: 100%; }
.cm-tl-head { padding: 8px 18px 6px; font-size: var(--jc-fs-xs); font-weight: 500; color: var(--jc-muted); }
.cm-tl-list { flex: 1; min-height: 0; overflow-y: auto; padding: 0 8px 12px; scrollbar-width: thin; }
.cm-tl-list .jc-empty { padding: 40px 16px; }
.cm-tl-row { display: flex; align-items: stretch; border-radius: var(--jc-radius-sm); transition: background-color var(--jc-ease); }
.cm-tl-row + .cm-tl-row { margin-top: 2px; }
.cm-tl-row:hover { background: var(--jc-surface-2); }
.cm-tl-row.is-sel { background: var(--jc-brand-soft); }
.cm-tl-item { flex: 1; min-width: 0; display: flex; align-items: flex-start; gap: 12px; padding: 10px 6px 10px 10px; margin: 0; border: 0;
    border-radius: var(--jc-radius-sm); background: transparent; color: var(--jc-text); text-align: left; font: inherit; cursor: pointer; }
.cm-tl-item:focus-visible { outline: 2px solid var(--jc-brand); outline-offset: -2px; }
.cm-tl-text { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; line-height: 1.35; }
.cm-tl-name { font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cm-tl-hint { font-size: var(--jc-fs-xs); color: var(--jc-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cm-tl-meta { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 4px; font-size: 11px; color: var(--jc-faint); }
.cm-tl-meta .jc-badge { font-size: 11px; padding: 1px 7px; }
.cm-star { flex-shrink: 0; width: 40px; margin: 0; padding: 0; border: 0; border-radius: var(--jc-radius-sm); background: transparent;
    color: var(--jc-faint); font-size: 14px; cursor: pointer; transition: color var(--jc-ease); }
.cm-star:hover, .cm-star.is-on { color: var(--jc-warning); }
.cm-star:focus-visible { outline: 2px solid var(--jc-brand); outline-offset: -2px; }
.cm-tl-pv { grid-area: pv; display: flex; flex-direction: column; gap: 14px; min-width: 0; min-height: 0; padding: 18px 20px 0; overflow-y: auto; }
.cm-tl-pv-empty { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 10px; color: var(--jc-faint); font-size: var(--jc-fs-sm); }
.cm-tl-pv-empty > i { font-size: 28px; }
.cm-tl-pv-top { display: flex; align-items: center; gap: 12px; }
.cm-tl-back { display: none; width: 34px; height: 34px; flex-shrink: 0; align-items: center; justify-content: center; margin: 0 -4px 0 -8px; border: 0;
    border-radius: var(--jc-radius-sm); background: transparent; color: var(--jc-text); cursor: pointer; }
.cm-tl-back:hover { background: var(--jc-surface-2); }
.cm-tl-pv-head { flex: 1; min-width: 0; }
.cm-tl-pv-name { font-size: var(--jc-fs-card); font-weight: 600; line-height: 1.3; }
.cm-tl-pv-cat { margin-top: 2px; font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.cm-tl-starbtn { flex-shrink: 0; }
.cm-tl-starbtn.is-on > i { color: var(--jc-warning); }
.cm-tl-pv-facts { display: flex; align-items: center; gap: 6px 16px; flex-wrap: wrap; font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.cm-tl-pv-facts > span { display: inline-flex; align-items: center; gap: 6px; }
.cm-tl-pv-msg { padding: 16px; border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm); background: var(--jc-surface); }
.cm-tl-pv-title { margin-bottom: 8px; font-weight: 600; line-height: 1.4; overflow-wrap: anywhere; }
.cm-tl-pv-body { font-size: var(--jc-fs-sm); line-height: 1.65; white-space: pre-wrap; overflow-wrap: anywhere; }
.cm-blank-mark { padding: 0 3px; border-radius: 4px; background: var(--jc-warning-tint); color: var(--jc-warning-text); }
.cm-tl-pv-foot { position: sticky; bottom: 0; display: flex; align-items: center; justify-content: space-between; gap: 12px;
    margin-top: auto; padding: 14px 0 16px; border-top: 1px solid var(--jc-border); background: var(--jc-surface); }
.cm-tl-pv-note { font-size: var(--jc-fs-xs); color: var(--jc-muted); }
@media (max-width: 1199.98px) {
    .jc-staff .jc-modal-body.cm-tl { grid-template-columns: minmax(0, 1fr) minmax(300px, 360px); grid-template-rows: auto minmax(0, 1fr);
        grid-template-areas: "nav nav" "main pv"; }
    .cm-tl-nav { flex-direction: row; gap: 6px; padding: 10px 14px; overflow-x: auto; overflow-y: hidden; border-right: 0; border-bottom: 1px solid var(--jc-border); scrollbar-width: none; }
    .cm-tl-nav::-webkit-scrollbar { display: none; }
    .cm-tl-nav-item { width: auto; flex-shrink: 0; min-height: 32px; padding: 0 12px; border: 1px solid var(--jc-border); border-radius: var(--jc-radius-pill); background: var(--jc-surface); }
    .cm-tl-nav-item[aria-current="true"] { border-color: var(--jc-brand); background: var(--jc-brand-soft); box-shadow: none; }
    .cm-tl-sep { width: 1px; height: auto; margin: 4px 2px; }
}
@media (max-width: 991.98px) {
    .jc-staff .jc-modal-body.cm-tl { grid-template-columns: minmax(0, 1fr); grid-template-areas: "nav" "main"; }
    .cm-tl-main { border-right: 0; }
    .cm-tl-pv { display: none; padding-top: 14px; }
    .cm-tl.is-pv .cm-tl-main { display: none; }
    .cm-tl.is-pv .cm-tl-pv { display: flex; grid-area: main; }
    .cm-tl-back { display: inline-flex; }
}
@media (max-width: 575.98px) {
    .jc-staff .modal-fullscreen-sm-down .modal-content.jc-modal { max-height: none; height: 100%; border-radius: 0; }
    .jc-staff .jc-modal-body.cm-tl { height: auto; flex: 1 1 auto; }
    .cm-tl-pv-foot .cm-tl-pv-note { display: none; }
    .cm-tl-pv-foot .jc-btn { flex: 1; justify-content: center; }
}

/* history */
.cm-hist-name { display: flex; align-items: center; gap: 6px; }
.cm-pin { font-size: 11px; color: var(--jc-brand-text); }
.cm-pin[hidden] { display: none; }
.cm-hist-chips { margin-top: 4px; gap: 4px; }
.cm-read { display: flex; align-items: center; gap: 10px; min-width: 120px; }
.cm-read .jc-progress { flex: 1; min-width: 50px; }
.cm-read-num { min-width: 34px; text-align: right; font-size: var(--jc-fs-sm); font-variant-numeric: tabular-nums; }
.cm-dv-list { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 12px; font-size: var(--jc-fs-sm); }
.cm-dv { display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; color: var(--jc-muted); font-variant-numeric: tabular-nums; }
.cm-dv.is-ok > i { color: var(--jc-success-text); }
.cm-dv.is-bad { color: var(--jc-brand-text); }
.cm-dv.is-wait { color: var(--jc-warning-text); }
.cm-dv .jc-spinner { width: 12px; height: 12px; }
.cm-dv-btn { padding: 0; border: 0; background: none; color: var(--jc-brand-text); font: 500 var(--jc-fs-xs)/1.4 var(--jc-font); cursor: pointer; text-decoration: underline; }

/* inbox */
.cm-in-list { display: flex; flex-direction: column; }
.cm-in { border-bottom: 1px solid var(--jc-border); }
.cm-in:last-child { border-bottom: 0; }
.cm-in-main { position: relative; display: flex; gap: 12px; width: 100%; margin: 0; padding: 14px 20px 14px 28px; border: 0; background: transparent;
    color: var(--jc-text); text-align: left; font: inherit; cursor: pointer; transition: background-color var(--jc-ease); }
.cm-in-main:hover { background: var(--jc-surface-2); }
.cm-in-main:focus-visible { outline: 2px solid var(--jc-brand); outline-offset: -2px; }
.cm-in.is-unread > .cm-in-main { background: var(--jc-brand-soft); }
.cm-in-dot { position: absolute; left: 12px; top: 24px; width: 7px; height: 7px; border-radius: 50%; background: var(--jc-brand); }
.cm-in-icon { width: 36px; height: 36px; flex-shrink: 0; border-radius: var(--jc-radius-sm); display: inline-flex; align-items: center; justify-content: center;
    background: var(--jc-surface-2); color: var(--jc-muted); }
.cm-in.is-unread .cm-in-icon { background: var(--jc-brand-tint); color: var(--jc-brand-text); }
.cm-in-text { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.cm-in-top { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; }
.cm-in-subj { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 600; }
.cm-in-time { flex-shrink: 0; font-size: var(--jc-fs-xs); color: var(--jc-faint); white-space: nowrap; }
.cm-in-msg { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: var(--jc-fs-sm); color: var(--jc-muted); }
.cm-in-tags { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 2px; }
.cm-in.is-open .cm-in-msg { display: none; }
.cm-in-detail { display: flex; flex-direction: column; gap: 12px; padding: 0 20px 16px 76px; }
.cm-in-detail .jc-preview-img { max-width: 420px; }
.cm-in-meta { display: flex; flex-wrap: wrap; gap: 4px 12px; font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.cm-in-actions { display: flex; gap: 8px; flex-wrap: wrap; }

@media (max-width: 575.98px) {
    .cm-to { flex-wrap: wrap; padding: 10px 16px; }
    .cm-to-count { width: 100%; padding-left: 36px; }
    .cm-line, .cm-editor, .cm-aud-panel, .cm-quick { padding-left: 16px; padding-right: 16px; }
    .cm-select, #cmAudPanel .cm-field-row .cm-select { min-width: 0; width: 100%; flex: 1 1 100%; }
    .cm-field-row > * { width: 100%; }
    .cm-picker-tools .cm-select { flex: 1 1 100%; }
    .cm-person { gap: 10px; padding: 10px; }
    .cm-person > .jc-badge, .cm-person-reach { display: none; }
    .cm-person-st { display: inline; }
    .cm-toolbar { padding: 8px 10px; }
    .cm-tool > span { display: none; }
    .cm-quick-list { order: 3; flex: 1 1 100%; }   /* "Start from" + "All templates" on one line, the chips under them */
    .cm-foot { padding: 12px 16px; }
    .cm-foot-actions { width: 100%; }
    .cm-send { flex: 1; }
    .cm-in-detail { padding-left: 20px; }
}

/* detail modal + confirm dialog (outside #cmRoot once opened) */
.cm-detail-foot { flex-wrap: wrap; gap: 8px; }
.cm-detail-foot > div { display: flex; gap: 8px; flex-wrap: wrap; }
.cm-detail-foot > div:first-child { margin-right: auto; }
.cm-dt-badges { margin-bottom: 12px; }
.cm-dt-metrics { margin-bottom: 20px; }
.cm-rc-tools { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-bottom: 8px; }
.cm-rc-tools .jc-search { flex: 1 1 200px; width: auto; }
.cm-rc-list { max-height: 300px; overflow-y: auto; border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm); }
.cm-rc { display: flex; align-items: center; gap: 10px; padding: 8px 12px; border-bottom: 1px solid var(--jc-border); font-size: var(--jc-fs-sm); }
.cm-rc:last-child { border-bottom: 0; }
.cm-rc-name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cm-rc-sub { color: var(--jc-muted); font-size: var(--jc-fs-xs); }
.cm-dvr { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 10px 12px; border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm); font-size: var(--jc-fs-sm); }
.cm-dvr + .cm-dvr { margin-top: 8px; }
.cm-dvr-name { display: inline-flex; align-items: center; gap: 8px; font-weight: 500; min-width: 70px; }
.cm-dvr-stats { flex: 1; display: flex; gap: 4px 14px; flex-wrap: wrap; color: var(--jc-muted); }
.cm-fail-list { margin: 8px 0 0; padding-left: 18px; font-size: var(--jc-fs-xs); color: var(--jc-muted); }
.cm-confirm { display: flex; flex-direction: column; gap: 8px; margin: 0; text-align: left; font-size: var(--jc-fs-sm); }
.cm-confirm > div { display: flex; gap: 12px; }
.cm-confirm dt { width: 64px; flex-shrink: 0; font-weight: 500; color: var(--jc-muted); }
.cm-confirm dd { flex: 1; min-width: 0; margin: 0; color: var(--jc-text); overflow-wrap: anywhere; }
.cm-confirm-warn { display: flex; gap: 8px; margin: 12px 0 0; padding: 8px 10px; border-radius: 8px; background: var(--jc-warning-tint);
    color: var(--jc-warning-text); font-size: var(--jc-fs-xs); text-align: left; }
</style>

<?php if ($ok): ?>
<script>
// Re-runs on every visit (the SPA re-injects this fragment) — everything is
// scoped to this IIFE. Global on purpose:
//   window.cmDelivery  — email/SMS sending jobs; keep running while the sender
//                        browses other pages (a floating status card shows them)
//   window.cmInboxSync — PM: the header bell calls it after it changes something
//                        (it checks #cmRoot is on screen first)
(function () {
    'use strict';
    var root = document.getElementById('cmRoot');
    if (!root || !document.getElementById('cmPanel-compose')) return;

    var CFG = <?= json_encode($cm_cfg, CM_JSON) ?>;
    var BA = CFG.role === 'ba';
    var esc = window.jcEsc, D = window.jcDetail;
    function $(id) { return document.getElementById(id); }
    function qa(sel, ctx) { return Array.prototype.slice.call((ctx || root).querySelectorAll(sel)); }
    function num(x) { return (Number(x) || 0).toLocaleString('en-US'); }
    function plural(c, one, many) { return num(c) + ' ' + (Number(c) === 1 ? one : (many || one + 's')); }
    function uuid() { return 'cm-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10); }
    function ssGet(k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } }
    function ssSet(k, v) { try { if (v == null) sessionStorage.removeItem(k); else sessionStorage.setItem(k, v); } catch (e) {} }
    function emptyHtml(icon, title, text) { return '<div class="jc-empty"><i class="fa-solid ' + icon + '" aria-hidden="true"></i><p class="jc-empty-title">' + esc(title) + '</p>' + (text ? '<p class="jc-empty-text">' + esc(text) + '</p>' : '') + '</div>'; }
    var ROLE = { member: 'Member', trainer: 'Trainer', brand_ambassador: 'Club admin', project_manager: 'Project manager' };
    var ROLES_PL = { member: 'Members', trainer: 'Trainers', brand_ambassador: 'Club admins', project_manager: 'Project managers' };
    var STATUS = { Active: ['Active', 'success'], Expiring: ['Expiring', 'warning'], Expired: ['Expired', 'danger'], Inactive: ['Inactive', 'neutral'], Pending: ['Pending', 'neutral'], Suspended: ['Suspended', 'neutral'] };

    // ── Server ─────────────────────────────────────────────────────
    function handle(r) {
        if (r.redirected) { jcSessionExpired(r.url); throw new Error('expired'); }
        if (r.status === 401) { jcSessionExpired('../login.php'); throw new Error('expired'); }
        return r.json().catch(function () { throw new Error('The server sent an unexpected reply. Please try again.'); });
    }
    function getJSON(params) {
        return fetch(CFG.self + '?' + new URLSearchParams(params).toString() + '&_t=' + Date.now(), { credentials: 'same-origin' }).then(handle);
    }
    function postTo(url, params) {
        var fd = params instanceof FormData ? params : new FormData();
        if (!(params instanceof FormData)) Object.keys(params).forEach(function (k) { if (params[k] != null) fd.append(k, params[k]); });
        fd.append('csrf_token', CFG.csrf);
        return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' }).then(handle);
    }
    function post(params) { return postTo(CFG.self, params); }
    function netErr(e) {
        if (e && e.message === 'expired') return;
        var m = e && e.message;
        jcToast(!m || /fetch|network/i.test(m) ? 'Could not reach the server. Check your connection and try again.' : m, 'error');
    }
    // This visit's copy of a modal: the shell moves modals into <body>, so copies left there by
    // earlier visits are dropped now, and a modal's parts are always looked up inside it.
    function ownModal(id) {
        var m = root.querySelector('#' + id);
        Array.prototype.forEach.call(document.querySelectorAll('[id="' + id + '"]'), function (x) {
            if (x !== m && m && !x.classList.contains('show')) x.remove();
        });
        return m || document.getElementById(id);
    }

    // ── Tabs ───────────────────────────────────────────────────────
    var tabs = qa('[data-cm-tab]');
    function showTab(name, focus) {
        tabs.forEach(function (b) {
            var on = b.getAttribute('data-cm-tab') === name;
            b.setAttribute('aria-selected', on ? 'true' : 'false');
            b.tabIndex = on ? 0 : -1;
            if (on && focus) b.focus();
        });
        qa('[data-cm-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-cm-panel') !== name; });
        if (name === 'history' && S.historyStale) { S.historyStale = false; loadContent(CFG.self + '?tab=history', CFG.title); }
    }
    root.querySelector('[role="tablist"]').addEventListener('keydown', function (e) {
        if (['ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(e.key) === -1) return;
        var i = tabs.indexOf(document.activeElement); if (i < 0) return;
        e.preventDefault();
        i = e.key === 'Home' ? 0 : e.key === 'End' ? tabs.length - 1 : (i + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
        showTab(tabs[i].getAttribute('data-cm-tab'), true);
    });

    // ════════════════════════════════════════════════════════════════
    // COMPOSE — email-style composer: To · Title · Message · toolbar · send bar
    // ════════════════════════════════════════════════════════════════
    var AUD_DEFAULT = BA ? 'branch' : 'all';
    var S = {
        audience: AUD_DEFAULT, mStatus: '', mBranch: '', sRole: 'all', sBranch: '', branch: BA ? String(CFG.scope) : '',
        picked: new Map(), priority: 'Normal', email: !!CFG.emailOn, sms: false, pinned: false,
        image: null, imageSrc: '', imageDims: null, reuseImage: '', reuseImageUrl: '', templateId: null,
        preview: null, previewing: false, previewSeq: 0, pvMode: 'app', pvSeq: 0,
        token: uuid(), sending: false, historyStale: false, lastSent: 0
    };
    var titleEl = $('cmTitle'), bodyEl = $('cmBody'), sendBtn = $('cmSend');
    var audPanel = $('cmAudPanel'), audBtn = $('cmAudBtn');
    var BRANCH_NAME = {}; CFG.branches.forEach(function (b) { BRANCH_NAME[String(b.id)] = b.name; });
    var AUD_ICON = { all: 'fa-globe', members: 'fa-users', staff: 'fa-user-tie', branch: 'fa-building', people: 'fa-user-check' };
    var MSTATUS = { Active: 'Active', Expiring: 'Expiring (7 days)', Expired: 'Expired' };
    var SROLE = { all: 'All staff', trainer: 'Trainers', brand_ambassador: 'Club admins' };

    function cntMembers(st, br) { var m = CFG.counts.members[st || ''] || {}; return m[br || ''] || 0; }
    function cntStaff(role, br) { var m = CFG.counts.staff[role || 'all'] || {}; return m[br || ''] || 0; }
    function setAll(sel, fn) { qa(sel).forEach(fn); }

    // ── To: audience ───────────────────────────────────────────────
    function audienceLabel() {
        var at = function (id) { return id && BRANCH_NAME[id] ? ' · ' + BRANCH_NAME[id] : ''; };
        switch (S.audience) {
            case 'members': return 'Members' + (S.mStatus ? ' · ' + MSTATUS[S.mStatus] : '') + at(S.mBranch);
            case 'staff':   return SROLE[S.sRole] + at(S.sBranch);
            case 'branch':  return S.branch ? 'Everyone at ' + (BRANCH_NAME[S.branch] || 'a branch') : 'Choose a branch';
            case 'people':  return S.picked.size ? 'Specific people' : 'Choose people';
            default:        return 'Everyone';
        }
    }
    function renderAudienceCounts() {
        var set = function (k, t) { var el = root.querySelector('[data-cm-count="' + k + '"]'); if (el) el.textContent = t; };
        set('all', num(CFG.counts.all));
        if (BA) set('branch', num(CFG.counts.branch[String(CFG.scope)] || 0));
        set('members', num(cntMembers('', '')));
        set('staff', num(cntStaff('all', '')));
        set('people', S.picked.size ? num(S.picked.size) : '');
        setAll('[data-cm-mcount]', function (el) { el.textContent = num(cntMembers(el.getAttribute('data-cm-mcount'), S.mBranch)); });
        setAll('[data-cm-scount]', function (el) { el.textContent = num(cntStaff(el.getAttribute('data-cm-scount'), S.sBranch)); });
    }
    function syncAudienceUI() {
        qa('input[name="cm_aud"]').forEach(function (r) { r.checked = r.value === S.audience; });
        qa('[data-cm-sub]').forEach(function (p) { p.hidden = p.getAttribute('data-cm-sub') !== S.audience; });
        setAll('[data-cm-mstatus]', function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-cm-mstatus') === S.mStatus ? 'true' : 'false'); });
        setAll('[data-cm-srole]', function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-cm-srole') === S.sRole ? 'true' : 'false'); });
        setAll('[data-cm-branch]', function (b) { b.setAttribute('aria-checked', b.getAttribute('data-cm-branch') === String(S.branch) ? 'true' : 'false'); });
        var mb = $('cmMemberBranch'), sb = $('cmStaffBranch');
        if (mb) mb.value = S.mBranch;
        if (sb) sb.value = S.sBranch;
        $('cmAudIcon').className = 'fa-solid ' + AUD_ICON[S.audience];
        $('cmAudText').textContent = audienceLabel();
        $('cmPickClear').hidden = S.audience !== 'people' || !S.picked.size;
        renderAudienceCounts();
        renderToChips();
        renderSuggestion();
        if (S.audience === 'people' && !audPanel.hidden && !P.loaded) pickSearch(true);
    }
    function setAudience(a) {
        S.audience = a; $('cmTo').classList.remove('is-invalid');
        syncAudienceUI(); schedulePreview(); saveDraft();
    }
    function openAudience(open) {
        open = open == null ? audPanel.hidden : open;
        audPanel.hidden = !open;
        audBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (!open) return;
        if (S.audience === 'people') { if (!P.loaded) pickSearch(true); setTimeout(function () { $('cmPickQ').focus({ preventScroll: true }); }, 30); }
        else { var c = audPanel.querySelector('input[name="cm_aud"]:checked'); if (c) c.focus({ preventScroll: true }); }
    }
    audBtn.addEventListener('click', function () { openAudience(); });
    $('cmAudDone').addEventListener('click', function () { openAudience(false); audBtn.focus(); });
    audPanel.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.stopPropagation(); openAudience(false); audBtn.focus(); } });

    root.addEventListener('change', function (e) {
        var t = e.target;
        if (t.name === 'cm_aud') { setAudience(t.value); if (t.value === 'people') setTimeout(function () { $('cmPickQ').focus({ preventScroll: true }); }, 30); }
        else if (t.id === 'cmMemberBranch') { S.mBranch = t.value; syncAudienceUI(); schedulePreview(); }
        else if (t.id === 'cmStaffBranch') { S.sBranch = t.value; syncAudienceUI(); schedulePreview(); }
    });
    root.addEventListener('click', function (e) {
        var b;
        if ((b = e.target.closest('[data-cm-mstatus]'))) { S.mStatus = b.getAttribute('data-cm-mstatus'); syncAudienceUI(); schedulePreview(); }
        else if ((b = e.target.closest('[data-cm-srole]'))) { S.sRole = b.getAttribute('data-cm-srole'); syncAudienceUI(); schedulePreview(); }
        else if ((b = e.target.closest('[data-cm-branch]'))) { S.branch = b.getAttribute('data-cm-branch'); $('cmTo').classList.remove('is-invalid'); syncAudienceUI(); schedulePreview(); }
    });

    // Suggested template for a members-by-status audience
    var STATUS_TPL = { Expiring: 'renewal_reminder', Expired: 'win_back', Active: 'active_shoutout' };
    function renderSuggestion() {
        var box = $('cmSuggest'), t = S.audience === 'members' && S.mStatus ? tplById(STATUS_TPL[S.mStatus]) : null;
        box.hidden = !t || titleEl.value.trim() === t.title;
        if (t) { $('cmSuggestName').textContent = t.name; box.setAttribute('data-tpl', t.id); }
    }
    $('cmSuggestUse').addEventListener('click', function () { var t = tplById($('cmSuggest').getAttribute('data-tpl')); if (t) { openAudience(false); useTemplate(t); } });

    // ── People picker ──────────────────────────────────────────────
    var P = { q: '', role: '', status: '', branch: '', offset: 0, total: 0, rows: [], seq: 0, loaded: false, busy: false, showAllChips: false };
    var pickList = $('cmPickList');
    function initials(n) { var p = String(n || '?').trim().split(/\s+/); return ((p[0] || '?').charAt(0) + (p.length > 1 ? p[p.length - 1].charAt(0) : '')).toUpperCase(); }
    function personRow(p) {
        var on = S.picked.has(p.id), st = p.status && STATUS[p.status];
        return '<button type="button" class="cm-person' + (on ? ' is-on' : '') + '" role="option" aria-selected="' + on + '" data-cm-person="' + p.id + '">' +
            '<span class="cm-avatar" aria-hidden="true">' + esc(initials(p.name)) + '</span>' +
            '<span class="cm-person-text"><span class="cm-person-name">' + esc(p.name) + '</span>' +
            '<span class="cm-person-meta">' + esc(ROLE[p.role] || p.role) + (st ? '<span class="cm-person-st"> · ' + esc(st[0]) + '</span>' : '') + (p.branch && !BA ? ' · ' + esc(p.branch) : '') + '</span></span>' +
            (st ? '<span class="jc-badge jc-badge--' + st[1] + '">' + esc(st[0]) + '</span>' : '') +
            '<span class="cm-person-reach">' + (p.email ? '<i class="fa-solid fa-envelope" title="Has an email address"></i>' : '') +
            (p.phone ? '<i class="fa-solid fa-mobile-screen" title="Has a mobile number"></i>' : '') + '</span>' +
            '<span class="cm-person-check" aria-hidden="true"><i class="fa-solid fa-check"></i></span></button>';
    }
    function renderPickList() {
        if (!P.rows.length) {
            pickList.innerHTML = P.busy ? D.loading('Searching…') :
                '<div class="jc-empty jc-empty--compact"><i class="fa-solid fa-user-slash" aria-hidden="true"></i><p class="jc-empty-title">No one found</p><p class="jc-empty-text">Try another name, or clear a filter.</p></div>';
        } else {
            pickList.innerHTML = P.rows.map(personRow).join('');
        }
        $('cmPickMore').hidden = P.rows.length >= P.total || P.busy;
        $('cmPickInfo').textContent = P.busy && !P.rows.length ? 'Searching…' : (P.total ? num(P.rows.length) + ' of ' + plural(P.total, 'person', 'people') : 'No matches');
        var all = $('cmPickAll');
        all.hidden = !P.total || P.total > CFG.pickMax;
        all.querySelector('span').textContent = P.total === 1 ? 'Select' : 'Select all ' + num(P.total);
    }
    function pickSearch(reset) {
        if (reset) { P.offset = 0; P.rows = []; }
        var seq = ++P.seq;
        P.busy = true; P.loaded = true;
        if (reset) renderPickList();
        getJSON({ ajax: 'search_people', q: P.q, role: P.role, status: P.status, branch_id: P.branch, offset: P.offset })
            .then(function (d) {
                if (seq !== P.seq) return;
                P.busy = false;
                if (!d.success) { pickList.innerHTML = D.error(d.message); return; }
                P.total = d.total; P.rows = P.rows.concat(d.rows); P.offset = P.rows.length;
                renderPickList();
            })
            .catch(function (e) {
                if (seq !== P.seq) return;
                P.busy = false; P.loaded = false;
                pickList.innerHTML = D.error('Could not load people.') + '<div class="jc-empty jc-empty--compact"><button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" id="cmPickRetry">Try again</button></div>';
                if (e && e.message !== 'expired') console.error(e);
            });
    }
    var pickTimer = null;
    $('cmPickQ').addEventListener('input', function () {
        $('cmPickClearQ').hidden = !this.value;
        clearTimeout(pickTimer);
        var v = this.value.trim();
        pickTimer = setTimeout(function () { if (v !== P.q) { P.q = v; pickSearch(true); } }, 300);
    });
    $('cmPickQ').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); clearTimeout(pickTimer); P.q = this.value.trim(); pickSearch(true); } });
    $('cmPickClearQ').addEventListener('click', function () { $('cmPickQ').value = ''; this.hidden = true; P.q = ''; pickSearch(true); $('cmPickQ').focus(); });
    $('cmPickRole').addEventListener('change', function () {
        P.role = this.value;
        var st = $('cmPickStatus'); st.hidden = P.role !== 'member';
        if (st.hidden) { st.value = ''; P.status = ''; }
        pickSearch(true);
    });
    $('cmPickStatus').addEventListener('change', function () { P.status = this.value; pickSearch(true); });
    if ($('cmPickBranch')) $('cmPickBranch').addEventListener('change', function () { P.branch = this.value; pickSearch(true); });
    $('cmPickMore').addEventListener('click', function () { pickSearch(false); });
    pickList.addEventListener('click', function (e) {
        if (e.target.closest('#cmPickRetry')) { pickSearch(true); return; }
        var b = e.target.closest('[data-cm-person]'); if (!b) return;
        var id = Number(b.getAttribute('data-cm-person'));
        if (S.picked.has(id)) S.picked.delete(id);
        else {
            if (S.picked.size >= CFG.pickMax) { jcToast('You can pick up to ' + num(CFG.pickMax) + ' people. Use a group for more.', 'warning'); return; }
            var p = P.rows.filter(function (r) { return r.id === id; })[0]; if (p) S.picked.set(id, p);
        }
        var on = S.picked.has(id);
        b.classList.toggle('is-on', on); b.setAttribute('aria-selected', on ? 'true' : 'false');
        pickedChanged();
    });
    pickList.addEventListener('keydown', function (e) {
        if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
        var items = qa('.cm-person', pickList), i = items.indexOf(document.activeElement);
        if (i < 0) return; e.preventDefault();
        var n = items[e.key === 'ArrowDown' ? Math.min(items.length - 1, i + 1) : Math.max(0, i - 1)]; if (n) n.focus();
    });
    $('cmPickAll').addEventListener('click', function () {
        var btn = this;
        jcBtnLoading(btn, true);
        getJSON({ ajax: 'search_people', q: P.q, role: P.role, status: P.status, branch_id: P.branch, all: 1 })
            .then(function (d) {
                if (!d.success) { jcToast(d.message, 'error'); return; }
                var added = 0;
                d.rows.forEach(function (p) { if (!S.picked.has(p.id) && S.picked.size < CFG.pickMax) { S.picked.set(p.id, p); added++; } });
                renderPickList(); pickedChanged();
                jcToast(added ? 'Added ' + plural(added, 'person', 'people') + '.' : 'Everyone here is already selected.', 'success');
            })
            .catch(netErr)
            .then(function () { jcBtnLoading(btn, false); });
    });
    // Picked people sit in the To line as removable chips
    function renderToChips() {
        var box = $('cmToChips');
        if (S.audience !== 'people') { box.innerHTML = ''; return; }
        var list = Array.from(S.picked.values()), max = P.showAllChips ? list.length : 6;
        box.innerHTML = list.slice(0, max).map(function (p) {
            return '<span class="cm-pchip" title="' + esc(p.name + ' · ' + (ROLE[p.role] || p.role) + (p.branch ? ' · ' + p.branch : '')) + '"><span>' + esc(p.name) + '</span>' +
                   '<button type="button" data-cm-unpick="' + p.id + '" aria-label="Remove ' + esc(p.name) + '"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></span>';
        }).join('') + (list.length > max ? '<button type="button" class="cm-pchip cm-pchip--more" data-cm-chips-all>+' + num(list.length - max) + ' more</button>' : '');
    }
    $('cmToChips').addEventListener('click', function (e) {
        if (e.target.closest('[data-cm-chips-all]')) { P.showAllChips = true; renderToChips(); return; }
        var b = e.target.closest('[data-cm-unpick]'); if (!b) return;
        var id = Number(b.getAttribute('data-cm-unpick'));
        S.picked.delete(id);
        var row = pickList.querySelector('[data-cm-person="' + id + '"]');
        if (row) { row.classList.remove('is-on'); row.setAttribute('aria-selected', 'false'); }
        pickedChanged();
    });
    $('cmPickClear').addEventListener('click', function () {
        S.picked.clear(); P.showAllChips = false; renderPickList(); pickedChanged();
    });
    function pickedChanged() { $('cmTo').classList.remove('is-invalid'); syncAudienceUI(); schedulePreview(); saveDraft(); }

    // ── Recipient count (server) ───────────────────────────────────
    var previewTimer = null;
    function audienceParams(p) {
        p.audience = S.audience;
        if (S.audience === 'members') { p.member_status = S.mStatus; p.branch_id = S.mBranch; }
        else if (S.audience === 'staff') { p.staff_role = S.sRole; p.branch_id = S.sBranch; }
        else if (S.audience === 'branch') p.branch_id = S.branch;
        else if (S.audience === 'people') p.recipient_ids = Array.from(S.picked.keys()).join(',');
        return p;
    }
    function schedulePreview() {
        clearTimeout(previewTimer);
        var seq = ++S.previewSeq;
        if ((S.audience === 'people' && !S.picked.size) || (S.audience === 'branch' && !S.branch)) {
            S.preview = null; S.previewing = false; renderComposer(); return;
        }
        S.previewing = true; renderComposer();
        previewTimer = setTimeout(function () {
            post(audienceParams({ action: 'audience_preview' }))
                .then(function (d) { if (seq !== S.previewSeq) return; S.previewing = false; S.preview = d.success ? d : { error: d.message || 'Could not count recipients.' }; renderComposer(); })
                .catch(function (e) { if (seq !== S.previewSeq) return; S.previewing = false; S.preview = { error: 'Could not count recipients.' }; renderComposer(); if (e.message !== 'expired') console.error(e); });
        }, 250);
    }

    // ════════════════════════════════════════════════════════════════
    // TEMPLATES — library modal (Starred · Frequently used · categories,
    // search, preview), stars, and the composer's "Start from" row
    // ════════════════════════════════════════════════════════════════
    var TPL = {}; CFG.templates.forEach(function (t) { TPL[t.id] = t; });
    var TP = { prefs: CFG.tplPrefs || { starred: [], uses: {}, last: {} }, view: '', q: '', sel: null };
    if (Array.isArray(TP.prefs.uses)) TP.prefs.uses = {};   // PHP sends [] for an empty map
    if (Array.isArray(TP.prefs.last)) TP.prefs.last = {};
    function tplById(id) { return TPL[id] || null; }
    function isStarred(id) { return TP.prefs.starred.indexOf(id) > -1; }
    function uses(id) { return TP.prefs.uses[id] || 0; }
    function starredList() { return TP.prefs.starred.filter(function (id) { return TPL[id]; }); }
    function frequent() {
        return Object.keys(TP.prefs.uses).filter(function (id) { return TPL[id] && TP.prefs.uses[id] > 0; })
            .sort(function (a, b) { return (TP.prefs.uses[b] - TP.prefs.uses[a]) || String(TP.prefs.last[b] || '').localeCompare(String(TP.prefs.last[a] || '')); });
    }
    function catLabel(t) { return (CFG.categories[t.category] || {}).label || ''; }
    // a BA's "everyone" / "one branch" is their own branch
    function normAud(a) { return a ? (BA && (a.audience === 'all' || a.audience === 'branch') ? 'branch' : a.audience) : ''; }
    function audienceText(a) {
        if (!a) return '';
        var aud = normAud(a);
        if (aud === 'members') return 'Members' + (a.member_status ? ' · ' + ({ Active: 'Active', Expiring: 'Expiring', Expired: 'Expired' }[a.member_status]) : '');
        if (aud === 'staff') return SROLE[a.staff_role || 'all'];
        if (aud === 'branch') return BA ? 'Everyone at your branch' : 'One branch';
        return { all: 'Everyone', people: 'Specific people' }[aud] || '';
    }
    var BLANK_RE = /\[[^\[\]\n]{1,40}\]/g;
    function markBlanks(s) { return esc(s).replace(/\[[^\[\]\n]{1,40}\]/g, function (m) { return '<mark class="cm-blank-mark">' + m + '</mark>'; }); }
    function blankCount(t) { var seen = {}; ((t.title + '\n' + t.body).match(BLANK_RE) || []).forEach(function (m) { seen[m.toLowerCase()] = 1; }); return Object.keys(seen).length; }

    // "Start from" — starred first, then the most sent, else the popular ones; only on an empty composer
    function quickIds() {
        var ids = starredList().slice(0, 6), why = {};
        ids.forEach(function (id) { why[id] = 'star'; });
        frequent().forEach(function (id) { if (ids.length < 6 && ids.indexOf(id) < 0) { ids.push(id); why[id] = 'used'; } });
        if (!ids.length) (CFG.popular || []).forEach(function (id) { if (TPL[id] && ids.length < 5) { ids.push(id); why[id] = 'popular'; } });
        return { ids: ids, why: why };
    }
    function renderQuick() {
        var box = $('cmQuick'), empty = !titleEl.value.trim() && !bodyEl.value.trim();
        box.hidden = !empty;
        if (!empty) return;
        var q = quickIds();
        $('cmQuickList').innerHTML = q.ids.map(function (id) {
            var t = TPL[id], why = q.why[id];
            var ic = why === 'star' ? 'fa-solid fa-star' : (why === 'used' ? 'fa-solid fa-clock-rotate-left' : 'fa-solid ' + t.icon);
            return '<button type="button" class="cm-qchip' + (why === 'star' ? ' is-star' : '') + '" data-cm-quick="' + esc(id) + '" title="' + esc(t.hint) + '">' +
                   '<i class="' + ic + '" aria-hidden="true"></i><span>' + esc(t.name) + '</span></button>';
        }).join('');
    }
    $('cmQuickList').addEventListener('click', function (e) { var b = e.target.closest('[data-cm-quick]'); if (b) useTemplate(tplById(b.getAttribute('data-cm-quick'))); });
    $('cmQuickAll').addEventListener('click', function () { openLibrary(); });

    // ── Library modal ──
    var tlModal = ownModal('cmTplModal');
    function tq(sel) { return tlModal.querySelector(sel); }
    var tlBox = tq('[data-tl]'), tlNav = tq('[data-tl-nav]'), tlList = tq('[data-tl-list]'), tlPv = tq('[data-tl-pv]'), tlQ = tq('[data-tl-q]');
    function tlGroups() {
        var all = CFG.templates.map(function (t) { return t.id; });
        var g = [
            { key: 'starred',  label: 'Starred',         icon: 'fa-star',              ids: starredList() },
            { key: 'frequent', label: 'Frequently used', icon: 'fa-clock-rotate-left', ids: frequent() },
            { key: 'all',      label: 'All templates',   icon: 'fa-layer-group',       ids: all }
        ];
        Object.keys(CFG.categories).forEach(function (k) {
            g.push({ key: 'cat:' + k, label: CFG.categories[k].label, icon: CFG.categories[k].icon, cat: true,
                     ids: CFG.templates.filter(function (t) { return t.category === k; }).map(function (t) { return t.id; }) });
        });
        return g;
    }
    function tlMatch(t, q) {
        var hay = (t.name + ' ' + t.hint + ' ' + t.title + ' ' + t.body + ' ' + catLabel(t)).toLowerCase();
        return q.toLowerCase().split(/\s+/).every(function (w) { return !w || hay.indexOf(w) > -1; });
    }
    function tlIds(groups) {
        if (TP.q) return CFG.templates.filter(function (t) { return tlMatch(t, TP.q); }).map(function (t) { return t.id; });   // search looks everywhere
        var g = groups.filter(function (x) { return x.key === TP.view; })[0];
        return g ? g.ids : [];
    }
    function tlRow(id) {
        var t = TPL[id], on = isStarred(id), n = uses(id), sel = id === TP.sel, meta = [];
        if (t.priority !== 'Normal') meta.push('<span class="jc-badge jc-badge--' + (t.priority === 'Urgent' ? 'danger' : 'warning') + ' jc-badge--nodot">' + esc(t.priority) + '</span>');
        if (TP.q || TP.view === 'starred' || TP.view === 'frequent') meta.push('<span>' + esc(catLabel(t)) + '</span>');
        if (n) meta.push('<span>Sent ' + plural(n, 'time') + '</span>');
        return '<div class="cm-tl-row' + (sel ? ' is-sel' : '') + '" data-tl-row="' + esc(id) + '">' +
            '<button type="button" class="cm-tl-item" role="option" aria-selected="' + sel + '" data-tl-tpl="' + esc(id) + '">' +
            '<span class="cm-tpl-icon cm-tpl-icon--' + esc(t.category) + '"><i class="fa-solid ' + esc(t.icon) + '" aria-hidden="true"></i></span>' +
            '<span class="cm-tl-text"><span class="cm-tl-name">' + esc(t.name) + '</span><span class="cm-tl-hint">' + esc(t.hint) + '</span>' +
            (meta.length ? '<span class="cm-tl-meta">' + meta.join('') + '</span>' : '') + '</span></button>' +
            '<button type="button" class="cm-star' + (on ? ' is-on' : '') + '" data-tl-star="' + esc(id) + '" aria-pressed="' + on + '" aria-label="' + (on ? 'Remove star from ' : 'Star ') + esc(t.name) + '">' +
            '<i class="fa-' + (on ? 'solid' : 'regular') + ' fa-star" aria-hidden="true"></i></button></div>';
    }
    function renderLibrary(keepScroll) {
        var groups = tlGroups(), top = tlList.scrollTop;
        tlNav.innerHTML = groups.map(function (g, i) {
            var cur = !TP.q && TP.view === g.key;
            return (g.cat && !groups[i - 1].cat ? '<div class="cm-tl-sep" role="presentation"></div>' : '') +
                '<button type="button" class="cm-tl-nav-item" data-tl-view="' + esc(g.key) + '"' + (cur ? ' aria-current="true"' : '') + '>' +
                '<i class="fa-solid ' + esc(g.icon) + '" aria-hidden="true"></i><span>' + esc(g.label) + '</span><small>' + g.ids.length + '</small></button>';
        }).join('');
        var ids = tlIds(groups), g = groups.filter(function (x) { return x.key === TP.view; })[0];
        tq('[data-tl-head]').textContent = TP.q ? plural(ids.length, 'template') + ' match “' + TP.q + '”' : (g ? g.label : '');
        if (ids.indexOf(TP.sel) < 0) TP.sel = ids[0] || null;
        if (!ids.length) {
            tlList.innerHTML = TP.q ? emptyHtml('fa-magnifying-glass', 'No templates match', 'Try another word, like “closed” or “renew”.')
                : TP.view === 'starred' ? emptyHtml('fa-star', 'No starred templates yet', 'Star the ones you use most to keep them here and on the compose screen.')
                : emptyHtml('fa-clock-rotate-left', 'Nothing sent from a template yet', 'The templates you send most will show up here.');
        } else tlList.innerHTML = ids.map(tlRow).join('');
        if (keepScroll) tlList.scrollTop = top;
        renderTplPreview();
    }
    function renderTplPreview() {
        var t = TP.sel && TPL[TP.sel];
        if (!t) { tlPv.innerHTML = '<div class="cm-tl-pv-empty"><i class="fa-regular fa-file-lines" aria-hidden="true"></i><span>Pick a template to see it here.</span></div>'; return; }
        var on = isStarred(t.id), n = uses(t.id), b = blankCount(t);
        var facts = [];
        if (t.audience) facts.push('<span><i class="fa-solid fa-users" aria-hidden="true"></i>For ' + esc(audienceText(t.audience)) + '</span>');
        if (t.priority !== 'Normal') facts.push('<span class="jc-badge jc-badge--' + (t.priority === 'Urgent' ? 'danger' : 'warning') + '">' + esc(t.priority) + '</span>');
        if (n) facts.push('<span><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>You sent it ' + plural(n, 'time') + '</span>');
        tlPv.innerHTML = '<div class="cm-tl-pv-top">' +
                '<button type="button" class="cm-tl-back" data-tl-back aria-label="Back to the templates"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i></button>' +
                '<span class="cm-tpl-icon cm-tpl-icon--lg cm-tpl-icon--' + esc(t.category) + '"><i class="fa-solid ' + esc(t.icon) + '" aria-hidden="true"></i></span>' +
                '<div class="cm-tl-pv-head"><div class="cm-tl-pv-name">' + esc(t.name) + '</div><div class="cm-tl-pv-cat">' + esc(catLabel(t)) + '</div></div>' +
                '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm cm-tl-starbtn' + (on ? ' is-on' : '') + '" data-tl-star="' + esc(t.id) + '" aria-pressed="' + on + '">' +
                '<i class="fa-' + (on ? 'solid' : 'regular') + ' fa-star" aria-hidden="true"></i>' + (on ? 'Starred' : 'Star') + '</button></div>' +
            (facts.length ? '<div class="cm-tl-pv-facts">' + facts.join('') + '</div>' : '') +
            '<div class="cm-tl-pv-msg"><div class="cm-tl-pv-title">' + markBlanks(t.title) + '</div><div class="cm-tl-pv-body">' + markBlanks(t.body) + '</div></div>' +
            '<div class="cm-tl-pv-foot"><span class="cm-tl-pv-note">' + (b ? plural(b, 'blank') + ' to fill in' : 'Ready as written') + '</span>' +
            '<button type="button" class="jc-btn jc-btn--primary" data-tl-use="' + esc(t.id) + '"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>Use template</button></div>';
    }
    function selectTpl(id, focus) {
        TP.sel = id;
        qa('.cm-tl-row', tlList).forEach(function (r) {
            var on = r.getAttribute('data-tl-row') === id;
            r.classList.toggle('is-sel', on);
            var b = r.querySelector('.cm-tl-item'); b.setAttribute('aria-selected', on ? 'true' : 'false');
            if (on && focus) b.focus();
        });
        renderTplPreview();
    }
    function openLibrary(view) {
        TP.q = ''; tlQ.value = ''; tq('[data-tl-clear]').hidden = true;
        TP.view = view || (starredList().length ? 'starred' : 'all');
        TP.sel = null;
        tlBox.classList.remove('is-pv');
        renderLibrary();
        tlList.scrollTop = 0;
        bootstrap.Modal.getOrCreateInstance(tlModal).show();
    }
    tlModal.addEventListener('shown.bs.modal', function () {
        if (window.matchMedia('(min-width: 992px)').matches) tlQ.focus({ preventScroll: true });
        else { var c = tlNav.querySelector('[aria-current="true"]'); if (c) c.focus({ preventScroll: true }); }
    });
    var tlTimer = null;
    tlQ.addEventListener('input', function () {
        tq('[data-tl-clear]').hidden = !this.value;
        clearTimeout(tlTimer);
        var v = this.value.trim();
        tlTimer = setTimeout(function () { TP.q = v; TP.sel = null; tlBox.classList.remove('is-pv'); renderLibrary(); tlList.scrollTop = 0; }, 120);
    });
    tlQ.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); var f = tlList.querySelector('.cm-tl-item'); if (f) f.focus(); }
        else if (e.key === 'Enter') { e.preventDefault(); if (TP.sel) useTemplate(TPL[TP.sel]); }
    });
    tq('[data-tl-clear]').addEventListener('click', function () { tlQ.value = ''; this.hidden = true; TP.q = ''; TP.sel = null; renderLibrary(); tlQ.focus(); });
    tlModal.addEventListener('click', function (e) {
        var b;
        if ((b = e.target.closest('[data-tl-view]'))) {
            TP.view = b.getAttribute('data-tl-view'); TP.q = ''; tlQ.value = ''; tq('[data-tl-clear]').hidden = true; TP.sel = null;
            tlBox.classList.remove('is-pv'); renderLibrary(); tlList.scrollTop = 0;
            var again = tlNav.querySelector('[data-tl-view="' + TP.view + '"]'); if (again) again.focus({ preventScroll: true });
            return;
        }
        if ((b = e.target.closest('[data-tl-star]'))) { toggleStar(b.getAttribute('data-tl-star'), b); return; }
        if ((b = e.target.closest('[data-tl-use]'))) { useTemplate(TPL[b.getAttribute('data-tl-use')]); return; }
        if (e.target.closest('[data-tl-back]')) { tlBox.classList.remove('is-pv'); var s = tlList.querySelector('.cm-tl-row.is-sel .cm-tl-item'); if (s) s.focus({ preventScroll: true }); return; }
        if ((b = e.target.closest('[data-tl-tpl]'))) {
            selectTpl(b.getAttribute('data-tl-tpl'));
            if (!window.matchMedia('(min-width: 992px)').matches) { tlBox.classList.add('is-pv'); tlPv.scrollTop = 0; var u = tlPv.querySelector('[data-tl-use]'); if (u) u.focus({ preventScroll: true }); }
        }
    });
    tlList.addEventListener('dblclick', function (e) { var b = e.target.closest('[data-tl-tpl]'); if (b) useTemplate(TPL[b.getAttribute('data-tl-tpl')]); });
    tlList.addEventListener('keydown', function (e) {
        var items = qa('.cm-tl-item', tlList), i = items.indexOf(document.activeElement);
        if (i < 0) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            var n = items[e.key === 'ArrowDown' ? Math.min(items.length - 1, i + 1) : Math.max(0, i - 1)];
            if (n) selectTpl(n.getAttribute('data-tl-tpl'), true);
        } else if (e.key === 'Enter' && items[i].getAttribute('aria-selected') === 'true') {
            e.preventDefault(); useTemplate(TPL[items[i].getAttribute('data-tl-tpl')]);   // first Enter selects, the next one uses it
        }
    });
    function toggleStar(id, btn) {
        if (!TPL[id]) return;
        var was = TP.prefs.starred.slice(), on = !isStarred(id);
        TP.prefs.starred = on ? [id].concat(was.filter(function (x) { return x !== id; })) : was.filter(function (x) { return x !== id; });
        var inPv = btn && tlPv.contains(btn);
        afterStar(id, inPv);
        post({ action: 'tpl_star', template_id: id, starred: on ? '1' : '0' })
            .then(function (d) {
                if (!d.success) { TP.prefs.starred = was; afterStar(id, inPv); jcToast(d.message || 'Could not save the star.', 'error'); return; }
                TP.prefs.starred = d.starred || TP.prefs.starred;
            })
            .catch(function (e) { TP.prefs.starred = was; afterStar(id, inPv); netErr(e); });
    }
    function afterStar(id, fromPreview) {
        renderQuick();
        if (!tlModal.classList.contains('show')) return;
        renderLibrary(true);
        var again = fromPreview ? tlPv.querySelector('[data-tl-star]') : tlList.querySelector('[data-tl-star="' + id + '"]');
        if (again) again.focus({ preventScroll: true });
    }
    $('cmTplToggle').addEventListener('click', function () { openLibrary(); });

    // Fills the composer (asks first when it would replace a different draft)
    function useTemplate(t) {
        if (!t) return;
        var fill = function () {
            titleEl.value = t.title; bodyEl.value = t.body;
            setPriority(t.priority || 'Normal');
            S.templateId = t.id;
            onTextInput();
            showTemplateNote(t);
            var b = blanks();
            if (b.length) selectBlank(b[0]); else bodyEl.focus();
        };
        var go = function () {
            if (tlModal.classList.contains('show')) {
                // after the modal hands focus back, so the first blank keeps the selection
                tlModal.addEventListener('hidden.bs.modal', function once() { tlModal.removeEventListener('hidden.bs.modal', once); fill(); });
                bootstrap.Modal.getOrCreateInstance(tlModal).hide();
            } else fill();
        };
        var cur = titleEl.value.trim() + bodyEl.value.trim();
        if (cur && (titleEl.value.trim() !== t.title || bodyEl.value.trim() !== t.body)) {
            jcConfirm({ title: 'Replace your message?', text: 'The "' + t.name + '" template will replace your title and message.', confirmText: 'Replace', variant: 'warning', icon: 'fa-wand-magic-sparkles' })
                .then(function (ok) { if (ok) go(); });
        } else go();
    }
    function sameAudience(a) {
        if (!a || normAud(a) !== S.audience) return false;
        if (a.audience === 'members') return (a.member_status || '') === S.mStatus;
        if (a.audience === 'staff') return (a.staff_role || 'all') === S.sRole;
        return true;
    }
    // "Written for <audience> — Send to them": only an audience that needs no further choice
    function showTemplateNote(t) {
        var note = $('cmTplNote'), a = t.audience, aud = normAud(a);
        var suggest = a && !sameAudience(a) && aud !== 'people' && (BA || aud !== 'branch');
        if (!suggest) { note.hidden = true; return; }
        note.innerHTML = '<i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i><span>' + esc(t.name) + ' is written for <strong>' + esc(audienceText(a)) + '</strong>.</span>' +
            '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-cm-apply-aud>Send to them</button>' +
            '<button type="button" class="jc-btn jc-btn--icon" data-cm-note-close aria-label="Dismiss" data-jc-tip="Dismiss"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>';
        note.hidden = false;
        note.onclick = function (e) {
            if (e.target.closest('[data-cm-note-close]')) { note.hidden = true; return; }
            if (e.target.closest('[data-cm-apply-aud]')) {
                if (a.audience === 'members') S.mStatus = a.member_status || '';
                if (a.audience === 'staff') S.sRole = a.staff_role || 'all';
                setAudience(aud);
                note.hidden = true;
            }
        };
    }

    // ── Title / message / blanks ───────────────────────────────────
    function blanks() {
        var seen = {}, out = [];
        ((titleEl.value + '\n' + bodyEl.value).match(BLANK_RE) || []).forEach(function (m) { if (!seen[m]) { seen[m] = 1; out.push(m); } });
        return out;
    }
    function selectBlank(text) {
        [titleEl, bodyEl].some(function (el) {
            var i = el.value.indexOf(text); if (i < 0) return false;
            el.focus(); el.setSelectionRange(i, i + text.length); return true;
        });
    }
    function counter(el, out, max, always) {
        var n = el.value.length;
        out.textContent = always || n > max * 0.8 ? num(n) + ' / ' + num(max) : '';
        out.classList.toggle('is-near', n > max * 0.9);
    }
    function onTextInput() {
        counter(titleEl, $('cmTitleCount'), CFG.titleMax, false);
        counter(bodyEl, $('cmBodyCount'), CFG.bodyMax, !!bodyEl.value);
        var b = blanks();
        $('cmBlanks').hidden = !b.length;
        $('cmBlankList').innerHTML = b.map(function (x) { return '<button type="button" class="cm-blank" data-cm-blank="' + esc(x) + '">' + esc(x) + '</button>'; }).join('');
        if (titleEl.value.trim()) $('cmTitleLine').classList.remove('is-invalid');
        if (bodyEl.value.trim()) $('cmEditor').classList.remove('is-invalid');
        if (!titleEl.value.trim() && !bodyEl.value.trim()) { S.templateId = null; $('cmTplNote').hidden = true; }
        renderSuggestion();
        renderQuick();
        renderComposer();
        saveDraft();
    }
    titleEl.addEventListener('input', onTextInput);
    bodyEl.addEventListener('input', onTextInput);
    titleEl.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); bodyEl.focus(); } });
    bodyEl.addEventListener('keydown', function (e) { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); send(); } });
    $('cmBlankList').addEventListener('click', function (e) { var b = e.target.closest('[data-cm-blank]'); if (b) selectBlank(b.getAttribute('data-cm-blank')); });

    // ── Photo (big ones are scaled down before upload: lighter emails, faster sends) ──
    var fileIn = $('cmImage'), editor = $('cmEditor');
    function fmtSize(b) { return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
    function showImage(src, name, info) {
        S.imageSrc = src || '';
        $('cmAttach').hidden = !src;
        $('cmAttachImg').src = src || '';
        $('cmAttachName').textContent = name || 'Photo';
        $('cmAttachInfo').textContent = info || '';
        $('cmPhotoBtn').classList.toggle('is-set', !!src);
    }
    function shrink(file, cb) {
        var url = URL.createObjectURL(file), img = new Image();
        img.onload = function () {
            var w = img.naturalWidth, h = img.naturalHeight, scale = Math.min(1, 1600 / Math.max(w, h));
            URL.revokeObjectURL(url);
            if (file.type === 'image/gif' || (scale === 1 && file.size <= 1.5 * 1048576)) { cb(file, w, h); return; }
            var c = document.createElement('canvas'); c.width = Math.round(w * scale); c.height = Math.round(h * scale);
            var g = c.getContext('2d'); g.fillStyle = '#ffffff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0, c.width, c.height);
            c.toBlob(function (blob) {
                if (!blob || blob.size >= file.size) { cb(file, w, h); return; }
                cb(new File([blob], String(file.name || 'photo').replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }), c.width, c.height);
            }, 'image/jpeg', 0.85);
        };
        img.onerror = function () { URL.revokeObjectURL(url); jcToast('That image could not be read. Try another file.', 'error'); };
        img.src = url;
    }
    function acceptImage(file) {
        if (!file) return;
        if (['image/jpeg', 'image/png', 'image/gif', 'image/webp'].indexOf(file.type) === -1) { jcToast('Use a JPG, PNG, GIF or WEBP image.', 'error'); return; }
        if (file.size > 20 * 1048576) { jcToast('That photo is too large. Please pick one under 5 MB.', 'error'); return; }
        shrink(file, function (f, w, h) {
            if (f.size > 5242880) { jcToast('That photo is over 5 MB. Please pick a smaller one.', 'error'); return; }
            S.image = f; S.imageDims = w && h ? { w: w, h: h } : null; S.reuseImage = ''; S.reuseImageUrl = '';
            var r = new FileReader();
            r.onload = function (e) { showImage(e.target.result, file.name, fmtSize(f.size) + (w ? ' · ' + w + ' × ' + h : '')); };
            r.readAsDataURL(f);
        });
    }
    function clearImage() { S.image = null; S.imageDims = null; S.reuseImage = ''; S.reuseImageUrl = ''; fileIn.value = ''; showImage(''); }
    $('cmPhotoBtn').addEventListener('click', function () { fileIn.click(); });
    fileIn.addEventListener('change', function () { acceptImage(this.files && this.files[0]); this.value = ''; });
    $('cmAttachRemove').addEventListener('click', clearImage);
    function hasFiles(e) { return e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') > -1; }
    ['dragenter', 'dragover'].forEach(function (t) { editor.addEventListener(t, function (e) { if (!hasFiles(e)) return; e.preventDefault(); editor.classList.add('is-over'); }); });
    ['dragleave', 'dragend'].forEach(function (t) { editor.addEventListener(t, function () { editor.classList.remove('is-over'); }); });
    editor.addEventListener('drop', function (e) {
        editor.classList.remove('is-over');
        if (!hasFiles(e)) return;
        e.preventDefault(); acceptImage(e.dataTransfer.files[0]);
    });

    // ── Options: priority · show until · pin · channels ────────────
    var prioSel = $('cmPrio'), expSel = $('cmExpiry'), expAt = $('cmExpiryAt'), pinBtn = $('cmPin');
    function setPriority(p) {
        S.priority = ['Normal', 'Important', 'Urgent'].indexOf(p) > -1 ? p : 'Normal';
        prioSel.value = S.priority;
        $('cmPrioWrap').classList.toggle('is-set', S.priority !== 'Normal');
        renderComposer(); saveDraft();
    }
    prioSel.addEventListener('change', function () { setPriority(this.value); });
    function setPinned(on) { S.pinned = !!on; pinBtn.setAttribute('aria-pressed', S.pinned ? 'true' : 'false'); }
    pinBtn.addEventListener('click', function () { setPinned(!S.pinned); });
    var emailChk = $('cmChEmail'), smsChk = $('cmChSms');   // no SMS chip on a BA's page
    emailChk.addEventListener('change', function () { S.email = this.checked; renderComposer(); });
    if (smsChk) smsChk.addEventListener('change', function () { S.sms = this.checked; renderComposer(); });
    function localInput(d) { var p = function (n) { return (n < 10 ? '0' : '') + n; }; return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes()); }
    expSel.addEventListener('change', function () {
        expAt.hidden = this.value !== 'custom';
        $('cmExpiryWrap').classList.toggle('is-set', !!this.value);
        if (!expAt.hidden) {
            expAt.min = localInput(new Date(Date.now() + 10 * 60 * 1000));
            if (!expAt.value) expAt.value = localInput(new Date(Date.now() + 8 * 864e5));
            expAt.focus();
        }
    });
    function expiryInfo() {
        var v = expSel.value;
        if (!v) return { ok: true, text: '' };
        if (v !== 'custom') return { ok: true, days: v, text: { 1: '24 hours', 3: '3 days', 7: '1 week', 30: '1 month' }[v] + ' from now' };
        var d = expAt.value ? new Date(expAt.value) : null;
        if (!d || isNaN(d)) return { ok: false, text: 'Pick a "Show until" date' };
        if (d.getTime() <= Date.now() + 5 * 60 * 1000) return { ok: false, text: '"Show until" must be later than now' };
        return { ok: true, at: expAt.value, text: jcFormat.dateTime(d) };
    }

    // ── SMS text (mirrors commsSmsText() in includes/comms_helpers.php) ──
    var SMS_MAP = { '—': '-', '–': '-', '‒': '-', '−': '-', '‘': "'", '’': "'", '‚': "'", '′': "'",
                    '“': '"', '”': '"', '„': '"', '″': '"', '…': '...', ' ': ' ', '•': '-', '·': '-', '₱': 'PHP ' };
    var SMS_NOT_GSM = /[^\n\r @£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ!"#¤%&'()*+,\-.\/0-9:;<=>?¡A-ZÄÖÑÜ§¿a-zäöñüà^{}\\\[~\]|€]/g;
    function smsNormalize(s) {
        s = s.replace(/[—–‒−‘’‚′“”„″… •·₱]/g, function (c) { return SMS_MAP[c]; });
        return s.replace(SMS_NOT_GSM, '').replace(/\s+/g, ' ').trim();
    }
    function smsLen(s) { return Array.from(s).length + (s.match(/[\^{}\\\[~\]|€]/g) || []).length; }
    function smsText(title, body, prio) {
        var full = smsNormalize((prio === 'Urgent' ? 'URGENT: ' : '') + title + ': ' + body);
        if (smsLen(full) <= 160) return full;
        var room = 160 - smsLen(CFG.smsSuffix) - 3, cut = '';
        Array.from(full).some(function (ch) { if (smsLen(cut + ch) > room) return true; cut += ch; return false; });
        return cut.replace(/\s+$/, '') + '...' + CFG.smsSuffix;
    }
    function smsSegments(s) { var n = smsLen(s); return n <= 160 ? 1 : Math.ceil(n / 153); }

    // ── Composer state → screen ────────────────────────────────────
    function renderComposer() {
        var p = S.preview && !S.preview.error ? S.preview : null;
        var empty = (S.audience === 'people' && !S.picked.size) || (S.audience === 'branch' && !S.branch);
        var cnt = $('cmToCount');
        cnt.classList.toggle('is-bad', !!(S.preview && S.preview.error) || !!(p && !p.count));
        cnt.innerHTML = empty ? '' : (S.previewing || !S.preview) ? 'Counting…'
            : S.preview.error ? esc(S.preview.error) : '<strong>' + num(p.count) + '</strong> ' + (p.count === 1 ? 'person' : 'people');

        var roles = $('cmAudRoles');
        if (p && p.count) {
            roles.innerHTML = Object.keys(ROLES_PL).filter(function (k) { return p.by_role[k]; }).map(function (k) {
                return '<i class="cm-r-' + k + '" aria-hidden="true"></i>' + esc(ROLES_PL[k]) + ' ' + num(p.by_role[k]);
            }).join('');
        } else roles.innerHTML = '';

        $('cmChAppN').textContent = p ? num(p.count) : '';
        if (CFG.emailOn) $('cmChEmailN').textContent = S.email && p ? num(p.email) : '';
        var sms = null;
        if (CFG.smsOn) {
            if (S.sms) {
                var txt = smsText(titleEl.value.trim() || 'Title', bodyEl.value.trim() || 'Message', S.priority);
                sms = { text: txt, len: smsLen(txt), seg: smsSegments(txt), to: p ? p.sms : 0 };
                sms.credits = sms.to * sms.seg;
            }
            $('cmChSmsN').textContent = sms && p ? num(sms.to) : '';
        }
        S.sms_calc = sms;
        var cr = $('cmCredits'); cr.hidden = !(sms && p);
        if (sms && p) cr.textContent = '≈ ' + plural(sms.credits, 'credit');
        // Daily email budget (Gmail's ~500/day is shared with sign-up codes, approvals…)
        var left = CFG.emailAllow.left, en = $('cmEmailNote'), over = CFG.emailOn && S.email && p && p.email > left;
        en.hidden = !over;
        if (over) en.textContent = left ? 'Only ' + num(left) + ' emails left today' : 'No emails left today';

        sendBtn.disabled = S.sending;
        $('cmSendLabel').textContent = p && p.count ? 'Send to ' + num(p.count) : 'Send';
    }

    // ── Preview (real email from the server, in-app card, SMS bubble) ──
    var pvModal = ownModal('cmPreviewModal');
    function renderPreview() {
        qa('[data-pv]', pvModal).forEach(function (b) { b.setAttribute('aria-selected', b.getAttribute('data-pv') === S.pvMode ? 'true' : 'false'); });
        var stage = pvModal.querySelector('[data-pv-body]');
        var t = titleEl.value.trim() || 'Your title', b = bodyEl.value.trim() || 'Your message will appear here.';
        if (S.pvMode === 'email') {
            stage.innerHTML = (S.email && CFG.emailOn ? '' : '<p class="cm-pv-off">Email is off for this announcement.</p>') +
                '<div class="cm-pv-subj" data-pv-subj>Loading…</div><iframe class="cm-pv-frame" title="Email preview" sandbox="allow-same-origin"></iframe>';
            var seq = ++S.pvSeq, first = S.preview && S.preview.sample && S.preview.sample[0] ? S.preview.sample[0].split(' ')[0] : '';
            post({ action: 'email_preview', title: titleEl.value, message: bodyEl.value, priority: S.priority, first_name: first,
                   reuse_image: S.image ? '' : S.reuseImage, local_image: S.image ? '1' : '',
                   image_w: S.imageDims ? S.imageDims.w : '', image_h: S.imageDims ? S.imageDims.h : '' })
                .then(function (d) {
                    if (seq !== S.pvSeq || S.pvMode !== 'email') return;
                    if (!d.success) { stage.innerHTML = D.error(d.message); return; }
                    var html = S.image && S.imageSrc ? d.html.split('__CM_LOCAL_IMG__').join(S.imageSrc) : d.html;
                    stage.querySelector('[data-pv-subj]').innerHTML = 'Subject: <strong>' + esc(d.subject) + '</strong>';
                    var f = stage.querySelector('.cm-pv-frame');
                    f.onload = function () { try { f.style.height = Math.max(420, f.contentDocument.documentElement.scrollHeight + 4) + 'px'; } catch (e) {} };
                    f.srcdoc = html;
                })
                .catch(function (e) { if (e.message !== 'expired' && seq === S.pvSeq) stage.innerHTML = D.error('Could not load the email preview.'); });
        } else if (S.pvMode === 'sms') {
            var txt = smsText(t, b, S.priority), seg = smsSegments(txt);
            stage.innerHTML = (CFG.smsOn && S.sms ? '' : '<p class="cm-pv-off">SMS is ' + (CFG.smsOn ? 'off for this announcement' : 'turned off in Settings') + '.</p>') +
                '<div class="cm-pv-phone"><div class="cm-pv-bubble">' + esc(txt) + '</div><div class="cm-pv-meta">' + smsLen(txt) + ' characters · ' +
                (seg === 1 ? '1 SMS' : seg + ' SMS') + ' per person' + (txt.slice(-CFG.smsSuffix.length) === CFG.smsSuffix ? ' · shortened to fit' : '') + '</div></div>';
        } else {
            var prio = S.priority !== 'Normal' ? '<span class="jc-badge jc-badge--' + (S.priority === 'Urgent' ? 'danger' : 'warning') + '">' + esc(S.priority) + '</span>' : '';
            stage.innerHTML = '<div class="cm-pv-app"><span class="cm-pv-icon"><i class="fa-solid fa-bullhorn" aria-hidden="true"></i></span><div class="cm-pv-body">' +
                '<div class="cm-pv-top"><span class="cm-pv-title">' + esc(t) + '</span><span class="cm-pv-time">Just now</span></div>' + (prio ? '<div>' + prio + '</div>' : '') +
                '<div class="cm-pv-msg">' + esc(b) + '</div>' + (S.imageSrc ? '<img class="cm-pv-img" src="' + esc(S.imageSrc) + '" alt="">' : '') + '</div></div>';
        }
    }
    pvModal.addEventListener('click', function (e) { var b = e.target.closest('[data-pv]'); if (!b) return; S.pvMode = b.getAttribute('data-pv'); renderPreview(); });
    $('cmPreviewBtn').addEventListener('click', function () {
        renderPreview();
        bootstrap.Modal.getOrCreateInstance(pvModal).show();
    });

    // ── Draft (this tab only) ──────────────────────────────────────
    var DRAFT_KEY = 'cm-draft-' + CFG.role;
    function saveDraft() {
        if (S.restoring) return;
        var d = { title: titleEl.value, body: bodyEl.value, priority: S.priority, tpl: S.templateId };
        ssSet(DRAFT_KEY, d.title.trim() || d.body.trim() ? JSON.stringify(d) : null);
    }
    function restoreDraft() {
        var d = null; try { d = JSON.parse(ssGet(DRAFT_KEY) || 'null'); } catch (e) {}
        if (!d || !(String(d.title || '').trim() || String(d.body || '').trim())) return;
        S.restoring = true;
        titleEl.value = String(d.title || '').slice(0, CFG.titleMax);
        bodyEl.value = String(d.body || '').slice(0, CFG.bodyMax);
        setPriority(d.priority || 'Normal');
        S.templateId = d.tpl && TPL[d.tpl] ? d.tpl : null;
        S.restoring = false;
        $('cmDraftBanner').hidden = false;
    }
    root.querySelector('[data-cm-discard-draft]').addEventListener('click', function () { resetForm(); $('cmDraftBanner').hidden = true; });

    // ── Send ───────────────────────────────────────────────────────
    function problems() {
        var out = [], p = S.preview;
        if (S.audience === 'people' && !S.picked.size) out.push({ f: 'to', t: 'Choose at least one person to send to.' });
        else if (S.audience === 'branch' && !S.branch) out.push({ f: 'to', t: 'Choose which branch should get it.' });
        else if (S.previewing || !p) out.push({ f: 'wait', t: 'Still counting recipients — one moment.' });
        else if (p.error) out.push({ f: 'to', t: p.error });
        else if (!p.count) out.push({ f: 'to', t: 'No one matches this audience.' });
        if (!titleEl.value.trim()) out.push({ f: 'title', t: 'Add a title.' });
        if (!bodyEl.value.trim()) out.push({ f: 'body', t: 'Write a message.' });
        var ex = expiryInfo(); if (!ex.ok) out.push({ f: 'expiry', t: ex.text + '.' });
        return out;
    }
    function channelsText(p) {
        var parts = ['In-app to ' + num(p.count)];
        if (S.email && CFG.emailOn) parts.push('email to ' + num(p.email));
        if (S.sms && CFG.smsOn) parts.push('SMS to ' + num(p.sms));
        return parts.join(', ');
    }
    function send() {
        if (S.sending) return;
        var bad = problems();
        $('cmTo').classList.toggle('is-invalid', bad.some(function (x) { return x.f === 'to'; }));
        $('cmTitleLine').classList.toggle('is-invalid', bad.some(function (x) { return x.f === 'title'; }));
        $('cmEditor').classList.toggle('is-invalid', bad.some(function (x) { return x.f === 'body'; }));
        if (bad.length) {
            var first = bad[0];
            jcToast(first.t, first.f === 'wait' ? 'info' : 'warning');
            if (first.f === 'to') openAudience(true);
            else if (first.f === 'title') titleEl.focus();
            else if (first.f === 'body') bodyEl.focus();
            else if (first.f === 'expiry') (expAt.hidden ? expSel : expAt).focus();
            return;
        }
        var p = S.preview, b = blanks(), ex = expiryInfo(), sms = S.sms_calc;
        var rows = [['To', p.label + ' (' + plural(p.count, 'person', 'people') + ')'], ['By', channelsText(p)], ['Title', titleEl.value.trim()]];
        if (S.priority !== 'Normal') rows.push(['Priority', S.priority]);
        if (ex.text) rows.push(['Shows', 'Until ' + ex.text]);
        var html = '<dl class="cm-confirm">' + rows.map(function (r) { return '<div><dt>' + esc(r[0]) + '</dt><dd>' + esc(r[1]) + '</dd></div>'; }).join('') + '</dl>';
        if (sms) html += '<p class="cm-confirm-warn"><i class="fa-solid fa-coins" aria-hidden="true"></i><span>This uses about ' + esc(plural(sms.credits, 'SMS credit')) + '.</span></p>';
        if (S.email && CFG.emailOn && p.email > CFG.emailAllow.left) {
            var left = CFG.emailAllow.left;
            html += '<p class="cm-confirm-warn"><i class="fa-solid fa-envelope" aria-hidden="true"></i><span>' +
                esc(left ? 'Only ' + num(left) + ' of the ' + num(p.email) + ' emails can go today. ' : 'No emails can go today. ') +
                'Everyone still gets it in the app now; the remaining emails wait in History, and you press Resume once the daily limit frees up.</span></p>';
        }
        if (b.length) html += '<p class="cm-confirm-warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><span>The message still has template blanks: ' + esc(b.join(', ')) + '.</span></p>';
        if (Date.now() - S.lastSent < 5 * 60 * 1000 && S.lastSentTitle === titleEl.value.trim()) {
            html += '<p class="cm-confirm-warn"><i class="fa-solid fa-clone" aria-hidden="true"></i><span>You sent an announcement with this title a few minutes ago.</span></p>';
        }
        jcConfirm({
            title: b.length ? 'Send with blanks left?' : 'Send this announcement?', html: html,
            confirmText: b.length ? 'Send anyway' : 'Send now', cancelText: 'Keep editing', variant: b.length ? 'warning' : 'info', icon: 'fa-paper-plane'
        }).then(function (ok) { if (ok) doSend(); });
    }
    function doSend() {
        S.sending = true; renderComposer();
        jcBtnLoading(sendBtn, true);
        var fd = new FormData(), ex = expiryInfo();
        var params = audienceParams({
            action: 'send_announcement', title: titleEl.value.trim(), message: bodyEl.value.trim(), priority: S.priority,
            is_pinned: S.pinned ? '1' : '0', channel_email: S.email && CFG.emailOn ? '1' : '0', channel_sms: S.sms && CFG.smsOn ? '1' : '0',
            expires_in: ex.days || '', expires_at: ex.at || '', send_token: S.token, reuse_image: S.image ? '' : S.reuseImage,
            template_id: S.templateId || ''
        });
        Object.keys(params).forEach(function (k) { fd.append(k, params[k] == null ? '' : params[k]); });
        if (S.image) fd.append('image', S.image);
        post(fd)
            .then(function (d) {
                if (!d.success) { jcAlert({ title: 'Not sent', text: d.message || 'Please check the form and try again.', variant: 'warning' }); return; }
                onSent(d);
            })
            .catch(netErr)
            .then(function () { S.sending = false; jcBtnLoading(sendBtn, false); renderComposer(); });
    }
    function onSent(d) {
        S.lastSent = Date.now(); S.lastSentTitle = d.title; S.lastSentId = d.announcement_id;
        if (d.template_id && !d.duplicate) {   // feeds "Frequently used" right away
            TP.prefs.uses[d.template_id] = uses(d.template_id) + 1;
            TP.prefs.last[d.template_id] = new Date().toISOString().slice(0, 19).replace('T', ' ');
        }
        jcToast(d.message, 'success');
        $('cmSentTitle').textContent = '"' + d.title + '" was sent to ' + plural(d.recipients, 'person', 'people') + '.';
        $('cmSentText').textContent = d.label + (d.queued.email || d.queued.sms ? ' · ' + (d.queued.sms ? 'emails and texts are' : 'emails are') + ' going out in the background.' : '');
        $('cmSentBanner').hidden = false;
        $('cmDraftBanner').hidden = true;
        S.historyStale = true;
        if (d.queued.email || d.queued.sms) runDelivery(d.announcement_id, d.title);
        resetForm();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }
    sendBtn.addEventListener('click', send);
    root.querySelector('[data-cm-view-sent]').addEventListener('click', function () {
        loadContent(CFG.self + '?tab=history' + (S.lastSentId ? '&open=' + S.lastSentId : ''), CFG.title);
    });
    root.querySelector('[data-cm-dismiss-banner]').addEventListener('click', function () { $('cmSentBanner').hidden = true; });

    function resetForm() {
        S.restoring = true;
        S.audience = AUD_DEFAULT; S.mStatus = ''; S.mBranch = ''; S.sRole = 'all'; S.sBranch = ''; S.branch = BA ? String(CFG.scope) : '';
        S.picked.clear(); P.showAllChips = false; S.templateId = null;
        titleEl.value = ''; bodyEl.value = '';
        clearImage();
        setPriority('Normal');
        setPinned(false);
        S.email = !!CFG.emailOn; emailChk.checked = S.email;
        S.sms = false; if (smsChk) smsChk.checked = false;
        expSel.value = ''; expAt.value = ''; expAt.hidden = true; $('cmExpiryWrap').classList.remove('is-set');
        $('cmTplNote').hidden = true;
        openAudience(false);
        ['cmTo', 'cmTitleLine', 'cmEditor'].forEach(function (id) { $(id).classList.remove('is-invalid'); });
        S.token = uuid();
        S.restoring = false;
        ssSet(DRAFT_KEY, null);
        syncAudienceUI(); if (P.loaded) renderPickList(); onTextInput(); schedulePreview();
    }
    $('cmClear').addEventListener('click', function () {
        var dirty = titleEl.value.trim() || bodyEl.value.trim() || S.picked.size || S.image;
        if (!dirty) { resetForm(); return; }
        jcConfirm({ title: 'Clear the form?', text: 'Your title, message, photo and chosen audience will be removed.', confirmText: 'Clear', variant: 'warning', icon: 'fa-eraser' })
            .then(function (ok) { if (ok) { resetForm(); jcToast('Form cleared.', 'info'); } });
    });

    // ════════════════════════════════════════════════════════════════
    // DELIVERY — email/SMS in resumable chunks (outlives page changes)
    // ════════════════════════════════════════════════════════════════
    var DL = window.cmDelivery = window.cmDelivery || { jobs: {} };
    var DOCK_CSS = '.cm-dock{position:fixed;left:16px;bottom:16px;z-index:1080;display:flex;flex-direction:column;gap:8px;width:330px;max-width:calc(100vw - 32px);font-family:var(--jc-font)}' +
        '@media(min-width:992px){.cm-dock{left:calc(var(--jc-sb-w,272px) + 16px)}}' +
        '.cm-dock-item{display:flex;gap:12px;align-items:flex-start;padding:12px 14px;background:var(--jc-surface);color:var(--jc-text);border:1px solid var(--jc-border);border-radius:var(--jc-radius,12px);box-shadow:var(--jc-shadow-float)}' +
        '.cm-dock-ic{width:28px;height:28px;border-radius:50%;flex-shrink:0;display:inline-flex;align-items:center;justify-content:center;background:var(--jc-surface-2);color:var(--jc-muted);font-size:12px}' +
        '.cm-dock-item.is-done .cm-dock-ic{background:var(--jc-success-tint);color:var(--jc-success-text)}' +
        '.cm-dock-item.is-paused .cm-dock-ic{background:var(--jc-warning-tint);color:var(--jc-warning-text)}' +
        '.cm-dock-b{flex:1;min-width:0}.cm-dock-t{font-size:var(--jc-fs-sm);font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
        '.cm-dock-s{font-size:var(--jc-fs-xs);color:var(--jc-muted);margin-top:2px}' +
        '.cm-dock-bar{height:4px;border-radius:999px;background:var(--jc-surface-2);overflow:hidden;margin-top:8px}.cm-dock-bar>span{display:block;height:100%;background:var(--jc-brand);transition:width .3s ease}' +
        '.cm-dock-item.is-done .cm-dock-bar>span{background:var(--jc-success)}' +
        '.cm-dock-x{border:0;background:transparent;color:var(--jc-muted);font:500 var(--jc-fs-xs)/1 var(--jc-font);padding:6px 8px;border-radius:6px;cursor:pointer;flex-shrink:0}' +
        '.cm-dock-x:hover{background:var(--jc-surface-2);color:var(--jc-text)}' +
        '@media(max-width:575.98px){.cm-dock{left:8px;right:8px;bottom:8px;width:auto}}';
    function dock() {
        var d = document.getElementById('cmDock');
        if (!d) {
            if (!document.getElementById('cmDockStyle')) { var s = document.createElement('style'); s.id = 'cmDockStyle'; s.textContent = DOCK_CSS; document.head.appendChild(s); }
            d = document.createElement('div'); d.id = 'cmDock'; d.className = 'cm-dock'; d.setAttribute('aria-live', 'polite');
            document.body.appendChild(d);
            d.addEventListener('click', function (e) {
                var b = e.target.closest('[data-dock]'); if (!b) return;
                var id = b.getAttribute('data-id'), job = DL.jobs[id];
                if (b.getAttribute('data-dock') === 'pause' && job) job.stop = true;
                else if (b.getAttribute('data-dock') === 'resume' && job) runDelivery(job.id, job.title);
                else if (b.getAttribute('data-dock') === 'close') { delete DL.jobs[id]; var it = d.querySelector('[data-job="' + id + '"]'); if (it) it.remove(); }
            });
        }
        return d;
    }
    function tally(c) {
        var t = { total: 0, done: 0, sent: 0, failed: 0, queued: 0 };
        ['Email', 'SMS'].forEach(function (k) {
            var x = c && c[k]; if (!x) return;
            t.total += x.queued + x.sending + x.sent + x.failed; t.done += x.sent + x.failed;
            t.sent += x.sent; t.failed += x.failed; t.queued += x.queued;
        });
        return t;
    }
    function dockRender(job) {
        var d = dock(), it = d.querySelector('[data-job="' + job.id + '"]');
        if (!it) { it = document.createElement('div'); it.setAttribute('data-job', job.id); d.appendChild(it); }
        var t = tally(job.counts), pct = t.total ? Math.round(t.done / t.total * 100) : 0;
        var state = job.state || 'running', sub, icon, btn;
        if (state === 'done') {
            icon = 'fa-check'; sub = 'Done — ' + num(t.sent) + ' sent' + (t.failed ? ', ' + num(t.failed) + ' failed (retry in History)' : '');
            btn = '<button type="button" class="cm-dock-x" data-dock="close" data-id="' + job.id + '" aria-label="Close">✕</button>';
        } else if (state === 'paused') {
            icon = 'fa-pause'; sub = (job.msg ? job.msg + ' · ' : 'Paused · ') + num(t.queued) + ' left';
            btn = '<button type="button" class="cm-dock-x" data-dock="resume" data-id="' + job.id + '">Resume</button>';
        } else {
            icon = null; sub = job.counts ? 'Sending ' + num(t.done) + ' of ' + num(t.total) + (t.failed ? ' · ' + num(t.failed) + ' failed' : '') : 'Starting…';
            btn = '<button type="button" class="cm-dock-x" data-dock="pause" data-id="' + job.id + '">Pause</button>';
        }
        it.className = 'cm-dock-item is-' + state;
        it.innerHTML = '<span class="cm-dock-ic">' + (icon ? '<i class="fa-solid ' + icon + '" aria-hidden="true"></i>' : '<span class="jc-spinner" aria-hidden="true"></span>') + '</span>' +
            '<div class="cm-dock-b"><div class="cm-dock-t">' + esc((CFG.smsOn ? 'Emails & texts: ' : 'Emails: ') + job.title) + '</div><div class="cm-dock-s">' + esc(sub) + '</div>' +
            '<div class="cm-dock-bar"><span style="width:' + (state === 'done' ? 100 : pct) + '%"></span></div></div>' + btn;
    }
    function runDelivery(id, title) {
        id = Number(id);
        var job = DL.jobs[id];
        if (job && job.running) return;
        job = DL.jobs[id] = { id: id, title: title || (job && job.title) || 'Announcement', running: true, stop: false, fails: 0, counts: job && job.counts, state: 'running', self: CFG.self };
        if (!DL.unloadHooked) {
            DL.unloadHooked = true;
            window.addEventListener('beforeunload', function (e) {
                var busy = Object.keys(DL.jobs).some(function (k) { return DL.jobs[k].running; });
                if (busy) { e.preventDefault(); e.returnValue = ''; }
            });
        }
        dockRender(job); paintRow(id);
        (function step() {
            if (job.stop) { job.running = false; job.state = 'paused'; job.msg = ''; dockRender(job); paintRow(id); return; }
            postTo(job.self, { action: 'deliver', announcement_id: id })
                .then(function (d) {
                    if (!d.success) { job.running = false; job.state = 'paused'; job.msg = d.message; dockRender(job); paintRow(id); return; }
                    job.fails = 0; job.counts = d.counts;
                    if (typeof d.email_left === 'number') CFG.emailAllow.left = d.email_left;
                    var smsLeft = d.counts.SMS ? d.counts.SMS.queued : 0;
                    if (d.paused && !smsLeft) {
                        // Daily email limit: the rest stay queued (not failed) — Resume later from History
                        var when = d.paused.resume_at ? jcFormat.dateTime(d.paused.resume_at) : '';
                        job.running = false; job.state = 'paused';
                        job.msg = d.paused.reason === 'gmail' ? "Gmail's daily limit reached" : 'Daily email limit reached';
                        dockRender(job); paintRow(id);
                        jcToast('"' + job.title + '": ' + num(d.counts.Email ? d.counts.Email.queued : 0) + ' emails are waiting for the daily limit to free up' +
                                (when ? ' (after ' + when + ')' : '') + '. Resume them from History.', 'info');
                        return;
                    }
                    dockRender(job); paintRow(id);
                    if (tally(d.counts).queued > 0) { step(); return; }
                    job.running = false; job.state = 'done'; dockRender(job); paintRow(id);
                    var t = tally(d.counts);
                    jcToast('"' + job.title + '": ' + num(t.sent) + ' sent' + (t.failed ? ', ' + num(t.failed) + ' failed' : '') + '.', t.failed ? 'warning' : 'success');
                    setTimeout(function () { if (DL.jobs[id] && DL.jobs[id].state === 'done') { delete DL.jobs[id]; var it = document.querySelector('#cmDock [data-job="' + id + '"]'); if (it) it.remove(); } }, 10000);
                })
                .catch(function (e) {
                    if (e && e.message === 'expired') { job.running = false; return; }
                    if (++job.fails <= 3) { setTimeout(step, 2000 * job.fails); return; }
                    job.running = false; job.state = 'paused'; job.msg = 'Connection lost'; dockRender(job); paintRow(id);
                });
        })();
    }

    // History delivery cell (one renderer for page load and live updates)
    function delivHtml(id, channels, c, legacy) {
        var job = DL.jobs[id], out = ['<span class="cm-dv" title="In-app"><i class="fa-solid fa-bell" aria-hidden="true"></i></span>'];
        ['Email', 'SMS'].forEach(function (k) {
            var x = c && c[k], ic = k === 'Email' ? 'fa-envelope' : 'fa-comment-sms';
            if (x) {
                var left = x.queued + x.sending;
                if (job && job.running && left) out.push('<span class="cm-dv is-wait"><span class="jc-spinner" aria-hidden="true"></span>' + num(x.sent + x.failed) + '/' + num(x.queued + x.sending + x.sent + x.failed) + '</span>');
                else {
                    out.push('<span class="cm-dv' + (x.sent ? ' is-ok' : '') + '" title="' + k + ' sent"><i class="fa-solid ' + ic + '" aria-hidden="true"></i>' + num(x.sent) + '</span>');
                    if (x.queued) out.push('<span class="cm-dv is-wait">' + num(x.queued) + ' waiting <button type="button" class="cm-dv-btn" data-cm-act="resume" data-id="' + id + '">Resume</button></span>');
                }
                if (x.failed && !(job && job.running)) out.push('<span class="cm-dv is-bad">' + num(x.failed) + ' failed <button type="button" class="cm-dv-btn" data-cm-act="retry" data-id="' + id + '">Retry</button></span>');
            } else if (legacy && legacy[k]) {
                out.push('<span class="cm-dv is-ok" title="' + k + ' sent"><i class="fa-solid ' + ic + '" aria-hidden="true"></i>' + num(legacy[k]) + '</span>');
            } else if (channels.indexOf(k) > -1) {
                out.push('<span class="cm-dv" title="No ' + k + ' was sent"><i class="fa-solid ' + ic + '" aria-hidden="true"></i>0</span>');
            }
        });
        return out.join('');
    }
    function paintRow(id, counts) {
        var el = document.querySelector('[data-cm-deliv="' + id + '"]'); if (!el) return;
        var c; try { c = counts || (DL.jobs[id] && DL.jobs[id].counts) || JSON.parse(el.getAttribute('data-counts') || '{}'); } catch (e) { c = {}; }
        if (counts || (DL.jobs[id] && DL.jobs[id].counts)) el.setAttribute('data-counts', JSON.stringify(c));
        var legacy; try { legacy = JSON.parse(el.getAttribute('data-legacy') || '{}'); } catch (e) { legacy = {}; }
        el.innerHTML = delivHtml(id, (el.getAttribute('data-channels') || '').split(','), c, legacy);
        var tr = el.closest('tr');
        if (tr) { var t = tally(c); tr.setAttribute('data-attention', t.queued + t.failed > 0 ? 'yes' : 'no'); }
    }
    qa('[data-cm-deliv]').forEach(function (el) { paintRow(Number(el.getAttribute('data-cm-deliv'))); });

    // ════════════════════════════════════════════════════════════════
    // HISTORY — row actions + detail
    // ════════════════════════════════════════════════════════════════
    var modal = ownModal('cmDetailModal');
    function mq(id) { return modal.querySelector('#' + id); }
    var DT = { item: null, filter: 'all', q: '', limit: 100 };
    function prioBadge(p) { return p === 'Urgent' || p === 'Important' ? '<span class="jc-badge jc-badge--' + (p === 'Urgent' ? 'danger' : 'warning') + '">' + esc(p) + '</span>' : ''; }
    function openDetail(id) {
        mq('cmDetailTitle').textContent = 'Announcement';
        mq('cmDetailBody').innerHTML = D.loading('Loading…');
        mq('cmDetailFoot').innerHTML = '';
        DT.item = null; DT.filter = 'all'; DT.q = ''; DT.limit = 100;
        bootstrap.Modal.getOrCreateInstance(modal).show();
        getJSON({ ajax: 'detail', id: id })
            .then(function (d) { if (!d.success) { mq('cmDetailBody').innerHTML = D.error(d.message); return; } DT.item = d.item; renderDetail(); })
            .catch(function (e) { if (e.message !== 'expired') mq('cmDetailBody').innerHTML = D.error('Could not load this announcement. Check your connection.'); });
    }
    function senderText(a) {
        if (a.mine) return 'You';
        return a.sent_by + (a.sender_role === 'brand_ambassador' ? ' (Club Admin)' : (a.sender_role === 'project_manager' && BA ? ' (Project Manager)' : ''));
    }
    function renderDetail() {
        var a = DT.item, pct = a.inbox ? Math.round(a.read / a.inbox * 100) : 0;
        mq('cmDetailTitle').textContent = a.title;
        var badges = prioBadge(a.priority) + (a.pinned ? '<span class="jc-badge jc-badge--neutral jc-badge--nodot"><i class="fa-solid fa-thumbtack" aria-hidden="true"></i> Pinned</span>' : '') +
            (a.expired ? '<span class="jc-badge jc-badge--neutral jc-badge--nodot">Ended</span>' : '');
        var metrics = [{ value: num(a.recipient_count), label: BA && !a.manage ? 'Recipients at your branch' : 'Recipients' },
                       { value: a.inbox ? pct + '%' : '—', label: 'Read (' + num(a.read) + ' of ' + num(a.inbox) + ')' }];
        if (a.manage) ['Email', 'SMS'].forEach(function (k) {
            var x = a.deliv[k], sent = x ? x.sent : a.legacy[k];
            if (x || a.legacy[k] || a.channels.indexOf(k) > -1) metrics.push({ value: num(sent || 0), label: k === 'Email' ? 'Emails sent' : 'Texts sent' });
        });
        var html = (badges ? '<div class="jc-chips cm-dt-badges">' + badges + '</div>' : '') + '<div class="cm-dt-metrics">' + D.metrics(metrics) + '</div>' +
            D.section('Message', 'fa-message', (a.image ? '<img class="jc-preview-img" src="' + esc(a.image) + '" alt="" style="margin-bottom:12px">' : '') + '<div class="jc-prewrap">' + esc(a.body) + '</div>') +
            D.section('Details', 'fa-circle-info', D.grid([
                { label: 'Audience', value: a.audience, wrap: true },
                { label: 'Sent by', value: senderText(a) },
                { label: 'Sent', value: jcFormat.dateTime(a.created) },
                { label: 'Show until', value: a.expires ? jcFormat.dateTime(a.expires) + (a.expired ? ' (ended)' : '') : 'No end date' },
                { label: 'Channels', value: a.channels.map(function (c) { return c === 'In-App' ? 'In-app' : c; }).join(', ') },
                { label: 'Priority', value: a.priority }
            ]));
        var dv = '';
        if (a.manage) ['Email', 'SMS'].forEach(function (k) {
            var x = a.deliv[k]; if (!x) return;
            var busy = DL.jobs[a.id] && DL.jobs[a.id].running;
            dv += '<div class="cm-dvr"><span class="cm-dvr-name"><i class="fa-solid ' + (k === 'Email' ? 'fa-envelope' : 'fa-comment-sms') + '" aria-hidden="true"></i>' + k + '</span>' +
                '<span class="cm-dvr-stats"><span>' + num(x.sent) + ' sent</span>' + (x.queued + x.sending ? '<span>' + num(x.queued + x.sending) + ' waiting</span>' : '') +
                (x.failed ? '<span class="cm-dv is-bad">' + num(x.failed) + ' failed</span>' : '') + '</span>' +
                (busy ? '<span class="cm-dv is-wait"><span class="jc-spinner" aria-hidden="true"></span>Sending…</span>'
                      : (x.queued ? '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-dt="resume">Resume</button>' : '') +
                        (x.failed ? '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-dt="retry">Retry failed</button>' : '')) + '</div>';
        });
        if (dv) {
            if (a.failures.length) dv += '<ul class="cm-fail-list">' + a.failures.map(function (f) { return '<li>' + esc(f.name) + ' (' + esc(f.channel) + '): ' + esc(f.error) + '</li>'; }).join('') + '</ul>';
            html += D.section(CFG.smsOn ? 'Email & SMS delivery' : 'Email delivery', 'fa-paper-plane', dv);
        }
        html += D.section(BA && !a.manage ? 'Recipients at your branch' : 'Recipients', 'fa-users',
            '<div class="cm-rc-tools"><label class="jc-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" data-dt-q placeholder="Search recipients" aria-label="Search recipients" value="' + esc(DT.q) + '"></label>' +
            '<div class="jc-pills" role="group" aria-label="Show">' + ['all', 'read', 'unread'].map(function (f) {
                return '<button type="button" class="jc-pill" data-dt-f="' + f + '" aria-pressed="' + (DT.filter === f) + '">' + { all: 'All', read: 'Read', unread: 'Not read yet' }[f] + '</button>';
            }).join('') + '</div></div><div class="cm-rc-list" data-dt-list></div>');
        mq('cmDetailBody').innerHTML = html;
        renderRecipients();
        mq('cmDetailFoot').innerHTML = (a.manage ? '<div><button type="button" class="jc-btn jc-btn--danger" data-dt="delete"><i class="fa-solid fa-trash-can" aria-hidden="true"></i>Delete</button></div>' : '<div></div>') +
            '<div>' + (a.manage ? '<button type="button" class="jc-btn jc-btn--secondary" data-dt="pin"><i class="fa-solid fa-thumbtack" aria-hidden="true"></i>' + (a.pinned ? 'Unpin' : 'Pin to top') + '</button>' : '') +
            '<button type="button" class="jc-btn jc-btn--primary" data-dt="duplicate"><i class="fa-solid fa-copy" aria-hidden="true"></i>Duplicate</button></div>';
    }
    function renderRecipients() {
        var a = DT.item, q = DT.q.toLowerCase(), list = modal.querySelector('[data-dt-list]'); if (!list) return;
        var rows = a.recipients.filter(function (r) {
            return (DT.filter === 'all' || (DT.filter === 'read') === r.read) && (!q || r.name.toLowerCase().indexOf(q) > -1);
        });
        if (!a.recipients.length) { list.innerHTML = '<div class="jc-empty jc-empty--compact"><i class="fa-solid fa-inbox" aria-hidden="true"></i><p class="jc-empty-title">No in-app copies left</p><p class="jc-empty-text">Recipients may have deleted it from their inbox.</p></div>'; return; }
        if (!rows.length) { list.innerHTML = '<div class="jc-empty jc-empty--compact"><p class="jc-empty-text">No one matches.</p></div>'; return; }
        list.innerHTML = rows.slice(0, DT.limit).map(function (r) {
            return '<div class="cm-rc"><span class="cm-avatar" aria-hidden="true">' + esc(initials(r.name)) + '</span><span class="cm-rc-name">' + esc(r.name) +
                ' <span class="cm-rc-sub">· ' + esc(ROLE[r.role] || r.role) + (r.branch && !BA ? ' · ' + esc(r.branch) : '') + '</span></span>' +
                (r.read ? '<span class="jc-badge jc-badge--success" title="' + esc(r.read_at ? 'Read ' + jcFormat.dateTime(r.read_at) : 'Read') + '">Read</span>' : '<span class="jc-badge jc-badge--neutral">Not yet</span>') + '</div>';
        }).join('') + (rows.length > DT.limit ? '<button type="button" class="cm-picker-more" data-dt="more">Show all ' + num(rows.length) + '</button>' : '');
    }
    var dtTimer = null;
    modal.addEventListener('input', function (e) { if (!e.target.matches('[data-dt-q]')) return; clearTimeout(dtTimer); var v = e.target.value; dtTimer = setTimeout(function () { DT.q = v.trim(); DT.limit = 100; renderRecipients(); }, 200); });
    modal.addEventListener('click', function (e) {
        var f = e.target.closest('[data-dt-f]');
        if (f) { DT.filter = f.getAttribute('data-dt-f'); DT.limit = 100; qa('[data-dt-f]', modal).forEach(function (b) { b.setAttribute('aria-pressed', b === f ? 'true' : 'false'); }); renderRecipients(); return; }
        var b = e.target.closest('[data-dt]'); if (!b || !DT.item) return;
        var act = b.getAttribute('data-dt'), id = DT.item.id;
        if (act === 'more') { DT.limit = 1e9; renderRecipients(); }
        else if (act === 'duplicate') { duplicate(DT.item); }
        else rowAction(act, id, b);
    });

    function rowAction(act, id, btn) {
        if (act === 'view') { openDetail(id); return; }
        if (act === 'duplicate') {
            getJSON({ ajax: 'detail', id: id }).then(function (d) { if (d.success) duplicate(d.item); else jcToast(d.message, 'error'); }).catch(netErr);
            return;
        }
        if (act === 'resume') { var tr = document.querySelector('[data-cm-row="' + id + '"] .cm-hist-name span'); runDelivery(id, DT.item && DT.item.id === id ? DT.item.title : (tr ? tr.textContent : '')); refreshDetail(id); return; }
        if (act === 'retry') {
            post({ action: 'retry_failed', announcement_id: id }).then(function (d) {
                if (!d.success) { jcToast(d.message, 'error'); return; }
                if (!d.requeued) { jcToast('Nothing to retry.', 'info'); return; }
                var tr = document.querySelector('[data-cm-row="' + id + '"] .cm-hist-name span');
                runDelivery(id, DT.item && DT.item.id === id ? DT.item.title : (tr ? tr.textContent : ''));
                refreshDetail(id);
            }).catch(netErr);
            return;
        }
        if (act === 'pin') {
            post({ action: 'toggle_pin', announcement_id: id }).then(function (d) {
                if (!d.success) { jcToast(d.message, 'error'); return; }
                var row = document.querySelector('[data-cm-row="' + id + '"]');
                if (row) {
                    var ic = row.querySelector('[data-cm-pin-icon]'); if (ic) ic.hidden = !d.pinned;
                    var mi = row.querySelector('[data-cm-act="pin"]'); if (mi) mi.lastChild.textContent = d.pinned ? 'Unpin' : 'Pin to top';
                }
                if (DT.item && DT.item.id === id) { DT.item.pinned = d.pinned; renderDetail(); }
                jcToast(d.pinned ? 'Pinned to the top.' : 'Unpinned.', 'success');
            }).catch(netErr);
            return;
        }
        if (act === 'delete') {
            var item = DT.item && DT.item.id === id ? DT.item : null;
            jcConfirm({
                title: 'Delete this announcement?', variant: 'danger', confirmText: 'Delete', icon: 'fa-trash-can',
                text: 'It will be removed from everyone\'s inbox' + (item ? ' (' + plural(item.inbox, 'person', 'people') + ')' : '') + ' and any unsent emails' + (CFG.smsOn ? ' or texts are' : ' are') + ' cancelled. Emails' + (CFG.smsOn ? ' and texts' : '') + ' already sent can\'t be recalled.'
            }).then(function (ok) {
                if (!ok) return;
                post({ action: 'delete_announcement', announcement_id: id }).then(function (d) {
                    if (!d.success) { jcToast(d.message, 'error'); return; }
                    if (DL.jobs[id]) { DL.jobs[id].stop = true; delete DL.jobs[id]; var it = document.querySelector('#cmDock [data-job="' + id + '"]'); if (it) it.remove(); }
                    var row = document.querySelector('[data-cm-row="' + id + '"]');
                    if (row) {
                        row.remove(); jcTableRefresh('cmHistTable');
                        var hc = root.querySelector('[data-cm-tab="history"] .jc-tabbar-count');
                        if (hc) hc.textContent = num(Math.max(0, (parseInt(hc.textContent.replace(/,/g, ''), 10) || 1) - 1));
                    }
                    if (modal.classList.contains('show')) bootstrap.Modal.getOrCreateInstance(modal).hide();
                    jcToast('Announcement deleted.', 'success');
                }).catch(netErr);
            });
        }
    }
    function refreshDetail(id) {
        if (!DT.item || DT.item.id !== id || !modal.classList.contains('show')) return;
        getJSON({ ajax: 'detail', id: id }).then(function (d) { if (d.success) { DT.item = d.item; renderDetail(); } }).catch(function () {});
    }
    var histTable = $('cmHistTable');
    if (histTable) histTable.addEventListener('click', function (e) {
        var b = e.target.closest('[data-cm-act]');
        if (b) { e.preventDefault(); rowAction(b.getAttribute('data-cm-act'), Number(b.getAttribute('data-id')), b); return; }
        if (e.target.closest('.jc-menu, button, a, input')) return;
        var tr = e.target.closest('tr[data-cm-row]'); if (tr) openDetail(Number(tr.getAttribute('data-cm-row')));
    });

    function duplicate(a) {
        var go = function () {
            if (modal.classList.contains('show')) bootstrap.Modal.getOrCreateInstance(modal).hide();
            resetForm();
            S.restoring = true;
            titleEl.value = a.title.slice(0, CFG.titleMax); bodyEl.value = a.body.slice(0, CFG.bodyMax);
            setPriority(a.priority);
            if (a.image_path) { S.reuseImage = a.image_path; S.reuseImageUrl = a.image; showImage(a.image); }
            var s = a.spec || { audience: AUD_DEFAULT };
            S.audience = BA && (s.audience === 'all' || s.audience === 'branch') ? 'branch' : s.audience;
            if (s.audience === 'members') { S.mStatus = s.member_status || ''; S.mBranch = BA ? '' : String(s.branch_id || ''); }
            if (s.audience === 'staff') { S.sRole = s.staff_role || 'all'; S.sBranch = BA ? '' : String(s.branch_id || ''); }
            if (S.audience === 'branch') S.branch = BA ? String(CFG.scope) : String(s.branch_id || '');
            if (s.audience === 'people') (s.people || []).slice(0, CFG.pickMax).forEach(function (p) { S.picked.set(p.id, p); });
            S.restoring = false;
            syncAudienceUI(); onTextInput(); schedulePreview();
            showTab('compose');
            window.scrollTo({ top: 0, behavior: 'smooth' });
            jcToast('Copied into Compose. Check it over, then send.', 'success');
        };
        if (titleEl.value.trim() || bodyEl.value.trim()) {
            jcConfirm({ title: 'Replace your draft?', text: 'Duplicating puts this announcement in Compose and replaces what you have written there.', confirmText: 'Replace', variant: 'warning', icon: 'fa-copy' })
                .then(function (ok) { if (ok) go(); });
        } else go();
    }

    // ════════════════════════════════════════════════════════════════
    // INBOX (PM)
    // ════════════════════════════════════════════════════════════════
    var IN = { items: CFG.inbox || [], filter: 'all', open: {} }, inList = $('cmInList');
    function agoLabel(at) {
        var t = new Date(String(at).replace(' ', 'T')), d = (Date.now() - t.getTime()) / 1000;
        if (isNaN(d)) return '';
        if (d < 60) return 'Just now';
        if (d < 3600) return Math.floor(d / 60) + 'm ago';
        if (d < 86400) return Math.floor(d / 3600) + 'h ago';
        if (d < 604800) return Math.floor(d / 86400) + 'd ago';
        return jcFormat.date(t);
    }
    function renderInbox() {
        if (!inList) return;
        var unread = IN.items.filter(function (i) { return i.unread; }).length;
        $('cmInAll').textContent = num(IN.items.length);
        $('cmInUnread').textContent = num(unread);
        $('cmInMarkAll').disabled = !unread;
        var badge = $('cmInboxBadge'); badge.hidden = !unread; badge.textContent = unread > 99 ? '99+' : unread;
        setAll('[data-cm-inf]', function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-cm-inf') === IN.filter ? 'true' : 'false'); });
        var list = IN.items.filter(function (i) { return IN.filter === 'all' || i.unread || IN.open[i.id]; });
        if (!list.length) {
            inList.innerHTML = IN.filter === 'unread'
                ? emptyHtml('fa-check-double', 'All caught up', 'You have no unread notifications.')
                : emptyHtml('fa-bell', 'No notifications yet', 'Announcements and alerts sent to you will appear here.');
            return;
        }
        inList.innerHTML = list.map(function (i) {
            var open = !!IN.open[i.id];
            var tags = (i.priority === 'Urgent' || i.priority === 'Important' ? prioBadge(i.priority) : '');
            var detail = open ? '<div class="cm-in-detail">' + (i.image ? '<img class="jc-preview-img" src="' + esc(i.image) + '" alt="">' : '') +
                '<div class="jc-prewrap">' + esc(i.message) + '</div>' +
                '<div class="cm-in-meta"><span>' + esc(i.label) + '</span>' + (i.sender ? '<span>From ' + esc(i.sender) + '</span>' : '') + '<span>' + esc(jcFormat.dateTime(i.at)) + '</span></div>' +
                '<div class="cm-in-actions">' + (i.link ? '<button type="button" class="jc-btn jc-btn--primary jc-btn--sm" data-in="go"><i class="fa-solid fa-arrow-right" aria-hidden="true"></i>Open ' + esc(i.link.title) + '</button>' : '') +
                '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-in="unread"><i class="fa-solid fa-envelope" aria-hidden="true"></i>Mark as unread</button>' +
                '<button type="button" class="jc-btn jc-btn--danger jc-btn--sm" data-in="delete"><i class="fa-solid fa-trash-can" aria-hidden="true"></i>Delete</button></div></div>' : '';
            return '<div class="cm-in' + (i.unread ? ' is-unread' : '') + (open ? ' is-open' : '') + '" data-in-id="' + i.id + '">' +
                '<button type="button" class="cm-in-main" data-in="toggle" aria-expanded="' + open + '">' + (i.unread ? '<span class="cm-in-dot" aria-label="Unread"></span>' : '') +
                '<span class="cm-in-icon"><i class="fa-solid ' + esc(i.icon) + '" aria-hidden="true"></i></span>' +
                '<span class="cm-in-text"><span class="cm-in-top"><span class="cm-in-subj">' + esc(i.subject) + '</span><span class="cm-in-time">' + esc(agoLabel(i.at)) + '</span></span>' +
                '<span class="cm-in-msg">' + esc(i.message) + '</span>' + (tags ? '<span class="cm-in-tags">' + tags + '</span>' : '') + '</span></button>' + detail + '</div>';
        }).join('');
    }
    function inboxApi(params) {
        return postTo('notifications_api.php', params).then(function (d) {
            if (!d.success) { jcToast(d.message || 'Could not update the notification.', 'error'); inboxSync(); }
            else if (typeof window.pmBellRefresh === 'function') window.pmBellRefresh();
            return d;
        }).catch(function (e) { netErr(e); inboxSync(); });
    }
    function inboxSync() {
        return getJSON({ ajax: 'inbox' }).then(function (d) { if (d.success) { IN.items = d.items; renderInbox(); } }).catch(function () {});
    }
    if (inList) {
        window.cmInboxSync = function () { if (document.getElementById('cmRoot') === root) inboxSync(); };
        inList.addEventListener('click', function (e) {
            var b = e.target.closest('[data-in]'); if (!b) return;
            var row = b.closest('[data-in-id]'), id = Number(row.getAttribute('data-in-id'));
            var item = IN.items.filter(function (i) { return i.id === id; })[0]; if (!item) return;
            var act = b.getAttribute('data-in');
            if (act === 'toggle') {
                IN.open[id] = !IN.open[id];
                if (IN.open[id] && item.unread) { item.unread = false; inboxApi({ action: 'mark_read', notification_id: id }); }
                renderInbox();
                var again = inList.querySelector('[data-in-id="' + id + '"] .cm-in-main'); if (again) again.focus();
            } else if (act === 'unread') {
                item.unread = true; IN.open[id] = false; renderInbox(); inboxApi({ action: 'mark_unread', notification_id: id });
            } else if (act === 'delete') {
                IN.items = IN.items.filter(function (i) { return i.id !== id; }); renderInbox();
                inboxApi({ action: 'delete', notification_id: id }).then(function (d) { if (d && d.success) jcToast('Notification deleted.', 'success'); });
            } else if (act === 'go' && item.link) {
                loadContent(item.link.page, item.link.title);
            }
        });
        $('cmInMarkAll').addEventListener('click', function () {
            IN.items.forEach(function (i) { i.unread = false; }); renderInbox();
            inboxApi({ action: 'mark_read', all: 1 }).then(function (d) { if (d && d.success) jcToast('All notifications marked as read.', 'success'); });
        });
        root.addEventListener('click', function (e) {
            var f = e.target.closest('[data-cm-inf]'); if (f) { IN.filter = f.getAttribute('data-cm-inf'); IN.open = {}; renderInbox(); }
        });
    }

    // ── Header actions / tabs ──────────────────────────────────────
    function focusCompose() { showTab('compose'); window.scrollTo({ top: 0, behavior: 'smooth' }); setTimeout(function () { titleEl.focus({ preventScroll: true }); }, 300); }
    root.addEventListener('click', function (e) {
        var t = e.target.closest('[data-cm-tab]');
        if (t) { showTab(t.getAttribute('data-cm-tab')); return; }
        if (e.target.closest('[data-cm-new]')) { focusCompose(); return; }
        var g = e.target.closest('[data-cm-goto]');
        if (g) {
            e.preventDefault();
            showTab('history');
            var sel = $('cmHistAttention');
            if (sel) { sel.value = 'yes'; sel.dispatchEvent(new Event('change', { bubbles: true })); }
        }
    });

    // ── Start ──────────────────────────────────────────────────────
    restoreDraft();
    setPriority(S.priority);
    syncAudienceUI();
    onTextInput();
    schedulePreview();
    renderInbox();
    if (CFG.focus && inList) { IN.open[CFG.focus] = true; renderInbox(); }
    showTab(CFG.tab);
    if (CFG.tab === 'inbox' && CFG.focus && inList) {
        var fr = inList.querySelector('[data-in-id="' + CFG.focus + '"]');
        if (fr) setTimeout(function () { fr.scrollIntoView({ block: 'center' }); var m = fr.querySelector('.cm-in-main'); if (m) m.focus({ preventScroll: true }); }, 50);
    }
    if (CFG.open) openDetail(CFG.open);
    if (CFG.compose && CFG.tab === 'compose') setTimeout(function () { titleEl.focus({ preventScroll: true }); }, 200);
    // Jobs started earlier in this session keep painting their rows
    Object.keys(DL.jobs).forEach(function (k) { paintRow(Number(k)); });
})();
</script>
<?php endif; ?>
