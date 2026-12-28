<?php
// ============================================================
// PROJECT MANAGER — Gym Sentiment
// Sidebar: Feedback & Ratings → Gym Sentiment (sibling: trainer_sentiment.php).
// Fragment loaded into the PM shell via loadContent(); the period pills and the
// branch select drive the whole page (GET range/from/to/branch_id, server-side).
// Live page: every filter change swaps the data-jc-part sections in place.
//   includes/feedback_view.php, source 'gym' — average rating + Positive /
//     Neutral / Negative tiles, sentiment over time, category breakdown (radar),
//     rating trend, themes, the gym feedback table
//   includes/pm_sentiment_tools.php — AI monthly summary (gym-wide), flagged gym
//     feedback, intelligence batch / summaries, Excel export
// Deep links: ?focus=flagged scrolls to the flagged queue; the feedback-table
// filters (fs, fr, q, theme, rs = reply status) work as on any feedback_view page;
// ?ticket=ID opens that check-in's conversation. Check-ins are anonymous to staff:
// replies go through gym_feedback_api.php (includes/gym_feedback.php).
// ============================================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/pm_sentiment_tools.php';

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
// ?ticket=ID opens that gym check-in's conversation once (one-shot: kept out of the page's own links)
$openTicket = (int)($_GET['ticket'] ?? 0);
unset($_GET['ticket']);

$P = pmsPeriod('gym_sentiment.php');
$df = $P['range']['from']; $dt = $P['range']['to'];
$pmsCfg = ['source' => 'gym', 'live' => 'pm-gym-sentiment', 'branch' => $P['branch'], 'branchLabel' => $P['branchLabel'],
           'from' => $df, 'to' => $dt, 'periodLabel' => rptDateRangeLabel($df, $dt), 'self' => jcUrl(),
           'focus' => ($_GET['focus'] ?? '') === 'flagged' ? 'flagged' : ''];
?>
<?php /* Live page (assets/js/jc-ui.js): period pills, branch, KPI tiles, themes and the feedback
         table's search / filters / sort / pages swap the data-jc-part sections in place. */ ?>
<div class="jc-page" data-jc-live="pm-gym-sentiment" data-jc-url="<?= jcE(jcUrl(['focus' => null])) ?>">

    <?= pmsHead('Gym Sentiment', rptFilterLine($P['bid'], $df, $dt), 'gym') ?>

    <?php
    $FV = ['df' => $df, 'dt' => $dt, 'bid' => $P['bid'], 'source' => 'gym',
           'periodLabel' => rptDateRangeLabel($df, $dt), 'periodBar' => $P['bar'],
           'beforeFeedback' => pmsSummaryCard('gym', [], (bool)$P['branch']),
           'flagged' => pmsFlaggedCard('gym'), 'openTicket' => $openTicket];
    include '../includes/feedback_view.php';
    ?>

    <?= pmsCfgPart($pmsCfg) ?>
</div>
<?= pmsScript($pmsCfg) ?>
