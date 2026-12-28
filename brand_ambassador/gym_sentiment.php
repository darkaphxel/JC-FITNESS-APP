<?php
// ============================================================
// BRAND AMBASSADOR — Gym Sentiment
// Sidebar: Feedback & Ratings → Gym Sentiment (sibling: trainer_sentiment.php).
// The PM page (project_manager/gym_sentiment.php) for the BA's OWN branch:
// includes/feedback_view.php in source mode 'gym' with bid = the session branch
// (never the request). Average rating, Positive / Neutral / Negative, sentiment
// over time, category breakdown (radar), rating trend, themes, the feedback table.
// Live page (data-jc-live): the period pills, KPI tiles, theme chips and the
// table's search / filters / sort / pages swap in place.
// GET: range=last_3|last_6|last_12|this_year|custom (+ from, to); table: q, fs, fr, rs (reply:
//      needs|replied|resolved), theme, sort, dir, page, per_page. The dashboard's "Gym feedback
//      to answer" tile opens range=custom (last 30 days) + rs=needs.
//      ticket=ID (the bell: a member wrote back) opens that conversation once.
// Check-ins are anonymous here; replies go through gym_feedback_api.php (includes/gym_feedback.php).
// ============================================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ba_sentiment_tools.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);
$branch_id = basBranch($session);
// a one-shot parameter: read it, then keep it out of every link the page builds
$openTicket = (int)($_GET['ticket'] ?? 0);
unset($_GET['ticket']);

$P = basPeriod('gym_sentiment.php');
$df = $P['from']; $dt = $P['to'];
$periodLabel = rptDateRangeLabel($df, $dt);
?>
<div class="jc-page" data-jc-live="ba-gym-sentiment" data-jc-url="<?= jcE(jcUrl()) ?>">

    <?= basHead('Gym Sentiment', rptBranchName($branch_id) . ' · ' . $periodLabel, ['trainer_sentiment.php', 'Trainer Sentiment']) ?>

    <?php
    $FV = ['df' => $df, 'dt' => $dt, 'bid' => $branch_id, 'source' => 'gym',
           'periodLabel' => $periodLabel, 'periodBar' => $P['bar'], 'openTicket' => $openTicket];
    include '../includes/feedback_view.php';
    ?>

</div>
