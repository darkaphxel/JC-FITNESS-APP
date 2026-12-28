<?php
// ============================================================
// JC Fitness — Sentiment Engine Functions (RS-2b)
// Place in: E:\xampp\htdocs\JC\includes\sentiment_functions.php
//
// PHP client for the local ML microservice (ml/sentiment_service.py).
// Design rules:
//   - A member's submit must NEVER fail because the ML call failed.
//     analyzeSentiment() returns NULL on any failure; callers leave
//     sentiment_run_at NULL and the batch job retries later.
//   - A review never reads "Pending": it gets an instant estimate
//     (sentiment_estimate.php) while sentiment_run_at stays NULL, and the
//     model's label replaces it on its own — no cron or button needed:
//     right after the submit (once the response is out, where the server
//     allows it), in the catch-up every later submit runs, and from the
//     laptop's service pushing labels through api/sentiment_sync.php.
//   - The engine is swappable: everything reads the 'sentiment_engine'
//     settings row. Changing provider/service_url needs no code edits.
// Requires: functions.php (getSetting) + Database loaded by the caller.
// ============================================================

if (is_file(__DIR__ . '/sentiment_estimate.php')) {
    require_once __DIR__ . '/sentiment_estimate.php';
}

if (!function_exists('getSentimentEngineConfig')) {
    /**
     * Read + decode the sentiment_engine settings row, with safe defaults.
     */
    function getSentimentEngineConfig(): array {
        $defaults = [
            'provider'    => 'huggingface',
            'service_url' => 'http://127.0.0.1:5001/analyze',
            'timeout_sec' => 10,
            'batch_size'  => 20,
            'retry_hours' => 6,
            // Optional: set per-environment (this settings row lives in the
            // DB, so local vs. production each have their own) when the
            // configured service_url points at a hosted provider that
            // requires auth instead of this laptop's unauthenticated
            // 127.0.0.1 service. Sent as "Authorization: Bearer <api_key>"
            // by sentimentServiceHealthy()/analyzeSentiment() below; empty
            // means no header is sent, so local dev is unaffected.
            'api_key'     => '',
        ];
        try {
            $raw = function_exists('getSetting') ? getSetting('sentiment_engine') : null;
            $cfg = $raw ? json_decode($raw, true) : null;
            $cfg = is_array($cfg) ? array_merge($defaults, $cfg) : $defaults;
        } catch (Exception $e) {
            error_log('getSentimentEngineConfig: ' . $e->getMessage());
            $cfg = $defaults;
        }
        // .env wins over the settings row: the live site reaches the laptop's
        // service through a tunnel (SENTIMENT_SERVICE_URL), and the shared key
        // (SENTIMENT_API_KEY, also read by ml/sentiment_service.py) stays out of the DB.
        $envUrl = trim((string)getenv('SENTIMENT_SERVICE_URL'));
        $envKey = trim((string)getenv('SENTIMENT_API_KEY'));
        if ($envUrl !== '') $cfg['service_url'] = $envUrl;
        if ($envKey !== '') $cfg['api_key']     = $envKey;
        return $cfg;
    }
}

if (!function_exists('sentimentServiceHealthy')) {
    /**
     * Quick /health probe. Used by the batch job (skip run if service down)
     * and by PM tools (status badge in RS-5).
     */
    function sentimentServiceHealthy(): bool {
        $cfg = getSentimentEngineConfig();
        $health_url = preg_replace('#/analyze/?$#', '/health', $cfg['service_url']);
        $headers = ['ngrok-skip-browser-warning: 1'];   // tunnel (ngrok) only; other hosts ignore it
        if (!empty($cfg['api_key'])) $headers[] = 'Authorization: Bearer ' . $cfg['api_key'];
        $ch = curl_init($health_url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || !$body) return false;
        $json = json_decode($body, true);
        return !empty($json['ok']);
    }
}

