<?php
// Registration now lives on the register-mode side of the combined sliding
// panel at login.php — this file only exists so old bookmarks/links to
// register.php keep working. Any query string (e.g. ?cancel_google=1 or
// ?error=google_failed) is preserved across the redirect.
$qs = $_SERVER['QUERY_STRING'] ?? '';
header('Location: login.php?mode=register' . ($qs !== '' ? '&' . $qs : ''));
exit();
