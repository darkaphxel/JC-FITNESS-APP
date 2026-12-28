<?php
// ============================================
// MEMBER - Trainer Session Rating API
// Place in: /JC/member/trainer_session_rating.php
// RS-1: personal-training gate (jcSessionRatable), was_premium snapshot,
// already_rated support.
// Ratings are immutable after submission (UNIQUE(session_id) + guard here).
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

// Locked members (past the grace period, or not Active) can't rate;
// grace-period members still can.
require_once __DIR__ . '/membership_gate.php';
jcGate('json');

// ── RS-1: who may rate — includes/pt_packages.php ──────────────────
// Members with personal training now (PT sessions left, or an old Premium
// plan) rate any completed session; once a package is used up, the sessions
// that used it can still be rated (jcSessionRatable) — the last one included.
require_once '../includes/pt_packages.php';
$rs_pt_col = jcPricingReady() ? 's.pt_package_id' : 'NULL';   // sessions.pt_package_id comes with the price-list schema

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ── GET: fetch session info for rating modal ────────────────────────
if ($action === 'get_session') {
    $session_id = (int)($_GET['session_id'] ?? 0);

    if (!$session_id) {
        echo json_encode(['success' => false, 'message' => 'Missing session ID']);
        exit();
    }

    $session = $db->query("
        SELECT s.session_id,
               DATE_FORMAT(s.session_date, '%M %d, %Y') AS session_date,
               DATE_FORMAT(s.start_time, '%h:%i %p')    AS start_time,
               DATE_FORMAT(s.end_time,   '%h:%i %p')    AS end_time,
               s.status,
               s.trainer_id,
               $rs_pt_col                               AS pt_package_id,
               CONCAT(u.first_name, ' ', u.last_name)   AS trainer_name,
               sr.rating,
               sr.rating_communication, sr.rating_professionalism, sr.rating_knowledge,
               sr.rating_motivation, sr.rating_effectiveness, sr.rating_punctuality, sr.rating_safety,
               sr.would_recommend,
               sr.feedback,
               DATE_FORMAT(sr.rated_at, '%M %d, %Y')    AS rated_at
        FROM sessions s
        JOIN trainers t  ON s.trainer_id = t.trainer_id
        JOIN users    u  ON t.user_id    = u.user_id
        LEFT JOIN session_ratings sr ON s.session_id = sr.session_id
        WHERE s.session_id = :sid
          AND s.member_id  = :mid
    ")->bind(':sid', $session_id)
      ->bind(':mid', $member_id)
      ->single();

    if (!$session) {
        echo json_encode(['success' => false, 'message' => 'Session not found']);
        exit();
    }

    // RS-1: tell the modal whether this is a fresh rating or a read-only view
    $session['already_rated'] = $session['rating'] !== null;
    $session['can_rate']      = jcSessionRatable((int)$member_id, $session);
    unset($session['pt_package_id']);

    echo json_encode(['success' => true, 'session' => $session]);
    exit();
}

// ── GET: list of this member's unrated Completed sessions ──────────
// Used by the dashboard auto-popup and my_schedule "to rate" badge.
// With personal training now: every unrated one. Without: only those that
// used a PT session (the last session of a package); none before any PT.
if ($action === 'pending_ratings') {
    $all = jcMemberHasTrainerAccess((int)$member_id);
    if (!$all && $rs_pt_col === 'NULL') {
        echo json_encode(['success' => true, 'pending' => []]);
        exit();
    }

    $pending = $db->query("
        SELECT s.session_id,
               DATE_FORMAT(s.session_date, '%M %d, %Y') AS session_date,
               CONCAT(u.first_name, ' ', u.last_name)   AS trainer_name
        FROM sessions s
        JOIN trainers t ON s.trainer_id = t.trainer_id
        JOIN users    u ON t.user_id    = u.user_id
        LEFT JOIN session_ratings sr ON s.session_id = sr.session_id
        WHERE s.member_id  = :mid
          AND s.status     = 'Completed'
          AND s.trainer_id IS NOT NULL
          AND sr.rating_id IS NULL
          " . ($all ? '' : "AND $rs_pt_col IS NOT NULL") . "
        ORDER BY s.session_date ASC, s.start_time ASC
    ")->bind(':mid', $member_id)->resultSet();

    echo json_encode(['success' => true, 'pending' => $pending]);
    exit();
}

// ── POST: submit rating ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'submit_rating') {
    $session_id = (int)($_POST['session_id'] ?? 0);
    $rating     = (int)($_POST['rating']     ?? 0);
    $feedback   = trim($_POST['feedback']    ?? '');

    if (!$session_id || $rating < 1 || $rating > 5) {
        echo json_encode(['success' => false, 'message' => 'Invalid rating data']);
        exit();
    }

    // ── Feedback Intelligence: 7 required category ratings + would-recommend ──
    $categoryFields = [
        'rating_communication'   => 'communication',
        'rating_professionalism' => 'professionalism',
        'rating_knowledge'       => 'knowledge',
        'rating_motivation'      => 'motivation',
        'rating_effectiveness'   => 'workout effectiveness',
        'rating_punctuality'     => 'punctuality',
        'rating_safety'          => 'safety',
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
    $would_recommend = $_POST['would_recommend'] ?? null;
    if ($would_recommend !== '0' && $would_recommend !== '1') {
        echo json_encode(['success' => false, 'message' => 'Please let us know if you would recommend this trainer.']);
        exit();
    }
    $would_recommend = (int)$would_recommend;

    // Verify session belongs to this member and is Completed
    $session = $db->query("
        SELECT s.session_id, s.trainer_id, $rs_pt_col AS pt_package_id
        FROM sessions s
        WHERE s.session_id = :sid
          AND s.member_id  = :mid
          AND s.status     = 'Completed'
    ")->bind(':sid', $session_id)
      ->bind(':mid', $member_id)
      ->single();

    if (!$session) {
        echo json_encode(['success' => false, 'message' => 'Session not found or not yet completed']);
        exit();
    }

    // RS-1: personal training only — PT now, or this session used a PT session
    if (!jcSessionRatable((int)$member_id, $session)) {
        echo json_encode(['success' => false, 'message' => 'Trainer rating is for members with personal training (a PT package).']);
        exit();
    }

    // RS-1 edge E2: trainer deleted before rating → nothing to rate
    if (empty($session['trainer_id'])) {
        echo json_encode(['success' => false, 'message' => 'This session has no trainer on record.']);
        exit();
    }

    // Prevent duplicate rating (ratings are locked after submission)
    $exists = $db->query("SELECT rating_id FROM session_ratings WHERE session_id = :sid")
                 ->bind(':sid', $session_id)->single();

    if ($exists) {
        echo json_encode(['success' => false, 'message' => 'You have already rated this session']);
        exit();
    }

    // Insert rating (was_premium snapshots eligibility at rating time;
    // sentiment_* stay NULL — filled by the RS-2 engine / batch job).
    // try/catch: two simultaneous submits can both pass the app-level
    // duplicate check above; the loser hits UNIQUE(session_id) here and
    // must get clean JSON, not a PDO exception page.
    try {
        $db->query("
            INSERT INTO session_ratings
                (session_id, member_id, trainer_id, rating,
                 rating_communication, rating_professionalism, rating_knowledge, rating_motivation,
                 rating_effectiveness, rating_punctuality, rating_safety, would_recommend,
                 feedback, rated_at, was_premium)
            VALUES
                (:sid, :mid, :tid, :rating,
                 :comm, :prof, :know, :mot, :eff, :punc, :safe, :rec,
                 :feedback, NOW(), 1)
        ")->bind(':sid',     $session_id)
          ->bind(':mid',     $member_id)
          ->bind(':tid',     $session['trainer_id'])
          ->bind(':rating',  $rating)
          ->bind(':comm',    $categoryValues['rating_communication'])
          ->bind(':prof',    $categoryValues['rating_professionalism'])
          ->bind(':know',    $categoryValues['rating_knowledge'])
          ->bind(':mot',     $categoryValues['rating_motivation'])
          ->bind(':eff',     $categoryValues['rating_effectiveness'])
          ->bind(':punc',    $categoryValues['rating_punctuality'])
          ->bind(':safe',    $categoryValues['rating_safety'])
          ->bind(':rec',     $would_recommend)
          ->bind(':feedback',$feedback)
          ->execute();
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'You have already rated this session']);
        exit();
    }
    $rating_id = (int)$db->lastInsertId();   // read before any other query resets it

    // ── Feedback Intelligence: an instant estimated sentiment (the row never
    // reads "Pending"), then the ML sentiment + emotion and the suspicious-
    // feedback evaluation. If the ML service is out of reach the estimate
    // stays until the next model run (sync, batch) replaces it. Never blocks
    // or fails the member's submission. Keyed by rating_id — passing the
    // session_id here used to label some other rating.
    $sf = __DIR__ . '/../includes/sentiment_functions.php';
    if (is_file($sf)) {
        require_once $sf;
        if (function_exists('applyIntelligenceToFeedback') && $rating_id > 0) {
            applyIntelligenceToFeedback('session_ratings', $rating_id, $feedback);
        }
    }

    // ── RS-4: incremental recalc of this trainer's cached score ────
    // Best-effort; the nightly cron/recalc_trainer_ratings.php sweep
    // covers anything missed here.
    $tpf = __DIR__ . '/../includes/trainer_performance_functions.php';
    if (is_file($tpf)) {
        require_once $tpf;
        if (function_exists('recalcTrainerRating')) {
            recalcTrainerRating((int)$session['trainer_id']);
        }
    }

    // Mark the rating notification as Read
    $db->query("
        UPDATE notifications
        SET status = 'Read', read_at = NOW()
        WHERE user_id        = :uid
          AND reference_type = 'session_rating'
          AND reference_id   = :sid
    ")->bind(':uid', $user_id)
      ->bind(':sid', $session_id)
      ->execute();

    echo json_encode(['success' => true, 'message' => 'Thank you for your feedback! ⭐']);
    exit();
}

echo json_encode(['success' => false, 'message' => 'Invalid action']);