<?php
// PM Analytics page config — shared by analytics.php and analytics_export.php
// so the page and its CSV export always have the same tabs and branch rule.
$AV = [
    'tabs' => [
        'revenue'    => ['Revenue',    'fa-peso-sign'],
        'members'    => ['Members',    'fa-users'],
        'attendance' => ['Attendance', 'fa-door-open'],
        'trainers'   => ['Trainers',   'fa-user-tie'],
        'branches'   => ['Branches',   'fa-building'],
    ],
    'branch_locked' => false,   // PM: Branch dropdown, all branches by default
    'branch_id'     => 0,
    'title'         => 'Analytics',
    'scope_tag'     => '',
    'page'          => 'analytics.php',
    'export'        => 'analytics_export.php',
];
