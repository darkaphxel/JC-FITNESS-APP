<?php
// ============================================================
// JC Fitness — Sentiment sync: the laptop's ML service ⇄ this site
// Place in: E:\xampp\htdocs\JC\api\sentiment_sync.php
//
// The ML model runs on the gym's laptop (ml/sentiment_service.py) and the
// live site can't call it there without a tunnel. So the laptop calls in:
// every few seconds its service POSTs here, hands back the labels it worked
// out last time, and takes the next reviews still waiting for the model
// (the ones showing the instant estimate, includes/sentiment_estimate.php).
// Nothing to set up on the site: the laptop sends the shared
// SENTIMENT_API_KEY from .env, and a server without that key refuses all.
//
// POST, JSON: {"results": [{"source": "gym"|"trainer", "id": 123,
//                           "label": "Positive"|"Neutral"|"Negative", "score": 0.97|null,
//                           "emotion": "joy"|…|null, "emotion_score": 0.88|null}, …],
//              "limit": 25}
// Reply:      {"success": true, "saved": 2, "pending": [{"source": "gym", "id": 124, "text": "…"}, …]}
// Only the review's words and its reference travel — no member, trainer or branch.
// ============================================================

header('Content-Type: application/json');
header('Cache-Control: no-store');
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/sentiment_functions.php';

// config.php opened a session for this request; a machine never comes back for it
if (session_status() === PHP_SESSION_ACTIVE) session_destroy();

function sentimentSyncFail(int $status, string $message): void {
    http_response_code($status);
    echo json_encode(['success' => false, 'message' => $message]);
    exit();
}

// Bearer token, or X-Sentiment-Key for hosts that don't pass Authorization on to PHP
$key = trim((string)getenv('SENTIMENT_API_KEY'));
if ($key === '') sentimentSyncFail(503, 'Sentiment sync is off: SENTIMENT_API_KEY is not set on this server.');
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$sent = [trim((string)($_SERVER['HTTP_X_SENTIMENT_KEY'] ?? ''))];
if (stripos($auth, 'Bearer ') === 0) $sent[] = trim(substr($auth, 7));
$ok = false;
foreach ($sent as $s) {
    if ($s !== '' && hash_equals($key, $s)) $ok = true;
}
if (!$ok) sentimentSyncFail(401, 'Unauthorized');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') sentimentSyncFail(405, 'POST only');

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];

// ── the labels the laptop worked out ──
$tables   = ['gym' => 'gym_sentiment', 'trainer' => 'session_ratings'];
$emotions = ['anger', 'disgust', 'fear', 'joy', 'neutral', 'sadness', 'surprise'];
$saved    = 0;
foreach (array_slice(is_array($in['results'] ?? null) ? $in['results'] : [], 0, 200) as $r) {
    if (!is_array($r)) continue;
    $table = $tables[$r['source'] ?? ''] ?? null;
    $id    = (int)($r['id'] ?? 0);
    $label = $r['label'] ?? null;
    if (!$table || $id < 1 || !in_array($label, ['Positive', 'Neutral', 'Negative'], true)) continue;
    $emotion = in_array($r['emotion'] ?? null, $emotions, true) ? $r['emotion'] : null;
    $score   = is_numeric($r['score'] ?? null) ? max(0.0, min(1.0, (float)$r['score'])) : null;
    $eScore  = $emotion !== null && is_numeric($r['emotion_score'] ?? null) ? max(0.0, min(1.0, (float)$r['emotion_score'])) : null;
    try {
        $result = ['label' => $label, 'score' => $score, 'emotion' => $emotion, 'emotion_score' => $eScore];
        if (storeIntelligenceResult($table, $id, $result, true)) $saved++;
    } catch (Exception $e) {
        error_log("api/sentiment_sync ({$table} #{$id}): " . $e->getMessage());
    }
}

// ── the next reviews waiting for the model ──
requeueMisfiledRatingSentiment();
echo json_encode(['success' => true, 'saved' => $saved, 'pending' => sentimentSyncPending((int)($in['limit'] ?? 25))]);
