<?php
// ============================================
// MEMBER - Weekly Gym Sentiment API (RS-3)
// Place in: /JC/member/gym_sentiment.php
//
// Entirely SEPARATE system from trainer ratings:
// measures the member's weekly opinion of the GYM, not the trainer.
// One submission per member per calendar week (DB-enforced by
// UNIQUE(member_id, week_start) on gym_sentiment).
// Open to ALL members (not premium-gated).
// ============================================
ob_start();
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
ob_end_clean();

header('Content-Type: application/json');

if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        // fallback: instantiate if no singleton
        $session = new Session();
    } else {
        $session = null;
    }
}

if (!$session || !$session->isLoggedIn() || $session->getUserRole() !== 'member') {
    http_response_code(401); // session_guard.php sends the tab to login on 401
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit();
}

$db      = Database::getInstance();
$sess    = Session::getInstance();
$user_id = $sess->getUserId();

$member = $db->query("SELECT member_id, membership_status, membership_end_date FROM members WHERE user_id = :uid")
             ->bind(':uid', $user_id)->single();

if (!$member) {
    echo json_encode(['success' => false, 'message' => 'Member not found']);
    exit();
}
$member_id = $member['member_id'];

// Locked members (past the grace period, or Pending/Terminated etc.) have
// no active relationship with the gym to give weekly feedback about.
require_once __DIR__ . '/membership_gate.php';
jcGate('json');

