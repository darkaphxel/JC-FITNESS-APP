<?php
// ============================================
// ANNOUNCEMENT TEMPLATE LIBRARY
// Ready-made announcements for PM Communications and BA Announcements (both
// includes/comms_page.php), grouped by purpose. Picking one only fills the
// composer — the sender edits everything before sending, and Compose asks
// "Send anyway?" while any [square-bracket blank] is left unfilled.
//
// The three membership-status messages come from announcement_templates.php
// (Compose also suggests them for "Members · <status>") — edit those there.
//
// Each sender's stars and use counts live in comms_template_prefs (keyed by
// 'id' — never rename an id, or its stars and counts are lost).
//
// 'audience' is a suggestion shown with the template ("For: Expiring
// members"); applying it is always a separate, explicit click. For a Brand
// Ambassador every audience is their own branch ('all' = everyone there).
//   audience:      all | members | staff | branch | people
//   member_status: '' | Active | Expiring | Expired   (audience = members)
//   staff_role:    all | trainer | brand_ambassador   (audience = staff)
// 'popular' = what the composer offers before someone has starred or sent
// any template.
// ============================================

$status = require __DIR__ . '/announcement_templates.php';

return [
    'categories' => [
        'operations' => ['label' => 'Gym operations',   'icon' => 'fa-building'],
        'alerts'     => ['label' => 'Closures & alerts', 'icon' => 'fa-triangle-exclamation'],
        'membership' => ['label' => 'Membership',       'icon' => 'fa-id-card'],
        'welcome'    => ['label' => 'Welcome & coaching', 'icon' => 'fa-hand-holding-heart'],
        'engagement' => ['label' => 'Events & promos',  'icon' => 'fa-bullhorn'],
        'wellness'   => ['label' => 'Training tips',    'icon' => 'fa-heart-pulse'],
        'staff'      => ['label' => 'Staff',            'icon' => 'fa-user-tie'],
    ],
    'popular' => [
        'pm' => ['holiday_hours', 'renewal_reminder', 'event', 'weather_closure', 'staff_meeting'],
        'ba' => ['maintenance', 'renewal_reminder', 'power_interruption', 'event', 'shift_coverage'],
    ],
    'templates' => [
        // ── Gym operations ───────────────────────────────────────
        [
            'id' => 'holiday_hours', 'category' => 'operations', 'icon' => 'fa-calendar-day',
            'name' => 'Holiday hours', 'hint' => 'Adjusted opening hours for a holiday',
            'title' => 'Holiday Hours: [Holiday name]',
            'body' => "Hi everyone! Here are our hours for [holiday name]:\n\n[Date] — [opening time] to [closing time]\n[Date] — Closed\n\nRegular hours resume on [date]. Plan your workouts ahead, and enjoy the holiday with your loved ones!",
            'priority' => 'Important', 'audience' => ['audience' => 'all'],
        ],
        [
            'id' => 'new_hours', 'category' => 'operations', 'icon' => 'fa-clock',
            'name' => 'New operating hours', 'hint' => 'A lasting change to gym hours',
            'title' => 'New Gym Hours Starting [Date]',
            'body' => "Starting [date], JC Fitness will be open:\n\nMonday to Friday: [time] – [time]\nSaturday and Sunday: [time] – [time]\n\nThe new schedule gives more of you room to train at the times you asked for. See you on the floor!",
            'priority' => 'Normal', 'audience' => ['audience' => 'all'],
        ],
        [
            'id' => 'maintenance', 'category' => 'operations', 'icon' => 'fa-screwdriver-wrench',
            'name' => 'Maintenance closure', 'hint' => 'A branch closes for repairs or deep cleaning',
            'title' => '[Branch name] Closed for Maintenance on [Date]',
            'body' => "Heads up! [Branch name] will be closed on [date] from [start time] to [end time] for scheduled maintenance and deep cleaning.\n\nYou're welcome to train at [other branch] in the meantime. Thank you for your patience while we make the gym better for you.",
            'priority' => 'Important', 'audience' => ['audience' => 'branch'],
        ],
        [
            'id' => 'equipment_new', 'category' => 'operations', 'icon' => 'fa-dumbbell',
            'name' => 'New equipment', 'hint' => 'New machines or a refreshed training area',
            'title' => 'New on the Floor: [Equipment]',
            'body' => "Fresh gear just arrived! We've added [equipment] to the [area] at [branch name].\n\nNot sure how to use it? Ask any coach or front-desk staff for a quick walkthrough — it only takes a few minutes.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'equipment_down', 'category' => 'operations', 'icon' => 'fa-ban',
            'name' => 'Equipment out of order', 'hint' => 'A machine or area is unavailable for now',
            'title' => '[Equipment] Is Temporarily Out of Order',
            'body' => "Our [equipment] at [branch name] is out of order while we wait for repairs. We expect it back by [date].\n\nIn the meantime, our coaches can suggest alternatives so your program stays on track. Sorry for the hassle!",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'peak_hours', 'category' => 'operations', 'icon' => 'fa-people-line',
            'name' => 'Best times to visit', 'hint' => 'Help members avoid the busiest hours',
            'title' => 'Beat the Crowd: Best Times to Train',
            'body' => "The gym is busiest from [peak start] to [peak end] on weekdays. For shorter waits on machines, try coming in:\n\n• Early: [time] – [time]\n• Midday: [time] – [time]\n• Late: [time] – [time]\n\nSame great workout, more room to move!",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'policy_update', 'category' => 'operations', 'icon' => 'fa-clipboard-check',
            'name' => 'Policy update', 'hint' => 'A new or changed gym rule',
            'title' => 'Update to Our Gym Policy: [Topic]',
            'body' => "Starting [date], we're updating our policy on [topic]: [what changes].\n\nThis keeps JC Fitness safe, clean and fair for everyone. If you have questions, our front desk is happy to help.",
            'priority' => 'Normal', 'audience' => ['audience' => 'all'],
        ],
        [
            'id' => 'etiquette', 'category' => 'operations', 'icon' => 'fa-handshake',
            'name' => 'Gym etiquette reminder', 'hint' => 'A friendly nudge on floor rules',
            'title' => 'A Friendly Reminder on Gym Etiquette',
            'body' => "Help us keep the gym a great place for everyone:\n\n• Re-rack weights and return equipment after use\n• Wipe down machines and benches\n• Bring a towel and wear proper training shoes\n• Share equipment during busy hours\n\nThank you for training with respect — it makes a big difference!",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'lost_found', 'category' => 'operations', 'icon' => 'fa-box-open',
            'name' => 'Lost and found', 'hint' => 'Items left behind at the gym',
            'title' => 'Lost Something at the Gym?',
            'body' => "We've found a few items at [branch name], including [items]. Drop by the front desk and describe yours to claim it.\n\nItems not claimed by [date] will be donated.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],

        // ── Closures & alerts ────────────────────────────────────
        [
            'id' => 'weather_closure', 'category' => 'alerts', 'icon' => 'fa-cloud-showers-heavy',
            'name' => 'Weather closure', 'hint' => 'Typhoon or heavy rain — closed for safety',
            'title' => 'Gym Closed Today Due to Severe Weather',
            'body' => "Because of [typhoon / heavy rainfall] and the weather advisory in our area, [branch name] is closed today, [date], for everyone's safety.\n\nWe'll post an update as soon as we reopen. Please stay safe and dry, and look after your family.",
            'priority' => 'Urgent', 'audience' => ['audience' => 'all'],
        ],
        [
            'id' => 'power_interruption', 'category' => 'alerts', 'icon' => 'fa-bolt',
            'name' => 'Power interruption', 'hint' => 'Scheduled brownout or outage',
            'title' => 'Power Interruption on [Date]',
            'body' => "[Power company] has scheduled a power interruption on [date] from [start time] to [end time]. During this time, [branch name] will [be closed / run without air-conditioning].\n\nWe're sorry for the inconvenience — plan your workout around these hours if you can.",
            'priority' => 'Important', 'audience' => ['audience' => 'branch'],
        ],
        [
            'id' => 'water_interruption', 'category' => 'alerts', 'icon' => 'fa-faucet-drip',
            'name' => 'Water interruption', 'hint' => 'Showers or restrooms unavailable',
            'title' => 'Water Interruption on [Date]',
            'body' => "There will be a water interruption at [branch name] on [date] from [start time] to [end time]. Showers and restrooms may be unavailable during this time.\n\nIf you're training in that window, bring an extra towel and a full water bottle. Thank you for understanding!",
            'priority' => 'Important', 'audience' => ['audience' => 'branch'],
        ],
        [
            'id' => 'emergency_closure', 'category' => 'alerts', 'icon' => 'fa-door-closed',
            'name' => 'Unexpected closure', 'hint' => 'Same-day closure for an urgent reason',
            'title' => 'Important: [Branch name] Is Closed Today',
            'body' => "We're sorry — [branch name] is closed today, [date], due to [reason].\n\nWe'll let you know as soon as we reopen. Thank you for your patience and understanding.",
            'priority' => 'Urgent', 'audience' => ['audience' => 'branch'],
        ],
        [
            'id' => 'reopening', 'category' => 'alerts', 'icon' => 'fa-door-open',
            'name' => "We're open again", 'hint' => 'Back to normal after a closure',
            'title' => "We're Back! [Branch name] Is Open Again",
            'body' => "Good news — [branch name] is open again starting [date and time], with our regular hours.\n\nThank you for your patience while we were closed. We can't wait to see you back on the floor!",
            'priority' => 'Normal', 'audience' => ['audience' => 'branch'],
        ],
        [
            'id' => 'health_advisory', 'category' => 'alerts', 'icon' => 'fa-shield-virus',
            'name' => 'Health advisory', 'hint' => 'Illness season or safety precautions',
            'title' => "Health Advisory: Let's Keep Each Other Safe",
            'body' => "With [illness] cases rising in our area, here's how we can all stay healthy:\n\n• Stay home and rest if you feel unwell\n• Wash or sanitize your hands before and after training\n• Wipe down equipment after each use\n• Bring your own towel and water bottle\n\nThank you for helping keep JC Fitness safe for everyone.",
            'priority' => 'Important', 'audience' => ['audience' => 'all'],
        ],

        // ── Membership & payments ────────────────────────────────
        [
            'id' => 'renewal_reminder', 'category' => 'membership', 'icon' => 'fa-hourglass-half',
            'name' => 'Renewal reminder', 'hint' => 'For memberships ending within 7 days',
            'title' => $status['Expiring']['title'], 'body' => $status['Expiring']['body'], 'priority' => $status['Expiring']['priority'],
            'audience' => ['audience' => 'members', 'member_status' => 'Expiring'],
        ],
        [
            'id' => 'win_back', 'category' => 'membership', 'icon' => 'fa-heart',
            'name' => 'We miss you', 'hint' => 'Invite expired members back',
            'title' => $status['Expired']['title'], 'body' => $status['Expired']['body'], 'priority' => $status['Expired']['priority'],
            'audience' => ['audience' => 'members', 'member_status' => 'Expired'],
        ],
        [
            'id' => 'active_shoutout', 'category' => 'membership', 'icon' => 'fa-hand-fist',
            'name' => 'Member shoutout', 'hint' => 'Encourage active members',
            'title' => $status['Active']['title'], 'body' => $status['Active']['body'], 'priority' => $status['Active']['priority'],
            'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'payment_reminder', 'category' => 'membership', 'icon' => 'fa-receipt',
            'name' => 'Payment reminder', 'hint' => 'A friendly nudge before a due date',
            'title' => 'Friendly Payment Reminder',
            'body' => "Hi! Just a reminder that your membership payment is due on [due date]. You can pay at the front desk, or in the JC Fitness app under Payments by GCash or bank transfer.\n\nThank you for training with us!",
            'priority' => 'Important', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'renew_early', 'category' => 'membership', 'icon' => 'fa-gift',
            'name' => 'Renew-early reward', 'hint' => 'A perk for renewing before the end date',
            'title' => 'Renew Early and Get [Reward]',
            'body' => "Renew your membership on or before [date] and get [reward] — our way of saying thank you for staying with us.\n\nRenew at the front desk or in the app under Payments.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Expiring'],
        ],
        [
            'id' => 'rate_change', 'category' => 'membership', 'icon' => 'fa-tags',
            'name' => 'New membership rates', 'hint' => 'Advance notice of a price change',
            'title' => 'Updated Membership Rates Starting [Date]',
            'body' => "To keep improving our equipment and services, our membership rates will change starting [date]:\n\n[Plan name]: [new price]\n[Plan name]: [new price]\n\nYour current plan keeps its price until your next renewal. Thank you for your continued support!",
            'priority' => 'Important', 'audience' => ['audience' => 'members'],
        ],
        [
            'id' => 'card_reminder', 'category' => 'membership', 'icon' => 'fa-id-badge',
            'name' => 'Bring your access card', 'hint' => 'Tap in on every visit',
            'title' => "Don't Forget Your Access Card",
            'body' => "Please tap your JC Fitness access card every time you come in — it keeps your attendance and progress accurate.\n\nLost your card? Ask the front desk for a replacement.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'referral', 'category' => 'membership', 'icon' => 'fa-user-plus',
            'name' => 'Bring a friend', 'hint' => 'Referral reward for members',
            'title' => 'Bring a Friend, Get [Reward]',
            'body' => "Training is better with a buddy! Refer a friend who signs up before [date] and you'll both get [reward].\n\nJust have them mention your name at the front desk when they register.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'app_feature', 'category' => 'membership', 'icon' => 'fa-mobile-screen',
            'name' => 'New in the app', 'hint' => 'Point members to an app feature',
            'title' => 'New in the JC Fitness App: [Feature]',
            'body' => "You can now [what it does] right in the JC Fitness app. Open the app and go to [where to find it] to try it out.\n\nTell us what you think — your feedback shapes what we build next.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],

        // ── Welcome & coaching ───────────────────────────────────
        [
            'id' => 'welcome', 'category' => 'welcome', 'icon' => 'fa-hand-holding-heart',
            'name' => 'Welcome new members', 'hint' => 'First steps for people who just joined',
            'title' => 'Welcome to the JC Fitness Family!',
            'body' => "We're so glad you're here! Here's how to get started:\n\n• Tap your access card at the front desk every visit\n• Book a free orientation with a coach to learn the equipment\n• Track your workouts and progress in the JC Fitness app\n\nQuestions? Our staff are always happy to help. Let's get to work!",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'orientation', 'category' => 'welcome', 'icon' => 'fa-person-chalkboard',
            'name' => 'Free orientation', 'hint' => 'Invite members to a guided intro',
            'title' => 'Book Your Free Gym Orientation',
            'body' => "New to the gym, or to a machine? Book a free [length]-minute orientation with one of our coaches. We'll walk you through the equipment, safe form and a starter plan.\n\nAvailable [days] from [time] to [time]. Sign up at the front desk.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'new_coach', 'category' => 'welcome', 'icon' => 'fa-user-check',
            'name' => 'Meet a new coach', 'hint' => 'Introduce a trainer who just joined',
            'title' => 'Meet Our New Coach: [Trainer name]',
            'body' => "Please welcome Coach [trainer name] to the JC Fitness team! Coach [first name] specializes in [specialties] and is available [days and times] at [branch name].\n\nSay hi on the floor, or book a session through the front desk.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members'],
        ],
        [
            'id' => 'progress_checkin', 'category' => 'welcome', 'icon' => 'fa-chart-line',
            'name' => 'Progress check-in', 'hint' => 'Encourage members to review their goals',
            'title' => 'Time for a Progress Check-in',
            'body' => "How's your training going? Book a quick session with your coach to update your measurements, review your goals and fine-tune your plan.\n\nSmall check-ins keep big goals on track!",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],

        // ── Events & promos ──────────────────────────────────────
        [
            'id' => 'new_class', 'category' => 'engagement', 'icon' => 'fa-person-running',
            'name' => 'New class or program', 'hint' => 'Launch a class, program or service',
            'title' => 'New at JC Fitness: [Class name]',
            'body' => "We're excited to launch [class name] — [one-line description]!\n\nSchedule: [days and time]\nCoach: [trainer name]\n\nSlots are limited, so book early with your trainer or at the front desk.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'event', 'category' => 'engagement', 'icon' => 'fa-trophy',
            'name' => 'Event or open gym', 'hint' => 'Competitions, open gym days, meetups',
            'title' => 'Join Us: [Event name]',
            'body' => "Get ready for [event name] on [date] at [location]! [What to expect or win.]\n\nSign up at the front desk before [deadline] — and bring a friend!",
            'priority' => 'Normal', 'audience' => ['audience' => 'members'],
        ],
        [
            'id' => 'challenge', 'category' => 'engagement', 'icon' => 'fa-fire',
            'name' => 'Fitness challenge', 'hint' => 'A timed challenge with a prize',
            'title' => 'Join the [Number]-Day [Challenge name] Challenge',
            'body' => "Ready for a challenge? Starting [date], join our [number]-day [challenge name] challenge. Track your progress, push your limits, and win [prize] if you finish on top!\n\nSign up at the front desk before [deadline]. Let's go!",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'promo', 'category' => 'engagement', 'icon' => 'fa-percent',
            'name' => 'Promo or discount', 'hint' => 'A limited-time offer',
            'title' => 'Limited-Time Offer: [Offer]',
            'body' => "For a limited time, get [discount or perk] when you [condition]. The offer runs until [end date].\n\nVisit the front desk or check the app to grab this deal!",
            'priority' => 'Normal', 'audience' => ['audience' => 'members'],
        ],
        [
            'id' => 'anniversary', 'category' => 'engagement', 'icon' => 'fa-cake-candles',
            'name' => 'Gym anniversary', 'hint' => 'Celebrate a milestone with members',
            'title' => 'Celebrate [Number] Years of JC Fitness With Us!',
            'body' => "[Number] years strong — and it's all thanks to you! Join us on [date] for [activities], giveaways and special anniversary deals.\n\nThank you for being part of our story.",
            'priority' => 'Normal', 'audience' => ['audience' => 'all'],
        ],
        [
            'id' => 'holiday_greeting', 'category' => 'engagement', 'icon' => 'fa-gifts',
            'name' => 'Holiday greeting', 'hint' => 'Season’s greetings from the team',
            'title' => 'Happy Holidays from JC Fitness!',
            'body' => "From all of us at JC Fitness, thank you for a year of hard work and progress. Wishing you and your family a Merry Christmas and a healthy, strong New Year!\n\nCheck our holiday hours before you visit. See you in [year]!",
            'priority' => 'Normal', 'audience' => ['audience' => 'all'],
        ],
        [
            'id' => 'new_year_goals', 'category' => 'engagement', 'icon' => 'fa-flag-checkered',
            'name' => 'New year, new goals', 'hint' => 'Kick off the year with a plan',
            'title' => 'New Year, Stronger You!',
            'body' => "A new year is the perfect time to set fresh goals. Book a session with a coach this month to build a plan that fits your schedule — and let's make [year] your strongest year yet!",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'feedback_request', 'category' => 'engagement', 'icon' => 'fa-star-half-stroke',
            'name' => 'Ask for feedback', 'hint' => 'Invite ratings of visits and sessions',
            'title' => 'How Are We Doing?',
            'body' => "Your opinion helps us improve. Take a minute to rate your recent visits and coaching sessions in the JC Fitness app.\n\nThank you for helping us make JC Fitness better for everyone!",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],

        // ── Training tips ────────────────────────────────────────
        [
            'id' => 'hydration', 'category' => 'wellness', 'icon' => 'fa-bottle-water',
            'name' => 'Stay hydrated', 'hint' => 'Hot-weather training safety',
            'title' => 'Training in the Heat? Stay Hydrated',
            'body' => "It's hot out there! Drink water before, during and after your workout, and take breaks when you need them. Stop and rest if you feel dizzy, get a headache or feel sick.\n\nOur water stations are refilled throughout the day.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'warm_up', 'category' => 'wellness', 'icon' => 'fa-person-walking',
            'name' => 'Warm up first', 'hint' => 'Fewer injuries, better sessions',
            'title' => "Don't Skip Your Warm-up",
            'body' => "A good 5–10 minute warm-up raises your heart rate, loosens your joints and lowers your risk of injury. Try light cardio and a few mobility moves before your first set.\n\nAsk a coach to show you a quick warm-up for your program.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'recovery', 'category' => 'wellness', 'icon' => 'fa-bed',
            'name' => 'Rest and recovery', 'hint' => 'Sleep, rest days and soreness',
            'title' => 'Rest Days Build Strength Too',
            'body' => "Progress happens when your body recovers. Aim for 7–9 hours of sleep, eat enough protein, and plan at least one rest day a week.\n\nFeeling sore or worn out? Talk to your coach about adjusting your plan.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],
        [
            'id' => 'nutrition', 'category' => 'wellness', 'icon' => 'fa-bowl-food',
            'name' => 'Fuel your workouts', 'hint' => 'Simple eating tips around training',
            'title' => 'Fuel Your Workouts Right',
            'body' => "What you eat matters as much as how you train. Have a light meal with carbs and protein 1–2 hours before your workout, and refuel within an hour after.\n\nWant a simple plan that fits your goals? Our coaches can point you in the right direction.",
            'priority' => 'Normal', 'audience' => ['audience' => 'members', 'member_status' => 'Active'],
        ],

        // ── Staff ────────────────────────────────────────────────
        [
            'id' => 'staff_meeting', 'category' => 'staff', 'icon' => 'fa-people-group',
            'name' => 'Staff meeting', 'hint' => 'Call a meeting with an agenda',
            'title' => 'Staff Meeting on [Date]',
            'body' => "Hi team, we'll have a staff meeting on [date] at [time] at [location].\n\nAgenda: [topics]\n\nPlease be on time, and let me know ahead if you can't make it.",
            'priority' => 'Important', 'audience' => ['audience' => 'staff', 'staff_role' => 'all'],
        ],
        [
            'id' => 'schedule_update', 'category' => 'staff', 'icon' => 'fa-calendar-week',
            'name' => 'Schedule update', 'hint' => 'New shifts or session schedule',
            'title' => 'Schedule Update for [Period]',
            'body' => "Hi team, the schedule for [period] has been updated. Please review your shifts and sessions in the system and flag any conflicts by [date].",
            'priority' => 'Normal', 'audience' => ['audience' => 'staff', 'staff_role' => 'trainer'],
        ],
        [
            'id' => 'shift_coverage', 'category' => 'staff', 'icon' => 'fa-user-clock',
            'name' => 'Shift coverage needed', 'hint' => 'Find someone to cover a shift',
            'title' => 'Shift Coverage Needed on [Date]',
            'body' => "Hi team, we need someone to cover the [time] shift at [branch name] on [date]. If you're available, please message [contact person] by [deadline].\n\nThank you for always looking out for each other!",
            'priority' => 'Important', 'audience' => ['audience' => 'staff', 'staff_role' => 'all'],
        ],
        [
            'id' => 'record_sessions', 'category' => 'staff', 'icon' => 'fa-clipboard-list',
            'name' => 'Record session results', 'hint' => 'Keep member records up to date',
            'title' => 'Reminder: Record Session Results',
            'body' => "Quick reminder to record session results and attendance right after each session. Up-to-date records keep members' progress accurate and help us support you better. Thank you!",
            'priority' => 'Normal', 'audience' => ['audience' => 'staff', 'staff_role' => 'trainer'],
        ],
        [
            'id' => 'staff_training', 'category' => 'staff', 'icon' => 'fa-graduation-cap',
            'name' => 'Staff training', 'hint' => 'A workshop or required training',
            'title' => 'Staff Training: [Topic] on [Date]',
            'body' => "Hi team, we'll have a training session on [topic] on [date] at [time] in [location]. We'll cover [what it covers].\n\nPlease let me know ahead if you can't make it.",
            'priority' => 'Important', 'audience' => ['audience' => 'staff', 'staff_role' => 'all'],
        ],
        [
            'id' => 'new_procedure', 'category' => 'staff', 'icon' => 'fa-list-check',
            'name' => 'New procedure', 'hint' => 'A changed way of doing things',
            'title' => 'New Procedure: [Topic]',
            'body' => "Hi team, starting [date] we're changing how we handle [topic]: [the new steps].\n\nPlease read through it before your next shift, and ask if anything is unclear.",
            'priority' => 'Normal', 'audience' => ['audience' => 'staff', 'staff_role' => 'all'],
        ],
        [
            'id' => 'opening_closing', 'category' => 'staff', 'icon' => 'fa-key',
            'name' => 'Opening & closing checklist', 'hint' => 'Daily routine reminder',
            'title' => 'Reminder: Opening and Closing Checklist',
            'body' => "Hi team, please complete the opening and closing checklist every shift — equipment check, cleaning, lights and air-conditioning, and the day's payment log.\n\nA tidy, safe gym starts with us. Thank you!",
            'priority' => 'Normal', 'audience' => ['audience' => 'staff', 'staff_role' => 'all'],
        ],
        [
            'id' => 'team_shoutout', 'category' => 'staff', 'icon' => 'fa-award',
            'name' => 'Team shoutout', 'hint' => 'Recognize great work',
            'title' => 'Shoutout to [Name]!',
            'body' => "A big shoutout to [name] for [what they did]. Members noticed, and so did we — thank you for going above and beyond!\n\nKeep up the amazing work, team.",
            'priority' => 'Normal', 'audience' => ['audience' => 'staff', 'staff_role' => 'all'],
        ],
    ],
];
