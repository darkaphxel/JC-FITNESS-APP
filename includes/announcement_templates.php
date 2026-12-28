<?php
// ============================================
// ANNOUNCEMENT QUICK-FILL TEMPLATES
// One starting message per member-status audience (Active / Expired /
// Expiring). The template library (announcement_template_library.php) uses
// these three for its Membership templates and Compose suggests them when
// the audience is "Members · <status>" — in PM Communications and BA
// Announcements alike (both are includes/comms_page.php). Clicking a template
// only pre-fills the composer; the sender can still edit everything before
// sending. Edit the copy here, not per page.
// ============================================

return [
    'Active' => [
        'title'    => "You're Crushing It! \u{1F4AA}",
        'body'     => "Thank you for showing up and putting in the work — it shows! Keep the momentum going, and remember our coaches are here whenever you want a program tweak or a fresh challenge.\n\nSee you at the gym!",
        'priority' => 'Normal',
    ],
    'Expired' => [
        'title'    => 'We Miss You at JC Fitness',
        'body'     => "Your membership has ended, but your progress doesn't have to. Renew anytime at the front desk or in the JC Fitness app under Payments, and pick up right where you left off.\n\nNot sure which plan fits you now? Just ask us — we're happy to help.",
        'priority' => 'Important',
    ],
    'Expiring' => [
        'title'    => 'Your Membership Ends Soon',
        'body'     => "Just a heads-up: your membership ends within the next 7 days. Renew now at the front desk or in the JC Fitness app under Payments to keep your access — and your training streak — going without a break.",
        'priority' => 'Important',
    ],
];