// ── Week anchor: Monday of the current ISO week, SERVER (PH) time ──
// Never trust client time (spec edge E7). ISO year-week format is
// unambiguous across the Sunday/Monday boundary.
function rsGymWeekStart(): string {
    return date('Y-m-d', strtotime(date('o') . '-W' . date('W') . '-1'));
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ── GET: status — has this member submitted this week? ─────────────
// Powers the weekly check-in prompt (gym_sentiment_widget.php), which shows
// only when enabled + open for the week + not yet submitted.
if ($action === 'status') {
    $week_start = rsGymWeekStart();

    $row = $db->query("
        SELECT gym_sentiment_id, rating
        FROM gym_sentiment
        WHERE member_id = :mid AND week_start = :ws
    ")->bind(':mid', $member_id)
      ->bind(':ws',  $week_start)
      ->single();

    // Reminder config (settings row inserted by rs1_migration.sql)
    $reminder = ['enabled' => true];
    try {
        $raw = function_exists('getSetting') ? getSetting('gym_sentiment_reminder') : null;
        $cfg = $raw ? json_decode($raw, true) : null;
        if (is_array($cfg)) $reminder = array_merge($reminder, $cfg);
    } catch (Exception $e) { /* fall back to defaults */ }

    // The check-in opens on the configured weekday (remind_after_day,
    // Wednesday by default) and stays open through Sunday, so nobody is asked
    // about a week that has barely started.
    $weekdays  = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];
    $open_from = $weekdays[strtolower(trim((string)($reminder['remind_after_day'] ?? '')))] ?? 3;

    // Days the member came in this week, for the prompt's wording.
    $visits = 0;
    try {
        $v = $db->query("
            SELECT COUNT(DISTINCT DATE(access_time)) AS n
            FROM attendance_logs
            WHERE member_id = :mid AND access_type = 'Entry' AND status = 'Granted' AND access_time >= :ws
        ")->bind(':mid', $member_id)
          ->bind(':ws',  $week_start)
          ->single();
        $visits = (int)($v['n'] ?? 0);
    } catch (Exception $e) { /* the prompt falls back to its generic line */ }

    echo json_encode([
        'success'          => true,
        'week_start'       => $week_start,
        'submitted'        => (bool)$row,
        'my_rating'        => $row['rating'] ?? null,
        'reminder_enabled' => (bool)($reminder['enabled'] ?? true),
        'open'             => (int)date('N') >= $open_from,
        'visits'           => $visits,
    ]);
    exit();
}

// ── POST: submit this week's gym sentiment ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'submit_sentiment') {
    $rating      = (int)($_POST['rating']      ?? 0);
    $feedback    = trim($_POST['feedback']     ?? '');
    $suggestions = trim($_POST['suggestions']  ?? '');

    if ($rating < 1 || $rating > 5) {
        echo json_encode(['success' => false, 'message' => 'Invalid rating']);
        exit();
    }

    // ── Feedback Intelligence: 6 required category ratings ──
    $categoryFields = [
        'rating_cleanliness'  => 'cleanliness',
        'rating_equipment'    => 'equipment',
        'rating_staff'        => 'staff friendliness',
        'rating_facility'     => 'facility condition',
        'rating_lockers'      => 'locker rooms',
        'rating_crowdedness'  => 'crowdedness',
    ];
    $categoryValues = [];
    foreach ($categoryFields as $field => $label) {
        $val = (int)($_POST[$field] ?? 0);
        if ($val < 1 || $val > 5) {
            echo json_encode(['success' => false, 'message' => "Please rate {$label} (1-5)."]);
            exit();
        }
        $categoryValues[$field] = $val;
    }

    $week_start = rsGymWeekStart();

    // App-level duplicate check (friendlier message than the DB error)
    $exists = $db->query("
        SELECT gym_sentiment_id FROM gym_sentiment
        WHERE member_id = :mid AND week_start = :ws
    ")->bind(':mid', $member_id)
      ->bind(':ws',  $week_start)
      ->single();

    if ($exists) {
        echo json_encode(['success' => false, 'message' => 'You have already shared your feedback this week. See you next week!']);
        exit();
    }

    try {
        $db->query("
            INSERT INTO gym_sentiment
                (member_id, week_start, rating,
                 rating_cleanliness, rating_equipment, rating_staff, rating_facility, rating_lockers, rating_crowdedness,
                 feedback, suggestions)
            VALUES
                (:mid, :ws, :rating,
                 :clean, :equip, :staff, :facility, :lockers, :crowd,
                 :feedback, :suggestions)
        ")->bind(':mid',     $member_id)
          ->bind(':ws',      $week_start)
          ->bind(':rating',  $rating)
          ->bind(':clean',   $categoryValues['rating_cleanliness'])
          ->bind(':equip',   $categoryValues['rating_equipment'])
          ->bind(':staff',   $categoryValues['rating_staff'])
          ->bind(':facility',$categoryValues['rating_facility'])
          ->bind(':lockers', $categoryValues['rating_lockers'])
          ->bind(':crowd',   $categoryValues['rating_crowdedness'])
          ->bind(':feedback',$feedback !== '' ? $feedback : null)
          ->bind(':suggestions', $suggestions !== '' ? $suggestions : null)
          ->execute();
    } catch (Exception $e) {
        // UNIQUE(member_id, week_start) race — treat as already submitted
        echo json_encode(['success' => false, 'message' => 'You have already shared your feedback this week.']);
        exit();
    }

    // ── Feedback Intelligence: best-effort ML sentiment + emotion on the
    // feedback text, plus suspicious-feedback evaluation. Service down →
    // sentiment_run_at/emotion_run_at stay NULL, the batch job fills them
    // in later. Never blocks the member's submission.
    $gym_sentiment_id = (int)$db->lastInsertId();
    $sf = __DIR__ . '/../includes/sentiment_functions.php';
    if (is_file($sf)) {
        require_once $sf;
        if (function_exists('applyIntelligenceToFeedback') && $gym_sentiment_id > 0) {
            applyIntelligenceToFeedback('gym_sentiment', $gym_sentiment_id, $feedback);
        }
    }

    echo json_encode(['success' => true, 'message' => 'Thanks for sharing! Your feedback helps us improve the gym. 💪']);
    exit();
}

echo json_encode(['success' => false, 'message' => 'Invalid action']);