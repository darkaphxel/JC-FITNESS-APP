<?php
// BA Analytics page config — shared by analytics.php and analytics_export.php.
// The caller sets $BA_BRANCH_ID from the SESSION (never from the request)
// before including this. branch_locked = true means includes/analytics_*
// never read branch_id from GET/POST. No Branches tab for BA. Satisfaction is
// not an Analytics tab any more (same as PM): Feedback & Ratings → Gym /
// Trainer Sentiment covers it with the period filter and the feedback table.
if (!isset($BA_BRANCH_ID) || (int)$BA_BRANCH_ID <= 0) { http_response_code(403); exit('Forbidden'); }
$AV = [
    'tabs' => [
        'revenue'      => ['Revenue',      'fa-peso-sign'],
        'members'      => ['Members',      'fa-users'],
        'attendance'   => ['Attendance',   'fa-door-open'],
        'trainers'     => ['Trainers',     'fa-user-tie'],
    ],
    'branch_locked' => true,
    'branch_id'     => (int)$BA_BRANCH_ID,
    'title'         => 'Branch Analytics',
    'scope_tag'     => 'Your branch: ' . rptBranchName((int)$BA_BRANCH_ID),
    'page'          => 'analytics.php',
    'export'        => 'analytics_export.php',
];
