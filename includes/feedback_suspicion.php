<?php
// ============================================================
// JC Fitness — Suspicious Feedback Detection (Feedback Intelligence)
// Place in: E:\xampp\htdocs\JC\includes\feedback_suspicion.php
//
// Flags — NEVER blocks — feedback submissions that look spammy,
// duplicated, abnormally short, or inconsistent with their own star
// rating. Design rules (mirrors the existing is_hidden/hidden_by/
// hidden_at moderation pattern on session_ratings):
//   - Flags are informational only; a flagged submission is stored
//     and counted in analytics exactly like any other.
//   - Visibility is admin-only. Trainer-facing and member-facing code
//     paths must never select is_suspicious/suspicious_reasons.
//   - Pure PHP heuristics — no ML call, so evaluation is instant and
//     fully explainable (each reason code is shown to admins as-is).
// Requires: Database (includes/database.php) loaded by the caller.
// ============================================================

if (!function_exists('fsEvaluate')) {
    /**
     * Evaluate one feedback submission for suspicious patterns.
     *
     * @param string   $table     'session_ratings' | 'gym_sentiment'
     * @param array    $row       ['member_id'=>int, 'feedback'=>string, 'rating'=>int, 'sentiment_label'=>?string]
     * @param int|null $excludeId the row's own primary key — MUST be passed when
     *        evaluating an already-inserted row, otherwise the "repeated_comment"
     *        check compares the row's text against itself (always 100% similar)
     *        and every non-empty submission gets falsely flagged.
     * @return array{is_suspicious:bool, reasons:string[]}
     */
    function fsEvaluate(string $table, array $row, ?int $excludeId = null): array {
        $reasons   = [];
        $text      = trim((string)($row['feedback'] ?? ''));
        $rating    = (int)($row['rating'] ?? 0);
        $sentiment = $row['sentiment_label'] ?? null;
        $member_id = (int)($row['member_id'] ?? 0);

        // ── very short (but non-empty — empty feedback is normal/allowed) ──
        $len = mb_strlen($text);
        if ($len > 0 && $len <= 7) {
            $reasons[] = 'very_short';
        }

        // ── spam-shaped text ──
        if ($text !== '') {
            if (preg_match('#https?://|www\.#i', $text)) {
                $reasons[] = 'contains_link';
            }
            if (preg_match('/\b\d{7,}\b/', $text)) {
                $reasons[] = 'contains_phone_like_number';
            }
            if (preg_match('/(.)\1{5,}/u', $text)) {
                $reasons[] = 'repeated_characters';
            }
        }

        // ── abnormal rating behavior: star rating disagrees with the ML sentiment ──
        if ($sentiment !== null && $rating > 0) {
            if (($rating >= 4 && $sentiment === 'Negative') || ($rating <= 2 && $sentiment === 'Positive')) {
                $reasons[] = 'rating_sentiment_mismatch';
            }
        }

        // ── repeated comment: near-duplicate vs this member's own recent submissions ──
        if ($text !== '' && $member_id > 0 && in_array($table, ['session_ratings', 'gym_sentiment'], true)) {
            try {
                $pk      = $table === 'gym_sentiment' ? 'gym_sentiment_id' : 'rating_id';
                $dateCol = $table === 'gym_sentiment' ? 'created_at' : 'rated_at';
                $sql = "
                    SELECT feedback FROM {$table}
                    WHERE member_id = :mid AND feedback IS NOT NULL AND feedback <> ''"
                    . ($excludeId !== null ? " AND {$pk} != :xid" : "") . "
                    ORDER BY {$dateCol} DESC
                    LIMIT 5
                ";
                $q = Database::getInstance()->query($sql)->bind(':mid', $member_id);
                if ($excludeId !== null) $q->bind(':xid', $excludeId);
                $recent = $q->resultSet();

                $textLower = mb_strtolower($text);
                foreach ($recent as $r) {
                    $prev = trim((string)($r['feedback'] ?? ''));
                    if ($prev === '') continue;
                    similar_text($textLower, mb_strtolower($prev), $pct);
                    if ($pct >= 85.0) {
                        $reasons[] = 'repeated_comment';
                        break;
                    }
                }
            } catch (Exception $e) {
                error_log('fsEvaluate (repeated_comment check): ' . $e->getMessage());
            }
        }

        return [
            'is_suspicious' => !empty($reasons),
            'reasons'       => array_values(array_unique($reasons)),
        ];
    }
}

if (!function_exists('fsApplyFlags')) {
    /**
     * Persist an fsEvaluate() result onto one row.
     */
    function fsApplyFlags(string $table, int $id, array $evalResult): void {
        if (!in_array($table, ['session_ratings', 'gym_sentiment'], true)) return;
        $pk = $table === 'gym_sentiment' ? 'gym_sentiment_id' : 'rating_id';
        try {
            Database::getInstance()->query("
                UPDATE {$table}
                SET is_suspicious = :sus, suspicious_reasons = :reasons
                WHERE {$pk} = :id
            ")->bind(':sus', !empty($evalResult['is_suspicious']) ? 1 : 0)
              ->bind(':reasons', empty($evalResult['reasons']) ? null : implode(',', $evalResult['reasons']))
              ->bind(':id', $id)
              ->execute();
        } catch (Exception $e) {
            error_log("fsApplyFlags ({$table}): " . $e->getMessage());
        }
    }
}

if (!function_exists('fsReconcileRecent')) {
    /**
     * Batch pass: cross-member near-duplicate text within the lookback
     * window (e.g. copy-pasted "reviews" from different accounts). This
     * can't be caught at submit time by fsEvaluate(), which only looks at
     * one member's own history. Intended to run from a periodic batch job.
     *
     * @return array{flagged:int}
     */
    function fsReconcileRecent(int $lookback_days = 30): array {
        $out = ['flagged' => 0];
        $db  = Database::getInstance();

        $targets = [
            ['session_ratings', 'rating_id',        'rated_at'],
            ['gym_sentiment',   'gym_sentiment_id',  'created_at'],
        ];

        foreach ($targets as [$table, $pk, $dateCol]) {
            try {
                $rows = $db->query("
                    SELECT {$pk} AS id, member_id, feedback, is_suspicious
                    FROM {$table}
                    WHERE {$dateCol} >= CURDATE() - INTERVAL :days DAY
                      AND feedback IS NOT NULL AND feedback <> ''
                    ORDER BY {$dateCol} ASC
                ")->bind(':days', $lookback_days)->resultSet();
            } catch (Exception $e) {
                error_log("fsReconcileRecent ({$table}): " . $e->getMessage());
                continue;
            }

            $n = count($rows);
            for ($i = 0; $i < $n; $i++) {
                if (!empty($rows[$i]['is_suspicious'])) continue; // already flagged
                $a = trim(mb_strtolower((string)$rows[$i]['feedback']));
                if ($a === '') continue;

                for ($j = $i + 1; $j < $n; $j++) {
                    if ((int)$rows[$j]['member_id'] === (int)$rows[$i]['member_id']) continue; // same-member dup is fsEvaluate()'s job
                    $b = trim(mb_strtolower((string)$rows[$j]['feedback']));
                    if ($b === '') continue;

                    similar_text($a, $b, $pct);
                    if ($pct >= 90.0) {
                        fsApplyFlags($table, (int)$rows[$i]['id'], [
                            'is_suspicious' => true,
                            'reasons'       => ['duplicate_across_members'],
                        ]);
                        $out['flagged']++;
                        break;
                    }
                }
            }
        }

        return $out;
    }
}
