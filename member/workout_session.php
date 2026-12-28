<?php
// ============================================
// OLD WORKOUT SESSION PAGE — retired 2026-10-15.
// Workouts run in the player inside My Workout (workout_session_inline.php,
// opened from workout.php). Nothing links here any more; an old bookmark lands
// on My Workout in the member portal (dashboard.php sends signed-out visitors
// to the login page). The old page logged sets without a CSRF check and
// completed the week from a plain GET link, so it no longer runs at all.
// ============================================
header('Location: dashboard.php?page=workout');
exit();