if (!function_exists('analyzeSentiment')) {
    /**
     * Classify one feedback text.
     *
     * @param string   $text
     * @param int|null $timeout_override  Seconds. The INLINE submit path
     *        passes a short value (e.g. 4) so a slow/hung ML service can
     *        never make a member's rating submission feel frozen; the
     *        batch job passes null to use the full configured timeout.
     * @return array{label:string, score:?float}|null
     *         label in ('Positive','Neutral','Negative') matching the DB enum.
     *         NULL on ANY failure — caller must treat as "try again later".
     */
    function analyzeSentiment(string $text, ?int $timeout_override = null): ?array {
        $text = trim($text);

        // Empty feedback is Neutral by definition — no service call needed.
        if ($text === '') {
            return ['label' => 'Neutral', 'score' => null];
        }

        $cfg = getSentimentEngineConfig();
        $timeout = $timeout_override !== null
                 ? max(1, $timeout_override)
                 : (int)$cfg['timeout_sec'];
        $headers = ['Content-Type: application/json', 'ngrok-skip-browser-warning: 1'];
        if (!empty($cfg['api_key'])) $headers[] = 'Authorization: Bearer ' . $cfg['api_key'];
        $ch  = curl_init($cfg['service_url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => json_encode(['text' => $text]),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($code !== 200 || !$body) {
            error_log('analyzeSentiment: service unavailable (' . ($err ?: 'HTTP ' . $code) . ')');
            return null;
        }

        $json  = json_decode($body, true);
        $label = $json['label'] ?? null;

        if (!in_array($label, ['Positive', 'Neutral', 'Negative'], true)) {
            error_log('analyzeSentiment: unexpected response ' . substr($body, 0, 200));
            return null;
        }

        return [
            'label' => $label,
            'score' => isset($json['score']) && $json['score'] !== null ? (float)$json['score'] : null,
        ];
    }
}

if (!function_exists('applySentimentToRating')) {
    /**
     * Best-effort: analyze + stamp ONE session_ratings row.
     * Silent on failure (batch job will retry). Called right after a
     * rating INSERT in trainer_session_rating.php.
     */
    function applySentimentToRating(int $session_id, string $feedback): void {
        try {
            // 4s cap: this runs inside the member's submit request —
            // a hung ML service must never freeze their submission.
            $result = analyzeSentiment($feedback, 4);
            if ($result === null) return;   // service down — leave NULL for batch

            Database::getInstance()->query(
                "UPDATE session_ratings
                 SET sentiment_label = :label,
                     sentiment_score = :score,
                     sentiment_run_at = NOW()
                 WHERE session_id = :sid"
            )->bind(':label', $result['label'])
             ->bind(':score', $result['score'])
             ->bind(':sid',   $session_id)
             ->execute();
        } catch (Exception $e) {
            error_log('applySentimentToRating: ' . $e->getMessage());
        }
    }
}

// ============================================================
// Feedback Intelligence enhancement — sentiment + emotion together.
// These are NEW functions, added alongside (not replacing) analyzeSentiment()/
// applySentimentToRating()/processPendingSentiment() above, which are left
// untouched and still fully functional. Callers that need emotion too should
// use these; nothing here changes the behavior of the original three.
// ============================================================

if (!function_exists('analyzeSentimentAndEmotion')) {
    /**
     * Classify one feedback text for BOTH sentiment and emotion in a single
     * HTTP call to the ML service (avoids doubling inference cost per
     * submission). Same service, same /analyze endpoint — it now also
     * returns emotion/emotion_score alongside the original label/score.
     *
     * @return array{label:string, score:?float, emotion:?string, emotion_score:?float}|null
     *         NULL on ANY failure — same "try again later" contract as analyzeSentiment().
     */
    function analyzeSentimentAndEmotion(string $text, ?int $timeout_override = null): ?array {
        $text = trim($text);

        if ($text === '') {
            return ['label' => 'Neutral', 'score' => null, 'emotion' => null, 'emotion_score' => null];
        }

        $cfg = getSentimentEngineConfig();
        $timeout = $timeout_override !== null
                 ? max(1, $timeout_override)
                 : (int)$cfg['timeout_sec'];
        $headers = ['Content-Type: application/json', 'ngrok-skip-browser-warning: 1'];
        if (!empty($cfg['api_key'])) $headers[] = 'Authorization: Bearer ' . $cfg['api_key'];
        $ch  = curl_init($cfg['service_url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => json_encode(['text' => $text]),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($code !== 200 || !$body) {
            error_log('analyzeSentimentAndEmotion: service unavailable (' . ($err ?: 'HTTP ' . $code) . ')');
            return null;
        }

        $json  = json_decode($body, true);
        $label = $json['label'] ?? null;

        if (!in_array($label, ['Positive', 'Neutral', 'Negative'], true)) {
            error_log('analyzeSentimentAndEmotion: unexpected response ' . substr($body, 0, 200));
            return null;
        }

        $validEmotions = ['anger', 'disgust', 'fear', 'joy', 'neutral', 'sadness', 'surprise'];
        $emotion = $json['emotion'] ?? null;
        if (!in_array($emotion, $validEmotions, true)) {
            $emotion = null; // model failed to load / inference failed server-side — degrade gracefully
        }

        return [
            'label'         => $label,
            'score'         => isset($json['score']) && $json['score'] !== null ? (float)$json['score'] : null,
            'emotion'       => $emotion,
            'emotion_score' => $emotion !== null && isset($json['emotion_score']) && $json['emotion_score'] !== null
                                ? (float)$json['emotion_score'] : null,
        ];
    }
}

if (!function_exists('sentimentCanFinishEarly')) {
    /**
     * TRUE where PHP can hand the browser its response and keep working:
     * LiteSpeed (Hostinger) or PHP-FPM. Apache mod_php (local XAMPP) can't.
     */
    function sentimentCanFinishEarly(): bool {
        return PHP_SAPI !== 'cli'
            && (function_exists('litespeed_finish_request') || function_exists('fastcgi_finish_request'));
    }
}

if (!function_exists('sentimentReleaseClient')) {
    /**
     * Finish the HTTP response now — the same steps as jcMailReleaseClient()
     * (mail_queue.php): keep running if the tab closes, release the session
     * lock, then let the server send everything and close the connection.
     */
    function sentimentReleaseClient(): void {
        ignore_user_abort(true);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } elseif (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }
}

if (!function_exists('applySentimentEstimate')) {
    /**
     * Give ONE row the instant estimate unless the model has labeled it
     * already. sentiment_run_at stays NULL ("not confirmed by the model yet"),
     * so the model's label replaces it later. No words is final at once:
     * the model says Neutral for those too.
     */
    function applySentimentEstimate(string $table, int $id): void {
        if (!in_array($table, ['session_ratings', 'gym_sentiment'], true) || !function_exists('estimateSentiment')) return;
        $pk = $table === 'gym_sentiment' ? 'gym_sentiment_id' : 'rating_id';
        try {
            $db  = Database::getInstance();
            $row = $db->query("SELECT feedback, rating FROM {$table} WHERE {$pk} = :id AND sentiment_run_at IS NULL")
                      ->bind(':id', $id)->single();
            if (!$row) return;
            $text = trim((string)($row['feedback'] ?? ''));
            if ($text === '') {
                $db->query("
                    UPDATE {$table}
                    SET sentiment_label = 'Neutral', sentiment_score = NULL, sentiment_run_at = NOW(),
                        emotion_label = NULL, emotion_score = NULL, emotion_run_at = NOW()
                    WHERE {$pk} = :id AND sentiment_run_at IS NULL
                ")->bind(':id', $id)->execute();
            } else {
                $db->query("UPDATE {$table} SET sentiment_label = :label WHERE {$pk} = :id AND sentiment_run_at IS NULL")
                   ->bind(':label', estimateSentiment($text, (int)$row['rating']))
                   ->bind(':id', $id)
                   ->execute();
            }
        } catch (Exception $e) {
            error_log("applySentimentEstimate ({$table}): " . $e->getMessage());
        }
    }
}

if (!function_exists('evaluateFeedbackSuspicion')) {
    /**
     * (Re)run the suspicious-feedback checks on ONE row against its current
     * label. A cross-member duplicate flag (fsReconcileRecent()) is kept: the
     * per-row checks can't see it, so they mustn't wipe it.
     */
    function evaluateFeedbackSuspicion(string $table, int $id): void {
        $fs = __DIR__ . '/feedback_suspicion.php';
        if (!is_file($fs)) return;
        require_once $fs;
        if (!function_exists('fsEvaluate') || !function_exists('fsApplyFlags')) return;
        $pk = $table === 'gym_sentiment' ? 'gym_sentiment_id' : 'rating_id';
        try {
            $row = Database::getInstance()->query("
                SELECT member_id, rating, feedback, sentiment_label, suspicious_reasons
                FROM {$table} WHERE {$pk} = :id
            ")->bind(':id', $id)->single();
            if (!$row) return;
            $eval = fsEvaluate($table, $row, $id);
            if (strpos((string)$row['suspicious_reasons'], 'duplicate_across_members') !== false) {
                $eval = ['is_suspicious' => true,
                         'reasons'       => array_values(array_unique(array_merge($eval['reasons'], ['duplicate_across_members'])))];
            }
            fsApplyFlags($table, $id, $eval);
        } catch (Exception $e) {
            error_log("evaluateFeedbackSuspicion ({$table}): " . $e->getMessage());
        }
    }
}

if (!function_exists('sentimentQueueTrainerRecalc')) {
    /**
     * A trainer's cached score counts sentiment (trainer_performance_functions.php):
     * recalculate it once, at the end of the request, however many of their
     * ratings got a new label.
     */
    function sentimentQueueTrainerRecalc(int $trainerId): void {
        static $queued = null;
        if ($trainerId <= 0) return;
        if ($queued === null) {
            $queued = [];
            register_shutdown_function(function () use (&$queued) {
                $tpf = __DIR__ . '/trainer_performance_functions.php';
                if (!is_file($tpf)) return;
                require_once $tpf;
                if (!function_exists('recalcTrainerRating')) return;
                foreach (array_keys($queued) as $tid) {
                    try {
                        recalcTrainerRating((int)$tid);
                    } catch (Throwable $e) {
                        error_log('sentimentQueueTrainerRecalc: ' . $e->getMessage());
                    }
                }
            });
        }
        $queued[$trainerId] = true;
    }
}

if (!function_exists('storeIntelligenceResult')) {
    /**
     * Save the model's answer (analyzeSentimentAndEmotion() shape) on ONE row,
     * redo the suspicious-feedback checks against it, and refresh the trainer's
     * cached score when a rating's label changed. $onlyIfPending leaves a row
     * the model has labeled already alone (api/sentiment_sync.php, where an
     * answer can arrive twice). Returns whether the row was updated.
     */
    function storeIntelligenceResult(string $table, int $id, array $result, bool $onlyIfPending = false): bool {
        if (!in_array($table, ['session_ratings', 'gym_sentiment'], true)) return false;
        $pk = $table === 'gym_sentiment' ? 'gym_sentiment_id' : 'rating_id';
        $db = Database::getInstance();
        $before = $db->query("SELECT sentiment_label" . ($table === 'session_ratings' ? ', trainer_id' : '') . "
                              FROM {$table} WHERE {$pk} = :id")->bind(':id', $id)->single();
        if (!$before) return false;
        $db->query("
            UPDATE {$table}
            SET sentiment_label = :label,
                sentiment_score = :score,
                sentiment_run_at = NOW(),
                emotion_label = :emotion,
                emotion_score = :emotion_score,
                emotion_run_at = NOW()
            WHERE {$pk} = :id" . ($onlyIfPending ? ' AND (sentiment_run_at IS NULL OR emotion_run_at IS NULL)' : '')
        )->bind(':label', $result['label'])
          ->bind(':score', $result['score'])
          ->bind(':emotion', $result['emotion'] ?? null)
          ->bind(':emotion_score', $result['emotion_score'] ?? null)
          ->bind(':id', $id)
          ->execute();
        if ($db->rowCount() < 1) return false;

        evaluateFeedbackSuspicion($table, $id);
        if ($table === 'session_ratings' && $before['sentiment_label'] !== $result['label']) {
            sentimentQueueTrainerRecalc((int)$before['trainer_id']);
        }
        return true;
    }
}

if (!function_exists('applyIntelligenceToFeedback')) {
    /**
     * Best-effort: label ONE just-submitted feedback row. Successor to
     * applySentimentToRating() that also covers gym_sentiment and writes the
     * emotion + suspicion columns. Silent on failure — a hung/down ML service
     * must never block a member's submission.
     *   1. The instant estimate, so the row never reads "Pending".
     *   2. The model. Where the server can finish the response first
     *      (LiteSpeed on Hostinger), the member gets their "Thanks!" at once,
     *      the model gets its full timeout, and every other row still waiting
     *      is caught up after it — no cron needed. Apache mod_php (local XAMPP)
     *      can't, so there it stays the short inline call it always was.
     *
     * @param string $table 'session_ratings' | 'gym_sentiment'
     * @param int    $id    that table's primary key: rating_id | gym_sentiment_id
     */
    function applyIntelligenceToFeedback(string $table, int $id, string $feedback): void {
        if (!in_array($table, ['session_ratings', 'gym_sentiment'], true)) return;
        applySentimentEstimate($table, $id);

        $label = function (?int $timeout) use ($table, $id, $feedback): void {
            $result = analyzeSentimentAndEmotion($feedback, $timeout);
            if ($result === null || !storeIntelligenceResult($table, $id, $result)) {
                // model out of reach: the flags go by the estimate for now — the
                // next model run (catch-up, sync, batch) relabels and checks again
                evaluateFeedbackSuspicion($table, $id);
            }
        };

        if (sentimentCanFinishEarly()) {
            register_shutdown_function(function () use ($label, $table) {
                sentimentReleaseClient();
                try {
                    $label(null);
                    processPendingIntelligence();
                } catch (Throwable $e) {
                    error_log("applyIntelligenceToFeedback ({$table}, after the response): " . $e->getMessage());
                }
            });
            return;
        }
        try {
            // 4s cap: runs inside the member's submit request — a hung ML
            // service must never make the submission feel frozen.
            $label(4);
        } catch (Exception $e) {
            error_log("applyIntelligenceToFeedback ({$table}): " . $e->getMessage());
        }
    }
}

if (!function_exists('processPendingIntelligence')) {
    /**
     * Batch reprocessor: analogue of processPendingSentiment() that also
     * fills in emotion. Picks up every row missing EITHER sentiment_run_at
     * OR emotion_run_at (in both session_ratings and gym_sentiment),
     * analyzes once, stamps both triads.
     *
     * @return array{processed:int, failed:int, skipped_service_down:bool}
     */
    function processPendingIntelligence(): array {
        $out = ['processed' => 0, 'failed' => 0, 'skipped_service_down' => false];

        // No model needed for these: rows still without any label get the
        // estimate, and ratings labeled from the wrong row go back in line.
        fillSentimentEstimates();
        requeueMisfiledRatingSentiment();

        if (!sentimentServiceHealthy()) {
            $out['skipped_service_down'] = true;
            return $out;
        }

        $cfg   = getSentimentEngineConfig();
        $limit = max(1, (int)$cfg['batch_size']);
        $db    = Database::getInstance();

        $targets = [
            ['session_ratings', 'rating_id'],
            ['gym_sentiment',   'gym_sentiment_id'],
        ];

        foreach ($targets as [$table, $pk]) {
            try {
                $rows = $db->query("
                    SELECT {$pk} AS id, feedback
                    FROM {$table}
                    WHERE sentiment_run_at IS NULL OR emotion_run_at IS NULL
                    ORDER BY {$pk} ASC
                    LIMIT {$limit}
                ")->resultSet();
            } catch (Exception $e) {
                error_log("processPendingIntelligence ({$table}): " . $e->getMessage());
                continue;
            }

            $streak = 0;
            foreach ($rows as $row) {
                $result = analyzeSentimentAndEmotion((string)($row['feedback'] ?? ''));
                if ($result === null) {
                    $out['failed']++;
                    if (++$streak >= 3) return $out;   // the service went away mid-run — next run retries
                    continue; // keep NULL; next batch run retries
                }
                $streak = 0;
                try {
                    storeIntelligenceResult($table, (int)$row['id'], $result);
                    $out['processed']++;
                } catch (Exception $e) {
                    error_log("processPendingIntelligence update ({$table}): " . $e->getMessage());
                    $out['failed']++;
                }
            }
        }

        return $out;
    }
}

if (!function_exists('fillSentimentEstimates')) {
    /**
     * Rows that still have no label at all (saved before the estimate existed,
     * or when writing it failed) get the estimate now, so no page shows
     * "Pending". Returns how many rows it labeled.
     */
    function fillSentimentEstimates(int $limit = 500): int {
        if (!function_exists('estimateSentiment')) return 0;
        $n = 0;
        foreach ([['session_ratings', 'rating_id'], ['gym_sentiment', 'gym_sentiment_id']] as [$table, $pk]) {
            try {
                $rows = Database::getInstance()->query("
                    SELECT {$pk} AS id FROM {$table}
                    WHERE sentiment_label IS NULL AND sentiment_run_at IS NULL
                    ORDER BY {$pk} DESC
                    LIMIT " . max(1, $limit)
                )->resultSet();
            } catch (Exception $e) {
                error_log("fillSentimentEstimates ({$table}): " . $e->getMessage());
                continue;
            }
            foreach ($rows as $r) {
                applySentimentEstimate($table, (int)$r['id']);
                evaluateFeedbackSuspicion($table, (int)$r['id']);
                $n++;
            }
        }
        return $n;
    }
}

if (!function_exists('requeueMisfiledRatingSentiment')) {
    /**
     * Until 2026-10-25 member/trainer_session_rating.php passed the session_id
     * where applyIntelligenceToFeedback() expects the rating_id, so a new
     * rating's label could land on the older rating whose rating_id equals
     * that session_id. Such a row was labeled within seconds of a later rating
     * of session #<its rating_id> being saved: clear its run stamps so the
     * model labels it from its own words again. Matches nothing once those
     * rows are relabeled. Returns how many it sent back.
     */
    function requeueMisfiledRatingSentiment(): int {
        try {
            $db  = Database::getInstance();
            $ids = array_map('intval', array_column($db->query("
                SELECT v.rating_id
                FROM session_ratings v
                JOIN session_ratings c ON c.session_id = v.rating_id AND c.rating_id <> v.rating_id
                WHERE v.sentiment_run_at IS NOT NULL
                  AND c.rated_at > v.rated_at
                  AND v.sentiment_run_at BETWEEN c.rated_at AND c.rated_at + INTERVAL 15 SECOND
            ")->resultSet(), 'rating_id'));
            if (!$ids) return 0;
            $db->query("UPDATE session_ratings SET sentiment_run_at = NULL, emotion_run_at = NULL
                        WHERE rating_id IN (" . implode(',', $ids) . ")")->execute();
            return count($ids);
        } catch (Exception $e) {
            error_log('requeueMisfiledRatingSentiment: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('sentimentSyncPending')) {
    /**
     * Rows the model still has to label (showing the estimate, or nothing),
     * newest first, for api/sentiment_sync.php:
     * [['source' => 'gym'|'trainer', 'id' => int, 'text' => string], ...].
     * Only the words leave the site — no member, trainer or branch.
     */
    function sentimentSyncPending(int $limit): array {
        $limit = max(1, min(100, $limit));
        $out = [];
        foreach ([['trainer', 'session_ratings', 'rating_id'], ['gym', 'gym_sentiment', 'gym_sentiment_id']] as [$src, $table, $pk]) {
            try {
                $rows = Database::getInstance()->query("
                    SELECT {$pk} AS id, feedback FROM {$table}
                    WHERE sentiment_run_at IS NULL OR emotion_run_at IS NULL
                    ORDER BY {$pk} DESC
                    LIMIT {$limit}
                ")->resultSet();
            } catch (Exception $e) {
                error_log("sentimentSyncPending ({$table}): " . $e->getMessage());
                continue;
            }
            foreach ($rows as $r) {
                $out[] = ['source' => $src, 'id' => (int)$r['id'], 'text' => mb_substr((string)($r['feedback'] ?? ''), 0, 2000)];
            }
        }
        return $out;
    }
}

if (!function_exists('processPendingSentiment')) {
    /**
     * Batch reprocessor: pick up every row where sentiment_run_at IS NULL
     * (in BOTH session_ratings and gym_sentiment), analyze, stamp.
     * Used by cron/sentiment_batch.php and the RS-5 PM on-demand trigger.
     *
     * @return array{processed:int, failed:int, skipped_service_down:bool}
     */
    function processPendingSentiment(): array {
        $out = ['processed' => 0, 'failed' => 0, 'skipped_service_down' => false];

        if (!sentimentServiceHealthy()) {
            $out['skipped_service_down'] = true;
            return $out;
        }

        $cfg   = getSentimentEngineConfig();
        $limit = max(1, (int)$cfg['batch_size']);
        $db    = Database::getInstance();

        $targets = [
            // [table, pk column]
            ['session_ratings', 'rating_id'],
            ['gym_sentiment',   'gym_sentiment_id'],
        ];

        foreach ($targets as [$table, $pk]) {
            try {
                $rows = $db->query(
                    "SELECT {$pk} AS id, feedback
                     FROM {$table}
                     WHERE sentiment_run_at IS NULL
                     ORDER BY {$pk} ASC
                     LIMIT {$limit}"
                )->resultSet();
            } catch (Exception $e) {
                // gym_sentiment may not exist until the RS-1 migration ran
                error_log("processPendingSentiment ({$table}): " . $e->getMessage());
                continue;
            }

            foreach ($rows as $row) {
                $result = analyzeSentiment((string)($row['feedback'] ?? ''));
                if ($result === null) {
                    $out['failed']++;
                    continue;   // keep NULL; next batch run retries
                }
                try {
                    $db->query(
                        "UPDATE {$table}
                         SET sentiment_label = :label,
                             sentiment_score = :score,
                             sentiment_run_at = NOW()
                         WHERE {$pk} = :id"
                    )->bind(':label', $result['label'])
                     ->bind(':score', $result['score'])
                     ->bind(':id',    (int)$row['id'])
                     ->execute();
                    $out['processed']++;
                } catch (Exception $e) {
                    error_log("processPendingSentiment update ({$table}): " . $e->getMessage());
                    $out['failed']++;
                }
            }
        }

        return $out;
    }
}