<?php
// ============================================================
// JC Fitness demo seeder — helpers shared by seed_demo.php and verify_demo.php
// ============================================================

/**
 * Row counts (and payment total) of everything that belongs to one member, read
 * from any schema on this server — so a backup restored into a scratch schema can
 * be compared with the live one.
 */
function demoKeptCounts(string $schema, int $memberId): array {
    $s = '`' . str_replace('`', '', $schema) . '`';
    $uid = (int)scalar("SELECT user_id FROM $s.members WHERE member_id = ?", [$memberId]);
    if (!$uid) return [];
    $n = fn(string $sql, array $p = []) => (int)scalar(str_replace('{s}', $s, $sql), $p ?: [$memberId]);
    $docsDir = JC_ROOT . '/storage/member_docs/' . $memberId;
    return [
        'members row'                => $n("SELECT COUNT(*) FROM {s}.members WHERE member_id = ?"),
        'users row'                  => $n("SELECT COUNT(*) FROM {s}.users WHERE user_id = ?", [$uid]),
        'attendance_logs'            => $n("SELECT COUNT(*) FROM {s}.attendance_logs WHERE member_id = ?"),
        'payments'                   => $n("SELECT COUNT(*) FROM {s}.payments WHERE member_id = ?"),
        'payments total (centavos)'  => (int)round(100 * (float)scalar("SELECT COALESCE(SUM(amount), 0) FROM $s.payments WHERE member_id = ?", [$memberId])),
        'sessions'                   => $n("SELECT COUNT(*) FROM {s}.sessions WHERE member_id = ?"),
        'session_ratings'            => $n("SELECT COUNT(*) FROM {s}.session_ratings WHERE member_id = ?"),
        'gym_sentiment'              => $n("SELECT COUNT(*) FROM {s}.gym_sentiment WHERE member_id = ?"),
        'workout_programs'           => $n("SELECT COUNT(*) FROM {s}.workout_programs WHERE member_id = ?"),
        'workout_days'               => $n("SELECT COUNT(*) FROM {s}.workout_days wd JOIN {s}.workout_programs wp ON wp.program_id = wd.program_id WHERE wp.member_id = ?"),
        'exercise_logs'              => $n("SELECT COUNT(*) FROM {s}.exercise_logs WHERE member_id = ?"),
        'exercise_performance_history' => $n("SELECT COUNT(*) FROM {s}.exercise_performance_history WHERE member_id = ?"),
        'workout_session_logs'       => $n("SELECT COUNT(*) FROM {s}.workout_session_logs WHERE member_id = ?"),
        'member_workout_cycles'      => $n("SELECT COUNT(*) FROM {s}.member_workout_cycles WHERE member_id = ?"),
        'member_weight_logs'         => $n("SELECT COUNT(*) FROM {s}.member_weight_logs WHERE member_id = ?"),
        'progress_milestones'        => $n("SELECT COUNT(*) FROM {s}.progress_milestones WHERE member_id = ?"),
        'conversations'              => $n("SELECT COUNT(*) FROM {s}.conversations WHERE member_id = ?"),
        'chat_messages'              => $n("SELECT COUNT(*) FROM {s}.chat_messages cm JOIN {s}.conversations c ON c.conversation_id = cm.conversation_id WHERE c.member_id = ?"),
        'notifications'              => $n("SELECT COUNT(*) FROM {s}.notifications WHERE user_id = ?", [$uid]),
        'membership_notice_log'      => $n("SELECT COUNT(*) FROM {s}.membership_notice_log WHERE member_id = ?"),
        'member_health_declarations' => $n("SELECT COUNT(*) FROM {s}.member_health_declarations WHERE member_id = ?"),
        'member_terms_acceptances'   => $n("SELECT COUNT(*) FROM {s}.member_terms_acceptances WHERE member_id = ?"),
        'member_guardians'           => $n("SELECT COUNT(*) FROM {s}.member_guardians WHERE member_id = ?"),
        'document files (member_docs)' => is_dir($docsDir) ? count(glob($docsDir . '/*.pdf') ?: []) : 0,
    ];
}

/**
 * Text TCPDF drew with a Unicode font is stored UTF-16BE inside Flate streams.
 * True when $needle appears in any decompressed stream of the PDF.
 */
function demoPdfHasText(string $file, array $needles): array {
    $raw = (string)file_get_contents($file);
    $found = array_fill_keys($needles, false);
    $want = [];
    foreach ($needles as $t) $want[$t] = mb_convert_encoding($t, 'UTF-16BE', 'UTF-8');
    if (!preg_match_all('/stream\r?\n/', $raw, $mm, PREG_OFFSET_CAPTURE)) return $found;
    foreach ($mm[0] as [$tok, $pos]) {
        $start = $pos + strlen($tok);
        $end = strpos($raw, 'endstream', $start);
        if ($end === false) continue;
        $data = @gzuncompress(substr($raw, $start, $end - $start));
        if ($data === false) continue;
        foreach ($want as $t => $enc) if (!$found[$t] && (strpos($data, $enc) !== false || strpos($data, $t) !== false)) $found[$t] = true;
        if (!in_array(false, $found, true)) break;
    }
    return $found;
}

/** Opens a PDF with FPDI (the parser the app uses for its template) and returns its page count, or 0. */
function demoPdfPageCount(string $file): int {
    static $loaded = false;
    if (!$loaded) { require_once JC_ROOT . '/includes/registration_pdf_document.php'; $loaded = true; }
    try {
        $pdf = new JcMemberPdfDocument();
        return (int)$pdf->setSourceFile($file);
    } catch (Throwable $e) {
        return 0;
    }
}
