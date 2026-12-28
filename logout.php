<?php
// ============================================
// LOGOUT
// Destroy session and redirect to login
// ============================================

require_once 'includes/session.php';
require_once 'includes/functions.php';

// Destroy the session
$session->logout();

// Redirect to login page
header("Location: login.php?message=logged_out");
exit();
?>