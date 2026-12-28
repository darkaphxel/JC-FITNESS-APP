<?php
// ============================================
// RETIRED (2026-10-26) — reCAPTCHA is invisible v3 only now: each form
// posts its token with the form itself and the form's own handler checks it
// (includes/recaptcha.php › jcCaptchaPassed). This file only answers pages
// opened before that change, which still call it first: they are told to
// refresh. Safe to delete once no one can still have such a tab open.
// ============================================
header('Content-Type: application/json');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

echo json_encode(['success' => false, 'message' => 'This page was updated. Please refresh it, then try again.']);
