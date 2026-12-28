<?php
// ============================================================
// Shared <head> assets for every logged-in page (PM, BA, trainer, member
// shells + member standalone pages + BA assign_trainer / manual_assign).
// Include it right after <head> — it loads jc-ui.js first, as a blocking
// script, so the saved theme is on <html> before anything paints.
//
// Pinned versions (change them HERE only):
//   Bootstrap 5.3.0 (CSS + JS bundle), Font Awesome 6.5.1 (self-hosted in
//   assets/vendor/, shared with the public pages), Chart.js 4.4.4,
//   SweetAlert2 11.10.5, Inter 400/500/600/700, assets/css/jc-ui.css (tokens),
//   assets/js/jc-ui.js (theme), assets/{js,css}/jc-body-units.* (height/weight
//   fields from includes/body_units.php), assets/{js,css}/jc-address.* (the
//   Region → Province → City address picker from includes/address_field.php),
//   assets/{js,css}/jc-password.* (the password requirements box from
//   includes/password_rules_ui.php).
// Favicon: assets/images/logo3.png (same icon as login.php).
// Page-specific libraries (Quill, SortableJS, emoji picker) stay on their pages.
// Pages are one level below the project root, so assets are at ../assets/.
// ============================================================
$jcUiAsset = function (string $rel): string {
    $file = __DIR__ . '/../' . $rel;
    return '../' . $rel . (is_file($file) ? '?v=' . filemtime($file) : '');
};
?>
    <script src="<?= $jcUiAsset('assets/js/jc-ui.js') ?>"></script>
    <link rel="icon" type="image/png" href="<?= $jcUiAsset('assets/images/logo3.png') ?>">
    <link rel="apple-touch-icon" href="<?= $jcUiAsset('assets/images/logo3.png') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= $jcUiAsset('assets/vendor/fontawesome-6.5.1/css/all.min.css') ?>">
    <link rel="stylesheet" href="<?= $jcUiAsset('assets/css/jc-ui.css') ?>">
    <link rel="stylesheet" href="<?= $jcUiAsset('assets/css/jc-body-units.css') ?>">
    <script src="<?= $jcUiAsset('assets/js/jc-body-units.js') ?>"></script>
    <link rel="stylesheet" href="<?= $jcUiAsset('assets/css/jc-address.css') ?>">
    <script src="<?= $jcUiAsset('assets/js/jc-address.js') ?>"></script>
    <link rel="stylesheet" href="<?= $jcUiAsset('assets/css/jc-password.css') ?>">
    <script src="<?= $jcUiAsset('assets/js/jc-password.js') ?>"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11.10.5/dist/sweetalert2.all.min.js"></script>