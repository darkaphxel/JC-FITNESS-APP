<?php
// ============================================================
// PROJECT MANAGER — Gym Sentiment Excel Export
// Place in: E:\xampp\htdocs\JC\project_manager\gym_sentiment_export.php
//
// Downloadable, formatted .xlsx report, opened from the Export button on
// Feedback & Ratings → Gym Sentiment (gym_sentiment.php, via the shell's
// #fiExportModal) — an offline mirror of the feedback pages: gym trend,
// trainer composite scores, themes and the suspicious queue.
// Built with SimpleXLSXGen (pure-PHP, no ext-zip required — this XAMPP
// install has ext-zip disabled, only ext-zlib is available, which is
// what SimpleXLSXGen uses instead).
//
// Sheets:
//   1. Summary            — This Week / This Month / Selected Period KPIs
//   2. Weekly Trend        — last 8 ISO weeks (matches the on-screen table)
//   3. Monthly Trend        — last 12 calendar months (history the dashboard
//                              doesn't show — this is the "other months" view)
//   4. Negative Feedback   — written gym feedback, sentiment_label = Negative
//   5. Positive Feedback   — written gym feedback, sentiment_label = Positive
//   6. Trainer Performance — same roster/composite-score/30-day-delta data as
//                              the "Trainer Performance" tab (trainer_rankings)
//   7. Top Themes          — recurring compliment/complaint themes + category
//                              averages for gym feedback AND trainer feedback,
//                              same recency-weighted ranking as "Themes & Alerts"
//   8. Suspicious Queue    — flagged trainer + gym feedback, gym-wide like the
//                              live queue (deliberately NOT branch-filtered —
//                              see the sheet's own note)
//
// Filters (GET): branch_id, period (this_week|this_month|last_3_months|
// last_6_months|last_12_months|this_year|all_time|custom), date_from,
// date_to (for period=custom). Branch/period scope the KPI rows, the two
// feedback-detail sheets, Trainer Performance, and Top Themes; the trend
// sheets always show their fixed lookback window (8 weeks / 12 months),
// and Suspicious Queue always shows the full live queue, for consistent
// context regardless of the export's own filters.
// ============================================================
ob_start();
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/feedback_intelligence.php';
require_once '../includes/trainer_performance_functions.php';
require_once '../vendor/autoload.php';
ob_end_clean();

use Shuchkin\SimpleXLSXGen;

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

$db      = Database::getInstance();
$sess    = Session::getInstance();
$user_id = $sess->getUserId();

