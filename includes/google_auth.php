<?php
require_once __DIR__ . '/config.php';

// Verifies a Google Identity Services ID token server-side via Google's
// tokeninfo endpoint (no client secret needed — GIS tokens are already signed
// by Google; this just asks Google to confirm the signature + audience for us).
// Returns ['google_id'=>, 'email'=>, 'first_name'=>, 'last_name'=>] or false.
function verifyGoogleIdToken($credential) {
    if (empty($credential) || empty(GOOGLE_CLIENT_ID)) {
        return false;
    }

    $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($credential);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code !== 200 || !$body) {
        return false;
    }

    $claims = json_decode($body, true);
    if (!is_array($claims)) {
        return false;
    }

    if (($claims['aud'] ?? null) !== GOOGLE_CLIENT_ID) {
        error_log("verifyGoogleIdToken: audience mismatch");
        return false;
    }

    if (($claims['email_verified'] ?? 'false') !== 'true') {
        return false;
    }

    if (empty($claims['sub']) || empty($claims['email'])) {
        return false;
    }

    return [
        'google_id'  => $claims['sub'],
        'email'      => $claims['email'],
        'first_name' => $claims['given_name'] ?? '',
        'last_name'  => $claims['family_name'] ?? '',
    ];
}
