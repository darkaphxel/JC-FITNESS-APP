<?php
// ============================================================
// Fonts for the public pages (index.php, login.php, forgot_password.php,
// reset_password.php): Bebas Neue + Outfit and Font Awesome 6.5.1, served
// from this site (assets/vendor/) instead of Google Fonts / cdnjs. The first
// paint then waits on no third-party connection — on a phone each one cost
// about 0.5–1.5 s, and the hero heading (the page's LCP) waited on Bebas Neue
// coming from fonts.gstatic.com.
//
// - Outfit is one variable font (weights 300–700) per character subset.
// - The latin files are preloaded; latin-ext downloads only when a page shows
//   one of its characters (unicode-range), the same as Google's own CSS.
// - assets/vendor/.htaccess caches everything there for a year, so never
//   change a file in place: add it under a new versioned name instead.
// - Update: fetch the css2 URL with a Chrome user agent, save the woff2 files
//   it lists, bump the names here.
// ============================================================

function jcPublicFonts(): string {
    $v = htmlspecialchars((defined('BASE_PATH') ? BASE_PATH : '') . '/assets/vendor', ENT_QUOTES, 'UTF-8');
    $latin    = 'U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD';
    $latinExt = 'U+0100-02BA,U+02BD-02C5,U+02C7-02CC,U+02CE-02D7,U+02DD-02FF,U+0304,U+0308,U+0329,U+1D00-1DBF,U+1E00-1E9F,U+1EF2-1EFF,U+2020,U+20A0-20AB,U+20AD-20C4,U+2113,U+2C60-2C7F,U+A720-A7FF';
    $faces = [
        ['Bebas Neue', '400',     'bebas-neue-v16-latin-ext', $latinExt],
        ['Bebas Neue', '400',     'bebas-neue-v16-latin',     $latin],
        ['Outfit',     '300 700', 'outfit-v15-latin-ext',     $latinExt],
        ['Outfit',     '300 700', 'outfit-v15-latin',         $latin],
    ];
    $css = '';
    foreach ($faces as [$family, $weight, $file, $range]) {
        $css .= "@font-face{font-family:'$family';font-style:normal;font-weight:$weight;font-display:swap;"
              . "src:url($v/fonts/$file.woff2) format('woff2');unicode-range:$range}";
    }
    return '<link rel="preload" href="' . $v . '/fonts/bebas-neue-v16-latin.woff2" as="font" type="font/woff2" crossorigin>' . "\n"
         . '    <link rel="preload" href="' . $v . '/fonts/outfit-v15-latin.woff2" as="font" type="font/woff2" crossorigin>' . "\n"
         . '    <style>' . $css . '</style>' . "\n"
         . '    <link rel="stylesheet" href="' . $v . '/fontawesome-6.5.1/css/all.min.css">' . "\n";
}