// ── style helpers (SimpleXLSXGen reads a tiny pseudo-HTML dialect out of
//    string cell values: <style bgcolor="" color="" nf="" >, <b>, <center>,
//    <wraptext>, etc. — see vendor/shuchkin/simplexlsxgen) ──────────────
function gxStyled($text, array $opts = []) {
    $attrs = [];
    if (!empty($opts['bg'])) $attrs[] = 'bgcolor="' . $opts['bg'] . '"';
    if (!empty($opts['fg'])) $attrs[] = 'color="' . $opts['fg'] . '"';
    if (!empty($opts['nf'])) $attrs[] = 'nf="' . $opts['nf'] . '"';
    $open  = $attrs ? '<style ' . implode(' ', $attrs) . '>' : '';
    $close = $attrs ? '</style>' : '';
    $b1 = !empty($opts['bold']) ? '<b>' : ''; $b2 = !empty($opts['bold']) ? '</b>' : '';
    $align = !empty($opts['center']) ? '<center>' : '';
    return $open . $align . $b1 . $text . $b2 . $close;
}
// Free-text (user-written) values: neutralize literal < > so they can
// never be mistaken for style tags / silently stripped, then optionally
// wrap long multi-line text.
function gxText($v) {
    $v = str_replace(['<', '>'], ['＜', '＞'], (string)($v ?? ''));
    return strpos($v, "\n") !== false ? '<wraptext>' . $v : $v;
}
function gxStars($n) {
    $n = max(0, min(5, (int)$n));
    return gxStyled(str_repeat('★', $n) . str_repeat('☆', 5 - $n), ['fg' => 'B45309', 'center' => true]);
}
function gxSentimentCell($label) {
    if ($label === 'Positive') return gxStyled($label, ['bg' => 'D1FAE5', 'fg' => '047857', 'bold' => true, 'center' => true]);
    if ($label === 'Negative') return gxStyled($label, ['bg' => 'FEE2E2', 'fg' => 'B91C1C', 'bold' => true, 'center' => true]);
    if ($label === 'Neutral')  return gxStyled($label, ['bg' => 'F3F4F6', 'fg' => '6B7280', 'bold' => true, 'center' => true]);
    return gxStyled('Pending', ['bg' => 'FEF3C7', 'fg' => 'B45309', 'center' => true]);
}
function gxHeaderRow(array $labels) {
    return array_map(function ($l) { return gxStyled($l, ['bg' => '1F2937', 'fg' => 'FFFFFF', 'bold' => true, 'center' => true]); }, $labels);
}
// A real Excel date cell (sortable/filterable), custom-formatted. Passing a
// plain 'Y-m-d' string through gxStyled() with an nf override does NOT work —
// SimpleXLSXGen's nf handling takes priority over its own date auto-detect
// and treats the string as an already-numeric value, leaving the literal
// text in <v> (an invalid, non-numeric "numeric" cell). Pre-computing the
// Excel date serial ourselves (via the library's own date2excel()) and
// passing THAT as the styled string sidesteps the auto-detect entirely.
function gxDate($ymd, $fmt = 'yyyy-mm-dd') {
    if (!$ymd) return gxDash();
    $parts = array_map('intval', explode('-', substr($ymd, 0, 10)));
    $serial = SimpleXLSXGen::date2excel($parts[0], $parts[1], $parts[2]);
    return gxStyled((string)$serial, ['nf' => $fmt, 'center' => true]);
}
function gxTitle($text)    { return gxStyled($text, ['bg' => 'B91C1C', 'fg' => 'FFFFFF', 'bold' => true]); }
function gxSection($text)  { return gxStyled($text, ['bg' => 'E5E7EB', 'fg' => '111827', 'bold' => true]); }
function gxDash($opts = []) { return gxStyled('—', $opts + ['center' => true]); }
// In-cell "bar chart": colored block characters scaled to $value/$scaleMax,
// plus the formatted number. SimpleXLSXGen has no native chart-object support
// (see file header) — this is a real visual the instant the sheet opens
// instead, built from plain text so it renders identically in every Excel/
// LibreOffice/Sheets version with no formulas or drawing XML involved.
function gxBar($value, $scaleMax, $label, $color = '16A34A', $width = 20) {
    if ($value === null) return gxDash(['fg' => $color]);
    $filled = $scaleMax > 0 ? (int)round($width * max(0, min($scaleMax, $value)) / $scaleMax) : 0;
    $filled = max(0, min($width, $filled));
    $bar = str_repeat('█', $filled) . str_repeat('░', $width - $filled);
    return gxStyled($bar . '  ' . $label, ['fg' => $color]);
}
// Single-cell "line chart": height-varying blocks (▁▂▃▄▅▆▇█) trace a trend
// shape across a whole series in one cell — the closest SimpleXLSXGen-only
// equivalent of a sparkline/line chart, since it has no chart-object support.
function gxSparkline(array $values, $min, $max) {
    $blocks = ['▁', '▂', '▃', '▄', '▅', '▆', '▇', '█'];
    $out = '';
    foreach ($values as $v) {
        if ($v === null) { $out .= ' '; continue; }
        $ratio = $max > $min ? max(0, min(1, ($v - $min) / ($max - $min))) : 0;
        $out .= $blocks[(int)round($ratio * (count($blocks) - 1))];
    }
    return $out;
}
// Single-cell "pie chart": colored square emoji, each carrying its OWN fixed
// color regardless of the cell's text-color style — SimpleXLSXGen only
// supports one text color per cell (it does a single, non-repeating match on
// <style color="">, not per-run rich text), so this is the only way to get a
// multi-color proportion breakdown inside one cell instead of separate bars.
function gxProportionBar($pos, $neu, $neg, $width = 12) {
    $total = $pos + $neu + $neg;
    if ($total <= 0) return gxDash();
    $posW = (int)round($width * $pos / $total);
    $negW = (int)round($width * $neg / $total);
    $neuW = max(0, $width - $posW - $negW);
    return str_repeat('🟩', $posW) . str_repeat('⬜', $neuW) . str_repeat('🟥', $negW);
}

