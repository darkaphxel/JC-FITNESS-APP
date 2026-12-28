<?php
// ============================================================
// TRAINER — Feedback Intelligence API
// Place in: /JC/trainer/feedback_api.php
//
// JSON API backing trainer/feedback_dashboard.php. trainer_id is ALWAYS
// resolved server-side from the logged-in session — never accepted from
// the client — so a trainer can only ever query their own data.
//
// Anonymity (hard requirement, enforced at the SQL level, not just the
// UI): every query here selects feedback content (rating, categories,
// sentiment, emotion, feedback text, rated_at) and NEVER selects or
// joins member_id, member name/email, or is_suspicious/suspicious_reasons
// (those are admin-only, per project_manager/rating_admin_api.php).
// ============================================================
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
        $session = new Session();
    } else {
        $session = null;
    }
}

if (!$session->isLoggedIn() || $session->getUserRole() !== 'trainer') {
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit();
}

require_once '../includes/feedback_intelligence.php';
require_once '../includes/trainer_performance_functions.php';

$db      = Database::getInstance();
$user_id = Session::getInstance()->getUserId();

$trainer = $db->query("
    SELECT t.trainer_id, CONCAT(u.first_name, ' ', u.last_name) AS name
    FROM trainers t
    JOIN users u ON t.user_id = u.user_id
    WHERE t.user_id = :uid
")->bind(':uid', $user_id)->single();

if (!$trainer) {
    echo json_encode(['success' => false, 'message' => 'Trainer profile not found']);
    exit();
}
$trainer_id = (int)$trainer['trainer_id'];

// Canonical 7-emotion keys so the emotion chart always shows all bars
// (0 for emotions not yet observed), rather than only whichever ones happened to occur.
const FE_ALL_EMOTIONS = ['joy', 'anger', 'sadness', 'fear', 'surprise', 'disgust', 'neutral'];

function feFillEmotions(array $counts): array {
    $out = [];
    foreach (FE_ALL_EMOTIONS as $e) $out[$e] = $counts[$e] ?? 0;
    return $out;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// ── GET: full dashboard payload ─────────────────────────────────────
if ($action === 'dashboard') {
    // Same trainer_ratings cache row every admin-facing trainer listing
    // reads via getActiveTrainerMetrics() (includes/trainer_performance_functions.php)
    // — scoped to just this trainer here instead of re-querying the table
    // directly. Returns extra roster columns (trainer_code, branch_name,
    // etc.) the frontend simply doesn't read. last_calculated is the raw
    // datetime trainer_ratings was last recalculated — surfaced to the
    // frontend as an "as of" note next to the composite score / avg
    // rating / category radar, since those three stay cached (see below
    // for the two tiles that don't).
    $tr = getActiveTrainerMetrics(null, $trainer_id)[0] ?? null;

    $monthStart = date('Y-m-01');
    $monthEnd   = date('Y-m-t');
    $aggMonth = fiAggregateTrainerFeedback($trainer_id, $monthStart, $monthEnd);
    $aggAll   = fiAggregateTrainerFeedback($trainer_id, '2000-01-01', '2100-01-01');

    $sess = $db->query("
        SELECT SUM(status = 'Completed') AS completed,
               SUM(status IN ('Completed','No-Show','Cancelled')) AS resolved,
               COUNT(*) AS total
        FROM sessions WHERE trainer_id = :tid
    ")->bind(':tid', $trainer_id)->single();

    // "Session Completion" and "Would Recommend" used to pair this cached
    // trainer_ratings percentage with a live footer count in the same
    // tile — they could visibly disagree right after a trainer completed
    // a new session but before the next recalc. Fixed by making BOTH
    // numbers live instead of adding a staleness note (cheaper: the
    // completion figure is a free by-product of the $sess query already
    // running above, and the recommend figure is one small aggregate
    // query — no new joins, no extra round trips beyond that one query).
    // Definitions matched to recalcTrainerRating()'s own SQL exactly
    // (includes/trainer_performance_functions.php) — no is_hidden filter,
    // per this app's rule that hidden rows still count in analytics
    // (display-only exclusion), so this can't quietly drift from what
    // feeds the composite score.
    $resolved = (int)($sess['resolved'] ?? 0);
    $live_completion_rate = $resolved > 0 ? round(100 * (int)$sess['completed'] / $resolved, 2) : null;

    $rec = $db->query("
        SELECT SUM(would_recommend = 1) AS yes, SUM(would_recommend IS NOT NULL) AS total
        FROM session_ratings WHERE trainer_id = :tid
    ")->bind(':tid', $trainer_id)->single();
    $recTotal = (int)($rec['total'] ?? 0);
    $live_recommend_pct = $recTotal > 0 ? round(100 * (int)$rec['yes'] / $recTotal, 2) : null;

    $summary = $db->query("
        SELECT summary_text, strengths, weaknesses, top_complaints, top_compliments,
               recommendations, verdict, verdict_note, summary_source,
               source_review_count, period_start, period_end, generated_at
        FROM ai_feedback_summaries
        WHERE scope = 'trainer' AND trainer_id = :tid AND period_type = 'month'
        ORDER BY period_start DESC LIMIT 1
    ")->bind(':tid', $trainer_id)->single();
    if ($summary) {
        foreach (['strengths', 'weaknesses', 'top_complaints', 'top_compliments', 'recommendations'] as $k) {
            $summary[$k] = json_decode($summary[$k] ?? '[]', true) ?: [];
        }
    }

    // Recent anonymous feedback — is_hidden=0 mirrors the public-facing
    // moderation state; explicitly NO member_id/name/is_suspicious selected.
    $recentRows = $db->query("
        SELECT rating,
               rating_communication   AS communication,
               rating_professionalism AS professionalism,
               rating_knowledge       AS knowledge,
               rating_motivation      AS motivation,
               rating_effectiveness   AS effectiveness,
               rating_punctuality     AS punctuality,
               rating_safety          AS safety,
               would_recommend, feedback, sentiment_label, sentiment_score, emotion_label, emotion_score,
               DATE_FORMAT(rated_at, '%M %d, %Y') AS rated_at
        FROM session_ratings
        WHERE trainer_id = :tid AND is_hidden = 0
        ORDER BY rated_at DESC
        LIMIT 15
    ")->bind(':tid', $trainer_id)->resultSet();

    $recent = array_map(function ($row) {
        $explain = fiExplainFeedback($row, FI_TRAINER_THEMES);
        return [
            'rating'           => (int)$row['rating'],
            'would_recommend'  => $row['would_recommend'] !== null ? (int)$row['would_recommend'] : null,
            'feedback'         => $row['feedback'],
            'rated_at'         => $row['rated_at'],
            'sentiment_label'  => $explain['sentiment_label'],
            'sentiment_score'  => $explain['sentiment_score'],
            'emotion_label'    => $explain['emotion_label'],
            'emotion_friendly' => $explain['emotion_friendly'],
            'strengths'        => $explain['strengths'],
            'weaknesses'       => $explain['weaknesses'],
        ];
    }, $recentRows);

    echo json_encode([
        'success'        => true,
        'trainer_name'   => $trainer['name'],
        'cached'         => $tr,
        'this_month'     => $aggMonth,
        'all_time'       => [
            'category_averages'     => $aggAll['category_averages'],
            'strengths'             => $aggAll['strengths'],
            'weaknesses'            => $aggAll['weaknesses'],
            'recurring_complaints'  => $aggAll['recurring_complaints'],
            'recurring_compliments' => $aggAll['recurring_compliments'],
            'emotion_distribution'  => feFillEmotions($aggAll['emotion_distribution']),
            'rating_distribution'   => $aggAll['rating_distribution'],
            'volume'                => $aggAll['volume'],
            'would_recommend_pct'   => $aggAll['would_recommend_pct'],
        ],
        'sessions'       => [
            'completed'       => (int)($sess['completed'] ?? 0),
            'resolved'        => (int)($sess['resolved'] ?? 0),
            'total'           => (int)($sess['total'] ?? 0),
            'completion_rate' => $live_completion_rate, // live — see comment above
        ],
        'live_recommend_pct' => $live_recommend_pct, // live — see comment above
        'summary'        => $summary ?: null,
        'recent_feedback' => $recent,
    ]);
    exit();
}

// ── GET: trend series for the chart's granularity selector ─────────
if ($action === 'trend') {
    $granularity = $_GET['granularity'] ?? 'month';
    if (!in_array($granularity, ['week', 'month', 'quarter', 'year'], true)) $granularity = 'month';
    $periods = (int)($_GET['periods'] ?? 12);
    $periods = max(4, min(24, $periods));

    $series    = fiTrendSeries('session_ratings', $granularity, $periods, $trainer_id);
    $direction = fiTrendDirection($series, 'avg_rating');

    echo json_encode(['success' => true, 'granularity' => $granularity, 'series' => $series, 'direction' => $direction]);
    exit();
}

echo json_encode(['success' => false, 'message' => 'Invalid action']);
