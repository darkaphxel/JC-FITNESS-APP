<?php
// ============================================================
// BA Feedback & Ratings — shared by brand_ambassador/gym_sentiment.php and
// brand_ambassador/trainer_sentiment.php (the BA versions of the PM pages):
//   basBranch($session)          — the session branch; 403 when the account has none
//   basPeriod($page)             — period from GET + the live period bar (same range
//                                  keys as the PM pages / Analytics; no branch select)
//   basHead($title, $sub, $alt)  — page head with a link to the sibling page
// The branch never comes from the request: any branch_id in GET is dropped.
// ============================================================

require_once __DIR__ . '/analytics_functions.php';
require_once __DIR__ . '/ui.php';

function basBranch($session): int {
    unset($_GET['branch_id']);
    $bid = (int)$session->getBranchId();
    if ($bid <= 0) {
        http_response_code(403);
        exit('Your account is not assigned to a branch. Please contact the Project Manager.');
    }
    return $bid;
}

function basPeriod(string $page): array {
    $range = anResolveRange($_GET['range'] ?? 'last_6', $_GET['from'] ?? null, $_GET['to'] ?? null);
    $qs = function (array $over = []) use ($range, $page) {
        $q = ['range' => $range['key']];
        if ($range['key'] === 'custom') { $q['from'] = $range['from']; $q['to'] = $range['to']; }
        return $page . '?' . http_build_query(array_filter(array_merge($q, $over), fn($v) => $v !== null && $v !== ''));
    };
    $bar = '<div class="jc-toolbar-row" data-jc-part="filters">'
         . jcPeriodPills(anRangeOptions(), $range['key'], function ($k) use ($qs) { return $qs(['range' => $k, 'from' => null, 'to' => null]); },
             ['from' => $range['from'], 'to' => $range['to'], 'action' => $page, 'hidden' => ['range' => 'custom']])
         . '</div>';
    return ['range' => $range, 'from' => $range['from'], 'to' => $range['to'], 'bar' => $bar];
}

/** $alt = [url, label] of the sibling page. */
function basHead(string $title, string $sub, array $alt): string {
    return '<div class="jc-page-head"><div><h2 class="jc-page-title">' . jcE($title) . '</h2>'
         . '<p class="jc-page-sub" data-jc-part="sub">' . jcE($sub) . '</p></div>'
         . '<div class="jc-page-actions"><a class="jc-btn jc-btn--secondary" href="' . jcE($alt[0]) . '" data-jc-nav>' . jcE($alt[1]) . '</a></div></div>';
}