try {
    // ── filters ──────────────────────────────────────────────────────
    $branch_id = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;

    $period = $_GET['period'] ?? 'last_3_months';
    $validPeriods = ['this_week', 'this_month', 'last_3_months', 'last_6_months', 'last_12_months', 'this_year', 'all_time', 'custom'];
    if (!in_array($period, $validPeriods, true)) $period = 'last_3_months';

    $today = date('Y-m-d');
    $this_week_start = date('Y-m-d', strtotime(date('o') . '-W' . date('W') . '-1'));
    switch ($period) {
        case 'this_week':
            $period_start = $this_week_start; $period_end = $today;
            $period_label = 'This Week';
            break;
        case 'this_month':
            $period_start = date('Y-m-01'); $period_end = $today;
            $period_label = 'This Month (' . date('F Y') . ')';
            break;
        case 'last_6_months':
            $period_start = date('Y-m-d', strtotime('-6 months')); $period_end = $today;
            $period_label = 'Last 6 Months';
            break;
        case 'last_12_months':
            $period_start = date('Y-m-d', strtotime('-12 months')); $period_end = $today;
            $period_label = 'Last 12 Months';
            break;
        case 'this_year':
            $period_start = date('Y-01-01'); $period_end = $today;
            $period_label = 'This Year (' . date('Y') . ')';
            break;
        case 'all_time':
            $period_start = '2000-01-01'; $period_end = $today;
            $period_label = 'All Time';
            break;
        case 'custom':
            $df = $_GET['date_from'] ?? ''; $dt = $_GET['date_to'] ?? '';
            $period_start = preg_match('/^\d{4}-\d{2}-\d{2}$/', $df) ? $df : date('Y-m-d', strtotime('-3 months'));
            $period_end   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt) ? $dt : $today;
            if ($period_start > $period_end) { $tmp = $period_start; $period_start = $period_end; $period_end = $tmp; }
            $period_label = 'Custom (' . $period_start . ' to ' . $period_end . ')';
            break;
        case 'last_3_months':
        default:
            $period_start = date('Y-m-d', strtotime('-3 months')); $period_end = $today;
            $period_label = 'Last 3 Months';
            break;
    }

    $branch_name = 'All Branches';
    if ($branch_id !== null) {
        $b = $db->query("SELECT branch_name FROM branches WHERE branch_id = :id")->bind(':id', $branch_id)->single();
        if ($b) $branch_name = $b['branch_name'];
    }

    $genName = '';
    $gu = $db->query("SELECT first_name, last_name FROM users WHERE user_id = :id")->bind(':id', $user_id)->single();
    if ($gu) $genName = trim($gu['first_name'] . ' ' . $gu['last_name']);

    // ── KPI stats helper (count, avg rating, sentiment split) ──────────
    function gxSentimentStats($db, $branch_id, $whereSql, $bindings) {
        $branchJoin = $branch_id !== null ? "JOIN members m2 ON gs.member_id = m2.member_id JOIN users u2 ON m2.user_id = u2.user_id" : "";
        $q = $db->query("
            SELECT COUNT(*) AS c,
                   ROUND(AVG(gs.rating), 2) AS avg_rating,
                   SUM(gs.sentiment_label = 'Positive') AS pos,
                   SUM(gs.sentiment_label = 'Negative') AS neg,
                   SUM(gs.sentiment_label IS NOT NULL)   AS scored
            FROM gym_sentiment gs
            {$branchJoin}
            WHERE {$whereSql}" . ($branch_id !== null ? " AND u2.branch_id = :branch_id" : "")
        );
        foreach ($bindings as $k => $v) $q->bind($k, $v);
        if ($branch_id !== null) $q->bind(':branch_id', $branch_id);
        return $q->single();
    }

    $amQ = $db->query("
        SELECT COUNT(*) AS c FROM members m JOIN users u ON m.user_id = u.user_id
        WHERE m.membership_status = 'Active'" . ($branch_id !== null ? " AND u.branch_id = :branch_id" : "")
    );
    if ($branch_id !== null) $amQ->bind(':branch_id', $branch_id);
    $activeMembers = (int)($amQ->single()['c'] ?? 0);

    $statsWeek   = gxSentimentStats($db, $branch_id, "gs.week_start = :ws", [':ws' => $this_week_start]);
    $statsMonth  = gxSentimentStats($db, $branch_id, "gs.created_at >= :ms", [':ms' => date('Y-m-01 00:00:00')]);
    $statsPeriod = gxSentimentStats($db, $branch_id, "gs.created_at BETWEEN :ps AND :pe", [':ps' => $period_start . ' 00:00:00', ':pe' => $period_end . ' 23:59:59']);

    function gxKpiValues($stats, $activeMembers) {
        $c      = (int)($stats['c'] ?? 0);
        $avg    = $stats['avg_rating'] !== null ? number_format((float)$stats['avg_rating'], 2) : null;
        $scored = (int)($stats['scored'] ?? 0);
        $pos    = (int)($stats['pos'] ?? 0);
        $neg    = (int)($stats['neg'] ?? 0);
        $neu    = max(0, $scored - $pos - $neg);
        $posPct = $scored > 0 ? round(100 * $pos / $scored, 1) : null;
        $negPct = $scored > 0 ? round(100 * $neg / $scored, 1) : null;
        $rate   = $activeMembers > 0 ? round(100 * $c / $activeMembers, 1) : null;
        return [
            gxStyled((string)$c, ['bg' => 'DBEAFE', 'fg' => '1D4ED8', 'bold' => true, 'center' => true]),
            $rate !== null   ? gxStyled($rate . '%', ['bg' => 'E5E7EB', 'fg' => '374151', 'bold' => true, 'center' => true]) : gxDash(),
            $avg !== null    ? gxStyled($avg, ['bg' => 'FEF3C7', 'fg' => 'B45309', 'bold' => true, 'center' => true]) : gxDash(),
            $posPct !== null ? gxStyled($posPct . '%', ['bg' => 'D1FAE5', 'fg' => '047857', 'bold' => true, 'center' => true]) : gxDash(),
            $negPct !== null ? gxStyled($negPct . '%', ['bg' => 'FEE2E2', 'fg' => 'B91C1C', 'bold' => true, 'center' => true]) : gxDash(),
            $scored > 0 ? gxProportionBar($pos, $neu, $neg) : gxDash(),
        ];
    }

    $kpiHeader = gxHeaderRow(['Responses', 'Response Rate', 'Avg Rating', 'Positive %', 'Negative %', 'Sentiment Split (🟩Pos ⬜Neu 🟥Neg)']);

    // Pulled up here (rather than down in "Sheet 2") so the Summary sheet's
    // sparkline section below can reuse the same 8-week fetch instead of
    // querying it twice.
    $weeks = fiWeeklyGymModerationBreakdown(8, $branch_id);
    $weeksAsc = array_reverse($weeks); // oldest -> newest, for a left-to-right sparkline
    $sparkRatingSeries = array_map(function ($w) { return $w['avg_rating'] !== null ? (float)$w['avg_rating'] : null; }, $weeksAsc);
    $sparkPosPctSeries = array_map(function ($w) {
        $sub = (int)$w['submissions'];
        return $sub > 0 ? round(100 * (int)$w['pos'] / $sub, 1) : null;
    }, $weeksAsc);

    // ── Sheet 1: Summary ────────────────────────────────────────────
    $summary = [];
    $merges  = [];
    $summary[] = [gxTitle('JC Fitness — Gym Sentiment Report')]; $merges[] = 'A1:F1';
    $summary[] = [gxStyled('Branch: ' . $branch_name . '   |   Report period: ' . $period_label . '   |   Generated ' . date('M d, Y g:i A') . ($genName ? ' by ' . $genName : ''), ['fg' => '6B7280'])]; $merges[] = 'A2:F2';
    $summary[] = [];
    $weekEnd = date('M d', strtotime($this_week_start . ' +6 days'));
    $summary[] = [gxSection('This Week (' . date('M d', strtotime($this_week_start)) . ' – ' . $weekEnd . ')')]; $merges[] = 'A4:F4';
    $summary[] = $kpiHeader;
    $summary[] = gxKpiValues($statsWeek, $activeMembers);
    $summary[] = [];
    $summary[] = [gxSection('This Month (' . date('F Y') . ')')]; $merges[] = 'A8:F8';
    $summary[] = $kpiHeader;
    $summary[] = gxKpiValues($statsMonth, $activeMembers);
    $summary[] = [];
    $summary[] = [gxSection('Selected Period — ' . $period_label . ' (' . $period_start . ' to ' . $period_end . ')')]; $merges[] = 'A12:F12';
    $summary[] = $kpiHeader;
    $summary[] = gxKpiValues($statsPeriod, $activeMembers);
    $summary[] = [];
    $summary[] = [gxSection('About This Report')]; $merges[] = 'A16:F16';
    $summary[] = [gxText("Positive / Negative are ML-classified sentiment labels applied to each member's written feedback.\nSee the \"Weekly Trend\" and \"Monthly Trend\" sheets for history beyond the current week, and the \"Negative Feedback\" / \"Positive Feedback\" sheets for the underlying written comments.")];
    $merges[] = 'A17:F20';

    // "Charts" — SimpleXLSXGen has no chart-object support at all (see file
    // header), so these are the closest same-cell equivalents: a sparkline
    // (line-chart shape) and, on the KPI rows above, a colored-emoji
    // proportion bar (pie-chart substitute — see gxProportionBar()).
    while (count($summary) < 20) { $summary[] = []; } // clear the "About This Report" merge's reserved rows (17:20) before appending
    $summary[] = [gxSection('Recent Trend — last ' . count($weeksAsc) . ' weeks, oldest → newest')];
    $merges[] = 'A' . count($summary) . ':F' . count($summary);
    $summary[] = [
        gxStyled('Avg Rating (0–5 ★)', ['bold' => true]),
        gxStyled($sparkRatingSeries ? gxSparkline($sparkRatingSeries, 0, 5) : '—', ['fg' => 'B45309']),
    ];
    $merges[] = 'B' . count($summary) . ':F' . count($summary);
    $summary[] = [
        gxStyled('Positive % (0–100%)', ['bold' => true]),
        gxStyled($sparkPosPctSeries ? gxSparkline($sparkPosPctSeries, 0, 100) : '—', ['fg' => '16A34A']),
    ];
    $merges[] = 'B' . count($summary) . ':F' . count($summary);

    // ── Sheet 2: Weekly Trend (fixed 8-week window, matches on-screen table) ──
    $weeklyRows = [gxHeaderRow(['Week Starting', 'Responses', 'Avg Rating', 'Positive', 'Neutral', 'Negative', 'Positive %', 'Negative %', 'Pending ML', 'Rating Trend', 'Sentiment Trend'])];
    foreach ($weeks as $w) {
        $sub = (int)$w['submissions']; $pos = (int)$w['pos']; $neu = (int)$w['neu']; $neg = (int)$w['neg']; $pend = (int)$w['pending_ml'];
        $posPct = $sub > 0 ? round(100 * $pos / $sub, 1) : null;
        $negPct = $sub > 0 ? round(100 * $neg / $sub, 1) : null;
        $avgRating = $w['avg_rating'] !== null ? (float)$w['avg_rating'] : null;
        $weeklyRows[] = [
            gxDate($w['week_start']),
            gxStyled((string)$sub, ['center' => true]),
            $avgRating !== null ? gxStyled(number_format($avgRating, 2), ['center' => true]) : gxDash(),
            gxStyled((string)$pos, $pos > 0 ? ['bg' => 'D1FAE5', 'fg' => '047857', 'bold' => true, 'center' => true] : ['center' => true]),
            gxStyled((string)$neu, ['center' => true]),
            gxStyled((string)$neg, $neg > 0 ? ['bg' => 'FEE2E2', 'fg' => 'B91C1C', 'bold' => true, 'center' => true] : ['center' => true]),
            $posPct !== null ? gxStyled($posPct . '%', ['center' => true]) : gxDash(),
            $negPct !== null ? gxStyled($negPct . '%', ['center' => true]) : gxDash(),
            gxStyled((string)$pend, $pend > 0 ? ['bg' => 'FEF3C7', 'fg' => 'B45309', 'bold' => true, 'center' => true] : ['center' => true]),
            gxBar($avgRating, 5, $avgRating !== null ? number_format($avgRating, 2) : '—', 'B45309'),
            gxBar($posPct, 100, $posPct !== null ? $posPct . '%' : '—', '16A34A'),
        ];
    }
    if (count($weeklyRows) === 1) $weeklyRows[] = [gxText('No gym sentiment submissions in the last 8 weeks.')];

    // ── Sheet 3: Monthly Trend (fixed 12-month window — the "other months" view) ──
    $months = fiMonthlyGymModerationBreakdown(12, $branch_id);
    $monthlyRows = [gxHeaderRow(['Month', 'Responses', 'Avg Rating', 'Positive', 'Neutral', 'Negative', 'Positive %', 'Negative %', 'Pending ML', 'Rating Trend', 'Sentiment Trend'])];
    foreach ($months as $m) {
        $sub = (int)$m['submissions']; $pos = (int)$m['pos']; $neu = (int)$m['neu']; $neg = (int)$m['neg']; $pend = (int)$m['pending_ml'];
        $posPct = $sub > 0 ? round(100 * $pos / $sub, 1) : null;
        $negPct = $sub > 0 ? round(100 * $neg / $sub, 1) : null;
        $avgRating = $m['avg_rating'] !== null ? (float)$m['avg_rating'] : null;
        $monthlyRows[] = [
            gxDate($m['month_start'], 'mmm yyyy'),
            gxStyled((string)$sub, ['center' => true]),
            $avgRating !== null ? gxStyled(number_format($avgRating, 2), ['center' => true]) : gxDash(),
            gxStyled((string)$pos, $pos > 0 ? ['bg' => 'D1FAE5', 'fg' => '047857', 'bold' => true, 'center' => true] : ['center' => true]),
            gxStyled((string)$neu, ['center' => true]),
            gxStyled((string)$neg, $neg > 0 ? ['bg' => 'FEE2E2', 'fg' => 'B91C1C', 'bold' => true, 'center' => true] : ['center' => true]),
            $posPct !== null ? gxStyled($posPct . '%', ['center' => true]) : gxDash(),
            $negPct !== null ? gxStyled($negPct . '%', ['center' => true]) : gxDash(),
            gxStyled((string)$pend, $pend > 0 ? ['bg' => 'FEF3C7', 'fg' => 'B45309', 'bold' => true, 'center' => true] : ['center' => true]),
            gxBar($avgRating, 5, $avgRating !== null ? number_format($avgRating, 2) : '—', 'B45309'),
            gxBar($posPct, 100, $posPct !== null ? $posPct . '%' : '—', '16A34A'),
        ];
    }
    if (count($monthlyRows) === 1) $monthlyRows[] = [gxText('No gym sentiment submissions in the last 12 months.')];

    // ── Sheets 4 & 5: written feedback detail, scoped to the selected period ──
    function gxFeedbackRows($db, $branch_id, $sentiment, $period_start, $period_end) {
        $branchWhere = $branch_id !== null ? "AND u.branch_id = :branch_id" : "";
        // Gym check-ins are anonymous to staff (includes/gym_feedback.php): a reference, never a name
        $q = $db->query("
            SELECT DATE(gs.created_at) AS entry_date, gs.week_start, gs.rating, gs.feedback, gs.suggestions,
                   gs.sentiment_label, gs.sentiment_score, gs.is_suspicious, gs.suspicious_reasons,
                   gs.gym_sentiment_id, b.branch_name
            FROM gym_sentiment gs
            JOIN members m ON gs.member_id = m.member_id
            JOIN users u   ON m.user_id    = u.user_id
            LEFT JOIN branches b ON u.branch_id = b.branch_id
            WHERE gs.sentiment_label = :sent
              AND gs.created_at BETWEEN :ps AND :pe
              {$branchWhere}
            ORDER BY gs.created_at DESC
            LIMIT 3000
        ")->bind(':sent', $sentiment)->bind(':ps', $period_start . ' 00:00:00')->bind(':pe', $period_end . ' 23:59:59');
        if ($branch_id !== null) $q->bind(':branch_id', $branch_id);
        return $q->resultSet();
    }
    function gxFeedbackSheetRows($items, $emptyMsg) {
        $rows = [gxHeaderRow(['Date', 'Week Of', 'Branch', 'Ref', 'Rating', 'Sentiment', 'ML Score', 'Suspicious', 'Feedback', 'Suggestions'])];
        foreach ($items as $f) {
            $rows[] = [
                gxDate($f['entry_date']),
                gxDate($f['week_start']),
                gxText($f['branch_name'] ?: '—'),
                gxText('FB-' . str_pad((string)(int)$f['gym_sentiment_id'], 5, '0', STR_PAD_LEFT)),
                gxStars((int)$f['rating']),
                gxSentimentCell($f['sentiment_label']),
                $f['sentiment_score'] !== null ? gxStyled(number_format((float)$f['sentiment_score'] * 100, 1) . '%', ['center' => true]) : gxDash(),
                (int)($f['is_suspicious'] ?? 0) === 1 ? gxStyled('Flagged: ' . str_replace('_', ' ', (string)$f['suspicious_reasons']), ['bg' => 'FEF3C7', 'fg' => 'B45309']) : 'No',
                gxText($f['feedback'] ?: ''),
                gxText($f['suggestions'] ?: ''),
            ];
        }
        if (count($rows) === 1) $rows[] = [gxText($emptyMsg)];
        return $rows;
    }
    $negativeFeedback = gxFeedbackRows($db, $branch_id, 'Negative', $period_start, $period_end);
    $positiveFeedback = gxFeedbackRows($db, $branch_id, 'Positive', $period_start, $period_end);
    $negRows = gxFeedbackSheetRows($negativeFeedback, 'No negative feedback for the selected branch/period.');
    $posRows = gxFeedbackSheetRows($positiveFeedback, 'No positive feedback for the selected branch/period.');

    // ── Sheet 6: Trainer Performance (same roster + composite score + 30-day
    // delta as the "Trainer Performance" tab's trainer_rankings action) ──────
    // Base roster + cached trainer_ratings via the shared helper —
    // composite_30d_ago isn't part of that helper's shape, so it stays a
    // separate targeted query, merged onto the roster below by trainer_id
    // (same split used by rating_admin_api.php's trainer_rankings action).
    $trainerRows = getActiveTrainerMetrics($branch_id);

    $snapQ = $db->query("
        SELECT t.trainer_id,
               (SELECT tps.composite_score FROM trainer_performance_snapshots tps
                WHERE tps.trainer_id = t.trainer_id AND tps.snapshot_date <= CURDATE() - INTERVAL 30 DAY
                ORDER BY tps.snapshot_date DESC LIMIT 1) AS composite_30d_ago
        FROM trainers t
        WHERE t.is_active = 1" . ($branch_id !== null ? " AND t.branch_id = :branch_id" : "") . "
    ");
    if ($branch_id !== null) $snapQ->bind(':branch_id', $branch_id);
    $composite30dByTrainer = array_column($snapQ->resultSet(), 'composite_30d_ago', 'trainer_id');
    foreach ($trainerRows as &$trRow) {
        $trRow['composite_30d_ago'] = $composite30dByTrainer[$trRow['trainer_id']] ?? null;
    }
    unset($trRow);

    $trainerSheetRows = [gxHeaderRow(['Trainer', 'Branch', 'Composite Score', 'Avg ★', 'Total Reviews', 'Score 30d Ago', 'Δ 30d', 'Last Calculated'])];
    foreach ($trainerRows as $t) {
        $composite = $t['composite_score'] !== null ? (float)$t['composite_score'] : null;
        $prior     = $t['composite_30d_ago'] !== null ? (float)$t['composite_30d_ago'] : null;
        $delta     = ($composite !== null && $prior !== null) ? round($composite - $prior, 2) : null;
        if ($delta === null) {
            $deltaCell = gxDash();
        } else {
            $deltaOpts = $delta > 0 ? ['bg' => 'D1FAE5', 'fg' => '047857', 'bold' => true]
                       : ($delta < 0 ? ['bg' => 'FEE2E2', 'fg' => 'B91C1C', 'bold' => true] : []);
            $deltaCell = gxStyled(($delta > 0 ? '+' : '') . number_format($delta, 2), $deltaOpts + ['center' => true]);
        }
        $trainerSheetRows[] = [
            gxText($t['trainer_name']),
            gxText($t['branch_name'] ?: '—'),
            $composite !== null ? gxStyled(number_format($composite, 2), ['bg' => 'FEF3C7', 'fg' => 'B45309', 'bold' => true, 'center' => true]) : gxDash(),
            $t['avg_star_rating'] !== null ? gxStyled(number_format((float)$t['avg_star_rating'], 2), ['center' => true]) : gxDash(),
            gxStyled((string)((int)($t['total_reviews'] ?? 0)), ['center' => true]),
            $prior !== null ? gxStyled(number_format($prior, 2), ['center' => true]) : gxDash(),
            $deltaCell,
            // Absolute timestamp rather than relative time — unlike the
            // on-screen "as of Nh ago" notes elsewhere, this file gets
            // downloaded and may be reopened days later, when a relative
            // value would read as stale/wrong rather than just old.
            $t['last_calculated'] ? gxText(date('M j, Y g:i A', strtotime($t['last_calculated']))) : gxDash(),
        ];
    }
    if (count($trainerSheetRows) === 1) $trainerSheetRows[] = [gxText('No active trainers for the selected branch.')];

    // ── Sheet 7: Top Themes (mirrors "Themes & Alerts": recurring compliment/
    // complaint themes ranked by recency-weighted mentions, plus per-category
    // averages — for gym feedback AND trainer feedback, same as the two
    // top_themes scope calls the dashboard makes) ─────────────────────────
    $gymThemeAgg = fiAggregateGymFeedback($period_start, $period_end, $branch_id);

    $trnBranchJoin  = $branch_id !== null ? "JOIN trainers tt ON sr.trainer_id = tt.trainer_id" : "";
    $trnBranchWhere = $branch_id !== null ? "AND tt.branch_id = :branch_id" : "";
    $trnThemeQ = $db->query("
        SELECT sr.rating, sr.member_id, sr.rated_at AS entry_date,
               sr.rating_communication   AS communication,
               sr.rating_professionalism AS professionalism,
               sr.rating_knowledge       AS knowledge,
               sr.rating_motivation      AS motivation,
               sr.rating_effectiveness   AS effectiveness,
               sr.rating_punctuality     AS punctuality,
               sr.rating_safety          AS safety,
               sr.would_recommend, sr.feedback, sr.sentiment_label, sr.emotion_label
        FROM session_ratings sr {$trnBranchJoin}
        WHERE sr.rated_at >= :start AND sr.rated_at < DATE_ADD(:end, INTERVAL 1 DAY) AND sr.is_hidden = 0
        {$trnBranchWhere}
    ")->bind(':start', $period_start)->bind(':end', $period_end);
    if ($branch_id !== null) $trnThemeQ->bind(':branch_id', $branch_id);
    $trainerThemeAgg = fiBuildAggregate($trnThemeQ->resultSet(), FI_TRAINER_THEMES, $period_start, $period_end);

    function gxAppendThemeSection(array &$rows, array &$merges, array $agg, $label) {
        $rows[] = [gxSection($label . ' — Category Averages')]; $merges[] = 'A' . count($rows) . ':E' . count($rows);
        $hasAvg = false;
        foreach ($agg['category_averages'] as $theme => $avg) {
            if ($avg === null) continue;
            $hasAvg = true;
            $opts = $avg >= 4.0 ? ['bg' => 'D1FAE5', 'fg' => '047857', 'bold' => true]
                  : ($avg <= 3.0 ? ['bg' => 'FEE2E2', 'fg' => 'B91C1C', 'bold' => true] : []);
            $rows[] = [gxText(fiThemeLabel($theme)), gxStyled(number_format($avg, 2), $opts + ['center' => true])];
        }
        if (!$hasAvg) $rows[] = [gxText('Not enough rated categories yet.')];
        $rows[] = [];

        $rows[] = [gxSection($label . ' — Recurring Themes (' . $agg['volume'] . ' responses this period)')];
        $merges[] = 'A' . count($rows) . ':E' . count($rows);
        $rows[] = gxHeaderRow(['Type', 'Theme', 'Mentions', 'Members', 'Recency Score']);
        if (!$agg['recurring_compliments'] && !$agg['recurring_complaints']) {
            $rows[] = [gxText('No recurring themes detected in this period.')];
        }
        foreach ($agg['recurring_compliments'] as $it) {
            $rows[] = [
                gxStyled('Compliment', ['bg' => 'D1FAE5', 'fg' => '047857', 'bold' => true, 'center' => true]),
                gxText($it['label']),
                gxStyled((string)$it['count'], ['center' => true]),
                gxStyled((string)$it['members'], ['center' => true]),
                gxStyled(number_format($it['score'], 2), ['center' => true]),
            ];
        }
        foreach ($agg['recurring_complaints'] as $it) {
            $rows[] = [
                gxStyled('Complaint', ['bg' => 'FEE2E2', 'fg' => 'B91C1C', 'bold' => true, 'center' => true]),
                gxText($it['label']),
                gxStyled((string)$it['count'], ['center' => true]),
                gxStyled((string)$it['members'], ['center' => true]),
                gxStyled(number_format($it['score'], 2), ['center' => true]),
            ];
        }
        $rows[] = [];
    }

    $themesRows = []; $themeMerges = [];
    $themesRows[] = [gxTitle('JC Fitness — Top Feedback Themes')];
    $themeMerges[] = 'A' . count($themesRows) . ':E' . count($themesRows);
    $themesRows[] = [gxStyled('Branch: ' . $branch_name . '   |   Period: ' . $period_label . '   |   Generated ' . date('M d, Y g:i A') . ($genName ? ' by ' . $genName : ''), ['fg' => '6B7280'])];
    $themeMerges[] = 'A' . count($themesRows) . ':E' . count($themesRows);
    $themesRows[] = [];
    gxAppendThemeSection($themesRows, $themeMerges, $gymThemeAgg, 'Gym Feedback');
    gxAppendThemeSection($themesRows, $themeMerges, $trainerThemeAgg, 'Trainer Feedback');

    // ── Sheet 8: Suspicious Queue (mirrors "Suspicious Queue": flagged
    // trainer + gym feedback. Deliberately gym-wide, NOT scoped to the
    // export's branch filter — same rule the live queue follows, so a
    // flagged item never silently drops out of view; branch is shown as a
    // column instead) ───────────────────────────────────────────────────
    $suspiciousTrainer = $db->query("
        SELECT 'Trainer' AS source, sr.rating, sr.feedback, sr.suspicious_reasons,
               sr.suspicious_reviewed_at,
               DATE_FORMAT(sr.rated_at, '%b %d, %Y %h:%i %p') AS submitted_at,
               CONCAT(u.first_name, ' ', u.last_name) AS member_name,
               CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name,
               b.branch_name
        FROM session_ratings sr
        JOIN members m ON sr.member_id = m.member_id JOIN users u ON m.user_id = u.user_id
        JOIN trainers t ON sr.trainer_id = t.trainer_id JOIN users tu ON t.user_id = tu.user_id
        LEFT JOIN branches b ON t.branch_id = b.branch_id
        WHERE sr.is_suspicious = 1
        ORDER BY sr.suspicious_reviewed_at IS NULL DESC, sr.rated_at DESC
        LIMIT 100
    ")->resultSet();
    // gym check-ins are anonymous to staff: the reference, and the date without the time
    $suspiciousGym = $db->query("
        SELECT 'Gym' AS source, gs.rating, gs.feedback, gs.suspicious_reasons,
               gs.suspicious_reviewed_at,
               DATE_FORMAT(gs.created_at, '%b %d, %Y') AS submitted_at,
               CONCAT('Anonymous · FB-', LPAD(gs.gym_sentiment_id, 5, '0')) AS member_name,
               NULL AS trainer_name,
               b.branch_name
        FROM gym_sentiment gs
        JOIN members m ON gs.member_id = m.member_id JOIN users u ON m.user_id = u.user_id
        LEFT JOIN branches b ON u.branch_id = b.branch_id
        WHERE gs.is_suspicious = 1
        ORDER BY gs.suspicious_reviewed_at IS NULL DESC, gs.created_at DESC
        LIMIT 100
    ")->resultSet();
    $suspiciousItems = array_merge($suspiciousTrainer, $suspiciousGym);

    $suspiciousRows = [gxHeaderRow(['Source', 'Submitted', 'Branch', 'Member', 'Trainer', 'Rating', 'Status', 'Reasons', 'Feedback'])];
    foreach ($suspiciousItems as $it) {
        $suspiciousRows[] = [
            gxStyled($it['source'], $it['source'] === 'Trainer'
                ? ['bg' => 'DBEAFE', 'fg' => '1D4ED8', 'bold' => true, 'center' => true]
                : ['bg' => 'F3E8FF', 'fg' => '7E22CE', 'bold' => true, 'center' => true]),
            gxText($it['submitted_at']),
            gxText($it['branch_name'] ?: '—'),
            gxText($it['member_name']),
            gxText($it['trainer_name'] ?: '—'),
            gxStars((int)$it['rating']),
            $it['suspicious_reviewed_at'] !== null
                ? gxStyled('Reviewed', ['bg' => 'D1FAE5', 'fg' => '047857', 'bold' => true, 'center' => true])
                : gxStyled('Pending', ['bg' => 'FEF3C7', 'fg' => 'B45309', 'bold' => true, 'center' => true]),
            gxText(str_replace('_', ' ', (string)$it['suspicious_reasons'])),
            gxText($it['feedback'] ?: ''),
        ];
    }
    if (count($suspiciousRows) === 1) $suspiciousRows[] = [gxText('No suspicious feedback flagged.')];

    // ── assemble workbook ────────────────────────────────────────────
    $xlsx = SimpleXLSXGen::create('Gym Sentiment Report');
    if ($genName) $xlsx->setAuthor($genName);
    $xlsx->setCompany('JC Fitness')->setSubject('Gym Sentiment Report — ' . $branch_name . ' — ' . $period_label);

    $xlsx->addSheet($summary, 'Summary');
    foreach ($merges as $m) { $xlsx->mergeCells($m); }
    $xlsx->setColWidth('A:E', 22)->setColWidth('F', 34);

    $xlsx->addSheet($weeklyRows, 'Weekly Trend');
    $xlsx->setColWidth('A', 14)->setColWidth('B:I', 11)->setColWidth('J:K', 26)
         ->freezePanes('A2')->autoFilter('A1:K' . count($weeklyRows));

    $xlsx->addSheet($monthlyRows, 'Monthly Trend');
    $xlsx->setColWidth('A', 14)->setColWidth('B:I', 11)->setColWidth('J:K', 26)
         ->freezePanes('A2')->autoFilter('A1:K' . count($monthlyRows));

    $xlsx->addSheet($negRows, 'Negative Feedback');
    $xlsx->setColWidth('A', 12)->setColWidth('B', 12)->setColWidth('C', 16)->setColWidth('D', 20)
         ->setColWidth('E', 10)->setColWidth('F', 12)->setColWidth('G', 10)->setColWidth('H', 24)
         ->setColWidth('I', 55)->setColWidth('J', 40)
         ->freezePanes('A2')->autoFilter('A1:J' . count($negRows));

    $xlsx->addSheet($posRows, 'Positive Feedback');
    $xlsx->setColWidth('A', 12)->setColWidth('B', 12)->setColWidth('C', 16)->setColWidth('D', 20)
         ->setColWidth('E', 10)->setColWidth('F', 12)->setColWidth('G', 10)->setColWidth('H', 24)
         ->setColWidth('I', 55)->setColWidth('J', 40)
         ->freezePanes('A2')->autoFilter('A1:J' . count($posRows));

    $xlsx->addSheet($trainerSheetRows, 'Trainer Performance');
    $xlsx->setColWidth('A', 22)->setColWidth('B', 16)->setColWidth('C', 15)->setColWidth('D', 9)
         ->setColWidth('E', 13)->setColWidth('F', 14)->setColWidth('G', 10)->setColWidth('H', 20)
         ->freezePanes('A2')->autoFilter('A1:H' . count($trainerSheetRows));

    $xlsx->addSheet($themesRows, 'Top Themes');
    foreach ($themeMerges as $m) { $xlsx->mergeCells($m); }
    $xlsx->setColWidth('A', 26)->setColWidth('B', 30)->setColWidth('C:E', 13);

    $xlsx->addSheet($suspiciousRows, 'Suspicious Queue');
    $xlsx->setColWidth('A', 10)->setColWidth('B', 18)->setColWidth('C', 16)->setColWidth('D', 20)
         ->setColWidth('E', 20)->setColWidth('F', 10)->setColWidth('G', 11)->setColWidth('H', 26)
         ->setColWidth('I', 55)
         ->freezePanes('A2')->autoFilter('A1:I' . count($suspiciousRows));

    $safeBranch = preg_replace('/[^A-Za-z0-9]+/', '', $branch_name) ?: 'AllBranches';
    $safePeriod = preg_replace('/[^A-Za-z0-9]+/', '', $period_label) ?: 'Period';
    $filename = "Gym_Sentiment_Report_{$safeBranch}_{$safePeriod}_" . date('Ymd_His') . '.xlsx';

    try { logActivity('EXPORT_GYM_SENTIMENT_REPORT', 'gym_sentiment', 0); } catch (Exception $e) { /* audit must never break the export */ }

    $xlsx->downloadAs($filename);
    exit;
} catch (Exception $e) {
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: text/plain');
    http_response_code(500);
    echo 'Could not generate the report: ' . $e->getMessage();
    exit;
}
