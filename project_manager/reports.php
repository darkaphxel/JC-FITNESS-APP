<?php
// ============================================================
// PROJECT MANAGER — REPORTS
// Period-based, factual, printable/exportable: "What happened in this
// period?" No trends/forecasts (→ Analytics), no live/today items
// (→ Dashboard). Audit history lives on audit_trail.php.
//
// The page itself is includes/report_view.php (shared with BA Reports);
// every query comes from includes/report_functions.php. Every widget on
// every tab obeys BOTH filters: Branch and Period.
//
// GET: tab=revenue|membership|acquisition|attendance|trainers (default revenue)
//      branch_id (0/absent = all), period=this_month|last_month|
//      this_quarter|this_year|custom, from/to (custom, Y-m-d)
// Individual payments are on Payments (not repeated here); the Excel export
// (reports_export.php) still lists every payment of the period.
// Read server-side: this page is loaded as an AJAX fragment by the PM shell.
// ============================================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/report_functions.php';

// Ensure $auth is defined (included file may expose an Auth class/instance)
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

$RV = [
    'tabs' => [
        'revenue'    => ['Revenue',              'fa-peso-sign'],
        'membership' => ['Membership',           'fa-id-card'],
        'acquisition'=> ['Acquisition',          'fa-bullhorn'],   // "How did you find us?"
        'attendance' => ['Attendance',           'fa-door-open'],
        'trainers'   => ['Trainers & Sessions',  'fa-user-tie'],
    ],
    'branch_locked' => false,   // PM: Branch dropdown, all branches by default
    'branch_id'     => 0,
    'title'         => 'Reports',
    'scope_tag'     => '',
];
require '../includes/report_view.php';
