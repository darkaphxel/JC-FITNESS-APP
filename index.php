<?php
// Load app config FIRST — defines BASE_URL/UPLOAD_URL used throughout this file,
// starts the session, sets timezone/error settings. Without this, BASE_URL is
// undefined and every $_base-prefixed asset path below silently becomes root-relative,
// which is exactly what was causing the 404s on gym1.png/gym3.png/logo2.png.
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/recaptcha.php';   // invisible reCAPTCHA v3 on the inquiry form
require_once __DIR__ . '/includes/site_fonts.php';  // Bebas Neue / Outfit / Font Awesome served from assets/vendor

// ============================================
// INQUIRY FORM HANDLER
// Saves inquiry to DB, notifies all BAs in branch 1 (main branch)
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_inquiry') {
    header('Content-Type: application/json');
    error_reporting(0);
    ini_set('display_errors', 0);

    $name    = trim(htmlspecialchars(strip_tags($_POST['name']    ?? '')));
    $email   = trim(htmlspecialchars(strip_tags($_POST['email']   ?? '')));
    $message = trim(htmlspecialchars(strip_tags($_POST['message'] ?? '')));
    $phone   = trim(htmlspecialchars(strip_tags($_POST['phone']   ?? '')));

    if (empty($name) || empty($email) || empty($phone) || empty($message)) {
        echo json_encode(['success' => false, 'message' => 'All fields are required.']);
        exit;
    }
    if (!preg_match('/^09\d{9}$/', $phone)) {
        echo json_encode(['success' => false, 'message' => 'Please enter a valid Philippine mobile number (e.g. 09XXXXXXXXX).']);
        exit;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Please enter a valid email address.']);
        exit;
    }
    // reCAPTCHA posted with the inquiry, or the picture puzzle's answer when
    // this asked for one (includes/recaptcha.php) — keeps bots from flooding
    // contact_inquiries and the BAs' notifications.
    if (!jcCaptchaPassed('inquiry')) {
        echo json_encode(['success' => false, 'captcha' => true] + jcCaptchaRefusal());
        exit;
    }

    try {
        require_once __DIR__ . '/includes/database.php';
        $db  = Database::getInstance();
        $pdo = $db->getConnection();

        // Save inquiry to contact_inquiries table (create if needed)
        // Bug 4 fix: added branch_id column so inquiries are tied to a branch
        $pdo->exec("CREATE TABLE IF NOT EXISTS `contact_inquiries` (
            `inquiry_id`  INT AUTO_INCREMENT PRIMARY KEY,
            `branch_id`   INT          DEFAULT NULL,
            `full_name`   VARCHAR(120) NOT NULL,
            `email`       VARCHAR(160) NOT NULL,
            `phone`       VARCHAR(20)  DEFAULT NULL,
            `message`     TEXT         NOT NULL,
            `status`      ENUM('New','Read','Replied') DEFAULT 'New',
            `created_at`  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

        // Add branch_id column if it doesn't exist yet (for existing installs)
        try {
            $pdo->exec("ALTER TABLE `contact_inquiries` ADD COLUMN `branch_id` INT DEFAULT NULL AFTER `inquiry_id`");
        } catch (Exception $e) { /* column already exists, ignore */ }

        // Bug 3 fix: read branch_id from form submission
        $branch_id = (int)($_POST['branch_id'] ?? 0);

        $ins = $pdo->prepare("INSERT INTO contact_inquiries (branch_id, full_name, email, phone, message) VALUES (?, ?, ?, ?, ?)");
        $ins->execute([$branch_id ?: null, $name, $email ?: null, $phone ?: null, $message]);
        $inquiry_id = $pdo->lastInsertId();

        // Bug 3 fix: notify only BAs in the selected branch (fallback to all if no branch given)
        if ($branch_id > 0) {
            $ba_stmt = $pdo->prepare("SELECT user_id FROM users WHERE role_id = 2 AND is_active = 1 AND branch_id = ?");
            $ba_stmt->execute([$branch_id]);
        } else {
            $ba_stmt = $pdo->query("SELECT user_id FROM users WHERE role_id = 2 AND is_active = 1");
        }
        $bas = $ba_stmt->fetchAll(PDO::FETCH_COLUMN);

        $subject = "📩 New Website Inquiry from {$name}";
        $notif_msg = "Name: {$name}\nEmail: {$email}" . ($phone ? "\nPhone: {$phone}" : '') . "\n\nMessage:\n{$message}";

        // Bug 2 fix: use 'Pending' — valid ENUM value ('Unread' is not in the ENUM and saves as '')
        $notif_stmt = $pdo->prepare("
            INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
            VALUES (?, 'In-App', ?, ?, 'inquiry', ?, 'Pending', NOW())
        ");
        foreach ($bas as $ba_uid) {
            $notif_stmt->execute([(int)$ba_uid, $subject, $notif_msg, $inquiry_id]);
        }

        echo json_encode(['success' => true, 'message' => 'Thank you! Your inquiry has been received. We will contact you within 24 hours.']);
    } catch (Exception $e) {
        // Even if DB fails, show friendly error
        echo json_encode(['success' => false, 'message' => 'Sorry, something went wrong. Please try again or call us directly.']);
    }
    exit;
}

// ── Page Builder — pull published content into the existing page layout ───
// Hardcoded defaults are used when the builder has no published data yet.
// ?pb_preview=1 loads draft (unpublished) sections — used by the builder iframe.
//
// Variables populated here ($cms_hero_headline etc.) feed the SAME HTML below
// as before — zero layout change. The builder just controls what's in them.

$_pb_is_preview = isset($_GET['pb_preview']) && $_GET['pb_preview'] === '1';
$pb_edit        = isset($_GET['pb_edit'])    && $_GET['pb_edit']    === '1';
// The builder's read-only Published view (page_builder.php pbSetView): live
// content, but still inside the PM's builder — never treated as a visitor page.
$pb_view_live   = isset($_GET['pb_view'])    && $_GET['pb_view']    === 'published';
$pb_in_builder  = $pb_edit || $_pb_is_preview || $pb_view_live;
$pb_slug        = isset($_GET['slug'])       ? preg_replace('/[^a-z0-9_-]/', '', $_GET['slug']) : 'homepage';

// Section IDs — populated from DB so pb_edit.js knows which section_id maps to which block
$pb_section_ids     = []; // block_type => section_id

// ── Path helper ───────────────────────────────────────────────
// Converts any stored path to a full public URL for use in src= attributes.
// Handles: absolute URLs (http/https), paths starting with assets/, and UPLOAD_URL-relative paths.
function pbAssetUrl(string $path): string {
    if (!$path) return '';
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) return $path;
    $base = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
    return $base . '/' . ltrim($path, '/');
}

// Maps the names people type for a nav link ("Contact Us", "#contact",
// "/about", "about-us"…) to the real section ids on this page, so a nav item
// saved with a guessed anchor still lands on the right section instead of
// doing nothing. Keep in sync with JC_ANCHOR_ALIASES in the script at the bottom.
function pbSectionAnchor(string $url): ?string {
    static $map = [
        'home' => 'home', 'top' => 'home',
        'about' => 'about', 'about-us' => 'about', 'aboutus' => 'about',
        'contact' => 'inquiry', 'contact-us' => 'inquiry', 'contactus' => 'inquiry',
        'inquiry' => 'inquiry', 'inquire' => 'inquiry', 'inquiries' => 'inquiry',
        'location' => 'location', 'find-us' => 'location', 'map' => 'location',
        'pricing' => 'pricing', 'plans' => 'pricing', 'membership' => 'pricing', 'rates' => 'pricing',
        'features' => 'features', 'amenities' => 'features',
        'gallery' => 'showcase', 'showcase' => 'showcase', 'the-gym' => 'showcase',
        'coaches' => 'elite-coaches', 'trainers' => 'elite-coaches', 'elite-coaches' => 'elite-coaches',
        'transformations' => 'transformations', 'results' => 'transformations',
        'testimonials' => 'real-member-stories', 'reviews' => 'real-member-stories', 'stories' => 'real-member-stories',
        'real-member-stories' => 'real-member-stories', 'get-in-touch' => 'inquiry', 'join' => 'inquiry', 'join-now' => 'inquiry',
        'news' => 'news', 'updates' => 'news', 'newsfeed' => 'news',
    ];
    // only bare names/anchors like "#Contact-Us", "/about", "about us" — never real URLs
    if (!preg_match('~^[#/]?[a-z0-9 _-]+$~i', trim($url))) return null;
    $key = str_replace([' ', '_'], '-', strtolower(ltrim(trim($url), '#/')));
    return $map[$key] ?? null;
}

// CMS-3 — build an href for a nav/footer link item ({label, link_type,
// page_slug, url}). 'page' links always go through index.php?slug=...
// (index.php is the generic slug renderer post-CMS-1). '#anchor' links
// only make sense on the homepage itself (that's the only page with those
// section ids) — kept bare there so the smooth-scroll JS still works, but
// prefixed with index.php when rendered from any other page so the link
// still lands somewhere sensible instead of silently no-op-ing.
function pbNavHref(array $item, string $currentSlug): string {
    $base = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
    // A link to a homepage section by its label ("About", "Contact Us", "Location")
    $labelSec = pbSectionAnchor((string)($item['label'] ?? ''));
    if (($item['link_type'] ?? '') === 'page') {
        $slug = $item['page_slug'] ?? 'homepage';
        // "About" set to the Homepage page (or to a page that doesn't exist, like
        // "about" or "contact") would just reload the homepage at the top — send it
        // to the matching section instead.
        $slugSec = pbSectionAnchor($slug);
        $pageExists = $slug === 'homepage' || ($slugSec === null) || (function_exists('getPageBySlug') && getPageBySlug($slug));
        // The inquiry form is printed on every page, so a "Contact" page link
        // always goes straight to it instead of loading a separate page.
        if ($slugSec === 'inquiry' || ($slug !== 'homepage' && $labelSec === 'inquiry')) return '#inquiry';
        // A page named after a homepage section ("about", "location"…) with
        // nothing published on it would open an empty page — use the section.
        if ($slugSec !== null && $pageExists && $slug !== 'homepage') {
            $hasContent = false;
            try { $hasContent = function_exists('getPageSections') && (bool)getPageSections($slug); } catch (Throwable $e) {}
            if (!$hasContent) $pageExists = false;
        }
        if ($slug === 'homepage' && $labelSec !== null && $labelSec !== 'home') {
            return $currentSlug === 'homepage' ? '#' . $labelSec : $base . '/index.php#' . $labelSec;
        }
        if (!$pageExists) {
            return $currentSlug === 'homepage' ? '#' . $slugSec : $base . '/index.php#' . $slugSec;
        }
        return $slug === 'homepage' ? $base . '/index.php' : $base . '/index.php?slug=' . rawurlencode($slug);
    }
    $url = trim((string)($item['url'] ?? ''));
    if ($url === '' || $url === '#') {
        if ($labelSec === null) return '#';
        $url = '#' . $labelSec;   // empty URL: go by the label
    }
    // "index.php#about", "/index.php#contact", a full link back to this site's homepage
    if (preg_match('~^(?:https?://[^#]*/|/)?(?:index\.php)?#([A-Za-z0-9 _-]+)$~', $url, $m)
        && (strpos($url, '://') === false || strpos($url, $base) === 0)) {
        $url = '#' . (pbSectionAnchor($m[1]) ?? $m[1]);
    }
    if (($sec = pbSectionAnchor($url)) !== null) $url = '#' . $sec;
    elseif ($url[0] === '#' && $labelSec !== null) $url = '#' . $labelSec;   // unknown anchor: go by the label
    if ($url[0] === '#') {
        return $currentSlug === 'homepage' ? $url : $base . '/index.php' . $url;
    }
    return $url; // already scheme-checked (pbSafeUrlScheme) at save time
}

// Sprint 18 — DEPRECATED. This produced the filter+clip-path+rotate rendering
// bug (distorted shape outlines). Kept only as a harmless no-op-if-unused
// reference; rendering now uses a layered stroke div instead — see the
// shape-rendering block below and pbSyncShapeStroke() in pb_edit.js.
function pbShapeStrokeFilter(int $w, string $color): string {
    $w = max(1, min($w, 20));
    $d = (int)round($w * 0.7071);
    $offsets = [[$w,0], [-$w,0], [0,$w], [0,-$w], [$d,$d], [$d,-$d], [-$d,$d], [-$d,-$d]];
    $parts = [];
    foreach ($offsets as $o) $parts[] = 'drop-shadow(' . $o[0] . 'px ' . $o[1] . 'px 0 ' . $color . ')';
    return implode(' ', $parts);
}

// ── Builder text + section helpers ─────────────────────────────
// Every pre-made section's text goes through these, so the font, size, color
// and alignment a PM sets in the builder show on the live site, and on the
// builder canvas each text is editable and stylable with the same toolbar as
// Freeform text. $pb_bd: block_data of every loaded section, by section_id.
$pb_bd = [];

/** A section's saved block_data string for $key, or null when it's empty. */
function pbVal(int $sid, string $key): ?string {
    $v = $GLOBALS['pb_bd'][$sid][$key] ?? null;
    return (is_string($v) && trim($v) !== '') ? $v : null;
}

/** Plain text: the saved value or $default, HTML-escaped. */
function pbT(int $sid, string $key, string $default): string {
    return htmlspecialchars(pbVal($sid, $key) ?? $default);
}

/** Rich text (keeps <span class="hi"> accents, bold…): the saved value, re-checked, or the trusted $default. */
function pbR(int $sid, string $key, string $default): string {
    $v = pbVal($sid, $key);
    return $v === null ? $default : pbSanitizeRichHtml($v);
}

/**
 * Attributes for one text element of a section. Everywhere: its saved style as
 * inline CSS after the element's own $base CSS. On the builder canvas also the
 * contenteditable wiring pb_edit.js reads, the style as JSON and $base, so a
 * restyle never drops the element's own CSS.
 * $style: block_data._styles[field], or item._styles[field] for repeater items.
 * $opt: 'rich' keeps inline formatting, 'multi' lets Enter start a new line,
 * 'locked' styles text that's edited elsewhere.
 */
function pbFieldAttrs(int $sid, string $type, string $field, $style, string $base = '', string $opt = ''): string {
    $ts   = pbCleanTextStyle($style);
    $base = trim($base);
    if ($base !== '' && substr($base, -1) !== ';') $base .= ';';
    $css  = $base . pbTextStyleCss($ts);
    $out  = $css !== '' ? ' style="' . htmlspecialchars($css) . '"' : '';
    if (empty($GLOBALS['pb_edit']) || !$sid) return $out;
    $out .= ($opt === 'locked' ? '' : ' contenteditable="true"')
          . ' data-pb-section="' . $sid . '" data-pb-field="' . htmlspecialchars($field)
          . '" data-pb-type="' . htmlspecialchars($type) . '"';
    // 'locked': text kept in sync from elsewhere (a plan's price) — stylable, not editable here
    if ($opt === 'locked') $out .= ' data-pb-locked="true" title="Managed in Settings → Payment Updates"';
    if ($opt === 'rich')  $out .= ' data-pb-richtext="true"';
    if ($opt === 'multi') $out .= ' data-pb-multiline="true"';
    if ($ts)              $out .= ' data-pb-style="' . htmlspecialchars(json_encode($ts)) . '"';
    if ($base !== '')     $out .= ' data-pb-base-style="' . htmlspecialchars($base) . '"';
    return $out;
}

/** pbFieldAttrs() for a top-level field of a one-per-page section ($type = block type). */
function pbF(string $type, string $field, string $base = '', string $opt = ''): string {
    $sid = (int)($GLOBALS['pb_section_ids'][$type] ?? 0);
    return pbFieldAttrs($sid, $type, $field, $GLOBALS['pb_bd'][$sid]['_styles'][$field] ?? null, $base, $opt);
}

/** pbFieldAttrs() for a field of a repeater item (stat, card, plan, post…). */
function pbFI(int $sid, string $type, array $item, string $field, string $base = '', string $opt = ''): string {
    return pbFieldAttrs($sid, $type, $field, $item['_styles'][$field] ?? null, $base, $opt);
}

/** A section's saved background, as CSS for its style attribute. */
function pbSecCss(int $sid): string {
    $s = pbCleanSectionStyle($GLOBALS['pb_bd'][$sid]['_section'] ?? null);
    return isset($s['bg']) ? 'background:' . $s['bg'] . ';' : '';
}

/** Builder canvas: a section's saved style as JSON (pb_edit.js keeps it when saving). */
function pbSecAttr(int $sid): string {
    if (empty($GLOBALS['pb_edit'])) return '';
    $s = pbCleanSectionStyle($GLOBALS['pb_bd'][$sid]['_section'] ?? null);
    return $s ? ' data-pb-sec-style="' . htmlspecialchars(json_encode($s)) . '"' : '';
}

/**
 * The element layer of a pre-made section: text, images, shapes and frames
 * the PM placed on it (page_freeform_elements rows of this section), drawn
 * over the section's own content. Live site: only when something is placed.
 * Builder canvas: always, so elements can be added or dropped onto it.
 */
function pbSectionOverlay(int $sid): void {
    if (!$sid) return;
    $els  = $GLOBALS['cms_freeform_elements'][$sid] ?? [];
    $edit = !empty($GLOBALS['pb_edit']);
    if (!$els && !$edit) return;
    echo '<div class="pb-ff-host pb-overlay-layer"' . ($edit ? ' data-pb-ff-sid="' . $sid . '"' : '') . '>';
    pbRenderFfElements($els, $edit);
    echo '</div>';
}

/** Draw placed elements (Freeform blocks and section layers share this). */
function pbRenderFfElements(array $ff_els, bool $pb_edit): void {
    foreach ($ff_els as $el):
                // Desktop positioning (inline). The `order` value is inert on
                // desktop (parent is not flex) and drives the stack on mobile,
                // where the media query flips the parent to flex-column.
                $el_x = (int)$el['pos_x']; $el_y = (int)$el['pos_y'];
                $el_w = (int)$el['width']; $el_h = (int)$el['height'];
                $el_z = (int)$el['z_index']; $el_mo = (int)$el['mobile_order'];
                $el_style = 'position:absolute;left:'.$el_x.'px;top:'.$el_y.'px;'
                          . 'width:'.$el_w.'px;height:'.$el_h.'px;z-index:'.$el_z.';order:'.$el_mo.';';

                // Sprint 29 — opacity (any element type) and flip (images/
                // shapes only — mirrors the editor's isImg||isShape check on
                // the Flip UI, and pbRotationStyle()'s composition logic).
                // Decoded once here rather than reusing $imst/$tsPeek below,
                // since those are scoped inside their own per-type branches
                // and this needs to run for every element regardless of type.
                $tsAll = json_decode($el['text_style'] ?? '{}', true) ?: [];
                if (isset($tsAll['opacity']) && $tsAll['opacity'] !== '' && (int)$tsAll['opacity'] !== 100) {
                    $elOp = max(0, min(100, (float)$tsAll['opacity']));
                    $el_style .= 'opacity:'.($elOp / 100).';';
                }
                $elFlipTransform = trim((!empty($tsAll['flip_h']) ? 'scaleX(-1) ' : '')
                                       . (!empty($tsAll['flip_v']) ? 'scaleY(-1) ' : ''));
                // Phase 2 — image frame: radius/border/shadow/object-fit on the img itself
                $is_ff_img = ($el['element_type'] === 'image' && !empty($el['image_src']));
                $imgFit = '';
                if ($is_ff_img) {
                    $imst = json_decode($el['text_style'] ?? '{}', true) ?: [];
                    if (isset($imst['radius'])) {
                        $rad = (int)$imst['radius'];
                        $imgFit .= 'border-radius:'.($rad >= 9999 ? '50%' : $rad.'px').';';
                    }
                    $bw = (int)($imst['border_w'] ?? 0);
                    if ($bw > 0) {
                        $bc = preg_replace('/[^#0-9a-z(),.% ]/i', '', (string)($imst['border_c'] ?? '#ffffff'));
                        $imgFit .= 'border:'.$bw.'px solid '.($bc !== '' ? $bc : '#ffffff').';box-sizing:border-box;';
                    }
                    $sh = (string)($imst['shadow'] ?? '');
                    if ($sh === 'soft')   $imgFit .= 'box-shadow:0 4px 14px rgba(0,0,0,.18);';
                    if ($sh === 'strong') $imgFit .= 'box-shadow:0 10px 30px rgba(0,0,0,.34);';
                    $of = (string)($imst['object_fit'] ?? '');
                    if (in_array($of, ['cover','contain','fill'], true)) $imgFit .= 'object-fit:'.$of.';';
                    // Sprint 15 — crop focal point (only meaningful with object-fit:cover)
                    $ifx = isset($imst['focal_x']) ? (float)$imst['focal_x'] : 50;
                    $ify = isset($imst['focal_y']) ? (float)$imst['focal_y'] : 50;
                    if ($ifx != 50 || $ify != 50) {
                        $ifx = max(0, min(100, $ifx)); $ify = max(0, min(100, $ify));
                        $imgFit .= 'object-position:'.$ifx.'% '.$ify.'%;';
                    }
                    // Sprint 20 FIX — rotation goes on the WRAPPER, not the img tag.
                    // Previously it was in $imgFit (on the <img>), causing the image to
                    // spin inside a static box. Now the whole container box rotates.
                    $irot = isset($imst['rotation']) ? fmod((float)$imst['rotation'], 360) : 0;
                    if ($irot < 0) $irot += 360;
                    $imgTransform = trim(($irot != 0 ? 'rotate('.$irot.'deg) ' : '') . $elFlipTransform);
                    if ($imgTransform !== '') {
                        $el_style .= 'transform:'.$imgTransform.';overflow:visible;';
                    }
                    if ($imgFit !== '') $el_style .= 'overflow:visible;';
                    // Sprint 22 — frame_kind: apply clip-path mask to the img (not wrapper)
                    // so the image renders inside the chosen shape. Mirrors PB_FRAME_CLIP_PATHS.
                    $frameClipPaths = [
                        'circle'        => 'circle(50% at 50% 50%)',
                        'arch'          => 'polygon(0% 100%,0% 45%,2% 28%,7% 15%,16% 5%,28% 1%,50% 0%,72% 1%,84% 5%,93% 15%,98% 28%,100% 45%,100% 100%)',
                        'diamond'       => 'polygon(50% 0%, 100% 50%, 50% 100%, 0% 50%)',
                        'hexagon'       => 'polygon(25% 0%, 75% 0%, 100% 50%, 75% 100%, 25% 100%, 0% 50%)',
                        'star'          => 'polygon(50% 0%,61% 35%,98% 35%,68% 57%,79% 91%,50% 70%,21% 91%,32% 57%,2% 35%,39% 35%)',
                        'triangle'      => 'polygon(50% 0%, 0% 100%, 100% 100%)',
                        'chevron'       => 'polygon(0% 0%, 75% 0%, 100% 50%, 75% 100%, 0% 100%, 25% 50%)',
                        'arrow'         => 'polygon(0% 20%, 60% 20%, 60% 0%, 100% 50%, 60% 100%, 60% 80%, 0% 80%)',
                        'badge'         => 'polygon(50% 0%,60% 15%,80% 10%,75% 30%,95% 40%,80% 55%,85% 78%,65% 78%,50% 100%,35% 78%,15% 78%,20% 55%,5% 40%,25% 30%,20% 10%,40% 15%)',
                        'parallelogram' => 'polygon(20% 0%, 100% 0%, 80% 100%, 0% 100%)',
                    ];
                    $fk = (string)($imst['frame_kind'] ?? '');
                    if ($fk !== '' && isset($frameClipPaths[$fk])) {
                        $imgFit .= 'clip-path:'.$frameClipPaths[$fk].';';
                        $el_style .= 'overflow:visible;';
                    }
                }
                // Sprint 20 — rotation always goes on the wrapper, for both images and shapes.
                // For shapes, compute it here from $tsPeek (which we already have for overflow).
                if (!$is_ff_img && $el['element_type'] !== 'image') {
                    $tsPeek = json_decode($el['text_style'] ?? '{}', true) ?: [];
                    if (!empty($tsPeek['shape'])) {
                        // Overflow for stroke layer
                        if ((int)($tsPeek['border_w'] ?? 0) > 0) $el_style .= 'overflow:visible;';
                        // Rotation on wrapper
                        $srotPeek = isset($tsPeek['rotation']) ? fmod((float)$tsPeek['rotation'], 360) : 0;
                        if ($srotPeek < 0) $srotPeek += 360;
                        $shapeTransform = trim(($srotPeek != 0 ? 'rotate('.$srotPeek.'deg) ' : '') . $elFlipTransform);
                        if ($shapeTransform !== '') $el_style .= 'transform:'.$shapeTransform.';overflow:visible;';
                    }
                }
            ?>
            <div class="pb-ff-el" data-pb-element-id="<?= (int)$el['element_id'] ?>"<?= $pb_edit ? ' data-pb-text-style="'.htmlspecialchars($el['text_style'] ?? '{}', ENT_QUOTES).'"' : '' ?> style="<?= $el_style ?>">
                <?php if ($is_ff_img): ?>
                    <img class="pb-ff-img"
                         src="<?= htmlspecialchars(pbAssetUrl($el['image_src'])) ?>"
                         alt="<?= htmlspecialchars($el['image_alt'] ?? '') ?>"<?= $imgFit ? ' style="'.$imgFit.'"' : '' ?>>
                <?php else:
                    $ts = json_decode($el['text_style'] ?? '{}', true) ?: [];
                    if (!empty($ts['shape'])):
                        // Phase 2.5 — shape element: a filled box with optional radius / border,
                        // or (Phase 3) a clip-path shape (triangle/star/etc.) via shape_kind.
                        $sstyle = 'width:100%;height:100%;box-sizing:border-box;display:block;';
                        $sfill  = preg_replace('/[^#0-9a-z(),.% ]/i', '', (string)($ts['fill'] ?? '#dc3545'));
                        $sstyle .= 'background:'.($sfill !== '' ? $sfill : '#dc3545').';';
                        // Keep in sync with PB_SHAPE_CLIP_PATHS in pb_edit.js
                        $shapeClipPaths = [
                            'triangle'      => 'polygon(50% 0%, 0% 100%, 100% 100%)',
                            'pentagon'      => 'polygon(50% 0%, 100% 38%, 82% 100%, 18% 100%, 0% 38%)',
                            'hexagon'       => 'polygon(25% 0%, 75% 0%, 100% 50%, 75% 100%, 25% 100%, 0% 50%)',
                            'star'          => 'polygon(50% 0%, 61% 35%, 98% 35%, 68% 57%, 79% 91%, 50% 70%, 21% 91%, 32% 57%, 2% 35%, 39% 35%)',
                            'arrow'         => 'polygon(0% 20%, 60% 20%, 60% 0%, 100% 50%, 60% 100%, 60% 80%, 0% 80%)',
                            // Sprint 21 — new shapes
                            'diamond'       => 'polygon(50% 0%, 100% 50%, 50% 100%, 0% 50%)',
                            'cross'         => 'polygon(35% 0%,65% 0%,65% 35%,100% 35%,100% 65%,65% 65%,65% 100%,35% 100%,35% 65%,0% 65%,0% 35%,35% 35%)',
                            'chevron'       => 'polygon(0% 0%, 75% 0%, 100% 50%, 75% 100%, 0% 100%, 25% 50%)',
                            'parallelogram' => 'polygon(20% 0%, 100% 0%, 80% 100%, 0% 100%)',
                            'badge'         => 'polygon(50% 0%,60% 15%,80% 10%,75% 30%,95% 40%,80% 55%,85% 78%,65% 78%,50% 100%,35% 78%,15% 78%,20% 55%,5% 40%,25% 30%,20% 10%,40% 15%)',
                        ];
                        // Sprint 20 FIX — rotation is on the wrapper (set via $tsPeek above).
                        // Remove it from $sstyle so the inner content div has NO transform,
                        // keeping clip-path, fill, and stroke all axis-aligned inside the
                        // already-rotated container.
                        $rotCss = ''; // rotation handled by wrapper — do not apply here
                        $strokeDiv = '';
                        $sKind = (string)($ts['shape_kind'] ?? '');
                        if ($sKind !== '' && isset($shapeClipPaths[$sKind])) {
                            // Clip-path shapes own their full outline — radius/border are skipped.
                            // Sprint 18 BUG FIX: the old filter:drop-shadow() stroke broke when
                            // combined with clip-path + rotate() on the same element (browsers
                            // compute the filter's paint region inconsistently in that combo,
                            // which is what produced the distorted "triangle" in testing). Fixed
                            // by rendering the stroke as a second, slightly-larger clip-path layer
                            // behind the fill — same technique as pbSyncShapeStroke() in pb_edit.js.
                            $sstyle .= 'clip-path:'.$shapeClipPaths[$sKind].';';
                            $sstyle .= $rotCss;
                            $sbw = (int)($ts['border_w'] ?? 0);
                            if ($sbw > 0) {
                                $sbw = max(1, min($sbw, 40));
                                $sbc = preg_replace('/[^#0-9a-z(),.% ]/i', '', (string)($ts['border_c'] ?? '#ffffff'));
                                $strokeStyle = 'position:absolute;left:-'.$sbw.'px;top:-'.$sbw.'px;'
                                             . 'width:calc(100% + '.($sbw*2).'px);height:calc(100% + '.($sbw*2).'px);'
                                             . 'box-sizing:border-box;clip-path:'.$shapeClipPaths[$sKind].';'
                                             . 'background:'.($sbc !== '' ? $sbc : '#ffffff').';'.$rotCss;
                                $strokeDiv = '<div class="pb-ff-shape-stroke" style="'.$strokeStyle.'"></div>';
                                // (overflow:visible for this case is already set on $el_style above,
                                // before the wrapper <div> was printed — see the $tsPeek block.)
                            }
                        } else {
                            if (isset($ts['radius'])) {
                                $srad = (int)$ts['radius'];
                                $sstyle .= 'border-radius:'.($srad >= 9999 ? '50%' : $srad.'px').';';
                            }
                            $sbw = (int)($ts['border_w'] ?? 0);
                            if ($sbw > 0) {
                                $sbc = preg_replace('/[^#0-9a-z(),.% ]/i', '', (string)($ts['border_c'] ?? '#ffffff'));
                                $sstyle .= 'border:'.$sbw.'px solid '.($sbc !== '' ? $sbc : '#ffffff').';';
                            }
                            $sstyle .= $rotCss;
                        }
                ?>
                    <?= $strokeDiv ?><div class="pb-ff-text" style="<?= $sstyle ?>"></div>
                <?php else:
                    // same font / size / color rules as section text (pbTextStyleCss)
                    $tstyle = pbTextStyleCss($ts);
                ?>
                    <div class="pb-ff-text" style="<?= htmlspecialchars($tstyle) ?>"><?= nl2br(htmlspecialchars($el['content'] ?? '')) ?></div>
                <?php endif; ?>
                <?php endif; ?>
            </div>
    <?php endforeach;
}

// Defaults — use BASE_URL-aware paths so they work on both XAMPP and VPS
$_base = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
$cms_hero_headline        = 'Transform Your Body, Transform Your Life';
$cms_hero_subtext         = 'JC Fitness is a world-class gym in General Trias, Cavite — built by <strong>PBA player Jack Corpuz</strong> for everyone who refuses to settle.';
$cms_about_body           = 'Founded by PBA professional <strong>Jack Corpuz</strong>, JC Fitness brings the discipline and excellence of professional athletics to everyday training. Whether you\'re a beginner or a seasoned athlete — this is your arena.';
$cms_hero_bg              = $_base . '/assets/images/gym1.png';
$cms_hero_bg_width        = null; // Sprint 3b: Hero bg_image never gets a resize handle, this stays null forever in practice
$cms_hero_badge           = 'Owned by PBA Player Jack Corpuz';
$cms_hero_cta_primary     = ['label' => 'Join Now',    'url' => '#inquiry'];
$cms_hero_cta_secondary   = ['label' => 'Learn More',  'url' => '#about'];
$cms_hero_stats           = [
    ['value' => '24', 'suffix' => '/7',  'label' => 'Always Open'],
    ['value' => '4.9','suffix' => '★',   'label' => 'Top Rated'],
    ['value' => '100','suffix' => '%',   'label' => 'Committed'],
];
$cms_about_image_main     = $_base . '/assets/images/gym2.png';
$cms_about_image_width    = null; // Sprint 3b — percent width set via the resize handle, null = render at natural size
$cms_about_image_accent   = $_base . '/assets/images/gym3.png';
$cms_about_image_badge    = 'PBA Standard';
$cms_about_heading        = "BUILT ON A<br /><span class=\"hi\">CHAMPION'S</span><br /><span class=\"ho\">STANDARDS.</span>";
$cms_about_eyebrow        = 'About Us';
$cms_location_address     = "2nd Floor, 2358, Brgy. Buenavista I<br />General Trias, Cavite 4107";
$cms_location_phone       = '+63 908 748 4409';
$cms_location_phone_raw   = '+639087484409';
$cms_location_hours       = 'Open 24 Hours · 7 Days a Week';
$cms_location_map_url     = '#';
$cms_location_directions_url = '';
$cms_quote_text           = '"I built JC Fitness because I know what it takes to compete at the highest level. I wanted to give everyone in Cavite access to that same standard."';
$cms_quote_cite           = '— Jack Corpuz, PBA Player & Founder';
$cms_pricing_eyebrow      = 'Membership Plans';
$cms_pricing_heading      = 'Choose Your Plan';
// Only shown before the price list has written the real table (includes/pricing_schema.php) —
// the same plans, so a fresh database never advertises the retired Basic / Premium tiers.
$cms_pricing_tiers        = [
    [
        'name' => 'Monthly · 12-month contract', 'price' => '1,800', 'period' => '/month',
        'cta_label' => 'Get Started', 'is_featured' => true,
        'features' => [['text' => '12-month contract'], ['text' => 'Billed every month'], ['text' => 'Full gym floor access']],
    ],
    [
        'name' => 'Monthly · 6-month contract', 'price' => '2,100', 'period' => '/month',
        'cta_label' => 'Get Started', 'is_featured' => false,
        'features' => [['text' => '6-month contract'], ['text' => 'Billed every month'], ['text' => 'Full gym floor access']],
    ],
    [
        'name' => 'Paid in full · 3 months', 'price' => '6,000', 'period' => '/ 3 months',
        'cta_label' => 'Get Started', 'is_featured' => false,
        'features' => [['text' => 'Pay once for 3 months'], ['text' => '₱2,000 a month'], ['text' => 'Full gym floor access']],
    ],
];
$cms_gallery_images       = [
    ['src' => $_base . '/assets/images/gym1.png', 'alt' => 'Gym floor',    'label' => 'Main Floor'],
    ['src' => $_base . '/assets/images/gym2.png', 'alt' => 'Free weights', 'label' => 'Free Weights'],
    ['src' => $_base . '/assets/images/gym3.png', 'alt' => 'Cardio zone',  'label' => 'Cardio Zone'],
    ['src' => $_base . '/assets/images/gym2.png', 'alt' => 'Training',     'label' => 'Training'],
    ['src' => $_base . '/assets/images/gym3.png', 'alt' => 'Strength area','label' => 'Strength Area'],
];

// Spacer blocks AND Stats Row blocks are multi-instance — each rendered
// inline at its own real position via the $pb_order-driven flex layout below.
// Each spacer entry: [ 'section_id' => int, 'height_px' => int, 'is_active' => bool, 'display_order' => int ]
$cms_spacers = [];
// Each stats-row entry: [ 'section_id' => int, 'items' => array, 'is_active' => bool, 'display_order' => int ]
$cms_stats_rows = [];
// Each freeform-block entry: [ 'section_id' => int, 'canvas_height' => int, 'is_active' => bool, 'display_order' => int ]
// F1 renders an empty fixed-height canvas; child elements (text/image) come in later sprints.
$cms_freeform_blocks = [];
// F2: map of [ section_id => [elements...] ] for the freeform blocks above.
$cms_freeform_elements = [];

// Visibility flags — default true (show everything) so the site looks normal
// if the builder has no published data yet. Set to false only when the builder
// explicitly has that block type in the DB but it is toggled off (is_active=0).
$show_hero     = true;
$show_about    = true;
$show_features = true;
$show_pricing  = true;
$show_gallery  = true;
$show_location = true;
$show_inquiry  = true; // inquiry/contact is always shown (no builder block for it)

// RS-6 — top_trainer is a NEW-ERA block: unlike the legacy sections above
// there is no hardcoded fallback, so it only shows once the PM adds it in
// the builder (default false, flipped by builder_controls below).
$show_top_trainer = false;
$cms_tt_heading   = 'Meet Our Elite Coaches';
$cms_tt_max       = 3;   // legacy display-option key from the old builder block_data shape; unused by the current render

// RS-7/8 — same new-era rule: visible only after the PM adds them.
$show_gym_testimonials = false;
$cms_gt_heading        = 'Real Member Stories';
$cms_gt_max            = 10;  // max quotes cycled through the carousel (both gym + trainer sourced)
$show_transformations  = false;
$cms_tf_heading        = 'Real Transformations';
$cms_tf_motivation     = 'Your only competition is who you were yesterday.';
$cms_tf_gap            = 20; // px — spacing between before/after cards, adjustable on canvas
$cms_tf_items          = []; // items array, captured from this section's own block_data below

// Feedback Intelligence enhancement — same new-era rule: visible only
// after the PM adds it in the builder.
$show_gym_pulse  = false;
$cms_gp_heading  = 'Gym Pulse';

// News & Updates — same new-era rule: visible only after the PM adds it in
// the builder. Posts are this section's own items, edited on the canvas; a new
// section starts with these starter posts (the gym's own photos) as its draft.
$show_newsfeed   = false;
$cms_nf_heading  = 'News &amp; Updates';
$cms_nf_subtitle = 'Promos, events and schedule changes, straight from the team.';
$cms_nf_items    = [
    ['images' => ['assets/images/news/news-training-floor.jpg', 'assets/images/news/news-machines.jpg', 'assets/images/news/news-free-weights.jpg', 'assets/images/news/news-dumbbells.jpg'], 'tag' => 'Announcement', 'date' => date('M j, Y'),
     'title' => 'Welcome to the JC Fitness newsfeed',
     'body'  => 'This is where we share promos, events, schedule changes and club news. Check back often so you never miss an update.'],
    ['images' => ['assets/images/news/news-community-lift.jpg', 'assets/images/news/news-member-spotlight.jpg'], 'tag' => 'Event', 'date' => date('M j, Y', strtotime('-3 days')),
     'title' => 'Community lift day',
     'body'  => 'Train alongside other members and our coaches in a guided group session. Ask the front desk for the next schedule and save your spot.'],
    ['images' => ['assets/images/news/news-dumbbells.jpg'], 'tag' => 'Promo', 'date' => date('M j, Y', strtotime('-7 days')),
     'title' => 'Membership deals this month',
     'body'  => "Ask our team about this month's membership offers and first-visit perks for new members."],
    ['images' => ['assets/images/news/news-member-spotlight.jpg'], 'tag' => 'Member spotlight', 'date' => date('M j, Y', strtotime('-11 days')),
     'title' => 'Consistency pays off',
     'body'  => 'A shout-out to every member putting in the work week after week. Tag us in your progress posts for a chance to be featured here.'],
    ['images' => ['assets/images/news/news-coach-tip.jpg'], 'tag' => 'Coach tip', 'date' => date('M j, Y', strtotime('-15 days')),
     'title' => 'Warm up before you lift',
     'body'  => 'Five minutes of light cardio and mobility work gets your joints ready, so you lift better and more safely.'],
];

// Track which block types the builder knows about.
// If a block type IS in the DB (active or not), we let the builder control it.
// If it is NOT in the DB at all, we fall back to showing the hardcoded section.
$builder_controls = [];

try {
    require_once __DIR__ . '/includes/database.php';
    require_once __DIR__ . '/includes/page_builder_functions.php';

    // CMS-1 — resolve $pb_slug (from ?slug=, regex-sanitized above) against
    // the real pages table. Public requests for an unknown/deleted/
    // unpublished slug 404 instead of silently rendering someone else's
    // content under a made-up URL. Preview/edit mode (only reachable via
    // the role-gated Page Builder iframe, which only ever requests slugs
    // from its own Pages list) falls back to 'homepage' instead of 404ing
    // so a stale/mistyped iframe URL never dead-ends the builder itself.
    $__page = getPageBySlug($pb_slug);
    if (!$__page && ($_pb_is_preview || $pb_edit)) {
        $pb_slug = 'homepage';
        $__page  = getPageBySlug('homepage');
    }
    if (!$__page || (!$__page['is_published'] && !$_pb_is_preview && !$pb_edit)) {
        http_response_code(404);
        // In the builder's Published view there's nothing live to show — and no
        // "Return home" link, which would leave the builder for the public site.
        echo '<!DOCTYPE html><html><head><title>Page Not Found — JC Fitness</title>'
           . '<meta charset="UTF-8"></head><body style="font-family:sans-serif;text-align:center;padding:80px 20px;color:#333;">'
           . ($pb_view_live
               ? '<h1 style="font-size:1.6rem;margin-bottom:.5rem;">Not published</h1><p>This page isn’t on the live site yet.</p>'
               : '<h1 style="font-size:2.2rem;margin-bottom:.5rem;">404</h1><p>That page could not be found.</p>'
                 . '<p><a href="' . htmlspecialchars(rtrim(BASE_URL, '/')) . '/index.php" style="color:#dc3545;">Return home</a></p>')
           . '</body></html>';
        exit;
    }

    // Use draft sections whenever we're inside the builder canvas ($pb_edit=1) or
    // explicitly previewing drafts ($_pb_is_preview) — both need to see hidden-but-
    // still-active sections so pb_section_ids stays populated for them. Without this,
    // toggling a section off makes it drop out of getPageSections() (published-only),
    // pb_section_ids[block_type] never gets set, data-pb-section-id renders as "0",
    // and every subsequent toggle/edit click on that section fails with "Invalid ID."
    // The public-facing site (neither flag set) still uses getPageSections() so
    // visitors never see unpublished drafts.
    $pb_sections = ($_pb_is_preview || $pb_edit)
        ? getDraftPageSections($pb_slug)
        : getPageSections($pb_slug);

    // CMS-3 — site-wide nav/footer, page_slug='__site__' (never a real
    // page). saveSiteSection() always publishes immediately (it's a plain
    // settings form, not draft/publish like canvas blocks), so a
    // published check here is really just "does the row exist and hasn't
    // been unpublished some other way." If either is missing, $__nav /
    // $__footer stay null and the markup below falls back to the
    // original hardcoded nav/footer so the site never ships broken/empty.
    $__nav_section    = getSiteSection('navigation');
    $__footer_section = getSiteSection('footer');
    $__nav    = ($__nav_section && $__nav_section['is_published'])
        ? (json_decode($__nav_section['block_data'], true) ?: null) : null;
    $__footer = ($__footer_section && $__footer_section['is_published'])
        ? (json_decode($__footer_section['block_data'], true) ?: null) : null;

    // Sprint 28 — shared with page_builder.php so the inline insert-drawer
    // (rendered here, inside the iframe) and the sidebar Blocks panel never
    // drift out of sync on icons/labels/singleton rules. Only actually used
    // in $pb_edit mode below, but cheap enough to always load.
    require_once __DIR__ . '/includes/block_meta.php';
    $pb_type_counts = pbComputeTypeCounts($pb_sections);

    // Also fetch ALL sections (including inactive) so we know which block types
    // the builder is managing — used to decide whether to hide toggled-off sections.
    $pb_all = [];
    try {
        $db_tmp  = Database::getInstance();
        $pb_all  = $db_tmp->query(
            "SELECT block_type, is_active FROM page_sections
             WHERE page_slug = :slug AND is_deleted = 0"
        )->bind(':slug', $pb_slug)->resultSet();
    } catch (Exception $e) { /* ignore — fall back to showing everything */ }

    // Build a map: block_type => is_active
    // Use MAX (if ANY row of that type is active, treat the block type as active).
    // This prevents the 20 duplicate Pricing Table rows from hiding the section
    // just because one of the junk rows happens to have is_active=0.
    foreach ($pb_all as $row) {
        $bt = $row['block_type'];
        $builder_controls[$bt] = max((int)($builder_controls[$bt] ?? 0), (int)$row['is_active']);
    }

    // Apply visibility: if the builder manages a block type and it is inactive, hide it
    if (isset($builder_controls['hero']))       $show_hero     = (bool)$builder_controls['hero'];
    if (isset($builder_controls['text_image'])) $show_about    = (bool)$builder_controls['text_image'];
    if (isset($builder_controls['features']))   $show_features = (bool)$builder_controls['features'];
    if (isset($builder_controls['pricing']))    $show_pricing  = (bool)$builder_controls['pricing'];
    if (isset($builder_controls['gallery']))    $show_gallery  = (bool)$builder_controls['gallery'];
    if (isset($builder_controls['location']))   $show_location = (bool)$builder_controls['location'];
    if (isset($builder_controls['top_trainer'])) $show_top_trainer = (bool)$builder_controls['top_trainer']; // RS-6
    if (isset($builder_controls['gym_testimonials'])) $show_gym_testimonials = (bool)$builder_controls['gym_testimonials']; // RS-7
    if (isset($builder_controls['transformations']))  $show_transformations  = (bool)$builder_controls['transformations'];  // RS-8
    if (isset($builder_controls['gym_pulse']))  $show_gym_pulse  = (bool)$builder_controls['gym_pulse'];
    if (isset($builder_controls['newsfeed']))   $show_newsfeed   = (bool)$builder_controls['newsfeed'];
    // Archived sections (is_active = 0) stay off the builder canvas too, just
    // like the live site — the Sections panel lists them under Archived.

    // ── Section ordering (fix) ──────────────────────────
    // Legacy fixed-template defaults — used ONLY when a singleton type has
    // no DB row at all yet (so the site still looks right before the PM
    // ever touches the builder). Odd numbers so they never collide with
    // the real *10 increments pbSaveOrder()/pbReorderWithNewBlock() assign
    // once a type is actually managed by the builder.
    $pb_order = [
        'hero' => 5, 'text_image' => 15, 'features' => 25, 'transformations' => 27,
        'pricing' => 35, 'gallery' => 45, 'top_trainer' => 51, 'gym_testimonials' => 52, 'gym_pulse' => 53, 'location' => 55,
        'newsfeed' => 57,
    ];
    $pb_singleton_seen = []; // block_type => true once its first real row is used

    foreach ($pb_sections as $sec) {
        $d  = json_decode($sec['block_data'] ?? '{}', true) ?: [];
        $bt = $sec['block_type'];
        $pb_bd[(int)$sec['section_id']] = $d;   // read by pbT()/pbF()/pbSecCss() at render

        // stats/spacer are multi-instance — every row renders as its own
        // section, in its own position. Everything else is a singleton:
        // only the FIRST row of each type sets section_id/data/order, so
        // duplicate junk rows (e.g. the 20 duplicate Pricing rows) are
        // ignored instead of overwriting section_id with whichever row
        // happened to load last (that mismatch used to make pb_edit.js
        // edit a different row than the one actually shown on the page).
        // PB-C2 family fix: derive from block_meta.php ($pb_multi_instance)
        // instead of a hardcoded copy that could drift.
        $is_multi = in_array($bt, $pb_multi_instance, true);
        if (!$is_multi) {
            if (!empty($pb_singleton_seen[$bt])) continue;
            $pb_singleton_seen[$bt] = true;
            $pb_section_ids[$bt] = (int)$sec['section_id'];
            if (isset($pb_order[$bt])) $pb_order[$bt] = (int)$sec['display_order'];
        }

        switch ($bt) {
            case 'hero':
                if (!empty($d['headline']))            $cms_hero_headline      = htmlspecialchars($d['headline']);
                if (!empty($d['subtext']))             $cms_hero_subtext       = $d['subtext'];
                if (!empty($d['bg_image']) && (!is_array($d['bg_image']) || !empty($d['bg_image']['src']))) {
                    // Sprint 3b — bg_image moved from a bare string to { src, alt, width }.
                    // Old rows published before this sprint are still plain strings; no DB
                    // migration runs, so both shapes have to be handled here forever (or
                    // until every row happens to get re-saved). Hero never offers a resize
                    // handle, so $cms_hero_bg_width will be null in practice, but we still
                    // read it defensively in case stray data ever ends up there. The outer
                    // condition also checks ['src'] explicitly — empty() on a non-empty array
                    // is always false even when src itself is '', which would otherwise let
                    // an empty src slip past and blank out the hardcoded fallback image.
                    if (is_array($d['bg_image'])) {
                        $cms_hero_bg       = pbAssetUrl($d['bg_image']['src'] ?? '');
                        $cms_hero_bg_width = isset($d['bg_image']['width']) && is_numeric($d['bg_image']['width']) ? (float)$d['bg_image']['width'] : null;
                    } else {
                        $cms_hero_bg       = pbAssetUrl($d['bg_image']);
                        $cms_hero_bg_width = null;
                    }
                }
                if (!empty($d['badge_text']))          $cms_hero_badge         = htmlspecialchars($d['badge_text']);
                if (!empty($d['cta_primary_label']))   $cms_hero_cta_primary   = ['label' => htmlspecialchars($d['cta_primary_label']),   'url' => htmlspecialchars($d['cta_primary_url']   ?? '#inquiry')];
                if (!empty($d['cta_secondary_label'])) $cms_hero_cta_secondary = ['label' => htmlspecialchars($d['cta_secondary_label']), 'url' => htmlspecialchars($d['cta_secondary_url'] ?? '#about')];
                if (!empty($d['items']))               $cms_hero_stats         = $d['items'];
                break;
            case 'text_image':
                if (!empty($d['body']))         $cms_about_body         = $d['body'];
                if (!empty($d['image']) && (!is_array($d['image']) || !empty($d['image']['src']))) {
                    // Sprint 3b — same string-vs-object handling as bg_image above, except
                    // this field DOES get a resize handle (30–100% clamp), so width is real.
                    if (is_array($d['image'])) {
                        $cms_about_image_main  = pbAssetUrl($d['image']['src'] ?? '');
                        $cms_about_image_width = isset($d['image']['width']) && is_numeric($d['image']['width']) ? (float)$d['image']['width'] : null;
                    } else {
                        $cms_about_image_main  = pbAssetUrl($d['image']);
                        $cms_about_image_width = null;
                    }
                }
                // the accent photo is replaceable on the canvas too ({src, alt, width} like image)
                $acc = $d['image_accent'] ?? null;
                $acc = is_array($acc) ? ($acc['src'] ?? '') : (string)$acc;
                if ($acc !== '')                $cms_about_image_accent = pbAssetUrl($acc);
                if (!empty($d['eyebrow']))      $cms_about_eyebrow      = htmlspecialchars($d['eyebrow']);
                if (!empty($d['image_badge']))  $cms_about_image_badge  = htmlspecialchars($d['image_badge']);
                break;
            case 'gallery':
                if (!empty($d['images']) && is_array($d['images'])) {
                    $cms_gallery_images = array_map(function($img) {
                        return [
                            'src'   => pbAssetUrl($img['src'] ?? ''),
                            // raw — the render escapes them (escaping here too showed &amp;)
                            'alt'   => (string)($img['alt']   ?? ''),
                            'label' => (string)($img['label'] ?? ''),
                            // Sprint 3b — clamped 50–100% client-side; still re-validated here
                            // in case a row is ever edited directly outside the builder.
                            'width' => isset($img['width']) && is_numeric($img['width']) ? (float)$img['width'] : null,
                            '_styles' => $img['_styles'] ?? [],
                        ];
                    }, $d['images']);
                }
                break;
            case 'quote':
                if (!empty($d['text'])) $cms_quote_text = $d['text'];
                if (!empty($d['cite'])) $cms_quote_cite = htmlspecialchars($d['cite']);
                break;
            case 'pricing':
                if (!empty($d['eyebrow'])) $cms_pricing_eyebrow = htmlspecialchars($d['eyebrow']);
                if (!empty($d['heading'])) $cms_pricing_heading = htmlspecialchars($d['heading']);
                if (!empty($d['tiers']) && is_array($d['tiers'])) $cms_pricing_tiers = $d['tiers'];
                break;
            case 'location':
                if (!empty($d['address']))        $cms_location_address      = nl2br(htmlspecialchars($d['address']));
                if (!empty($d['phone']))          { $cms_location_phone      = htmlspecialchars($d['phone']); $cms_location_phone_raw = preg_replace('/[^0-9+]/', '', $d['phone']); }
                if (!empty($d['hours']))          $cms_location_hours        = htmlspecialchars($d['hours']);
                if (!empty($d['map_embed']))      $cms_location_map_url      = htmlspecialchars($d['map_embed']);
                if (!empty($d['directions_url']) && pbSafeUrlScheme($d['directions_url'])) $cms_location_directions_url = htmlspecialchars($d['directions_url']);
                break;
            case 'stats':
                $cms_stats_rows[] = [
                    'section_id'    => (int)$sec['section_id'],
                    'items'         => (!empty($d['items']) && is_array($d['items'])) ? $d['items'] : [
                        ['value' => '0', 'suffix' => '', 'label' => 'Label'],
                        ['value' => '0', 'suffix' => '', 'label' => 'Label'],
                        ['value' => '0', 'suffix' => '', 'label' => 'Label'],
                    ],
                    'is_active'     => (bool)($builder_controls['stats'] ?? true),
                    'display_order' => (int)$sec['display_order'],
                ];
                break;
            case 'spacer':
                $cms_spacers[] = [
                    'section_id'    => (int)$sec['section_id'],
                    'height_px'     => max(10, min(400, (int)($d['height_px'] ?? 40))),
                    'is_active'     => (bool)($builder_controls['spacer'] ?? true),
                    'display_order' => (int)$sec['display_order'],
                ];
                break;
            case 'freeform':
                // F1: collect an empty fixed-height canvas. Child elements
                // (page_freeform_elements) are rendered in a later sprint.
                $cms_freeform_blocks[] = [
                    'section_id'    => (int)$sec['section_id'],
                    'canvas_height' => max(100, min(2000, (int)($d['canvas_height'] ?? 400))),
                    'is_active'     => (bool)($builder_controls['freeform'] ?? true),
                    'display_order' => (int)$sec['display_order'],
                ];
                break;
            case 'top_trainer':
                // RS-6 — display options only; the trainer + testimonials are
                // resolved live at render time from the analytics tables.
                if (!empty($d['heading'])) $cms_tt_heading = htmlspecialchars($d['heading']);
                if (!empty($d['max_testimonials'])) $cms_tt_max = max(1, min(6, (int)$d['max_testimonials']));
                break;
            case 'gym_testimonials':
                // RS-7 — display options only; quotes resolve live from
                // PM-approved gym_sentiment feedback.
                if (!empty($d['heading'])) $cms_gt_heading = htmlspecialchars($d['heading']);
                if (!empty($d['max_testimonials'])) $cms_gt_max = max(1, min(10, (int)$d['max_testimonials']));
                break;
            case 'transformations':
                // RS-8 — display options; items come from THIS section's own
                // block_data (captured here since $d is only valid inside this
                // loop — the render further down needs its own variable).
                if (!empty($d['heading']))    $cms_tf_heading    = htmlspecialchars($d['heading']);
                if (!empty($d['motivation'])) $cms_tf_motivation = htmlspecialchars($d['motivation']);
                if (isset($d['gap']) && is_numeric($d['gap'])) $cms_tf_gap = max(8, min(48, (int)$d['gap']));
                $cms_tf_items = is_array($d['items'] ?? null) ? $d['items'] : [];
                break;
            case 'gym_pulse':
                // Display options only; stats resolve live from
                // gym_sentiment / ai_feedback_summaries at render time.
                if (!empty($d['heading'])) $cms_gp_heading = htmlspecialchars($d['heading']);
                break;
            case 'newsfeed':
                // Heading, subtitle and the posts themselves (items). No items key
                // yet (a just-added section) keeps the starter posts above; an
                // empty items list means the PM removed them all.
                if (!empty($d['heading']))  $cms_nf_heading  = htmlspecialchars($d['heading']);
                if (!empty($d['subtitle'])) $cms_nf_subtitle = htmlspecialchars($d['subtitle']);
                if (isset($d['items']) && is_array($d['items'])) $cms_nf_items = $d['items'];
                break;
        }
    }

    // F2: batch-load the placed elements of every section loaded above —
    // Freeform blocks and the element layers of pre-made sections
    // (pbSectionOverlay). One query; map keyed by section_id for render lookup.
    if (!empty($pb_sections)) {
        $cms_freeform_elements = getFreeformElements(array_column($pb_sections, 'section_id'));
    }
} catch (Exception $e) {
    error_log("index.php page builder load error: " . $e->getMessage());
    // All defaults already set above — site stays intact
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="jc-build" content="hero-fit-nav-fix-10" /><!-- view-source check: confirms this file is the one being served -->
    <title><?= (!empty($__page['page_title']) && $__page['page_slug'] !== 'homepage') ? htmlspecialchars($__page['page_title']) . ' — JC Fitness' : 'JC Fitness — Train Like a Champion' ?></title>
    <?= jcPublicFonts() ?>
            <link rel="icon" type="image/png" href="assets/images/logo3.png">


    <style>
        /* ═══════════════════════════════════════════
           DESIGN TOKENS
        ═══════════════════════════════════════════ */
        :root {
            --red: #dc3545;
            --red-dark: #c82333;
            --red-glow: rgba(220, 53, 69, 0.18);
            --red-tint: rgba(220, 53, 69, 0.06);
            --black: #0d0d0d;
            --ink: #171717;
            --ink-2: #2C2C2C;
            --muted: #6E6E6E;
            --muted-lt: #A0A0A0;
            --border: #E4E4E4;
            --border-lt: #F0F0F0;
            --surface: #F8F8F8;
            --white: #FFFFFF;
            --nav-h: 76px;
            --r-sm: 8px;
            --r-md: 14px;
            --r-lg: 22px;
            --r-xl: 32px;
            --ff-disp: 'Bebas Neue', sans-serif;
            --ff-body: 'Outfit', sans-serif;
            --ease: cubic-bezier(0.22, 1, 0.36, 1);
            --sh-xs: 0 1px 4px rgba(0, 0, 0, 0.06);
            --sh-sm: 0 2px 16px rgba(0, 0, 0, 0.07);
            --sh-md: 0 8px 40px rgba(0, 0, 0, 0.10);
            --sh-lg: 0 20px 64px rgba(0, 0, 0, 0.13);
            --sh-xl: 0 36px 96px rgba(0, 0, 0, 0.16);
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html {
            scroll-behavior: smooth;
            font-size: 16px;
        }

        body {
            font-family: var(--ff-body);
            background: var(--white);
            color: var(--ink);
            overflow-x: hidden;
            -webkit-font-smoothing: antialiased;
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        img {
            display: block;
            max-width: 100%;
        }

        button {
            font-family: var(--ff-body);
            cursor: pointer;
            border: none;
            background: none;
        }

        /* ═══════════════════════════════════════════
           UTILITIES
        ═══════════════════════════════════════════ */
        .wrap {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 40px;
        }

        .sec {
            padding: 128px 0;
        }

        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 12px;
            font-size: 10.5px;
            font-weight: 600;
            letter-spacing: 4px;
            text-transform: uppercase;
            color: var(--red);
            margin-bottom: 18px;
        }

        .eyebrow-line {
            display: block;
            width: 28px;
            height: 1.5px;
            background: var(--red);
            border-radius: 1px;
        }

        .h-display {
            font-family: var(--ff-disp);
            font-size: clamp(46px, 6vw, 74px);
            line-height: 0.95;
            letter-spacing: 1px;
            color: var(--black);
            margin-bottom: 22px;
        }

        .h-display .hi {
            color: var(--red);
        }

        .h-display .ho {
            -webkit-text-stroke: 2px var(--black);
            color: transparent;
        }

        .lead {
            font-size: 16px;
            font-weight: 300;
            color: var(--muted);
            line-height: 1.9;
            max-width: 500px;
        }

        .lead strong {
            color: var(--ink-2);
            font-weight: 600;
        }

        /* ═══════════════════════════════════════════
           BUTTONS
        ═══════════════════════════════════════════ */
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            height: 52px;
            padding: 0 30px;
            font-family: var(--ff-body);
            font-size: 14px;
            font-weight: 600;
            letter-spacing: 0.4px;
            border-radius: var(--r-sm);
            transition: all 0.28s var(--ease);
            white-space: nowrap;
            cursor: pointer;
        }

        .btn-red {
            background: var(--red);
            color: var(--white);
            box-shadow: 0 6px 24px var(--red-glow);
        }

        .btn-red:hover {
            background: var(--red-dark);
            transform: translateY(-2px);
            box-shadow: 0 12px 32px rgba(220, 53, 69, 0.28);
        }

        .btn-red:active {
            transform: translateY(0);
        }

        .btn-outline {
            background: transparent;
            color: var(--white);
            border: 1.5px solid rgba(255, 255, 255, 0.35);
        }

        .btn-outline:hover {
            border-color: var(--white);
            background: rgba(255, 255, 255, 0.08);
        }

        .btn-ghost {
            background: transparent;
            color: var(--ink);
            border: 1.5px solid var(--border);
        }

        .btn-ghost:hover {
            border-color: var(--red);
            color: var(--red);
            background: var(--red-tint);
        }

        /* ═══════════════════════════════════════════
           LOADER
        ═══════════════════════════════════════════ */
        .loader {
            position: fixed; inset: 0;
            background: var(--black);
            display: flex; flex-direction: column;
            align-items: center; justify-content: center;
            z-index: 99999; gap: 32px;
            transition: opacity .55s var(--ease), visibility .55s;
        }
        .loader.gone { opacity: 0; visibility: hidden; }
        .loader-logo {
            width: 280px;
            animation: loaderPulse 1.6s ease-in-out infinite;
        }
        @keyframes loaderPulse { 0%,100%{opacity:1} 50%{opacity:.4} }
        .loader-track {
            width: 120px; height: 2px;
            background: rgba(255,255,255,.1); border-radius: 2px; overflow: hidden;
        }
        .loader-track::after {
            content: ''; display: block; height: 100%; width: 42%;
            background: var(--red); border-radius: 2px;
            animation: barRun 1.1s ease-in-out infinite;
        }
        @keyframes barRun { 0%{transform:translateX(-130%)} 100%{transform:translateX(360%)} }

        /* ═══════════════════════════════════════════
           NAVBAR
        ═══════════════════════════════════════════ */
        #navbar {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            z-index: 1000;
            height: var(--nav-h);
            background: rgba(10, 10, 10, 0.97);
            backdrop-filter: blur(24px) saturate(160%);
            -webkit-backdrop-filter: blur(24px) saturate(160%);
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            transition: box-shadow 0.4s var(--ease);
        }

        #navbar.scrolled {
            box-shadow: 0 4px 40px rgba(0, 0, 0, 0.35);
        }

        .nav-wrap {
            height: 100%;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 32px;
        }

        /* Logo — uses <img> tag for actual PNG logo */
        .nav-logo {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-shrink: 0;
            margin-top: 10px;
        }

        .nav-logo-img {
            height: 44px;
            width: auto;
            object-fit: contain;
            display: block;
        }

        /* Fallback emblem shown if logo.png is absent */
        .nav-emblem {
            width: 42px;
            height: 42px;
            background: var(--red);
            border-radius: 9px;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 4px 16px var(--red-glow);
            flex-shrink: 0;
            transition: transform 0.25s var(--ease), box-shadow 0.25s;
        }

        .nav-logo:hover .nav-emblem {
            transform: scale(1.06);
            box-shadow: 0 6px 22px rgba(220, 53, 69, 0.4);
        }

        .nav-wordmark {
            font-family: var(--ff-disp);
            font-size: 22px;
            letter-spacing: 3px;
            color: var(--white);
        }

        .nav-wordmark em {
            color: var(--red);
            font-style: normal;
        }

        .nav-links {
            display: flex;
            align-items: center;
            gap: 2px;
            list-style: none;
            flex: 1;
            justify-content: center;
             margin-top: 10px;
        }

        .nav-links a {
            padding: 8px 20px;
            font-size: 13px;
            font-weight: 500;
            color: rgba(255, 255, 255, 0.45);
            border-radius: 6px;
            letter-spacing: 0.3px;
            transition: color 0.2s, background 0.2s;

        }

        .nav-links a:hover {
            color: rgba(255, 255, 255, 0.88);
            background: rgba(133, 7, 7, 0.4);
        }

        .nav-links a.active {
            color: var(--white);
        }

        .nav-actions {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-shrink: 0;
        }

        .nav-actions .btn {
            height: 40px;
            padding: 0 22px;
            font-size: 13px;
            margin-top: 10px;
        }

        /* ── Auth buttons (Login / Register, separate clickables) ── */
        .nav-auth-group {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-top: 10px;
        }
        .nav-login-btn,
        .nav-register-btn {
            height: 40px !important;
            padding: 0 18px !important;
            font-size: 13px !important;
            margin-top: 0 !important;
        }

        .hamburger {
            display: none;
            flex-direction: column;
            gap: 5px;
            padding: 8px;
            border-radius: 6px;
        }

        .hamburger:hover {
            background: rgba(255, 255, 255, 0.07);
        }

        .hamburger span {
            display: block;
            width: 22px;
            height: 1.5px;
            background: var(--white);
            border-radius: 1px;
            transition: transform 0.3s var(--ease), opacity 0.25s;
        }

        .hamburger.open span:nth-child(1) {
            transform: translateY(6.5px) rotate(45deg);
        }

        .hamburger.open span:nth-child(2) {
            opacity: 0;
        }

        .hamburger.open span:nth-child(3) {
            transform: translateY(-6.5px) rotate(-45deg);
        }

        .mobile-menu {
            display: none;
            position: fixed;
            top: var(--nav-h);
            left: 0;
            right: 0;
            background: rgba(10, 10, 10, 0.98);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            padding: 16px 24px 28px;
            z-index: 999;
            animation: menuDrop 0.32s var(--ease) both;
        }

        .mobile-menu.open {
            display: block;
        }

        @keyframes menuDrop {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .mobile-menu ul {
            list-style: none;
            display: flex;
            flex-direction: column;
            gap: 3px;
        }

        .mobile-menu a {
            display: block;
            padding: 13px 16px;
            font-size: 15px;
            font-weight: 500;
            color: rgba(255, 255, 255, 0.55);
            border-radius: 8px;
            transition: background 0.2s, color 0.2s;
        }

        .mobile-menu a:hover {
            background: rgba(255, 255, 255, 0.06);
            color: var(--white);
        }

        .mobile-login {
            margin-top: 16px;
            display: block;
            text-align: center;
            padding: 14px;
            background: var(--red);
            color: var(--white) !important;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600 !important;
            box-shadow: 0 4px 16px var(--red-glow);
            transition: background 0.2s !important;
        }

        .mobile-login:hover {
            background: var(--red-dark) !important;
        }

        /* ═══════════════════════════════════════════
           HERO
        ═══════════════════════════════════════════ */
        #home {
            position: relative;
            min-height: 100vh;
            padding-top: var(--nav-h);
            display: flex;
            align-items: stretch;
            overflow: hidden;
            background: var(--black);
        }

        .hero-bg {
            position: absolute;
            inset: 0;
            z-index: 0;
        }

        .hero-bg img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            object-position: center 30%;
            opacity: 0.38;
        }

        .hero-bg::after {
            content: '';
            position: absolute;
            inset: 0;
            background:
                linear-gradient(110deg, rgba(10, 10, 10, 0.96) 38%, rgba(10, 10, 10, 0.55) 70%, rgba(10, 10, 10, 0.3) 100%),
                linear-gradient(to top, rgba(10, 10, 10, 0.8) 0%, transparent 50%);
        }

        .hero-bar {
            position: absolute;
            left: 0;
            top: 0;
            bottom: 0;
            width: 4px;
            background: var(--red);
            z-index: 1;
        }

        .hero-inner {
            position: relative;
            z-index: 2;
            display: grid;
            grid-template-columns: 1fr 420px;
            gap: 80px;
            align-items: center;
            padding: 100px 0;
            width: 100%;
        }

        .hero-badge {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            padding: 8px 18px;
            background: rgba(220, 53, 69, 0.14);
            border: 1px solid rgba(220, 53, 69, 0.3);
            border-radius: 100px;
            font-size: 12px;
            font-weight: 600;
            color: #ff6b6b;
            letter-spacing: 0.5px;
            margin-bottom: 30px;
            animation: fadeUp 0.75s var(--ease) both;
        }

        .badge-pulse {
            width: 7px;
            height: 7px;
            background: var(--red);
            border-radius: 50%;
            animation: pulseAnim 2s infinite;
        }

        @keyframes pulseAnim {

            0%,
            100% {
                opacity: 1;
                transform: scale(1);
            }

            50% {
                opacity: 0.35;
                transform: scale(1.8);
            }
        }

        .hero-h1 {
            font-family: var(--ff-disp);
            font-size: clamp(80px, 13vw, 160px);
            line-height: 0.875;
            letter-spacing: 2px;
            color: var(--white);
            margin-bottom: 32px;
            /* Rises in without fading. The headline is the page's Largest
               Contentful Paint, and Chrome skips anything drawn at opacity 0 —
               it then picked a small logo image instead, and Lighthouse charged
               every image download to LCP (~2 s more on mobile). */
            animation: riseUp 0.75s 0.08s var(--ease) both;
        }

        .hero-h1 .red-word {
            color: var(--red);
        }

        .hero-h1 .out-word {
            -webkit-text-stroke: 2px rgba(255, 255, 255, 0.5);
            color: transparent;
        }

        .hero-desc {
            font-size: 16px;
            font-weight: 300;
            color: rgba(255, 255, 255, 0.55);
            line-height: 1.9;
            max-width: 440px;
            margin-bottom: 44px;
            animation: fadeUp 0.75s 0.16s var(--ease) both;
        }

        .hero-desc strong {
            color: rgba(255, 255, 255, 0.85);
            font-weight: 500;
        }

        .hero-cta {
            display: flex;
            gap: 14px;
            flex-wrap: wrap;
            animation: fadeUp 0.75s 0.24s var(--ease) both;
        }

        .hero-stats {
            display: flex;
            gap: 0;
            margin-top: 64px;
            padding-top: 40px;
            border-top: 1px solid rgba(255, 255, 255, 0.08);
            animation: fadeUp 0.75s 0.32s var(--ease) both;
        }

        .hero-stat {
            flex: 1;
            padding-right: 32px;
            border-right: 1px solid rgba(255, 255, 255, 0.08);
            margin-right: 32px;
        }

        .hero-stat:last-child {
            border-right: none;
            margin-right: 0;
        }

        .hero-stat .n {
            font-family: var(--ff-disp);
            font-size: 44px;
            line-height: 1;
            color: var(--white);
            letter-spacing: 1px;
        }

        .hero-stat .n sup {
            font-size: 18px;
            color: var(--red);
        }

        .hero-stat .l {
            font-size: 11px;
            font-weight: 500;
            color: rgba(255, 255, 255, 0.3);
            letter-spacing: 2px;
            text-transform: uppercase;
            margin-top: 6px;
        }

        /* Hero glass card */
        .hero-card {
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: var(--r-lg);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            overflow: hidden;
            animation: fadeRight 0.8s 0.18s var(--ease) both;
            box-shadow: 0 32px 80px rgba(0, 0, 0, 0.4), inset 0 1px 0 rgba(255, 255, 255, 0.07);
        }

        .hc-top {
            padding: 36px 36px 28px;
            position: relative;
            overflow: hidden;
        }

        .hc-top::before {
            content: '';
            position: absolute;
            top: 0;
            right: 0;
            width: 180px;
            height: 180px;
            background: radial-gradient(circle at top right, rgba(220, 53, 69, 0.18), transparent 70%);
        }

        .hc-top::after {
            content: 'JC';
            position: absolute;
            right: -10px;
            bottom: -28px;
            font-family: var(--ff-disp);
            font-size: 120px;
            color: rgba(255, 255, 255, 0.025);
            line-height: 1;
            user-select: none;
            letter-spacing: -4px;
        }

        .hc-pill {
            display: inline-block;
            padding: 5px 13px;
            background: rgba(220, 53, 69, 0.22);
            color: #ff7070;
            border-radius: 100px;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 2.5px;
            text-transform: uppercase;
            margin-bottom: 18px;
        }

        .hc-name {
            font-family: var(--ff-disp);
            font-size: 42px;
            color: var(--white);
            letter-spacing: 2px;
            line-height: 1;
            margin-bottom: 8px;
        }

        .hc-sub {
            font-size: 12px;
            color: rgba(255, 255, 255, 0.28);
            letter-spacing: 0.5px;
        }

        .hc-divider {
            height: 3px;
            background: linear-gradient(90deg, var(--red), var(--red-dark), transparent);
        }

        .hc-body {
            padding: 28px 36px 36px;
        }

        .hc-metrics {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.06);
            border-radius: 10px;
            overflow: hidden;
            margin-bottom: 26px;
        }

        .hc-metric {
            text-align: center;
            padding: 18px 8px;
            position: relative;
        }

        .hc-metric+.hc-metric::before {
            content: '';
            position: absolute;
            left: 0;
            top: 20%;
            bottom: 20%;
            width: 1px;
            background: rgba(255, 255, 255, 0.07);
        }

        .hc-metric .mv {
            font-family: var(--ff-disp);
            font-size: 30px;
            color: var(--white);
            line-height: 1;
        }

        .hc-metric .mv sup {
            font-size: 13px;
            color: var(--red);
            vertical-align: super;
        }

        .hc-metric .mk {
            font-size: 10px;
            font-weight: 500;
            color: rgba(255, 255, 255, 0.28);
            letter-spacing: 1.8px;
            text-transform: uppercase;
            margin-top: 5px;
        }

        .hc-feats {
            display: flex;
            flex-direction: column;
            gap: 13px;
        }

        .hc-feat {
            display: flex;
            align-items: center;
            gap: 12px;
            font-size: 14px;
            color: rgba(255, 255, 255, 0.65);
        }

        .hc-feat-dot {
            width: 6px;
            height: 6px;
            background: var(--red);
            border-radius: 50%;
            flex-shrink: 0;
        }

        @keyframes fadeUp {
            from {
                opacity: 0;
                transform: translateY(22px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @keyframes riseUp {
            from { transform: translateY(22px); }
            to   { transform: translateY(0); }
        }

        @keyframes fadeRight {
            from {
                opacity: 0;
                transform: translateX(32px);
            }

            to {
                opacity: 1;
                transform: translateX(0);
            }
        }

        /* ═══════════════════════════════════════════
           ABOUT
        ═══════════════════════════════════════════ */
        #about {
            background: var(--white);
            border-bottom: 1px solid var(--border-lt);
        }

        .about-layout {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 96px;
            align-items: center;
        }

        /* Image mosaic */
        .about-imagery {
            position: relative;
            height: 560px;
        }

        .img-main {
            position: absolute;
            top: 0;
            left: 0;
            width: 72%;
            height: 88%;
            border-radius: var(--r-lg);
            overflow: hidden;
            box-shadow: var(--sh-lg);
        }

        .img-main img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.7s var(--ease);
        }

        .img-main:hover img {
            transform: scale(1.04);
        }

        .img-accent {
            position: absolute;
            bottom: 0;
            right: 0;
            width: 56%;
            height: 52%;
            border-radius: var(--r-md);
            overflow: hidden;
            box-shadow: var(--sh-md);
            border: 4px solid var(--white);
        }

        .img-accent img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.7s var(--ease);
        }

        .img-accent:hover img {
            transform: scale(1.05);
        }

        .img-badge {
            position: absolute;
            top: 24px;
            right: 22%;
            background: var(--red);
            color: var(--white);
            padding: 10px 20px;
            border-radius: 100px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            box-shadow: 0 6px 20px var(--red-glow);
            z-index: 2;
        }

        .about-text .lead {
            margin-bottom: 40px;
        }

        .about-quote {
            position: relative;
            padding: 26px 30px 26px 34px;
            background: var(--surface);
            border-left: 3px solid var(--red);
            border-radius: 0 var(--r-md) var(--r-md) 0;
        }

        .about-quote p {
            font-size: 15px;
            font-style: italic;
            font-weight: 300;
            color: var(--ink-2);
            line-height: 1.8;
        }

        .about-quote cite {
            display: block;
            margin-top: 12px;
            font-style: normal;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 2.5px;
            text-transform: uppercase;
            color: var(--red);
        }

        /* ═══════════════════════════════════════════
           FEATURES STRIP
        ═══════════════════════════════════════════ */
        #features {
            background: var(--surface);
            border-top: 1px solid var(--border-lt);
            border-bottom: 1px solid var(--border-lt);
            padding: 80px 0;
        }

        .features-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 2px;
        }

        .feat-card {
            background: var(--white);
            padding: 40px 32px;
            position: relative;
            /* Was overflow:hidden, which clipped the edit-mode remove button
               sitting at top:-8px/right:-8px (same issue already fixed for
               .tfm-card below — see that comment). Nothing here actually
               needs the clip: the ::before accent line stays within bounds
               on its own, and content is inset well clear of the rounded
               corners by the padding above. */
            overflow: visible;
            transition: transform 0.35s var(--ease), box-shadow 0.35s var(--ease);
        }

        .feat-card:first-child {
            border-radius: var(--r-md) 0 0 var(--r-md);
        }

        .feat-card:last-child {
            border-radius: 0 var(--r-md) var(--r-md) 0;
        }

        .feat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 2px;
            background: var(--red);
            transform: scaleX(0);
            transform-origin: left;
            transition: transform 0.4s var(--ease);
        }

        .feat-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--sh-md);
        }

        .feat-card:hover::before {
            transform: scaleX(1);
        }

        .feat-icon-wrap {
            width: 52px;
            height: 52px;
            border: 1.5px solid var(--border);
            border-radius: var(--r-sm);
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 20px;
            transition: border-color 0.25s, background 0.25s;
        }

        .feat-card:hover .feat-icon-wrap {
            border-color: var(--red);
            background: var(--red-tint);
        }

        .feat-icon-wrap svg {
            color: var(--muted);
            transition: color 0.25s;
        }

        .feat-card:hover .feat-icon-wrap svg {
            color: var(--red);
        }

        .feat-title {
            font-family: var(--ff-disp);
            font-size: 22px;
            letter-spacing: 0.5px;
            color: var(--black);
            margin-bottom: 10px;
        }

        .feat-text {
            font-size: 13.5px;
            font-weight: 300;
            color: var(--muted);
            line-height: 1.72;
        }

        /* ═══════════════════════════════════════════
           PRICING TABLE
        ═══════════════════════════════════════════ */
        .pricing-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 28px;
            align-items: stretch;
        }

        /* One-time fees + PT packages under the plans (from Settings › Payment plans) */
        .price-extras { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 28px; margin-top: 40px; }
        .price-extras.is-single { grid-template-columns: minmax(0, 640px); justify-content: center; }
        .price-extra { background: var(--white); border: 1.5px solid var(--border); border-radius: var(--r-lg); padding: 28px 32px; }
        .price-extra-head { display: flex; align-items: center; gap: 14px; margin-bottom: 18px; }
        .price-extra-head > i { width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; background: var(--red); color: var(--white); font-size: 17px; }
        .price-extra-head b { display: block; font-family: var(--ff-disp); font-size: 22px; letter-spacing: .5px; color: var(--black); font-weight: 400; }
        .price-extra-head span { display: block; font-size: 13px; color: var(--muted); }
        .price-extra ul { list-style: none; margin: 0; padding: 0; }
        .price-extra li { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; padding: 11px 0; border-top: 1px dashed var(--border); font-size: 15px; color: var(--black); }
        .price-extra li small { display: block; font-size: 12px; color: var(--muted); }
        .price-extra li b { font-size: 18px; font-weight: 800; white-space: nowrap; }
        @media (max-width: 768px) { .price-extras { grid-template-columns: minmax(0, 1fr); gap: 18px; } .price-extra { padding: 22px 20px; } }

        .price-card {
            position: relative;
            background: var(--white);
            border: 1.5px solid var(--border);
            border-radius: var(--r-lg);
            padding: 40px 32px 32px;
            display: flex;
            flex-direction: column;
            transition: transform 0.3s var(--ease), box-shadow 0.3s var(--ease), border-color 0.3s var(--ease);
        }

        .price-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--sh-md);
        }

        .price-card-featured {
            background: var(--black);
            border-color: var(--black);
            transform: scale(1.02);
        }

        .price-card-featured:hover {
            transform: scale(1.02) translateY(-4px);
        }

        .price-badge {
            position: absolute;
            top: -13px; left: 50%;
            transform: translateX(-50%);
            background: var(--red);
            color: var(--white);
            font-size: 10.5px;
            font-weight: 700;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            padding: 6px 16px;
            border-radius: 20px;
            box-shadow: 0 6px 18px var(--red-glow);
            white-space: nowrap;
        }

        .price-tier-name {
            font-family: var(--ff-disp);
            font-size: 24px;
            letter-spacing: 0.5px;
            color: var(--black);
            margin-bottom: 14px;
        }

        .price-card-featured .price-tier-name { color: var(--white); }

        .price-amount {
            display: flex;
            align-items: baseline;
            gap: 4px;
            margin-bottom: 28px;
        }

        .price-currency {
            font-size: 16px;
            font-weight: 600;
            color: var(--muted);
            align-self: flex-start;
            margin-top: 6px;
        }

        .price-card-featured .price-currency { color: rgba(255,255,255,0.5); }

        .price-amount > span:nth-child(2) {
            font-family: var(--ff-disp);
            font-size: 44px;
            color: var(--black);
            line-height: 1;
        }

        .price-card-featured .price-amount > span:nth-child(2) { color: var(--white); }

        .price-period {
            font-size: 13px;
            font-weight: 400;
            color: var(--muted);
        }

        .price-card-featured .price-period { color: rgba(255,255,255,0.55); }

        .price-features {
            flex: 1;
            display: flex;
            flex-direction: column;
            gap: 13px;
            margin-bottom: 28px;
        }

        .price-feature-row {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            font-size: 13.5px;
            font-weight: 300;
            color: var(--ink-2);
            line-height: 1.5;
        }

        .price-card-featured .price-feature-row { color: rgba(255,255,255,0.85); }

        .price-feature-check {
            flex-shrink: 0;
            width: 18px; height: 18px;
            border-radius: 50%;
            background: var(--red-tint);
            color: var(--red);
            font-size: 10px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-top: 1px;
        }

        .price-card-featured .price-feature-check {
            background: rgba(220,53,69,0.25);
            color: #ff8a80;
        }

        .price-cta {
            width: 100%;
            text-align: center;
            margin-top: auto;
        }

        .price-card-featured .price-cta.btn-ghost {
            background: transparent;
            color: var(--white);
            border-color: rgba(255,255,255,0.35);
        }

        .price-card-featured .price-cta.btn-ghost:hover {
            border-color: var(--white);
            background: rgba(255,255,255,0.08);
            color: var(--white);
        }

        /* Builder-only editing affordances (hidden on live public site automatically
           since these classes/elements only render when $pb_edit is true) */
        .pb-tier-flag {
            position: absolute; top: 14px; right: 14px;
            font-size: 10px; font-weight: 700; letter-spacing: 0.5px;
            text-transform: uppercase;
            padding: 5px 10px; border-radius: 20px;
            border: 1px dashed rgba(220,53,69,0.5);
            background: rgba(220,53,69,0.08);
            color: var(--red);
            cursor: pointer; font-family: inherit;
            transition: background 0.15s, color 0.15s;
            z-index: 3;
        }

        .pb-tier-flag.pb-flag-on {
            border-style: solid;
            background: var(--red);
            color: var(--white);
        }

        .pb-add-feature-row {
            display: flex; align-items: center; gap: 6px;
            padding: 5px 12px; margin-bottom: 16px;
            background: rgba(220,53,69,0.1);
            border: 1px dashed rgba(220,53,69,0.4);
            border-radius: 6px;
            color: var(--red);
            font-size: 0.72rem; font-weight: 600;
            cursor: pointer; font-family: inherit;
        }

        .price-feature-row:hover .pb-feature-remove,
        .price-card:hover .pb-item-remove {
            display: flex !important;
        }

        @media (max-width: 900px) {
            .pricing-grid { grid-template-columns: repeat(2, 1fr); }
            .price-card-featured { transform: none; order: -1; }
            .price-card-featured:hover { transform: translateY(-4px); }
        }

        @media (max-width: 600px) {
            .pricing-grid { grid-template-columns: 1fr; }
        }

        /* Special offers strip (above the tiers) — live from Settings › Payment plans */
        .offer-strip { display: flex; flex-direction: column; gap: 14px; margin: -24px 0 44px; }
        .offer-card {
            position: relative; overflow: hidden;
            display: grid; grid-template-columns: minmax(0, 1.6fr) auto auto auto; align-items: center; gap: 18px 32px;
            padding: 22px 28px; border-radius: var(--r-lg);
            background: linear-gradient(120deg, var(--black) 0%, #2a0d12 100%); color: var(--white);
            border: 1.5px solid rgba(220,53,69,0.45); box-shadow: 0 18px 40px -22px var(--red-glow);
        }
        .offer-card::after {
            content: ''; position: absolute; right: -60px; top: -60px; width: 200px; height: 200px; border-radius: 50%;
            background: radial-gradient(circle, rgba(220,53,69,0.35) 0%, transparent 70%); pointer-events: none;
        }
        .offer-tag {
            display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 20px;
            background: var(--red); color: var(--white); font-size: 10.5px; font-weight: 700; letter-spacing: 1.2px; text-transform: uppercase;
        }
        .offer-name { margin: 10px 0 4px; font-family: var(--ff-disp); font-size: 26px; letter-spacing: 0.5px; color: var(--white); line-height: 1.1; }
        .offer-desc { margin: 0; font-size: 13.5px; font-weight: 300; color: rgba(255,255,255,0.72); line-height: 1.5; }
        .offer-price { display: flex; align-items: baseline; flex-wrap: wrap; gap: 4px 8px; }
        .offer-price s { font-size: 15px; color: rgba(255,255,255,0.45); }
        .offer-price b { font-family: var(--ff-disp); font-size: 40px; font-weight: 400; line-height: 1; color: var(--white); }
        .offer-price span { font-size: 13px; color: rgba(255,255,255,0.6); }
        .offer-price em { flex-basis: 100%; font-style: normal; font-size: 12px; font-weight: 700; color: #ff8a80; letter-spacing: .3px; }
        .offer-end { font-size: 13px; color: rgba(255,255,255,0.75); white-space: nowrap; }
        .offer-end b { color: var(--white); font-weight: 600; }
        .offer-end i { color: #ff8a80; margin-right: 4px; }
        .offer-cta { position: relative; z-index: 1; white-space: nowrap; }

        @media (max-width: 900px) {
            .offer-strip { margin-top: -16px; }
            .offer-card { grid-template-columns: minmax(0, 1fr) auto; padding: 22px; }
            .offer-info { grid-column: 1 / -1; }
            .offer-end { grid-column: 1; }
            .offer-cta { grid-column: 2; grid-row: 2 / span 2; align-self: center; }
        }
        @media (max-width: 600px) {
            .offer-card { grid-template-columns: minmax(0, 1fr); }
            .offer-end, .offer-cta { grid-column: 1; grid-row: auto; }
            .offer-cta { width: 100%; text-align: center; }
            .offer-end { white-space: normal; }
        }

        /* ═══════════════════════════════════════════
           GYM SHOWCASE
        ═══════════════════════════════════════════ */
        #showcase {
            padding: 100px 0;
            background: var(--white);
        }

        .showcase-header {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            margin-bottom: 56px;
        }

        .showcase-grid {
            display: grid;
            grid-template-columns: 1.6fr 1fr 1fr;
            grid-template-rows: 260px 260px;
            gap: 16px;
        }

        .showcase-item {
            border-radius: var(--r-md);
            overflow: hidden;
            position: relative;
            background: #1a1a1a;
        }

        .showcase-item img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.65s var(--ease), filter 0.65s var(--ease);
            filter: brightness(0.9) saturate(0.9);
        }

        .showcase-item:hover img {
            transform: scale(1.06);
            filter: brightness(1) saturate(1.1);
        }

        /* First item spans both rows on the left */
        .showcase-item.d1 {
            grid-column: 1 / 2;
            grid-row: 1 / 3;
        }

        /* Items 2-5 fill the 2x2 right area */
        .showcase-item.d2 { grid-column: 2; grid-row: 1; }
        .showcase-item.d3 { grid-column: 3; grid-row: 1; }
        .showcase-item.d4 { grid-column: 2; grid-row: 2; }
        .showcase-item.d5 { grid-column: 3; grid-row: 2; }

        .showcase-label {
            position: absolute;
            bottom: 16px;
            left: 16px;
            background: rgba(10, 10, 10, 0.75);
            backdrop-filter: blur(8px);
            color: var(--white);
            padding: 6px 14px;
            border-radius: 100px;
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 1px;
            text-transform: uppercase;
            opacity: 0;
            transform: translateY(6px);
            transition: opacity 0.3s, transform 0.3s;
        }

        .showcase-item:hover .showcase-label {
            opacity: 1;
            transform: translateY(0);
        }

        /* ═══════════════════════════════════════════
           LOCATION
        ═══════════════════════════════════════════ */
        #location {
            background: var(--surface);
            border-top: 1px solid var(--border-lt);
            border-bottom: 1px solid var(--border-lt);
        }

        .location-intro {
            max-width: 540px;
            margin-bottom: 64px;
        }

        .location-layout {
            display: grid;
            grid-template-columns: 360px 1fr;
            gap: 28px;
            align-items: start;
        }

        .loc-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: var(--r-lg);
            box-shadow: var(--sh-sm);
            overflow: hidden;
        }

        .loc-card-head {
            background: var(--black);
            padding: 28px 32px;
            display: flex;
            align-items: center;
            gap: 16px;
            position: relative;
            overflow: hidden;
        }

        .loc-card-head::after {
            content: '';
            position: absolute;
            inset: 0;
            background: radial-gradient(circle at top right, rgba(220, 53, 69, 0.15), transparent 65%);
        }

        .loc-icon-box {
            width: 44px;
            height: 44px;
            background: var(--red);
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            box-shadow: 0 4px 14px var(--red-glow);
            position: relative;
            z-index: 1;
        }

        .loc-head-text {
            position: relative;
            z-index: 1;
        }

        .loc-head-text h3 {
            font-family: var(--ff-disp);
            font-size: 19px;
            letter-spacing: 2px;
            color: var(--white);
        }

        .loc-head-text p {
            font-size: 12px;
            color: rgba(255, 255, 255, 0.3);
            margin-top: 3px;
        }

        .loc-red-bar {
            height: 3px;
            background: linear-gradient(90deg, var(--red), var(--red-dark), transparent);
        }

        .loc-rows {
            padding: 6px 32px 0;
        }

        .loc-row {
            display: flex;
            gap: 16px;
            align-items: flex-start;
            padding: 20px 0;
            border-bottom: 1px solid var(--border-lt);
        }

        .loc-row:last-child {
            border-bottom: none;
        }

        .loc-row-icon {
            width: 36px;
            height: 36px;
            background: var(--surface);
            border: 1px solid var(--border-lt);
            border-radius: var(--r-sm);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            margin-top: 2px;
        }

        .loc-row-icon svg {
            color: var(--red);
        }

        .loc-row-label {
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 2px;
            text-transform: uppercase;
            color: var(--red);
            margin-bottom: 5px;
        }

        .loc-row-value {
            font-size: 14px;
            color: var(--ink-2);
            line-height: 1.65;
        }

        .loc-row-value a {
            color: var(--ink-2);
            transition: color 0.2s;
        }

        .loc-row-value a:hover {
            color: var(--red);
        }

        .loc-card-foot {
            padding: 22px 32px;
            background: var(--surface);
            border-top: 1px solid var(--border-lt);
        }

        .loc-card-foot .btn {
            width: 100%;
            height: 46px;
            font-size: 13px;
        }

        .map-wrap {
            border-radius: var(--r-lg);
            overflow: hidden;
            box-shadow: var(--sh-md);
            border: 1px solid var(--border);
            position: relative;
        }

        .map-tag {
            position: absolute;
            top: 16px;
            left: 16px;
            z-index: 2;
            background: var(--red);
            color: var(--white);
            padding: 7px 18px;
            border-radius: 100px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            box-shadow: 0 4px 12px var(--red-glow);
        }

        .map-wrap iframe {
            display: block;
        }

        /* ═══════════════════════════════════════════
           INQUIRY
        ═══════════════════════════════════════════ */
        #inquiry {
            background: var(--white);
        }

        .inquiry-layout {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 96px;
            align-items: start;
        }

        .inquiry-info .lead {
            margin-bottom: 52px;
        }

        .steps {
            display: flex;
            flex-direction: column;
        }

        .step {
            display: flex;
            gap: 20px;
            padding: 22px 0;
            border-bottom: 1px solid var(--border-lt);
            align-items: flex-start;
            transition: padding-left 0.28s var(--ease);
        }

        .step:last-child {
            border-bottom: none;
        }

        .step:hover {
            padding-left: 8px;
        }

        .step-n {
            width: 40px;
            height: 40px;
            flex-shrink: 0;
            border: 1.5px solid var(--border);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: var(--ff-disp);
            font-size: 18px;
            color: var(--muted-lt);
            transition: border-color 0.25s, color 0.25s, background 0.25s;
        }

        .step:hover .step-n {
            border-color: var(--red);
            color: var(--red);
            background: var(--red-tint);
        }

        .step-body strong {
            display: block;
            font-size: 15px;
            font-weight: 600;
            color: var(--ink);
            margin-bottom: 4px;
        }

        .step-body p {
            font-size: 13px;
            color: var(--muted);
            line-height: 1.6;
            font-weight: 300;
        }

        .form-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: var(--r-lg);
            box-shadow: var(--sh-lg);
            overflow: hidden;
        }

        .form-head {
            background: var(--red);
            padding: 34px 40px;
            position: relative;
            overflow: hidden;
        }

        .form-head::before {
            content: '';
            position: absolute;
            inset: 0;
            background: radial-gradient(circle at bottom left, rgba(0, 0, 0, 0.14), transparent 60%);
        }

        .form-head::after {
            content: '?';
            position: absolute;
            right: 28px;
            top: -6px;
            font-family: var(--ff-disp);
            font-size: 120px;
            color: rgba(255, 255, 255, 0.07);
            line-height: 1;
            user-select: none;
        }

        .form-head h3 {
            font-family: var(--ff-disp);
            font-size: 32px;
            letter-spacing: 0.5px;
            color: var(--white);
            position: relative;
            z-index: 1;
        }

        .form-head p {
            font-size: 13px;
            color: rgba(255, 255, 255, 0.6);
            margin-top: 5px;
            position: relative;
            z-index: 1;
        }

        .form-body {
            padding: 40px;
        }

        .f-group {
            margin-bottom: 22px;
        }

        .f-group label {
            display: block;
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 2px;
            text-transform: uppercase;
            color: var(--ink-2);
            margin-bottom: 9px;
        }

        .f-group label .req {
            color: var(--red);
            margin-left: 1px;
        }

        .f-group input,
        .f-group textarea,
        .f-group select {
            width: 100%;
            padding: 14px 18px;
            background: var(--surface);
            border: 1.5px solid var(--border);
            border-radius: var(--r-sm);
            font-family: var(--ff-body);
            font-size: 15px;
            font-weight: 300;
            color: var(--ink);
            outline: none;
            transition: border-color 0.22s, background 0.22s, box-shadow 0.22s;
            appearance: none;
            -webkit-appearance: none;
        }

        .f-group select {
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath d='M1 1l5 5 5-5' stroke='%236E6E6E' stroke-width='1.8' fill='none' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 16px center;
            background-color: var(--surface);
            padding-right: 42px;
            cursor: pointer;
        }

        .f-group input:focus,
        .f-group textarea:focus,
        .f-group select:focus {
            background: var(--white);
            border-color: var(--red);
            box-shadow: 0 0 0 4px rgba(220, 53, 69, 0.08);
        }

        .f-group input::placeholder,
        .f-group textarea::placeholder {
            color: var(--muted-lt);
        }

        .f-group textarea {
            resize: vertical;
            min-height: 130px;
            line-height: 1.65;
        }

        /* ── Field error states ── */
        .f-group.has-error input,
        .f-group.has-error textarea,
        .f-group.has-error select {
            border-color: var(--red) !important;
            background: #fff8f8;
            box-shadow: 0 0 0 4px rgba(220, 53, 69, 0.08);
            animation: fieldShake 0.35s ease;
        }

        .f-error-msg {
            display: none;
            margin-top: 6px;
            font-size: 12px;
            font-weight: 500;
            color: var(--red);
            letter-spacing: 0.2px;
            text-transform: none;
        }

        .f-group.has-error .f-error-msg {
            display: block;
        }

        @keyframes fieldShake {
            0%,100% { transform: translateX(0); }
            20%      { transform: translateX(-5px); }
            40%      { transform: translateX(5px); }
            60%      { transform: translateX(-3px); }
            80%      { transform: translateX(3px); }
        }

        .submit-btn {
            width: 100%;
            padding: 16px;
            background: var(--red);
            color: var(--white);
            border-radius: var(--r-sm);
            font-family: var(--ff-body);
            font-size: 15px;
            font-weight: 600;
            letter-spacing: 0.5px;
            border: none;
            cursor: pointer;
            box-shadow: 0 6px 24px var(--red-glow);
            transition: background 0.22s, transform 0.22s, box-shadow 0.22s;
        }

        .submit-btn:hover {
            background: var(--red-dark);
            transform: translateY(-2px);
            box-shadow: 0 10px 32px rgba(220, 53, 69, 0.32);
        }

        .submit-btn:active {
            transform: translateY(0);
        }

        /* ═══════════════════════════════════════════
           FOOTER
        ═══════════════════════════════════════════ */
        footer {
            background: var(--black);
            padding: 80px 0 36px;
            border-top: 1px solid rgba(255, 255, 255, 0.04);
        }

        .footer-top {
            display: grid;
            grid-template-columns: 2.2fr 1fr 1fr;
            gap: 56px;
            padding-bottom: 56px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
            margin-bottom: 36px;
        }

        /* Footer logo via <img> */
        .f-logo {
            display: inline-flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 18px;
        }

        .f-logo-img {
            height: 40px;
            width: auto;
            object-fit: contain;
        }

        .f-logo-wordmark {
            font-family: var(--ff-disp);
            font-size: 22px;
            letter-spacing: 3px;
            color: var(--white);
        }

        .f-logo-wordmark em {
            color: var(--red);
            font-style: normal;
        }

        .f-emblem {
            width: 40px;
            height: 40px;
            background: var(--red);
            border-radius: 9px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .f-brand p {
            font-size: 14px;
            font-weight: 300;
            color: rgba(255, 255, 255, 0.25);
            line-height: 1.8;
            max-width: 270px;
        }

        .f-contact-email {
            margin-top: -8px;
        }

        .f-contact-email a {
            font-size: 13px;
            font-weight: 400;
            color: rgba(255, 255, 255, 0.45);
            text-decoration: none;
            transition: color 0.2s;
        }

        .f-contact-email a:hover {
            color: var(--red);
        }

        .f-col h4 {
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 3.5px;
            text-transform: uppercase;
            color: var(--red);
            margin-bottom: 24px;
        }

        .f-col ul {
            list-style: none;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .f-col ul li a,
        .f-col ul li span {
            font-size: 14px;
            font-weight: 300;
            color: rgba(255, 255, 255, 0.27);
            transition: color 0.2s;
        }

        .f-col ul li a:hover {
            color: rgba(255, 255, 255, 0.78);
        }

        .f-col ul li .f-open {
            color: var(--red);
            font-weight: 600;
        }

        .footer-bottom {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }

        .footer-bottom p {
            font-size: 12px;
            color: rgba(255, 255, 255, 0.18);
        }

        .footer-bottom .red {
            color: var(--red);
        }

        /* ═══════════════════════════════════════════
           SCROLL REVEAL
        ═══════════════════════════════════════════ */
        .sr {
            opacity: 0;
            transform: translateY(26px);
            transition: opacity 0.72s var(--ease), transform 0.72s var(--ease);
        }

        .sr.sl {
            transform: translateX(-26px);
        }

        .sr.sr2 {
            transform: translateX(26px);
        }

        .sr.in {
            opacity: 1 !important;
            transform: translate(0) !important;
        }

        .d1 {
            transition-delay: .05s
        }

        .d2 {
            transition-delay: .11s
        }

        .d3 {
            transition-delay: .17s
        }

        .d4 {
            transition-delay: .23s
        }

        .d5 {
            transition-delay: .29s
        }

        /* ═══════════════════════════════════════════
           RESPONSIVE
        ═══════════════════════════════════════════ */
        @media (max-width: 1080px) {
            .hero-inner {
                grid-template-columns: 1fr;
                gap: 60px;
            }

            .hero-card {
                max-width: 500px;
            }

            .about-layout {
                grid-template-columns: 1fr;
                gap: 60px;
            }

            .about-imagery {
                height: 400px;
            }

            .features-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .feat-card:first-child {
                border-radius: var(--r-md) 0 0 0;
            }

            .feat-card:nth-child(2) {
                border-radius: 0 var(--r-md) 0 0;
            }

            .feat-card:nth-child(3) {
                border-radius: 0 0 0 var(--r-md);
            }

            .feat-card:last-child {
                border-radius: 0 0 var(--r-md) 0;
            }

            .showcase-grid {
                grid-template-columns: 1.4fr 1fr 1fr;
                grid-template-rows: 220px 220px;
            }

            .location-layout {
                grid-template-columns: 1fr;
            }

            .inquiry-layout {
                grid-template-columns: 1fr;
                gap: 56px;
            }

            .footer-top {
                grid-template-columns: 1fr 1fr;
            }

            .f-brand {
                grid-column: 1 / -1;
            }
        }

        @media (max-width: 768px) {
            :root {
                --nav-h: 66px;
            }

            .nav-links,
            .nav-actions {
                display: none !important;
            }

            .hamburger {
                display: flex;
            }

            .wrap {
                padding: 0 20px;
            }

            .sec {
                padding: 88px 0;
            }

            .hero-h1 {
                font-size: clamp(72px, 20vw, 110px);
            }

            .hero-stats {
                flex-wrap: wrap;
                gap: 24px;
            }

            .hero-stat {
                flex: 0 0 auto;
                border-right: none;
                margin-right: 0;
                padding-right: 0;
            }

            .about-imagery {
                height: 320px;
            }

            .features-grid {
                grid-template-columns: 1fr;
            }

            .feat-card:first-child,
            .feat-card:last-child,
            .feat-card:nth-child(2),
            .feat-card:nth-child(3) {
                border-radius: var(--r-md);
            }

            .showcase-grid {
                grid-template-columns: 1fr 1fr;
                grid-template-rows: 240px 200px 200px;
            }

            .showcase-item.d1 {
                grid-column: 1 / 3;
                grid-row: 1;
            }

            .showcase-item.d2 { grid-column: 1; grid-row: 2; }
            .showcase-item.d3 { grid-column: 2; grid-row: 2; }
            .showcase-item.d4 { grid-column: 1; grid-row: 3; }
            .showcase-item.d5 { grid-column: 2; grid-row: 3; }

            .showcase-header {
                flex-direction: column;
                align-items: flex-start;
                gap: 20px;
            }

            .footer-top {
                grid-template-columns: 1fr;
                gap: 36px;
            }

            .f-brand {
                grid-column: auto;
            }

            .footer-bottom {
                flex-direction: column;
                text-align: center;
            }
        }

        @media (max-width: 480px) {
            .hero-h1 {
                font-size: 64px;
            }

            .hero-h1 .out-word {
                -webkit-text-stroke-width: 1.5px;
            }

            .hero-cta {
                flex-direction: column;
            }

            .hero-cta .btn {
                width: 100%;
            }

            .form-body {
                padding: 28px 22px;
            }

            .form-head {
                padding: 28px;
            }

            .hc-top {
                padding: 28px 26px 22px;
            }

            .hc-body {
                padding: 22px 26px 28px;
            }

            .loc-rows {
                padding: 6px 24px 0;
            }

            .loc-card-head {
                padding: 22px 24px;
            }

            .loc-card-foot {
                padding: 18px 24px;
            }
        }

        /* ═══════════════════════════════════════════
           HERO — fit the first screen on desktop
           Sizes scale with viewport HEIGHT as well as width,
           so the whole hero is visible without scrolling.
        ═══════════════════════════════════════════ */
        @media (min-width: 1081px) {
            #home {
                min-height: 100vh;
                min-height: 100svh;
            }

            #home > .wrap {
                display: flex;
                align-items: center;
                width: 100%;
            }

            .hero-inner {
                grid-template-columns: 1fr 380px;
                gap: 64px;
                padding: clamp(24px, 4vh, 72px) 0;
            }

            .hero-badge {
                margin-bottom: clamp(12px, 2.5vh, 28px);
            }

            .hero-h1 {
                /* !important: a size picked in the Page Builder is saved as an inline
                   style on the headline and would otherwise win over this rule */
                font-size: clamp(56px, min(7.5vw, 10.5vh), 140px) !important;
                line-height: 0.9 !important;
                margin-bottom: clamp(14px, 2.6vh, 28px);
            }

            .hero-desc {
                line-height: 1.75;
                margin-bottom: clamp(18px, 3.5vh, 40px);
            }

            .hero-stats {
                margin-top: clamp(20px, 4.5vh, 56px);
                padding-top: clamp(16px, 3vh, 36px);
            }

            .hero-stat .n {
                font-size: clamp(32px, 5vh, 44px);
            }

            /* Glass card shrinks with the screen height too */
            .hc-top {
                padding: clamp(20px, 3.5vh, 36px) 32px clamp(16px, 3vh, 28px);
            }

            .hc-body {
                padding: clamp(16px, 3vh, 28px) 32px clamp(20px, 3.5vh, 36px);
            }

            .hc-name {
                font-size: clamp(32px, 5.5vh, 42px);
            }

            .hc-metrics {
                margin-bottom: clamp(14px, 3vh, 26px);
            }

            .hc-metric {
                padding: clamp(10px, 2vh, 18px) 8px;
            }

            .hc-feats {
                gap: clamp(8px, 1.6vh, 13px);
            }
        }
    </style>
<style>
    /* ── Sprint fix: order-driven section layout ───────────────────────
       Sections used to render in a hardcoded sequence regardless of
       display_order — drag-reorder / insert-at-position only updated the
       DB and the builder's sidebar list, never the actual page. Making
       this wrapper a flex column and giving every section an `order`
       computed from $pb_order makes position real everywhere this same
       template renders: the public site AND the builder canvas iframe. */
    .pb-sections-flex {
        display: flex;
        flex-direction: column;
        align-items: stretch;
    }

    /* ── Freeform canvas elements (F2) ──
       Desktop: absolute-positioned via inline styles. Each element also has an
       inline `order` that is inert here (parent not flex) and only takes effect
       at the mobile breakpoint, where the block becomes flex-column and elements
       stack full-width by mobile_order. */
    .pb-freeform-block { position: relative; }

    /* Element layer of a pre-made section (pbSectionOverlay): text, images,
       shapes and frames the PM placed on it, over the section's content. It
       spans the section's height and its centred 1200px content width, so a
       placed element stays put relative to the content on any screen. Only
       the elements take clicks — the section underneath works as before. */
    #pb-sections-flex > section, #pb-sections-flex > .pb-spacer-block { position: relative; }
    .pb-overlay-layer {
        position: absolute; top: 0; bottom: 0; left: 0; right: 0;
        margin: 0 auto; max-width: 1200px; z-index: 30; pointer-events: none;
    }
    .pb-overlay-layer .pb-ff-el { position: absolute; pointer-events: auto; }
    .pb-overlay-layer.pb-freeform-active:has(.pb-ff-selected, .pb-ff-dragging) {
        outline: 1px dashed rgba(99,102,241,.55); outline-offset: -1px;
    }
    .pb-ff-el   { box-sizing: border-box; overflow: hidden; }
    .pb-ff-img  { width: 100%; height: 100%; object-fit: cover; display: block; }
    .pb-ff-text { width: 100%; height: 100%; overflow: hidden; letter-spacing: 0.4px; line-height: 1.5; }

    /* Phase 3 fix — persistent "Active target" badge so the user always
       knows which Freeform block new elements will land in. */
    .pb-freeform-status-badge {
        position: absolute; top: 8px; right: 8px; z-index: 50;
        background: #dc3545; color: #fff; font-size: 0.75rem;
        padding: 4px 10px; border-radius: 14px; font-weight: 600;
        opacity: 0; pointer-events: none;
        transition: opacity 150ms ease-in-out;
        font-family: sans-serif;
    }
    .pb-freeform-block.pb-freeform-active {
        outline: 1px dashed rgba(220,38,38,.5);
        outline-offset: -1px;
    }
    .pb-freeform-block.pb-freeform-active .pb-freeform-status-badge {
        opacity: 1;
    }

    @media (max-width: 768px) {
        .pb-freeform-block {
            display: flex !important;
            flex-direction: column !important;
            min-height: 0 !important;
            height: auto !important;
            padding: 18px 20px !important;   /* side gutters so text isn't edge-to-edge */
            box-sizing: border-box !important;
        }
        .pb-freeform-block .pb-ff-el {
            position: static !important;
            left: auto !important; top: auto !important;
            width: 100% !important; height: auto !important;
            margin-bottom: 18px;             /* breathing room between stacked items */
        }
        .pb-freeform-block .pb-ff-el:last-child { margin-bottom: 0; }
        .pb-freeform-block .pb-ff-img,
        .pb-freeform-block .pb-ff-text { height: auto !important; }
        /* placed elements of a pre-made section stack under its content, like
           Freeform (a flex-row section such as the hero turns into a column) */
        .pb-overlay-layer {
            position: relative; top: auto; bottom: auto; width: 100%; max-width: none;
            display: flex; flex-direction: column; gap: 18px; padding: 0 20px 24px;
        }
        .pb-overlay-layer:empty { display: none; }
        #pb-sections-flex > section:has(> .pb-overlay-layer:not(:empty)) { flex-direction: column; }
        .pb-overlay-layer .pb-ff-el {
            position: static !important; left: auto !important; top: auto !important;
            width: 100% !important; height: auto !important;
        }
        .pb-overlay-layer .pb-ff-img,
        .pb-overlay-layer .pb-ff-text { height: auto !important; }
    }

    /* ── Stats Row block — previously had no render path at all ── */
    .stats-section {
        border-top: 1px solid var(--border);
    }

    .stats-row {
        display: flex;
        flex-wrap: wrap;
        gap: 0;
    }

    .stat-item {
        flex: 1 1 160px;
        padding: 0 32px;
        border-right: 1px solid var(--border);
        text-align: center;
    }

    .stat-item:last-child {
        border-right: none;
    }

    .stat-n {
        font-family: var(--ff-disp);
        font-size: 44px;
        line-height: 1;
        color: var(--ink);
        letter-spacing: 1px;
    }

    .stat-n sup {
        font-size: 18px;
        color: var(--red);
    }

    .stat-l {
        font-size: 11px;
        font-weight: 500;
        color: rgba(10, 10, 10, 0.4);
        letter-spacing: 2px;
        text-transform: uppercase;
        margin-top: 8px;
    }

    @media (max-width: 768px) {
        .stat-item {
            flex: 1 1 45%;
            padding: 16px;
            border-right: none;
            border-bottom: 1px solid var(--border);
        }
    }

    /* ═══════════════════════════════════════════
       PRICING — redesign
       Plans sit centred (no lonely half-empty row), split by a
       "Pay monthly / Pay in full" switch on the live site. Cards get
       depth, a bigger price and a red hover; "Most Popular" stays dark.
    ═══════════════════════════════════════════ */
    #pricing {
        position: relative;
        background:
            radial-gradient(700px 300px at 50% 0%, rgba(220,53,69,.06), transparent 70%),
            var(--white);
    }
    #pricing .h-display { margin-bottom: 28px !important; text-align: center; }
    #pricing .wrap > .eyebrow { display: flex; justify-content: center; }
    .price-toggle {
        position: relative; display: flex; width: max-content; margin: 0 auto 48px; padding: 5px;
        border-radius: 999px; background: var(--surface); border: 1px solid var(--border-lt);
        box-shadow: inset 0 1px 2px rgba(17,17,17,.05);
    }
    .price-toggle[hidden] { display: none; }
    .price-toggle button {
        position: relative; z-index: 1; display: inline-flex; align-items: center; gap: 8px;
        padding: 11px 24px; border-radius: 999px; font-size: 14px; font-weight: 600; color: var(--muted);
        transition: color .3s ease;
    }
    .price-toggle button[aria-selected="true"] { color: var(--white); }
    .price-toggle button em {
        font-style: normal; font-size: 10px; font-weight: 700; letter-spacing: .6px; text-transform: uppercase;
        padding: 3px 8px; border-radius: 999px; background: rgba(21,128,61,.12); color: #15803d;
        transition: background .3s ease, color .3s ease;
    }
    .price-toggle button[aria-selected="true"] em { background: rgba(255,255,255,.2); color: var(--white); }
    .price-toggle-pill {
        position: absolute; top: 5px; bottom: 5px; left: 0; width: 0; border-radius: 999px;
        background: var(--red); box-shadow: 0 8px 20px -8px rgba(220,53,69,.7);
        transition: transform .45s var(--ease), width .45s var(--ease);
    }

    #pricing .pricing-grid { display: flex; flex-wrap: wrap; justify-content: center; gap: 24px; align-items: stretch; }
    #pricing .price-card {
        flex: 1 1 290px; max-width: 360px; padding: 36px 30px 30px; border-radius: 24px;
        border: 1px solid var(--border-lt);
        box-shadow: 0 1px 2px rgba(17,17,17,.04), 0 14px 36px -22px rgba(17,17,17,.22);
    }
    #pricing .price-card[hidden] { display: none; }
    #pricing .price-card:not(.price-card-featured):hover {
        transform: translateY(-6px); border-color: rgba(220,53,69,.35);
        box-shadow: 0 1px 2px rgba(17,17,17,.04), 0 26px 50px -26px rgba(17,17,17,.30), 0 30px 60px -40px rgba(220,53,69,.40);
    }
    #pricing .price-card-featured {
        background: radial-gradient(420px 220px at 100% 0%, rgba(220,53,69,.30), transparent 70%), var(--black);
        box-shadow: 0 30px 70px -30px rgba(17,17,17,.6);
    }
    #pricing .price-tier-name {
        font-size: 22px; padding-bottom: 18px; margin-bottom: 20px; border-bottom: 1px dashed var(--border);
    }
    #pricing .price-card-featured .price-tier-name { border-bottom-color: rgba(255,255,255,.15); }
    #pricing .price-currency { color: var(--red); font-size: 20px; margin-top: 8px; }
    #pricing .price-amount > span:nth-child(2) { font-size: 60px; letter-spacing: .5px; }
    #pricing .price-period { font-size: 14px; }
    #pricing .price-features { gap: 14px; }
    #pricing .price-feature-row { font-size: 14px; font-weight: 400; }
    #pricing .price-feature-check { width: 20px; height: 20px; background: var(--red); color: var(--white); font-size: 11px; }
    #pricing .price-cta { height: 50px; border-radius: 14px; }
    #pricing .price-card:not(.price-card-featured):hover .price-cta.btn-ghost {
        background: var(--red); border-color: var(--red); color: var(--white);
    }

    #pricing .price-extras { margin-top: 56px; }
    #pricing .price-extra {
        border: 1px solid var(--border-lt); border-radius: 24px; padding: 30px 32px;
        box-shadow: 0 1px 2px rgba(17,17,17,.04), 0 14px 36px -24px rgba(17,17,17,.22);
    }
    #pricing .price-extra-head > i { border-radius: 14px; box-shadow: 0 8px 18px -8px rgba(220,53,69,.6); }
    #pricing .price-extra li { border-top-style: solid; border-top-color: var(--border-lt); }
    #pricing .price-extra li:first-child { border-top: 0; }
    #pricing .price-extra li b { color: var(--black); }

    @media (max-width: 600px) {
        .price-toggle button { padding: 10px 16px; font-size: 13px; }
        #pricing .price-card { max-width: none; }
        #pricing .price-amount > span:nth-child(2) { font-size: 52px; }
    }

    /* ═══════════════════════════════════════════
       STATS BAND + FEATURES — redesign
       Stats: a compact dark band with big numbers that count up.
       Features: a header, then separate cards with a big faded number,
       a red icon tile and a hover lift. Markup/builder hooks unchanged.
    ═══════════════════════════════════════════ */
    .stats-section.sec {
        position: relative; overflow: hidden; padding: 72px 0;
        background:
            radial-gradient(520px 260px at 12% 0%, rgba(220,53,69,.22), transparent 70%),
            radial-gradient(520px 260px at 88% 100%, rgba(220,53,69,.14), transparent 70%),
            var(--black);
        border-top: 0;
    }
    .stats-section::before {   /* fine diagonal texture */
        content: ''; position: absolute; inset: 0; pointer-events: none; opacity: .5;
        background: repeating-linear-gradient(135deg, rgba(255,255,255,.025) 0 1px, transparent 1px 14px);
    }
    .stats-section .wrap { position: relative; }
    .stats-section .stat-item { border-right: 1px solid rgba(255,255,255,.08); padding: 6px 32px; }
    .stats-section .stat-item:last-child { border-right: 0; }
    .stats-section .stat-n {
        font-size: clamp(48px, 5.5vw, 68px); color: var(--white); letter-spacing: 1.5px;
        font-variant-numeric: tabular-nums;
    }
    .stats-section .stat-n sup { font-size: .42em; color: var(--red); margin-left: 2px; }
    .stats-section .stat-l {
        display: inline-flex; align-items: center; gap: 8px; margin-top: 12px;
        color: rgba(255,255,255,.5); font-size: 11px; letter-spacing: 2.5px;
    }
    .stats-section .stat-l::before { content: ''; width: 14px; height: 2px; border-radius: 2px; background: var(--red); }

    #features { padding: 112px 0; background: linear-gradient(180deg, var(--surface) 0%, var(--white) 100%); }
    .feat-head {
        display: flex; align-items: flex-end; justify-content: space-between; gap: 40px; flex-wrap: wrap;
        margin-bottom: 52px;
    }
    .feat-head .h-display { margin-bottom: 0; }
    .feat-head .lead { max-width: 380px; }
    .features-grid { gap: 20px; counter-reset: feat; }
    .feat-card,
    .feat-card:first-child, .feat-card:last-child,
    .feat-card:nth-child(2), .feat-card:nth-child(3) { border-radius: 20px; }
    .feat-card {
        counter-increment: feat; overflow: hidden; padding: 36px 30px 34px;
        border: 1px solid var(--border-lt);
        box-shadow: 0 1px 2px rgba(17,17,17,.04), 0 10px 30px -18px rgba(17,17,17,.18);
    }
    .feat-card::after {   /* 01, 02… */
        content: counter(feat, decimal-leading-zero);
        position: absolute; right: 22px; top: 14px; font-family: var(--ff-disp); font-size: 64px; line-height: 1;
        color: rgba(17,17,17,.05); transition: color .35s var(--ease); pointer-events: none;
    }
    .feat-card::before { height: 3px; }
    .feat-card:hover {
        transform: translateY(-6px);
        box-shadow: 0 1px 2px rgba(17,17,17,.04), 0 24px 48px -22px rgba(17,17,17,.28), 0 30px 60px -40px rgba(220,53,69,.35);
    }
    .feat-card:hover::after { color: rgba(220,53,69,.12); }
    .feat-icon-wrap {
        width: 56px; height: 56px; border-radius: 16px; border: 0; margin-bottom: 26px;
        background: var(--red-tint); transition: background .3s var(--ease), transform .3s var(--ease), box-shadow .3s var(--ease);
    }
    .feat-icon-wrap svg { color: var(--red); width: 24px; height: 24px; }
    .feat-card:hover .feat-icon-wrap {
        background: var(--red); border-color: transparent; transform: rotate(-6deg) scale(1.04);
        box-shadow: 0 10px 22px -8px rgba(220,53,69,.6);
    }
    .feat-card:hover .feat-icon-wrap svg { color: var(--white); }
    .feat-title { font-size: 24px; margin-bottom: 12px; }
    .feat-text { font-size: 14px; }

    @media (max-width: 768px) {
        .stats-section.sec { padding: 48px 0; }
        .stats-section .stat-item { border-right: 0; border-bottom: 1px solid rgba(255,255,255,.08); padding: 18px 12px; }
        .stats-section .stat-item:nth-last-child(-n+2) { border-bottom: 0; }
        #features { padding: 80px 0; }
        .feat-head { margin-bottom: 36px; gap: 16px; }
        .features-grid { gap: 14px; }
    }
</style>
<?php if (!$pb_in_builder): ?>
<style>
    /* Sections below the first screen are laid out and painted only when they
       come near the viewport. The first layout was the whole page (~1,200
       boxes, about a second of a phone's main thread); now it is the hero.
       contain-intrinsic-size is the stand-in height until a section has been
       shown ("auto" then remembers its real one). Only sections checked to
       paint nothing outside their box and hold nothing position:fixed are
       listed — NOT #transformations (its lightbox is fixed) or freeform blocks.
       html.cv-off turns it off before in-page jumps (see "Smooth scroll"), so
       the target position is exact. */
    :root:not(.cv-off) .stats-section,
    :root:not(.cv-off) #features,
    :root:not(.cv-off) #pricing,
    :root:not(.cv-off) #showcase,
    :root:not(.cv-off) #elite-coaches,
    :root:not(.cv-off) #real-member-stories,
    :root:not(.cv-off) #news,
    :root:not(.cv-off) #location,
    :root:not(.cv-off) #inquiry,
    :root:not(.cv-off) body > footer {
        content-visibility: auto;
        contain-intrinsic-size: auto 900px;
    }
</style>
<?php endif; ?>
<?php if (!$pb_in_builder) echo jcCaptchaAssets(['prime' => 'lazy']); /* loads Google only when the inquiry form is near */ ?>
</head>

<body>

<!-- ── LOADER ── -->
<div class="loader" id="loader">
    <img class="loader-logo" src="<?= $_base ?>/assets/images/logo2.png" alt="JC Fitness" width="800" height="387"
         onerror="this.style.display='none'">
    <div class="loader-track"></div>
</div>
<script>
    /* ── Page loader ──
       Leaves as soon as the first screen is in the page — right after the hero
       below (jcHideLoader() there), or DOMContentLoaded when the hero is off —
       not after every photo has downloaded: waiting for `load` + 1.3 s kept
       the splash up for ~10 s on a phone and hid the hero animations. */
    (function () {
        var loaderEl = document.getElementById('loader'), hidden = false;
        window.jcHideLoader = function () {
            if (hidden || !loaderEl) return;
            hidden = true;
            loaderEl.classList.add('gone');
        };
        document.addEventListener('DOMContentLoaded', window.jcHideLoader);
        // Safety net: never let a stalled/broken asset freeze the splash screen.
        setTimeout(window.jcHideLoader, 2500);
    })();
</script>

    <!-- ══════════════════════ NAVBAR ══════════════════════ -->
    <nav id="navbar">
        <div class="wrap">
            <div class="nav-wrap">

                <a href="#home" class="nav-logo">
                    <!--
          ▸ Replace src="logo.png" with your actual logo file path.
          ▸ The navbar is permanently dark — white-text PNGs are always visible.
          ▸ If logo.png is missing, the fallback emblem + wordmark auto-shows.
        -->
                    <img src="<?= !empty($__nav['logo_src']) ? htmlspecialchars($__nav['logo_src']) : $_base . '/assets/images/logo2.png' ?>" alt="JC Fitness" class="nav-logo-img" width="800" height="387"
                        onerror="this.style.display='none'; document.getElementById('nav-fallback').style.display='flex';" />
                    <span id="nav-fallback" style="display:none; align-items:center; gap:12px;">
                        <span class="nav-emblem">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="white"
                                stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="1" y="8" width="4" height="8" rx="1" />
                                <rect x="19" y="8" width="4" height="8" rx="1" />
                                <rect x="5" y="10" width="2" height="4" rx="0.5" />
                                <rect x="17" y="10" width="2" height="4" rx="0.5" />
                                <line x1="7" y1="12" x2="17" y2="12" />
                            </svg>
                        </span>
                        <span class="nav-wordmark">JC <em>FITNESS</em></span>
                    </span>
                </a>

                <ul class="nav-links" id="desktopNav">
                    <?php if ($__nav && !empty($__nav['items']) && is_array($__nav['items'])):
                        $__nav_items = $__nav['items'];
                        usort($__nav_items, fn($a, $b) => ((int)($a['display_order'] ?? 0)) <=> ((int)($b['display_order'] ?? 0)));
                        foreach ($__nav_items as $__i => $__item):
                            if (empty($__item['is_published'])) continue;
                    ?>
                    <li><a href="<?= htmlspecialchars(pbNavHref($__item, $pb_slug)) ?>" class="<?= $__i === 0 ? 'active' : '' ?>"><?= htmlspecialchars($__item['label'] ?? '') ?></a></li>
                    <?php endforeach; else: ?>
                    <li><a href="#home" class="active">Home</a></li>
                    <li><a href="#about">About</a></li>
                    <li><a href="#location">Location</a></li>
                    <li><a href="#inquiry">Inquiry</a></li>
                    <?php endif; ?>
                </ul>

                <div class="nav-actions">
                    <div class="nav-auth-group">
                        <a href="login.php" class="btn btn-red nav-login-btn">Login</a>
                        <a href="register.php" class="btn btn-outline nav-register-btn">Register</a>
                    </div>
                </div>

                <button class="hamburger" id="hamburger" aria-label="Toggle menu">
                    <span></span><span></span><span></span>
                </button>
            </div>
        </div>
    </nav>

    <!-- Mobile Menu -->
    <div class="mobile-menu" id="mobileMenu">
        <ul>
            <?php if ($__nav && !empty($__nav['items']) && is_array($__nav['items'])):
                foreach ($__nav_items as $__item):
                    if (empty($__item['is_published'])) continue;
            ?>
            <li><a href="<?= htmlspecialchars(pbNavHref($__item, $pb_slug)) ?>" onclick="closeMobile()"><?= htmlspecialchars($__item['label'] ?? '') ?></a></li>
            <?php endforeach; else: ?>
            <li><a href="#home" onclick="closeMobile()">Home</a></li>
            <li><a href="#about" onclick="closeMobile()">About</a></li>
            <li><a href="#location" onclick="closeMobile()">Location</a></li>
            <li><a href="#inquiry" onclick="closeMobile()">Inquiry</a></li>
            <?php endif; ?>
        </ul>
        <div style="display:flex;gap:10px;padding:0 24px;">
            <a href="login.php" class="mobile-login" style="flex:1;text-align:center;">Login</a>
            <a href="register.php" class="mobile-login" style="flex:1;text-align:center;background:transparent;border:1.5px solid rgba(255,255,255,0.25);color:rgba(255,255,255,0.8);">Register</a>
        </div>
    </div>

    <!-- ══════════════════════ HERO ══════════════════════ -->
    <div class="pb-sections-flex" id="pb-sections-flex">

    <?php if ($show_hero): ?>
    <?php $hero_sid = $pb_section_ids['hero'] ?? 0; ?>
    <section id="home"
             style="order:<?= (int)($pb_order['hero'] ?? 5) ?>;<?= pbSecCss($hero_sid) ?>"
             <?= $pb_edit ? 'data-pb-section-id="'.$hero_sid.'" data-pb-section-type="hero"' : '' ?><?= pbSecAttr($hero_sid) ?>>
        <div class="hero-bg">
            <img src="<?= htmlspecialchars($cms_hero_bg) ?>" alt="" aria-hidden="true" fetchpriority="high"
                 <?= $pb_edit ? 'data-pb-section="'.$hero_sid.'" data-pb-field="bg_image" data-pb-type="hero" data-pb-image="true" data-pb-folder="hero"' : '' ?> />
        </div>
        <div class="hero-bar"></div>

        <div class="wrap">
            <div class="hero-inner">

                <!-- Copy -->
                <div class="hero-left">
                    <?php if ($cms_hero_badge): ?>
                    <div class="hero-badge">
                        <div class="badge-pulse"></div>
                        <span<?= pbF('hero', 'badge_text') ?>><?= pbT($hero_sid, 'badge_text', $cms_hero_badge) ?></span>
                    </div>
                    <?php endif; ?>

                    <h1 class="hero-h1"<?= pbF('hero', 'headline') ?>><?= pbT($hero_sid, 'headline', $cms_hero_headline) ?></h1>

                    <p class="hero-desc"<?= pbF('hero', 'subtext', '', 'rich') ?>><?= pbR($hero_sid, 'subtext', $cms_hero_subtext) ?></p>

                    <div class="hero-cta">
                        <a href="<?= htmlspecialchars($cms_hero_cta_primary['url']) ?>" class="btn btn-red">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M5 12h14M12 5l7 7-7 7" />
                            </svg>
                            <span<?= pbF('hero', 'cta_primary_label') ?>><?= pbT($hero_sid, 'cta_primary_label', $cms_hero_cta_primary['label']) ?></span>
                        </a>
                        <?php if (!empty($cms_hero_cta_secondary['label'])): ?>
                        <a href="<?= htmlspecialchars($cms_hero_cta_secondary['url']) ?>" class="btn btn-outline">
                            <span<?= pbF('hero', 'cta_secondary_label') ?>><?= pbT($hero_sid, 'cta_secondary_label', $cms_hero_cta_secondary['label']) ?></span>
                        </a>
                        <?php endif; ?>
                    </div>

                    <div class="hero-stats"
                         <?= $pb_edit ? 'data-pb-repeater="items" data-pb-section="'.$hero_sid.'" data-pb-type="hero"' : '' ?>>
                        <?php foreach ($cms_hero_stats as $i => $stat): ?>
                        <div class="hero-stat" <?= $pb_edit ? 'data-pb-index="'.$i.'" style="position:relative;"' : '' ?>>
                            <div class="n">
                                <span<?= pbFI($hero_sid, 'hero', $stat, 'value') ?>><?= htmlspecialchars($stat['value'] ?? '') ?></span><sup<?= pbFI($hero_sid, 'hero', $stat, 'suffix') ?>><?= htmlspecialchars($stat['suffix'] ?? '') ?></sup>
                            </div>
                            <div class="l"<?= pbFI($hero_sid, 'hero', $stat, 'label') ?>><?= htmlspecialchars($stat['label'] ?? '') ?></div>
                            <?php if ($pb_edit): ?>
                            <button class="pb-item-remove" title="Remove stat" aria-label="Remove stat"
                                    style="position:absolute;top:-8px;right:-8px;width:20px;height:20px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:13px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($pb_edit): ?>
                    <button class="pb-add-item"
                            data-pb-repeater="items"
                            data-pb-section="<?= $hero_sid ?>"
                            data-pb-type="hero"
                            data-pb-defaults='{"value":"0","suffix":"%","label":"New Stat"}'
                            style="margin-top:10px;display:flex;align-items:center;gap:6px;padding:5px 12px;background:rgba(220,53,69,.15);border:1px dashed rgba(220,53,69,.5);border-radius:6px;color:#dc3545;font-size:.75rem;font-weight:600;cursor:pointer;font-family:inherit;">
                        <span style="font-size:1rem;line-height:1;">+</span> Add Stat
                    </button>
                    <?php endif; ?>
                </div>

                <!-- Glass card — its text is part of the hero's block_data
                     (card_pill/name/sub, card_metrics[], card_feats[]) -->
                <?php
                $hc_bd      = $pb_bd[$hero_sid] ?? [];
                $hc_metrics = (!empty($hc_bd['card_metrics']) && is_array($hc_bd['card_metrics'])) ? $hc_bd['card_metrics'] : [
                    ['value' => '24',  'suffix' => '/7', 'label' => 'Open'],
                    ['value' => '4.9', 'suffix' => '★',  'label' => 'Rated'],
                    ['value' => '100', 'suffix' => '%',  'label' => 'All In'],
                ];
                $hc_feats   = (!empty($hc_bd['card_feats']) && is_array($hc_bd['card_feats'])) ? $hc_bd['card_feats'] : [
                    ['text' => 'Premium gym equipment'], ['text' => 'Clean, modern facility'],
                    ['text' => 'Open 24 hours, 7 days a week'], ['text' => 'Friendly & professional staff'],
                ];
                ?>
                <div class="hero-card">
                    <div class="hc-top">
                        <div class="hc-pill"<?= pbF('hero', 'card_pill') ?>><?= pbT($hero_sid, 'card_pill', 'PBA Player Owned') ?></div>
                        <div class="hc-name"<?= pbF('hero', 'card_name') ?>><?= pbT($hero_sid, 'card_name', 'JC FITNESS') ?></div>
                        <div class="hc-sub"<?= pbF('hero', 'card_sub') ?>><?= pbT($hero_sid, 'card_sub', "General Trias, Cavite \u{00A0}·\u{00A0} Est. 2020+") ?></div>
                    </div>
                    <div class="hc-divider"></div>
                    <div class="hc-body">
                        <div class="hc-metrics"<?= $pb_edit ? ' data-pb-repeater="card_metrics" data-pb-section="'.$hero_sid.'" data-pb-type="hero"' : '' ?>>
                            <?php foreach ($hc_metrics as $i => $m): ?>
                            <div class="hc-metric"<?= $pb_edit ? ' data-pb-index="'.$i.'"' : '' ?>>
                                <div class="mv"><span<?= pbFI($hero_sid, 'hero', $m, 'value') ?>><?= htmlspecialchars($m['value'] ?? '') ?></span><sup<?= pbFI($hero_sid, 'hero', $m, 'suffix') ?>><?= htmlspecialchars($m['suffix'] ?? '') ?></sup></div>
                                <div class="mk"<?= pbFI($hero_sid, 'hero', $m, 'label') ?>><?= htmlspecialchars($m['label'] ?? '') ?></div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="hc-feats"<?= $pb_edit ? ' data-pb-repeater="card_feats" data-pb-section="'.$hero_sid.'" data-pb-type="hero"' : '' ?>>
                            <?php foreach ($hc_feats as $i => $f): ?>
                            <div class="hc-feat"<?= $pb_edit ? ' data-pb-index="'.$i.'"' : '' ?>>
                                <div class="hc-feat-dot"></div><span<?= pbFI($hero_sid, 'hero', $f, 'text') ?>><?= htmlspecialchars($f['text'] ?? '') ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

            </div>
        </div>
        <?php pbSectionOverlay($hero_sid); ?>
    </section>
    <script>jcHideLoader(); /* first screen is in — see "Page loader" under <body> */</script>
    <?php endif; // show_hero ?>

    <!-- ══════════════════════ STATS ══════════════════════ -->
    <?php foreach ($cms_stats_rows as $stats_row):
        $stats_sid    = $stats_row['section_id'];
        $stats_items  = $stats_row['items'];
    ?>
    <section class="sec stats-section"
             style="order:<?= (int)$stats_row['display_order'] ?>;<?= pbSecCss($stats_sid) ?>"
             <?= $pb_edit ? 'data-pb-section-id="'.$stats_sid.'" data-pb-section-type="stats"' : '' ?><?= pbSecAttr($stats_sid) ?>>
        <div class="wrap">
            <div class="stats-row"
                 <?= $pb_edit ? 'data-pb-repeater="items" data-pb-section="'.$stats_sid.'" data-pb-type="stats"' : '' ?>>
                <?php foreach ($stats_items as $i => $stat): ?>
                <div class="stat-item" <?= $pb_edit ? 'data-pb-index="'.$i.'" style="position:relative;"' : '' ?>>
                    <div class="stat-n">
                        <span<?= pbFI($stats_sid, 'stats', $stat, 'value') ?>><?= htmlspecialchars($stat['value'] ?? '0') ?></span><sup<?= pbFI($stats_sid, 'stats', $stat, 'suffix') ?>><?= htmlspecialchars($stat['suffix'] ?? '') ?></sup>
                    </div>
                    <div class="stat-l"<?= pbFI($stats_sid, 'stats', $stat, 'label') ?>><?= htmlspecialchars($stat['label'] ?? '') ?></div>
                    <?php if ($pb_edit): ?>
                    <button class="pb-item-remove" title="Remove stat" aria-label="Remove stat"
                            style="position:absolute;top:-8px;right:-8px;width:20px;height:20px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:13px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php if ($pb_edit): ?>
            <button class="pb-add-item"
                    data-pb-repeater="items"
                    data-pb-section="<?= $stats_sid ?>"
                    data-pb-type="stats"
                    data-pb-defaults='{"value":"0","suffix":"%","label":"New Stat"}'
                    style="margin-top:10px;display:flex;align-items:center;gap:6px;padding:5px 12px;background:rgba(220,53,69,.15);border:1px dashed rgba(220,53,69,.5);border-radius:6px;color:#dc3545;font-size:.75rem;font-weight:600;cursor:pointer;font-family:inherit;">
                <span style="font-size:1rem;line-height:1;">+</span> Add Stat
            </button>
            <?php endif; ?>
        </div>
        <?php pbSectionOverlay($stats_sid); ?>
    </section>
    <?php endforeach; ?>

    <!-- ══════════════════════ ABOUT ══════════════════════ -->
    <?php if ($show_about): ?>
    <?php $about_sid = $pb_section_ids['text_image'] ?? 0; ?>
    <section id="about" class="sec"
             style="order:<?= (int)($pb_order['text_image'] ?? 15) ?>;<?= pbSecCss($about_sid) ?>"
             <?= $pb_edit ? 'data-pb-section-id="'.$about_sid.'" data-pb-section-type="text_image"' : '' ?><?= pbSecAttr($about_sid) ?>>
        <div class="wrap">
            <div class="about-layout">

                <!-- Image mosaic -->
                <div class="about-imagery sr sl">
                    <div class="img-main">
                        <img src="<?= htmlspecialchars($cms_about_image_main) ?>" alt="Gym interior at JC Fitness" loading="lazy"
                             <?= $cms_about_image_width !== null ? 'style="width:'.htmlspecialchars((string)round($cms_about_image_width, 2)).'%;height:auto;"' : '' ?>
                             <?= $pb_edit ? 'data-pb-section="'.$about_sid.'" data-pb-field="image" data-pb-type="text_image" data-pb-image="true" data-pb-folder="general"' : '' ?> />
                    </div>
                    <div class="img-accent">
                          <img src="<?= htmlspecialchars($cms_about_image_accent) ?>" alt="JC at JC Fitness" loading="lazy"
                               <?= $pb_edit ? 'data-pb-section="'.$about_sid.'" data-pb-field="image_accent" data-pb-type="text_image" data-pb-image="true" data-pb-folder="general"' : '' ?> />
                    </div>
                    <?php if ($cms_about_image_badge): ?>
                    <div class="img-badge"<?= pbF('text_image', 'image_badge') ?>><?= pbT($about_sid, 'image_badge', $cms_about_image_badge) ?></div>
                    <?php endif; ?>
                </div>

                <!-- Text -->
                <?php $quote_sid = $pb_section_ids['quote'] ?? 0; ?>
                <div class="about-text sr sr2">
                    <div class="eyebrow"><span class="eyebrow-line"></span><span<?= pbF('text_image', 'eyebrow') ?>><?= pbT($about_sid, 'eyebrow', $cms_about_eyebrow) ?></span></div>
                    <h2 class="h-display"<?= pbF('text_image', 'heading', '', 'rich') ?>><?= pbR($about_sid, 'heading', $cms_about_heading) ?></h2>
                    <p class="lead"<?= pbF('text_image', 'body', '', 'rich') ?>><?= pbR($about_sid, 'body', $cms_about_body) ?></p>
                    <div class="about-quote"
                         style="<?= pbSecCss($quote_sid) ?>"
                         <?= $pb_edit ? 'data-pb-section-id="'.$quote_sid.'" data-pb-section-type="quote"' : '' ?><?= pbSecAttr($quote_sid) ?>>
                        <p<?= pbF('quote', 'text', '', 'rich') ?>><?= pbR($quote_sid, 'text', htmlspecialchars($cms_quote_text)) ?></p>
                        <cite<?= pbF('quote', 'cite') ?>><?= pbT($quote_sid, 'cite', $cms_quote_cite) ?></cite>
                    </div>
                </div>

            </div>
        </div>
        <?php pbSectionOverlay($about_sid); ?>
    </section>
    <?php endif; // show_about ?>

    <!-- ══════════════════════ FEATURES ══════════════════════ -->
    <?php if ($show_features): ?>
    <?php $features_sid = $pb_section_ids['features'] ?? 0; ?>
    <section id="features"
             style="order:<?= (int)($pb_order['features'] ?? 25) ?>;<?= pbSecCss($features_sid) ?>"
             <?= $pb_edit ? 'data-pb-section-id="'.$features_sid.'" data-pb-section-type="features"' : '' ?><?= pbSecAttr($features_sid) ?>>
        <div class="wrap">
            <?php
            // Features data — hardcoded defaults, overridden by builder DB data if available
            $cms_features_cards = [
                ['icon'=>'barbell', 'title'=>'Premium Equipment', 'body'=>'Carefully selected machines and free weights for every training goal and fitness level.'],
                ['icon'=>'shield',  'title'=>'Spotless Facility',  'body'=>'Maintained to professional athletic standards. Clean, safe, and welcoming every day.'],
                ['icon'=>'clock',   'title'=>'Open 24 / 7',        'body'=>'Train on your own schedule, any time of day or night — we never close.'],
                ['icon'=>'users',   'title'=>'Great Community',    'body'=>'A members-first culture and friendly staff that lifts everyone up.'],
            ];
            // Pull from builder DB if available (the same row $features_sid edits)
            $fd = $pb_bd[$features_sid] ?? [];
            if (!empty($fd['cards']) && is_array($fd['cards'])) {
                $cms_features_cards = $fd['cards'];
            }
            // SVG paths per icon key
            $feat_icons = [
                'barbell' => '<rect x="1" y="8" width="4" height="8" rx="1"/><rect x="19" y="8" width="4" height="8" rx="1"/><rect x="5" y="10" width="2" height="4" rx="0.5"/><rect x="17" y="10" width="2" height="4" rx="0.5"/><line x1="7" y1="12" x2="17" y2="12"/>',
                'shield'  => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/>',
                'clock'   => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
                'users'   => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
                'star'    => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
                'heart'   => '<path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>',
                'dumbbell'=> '<path d="M6.5 6.5h11M6.5 17.5h11M4 9.5h16M4 14.5h16"/><rect x="2" y="8" width="2.5" height="8" rx="1"/><rect x="19.5" y="8" width="2.5" height="8" rx="1"/>',
                'fire'    => '<path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/>',
            ];
            ?>
            <div class="feat-head sr">
                <div>
                    <div class="eyebrow"><span class="eyebrow-line"></span><span<?= pbF('features', 'eyebrow') ?>><?= pbT($features_sid, 'eyebrow', 'Why JC Fitness') ?></span></div>
                    <h2 class="h-display"<?= pbF('features', 'heading', '', 'rich') ?>><?= pbR($features_sid, 'heading', 'EVERYTHING YOU NEED <span class="hi">TO WIN</span>') ?></h2>
                </div>
                <p class="lead"<?= pbF('features', 'lead') ?>><?= pbT($features_sid, 'lead', 'Pro-level equipment, a spotless floor and people who push you — open around the clock.') ?></p>
            </div>
            <div class="features-grid"
                 <?= $pb_edit ? 'data-pb-repeater="cards" data-pb-section="'.$features_sid.'" data-pb-type="features"' : '' ?>>

                <?php foreach ($cms_features_cards as $i => $card):
                    $icon_key = $card['icon'] ?? 'barbell';
                    $icon_svg = $feat_icons[$icon_key] ?? $feat_icons['barbell'];
                    $delay_cls = 'd' . ($i + 1);
                ?>
                <div class="feat-card sr <?= $delay_cls ?>"
                     <?= $pb_edit ? 'data-pb-index="'.$i.'" style="position:relative;"' : '' ?>>
                    <div class="feat-icon-wrap"
                         <?= $pb_edit ? 'data-pb-icon-picker="true" data-pb-field="icon" data-pb-current-icon="'.htmlspecialchars($icon_key).'" title="Click to change icon" style="cursor:pointer;"' : '' ?>>
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"
                            <?= $pb_edit ? 'data-pb-icon-svg="true"' : '' ?>>
                            <?= $icon_svg ?>
                        </svg>
                    </div>
                    <div class="feat-title"<?= pbFI($features_sid, 'features', $card, 'title') ?>><?= htmlspecialchars($card['title'] ?? '') ?></div>
                    <p class="feat-text"<?= pbFI($features_sid, 'features', $card, 'body') ?>><?= htmlspecialchars($card['body'] ?? '') ?></p>
                    <?php if ($pb_edit): ?>
                    <button class="pb-item-remove" title="Remove feature" aria-label="Remove feature"
                            style="position:absolute;top:10px;right:10px;width:20px;height:20px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:13px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>

            </div>
            <?php if ($pb_edit): ?>
            <button class="pb-add-item"
                    data-pb-repeater="cards"
                    data-pb-section="<?= $features_sid ?>"
                    data-pb-type="features"
                    data-pb-defaults='{"icon":"star","title":"New Feature","body":"Description here."}'
                    style="margin-top:12px;display:flex;align-items:center;gap:6px;padding:5px 14px;background:rgba(220,53,69,.15);border:1px dashed rgba(220,53,69,.5);border-radius:6px;color:#dc3545;font-size:.75rem;font-weight:600;cursor:pointer;font-family:inherit;">
                <span style="font-size:1rem;line-height:1;">+</span> Add Feature
            </button>
            <?php endif; ?>
        </div>
        <?php pbSectionOverlay($features_sid); ?>
    </section>
    <?php endif; // show_features ?>

    <!-- ══════════════════════ PRICING ══════════════════════ -->
    <?php if ($show_pricing): ?>
    <?php $pricing_sid = $pb_section_ids['pricing'] ?? 0; ?>
    <section id="pricing" class="sec"
             style="order:<?= (int)($pb_order['pricing'] ?? 35) ?>;<?= pbSecCss($pricing_sid) ?>"
             <?= $pb_edit ? 'data-pb-section-id="'.$pricing_sid.'" data-pb-section-type="pricing"' : '' ?><?= pbSecAttr($pricing_sid) ?>>
        <div class="wrap">
            <?php
            // Pricing data is now set in the main switch() loop above (case 'pricing').
            // Defaults live up top as $cms_pricing_eyebrow / $cms_pricing_heading / $cms_pricing_tiers.
            ?>
            <?php if ($cms_pricing_eyebrow): ?>
            <div class="eyebrow" style="justify-content:center;margin-bottom:18px;"><span class="eyebrow-line"></span><span<?= pbF('pricing', 'eyebrow') ?>><?= pbT($pricing_sid, 'eyebrow', $cms_pricing_eyebrow) ?></span></div>
            <?php endif; ?>
            <?php if ($cms_pricing_heading): ?>
            <h2 class="h-display"<?= pbF('pricing', 'heading', 'text-align:center;margin-bottom:56px;') ?>><?= pbT($pricing_sid, 'heading', $cms_pricing_heading) ?></h2>
            <?php endif; ?>

            <?php
            // Special offers — plans ticked "Special offer" in Settings › Payment plans, live until
            // their end date (includes/plan_pricing.php). New members only: the button opens the
            // sign-up form with the offer picked. Not editable on the canvas; the strip hides itself
            // when no offer is running. "Regular" = the same tier and length at regular prices.
            $hp_offers = [];
            try {
                require_once __DIR__ . '/includes/plan_pricing.php';
                $hp_regular = jcPlansOnSale('none');
                foreach (jcLiveSpecialOffers() as $o) {
                    $reg  = jcTermQuote($hp_regular, $o['premium'], $o['months']);
                    $left = $o['offer_end'] ? (int)floor((strtotime($o['offer_end']) - strtotime(date('Y-m-d'))) / 86400) : null;
                    $hp_offers[] = $o + ['regular' => $reg && $reg['amount'] > $o['amount'] ? $reg['amount'] : null, 'left' => $left];
                }
            } catch (Throwable $e) { $hp_offers = []; }
            ?>
            <?php if ($hp_offers): ?>
            <div class="offer-strip" aria-label="Special offers for new members">
                <?php foreach ($hp_offers as $o):
                    $o_term = $o['months'] . ' month' . ($o['months'] > 1 ? 's' : ''); ?>
                <article class="offer-card sr">
                    <div class="offer-info">
                        <span class="offer-tag"><i class="fas fa-bolt" aria-hidden="true"></i> Special offer · New members</span>
                        <h3 class="offer-name"><?= htmlspecialchars($o['name']) ?></h3>
                        <p class="offer-desc"><?= $o['premium'] ? 'Personal trainer included · group classes' : 'Gym floor access' ?> · <?= $o_term ?><?= $o['description'] !== '' ? ' — ' . htmlspecialchars($o['description']) : '' ?></p>
                    </div>
                    <div class="offer-price">
                        <?php if ($o['regular']): ?><s>₱<?= number_format($o['regular']) ?></s><?php endif; ?>
                        <b>₱<?= number_format($o['amount']) ?></b><span>/ <?= $o_term ?></span>
                        <?php if ($o['regular']): ?><em>Save ₱<?= number_format($o['regular'] - $o['amount']) ?></em><?php endif; ?>
                    </div>
                    <div class="offer-end">
                        <?php if ($o['left'] === null): ?><i class="far fa-clock" aria-hidden="true"></i> Limited time
                        <?php elseif ($o['left'] === 0): ?><i class="fas fa-hourglass-end" aria-hidden="true"></i> <b>Last day today</b>
                        <?php else: ?><i class="far fa-clock" aria-hidden="true"></i> Ends <?= date('M j', strtotime($o['offer_end'])) ?> · <b><?= $o['left'] ?> day<?= $o['left'] === 1 ? '' : 's' ?> left</b><?php endif; ?>
                    </div>
                    <a href="register.php?plan=<?= (int)$o['plan_id'] ?>" class="btn btn-red offer-cta">Claim offer <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                </article>
                <?php endforeach; ?>
                <?php if ($pb_edit): ?>
                <div class="price-sync-badge" style="font-size:.7rem;color:#6c757d;display:flex;align-items:center;gap:4px;"><i class="fas fa-lock"></i> Special offers come from Settings › Payment plans and hide themselves when they end</div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if (!$pb_edit): ?>
            <div class="price-toggle" role="tablist" aria-label="Payment type" hidden>
                <span class="price-toggle-pill" aria-hidden="true"></span>
                <button type="button" role="tab" data-group="monthly">Pay monthly</button>
                <button type="button" role="tab" data-group="full">Pay in full <em>Save more</em></button>
            </div>
            <?php endif; ?>
            <div class="pricing-grid"
                 <?= $pb_edit ? 'data-pb-repeater="tiers" data-pb-section="'.$pricing_sid.'" data-pb-type="pricing" data-pb-nestable="true"' : '' ?>>
                <?php foreach ($cms_pricing_tiers as $i => $tier):
                    $is_featured = !empty($tier['is_featured']);
                    $tier_features = $tier['features'] ?? [];
                    // Tiers carrying a payment_config_id were created/are kept in sync by
                    // Settings → Payment Updates (see payments.php syncPricingTier()).
                    // Their price is edited there, not on the canvas — see the locked
                    // span below and the hidden payment_config_id field that lets that
                    // link survive every canvas re-save (pb_edit.js collectBlockData()
                    // only round-trips fields it can see in the DOM).
                    $tier_linked = !empty($tier['payment_config_id']);
                ?>
                <div class="price-card sr d<?= $i + 1 ?><?= $is_featured ? ' price-card-featured' : '' ?>"
                     <?= $pb_edit ? 'data-pb-index="'.$i.'" style="position:relative;"' : '' ?>>

                    <?php if ($pb_edit): ?>
                    <button class="pb-tier-flag<?= $is_featured ? ' pb-flag-on' : '' ?>" data-pb-flag="is_featured" title="Toggle Most Popular">
                        <?= $is_featured ? '★ Most Popular' : 'Mark as Popular' ?>
                    </button>
                    <?php elseif ($is_featured): ?>
                    <span class="price-badge">Most Popular</span>
                    <?php endif; ?>

                    <div class="price-tier-name"<?= pbFI($pricing_sid, 'pricing', $tier, 'name') ?>><?= htmlspecialchars($tier['name'] ?? '') ?></div>

                    <div class="price-amount">
                        <span class="price-currency">₱</span>
                        <span<?= pbFI($pricing_sid, 'pricing', $tier, 'price',
                                    $pb_edit && $tier_linked ? 'opacity:.65;cursor:not-allowed;' : '', $tier_linked ? 'locked' : '') ?>><?= htmlspecialchars($tier['price'] ?? '0') ?></span>
                        <span class="price-period"<?= pbFI($pricing_sid, 'pricing', $tier, 'period') ?>><?= htmlspecialchars($tier['period'] ?? '/month') ?></span>
                    </div>
                    <?php if ($pb_edit && $tier_linked): ?>
                    <div class="price-sync-badge" title="Price is managed in Settings → Payment Updates" style="font-size:.7rem;color:#6c757d;margin:-8px 0 8px;display:flex;align-items:center;gap:4px;">
                        <i class="fas fa-lock"></i> Synced from Payment Plans
                    </div>
                    <?php endif; ?>
                    <?php if ($pb_edit): ?>
                    <span data-pb-field="payment_config_id" style="display:none;"><?= htmlspecialchars($tier['payment_config_id'] ?? '') ?></span>
                    <?php endif; ?>

                    <div class="price-features"
                         <?= $pb_edit ? 'data-pb-nested="true" data-pb-repeater="features" data-pb-section="'.$pricing_sid.'" data-pb-type="pricing"' : '' ?>>
                        <?php foreach ($tier_features as $fi => $feat): ?>
                        <div class="price-feature-row" <?= $pb_edit ? 'data-pb-index="'.$fi.'" style="position:relative;"' : '' ?>>
                            <span class="price-feature-check">✓</span>
                            <span<?= pbFI($pricing_sid, 'pricing', $feat, 'text') ?>><?= htmlspecialchars($feat['text'] ?? '') ?></span>
                            <?php if ($pb_edit): ?>
                            <button class="pb-feature-remove" title="Remove" style="position:absolute;right:-6px;top:50%;transform:translateY(-50%);width:16px;height:16px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:11px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:5;">×</button>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($pb_edit): ?>
                    <button class="pb-add-feature-row" data-pb-section="<?= $pricing_sid ?>" title="Add feature row">
                        <span style="font-size:1rem;line-height:1;">+</span> Add Feature
                    </button>
                    <?php endif; ?>

                    <a href="register.php" class="price-cta <?= $is_featured ? 'btn-red' : 'btn-ghost' ?> btn"<?= pbFI($pricing_sid, 'pricing', $tier, 'cta_label') ?>><?= htmlspecialchars($tier['cta_label'] ?? 'Get Started') ?></a>

                    <?php if ($pb_edit): ?>
                    <button class="pb-item-remove" title="Remove plan" style="position:absolute;top:-8px;right:-8px;width:20px;height:20px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:13px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>

            <?php
            // One-time fees for new members + PT packages, from Settings › Payment plans
            // (includes/plan_pricing.php, pt_packages.php). Not editable on the canvas; each card
            // hides itself when nothing is on sale.
            $hp_fees = []; $hp_pt = [];
            try {
                require_once __DIR__ . '/includes/pt_packages.php';
                if (jcPricingReady()) { $hp_fees = jcSignupFees(); $hp_pt = jcPtPackagesOnSale(); }
            } catch (Throwable $e) { $hp_fees = $hp_pt = []; }
            ?>
            <?php if ($hp_fees || $hp_pt): ?>
            <div class="price-extras<?= $hp_fees && $hp_pt ? '' : ' is-single' ?>">
                <?php if ($hp_fees): ?>
                <div class="price-extra sr">
                    <div class="price-extra-head"><i class="fas fa-id-card" aria-hidden="true"></i><div><b>One-time for new members</b><span>Paid together with your first plan</span></div></div>
                    <ul>
                        <?php foreach ($hp_fees as $f): ?><li><span><?= htmlspecialchars($f['name']) ?></span><b>₱<?= number_format($f['amount']) ?></b></li><?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
                <?php if ($hp_pt): ?>
                <div class="price-extra sr">
                    <div class="price-extra-head"><i class="fas fa-dumbbell" aria-hidden="true"></i><div><b>Personal training</b><span>Packages with a coach — add them any time</span></div></div>
                    <ul>
                        <?php foreach ($hp_pt as $k): ?><li><span><?= htmlspecialchars(jcPtSessionsText($k['sessions'])) ?><?php if ($k['sessions'] > 1): ?><small>₱<?= number_format(round($k['per_session'])) ?> a session</small><?php endif; ?></span><b>₱<?= number_format($k['price']) ?></b></li><?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
                <?php if ($pb_edit): ?>
                <div class="price-sync-badge" style="grid-column:1/-1;font-size:.7rem;color:#6c757d;display:flex;align-items:center;gap:4px;"><i class="fas fa-lock"></i> Fees and PT packages come from Settings › Payment plans</div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($pb_edit && count($cms_pricing_tiers) < 4): ?>
            <button class="pb-add-item" style="margin:24px auto 0;display:flex;align-items:center;gap:6px;padding:5px 14px;background:rgba(220,53,69,.15);border:1px dashed rgba(220,53,69,.5);border-radius:6px;color:#dc3545;font-size:.75rem;font-weight:600;cursor:pointer;font-family:inherit;"
                    data-pb-repeater="tiers"
                    data-pb-section="<?= $pricing_sid ?>"
                    data-pb-type="pricing"
                    data-pb-defaults='{"name":"New Plan","price":"0","period":"/month","cta_label":"Get Started","is_featured":false,"features":[{"text":"New feature"}]}'>
                <span style="font-size:1rem;line-height:1;">+</span> Add Plan
            </button>
            <?php endif; ?>
        </div>
        <?php pbSectionOverlay($pricing_sid); ?>
    </section>
    <?php endif; // show_pricing ?>

    <!-- ══════════════════════ SHOWCASE ══════════════════════ -->
    <?php if ($show_gallery): ?>
    <?php $gallery_sid = $pb_section_ids['gallery'] ?? 0; ?>
    <section id="showcase"
             style="order:<?= (int)($pb_order['gallery'] ?? 45) ?>;<?= pbSecCss($gallery_sid) ?>"
             <?= $pb_edit ? 'data-pb-section-id="'.$gallery_sid.'" data-pb-section-type="gallery"' : '' ?><?= pbSecAttr($gallery_sid) ?>>
        <div class="wrap">
            <div class="showcase-header sr">
                <div>
                    <div class="eyebrow"><span class="eyebrow-line"></span><span<?= pbF('gallery', 'eyebrow') ?>><?= pbT($gallery_sid, 'eyebrow', 'Inside JC Fitness') ?></span></div>
                    <h2 class="h-display"<?= pbF('gallery', 'heading', 'margin-bottom:0;', 'rich') ?>><?= pbR($gallery_sid, 'heading', 'THE <span class="hi">GYM</span>') ?></h2>
                </div>
                <a href="#inquiry" class="btn btn-ghost"<?= pbF('gallery', 'cta_label') ?>><?= pbT($gallery_sid, 'cta_label', 'Join Today') ?></a>
            </div>

            <div class="showcase-grid"
                 <?= $pb_edit ? 'data-pb-repeater="images" data-pb-section="'.$gallery_sid.'" data-pb-type="gallery"' : '' ?>>
                <?php foreach ($cms_gallery_images as $i => $gimg): ?>
                <div class="showcase-item sr d<?= $i + 1 ?>"
                     <?= $pb_edit ? 'data-pb-index="'.$i.'" data-pb-gallery-index="'.$i.'" style="position:relative;"' : '' ?>>
                    <img src="<?= htmlspecialchars($gimg['src']) ?>"
                         alt="<?= htmlspecialchars($gimg['alt']) ?>" loading="lazy"
                         <?= isset($gimg['width']) && $gimg['width'] !== null ? 'style="width:'.htmlspecialchars((string)round($gimg['width'], 2)).'%;height:auto;"' : '' ?>
                         <?= $pb_edit ? 'data-pb-section="'.$gallery_sid.'" data-pb-field="src" data-pb-type="gallery" data-pb-image="true" data-pb-folder="gallery" data-pb-gallery-index="'.$i.'"' : '' ?> />
                    <span class="showcase-label"<?= pbFI($gallery_sid, 'gallery', $gimg, 'label') ?>><?= htmlspecialchars($gimg['label']) ?></span>
                    <?php if ($pb_edit): ?>
                    <button class="pb-item-remove" title="Remove image" aria-label="Remove image"
                            style="position:absolute;top:4px;right:4px;width:22px;height:22px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:14px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php if ($pb_edit): ?>
            <?php $gallery_count = count($cms_gallery_images); ?>
            <button class="pb-add-item"
                    data-pb-repeater="images"
                    data-pb-section="<?= $gallery_sid ?>"
                    data-pb-type="gallery"
                    data-pb-gallery-add="true"
                    data-pb-max="12"
                    <?= $gallery_count >= 12 ? 'disabled title="Maximum 12 images reached"' : '' ?>
                    style="margin-top:12px;display:flex;align-items:center;gap:6px;padding:5px 14px;<?= $gallery_count >= 12 ? 'opacity:.45;cursor:not-allowed;' : '' ?>background:rgba(220,53,69,.15);border:1px dashed rgba(220,53,69,.5);border-radius:6px;color:#dc3545;font-size:.75rem;font-weight:600;cursor:pointer;font-family:inherit;">
                <span style="font-size:1rem;line-height:1;">+</span> Add Image<?= $gallery_count >= 12 ? ' (max 12)' : ' ('.$gallery_count.'/12)' ?>
            </button>
            <?php endif; ?>
        </div>
        <?php pbSectionOverlay($gallery_sid); ?>
    </section>
    <?php endif; // show_gallery ?>

    <!-- ══════════════════════ ELITE COACHES (top_trainer) ══════════════════════ -->
    <?php if ($show_top_trainer):
        $ec_coaches  = [];
        $ec_min      = 5;
        $ec_progress = 0;

        // Mask a member's name for public display: keep enough to feel real,
        // hide enough to stay private. "Axl Macabecha" → "A** Ma******a"
        // (Works with or without the mbstring extension.) Also used below
        // by the Real Member Stories carousel.
        if (!function_exists('pbMaskName')) {
            function pbMaskName(string $full): string {
                $sub = function_exists('mb_substr') ? 'mb_substr' : 'substr';
                $len_fn = function_exists('mb_strlen') ? 'mb_strlen' : 'strlen';
                $out = [];
                foreach (preg_split('/\s+/', trim($full)) as $w) {
                    $len = $len_fn($w);
                    if ($len <= 1)      { $out[] = $w; }
                    elseif ($len <= 4)  { $out[] = $sub($w, 0, 1) . str_repeat('*', $len - 1); }
                    elseif ($len <= 6)  { $out[] = $sub($w, 0, 2) . str_repeat('*', $len - 2); }
                    else                { $out[] = $sub($w, 0, 2) . str_repeat('*', $len - 3) . $sub($w, -1); }
                }
                return implode(' ', $out);
            }
        }

        // One coach card, front + back — shared by the real ranked coaches
        // AND the builder-only mock preview below, so the preview is a
        // pixel-accurate rendering of what visitors will actually see.
        if (!function_exists('ecRenderCoachCard')) {
            function ecRenderCoachCard(array $c, int $rank): void {
                $parts = preg_split('/\s+/', trim((string)$c['trainer_name']));
                $ini   = strtoupper(substr($parts[0] ?? 'C', 0, 1) . substr(end($parts) ?: '', 0, 1));
                $primarySpec = $c['specs'][0]['specialization_name'] ?? null;
                $certs = array_filter(array_map('trim', explode(',', (string)($c['certifications'] ?? ''))));
                $labelFront = 'Show more about ' . $c['trainer_name'];
                $labelBack  = 'Show less about ' . $c['trainer_name'];
                ?>
                <div class="ec-coach ec-rank-<?= $rank ?>" role="listitem">
                    <div class="ec-card" tabindex="0" role="button" aria-pressed="false"
                         aria-label="<?= htmlspecialchars($labelFront) ?>"
                         data-label-front="<?= htmlspecialchars($labelFront) ?>"
                         data-label-back="<?= htmlspecialchars($labelBack) ?>">
                        <div class="ec-card-inner">
                            <div class="ec-face ec-face--front">
                                <div class="ec-photo-wrap">
                                    <?php if (!empty($c['profile_photo'])): ?>
                                    <img class="ec-photo" src="<?= pbAssetUrl($c['profile_photo']) ?>" alt="<?= htmlspecialchars($c['trainer_name']) ?>" loading="lazy">
                                    <?php else: ?>
                                    <div class="ec-photo--ini"><?= htmlspecialchars($ini) ?></div>
                                    <?php endif; ?>
                                </div>
                                <?php if ($primarySpec): ?><div class="ec-spec"><?= htmlspecialchars($primarySpec) ?></div><?php endif; ?>
                                <h3 class="ec-name"><?= htmlspecialchars($c['trainer_name']) ?></h3>
                                <div class="ec-rating">
                                    <span class="ec-stars">★</span> <b><?= number_format((float)$c['avg_star_rating'], 1) ?></b>
                                    <span class="ec-rating-n">(<?= (int)$c['total_reviews'] ?> reviews)</span>
                                </div>
                                <div class="ec-sessions"><?= (int)($c['total_sessions_completed'] ?? 0) ?> sessions completed</div>
                                <div class="ec-tap-hint">Tap to learn more</div>
                            </div>
                            <div class="ec-face ec-face--back">
                                <h4 class="ec-back-name"><?= htmlspecialchars($c['trainer_name']) ?></h4>
                                <?php if (!empty($c['bio'])): ?><p class="ec-bio"><?= htmlspecialchars($c['bio']) ?></p><?php endif; ?>
                                <?php if (!empty($c['years_experience'])): ?><div class="ec-meta-line"><?= (int)$c['years_experience'] ?> years of experience</div><?php endif; ?>
                                <?php if (!empty($certs)): ?>
                                <div class="ec-pill-label">Certifications</div>
                                <div class="ec-pills"><?php foreach ($certs as $cert): ?><span class="ec-pill"><?= htmlspecialchars($cert) ?></span><?php endforeach; ?></div>
                                <?php endif; ?>
                                <?php if (!empty($c['specs'])): ?>
                                <div class="ec-pill-label">Expertise</div>
                                <div class="ec-pills"><?php foreach ($c['specs'] as $s): ?><span class="ec-pill"><?= htmlspecialchars($s['specialization_name']) ?></span><?php endforeach; ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php
            }
        }

        try {
            $ec_row = Database::getInstance()->query(
                "SELECT setting_value FROM settings WHERE setting_key = 'trainer_perf_min_reviews'"
            )->single();
            if ($ec_row && (int)$ec_row['setting_value'] > 0) $ec_min = (int)$ec_row['setting_value'];

            $ec_coaches = Database::getInstance()->query(
                "SELECT tr.avg_star_rating, tr.total_reviews,
                        t.trainer_id, t.years_experience, t.certifications, t.bio,
                        t.total_sessions_completed,
                        CONCAT(u.first_name, ' ', u.last_name) AS trainer_name,
                        u.profile_photo
                 FROM trainer_ratings tr
                 JOIN trainers t ON tr.trainer_id = t.trainer_id
                 JOIN users u    ON t.user_id     = u.user_id
                 WHERE t.is_active = 1
                   AND tr.composite_score IS NOT NULL
                   AND tr.total_reviews >= :minrev
                 ORDER BY tr.composite_score DESC
                 LIMIT 3"
            )->bind(':minrev', $ec_min)->resultSet();

            foreach ($ec_coaches as &$ec_c) {
                $ec_c['specs'] = Database::getInstance()->query(
                    "SELECT specialization_name, proficiency_level
                     FROM trainer_specializations
                     WHERE trainer_id = :tid
                     ORDER BY FIELD(proficiency_level, 'Primary', 'Secondary', 'Certified'), specialization_name"
                )->bind(':tid', (int)$ec_c['trainer_id'])->resultSet();
            }
            unset($ec_c);

            if (empty($ec_coaches)) {
                // Nobody has cleared the review minimum yet — pull the current
                // leader's raw review count so the builder placeholder can show
                // real progress ("4 of 5") instead of a generic message.
                $ec_progress_row = Database::getInstance()->query(
                    "SELECT MAX(tr.total_reviews) AS max_reviews
                     FROM trainer_ratings tr
                     JOIN trainers t ON tr.trainer_id = t.trainer_id
                     WHERE t.is_active = 1"
                )->single();
                $ec_progress = $ec_progress_row ? (int)$ec_progress_row['max_reviews'] : 0;
            }
        } catch (Exception $e) {
            $ec_coaches = []; // tables missing pre-migration — hide silently
        }
        $ec_sid       = $pb_section_ids['top_trainer'] ?? 0;
    ?>
    <?php if (!empty($ec_coaches) || $pb_edit): ?>
    <section id="elite-coaches" class="sec"
             style="order:<?= (int)($pb_order['top_trainer'] ?? 51) ?>;<?= pbSecCss($ec_sid) ?>"
             <?= $pb_edit ? 'data-pb-section-id="'.$ec_sid.'" data-pb-section-type="top_trainer"' : '' ?><?= pbSecAttr($ec_sid) ?>>
        <style>
            /* Elite Coaches — top-3 ranked, hierarchy via size/elevation, not badges */
            #elite-coaches { --ec-gold: #c9a24d; --ec-gold-dark: #9c7a2e; --ec-silver: #adb2ba; --ec-bronze: #b0763f; padding: 110px 0; background: var(--surface); }
            #elite-coaches .ec-wrap { max-width: 1180px; margin: 0 auto; padding: 0 24px; text-align: center; }
            #elite-coaches .ec-sub { color: var(--muted); font-size: 15px; max-width: 560px; margin: 0 auto 60px; line-height: 1.7; }

            #elite-coaches .ec-row { display: flex; align-items: flex-end; justify-content: center; gap: 26px; flex-wrap: wrap; list-style: none; padding: 0; margin: 0; }
            #elite-coaches .ec-coach { display: flex; }
            #elite-coaches .ec-rank-1 { order: 2; }
            #elite-coaches .ec-rank-2 { order: 1; }
            #elite-coaches .ec-rank-3 { order: 3; }

            #elite-coaches .ec-card {
                position: relative; perspective: 1400px; cursor: pointer;
                width: 276px; height: 420px; border-radius: var(--r-xl);
                transition: transform .3s var(--ease); outline: none;
            }
            #elite-coaches .ec-rank-1 .ec-card { width: 300px; height: 458px; }
            #elite-coaches .ec-card:hover { transform: translateY(-6px); }
            #elite-coaches .ec-card:focus-visible { box-shadow: 0 0 0 3px var(--red-glow); border-radius: var(--r-xl); }

            #elite-coaches .ec-card-inner {
                position: absolute; inset: 0; transform-style: preserve-3d;
                transition: transform .34s var(--ease); border-radius: inherit;
            }
            #elite-coaches .ec-card.is-flipped .ec-card-inner { transform: rotateY(180deg); }

            #elite-coaches .ec-face {
                position: absolute; inset: 0; backface-visibility: hidden; -webkit-backface-visibility: hidden;
                border-radius: inherit; background: var(--white); border: 1px solid var(--border-lt);
                box-shadow: var(--sh-md); display: flex; flex-direction: column; align-items: center;
                padding: 30px 22px 22px; overflow: hidden; border-top: 3px solid transparent;
            }
            #elite-coaches .ec-rank-1 .ec-face { box-shadow: var(--sh-xl); border-top-color: var(--ec-gold); }
            #elite-coaches .ec-rank-2 .ec-face { border-top-color: var(--ec-silver); }
            #elite-coaches .ec-rank-3 .ec-face { border-top-color: var(--ec-bronze); }
            #elite-coaches .ec-face--back { transform: rotateY(180deg); overflow-y: auto; text-align: left; align-items: stretch; }

            #elite-coaches .ec-photo-wrap { width: 130px; height: 130px; border-radius: 50%; margin-bottom: 18px; flex-shrink: 0; }
            #elite-coaches .ec-rank-1 .ec-photo-wrap { width: 142px; height: 142px; }
            #elite-coaches .ec-photo, #elite-coaches .ec-photo--ini {
                width: 100%; height: 100%; border-radius: 50%; object-fit: cover; display: flex;
                align-items: center; justify-content: center; background: var(--red); color: #fff;
                font-family: var(--ff-disp); font-size: 38px; letter-spacing: 1px; box-sizing: border-box;
            }
            #elite-coaches .ec-spec { font-size: 10.5px; font-weight: 700; letter-spacing: .09em; text-transform: uppercase; color: var(--ec-gold-dark); margin-bottom: 6px; }
            #elite-coaches .ec-name { font-family: var(--ff-disp); font-size: 23px; letter-spacing: .3px; color: var(--black); margin-bottom: 10px; }
            #elite-coaches .ec-rank-1 .ec-name { font-size: 26px; }
            #elite-coaches .ec-rating { display: flex; align-items: baseline; gap: 5px; font-size: 14px; color: var(--ink); margin-bottom: 5px; }
            #elite-coaches .ec-rating b { color: var(--black); }
            #elite-coaches .ec-stars { color: var(--ec-gold); }
            #elite-coaches .ec-rating-n { color: var(--muted); font-size: 12px; }
            #elite-coaches .ec-sessions { font-size: 12.5px; color: var(--muted); }
            #elite-coaches .ec-tap-hint { margin-top: auto; padding-top: 16px; font-size: 10.5px; color: var(--muted-lt); letter-spacing: .04em; }

            #elite-coaches .ec-back-name { font-family: var(--ff-disp); font-size: 19px; color: var(--black); margin-bottom: 10px; }
            #elite-coaches .ec-bio { font-size: 12.5px; line-height: 1.65; color: var(--ink-2); margin-bottom: 12px; }
            #elite-coaches .ec-meta-line { font-size: 12px; color: var(--muted); margin-bottom: 12px; }
            #elite-coaches .ec-pill-label { font-size: 10px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--muted); margin-bottom: 6px; }
            #elite-coaches .ec-pills { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
            #elite-coaches .ec-pill { font-size: 10.5px; font-weight: 600; color: var(--ink); background: var(--surface); border: 1px solid var(--border); border-radius: 20px; padding: 4px 11px; }

            #elite-coaches .ec-preview-badge {
                display: inline-flex; align-items: center; gap: 7px; margin: 0 auto 30px; font-size: 11.5px;
                font-weight: 800; letter-spacing: .1em; text-transform: uppercase; color: #fff;
                background: var(--black); padding: 6px 16px; border-radius: 20px;
            }
            #elite-coaches .ec-preview-note { text-align: center; color: var(--muted); font-size: 12.5px; margin: 34px auto 0; max-width: 520px; line-height: 1.7; }

            @media (max-width: 880px) {
                #elite-coaches .ec-row { flex-direction: column; align-items: center; }
                #elite-coaches .ec-rank-1, #elite-coaches .ec-rank-2, #elite-coaches .ec-rank-3 { order: 0; }
                #elite-coaches .ec-card, #elite-coaches .ec-rank-1 .ec-card { width: min(320px, 86vw); height: 430px; }
            }
            @media (prefers-reduced-motion: reduce) {
                #elite-coaches .ec-card, #elite-coaches .ec-card-inner, #elite-coaches .ec-card:hover { transition: none; transform: none; }
            }
        </style>
        <div class="ec-wrap">
            <div class="eyebrow" style="justify-content:center;"><span class="eyebrow-line"></span><span<?= pbF('top_trainer', 'eyebrow') ?>><?= pbT($ec_sid, 'eyebrow', 'Our Team') ?></span></div>
            <h2 class="h-display"<?= pbF('top_trainer', 'heading', 'text-align:center;') ?>><?= pbT($ec_sid, 'heading', 'Meet Our Elite Coaches') ?></h2>
            <p class="ec-sub"<?= pbF('top_trainer', 'subtitle') ?>><?= pbT($ec_sid, 'subtitle', 'Ranked by real member ratings — the same standard every session at JC Fitness is held to.') ?></p>

            <?php if (!empty($ec_coaches)): ?>
            <div class="ec-row" role="list">
                <?php foreach ($ec_coaches as $ec_i => $c): ecRenderCoachCard($c, $ec_i + 1); endforeach; ?>
            </div>
            <?php else: /* builder canvas only — never public: sample data so PMs can judge the design before any coach qualifies */ ?>
            <div><span class="ec-preview-badge"><i class="fas fa-eye"></i> Sample preview — not live content</span></div>
            <div class="ec-row" role="list">
                <?php
                $ec_mock = [
                    ['trainer_name' => 'Alex Rivera', 'profile_photo' => null, 'avg_star_rating' => 4.9, 'total_reviews' => 18, 'total_sessions_completed' => 142, 'years_experience' => 6, 'certifications' => 'NSCA-CPT, CrossFit L2', 'bio' => 'Alex blends strength coaching with a calm, patient approach — helping members build habits that last, not just short-term results.', 'specs' => [['specialization_name' => 'Strength Training'], ['specialization_name' => 'Weight Loss'], ['specialization_name' => 'Muscle Gain']]],
                    ['trainer_name' => 'Jordan Cruz', 'profile_photo' => null, 'avg_star_rating' => 4.8, 'total_reviews' => 14, 'total_sessions_completed' => 98, 'years_experience' => 4, 'certifications' => 'ACE-CPT', 'bio' => '', 'specs' => [['specialization_name' => 'Endurance']]],
                    ['trainer_name' => 'Sam Delgado', 'profile_photo' => null, 'avg_star_rating' => 4.7, 'total_reviews' => 11, 'total_sessions_completed' => 76, 'years_experience' => 3, 'certifications' => '', 'bio' => '', 'specs' => [['specialization_name' => 'Toning']]],
                ];
                foreach ($ec_mock as $ec_i => $c): ecRenderCoachCard($c, $ec_i + 1); endforeach;
                ?>
            </div>
            <p class="ec-preview-note">
                This is what the section looks like once populated — photo, specialization, rating, and the flip-card bio are pulled automatically from your ranking data and each coach's profile.
                It appears on the real site once a coach reaches the minimum review count
                (currently <?= (int)$ec_min ?>; your top coach has <?= (int)$ec_progress ?> so far).
            </p>
            <?php endif; ?>
        </div>
        <?php pbSectionOverlay($ec_sid); ?>
    </section>
    <script>
    (function(){
        var cards = document.querySelectorAll('#elite-coaches .ec-card');
        cards.forEach(function(card){
            function toggle(){
                var flipped = card.classList.toggle('is-flipped');
                card.setAttribute('aria-pressed', flipped ? 'true' : 'false');
                card.setAttribute('aria-label', flipped ? card.dataset.labelBack : card.dataset.labelFront);
            }
            card.addEventListener('click', toggle);
            card.addEventListener('keydown', function(e){
                if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
                    e.preventDefault();
                    toggle();
                }
            });
        });
    })();
    </script>
    <?php endif; ?>
    <?php endif; // show_top_trainer ?>

    <!-- ══════════════════════ TRANSFORMATIONS (RS-8) ══════════════════════ -->
    <?php if ($show_transformations):
        // Items live in this section's own block_data (data-pb-repeater="items"),
        // exactly like gallery.images or features.cards — added/edited directly
        // on the builder canvas (click a photo to swap it, text is contenteditable,
        // "+ Add Transformation" appends a new pair). No separate admin table:
        // publishing is just the page's own Publish button, matching every other
        // automatic block.
        $tf_items     = $cms_tf_items;
        $tf_sid       = $pb_section_ids['transformations'] ?? 0;
    ?>
    <?php if (!empty($tf_items) || $pb_edit): ?>
    <section id="transformations" class="sec"
             style="order:<?= (int)($pb_order['transformations'] ?? 27) ?>; position:relative; --tfm-gap: <?= (int)$cms_tf_gap ?>px;<?= pbSecCss($tf_sid) ?>"
             <?= $pb_edit ? 'data-pb-section-id="'.$tf_sid.'" data-pb-section-type="transformations"' : '' ?><?= pbSecAttr($tf_sid) ?>>
        <?php if ($pb_edit): ?>
        <div id="tfmLightbox" role="dialog" aria-label="Full image preview">
            <button class="tfm-lb-close" onclick="document.getElementById('tfmLightbox').classList.remove('open')" title="Close (Esc)">&times;</button>
            <img id="tfmLightboxImg" src="" alt="Full preview">
            <div class="tfm-lb-hint">Double-click or press Esc to close &nbsp;·&nbsp; drag the card photo to reposition</div>
        </div>
        <script>
        // Double-click: show the full uncropped image in a lightbox
        // so PM can see the whole photo before deciding the crop focal point.
        (function(){
            var lb  = document.getElementById('tfmLightbox');
            var lbi = document.getElementById('tfmLightboxImg');
            if (!lb) return;
            document.addEventListener('dblclick', function(e){
                var img = e.target.closest('img[data-pb-type="transformations"][data-pb-image]');
                if (!img || !img.src) return;
                lbi.src = img.src;
                lb.classList.add('open');
                e.preventDefault();
                e.stopPropagation();
            });
            lb.addEventListener('click', function(e){
                if (e.target === lb || e.target === lbi) lb.classList.remove('open');
            });
            lb.addEventListener('dblclick', function(){ lb.classList.remove('open'); });
            document.addEventListener('keydown', function(e){
                if (e.key === 'Escape') lb.classList.remove('open');
            });
        })();
        </script>
        <div class="tfm-spacing-ctrl" title="Adjust spacing between transformation cards">
            <i class="fas fa-arrows-left-right-to-line"></i> Spacing
            <input type="range" min="8" max="48" step="4" value="<?= (int)$cms_tf_gap ?>"
                   title="Drag to change the gap between cards"
                   oninput="
                     document.getElementById('transformations').style.setProperty('--tfm-gap', this.value + 'px');
                     var gs = document.getElementById('tfmGapField');
                     if (gs) gs.textContent = this.value;
                     if (window.pushChange) pushChange(<?= (int)$tf_sid ?>, 'transformations', 400);
                   ">
        </div>
        <!-- gap persists through the SAME collector as every other field (a hidden
             section-level data-pb-field), so saving it can never drop the items
             array — the previous custom postMessage sent a partial block_data
             and would have wiped the cards on save. -->
        <span id="tfmGapField" data-pb-field="gap" data-pb-section="<?= (int)$tf_sid ?>" style="display:none;"><?= (int)$cms_tf_gap ?></span>
        <?php endif; ?>
        <style>
            #transformations { background: radial-gradient(900px 340px at 50% 0%, rgba(220,53,69,.05), transparent 70%); }
            #transformations .tfm-wrap { max-width: 1180px; margin: 0 auto; padding: 64px 24px 56px; }
            #transformations .tfm-head { text-align: center; margin: 0 0 6px; }
            #transformations .tfm-sub { text-align: center; color: #6b7280; font-size: 13.5px; margin: 0 0 30px; }
            /* 1 card → centered solo, 2 → side-by-side centered, 3 → row centered.
               Flex wrap handles all three without media queries or JS counting. */
            #transformations .tfm-grid {
                display: flex; flex-wrap: wrap; gap: var(--tfm-gap, 20px);
                justify-content: center; max-width: 1060px; margin: 0 auto;
            }
            #transformations .tfm-grid .tfm-card { width: 300px; flex-shrink: 0; }
            /* >3 items on the public page: continuous auto-flow carousel — same
               motion language as Member Voices / Top Trainer quotes (seamless
               marquee, hover to pause, faded edges), not a stepped dot-carousel. */
            #transformations .tfm-mq { overflow: hidden; margin: 0 auto;
                -webkit-mask-image: linear-gradient(90deg, transparent, #000 5%, #000 95%, transparent);
                mask-image: linear-gradient(90deg, transparent, #000 5%, #000 95%, transparent); }
            #transformations .tfm-track { display: flex; align-items: stretch; gap: var(--tfm-gap, 20px); width: max-content;
                padding: 14px 0 26px; animation: tfm-scroll var(--tfm-dur, 45s) linear infinite; will-change: transform; }
            #transformations .tfm-mq:hover .tfm-track { animation-play-state: paused; }
            @keyframes tfm-scroll { to { transform: translateX(-50%); } }
            #transformations .tfm-track .tfm-card { width: 320px; flex-shrink: 0; }
            /* card lift on hover — invites inspection while the flow pauses */
            #transformations .tfm-card { transition: transform .25s ease, box-shadow .25s ease; }
            #transformations .tfm-card:hover { transform: translateY(-6px); box-shadow: 0 18px 42px rgba(0,0,0,.14); }
            /* name row gets a red accent tick for brand consistency */
            #transformations .tfm-name { position: relative; padding-left: 12px; }
            #transformations .tfm-name::before { content: ''; position: absolute; left: 0; top: 3px; bottom: 3px; width: 3px; border-radius: 2px; background: #dc3545; }
            #transformations .tfm-spacing-ctrl {
                position: absolute; top: 14px; right: 14px; z-index: 20;
                background: #fff; border: 1px solid #e5e7eb; border-radius: 10px;
                padding: 8px 12px; display: flex; align-items: center; gap: 8px;
                font-size: 11.5px; color: #6b7280; box-shadow: 0 4px 14px rgba(0,0,0,.08);
            }
            #transformations .tfm-spacing-ctrl input[type=range] { width: 90px; accent-color: #dc3545; }
            #transformations .tfm-card {
                /* overflow moved to .tfm-pair so the edit-mode remove button at
                   -8px isn't clipped; visually identical on the public page */
                background: #fff; border: 1px solid #eee; border-radius: 18px; overflow: visible;
                box-shadow: 0 8px 24px rgba(0,0,0,.06); transition: transform .2s ease, box-shadow .2s ease;
            }
            #transformations .tfm-card:hover { transform: translateY(-4px); box-shadow: 0 14px 34px rgba(0,0,0,.1); }
            #transformations .tfm-pair { display: flex; position: relative; min-height: 180px; background: #f3f4f6; overflow: hidden; border-radius: 18px 18px 0 0; }
            /* Empty photo slots: hide the browser's broken-image glyph but keep the
               click target; the dashed placeholder below it shows instead. Pure CSS
               state — the moment the picker sets a real src, img[src=""] stops
               matching and the placeholder auto-hides. */
            #transformations .tfm-pair img[src=""] { opacity: 0; }
            #transformations .tfm-ph {
                position: absolute; top: 0; bottom: 0; width: calc(50% - 16px);
                margin: 8px; box-sizing: border-box; display: none;
                flex-direction: column; align-items: center; justify-content: center; gap: 6px;
                border: 2px dashed #d1d5db; border-radius: 10px;
                color: #9ca3af; font-size: 10.5px; font-weight: 800;
                text-transform: uppercase; letter-spacing: .06em; text-align: center;
                pointer-events: none; z-index: 1;
            }
            #transformations .tfm-ph i { font-size: 22px; }
            #transformations .tfm-ph small { font-size: 9.5px; font-weight: 600; text-transform: none; letter-spacing: 0; }
            #transformations .tfm-ph--b { left: 0; }
            #transformations .tfm-ph--a { left: 50%; }
            #transformations .tfm-pair img[src=""] + .tfm-ph { display: flex; }
            /* Hover affordance on editable photos (edit mode only — the attribute
               doesn't exist on the public page, so this selector is inert there) */
            #transformations .tfm-pair img[data-pb-image]:hover { filter: brightness(.82); cursor: grab; }
            #transformations .tfm-pair img[data-pb-image]:active { cursor: grabbing; }
            /* Lightbox — opened by double-click, shows full uncropped image */
            #tfmLightbox {
                display: none; position: fixed; inset: 0; z-index: 99990;
                background: rgba(0,0,0,.88); align-items: center; justify-content: center;
                cursor: zoom-out;
            }
            #tfmLightbox.open { display: flex; }
            #tfmLightbox img {
                max-width: 90vw; max-height: 85vh; object-fit: contain;
                border-radius: 10px; box-shadow: 0 30px 80px rgba(0,0,0,.6);
                animation: tfmLbIn .2s ease;
            }
            @keyframes tfmLbIn { from { opacity:0; transform:scale(.94); } to { opacity:1; transform:scale(1); } }
            #tfmLightbox .tfm-lb-close {
                position: absolute; top: 18px; right: 22px;
                color: #fff; font-size: 22px; cursor: pointer; opacity: .7; line-height: 1;
                background: none; border: none; padding: 4px;
            }
            #tfmLightbox .tfm-lb-close:hover { opacity: 1; }
            #tfmLightbox .tfm-lb-hint {
                position: absolute; bottom: 20px; left: 50%; transform: translateX(-50%);
                color: rgba(255,255,255,.55); font-size: 12px; pointer-events: none;
            }
            #transformations .tfm-pair img { width: 50%; aspect-ratio: 3 / 4; object-fit: cover; display: block; }
            #transformations .tfm-ribbon {
                position: absolute; top: 10px; font-size: 10px; font-weight: 800;
                letter-spacing: .1em; text-transform: uppercase; color: #fff;
                padding: 4px 10px; border-radius: 4px;
            }
            #transformations .tfm-ribbon--b { left: 10px; background: rgba(31,41,55,.85); }
            #transformations .tfm-ribbon--a { right: 10px; background: #dc3545; }
            #transformations .tfm-vs {
                position: absolute; left: 50%; top: 50%; transform: translate(-50%,-50%);
                width: 34px; height: 34px; border-radius: 50%;
                background: #fff; color: #dc3545; font-size: 11px; font-weight: 800;
                display: flex; align-items: center; justify-content: center;
                box-shadow: 0 4px 12px rgba(0,0,0,.25); border: 2px solid #dc3545;
            }
            #transformations .tfm-body { padding: 16px 18px 18px; }
            #transformations .tfm-name { font-size: 15px; font-weight: 800; color: #1f2937; margin: 0 0 8px; }
            #transformations .tfm-chips { display: flex; gap: 8px; flex-wrap: wrap; }
            #transformations .tfm-chip { font-size: 11.5px; font-weight: 700; padding: 4px 11px; border-radius: 20px; }
            #transformations .tfm-chip--result { background: rgba(220,53,69,.1); color: #dc3545; }
            #transformations .tfm-chip--time { background: #f3f4f6; color: #4b5563; }
            #transformations .tfm-quote { margin-top: 10px; font-size: 12.5px; font-style: italic; color: #6b7280; }
            #transformations .tfm-cta {
                margin: 34px auto 0; max-width: 860px;
                background: radial-gradient(600px 200px at 15% 0%, rgba(232,182,76,.25), transparent 60%),
                            linear-gradient(120deg, #dc3545, #8b1e2b);
                border-radius: 18px; padding: 30px 34px; text-align: center; color: #fff;
                box-shadow: 0 14px 34px rgba(220,53,69,.28);
            }
            #transformations .tfm-cta-quote {
                font-size: clamp(17px, 2.6vw, 23px); font-weight: 800; font-style: italic;
                margin: 0 0 6px; line-height: 1.35;
            }
            #transformations .tfm-cta-quote::before { content: '\201C'; margin-right: 2px; }
            #transformations .tfm-cta-quote::after  { content: '\201D'; margin-left: 2px; }
            #transformations .tfm-cta-sub { font-size: 13px; color: rgba(255,255,255,.8); margin: 0 0 18px; }
            #transformations .tfm-cta-btn {
                display: inline-flex; align-items: center; gap: 9px;
                background: #fff; color: #dc3545; font-size: 14px; font-weight: 800;
                padding: 12px 28px; border-radius: 40px; text-decoration: none;
                transition: transform .15s ease, box-shadow .15s ease;
            }
            #transformations .tfm-cta-btn:hover { transform: translateY(-2px); box-shadow: 0 10px 24px rgba(0,0,0,.25); color: #dc3545; }
            #transformations .tfm-placeholder {
                border: 2px dashed rgba(220,53,69,.4); border-radius: 16px; padding: 40px;
                text-align: center; color: #9ca3af; font-size: 14px; max-width: 720px; margin: 0 auto;
            }
        </style>
        <div class="tfm-wrap">
            <h2 class="h-display tfm-head"<?= pbF('transformations', 'heading') ?>><?= pbT($tf_sid, 'heading', 'Real Transformations') ?></h2>
            <p class="tfm-sub"<?= pbF('transformations', 'subtitle') ?>><?= pbT($tf_sid, 'subtitle', 'Real members. Real work. Real results.') ?></p>
            <?php if (!empty($tf_items)):
                $tf_many = !$pb_edit && count($tf_items) > 3; // 1-3 = centered grid; 4+ = auto-flow carousel
                $tf_dur  = max(40, count($tf_items) * 14);
            ?>
            <?php if ($tf_many): ?>
            <div class="tfm-mq" style="--tfm-dur:<?= $tf_dur ?>s;">
                <div class="tfm-track">
            <?php else: ?>
            <?php if ($pb_edit && count($tf_items) > 3): ?>
            <div style="max-width:1060px;margin:0 auto 12px;text-align:center;">
                <span style="display:inline-flex;align-items:center;gap:7px;font-size:12px;font-weight:700;color:#b45309;background:rgba(245,158,11,.14);border:1px solid rgba(245,158,11,.35);padding:6px 16px;border-radius:20px;">
                    <i class="fas fa-film"></i> <?= count($tf_items) ?> cards — shows as an auto-flowing carousel on the live site (grid here so you can edit)
                </span>
            </div>
            <?php endif; ?>
            <div class="tfm-grid" data-pb-repeater="items" data-pb-section="<?= $tf_sid ?>" data-pb-type="transformations">
            <?php endif; ?>
                <?php foreach ($tf_items as $tfi_idx => $tfi): ?>
                <?php if ($pb_edit): ?>
                <div class="tfm-card sr" data-pb-index="<?= (int)$tfi_idx ?>" data-pb-gallery-index="<?= (int)$tfi_idx ?>" style="position:relative;">
                    <div class="tfm-pair">
                        <img src="<?= htmlspecialchars($tfi['before'] ?? '') ?>" alt="" loading="lazy"
                             title="Click to choose photo &middot; drag to reposition"
                             style="object-position: <?= htmlspecialchars($tfi['before_pos'] ?? '50% 50%') ?>;"
                             data-pb-image="true" data-pb-section="<?= $tf_sid ?>" data-pb-field="before"
                             data-pb-type="transformations" data-pb-folder="transformations" data-pb-gallery-index="<?= (int)$tfi_idx ?>">
                        <span class="tfm-ph tfm-ph--b"><i class="fas fa-camera"></i>Before photo<small>click to choose</small></span>
                        <span data-pb-field="before_pos" style="display:none;"><?= htmlspecialchars($tfi['before_pos'] ?? '50% 50%') ?></span>
                        <img src="<?= htmlspecialchars($tfi['after'] ?? '') ?>" alt="" loading="lazy"
                             title="Click to choose photo &middot; drag to reposition"
                             style="object-position: <?= htmlspecialchars($tfi['after_pos'] ?? '50% 50%') ?>;"
                             data-pb-image="true" data-pb-section="<?= $tf_sid ?>" data-pb-field="after"
                             data-pb-type="transformations" data-pb-folder="transformations" data-pb-gallery-index="<?= (int)$tfi_idx ?>">
                        <span class="tfm-ph tfm-ph--a"><i class="fas fa-camera"></i>After photo<small>click to choose</small></span>
                        <span data-pb-field="after_pos" style="display:none;"><?= htmlspecialchars($tfi['after_pos'] ?? '50% 50%') ?></span>
                        <span class="tfm-ribbon tfm-ribbon--b">Before</span>
                        <span class="tfm-ribbon tfm-ribbon--a">After</span>
                        <span class="tfm-vs">VS</span>
                    </div>
                    <div class="tfm-body">
                        <div class="tfm-name"<?= pbFI($tf_sid, 'transformations', $tfi, 'name') ?>><?= htmlspecialchars($tfi['name'] ?? 'A** Ma******a') ?></div>
                        <div class="tfm-chips">
                            <span class="tfm-chip tfm-chip--result"<?= pbFI($tf_sid, 'transformations', $tfi, 'result') ?>><?= htmlspecialchars($tfi['result'] ?? '-12 kg') ?></span>
                            <span class="tfm-chip tfm-chip--time"<?= pbFI($tf_sid, 'transformations', $tfi, 'duration') ?>><?= htmlspecialchars($tfi['duration'] ?? '4 months') ?></span>
                        </div>
                        <div class="tfm-quote"<?= pbFI($tf_sid, 'transformations', $tfi, 'quote') ?>><?= htmlspecialchars($tfi['quote'] ?? 'Optional quote') ?></div>
                    </div>
                    <button class="pb-item-remove" title="Remove transformation" style="position:absolute;top:-8px;right:-8px;width:20px;height:20px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:13px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">&times;</button>
                </div>
                <?php else: /* public: plain, non-editable markup */ ?>
                <div class="tfm-card">
                    <div class="tfm-pair">
                        <img src="<?= htmlspecialchars($tfi['before'] ?? '') ?>" alt="Before — <?= htmlspecialchars($tfi['name'] ?? '') ?>" loading="lazy" style="object-position: <?= htmlspecialchars($tfi['before_pos'] ?? '50% 50%') ?>;">
                        <img src="<?= htmlspecialchars($tfi['after'] ?? '') ?>" alt="After — <?= htmlspecialchars($tfi['name'] ?? '') ?>" loading="lazy" style="object-position: <?= htmlspecialchars($tfi['after_pos'] ?? '50% 50%') ?>;">
                        <span class="tfm-ribbon tfm-ribbon--b">Before</span>
                        <span class="tfm-ribbon tfm-ribbon--a">After</span>
                        <span class="tfm-vs">VS</span>
                    </div>
                    <div class="tfm-body">
                        <div class="tfm-name"<?= pbFI($tf_sid, 'transformations', $tfi, 'name') ?>><?= htmlspecialchars($tfi['name'] ?? '') ?></div>
                        <div class="tfm-chips">
                            <?php if (!empty($tfi['result'])): ?><span class="tfm-chip tfm-chip--result"<?= pbFI($tf_sid, 'transformations', $tfi, 'result') ?>><i class="fas fa-bolt"></i> <?= htmlspecialchars($tfi['result']) ?></span><?php endif; ?>
                            <?php if (!empty($tfi['duration'])): ?><span class="tfm-chip tfm-chip--time"<?= pbFI($tf_sid, 'transformations', $tfi, 'duration') ?>><i class="far fa-clock"></i> <?= htmlspecialchars($tfi['duration']) ?></span><?php endif; ?>
                        </div>
                        <?php if (!empty($tfi['quote'])): ?><div class="tfm-quote"<?= pbFI($tf_sid, 'transformations', $tfi, 'quote') ?>>&ldquo;<?= htmlspecialchars($tfi['quote']) ?>&rdquo;</div><?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($tf_many): ?>
                    <?php /* duplicate set INSIDE the same track — the second copy
                             completes the seamless -50% loop (one line, never two
                             rows; same pattern as the Member Voices marquee) */ ?>
                    <?php foreach ($tf_items as $tfi_idx2 => $tfi2): ?>
                    <div class="tfm-card" aria-hidden="true">
                        <div class="tfm-pair">
                            <img src="<?= htmlspecialchars($tfi2['before'] ?? '') ?>" alt="Before — <?= htmlspecialchars($tfi2['name'] ?? '') ?>" loading="lazy" style="object-position: <?= htmlspecialchars($tfi2['before_pos'] ?? '50% 50%') ?>;">
                            <img src="<?= htmlspecialchars($tfi2['after'] ?? '') ?>" alt="After — <?= htmlspecialchars($tfi2['name'] ?? '') ?>" loading="lazy" style="object-position: <?= htmlspecialchars($tfi2['after_pos'] ?? '50% 50%') ?>;">
                            <span class="tfm-ribbon tfm-ribbon--b">Before</span>
                            <span class="tfm-ribbon tfm-ribbon--a">After</span>
                            <span class="tfm-vs">VS</span>
                        </div>
                        <div class="tfm-body">
                            <div class="tfm-name"<?= pbFI($tf_sid, 'transformations', $tfi2, 'name') ?>><?= htmlspecialchars($tfi2['name'] ?? '') ?></div>
                            <div class="tfm-chips">
                                <?php if (!empty($tfi2['result'])): ?><span class="tfm-chip tfm-chip--result"<?= pbFI($tf_sid, 'transformations', $tfi2, 'result') ?>><i class="fas fa-bolt"></i> <?= htmlspecialchars($tfi2['result']) ?></span><?php endif; ?>
                                <?php if (!empty($tfi2['duration'])): ?><span class="tfm-chip tfm-chip--time"<?= pbFI($tf_sid, 'transformations', $tfi2, 'duration') ?>><i class="far fa-clock"></i> <?= htmlspecialchars($tfi2['duration']) ?></span><?php endif; ?>
                            </div>
                            <?php if (!empty($tfi2['quote'])): ?><div class="tfm-quote"<?= pbFI($tf_sid, 'transformations', $tfi2, 'quote') ?>>&ldquo;<?= htmlspecialchars($tfi2['quote']) ?>&rdquo;</div><?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div><!-- /.tfm-track -->
            </div><!-- /.tfm-mq -->
                <?php else: /* ≤3: grid, edit-mode add button */ ?>
                <?php if ($pb_edit): ?>
                <button type="button" class="pb-add-item" title="Add a new before/after transformation card" data-pb-section="<?= $tf_sid ?>" data-pb-type="transformations"
                        data-pb-repeater="items" data-pb-max="12"
                        data-pb-defaults='<?= htmlspecialchars(json_encode(["before"=>"","after"=>"","name"=>"A** Ma******a","result"=>"-12 kg","duration"=>"4 months","quote"=>"Optional quote"]), ENT_QUOTES) ?>'
                        style="grid-column:1/-1; padding:14px; border:2px dashed #d1d5db; border-radius:14px; background:transparent; color:#6b7280; font-size:13px; font-weight:600; cursor:pointer;">
                    <i class="fas fa-plus"></i> Add Transformation
                </button>
                <?php endif; ?>
                <?php endif; // tf_many ?>
            <?php if (!$tf_many): ?></div><?php endif; // close tfm-grid for ≤3 path ?>
            <div class="tfm-cta">
                <p class="tfm-cta-quote"<?= pbF('transformations', 'motivation') ?>><?= pbT($tf_sid, 'motivation', 'Your only competition is who you were yesterday.') ?></p>
                <p class="tfm-cta-sub"<?= pbF('transformations', 'cta_sub') ?>><?= pbT($tf_sid, 'cta_sub', 'Every transformation above started with a single decision. Make yours today.') ?></p>
                <a class="tfm-cta-btn" href="#pricing"><i class="fas fa-fire"></i> <span<?= pbF('transformations', 'cta_label') ?>><?= pbT($tf_sid, 'cta_label', 'Start Your Transformation') ?></span></a>
            </div>
            <?php else: /* builder canvas only — never public */ ?>
            <div class="tfm-placeholder">
                <i class="fas fa-bolt" style="font-size:24px;display:block;margin-bottom:10px;"></i>
                <b>Transformations — automatic block.</b><br>
                Click <b>+ Add Transformation</b> below to add your first before/after pair<br>
                directly on this canvas — click a photo to pick it, text is editable in place.
            </div>
            <?php if ($pb_edit): ?>
            <div class="tfm-grid" data-pb-repeater="items" data-pb-section="<?= $tf_sid ?>" data-pb-type="transformations">
                <button type="button" class="pb-add-item" title="Add a new before/after transformation card" data-pb-section="<?= $tf_sid ?>" data-pb-type="transformations"
                        data-pb-repeater="items" data-pb-max="12"
                        data-pb-defaults='<?= htmlspecialchars(json_encode(["before"=>"","after"=>"","name"=>"A** Ma******a","result"=>"-12 kg","duration"=>"4 months","quote"=>"Optional quote"]), ENT_QUOTES) ?>'
                        style="grid-column:1/-1; padding:14px; border:2px dashed #d1d5db; border-radius:14px; background:transparent; color:#6b7280; font-size:13px; font-weight:600; cursor:pointer;">
                    <i class="fas fa-plus"></i> Add Transformation
                </button>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php pbSectionOverlay($tf_sid); ?>
    </section>
    <?php endif; ?>
    <?php endif; // show_transformations ?>

    <!-- ══════════════════════ REAL MEMBER STORIES (gym_testimonials) ══════════════════════ -->
    <?php if ($show_gym_testimonials):
        // Unified testimonial pool: approved + featured quotes from BOTH the
        // gym-wide weekly feedback system AND trainer-specific feedback —
        // same homepage_testimonials table/approval workflow as before, just
        // no longer split across two separate on-page widgets. Names masked
        // server-side (pbMaskName, defined above in the Elite Coaches block).
        $gt_quotes = [];
        try {
            $gt_quotes = Database::getInstance()->query(
                "SELECT ht.display_text, ht.source,
                        CONCAT(u.first_name, ' ', u.last_name) AS member_name,
                        COALESCE(sr.rating, gs.rating) AS member_rating,
                        tu.first_name AS trainer_first, tu.last_name AS trainer_last
                 FROM homepage_testimonials ht
                 LEFT JOIN session_ratings sr ON ht.rating_id = sr.rating_id AND ht.source = 'trainer'
                 LEFT JOIN gym_sentiment  gs ON ht.gym_sentiment_id = gs.gym_sentiment_id AND ht.source = 'gym'
                 LEFT JOIN members m ON m.member_id = COALESCE(sr.member_id, gs.member_id)
                 LEFT JOIN users u   ON u.user_id    = m.user_id
                 LEFT JOIN trainers t2 ON t2.trainer_id = ht.trainer_id
                 LEFT JOIN users tu     ON tu.user_id    = t2.user_id
                 WHERE ht.status = 'approved' AND ht.is_featured = 1
                 ORDER BY ht.reviewed_at DESC
                 LIMIT " . (int)$cms_gt_max
            )->resultSet();
        } catch (Exception $e) { $gt_quotes = []; /* rs7 migration not run yet */ }
        $gt_sid       = $pb_section_ids['gym_testimonials'] ?? 0;
    ?>
    <section id="real-member-stories" class="sec"
             style="order:<?= (int)($pb_order['gym_testimonials'] ?? 52) ?>;<?= pbSecCss($gt_sid) ?>"
             <?= $pb_edit ? 'data-pb-section-id="'.$gt_sid.'" data-pb-section-type="gym_testimonials"' : '' ?><?= pbSecAttr($gt_sid) ?>>
        <style>
            /* Real Member Stories — auto-playing card carousel.
               All slides share one grid cell, so the section is always as tall as
               the longest quote; JS only moves them (transform + opacity). The
               centre card is the active one, its neighbours peek in at the sides. */
            #real-member-stories {
                --rms-w: min(640px, 84vw);
                --rms-gap: 32px;
                --rms-dur: 3500ms;
                position: relative; overflow: hidden; padding: 110px 0 100px;
                background:
                    radial-gradient(700px 320px at 50% 62%, rgba(220,53,69,.07), transparent 70%),
                    linear-gradient(180deg, var(--white) 0%, #fbf8f8 100%);
            }
            #real-member-stories .rms-wrap { max-width: 1200px; margin: 0 auto; padding: 0 24px; text-align: center; }
            #real-member-stories .rms-sub { color: var(--muted); font-size: 15px; margin: 0 auto 26px; max-width: 520px; line-height: 1.7; }

            /* stage + track */
            #real-member-stories .rms-carousel { position: relative; outline: none; }
            #real-member-stories .rms-viewport {
                position: relative; padding: 34px 0 56px;          /* room for the shadows */
                -webkit-mask-image: linear-gradient(90deg, transparent 0, #000 12%, #000 88%, transparent 100%);
                        mask-image: linear-gradient(90deg, transparent 0, #000 12%, #000 88%, transparent 100%);
            }
            #real-member-stories .rms-track { display: grid; justify-items: center; align-items: stretch; }
            #real-member-stories .rms-slide {
                grid-area: 1 / 1; width: var(--rms-w); box-sizing: border-box;
                display: flex; flex-direction: column; text-align: left;
                padding: 40px 44px 32px; border-radius: 26px;
                background: var(--white); border: 1px solid rgba(17,17,17,.06);
                box-shadow: 0 1px 2px rgba(17,17,17,.04), 0 8px 24px -12px rgba(17,17,17,.10);
                opacity: 0; transform: translateX(0) scale(.86); pointer-events: none;
                transition: transform .9s var(--ease), opacity .9s var(--ease), box-shadow .9s var(--ease);
                will-change: transform, opacity; position: relative;
            }
            #real-member-stories .rms-slide.is-near { opacity: .42; pointer-events: auto; cursor: pointer; }
            #real-member-stories .rms-slide.is-active {
                opacity: 1; pointer-events: auto; cursor: default;
                box-shadow:
                    0 1px 2px rgba(17,17,17,.05),
                    0 14px 34px -14px rgba(17,17,17,.20),
                    0 34px 70px -36px rgba(220,53,69,.30);
            }
            #real-member-stories .rms-slide.no-anim { transition: none; }
            /* thin red line across the top of the active card */
            #real-member-stories .rms-slide::before {
                content: ''; position: absolute; left: 44px; right: 44px; top: 0; height: 3px; border-radius: 0 0 3px 3px;
                background: linear-gradient(90deg, var(--red), rgba(220,53,69,.15));
                transform: scaleX(0); transform-origin: left; transition: transform .9s var(--ease) .15s;
            }
            #real-member-stories .rms-slide.is-active::before { transform: scaleX(1); }

            #real-member-stories .rms-quote-mark {
                position: absolute; right: 30px; top: 6px; font-family: var(--ff-disp); font-size: 120px; line-height: 1;
                color: rgba(220,53,69,.08); pointer-events: none; user-select: none;
            }
            #real-member-stories .rms-stars { color: #e8b64c; font-size: 15px; letter-spacing: 3px; margin-bottom: 16px; }
            #real-member-stories .rms-text {
                position: relative; font-size: 18px; line-height: 1.75; color: var(--ink); font-weight: 400; margin-bottom: 26px;
                display: -webkit-box; -webkit-line-clamp: 4; line-clamp: 4; -webkit-box-orient: vertical; overflow: hidden;
            }
            #real-member-stories .rms-person {
                margin-top: auto; display: flex; align-items: center; gap: 14px;
                padding-top: 20px; border-top: 1px solid var(--border-lt);
            }
            #real-member-stories .rms-avatar {
                width: 44px; height: 44px; border-radius: 50%; flex-shrink: 0;
                display: flex; align-items: center; justify-content: center;
                background: linear-gradient(135deg, var(--red), #8b1e2b); color: #fff;
                font-family: var(--ff-disp); font-size: 18px; letter-spacing: 1px;
                box-shadow: 0 6px 16px -6px rgba(220,53,69,.55);
            }
            #real-member-stories .rms-who b { display: block; font-size: 14.5px; color: var(--black); font-weight: 600; }
            #real-member-stories .rms-who span { display: block; font-size: 12.5px; color: var(--muted); margin-top: 2px; }
            #real-member-stories .rms-badge {
                margin-left: auto; display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0;
                font-size: 10.5px; font-weight: 600; letter-spacing: .8px; text-transform: uppercase;
                color: #15803d; background: rgba(21,128,61,.08); padding: 5px 10px; border-radius: 999px;
            }

            /* controls */
            #real-member-stories .rms-controls { display: flex; align-items: center; justify-content: center; gap: 18px; margin-top: -18px; }
            #real-member-stories .rms-arrow {
                width: 44px; height: 44px; border-radius: 50%; border: 1px solid var(--border);
                background: var(--white); color: var(--ink); display: flex; align-items: center; justify-content: center;
                box-shadow: 0 4px 14px -6px rgba(17,17,17,.18);
                transition: background .2s ease, color .2s ease, border-color .2s ease, transform .2s ease, box-shadow .2s ease;
            }
            #real-member-stories .rms-arrow:hover { background: var(--red); color: #fff; border-color: var(--red); transform: translateY(-2px); box-shadow: 0 10px 22px -8px rgba(220,53,69,.55); }
            #real-member-stories .rms-arrow:focus-visible { outline: none; box-shadow: 0 0 0 3px var(--red-glow); }
            #real-member-stories .rms-dots { display: flex; align-items: center; gap: 8px; }
            #real-member-stories .rms-dot {
                position: relative; width: 8px; height: 8px; border-radius: 999px; padding: 0; border: 0; cursor: pointer;
                background: #e2dede; overflow: hidden; transition: width .4s var(--ease), background .4s ease;
            }
            #real-member-stories .rms-dot.is-active { width: 34px; background: rgba(220,53,69,.18); }
            /* the active dot fills up until the next story */
            #real-member-stories .rms-dot i { position: absolute; inset: 0; width: 0; background: var(--red); border-radius: inherit; }
            #real-member-stories .rms-dot.is-active i { animation: rmsFill var(--rms-dur) linear forwards; }
            #real-member-stories .is-paused .rms-dot.is-active i { animation-play-state: paused; }
            #real-member-stories .rms-carousel:not(.is-auto) .rms-dot.is-active i { animation: none; width: 100%; }
            @keyframes rmsFill { to { width: 100%; } }

            #real-member-stories .rms-empty {
                max-width: 640px; margin: 30px auto 0; border-radius: 26px; padding: 50px 30px;
                background: var(--white); color: var(--muted); font-size: 14.5px; line-height: 1.8;
                box-shadow: 0 1px 2px rgba(17,17,17,.04), 0 14px 34px -14px rgba(17,17,17,.16);
            }
            #real-member-stories .rms-empty i { font-size: 24px; color: var(--red); display: block; margin-bottom: 12px; }

            @media (max-width: 640px) {
                #real-member-stories { --rms-gap: 14px; padding: 80px 0 72px; }
                #real-member-stories .rms-slide { padding: 32px 24px 26px; }
                #real-member-stories .rms-slide::before { left: 24px; right: 24px; }
                #real-member-stories .rms-text { font-size: 16px; }
                #real-member-stories .rms-badge { display: none; }
                #real-member-stories .rms-viewport { -webkit-mask-image: none; mask-image: none; }
            }
        </style>
        <div class="rms-wrap">
            <div class="eyebrow" style="justify-content:center;"><span class="eyebrow-line"></span><span<?= pbF('gym_testimonials', 'eyebrow') ?>><?= pbT($gt_sid, 'eyebrow', 'Testimonials') ?></span></div>
            <h2 class="h-display"<?= pbF('gym_testimonials', 'heading', 'text-align:center;') ?>><?= pbT($gt_sid, 'heading', 'Real Member Stories') ?></h2>
            <p class="rms-sub"<?= pbF('gym_testimonials', 'subtitle') ?>><?= pbT($gt_sid, 'subtitle', 'Real feedback from real members — approved and shared straight from our weekly check-ins') ?></p>
        </div>

        <?php if (!empty($gt_quotes)): $gt_n = count($gt_quotes); ?>
        <div class="rms-carousel" role="region" aria-roledescription="carousel" aria-label="Member testimonials" tabindex="0">
            <div class="rms-viewport">
                <div class="rms-track">
                    <?php foreach ($gt_quotes as $gt_i => $q):
                        $gt_name = pbMaskName((string)$q['member_name']);
                        $gt_ini  = '';
                        foreach (array_slice(preg_split('/\s+/', trim($gt_name)), 0, 2) as $w) $gt_ini .= function_exists("mb_substr") ? mb_strtoupper(mb_substr($w, 0, 1)) : strtoupper(substr($w, 0, 1));
                        $gt_with = ($q['source'] === 'trainer' && !empty($q['trainer_first']))
                            ? 'Trained with ' . trim($q['trainer_first'] . ' ' . $q['trainer_last'])
                            : 'JC Fitness member';
                    ?>
                    <article class="rms-slide<?= $gt_i === 0 ? ' is-active' : '' ?>" aria-roledescription="slide"
                             aria-label="<?= ($gt_i + 1) . ' of ' . $gt_n ?>" aria-hidden="<?= $gt_i === 0 ? 'false' : 'true' ?>">
                        <span class="rms-quote-mark" aria-hidden="true">&ldquo;</span>
                        <div class="rms-stars" aria-label="<?= max(1, min(5, (int)$q['member_rating'])) ?> out of 5 stars"><?= str_repeat('★', max(1, min(5, (int)$q['member_rating']))) ?></div>
                        <p class="rms-text"><?= htmlspecialchars($q['display_text']) ?></p>
                        <div class="rms-person">
                            <span class="rms-avatar" aria-hidden="true"><?= htmlspecialchars($gt_ini ?: 'JC') ?></span>
                            <span class="rms-who"><b><?= htmlspecialchars($gt_name) ?></b><span><?= htmlspecialchars($gt_with) ?></span></span>
                            <span class="rms-badge"><i class="fas fa-circle-check" aria-hidden="true"></i> Verified member</span>
                        </div>
                    </article>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if ($gt_n > 1): ?>
            <div class="rms-controls">
                <button type="button" class="rms-arrow rms-arrow--prev" aria-label="Previous story"><i class="fas fa-chevron-left" aria-hidden="true"></i></button>
                <div class="rms-dots">
                    <?php for ($gt_i = 0; $gt_i < $gt_n; $gt_i++): ?>
                    <button type="button" class="rms-dot<?= $gt_i === 0 ? ' is-active' : '' ?>" aria-label="Show story <?= $gt_i + 1 ?>"<?= $gt_i === 0 ? ' aria-current="true"' : '' ?>><i></i></button>
                    <?php endfor; ?>
                </div>
                <button type="button" class="rms-arrow rms-arrow--next" aria-label="Next story"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>
            </div>
            <?php endif; ?>
            <div class="rms-live" aria-live="polite" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);"></div>
        </div>

        <?php else: /* real placeholder — visible to everyone, not just the builder, per the marketing redesign */ ?>
        <div class="rms-wrap">
            <div class="rms-empty">
                <i class="fas fa-comment-dots"></i>
                Our members are just getting started sharing their stories.<br>
                Complete a session and leave a review — yours could be featured here next.
            </div>
        </div>
        <?php endif; ?>
        <?php pbSectionOverlay($gt_sid); ?>
    </section>
    <?php if (!empty($gt_quotes) && count($gt_quotes) > 1): ?>
    <script>
    (function () {
        var root = document.querySelector('#real-member-stories .rms-carousel');
        if (!root) return;
        var sec    = document.getElementById('real-member-stories');
        var slides = Array.prototype.slice.call(root.querySelectorAll('.rms-slide'));
        var dots   = root.querySelectorAll('.rms-dot');
        var live   = root.querySelector('.rms-live');
        var n = slides.length, idx = 0, pos = slides.map(function (_, i) { return i; });
        var why = {}, timer = null, left = 0, t0 = 0, DUR = 0;

        // Shortest way round the loop: -1 = left neighbour, +1 = right, so the
        // last story slides in from the left of the first one (no rewind).
        function offset(i) {
            var d = ((i - idx) % n + n) % n;
            return d > n / 2 ? d - n : d;
        }
        function paint() {
            var w = slides[0].offsetWidth;
            var gap = parseFloat(getComputedStyle(sec).getPropertyValue('--rms-gap')) || 32;
            slides.forEach(function (s, i) {
                var o = offset(i), a = Math.abs(o);
                // a card wrapping round the back of the loop jumps instead of crossing the stage
                s.classList.toggle('no-anim', Math.abs(o - pos[i]) > 1);
                pos[i] = o;
                s.style.transform = 'translateX(' + (o * (w + gap)) + 'px) scale(' + (a === 0 ? 1 : 0.86) + ')';
                s.classList.toggle('is-active', a === 0);
                s.classList.toggle('is-near', a === 1);
                s.setAttribute('aria-hidden', a === 0 ? 'false' : 'true');
            });
            dots.forEach(function (d, i) {
                d.classList.remove('is-active');
                if (i === idx) { void d.offsetWidth; d.classList.add('is-active'); }   // restart the fill
                d.toggleAttribute('aria-current', i === idx);
            });
        }
        function stop() { if (timer) { clearTimeout(timer); timer = null; } }
        function arm() {
            stop();
            if (Object.keys(why).length) return;
            t0 = Date.now();
            timer = setTimeout(function () { go(idx + 1, false); }, left);
        }
        function go(i, announce) {
            idx = (i % n + n) % n;
            left = DUR;
            paint();
            if (announce && live) live.textContent = 'Story ' + (idx + 1) + ' of ' + n;
            arm();
        }
        function pause(reason, on) {
            var was = Object.keys(why).length > 0;
            if (on) why[reason] = 1; else delete why[reason];
            var now = Object.keys(why).length > 0;
            root.classList.toggle('is-paused', now);
            if (now && !was && timer) { left = Math.max(400, left - (Date.now() - t0)); stop(); }
            else if (!now && was) arm();
        }

        root.querySelector('.rms-arrow--next').addEventListener('click', function () { go(idx + 1, true); });
        root.querySelector('.rms-arrow--prev').addEventListener('click', function () { go(idx - 1, true); });
        dots.forEach(function (d, i) { d.addEventListener('click', function () { go(i, true); }); });
        // click a peeking side card to bring it to the centre
        slides.forEach(function (s, i) {
            s.addEventListener('click', function () { if (offset(i) !== 0) go(i, true); });
        });
        root.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowRight') { e.preventDefault(); go(idx + 1, true); }
            if (e.key === 'ArrowLeft')  { e.preventDefault(); go(idx - 1, true); }
        });

        // keeps moving whatever the mouse does; pauses only while tabbed into with
        // the keyboard, when the section is off screen, or in a background tab
        var stage = root.querySelector('.rms-viewport');
        root.addEventListener('focusin', function (e) { if (e.target.matches(':focus-visible')) pause('focus', true); });
        root.addEventListener('focusout', function () { pause('focus', false); });
        document.addEventListener('visibilitychange', function () { pause('hidden', document.hidden); });

        // swipe
        var x0 = null;
        stage.addEventListener('touchstart', function (e) { x0 = e.changedTouches[0].clientX; }, { passive: true });
        stage.addEventListener('touchend', function (e) {
            if (x0 === null) return;
            var dx = e.changedTouches[0].clientX - x0; x0 = null;
            if (Math.abs(dx) > 40) go(idx + (dx < 0 ? 1 : -1), true);
        }, { passive: true });

        window.addEventListener('resize', function () { slides.forEach(function (s) { s.classList.add('no-anim'); }); paint(); });

        // Start once the section is near the screen (also sets the first layout,
        // so the page doesn't do it while it's still loading)
        function start() {
            DUR = parseFloat(getComputedStyle(sec).getPropertyValue("--rms-dur")) || 3500;
            left = DUR;
            root.classList.add('is-auto');
            slides.forEach(function (s) { s.classList.add('no-anim'); });
            paint();
            requestAnimationFrame(function () { slides.forEach(function (s) { s.classList.remove('no-anim'); }); });
            if ('IntersectionObserver' in window) {
                new IntersectionObserver(function (es) { pause('offscreen', !es[0].isIntersecting); }, { threshold: 0.3 }).observe(root);
            }
            arm();
        }
        if ('IntersectionObserver' in window) {
            var io = new IntersectionObserver(function (es) {
                if (es[0].isIntersecting) { io.disconnect(); start(); }
            }, { rootMargin: '300px 0px' });
            io.observe(root);
        } else start();
    })();
    </script>
    <?php endif; ?>
    <?php endif; // show_gym_testimonials ?>

    <?php // gym_pulse (operational satisfaction/sentiment/participation stats) was
    // retired from the public homepage in the marketing redesign — those numbers
    // are internal metrics, not marketing content, and now live exclusively in
    // the PM dashboard (project_manager/dashboard.php, feedback_analytics.php,
    // reports.php — all untouched). $show_gym_pulse / $cms_gp_heading above are
    // intentionally left in place (harmless, unused) rather than threaded out of
    // every builder-control/order array, to keep this change minimal-risk. ?>

    <!-- ══════════════════════ NEWS & UPDATES ══════════════════════ -->
    <?php // $pb_section_ids only holds rows this render loaded: drafts in the builder,
    // published rows on the live site — so the starter/draft posts never go live
    // before the PM clicks Publish.
    if ($show_newsfeed && isset($pb_section_ids['newsfeed'])):
        // News & Updates — posts live in this section's own block_data (items:
        // images[], tag, date, title, body), edited on the builder canvas: click
        // text, add/replace/reorder a post's photos in its strip, "+ Add post",
        // × to remove, drag posts to reorder. The first post is featured (CSS
        // :first-child) and plays its photos as an automatic slideshow; "Read
        // more" opens the whole post with a photo gallery.
        $nf_sid   = $pb_section_ids['newsfeed'] ?? 0;
        // The featured photo only jumps the queue when the feed sits above the
        // hero — below it, it would compete with the hero photo for bandwidth.
        $nf_first_eager = !$show_hero || (int)($pb_order['newsfeed'] ?? 57) < (int)($pb_order['hero'] ?? 5);
        $nf_items = [];
        foreach ($cms_nf_items as $it) {
            if (!is_array($it)) continue;
            $imgs = [];
            // photos = [{src}] as the canvas saves them (nested "photos" repeater);
            // images = starter-post shorthand; image = single-photo posts from before
            $set = $it['photos'] ?? $it['images'] ?? null;
            if (!empty($set) && is_array($set)) {
                foreach ($set as $im) {
                    $s = trim((string)(is_array($im) ? ($im['src'] ?? '') : $im));
                    if ($s !== '') $imgs[] = pbAssetUrl($s);
                }
            } elseif (!empty($it['image'])) {
                $imgs[] = pbAssetUrl((string)$it['image']);   // single-photo posts saved before photo sets
            }
            $nf_items[] = [
                'images' => $imgs,
                'tag'    => trim((string)($it['tag'] ?? '')),
                'date'   => trim((string)($it['date'] ?? '')),
                'title'  => trim((string)($it['title'] ?? '')),
                'body'   => trim((string)($it['body'] ?? '')),
                '_styles' => is_array($it['_styles'] ?? null) ? $it['_styles'] : [],
            ];
        }
        if (!$pb_edit) $nf_items = array_values(array_filter($nf_items, fn($p) => $p['title'] !== '' || $p['body'] !== ''));
        $nf_json = array_map(fn($p) => [
            'imgs'  => $p['images'],
            'meta'  => $p['tag'] . ($p['tag'] !== '' && $p['date'] !== '' ? ' · ' : '') . $p['date'],
            'title' => $p['title'],
            'body'  => $p['body'],
        ], $nf_items);
        $nf_list_cap = 4;   // list posts shown before "Show all news"
    ?>
    <?php if ($nf_items || $pb_edit): ?>
    <section id="news" class="sec<?= $pb_edit ? ' nf-editing' : '' ?>"
             style="order:<?= (int)($pb_order['newsfeed'] ?? 57) ?>;<?= pbSecCss($nf_sid) ?>"
             <?= $pb_edit ? 'data-pb-section-id="'.$nf_sid.'" data-pb-section-type="newsfeed"' : '' ?><?= pbSecAttr($nf_sid) ?>>
        <style>
            #news { background: var(--surface); --nf-dur: 3800ms; }
            #news [hidden] { display: none !important; }   /* the display rules below must not override [hidden] */
            #news .nf-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 24px; flex-wrap: wrap; margin-bottom: 44px; }
            #news .nf-head .h-display { margin-bottom: 14px; }
            #news .nf-sub { color: var(--muted); font-size: 15px; font-weight: 300; line-height: 1.7; max-width: 520px; }
            #news .nf-hint { display: flex; align-items: center; gap: 8px; max-width: 460px; font-size: 12px; font-weight: 500; line-height: 1.5; color: var(--muted); }

            /* layout: featured post left, the rest as a list on the right */
            #news .nf-feed { display: grid; grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr); column-gap: 44px; row-gap: 0; align-items: start; }
            #news .nf-post { position: relative; }
            #news .nf-post:first-child {
                grid-column: 1; grid-row: 1 / span 12; display: flex; flex-direction: column; overflow: hidden;
                background: var(--white); border: 1px solid var(--border-lt); border-radius: var(--r-lg);
                box-shadow: var(--sh-sm); transition: transform .35s var(--ease), box-shadow .35s var(--ease);
            }
            #news:not(.nf-editing) .nf-post:first-child:hover { transform: translateY(-4px); box-shadow: var(--sh-md); }
            /* a long list scrolls past the featured post, which stays in view (slideshow keeps playing) */
            #news:not(.nf-editing) .nf-post:first-child { position: sticky; top: calc(var(--nav-h, 76px) + 24px); }
            #news .nf-post:not(:first-child) {
                grid-column: 2; display: grid; grid-template-columns: 136px minmax(0, 1fr); column-gap: 18px; row-gap: 10px; align-items: start;
                padding: 20px 0; border-top: 1px solid var(--border);
            }
            #news .nf-post:nth-child(2) { padding-top: 0; border-top: 0; }
            #news .nf-post:not(:first-child) .nf-body { grid-column: 2; grid-row: 1; }
            /* builder: the photo strip sits under the thumbnail; the text spans both rows
               and any extra height goes to the 1fr row, not between thumbnail and text */
            #news.nf-editing .nf-post:not(:first-child) { grid-template-rows: auto 1fr; }
            #news.nf-editing .nf-post:not(:first-child) .nf-body { grid-row: 1 / span 2; }
            #news .nf-feed.is-collapsed .nf-post:nth-child(n+<?= $nf_list_cap + 2 ?>) { display: none; }
            #news .nf-showmore {
                grid-column: 2; justify-self: start; margin-top: 18px; display: inline-flex; align-items: center; gap: 8px;
                padding: 10px 18px; border: 1.5px solid var(--border); border-radius: 999px; background: var(--white);
                font-size: 13px; font-weight: 600; color: var(--ink); transition: border-color .2s ease, color .2s ease;
            }
            #news .nf-showmore:hover { border-color: var(--red); color: var(--red); }

            /* media: stacked slides that cross-fade; list posts show the first photo */
            #news .nf-media {
                position: relative; overflow: hidden;
                background: radial-gradient(120% 90% at 100% 0%, rgba(220,53,69,.38), transparent 55%), linear-gradient(135deg, #1c1c1c, var(--black));
            }
            #news .nf-post:first-child .nf-media { aspect-ratio: 16 / 10; }
            #news .nf-post:not(:first-child) .nf-media { aspect-ratio: 4 / 3; border-radius: var(--r-md); }
            #news .nf-media img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
            #news .nf-preview { z-index: 1; }   /* builder: the photo covers the "Add photos" placeholder */
            #news .nf-slide { opacity: 0; transition: opacity .9s var(--ease); }
            #news .nf-slide.is-active { opacity: 1; z-index: 1; }
            /* list thumbnails cross-fade through their photos (started in the script below) */
            #news .nf-post:not(:first-child) .nf-slide { transition: opacity .9s var(--ease), transform .6s var(--ease); }
            #news:not(.nf-editing) .nf-post:not(:first-child):hover .nf-slide.is-active { transform: scale(1.06); }
            #news .nf-post:first-child .nf-slide.is-active { animation: nfZoom calc(var(--nf-dur) + 1400ms) ease-out forwards; }
            #news .is-paused .nf-slide.is-active { animation-play-state: paused; }
            @keyframes nfZoom { from { transform: scale(1); } to { transform: scale(1.07); } }
            #news .nf-media img[src=""], #news .nf-media img:not([src]) { opacity: 0; }
            #news .nf-ph {
                position: absolute; inset: 0; z-index: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 6px;
                font-family: var(--ff-disp); font-size: 22px; letter-spacing: 2px; color: rgba(255,255,255,.88); text-align: center;
            }
            #news .nf-ph i { font-size: 20px; }
            #news .nf-post:first-child .nf-media::after {   /* legibility for the progress bar + controls */
                content: ''; position: absolute; inset: 0 0 auto 0; height: 90px; z-index: 2; pointer-events: none;
                background: linear-gradient(to bottom, rgba(0,0,0,.42), transparent);
            }
            #news .nf-progress { position: absolute; top: 14px; left: 16px; right: 16px; z-index: 4; display: flex; gap: 6px; }
            #news .nf-seg { flex: 1; height: 16px; padding: 6px 0; background: none; border: 0; cursor: pointer; }
            #news .nf-seg span { display: block; height: 4px; border-radius: 4px; background: rgba(255,255,255,.35); overflow: hidden; }
            #news .nf-seg i { display: block; width: 0; height: 100%; background: #fff; border-radius: inherit; }
            #news .nf-seg.is-done i { width: 100%; }
            #news .nf-auto .nf-seg.is-active i { animation: nfFill var(--nf-dur) linear forwards; }
            #news .nf-auto.is-paused .nf-seg.is-active i { animation-play-state: paused; }
            #news .nf-carousel:not(.nf-auto) .nf-seg.is-active i { width: 100%; }
            @keyframes nfFill { from { width: 0; } to { width: 100%; } }
            #news .nf-ctrl {
                position: absolute; right: 14px; bottom: 14px; z-index: 4; display: inline-flex; align-items: center; gap: 8px;
                padding: 5px 6px 5px 12px; border-radius: 999px; background: rgba(13,13,13,.62); color: #fff;
                font-size: 12px; font-weight: 600; font-variant-numeric: tabular-nums; backdrop-filter: blur(6px);
            }
            #news .nf-ctrl button { width: 26px; height: 26px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; color: #fff; background: rgba(255,255,255,.14); font-size: 10px; }
            #news .nf-ctrl button:hover { background: var(--red); }
            #news .nf-count {
                position: absolute; right: 8px; bottom: 8px; z-index: 3; display: inline-flex; align-items: center; gap: 5px;
                padding: 3px 8px; border-radius: 999px; background: rgba(13,13,13,.62); color: #fff; font-size: 11px; font-weight: 600;
            }
            #news .nf-post:first-child .nf-count { display: none; }

            /* text */
            #news .nf-body { display: flex; flex-direction: column; gap: 10px; min-width: 0; }
            #news .nf-post:first-child .nf-body { flex: 1; gap: 12px; padding: 26px 28px 30px; }
            #news .nf-meta { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
            #news .nf-tag {
                display: inline-block; padding: 4px 10px; border-radius: 999px; background: var(--red-tint); color: var(--red);
                font-size: 10.5px; font-weight: 600; letter-spacing: .8px; text-transform: uppercase;
            }
            #news:not(.nf-editing) .nf-tag:empty { display: none; }
            #news .nf-date { font-size: 12px; font-weight: 500; color: var(--muted); }
            #news .nf-title { font-size: 17px; font-weight: 600; line-height: 1.35; color: var(--black); transition: color .2s ease; }
            #news .nf-post:first-child .nf-title { font-family: var(--ff-disp); font-size: 38px; font-weight: 400; line-height: 1.02; letter-spacing: .5px; }
            #news:not(.nf-editing) .nf-post:not(:first-child):hover .nf-title { color: var(--red); }
            #news .nf-link { display: block; width: 100%; padding: 0; text-align: left; font: inherit; color: inherit; letter-spacing: inherit; }
            #news .nf-link::after { content: ''; position: absolute; inset: 0; z-index: 3; border-radius: inherit; }
            #news .nf-link:focus-visible { outline: none; }
            #news .nf-post:focus-within { outline: 3px solid var(--red-glow); outline-offset: 4px; }
            #news .nf-excerpt { font-size: 14.5px; font-weight: 300; line-height: 1.7; color: var(--muted); }
            #news:not(.nf-editing) .nf-excerpt { display: -webkit-box; -webkit-box-orient: vertical; overflow: hidden; -webkit-line-clamp: 2; line-clamp: 2; }
            #news:not(.nf-editing) .nf-post:first-child .nf-excerpt { -webkit-line-clamp: 3; line-clamp: 3; font-size: 15px; }
            #news .nf-more { margin-top: auto; padding-top: 4px; display: inline-flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: var(--red); }
            #news .nf-more i { transition: transform .3s var(--ease); }
            #news .nf-post:hover .nf-more i { transform: translateX(4px); }

            /* builder only: featured ribbon, photo strips, add button */
            #news.nf-editing .nf-media { cursor: pointer; }
            #news.nf-editing .nf-post:first-child .nf-media::before {
                content: '\2605  Featured · plays as a slideshow'; position: absolute; left: 14px; top: 14px; z-index: 4;
                padding: 5px 11px; border-radius: 999px; background: var(--red); color: #fff; font-size: 11px; font-weight: 600; letter-spacing: .3px;
            }
            #news .nf-strip { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
            #news .nf-post:first-child .nf-strip { padding: 14px 28px 0; }
            #news .nf-post:not(:first-child) .nf-strip { grid-column: 1; }
            #news .nf-photo { position: relative; width: 54px; height: 40px; border-radius: 6px; background: #e5e7eb; box-shadow: inset 0 0 0 1px rgba(0,0,0,.06); }
            #news .nf-post:not(:first-child) .nf-photo { width: 40px; height: 30px; }
            #news .nf-photo img { width: 100%; height: 100%; object-fit: cover; border-radius: inherit; cursor: pointer; }
            #news .nf-photo img[src=""] { opacity: 0; }
            #news .nf-photo:has(img[src=""]) { background: transparent; box-shadow: inset 0 0 0 1.5px #cbd5e1; }
            #news .nf-photo-add {
                width: 54px; height: 40px; display: inline-flex; align-items: center; justify-content: center; padding: 0;
                border: 1.5px dashed #cbd5e1; border-radius: 6px; background: transparent; color: #6b7280; font-size: 12px; cursor: pointer;
            }
            #news .nf-post:not(:first-child) .nf-photo-add { width: 40px; height: 30px; }
            #news .nf-photo-add:hover { border-color: var(--red); color: var(--red); }
            #news .nf-add {
                display: flex; align-items: center; justify-content: center; gap: 8px; width: 100%; margin-top: 28px; padding: 14px;
                border: 2px dashed #d1d5db; border-radius: 14px; background: transparent; color: #6b7280; font-size: 13px; font-weight: 600; cursor: pointer;
            }
            #news .nf-add:hover { border-color: var(--red); color: var(--red); }

            /* "Read more" dialog with the post's photo gallery */
            #news .nf-dialog {
                width: min(760px, calc(100vw - 32px)); max-height: calc(100vh - 48px); padding: 0; margin: auto; border: 0;
                border-radius: var(--r-lg); box-shadow: var(--sh-xl); overflow: auto; color: var(--ink); background: var(--white);
            }
            #news .nf-dialog::backdrop { background: rgba(13,13,13,.6); backdrop-filter: blur(4px); }
            #news .nf-stage { position: relative; aspect-ratio: 16 / 10; overflow: hidden; background: var(--black); isolation: isolate; }
            #news .nf-stage img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
            #news .nf-stage::after {
                content: ''; position: absolute; inset: 0 0 auto 0; height: 80px; z-index: 2; pointer-events: none;
                background: linear-gradient(to bottom, rgba(0,0,0,.4), transparent);
            }
            #news .nf-arrow {
                position: absolute; top: 50%; z-index: 4; width: 40px; height: 40px; margin-top: -20px; border-radius: 50%;
                display: flex; align-items: center; justify-content: center; background: rgba(255,255,255,.92); color: var(--ink); box-shadow: var(--sh-sm);
            }
            #news .nf-arrow:hover { background: var(--red); color: #fff; }
            #news .nf-arrow--prev { left: 14px; }
            #news .nf-arrow--next { right: 14px; }
            #news .nf-thumbs { display: flex; gap: 8px; padding: 14px 32px 0; overflow-x: auto; }
            #news .nf-thumb { flex: 0 0 auto; width: 64px; height: 46px; padding: 0; border-radius: 8px; overflow: hidden; opacity: .55; box-shadow: 0 0 0 2px transparent; transition: opacity .2s ease, box-shadow .2s ease; }
            #news .nf-thumb img { width: 100%; height: 100%; object-fit: cover; }
            #news .nf-thumb.is-active { opacity: 1; box-shadow: 0 0 0 2px var(--red); }
            #news .nf-dialog-body { display: flex; flex-direction: column; gap: 12px; padding: 24px 32px 32px; }
            #news .nf-dialog-meta { font-size: 12px; font-weight: 600; letter-spacing: .8px; text-transform: uppercase; color: var(--red); }
            #news .nf-dialog-title { font-family: var(--ff-disp); font-size: 40px; line-height: 1; letter-spacing: .5px; color: var(--black); }
            #news .nf-dialog-text { font-size: 15.5px; line-height: 1.8; color: var(--ink-2); white-space: pre-line; }
            #news .nf-dialog-close {
                position: absolute; top: 12px; right: 12px; z-index: 6; width: 38px; height: 38px; border-radius: 50%;
                display: flex; align-items: center; justify-content: center; background: rgba(13,13,13,.6); color: #fff; font-size: 16px;
            }
            #news .nf-dialog-close:hover { background: var(--red); }
            #news .nf-dialog .nf-progress { right: 64px; }

            @media (max-width: 900px) {
                #news .nf-feed { grid-template-columns: minmax(0, 1fr); }
                #news .nf-post:first-child { grid-row: auto; margin-bottom: 8px; }
                #news:not(.nf-editing) .nf-post:first-child { position: relative; top: auto; }
                #news .nf-post:not(:first-child) { grid-column: 1; grid-template-columns: 108px minmax(0, 1fr); column-gap: 14px; }
                #news .nf-post:nth-child(2) { padding-top: 20px; }
                #news .nf-showmore { grid-column: 1; }
                #news .nf-post:first-child .nf-title { font-size: 32px; }
                #news .nf-post:first-child .nf-body { padding: 22px 22px 26px; }
                #news .nf-dialog-body { padding: 20px 22px 26px; }
                #news .nf-thumbs { padding: 12px 22px 0; }
                #news .nf-dialog-title { font-size: 32px; }
                #news .nf-arrow { display: none; }
            }
            /* ── Redesign: magazine-style featured post + card list ───────────
               Live site only (#news:not(.nf-editing)); the builder keeps the
               plain layout above so photos and text stay easy to edit. */
            #news:not(.nf-editing) .nf-feed { row-gap: 14px; }
            /* featured: the photo fills the whole card, the text sits on it */
            #news:not(.nf-editing) .nf-post:first-child {
                min-height: 640px; justify-content: flex-end; border: 0; isolation: isolate;
                box-shadow: 0 2px 4px rgba(17,17,17,.06), 0 26px 60px -28px rgba(17,17,17,.45);
            }
            #news:not(.nf-editing) .nf-post:first-child .nf-media { position: absolute; inset: 0; aspect-ratio: auto; z-index: 0; }
            #news:not(.nf-editing) .nf-post:first-child .nf-media::before {   /* readable text over any photo */
                content: ''; position: absolute; inset: 0; z-index: 2; pointer-events: none;
                background: linear-gradient(to top, rgba(10,10,10,.94) 0%, rgba(10,10,10,.72) 34%, rgba(10,10,10,.12) 64%, transparent 80%);
            }
            #news:not(.nf-editing) .nf-post:first-child .nf-ctrl { top: 34px; bottom: auto; }
            #news:not(.nf-editing) .nf-post:first-child .nf-body {
                z-index: 3; flex: 0 0 auto; padding: 30px 32px 32px; gap: 12px; pointer-events: none;   /* flex item: z-index works without position, so "Read more" still covers the whole card */
            }
            #news:not(.nf-editing) .nf-post:first-child .nf-body .nf-link { pointer-events: auto; }
            #news:not(.nf-editing) .nf-post:first-child .nf-title { font-size: clamp(36px, 3.4vw, 48px); color: var(--white); }
            #news:not(.nf-editing) .nf-post:first-child .nf-excerpt { color: rgba(255,255,255,.78); max-width: 520px; }
            #news:not(.nf-editing) .nf-post:first-child .nf-date { color: rgba(255,255,255,.7); }
            #news:not(.nf-editing) .nf-post:first-child .nf-tag { background: var(--red); color: var(--white); }
            #news:not(.nf-editing) .nf-post:first-child .nf-more {
                align-self: flex-start; margin-top: 6px; padding: 10px 18px; border-radius: 999px;
                background: var(--white); color: var(--black); transition: background .25s ease, color .25s ease;
            }
            #news:not(.nf-editing) .nf-post:first-child:hover .nf-more { background: var(--red); color: var(--white); }
            #news:not(.nf-editing) .nf-post:first-child:hover .nf-slide.is-active { filter: brightness(1.05); }
            /* list: separate cards that lift on hover */
            #news:not(.nf-editing) .nf-post:not(:first-child),
            #news:not(.nf-editing) .nf-post:nth-child(2) {
                padding: 12px 18px 12px 12px; border: 1px solid var(--border-lt); border-radius: 18px; background: var(--white);
                grid-template-columns: 128px minmax(0, 1fr); align-items: center;
                box-shadow: 0 1px 2px rgba(17,17,17,.04);
                transition: transform .3s var(--ease), box-shadow .3s var(--ease), border-color .3s ease;
            }
            #news:not(.nf-editing) .nf-post:not(:first-child):hover {
                transform: translateX(4px); border-color: rgba(220,53,69,.25);
                box-shadow: 0 14px 30px -18px rgba(17,17,17,.30);
            }
            #news:not(.nf-editing) .nf-post:not(:first-child) .nf-media { aspect-ratio: 1 / 1; border-radius: 12px; }
            #news:not(.nf-editing) .nf-post:not(:first-child) .nf-body { gap: 6px; }
            #news:not(.nf-editing) .nf-post:not(:first-child) .nf-title { font-size: 16px; }
            #news:not(.nf-editing) .nf-post:not(:first-child) .nf-excerpt { font-size: 13.5px; line-height: 1.6; }
            #news:not(.nf-editing) .nf-post:not(:first-child) .nf-more { font-size: 12.5px; padding-top: 2px; }
            #news .nf-post:focus-within { outline-offset: 2px; border-radius: 18px; }
            /* each kind of post gets its own colour */
            #news .nf-tag[data-tag="event"]            { background: rgba(37,99,235,.10);  color: #1d4ed8; }
            #news .nf-tag[data-tag="promo"]            { background: rgba(217,119,6,.12);  color: #b45309; }
            #news .nf-tag[data-tag="member-spotlight"] { background: rgba(124,58,237,.10); color: #6d28d9; }
            #news .nf-tag[data-tag="coach-tip"]        { background: rgba(5,150,105,.10);  color: #047857; }
            #news .nf-tag[data-tag="schedule"],
            #news .nf-tag[data-tag="schedule-change"]  { background: rgba(71,85,105,.12);  color: #334155; }
            @media (max-width: 900px) {
                #news:not(.nf-editing) .nf-post:first-child { min-height: 460px; }
                #news:not(.nf-editing) .nf-post:first-child .nf-body { padding: 24px 22px 24px; }
                #news:not(.nf-editing) .nf-post:not(:first-child),
                #news:not(.nf-editing) .nf-post:nth-child(2) { grid-template-columns: 96px minmax(0, 1fr); padding: 10px 14px 10px 10px; }
                #news:not(.nf-editing) .nf-post:not(:first-child):hover { transform: none; }
            }
        </style>
        <div class="wrap">
            <div class="nf-head">
                <div>
                    <div class="eyebrow"><span class="eyebrow-line"></span><span<?= pbF('newsfeed', 'eyebrow') ?>><?= pbT($nf_sid, 'eyebrow', 'Latest from JC Fitness') ?></span></div>
                    <h2 class="h-display"<?= pbF('newsfeed', 'heading') ?>><?= pbT($nf_sid, 'heading', 'News & Updates') ?></h2>
                    <p class="nf-sub"<?= pbF('newsfeed', 'subtitle') ?>><?= pbT($nf_sid, 'subtitle', 'Promos, events and schedule changes, straight from the team.') ?></p>
                </div>
                <?php if ($pb_edit): ?>
                <p class="nf-hint"><i class="fas fa-pen" aria-hidden="true"></i>
                    <span>Click any text to edit. Add, replace or drag photos in each post's strip; the featured post plays them as a slideshow. Drag a post to the top to feature it.</span></p>
                <?php endif; ?>
            </div>

            <div class="nf-feed<?= !$pb_edit && count($nf_items) > $nf_list_cap + 1 ? ' is-collapsed' : '' ?>"<?= $pb_edit ? ' data-pb-repeater="items" data-pb-section="' . (int)$nf_sid . '" data-pb-type="newsfeed"' : '' ?>>
                <?php foreach ($nf_items as $i => $p): $n = count($p['images']); ?>
                <article class="nf-post"<?= $pb_edit ? ' data-pb-index="' . $i . '" data-pb-gallery-index="' . $i . '"' : '' ?>>
                    <?php if ($pb_edit): ?>
                    <div class="nf-media" title="Click to replace the first photo">
                        <img class="nf-preview" src="<?= htmlspecialchars($p['images'][0] ?? '') ?>" alt="">
                        <span class="nf-ph" aria-hidden="true"><i class="fas fa-camera"></i>Add photos</span>
                        <span class="nf-count"<?= $n > 1 ? '' : ' hidden' ?>><i class="fas fa-images" aria-hidden="true"></i><?= $n ?></span>
                    </div>
                    <div class="nf-strip" data-pb-nested="true" data-pb-repeater="photos" data-pb-section="<?= (int)$nf_sid ?>" data-pb-type="newsfeed">
                        <?php foreach ($p['images'] as $k => $src): ?>
                        <div class="nf-photo" data-pb-index="<?= $k ?>">
                            <img src="<?= htmlspecialchars($src) ?>" alt="" title="Click to replace · drag to reorder"
                                 data-pb-image="true" data-pb-section="<?= (int)$nf_sid ?>" data-pb-field="src" data-pb-type="newsfeed" data-pb-folder="news" data-pb-gallery-index="<?= $i ?>">
                            <button class="pb-item-remove" title="Remove photo" style="position:absolute;top:-6px;right:-6px;width:18px;height:18px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:11px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>
                        </div>
                        <?php endforeach; ?>
                        <button type="button" class="pb-add-item nf-photo-add" title="Add a photo" aria-label="Add a photo"><i class="fas fa-plus"></i></button>
                    </div>
                    <?php else: ?>
                    <div class="nf-media nf-carousel"<?= $n > 1 ? ' role="group" aria-roledescription="carousel" aria-label="' . htmlspecialchars($p['title']) . ' photos"' : '' ?>>
                        <?php foreach ($p['images'] as $k => $src): ?>
                        <img class="nf-slide<?= $k === 0 ? ' is-active' : '' ?>" src="<?= htmlspecialchars($src) ?>" alt="" <?= $i === 0 && $k === 0 ? ($nf_first_eager ? 'fetchpriority="high"' : '') : 'loading="lazy"' ?>>
                        <?php endforeach; ?>
                        <?php if (!$n): ?><span class="nf-ph" aria-hidden="true">JC Fitness</span><?php endif; ?>
                        <?php if ($n > 1): ?>
                        <span class="nf-count" aria-hidden="true"><i class="fas fa-images"></i><?= $n ?></span>
                        <?php if ($i === 0): ?>
                        <div class="nf-progress">
                            <?php for ($k = 0; $k < $n; $k++): ?><button type="button" class="nf-seg<?= $k === 0 ? ' is-active' : '' ?>" aria-label="Show photo <?= $k + 1 ?> of <?= $n ?>"><span><i></i></span></button><?php endfor; ?>
                        </div>
                        <div class="nf-ctrl"><span class="nf-counter">1 / <?= $n ?></span>
                            <button type="button" class="nf-pause" aria-label="Pause slideshow"><i class="fas fa-pause" aria-hidden="true"></i></button></div>
                        <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <div class="nf-body">
                        <div class="nf-meta">
                            <span class="nf-tag" data-tag="<?= htmlspecialchars(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($p['tag'])), '-')) ?>"<?= pbFI($nf_sid, 'newsfeed', $p, 'tag') ?>><?= htmlspecialchars($p['tag']) ?></span>
                            <span class="nf-date"<?= pbFI($nf_sid, 'newsfeed', $p, 'date') ?>><?= htmlspecialchars($p['date']) ?></span>
                        </div>
                        <?php if ($pb_edit): ?>
                        <h3 class="nf-title"<?= pbFI($nf_sid, 'newsfeed', $p, 'title') ?>><?= htmlspecialchars($p['title']) ?></h3>
                        <p class="nf-excerpt"<?= pbFI($nf_sid, 'newsfeed', $p, 'body') ?>><?= htmlspecialchars($p['body']) ?></p>
                        <?php else: ?>
                        <h3 class="nf-title"<?= pbFI($nf_sid, 'newsfeed', $p, 'title') ?>><button type="button" class="nf-link" data-nf-open="<?= $i ?>" aria-haspopup="dialog"><?= htmlspecialchars($p['title']) ?></button></h3>
                        <p class="nf-excerpt"<?= pbFI($nf_sid, 'newsfeed', $p, 'body') ?>><?= htmlspecialchars($p['body']) ?></p>
                        <span class="nf-more" aria-hidden="true">Read more<?= $n > 1 ? ' · ' . $n . ' photos' : '' ?> <i class="fas fa-arrow-right"></i></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($pb_edit): ?>
                    <button class="pb-item-remove" title="Remove post" style="position:absolute;top:-8px;right:-8px;width:22px;height:22px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:13px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>
                    <?php endif; ?>
                </article>
                <?php endforeach; ?>
                <?php if (!$pb_edit && count($nf_items) > $nf_list_cap + 1): ?>
                <button type="button" class="nf-showmore" aria-expanded="false">Show all news <span>(<?= count($nf_items) ?>)</span> <i class="fas fa-chevron-down" aria-hidden="true"></i></button>
                <?php endif; ?>
            </div>

            <?php if ($pb_edit): ?>
            <button type="button" class="pb-add-item nf-add" title="Add a news post"
                    data-pb-section="<?= (int)$nf_sid ?>" data-pb-type="newsfeed" data-pb-repeater="items"
                    data-pb-defaults='<?= htmlspecialchars(json_encode(['tag' => 'News', 'date' => date('M j, Y'), 'title' => 'New post title', 'body' => 'Write a short update for your members.']), ENT_QUOTES) ?>'>
                <i class="fas fa-plus" aria-hidden="true"></i> Add post
            </button>
            <?php endif; ?>
        </div>

        <?php if (!$pb_edit): ?>
        <dialog class="nf-dialog" id="nfDialog" aria-labelledby="nfDialogTitle">
            <button type="button" class="nf-dialog-close" data-nf-close aria-label="Close"><i class="fas fa-xmark" aria-hidden="true"></i></button>
            <div id="nfDialogGallery"></div>
            <div class="nf-dialog-body">
                <div class="nf-dialog-meta" id="nfDialogMeta"></div>
                <h3 class="nf-dialog-title" id="nfDialogTitle"></h3>
                <p class="nf-dialog-text" id="nfDialogText"></p>
            </div>
        </dialog>
        <script type="application/json" id="nfPosts"><?= json_encode($nf_json, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
        <?php endif; ?>
        <?php pbSectionOverlay($nf_sid); ?>
    </section>
    <script>
    (function () {
        var sec = document.getElementById('news');
        if (!sec) return;
        <?php if ($pb_edit): ?>
        // ── Builder: each post's big photo mirrors the first photo in its strip ──
        function refresh(post) {
            var imgs = Array.prototype.filter.call(post.querySelectorAll('.nf-strip img'), function (im) { return im.getAttribute('src'); });
            var prev = post.querySelector('.nf-preview'), cnt = post.querySelector('.nf-count');
            var want = imgs.length ? imgs[0].getAttribute('src') : '';
            // write only on change: these writes are observed too
            if (prev && prev.getAttribute('src') !== want) prev.setAttribute('src', want);
            if (cnt && (cnt.hidden !== (imgs.length < 2) || cnt.textContent !== String(imgs.length))) {
                cnt.hidden = imgs.length < 2; cnt.innerHTML = '<i class="fas fa-images" aria-hidden="true"></i>' + imgs.length;
            }
        }
        function refreshAll() { sec.querySelectorAll('.nf-post').forEach(refresh); }
        new MutationObserver(refreshAll).observe(sec.querySelector('.nf-feed'), { subtree: true, childList: true, attributes: true, attributeFilter: ['src'] });
        // clicking the big photo replaces the first photo (or adds one)
        sec.addEventListener('click', function (e) {
            var media = e.target.closest('.nf-media'); if (!media) return;
            var post = media.closest('.nf-post'), first = post && post.querySelector('.nf-strip img');
            if (first) first.click(); else { var add = post && post.querySelector('.nf-photo-add'); if (add) add.click(); }
        });
        <?php else: ?>
        // ── Live site ──
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        // One carousel: stacked .nf-slide images + .nf-seg progress buttons. A pause-aware
        // timer advances it (the segment fill is CSS and pauses with it via .is-paused).
        // Pauses on mouse hover, keyboard focus, when off-screen, when the tab is hidden,
        // while the dialog is open, or with the pause button; no autoplay for reduced motion.
        var DUR = 0;   // --nf-dur, read on first use — reading styles mid-parse forced a style recalc
        function carousel(root, opts) {
            var slides = root.querySelectorAll('.nf-slide'), segs = root.querySelectorAll('.nf-seg'), n = slides.length;
            if (n < 2) return null;
            if (!DUR) DUR = parseFloat(getComputedStyle(sec).getPropertyValue('--nf-dur')) || 5200;
            var i = 0, why = {}, counter = root.querySelector('.nf-counter'), pauseBtn = root.querySelector('.nf-pause');
            var auto = opts.auto, dur = opts.dur || DUR, timer = null, left = (opts.delay || 0) + dur, t0 = 0;
            function stop() { if (timer) { clearTimeout(timer); timer = null; } }
            function arm() {   // (re)start the countdown for the current photo unless paused
                stop();
                if (!auto || Object.keys(why).length) return;
                t0 = Date.now(); timer = setTimeout(function () { go(i + 1); }, left);
            }
            if (auto) root.classList.add('nf-auto');
            var painted = false;
            function paint() {
                slides.forEach(function (s, j) {
                    s.classList.toggle('is-active', j === i);
                    if (j === (i + 1) % n) s.loading = 'eager';   // warm up the next photo
                });
                segs.forEach(function (g, j) {
                    g.classList.remove('is-active'); g.classList.toggle('is-done', j < i);
                    g.setAttribute('aria-current', j === i ? 'true' : 'false');
                });
                // restart the fill animation — a forced layout, so not on the first
                // paint, where there's nothing to restart yet
                if (painted) void root.offsetWidth;
                painted = true;
                if (segs[i]) segs[i].classList.add('is-active');
                if (counter) counter.textContent = (i + 1) + ' / ' + n;
                if (opts.onChange) opts.onChange(i);
            }
            function go(k) { i = (k + n) % n; left = dur; paint(); arm(); }
            function pause(reason, on) {
                var was = Object.keys(why).length > 0;
                if (on) why[reason] = 1; else delete why[reason];
                var now = Object.keys(why).length > 0;
                root.classList.toggle('is-paused', now);
                if (now && !was && timer) { left = Math.max(300, left - (Date.now() - t0)); stop(); }   // keep the time left
                else if (!now && was) arm();
            }
            segs.forEach(function (g, j) {
                g.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); go(j); });
            });
            if (pauseBtn) {
                if (!auto) pauseBtn.hidden = true;
                pauseBtn.addEventListener('click', function (e) {
                    e.preventDefault(); e.stopPropagation();
                    var on = !why.user; pause('user', on);
                    pauseBtn.setAttribute('aria-label', on ? 'Play slideshow' : 'Pause slideshow');
                    pauseBtn.innerHTML = '<i class="fas fa-' + (on ? 'play' : 'pause') + '" aria-hidden="true"></i>';
                });
            }
            var host = opts.hoverHost || root;
            // hover pauses for a mouse only (a tap must not leave it paused); focus for keyboard focus only
            host.addEventListener('focusin', function (e) { if (e.target.matches && e.target.matches(':focus-visible')) pause('focus', true); });
            host.addEventListener('focusout', function () { pause('focus', false); });
            if ('IntersectionObserver' in window) {
                new IntersectionObserver(function (es) { pause('offscreen', !es[0].isIntersecting); }, { threshold: 0.35 }).observe(root);
            }
            document.addEventListener('visibilitychange', function () { pause('hidden', document.hidden); });
            paint(); arm();
            return {
                destroy: function () { auto = false; stop(); }, go: go, next: function () { go(i + 1); }, prev: function () { go(i - 1); }, pause: pause };
        }

        var feat = sec.querySelector('.nf-post:first-child .nf-carousel');
        // Started on the first frame, not mid-parse: setting it up here forced a full
        // layout of the half-built page (~0.35 s, ~1.4 s on a phone) before anything showed.
        var featCar = null;
        if (feat) requestAnimationFrame(function () {
            featCar = carousel(feat, { auto: true, hoverHost: feat.closest('.nf-post') });
            // every list post with more than one photo plays its own, slightly
            // offset, so the thumbnails don't all change at the same moment
            sec.querySelectorAll('.nf-post:not(:first-child) .nf-carousel').forEach(function (m, k) {
                carousel(m, { auto: true, dur: 3200, delay: 700 + k * 650 });
            });
        });

        // "Show all news"
        var more = sec.querySelector('.nf-showmore'), feed = sec.querySelector('.nf-feed');
        if (more) more.addEventListener('click', function () {
            var open = feed.classList.toggle('is-collapsed') === false;
            more.setAttribute('aria-expanded', open ? 'true' : 'false');
            more.innerHTML = open ? 'Show less <i class="fas fa-chevron-up" aria-hidden="true"></i>'
                                  : 'Show all news <span>(' + sec.querySelectorAll('.nf-post').length + ')</span> <i class="fas fa-chevron-down" aria-hidden="true"></i>';
        });

        // "Read more": the whole post, with its photos as a gallery
        var dlg = document.getElementById('nfDialog'), data = document.getElementById('nfPosts');
        if (!dlg || !data || typeof dlg.showModal !== 'function') return;
        var posts = JSON.parse(data.textContent || '[]'), gal = document.getElementById('nfDialogGallery');
        function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }
        sec.addEventListener('click', function (e) {
            var b = e.target.closest('[data-nf-open]'); if (!b) return;
            var p = posts[parseInt(b.getAttribute('data-nf-open'), 10)]; if (!p) return;
            var imgs = p.imgs || [], n = imgs.length, h = '';
            if (n) {
                h = '<div class="nf-stage nf-carousel">' + imgs.map(function (src, k) {
                        return '<img class="nf-slide' + (k ? '' : ' is-active') + '" src="' + esc(src) + '" alt="" ' + (k ? 'loading="lazy"' : '') + '>';
                    }).join('');
                if (n > 1) {
                    h += '<div class="nf-progress">' + imgs.map(function (s, k) { return '<button type="button" class="nf-seg" aria-label="Show photo ' + (k + 1) + ' of ' + n + '"><span><i></i></span></button>'; }).join('') + '</div>' +
                         '<button type="button" class="nf-arrow nf-arrow--prev" aria-label="Previous photo"><i class="fas fa-chevron-left" aria-hidden="true"></i></button>' +
                         '<button type="button" class="nf-arrow nf-arrow--next" aria-label="Next photo"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>' +
                         '<div class="nf-ctrl"><span class="nf-counter">1 / ' + n + '</span><button type="button" class="nf-pause" aria-label="Pause slideshow"><i class="fas fa-pause" aria-hidden="true"></i></button></div>';
                }
                h += '</div>';
                if (n > 1) h += '<div class="nf-thumbs">' + imgs.map(function (src, k) { return '<button type="button" class="nf-thumb" aria-label="Photo ' + (k + 1) + '"><img src="' + esc(src) + '" alt="" loading="lazy"></button>'; }).join('') + '</div>';
            }
            gal.innerHTML = h;
            if (dlg._nfCar) dlg._nfCar.destroy();
            var stage = gal.querySelector('.nf-stage'), thumbs = gal.querySelectorAll('.nf-thumb');
            var car = stage ? carousel(stage, { auto: true, onChange: function (k) { thumbs.forEach(function (t, j) { t.classList.toggle('is-active', j === k); }); } }) : null;
            if (car) {
                gal.querySelector('.nf-arrow--prev').addEventListener('click', car.prev);
                gal.querySelector('.nf-arrow--next').addEventListener('click', car.next);
                thumbs.forEach(function (t, j) { t.addEventListener('click', function () { car.go(j); }); });
                var x0 = null;   // swipe on touch screens
                stage.addEventListener('touchstart', function (ev) { x0 = ev.changedTouches[0].clientX; }, { passive: true });
                stage.addEventListener('touchend', function (ev) {
                    if (x0 === null) return; var dx = ev.changedTouches[0].clientX - x0; x0 = null;
                    if (Math.abs(dx) > 40) (dx < 0 ? car.next : car.prev)();
                }, { passive: true });
                dlg._nfCar = car;
            } else dlg._nfCar = null;
            document.getElementById('nfDialogMeta').textContent = p.meta;
            document.getElementById('nfDialogTitle').textContent = p.title;
            document.getElementById('nfDialogText').textContent = p.body;
            if (featCar) featCar.pause('dialog', true);
            dlg.showModal();
        });
        dlg.addEventListener('keydown', function (e) {
            if (!dlg._nfCar) return;
            if (e.key === 'ArrowRight') dlg._nfCar.next(); else if (e.key === 'ArrowLeft') dlg._nfCar.prev();
        });
        dlg.addEventListener('click', function (e) { if (e.target === dlg || e.target.closest('[data-nf-close]')) dlg.close(); });
        dlg.addEventListener('close', function () {
            if (dlg._nfCar) dlg._nfCar.destroy();
            gal.innerHTML = ''; dlg._nfCar = null;
            if (featCar) featCar.pause('dialog', false);
        });
        <?php endif; ?>
    })();
    </script>
    <?php endif; // $nf_items || $pb_edit ?>
    <?php endif; // show_newsfeed ?>

    <!-- ══════════════════════ LOCATION ══════════════════════ -->
    <?php if ($show_location): ?>
    <?php $location_sid = $pb_section_ids['location'] ?? 0; ?>
    <?php
    // the address is plain text with line breaks (older rows saved it the same way)
    $loc_address = pbVal($location_sid, 'address') ?? "2nd Floor, 2358, Brgy. Buenavista I\nGeneral Trias, Cavite 4107";
    ?>
    <section id="location" class="sec"
             style="order:<?= (int)($pb_order['location'] ?? 55) ?>;<?= pbSecCss($location_sid) ?>"
             <?= $pb_edit ? 'data-pb-section-id="'.$location_sid.'" data-pb-section-type="location"' : '' ?><?= pbSecAttr($location_sid) ?>>
        <div class="wrap">
            <div class="location-intro sr">
                <div class="eyebrow"><span class="eyebrow-line"></span><span<?= pbF('location', 'eyebrow') ?>><?= pbT($location_sid, 'eyebrow', 'Find Us') ?></span></div>
                <h2 class="h-display"<?= pbF('location', 'heading', '', 'rich') ?>><?= pbR($location_sid, 'heading', 'OUR <span class="hi">LOCATION</span>') ?></h2>
                <p class="lead"<?= pbF('location', 'lead') ?>><?= pbT($location_sid, 'lead', 'Conveniently located in Buenavista I, General Trias — open 24 hours a day, 7 days a week.') ?></p>
            </div>

            <div class="location-layout">

                <div class="loc-card sr sl">
                    <div class="loc-card-head">
                        <div class="loc-icon-box">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2"
                                stroke-linecap="round" stroke-linejoin="round">
                                <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z" />
                                <circle cx="12" cy="10" r="3" />
                            </svg>
                        </div>
                        <div class="loc-head-text">
                            <h3<?= pbF('location', 'card_title') ?>><?= pbT($location_sid, 'card_title', 'JC FITNESS') ?></h3>
                            <p<?= pbF('location', 'card_sub') ?>><?= pbT($location_sid, 'card_sub', 'General Trias, Cavite') ?></p>
                        </div>
                    </div>
                    <div class="loc-red-bar"></div>

                    <div class="loc-rows">
                        <?php if ($loc_address): ?>
                        <div class="loc-row">
                            <div class="loc-row-icon">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z" />
                                    <circle cx="12" cy="10" r="3" />
                                </svg>
                            </div>
                            <div>
                                <div class="loc-row-label"<?= pbF('location', 'address_label') ?>><?= pbT($location_sid, 'address_label', 'Address') ?></div>
                                <div class="loc-row-value"<?= pbF('location', 'address', '', 'multi') ?>><?= nl2br(htmlspecialchars($loc_address)) ?></div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if ($cms_location_phone): ?>
                        <div class="loc-row">
                            <div class="loc-row-icon">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path
                                        d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07A19.5 19.5 0 0 1 4.69 12 19.79 19.79 0 0 1 1.61 3.52 2 2 0 0 1 3.6 1.32h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L7.91 8.96a16 16 0 0 0 6 6l.96-.96a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7a2 2 0 0 1 1.72 2.01z" />
                                </svg>
                            </div>
                            <div>
                                <div class="loc-row-label"<?= pbF('location', 'phone_label') ?>><?= pbT($location_sid, 'phone_label', 'Phone') ?></div>
                                <div class="loc-row-value"><a href="tel:<?= htmlspecialchars($cms_location_phone_raw) ?>"<?= pbF('location', 'phone') ?>><?= pbT($location_sid, 'phone', '+63 908 748 4409') ?></a></div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if ($cms_location_hours): ?>
                        <div class="loc-row">
                            <div class="loc-row-icon">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="12" r="10" />
                                    <polyline points="12 6 12 12 16 14" />
                                </svg>
                            </div>
                            <div>
                                <div class="loc-row-label"<?= pbF('location', 'hours_label') ?>><?= pbT($location_sid, 'hours_label', 'Hours') ?></div>
                                <div class="loc-row-value"<?= pbF('location', 'hours') ?>><?= pbT($location_sid, 'hours', 'Open 24 Hours · 7 Days a Week') ?></div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="loc-card-foot">
                        <?php
                        // directions_url from builder; fall back to address search or default
                        $directions_href = '';
                        if (!empty($cms_location_directions_url)) {
                            $directions_href = $cms_location_directions_url;   // escaped when loaded
                        } elseif ($loc_address) {
                            $directions_href = 'https://maps.google.com/?q=' . urlencode(str_replace("\n", ' ', $loc_address));
                        } else {
                            $directions_href = 'https://maps.google.com/?q=JC+FITNESS+General+Trias+Cavite';
                        }
                        ?>
                        <a href="<?= $directions_href ?>" target="_blank"
                            rel="noopener" class="btn btn-red">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z" />
                                <circle cx="12" cy="10" r="3" />
                            </svg>
                            <span<?= pbF('location', 'directions_label') ?>><?= pbT($location_sid, 'directions_label', 'Get Directions') ?></span>
                        </a>
                    </div>
                </div>

                <div class="map-wrap sr sr2">
                    <div class="map-tag">📍 JC Fitness</div>
                    <?php
                    $default_embed = 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d965.1!2d120.8938474!3d14.320715!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x33963b405f4df9e5%3A0x8621364811c8c749!2sJC%20FITNESS!5e0!3m2!1sen!2sph!4v1700000000000';
                    $map_embed_src  = (!empty($cms_location_map_url) && strpos($cms_location_map_url, '/maps/embed') !== false)
                        ? $cms_location_map_url   // escaped when loaded
                        : $default_embed;
                    ?>
                    <iframe
                        src="<?= $map_embed_src ?>"
                        width="100%" height="440" style="border:0;" allowfullscreen="" loading="lazy"
                        referrerpolicy="no-referrer-when-downgrade" title="JC Fitness on Google Maps"
                        <?= $pb_edit ? 'data-pb-section="'.($pb_section_ids['location'] ?? 0).'" data-pb-field="map_embed" data-pb-type="location" data-pb-map="true"' : '' ?>>
                    </iframe>
                    <?php if ($pb_edit): ?>
                    <!-- Click overlay — map iframes swallow clicks, this intercepts them -->
                    <div class="pb-map-click-overlay"
                         data-pb-section="<?= $pb_section_ids['location'] ?? 0 ?>"
                         data-pb-field="map_embed"
                         data-pb-type="location"
                         title="Click to edit map URL">
                        <div class="pb-map-edit-hint"><i class="fas fa-map-marker-alt"></i> Click to change map</div>
                    </div>
                    <?php endif; ?>
                </div>

            </div>
        </div>
        <?php pbSectionOverlay($location_sid); ?>
    </section>
    <?php endif; // show_location ?>

    <!-- ══════════════════════ SPACERS ══════════════════════ -->
    <?php foreach ($cms_spacers as $spacer):
        $spacer_sid    = $spacer['section_id'];
        $spacer_height = $spacer['height_px'];
    ?>
    <div class="pb-spacer-block"
         style="order:<?= (int)$spacer['display_order'] ?>;height:<?= $spacer_height ?>px;width:100%;display:block;position:relative;<?= pbSecCss($spacer_sid) ?>"
         <?= $pb_edit ? 'data-pb-section-id="'.$spacer_sid.'" data-pb-section-type="spacer"' : '' ?><?= pbSecAttr($spacer_sid) ?>>
        <?php if ($pb_edit): ?>
        <div class="pb-spacer-body"
             data-pb-section="<?= $spacer_sid ?>"
             data-pb-field="height_px"
             data-pb-type="spacer"
             style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;
                    background:repeating-linear-gradient(45deg,rgba(220,53,69,.04),rgba(220,53,69,.04) 4px,transparent 4px,transparent 14px);
                    border-top:1px dashed rgba(220,53,69,.25);border-bottom:1px dashed rgba(220,53,69,.25);">
            <span class="pb-spacer-hint" style="font-size:.72rem;color:rgba(220,53,69,.5);font-family:sans-serif;pointer-events:none;user-select:none;">
                Spacer — <?= $spacer_height ?>px
            </span>
        </div>
        <!-- Drag handle — pb_edit.js wires mousedown for live resize -->
        <div class="pb-spacer-handle"
             data-pb-section="<?= $spacer_sid ?>"
             data-pb-spacer-handle="true"
             tabindex="0"
             title="↕ Drag to resize"
             style="position:absolute;bottom:0;left:0;right:0;height:18px;
                    background:rgba(220,53,69,.12);border-top:2px solid rgba(220,53,69,.4);
                    display:flex;align-items:center;justify-content:center;
                    cursor:ns-resize;user-select:none;touch-action:none;
                    font-size:.68rem;font-family:sans-serif;color:rgba(220,53,69,.7);
                    letter-spacing:.04em;gap:5px;outline:none;">
            <svg width="12" height="8" viewBox="0 0 12 8" fill="none" xmlns="http://www.w3.org/2000/svg" style="opacity:.6;">
                <line x1="0" y1="1" x2="12" y2="1" stroke="#dc3545" stroke-width="1.5" stroke-linecap="round"/>
                <line x1="0" y1="4" x2="12" y2="4" stroke="#dc3545" stroke-width="1.5" stroke-linecap="round"/>
                <line x1="0" y1="7" x2="12" y2="7" stroke="#dc3545" stroke-width="1.5" stroke-linecap="round"/>
            </svg>
            ↕ drag to resize
        </div>
        <?php endif; ?>
        <?php pbSectionOverlay($spacer_sid); ?>
    </div>
    <?php endforeach; ?>

    <!-- ══════════════════════ FREEFORM BLOCKS (F2: render elements) ══════════════════════ -->
    <?php foreach ($cms_freeform_blocks as $ff):
        $ff_sid    = $ff['section_id'];
        $ff_height = $ff['canvas_height'];
        $ff_els    = $cms_freeform_elements[$ff_sid] ?? [];
    ?>
    <div class="pb-freeform-block pb-ff-host"
         style="order:<?= (int)$ff['display_order'] ?>;width:100%;min-height:<?= (int)$ff_height ?>px;position:relative;display:block;<?= pbSecCss($ff_sid) ?>"
         <?= $pb_edit ? 'data-pb-section-id="'.$ff_sid.'" data-pb-ff-sid="'.$ff_sid.'" data-pb-section-type="freeform" data-pb-canvas-height="'.(int)$ff_height.'"' : '' ?><?= pbSecAttr($ff_sid) ?>>
        <?php if ($pb_edit): ?>
        <div class="pb-freeform-status-badge">Active target</div>
        <?php endif; ?>

        <?php if (!empty($ff_els)): ?>
            <?php pbRenderFfElements($ff_els, $pb_edit); ?>
        <?php elseif ($pb_edit): ?>
        <!-- empty canvas placeholder (edit mode only; live site shows blank space) -->
        <div class="pb-freeform-empty"
             style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;
                    background:repeating-linear-gradient(45deg,rgba(99,102,241,.04),rgba(99,102,241,.04) 4px,transparent 4px,transparent 14px);
                    border-top:1px dashed rgba(99,102,241,.25);border-bottom:1px dashed rgba(99,102,241,.25);">
            <span style="font-size:.74rem;color:rgba(99,102,241,.6);font-family:sans-serif;pointer-events:none;user-select:none;">
                <i class="fas fa-vector-square" style="margin-right:6px;"></i>Freeform canvas — <?= (int)$ff_height ?>px. Add text, images or shapes from Elements, or drag them here.
            </span>
        </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>

    </div><!-- /#pb-sections-flex -->

    <!-- ══════════════════════ INQUIRY ══════════════════════ -->
    <section id="inquiry" class="sec">
        <div class="wrap">
            <div class="inquiry-layout">

                <div class="inquiry-info sr sl">
                    <div class="eyebrow"><span class="eyebrow-line"></span>Get In Touch</div>
                    <h2 class="h-display">
                        START YOUR<br />
                        <span class="hi">JOURNEY</span><br />
                        <span class="ho">TODAY.</span>
                    </h2>
                    <p class="lead">
                        Send us a message and our team will reply with everything you need —
                        including step-by-step instructions on how to register and create your member account.
                    </p>

                    <div class="steps">
                        <div class="step">
                            <div class="step-n">1</div>
                            <div class="step-body"><strong>Submit your inquiry</strong>
                                <p>Fill out the form with your name, email, and message</p>
                            </div>
                        </div>
                        <div class="step">
                            <div class="step-n">2</div>
                            <div class="step-body"><strong>Receive registration guide</strong>
                                <p>We'll send you step-by-step account setup instructions</p>
                            </div>
                        </div>
                        <div class="step">
                            <div class="step-n">3</div>
                            <div class="step-body"><strong>Create your account</strong>
                                <p>Log in to the member portal with your new credentials</p>
                            </div>
                        </div>
                        <div class="step">
                            <div class="step-n">4</div>
                            <div class="step-body"><strong>Start training</strong>
                                <p>Walk through our doors and begin your champion journey</p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="sr sr2">
                    <div class="form-card">
                        <div class="form-head">
                            <h3>Send an Inquiry</h3>
                            <p>We typically respond within 24 hours.</p>
                        </div>
                        <div class="form-body">
                            <div id="inquiryStatus" style="display:none;margin-bottom:1rem;padding:.85rem 1.1rem;border-radius:10px;font-size:.9rem;font-weight:500;"></div>
                            <form id="inquiryForm" onsubmit="submitInquiry(event)" novalidate data-jcc-prime>
                                <div class="f-group" id="grp-name">
                                    <label for="iName">Full Name <span class="req">*</span></label>
                                    <input type="text" id="iName" placeholder="Juan Dela Cruz" required />
                                    <span class="f-error-msg" id="err-name">Please enter your full name.</span>
                                </div>
                                <div class="f-group" id="grp-email">
                                    <label for="iEmail">Email Address <span class="req">*</span></label>
                                    <input type="email" id="iEmail" placeholder="juan@example.com" required />
                                    <span class="f-error-msg" id="err-email">Please enter a valid email address.</span>
                                </div>
                                <div class="f-group" id="grp-phone">
                                    <label for="iPhone">Phone Number <span class="req">*</span></label>
                                    <input type="tel" id="iPhone" placeholder="09XXXXXXXXX" maxlength="11" required />
                                    <span class="f-error-msg" id="err-phone">Please enter a valid 11-digit mobile number (09XXXXXXXXX).</span>
                                </div>
                                <div class="f-group" id="grp-branch">
                                    <label for="iBranch">Branch <span class="req">*</span></label>
                                    <select id="iBranch" required>
                                        <option value="">— Select a branch —</option>
                                        <option value="1">JC Fitness – Main Branch (Dasmariñas)</option>
                                        <option value="2">JC Fitness – Annex (General Trias)</option>
                                    </select>
                                    <span class="f-error-msg" id="err-branch">Please select a branch.</span>
                                </div>
                                <div class="f-group" id="grp-message">
                                    <label for="iMessage">Message <span class="req">*</span></label>
                                    <textarea id="iMessage"
                                        placeholder="Tell us about your fitness goals or any questions you have…"
                                        required></textarea>
                                    <span class="f-error-msg" id="err-message">Please tell us your question or fitness goal.</span>
                                </div>
                                <button type="submit" class="submit-btn" id="submitBtn">Send Inquiry</button>
                                <?php if (!$pb_in_builder) echo jcCaptchaNotice('jcc-note--center'); ?>
                            </form>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </section>

    <!-- ══════════════════════ FOOTER ══════════════════════ -->
    <footer>
        <div class="wrap">
            <div class="footer-top">

                <div class="f-brand">
                    <a href="<?= $pb_slug === 'homepage' ? '#home' : htmlspecialchars($_base . '/index.php') ?>" class="f-logo">
                        <!--
            ▸ Replace src="logo.png" with your actual logo file path.
            ▸ Dark footer background keeps white-text logos visible.
          -->
                        <img src="<?= !empty($__nav['logo_src']) ? htmlspecialchars($__nav['logo_src']) : $_base . '/assets/images/logo2.png' ?>" alt="JC Fitness" class="f-logo-img" width="800" height="387" loading="lazy"
                            onerror="this.style.display='none'; document.getElementById('footer-fallback').style.display='flex';" />
                        <span id="footer-fallback" style="display:none; align-items:center; gap:10px;">
                            <span class="f-emblem">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="white"
                                    stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="1" y="8" width="4" height="8" rx="1" />
                                    <rect x="19" y="8" width="4" height="8" rx="1" />
                                    <rect x="5" y="10" width="2" height="4" rx="0.5" />
                                    <rect x="17" y="10" width="2" height="4" rx="0.5" />
                                    <line x1="7" y1="12" x2="17" y2="12" />
                                </svg>
                            </span>
                            <span class="f-logo-wordmark">JC <em>FITNESS</em></span>
                        </span>
                    </a>
                    <p><?= ($__footer && !empty($__footer['brand_text']))
                            ? htmlspecialchars($__footer['brand_text'])
                            : "A champion's gym for every Filipino. Founded by PBA player Jack Corpuz in General Trias, Cavite." ?>
                    </p>
                    <?php if ($__footer && !empty($__footer['contact_email'])): ?>
                    <p class="f-contact-email"><a href="mailto:<?= htmlspecialchars($__footer['contact_email']) ?>"><?= htmlspecialchars($__footer['contact_email']) ?></a></p>
                    <?php endif; ?>
                </div>

                <?php if ($__footer && !empty($__footer['columns']) && is_array($__footer['columns'])): ?>
                    <?php foreach ($__footer['columns'] as $__col): ?>
                    <div class="f-col">
                        <h4><?= htmlspecialchars($__col['title'] ?? '') ?></h4>
                        <ul>
                            <?php foreach (($__col['links'] ?? []) as $__link):
                                $__href = pbNavHref($__link, $pb_slug);
                            ?>
                            <?php if ($__href === '#' || $__href === ''): ?>
                            <li><span><?= htmlspecialchars($__link['label'] ?? '') ?></span></li>
                            <?php else: ?>
                            <li><a href="<?= htmlspecialchars($__href) ?>"><?= htmlspecialchars($__link['label'] ?? '') ?></a></li>
                            <?php endif; ?>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                <div class="f-col">
                    <h4>Navigate</h4>
                    <ul>
                        <li><a href="#home">Home</a></li>
                        <li><a href="#about">About</a></li>
                        <li><a href="#location">Location</a></li>
                        <li><a href="#inquiry">Inquiry</a></li>
                        <li><a href="login.php">Member Login</a></li>
                    </ul>
                </div>

                <div class="f-col">
                    <h4>Contact</h4>
                    <ul>
                        <li><a href="tel:+639087484409">+63 908 748 4409</a></li>
                        <li><span>2nd Floor, 2358, Brgy. Buenavista I</span></li>
                        <li><span>General Trias, Cavite 4107</span></li>
                        <li><span class="f-open">Open 24 / 7</span></li>
                    </ul>
                </div>
                <?php endif; ?>

            </div>

            <div class="footer-bottom">
                <p><?= ($__footer && !empty($__footer['copyright_text']))
                        ? htmlspecialchars($__footer['copyright_text'])
                        : '© 2024 JC Fitness. All rights reserved. Owned by <span class="red">Jack Corpuz</span>.' ?></p>
                <p>Built for Champions.</p>
            </div>
        </div>
    </footer>

    <!-- ══════════════════════ JAVASCRIPT ══════════════════════ -->
    <script>
        /* ── Navbar scroll shadow ── */
        const navbar = document.getElementById('navbar');
        window.addEventListener('scroll', () => {
            navbar.classList.toggle('scrolled', window.scrollY > 24);
        }, { passive: true });

        /* ── Hamburger / mobile menu ── */
        const hamburger = document.getElementById('hamburger');
        const mobileMenu = document.getElementById('mobileMenu');

        hamburger.addEventListener('click', () => {
            const open = hamburger.classList.toggle('open');
            mobileMenu.classList.toggle('open', open);
            document.body.style.overflow = open ? 'hidden' : '';
        });

        function closeMobile() {
            hamburger.classList.remove('open');
            mobileMenu.classList.remove('open');
            document.body.style.overflow = '';
        }

        /* ── Active nav link tracking ── */
        const navAs = document.querySelectorAll('#desktopNav a');
        const sects = document.querySelectorAll('section[id]');

        sects.forEach(s => {
            new IntersectionObserver((entries) => {
                entries.forEach(e => {
                    if (e.isIntersecting)
                        navAs.forEach(a => a.classList.toggle('active', a.getAttribute('href') === '#' + e.target.id));
                });
            }, { rootMargin: '-40% 0px -55% 0px' }).observe(s);
        });

        /* ── Smooth scroll with nav offset ──
           Delegated, so links added later work too. Unknown names ("#contact")
           fall back to the real section ids — same map as pbSectionAnchor() in PHP. */
        const JC_ANCHOR_ALIASES = {
            top: 'home', 'about-us': 'about', aboutus: 'about',
            contact: 'inquiry', 'contact-us': 'inquiry', contactus: 'inquiry', inquire: 'inquiry', inquiries: 'inquiry',
            'find-us': 'location', map: 'location',
            plans: 'pricing', membership: 'pricing', rates: 'pricing', amenities: 'features',
            gallery: 'showcase', 'the-gym': 'showcase',
            coaches: 'elite-coaches', trainers: 'elite-coaches', results: 'transformations',
            testimonials: 'real-member-stories', reviews: 'real-member-stories', stories: 'real-member-stories',
            updates: 'news', newsfeed: 'news'
        };
        function jcFindSection(hash) {
            let id = '';
            try { id = decodeURIComponent((hash || '').replace(/^#/, '')).trim(); } catch (err) { return null; }
            if (!id) return null;
            const key = id.toLowerCase().replace(/[\s_]+/g, '-');
            return document.getElementById(id) || document.getElementById(key)
                || document.getElementById(JC_ANCHOR_ALIASES[key] || '');
        }
        function jcScrollToSection(target, smooth) {
            // lay out every section first, so the offset below is the real one
            // (sections not shown yet only have their stand-in height)
            document.documentElement.classList.add('cv-off');
            window.scrollTo({
                top: target.getBoundingClientRect().top + window.scrollY - navbar.offsetHeight - 10,
                behavior: smooth ? 'smooth' : 'auto'
            });
        }
        document.addEventListener('click', e => {
            const a = e.target.closest && e.target.closest('a[href^="#"]');
            if (!a) return;
            const target = jcFindSection(a.getAttribute('href'));
            if (!target) return;
            e.preventDefault();
            closeMobile();
            jcScrollToSection(target, true);
        });
        // A menu link to a section that isn't on this page (switched off or archived
        // in the Page Builder) would do nothing when clicked — hide it instead.
        // It shows again by itself once that section is back on the page.
        document.querySelectorAll('#desktopNav a[href^="#"], #mobileMenu a[href^="#"]').forEach(a => {
            const h = a.getAttribute('href');
            if (h.length > 1 && !jcFindSection(h)) {
                (a.closest('li') || a).style.display = 'none';
                console.warn('JC nav: hid "' + a.textContent.trim() + '" — no ' + h + ' section on this page (turned off in the Page Builder?)');
            }
        });
        // Arriving from another page with a hash (index.php#about): land with the nav offset
        if (location.hash) {
            window.addEventListener('load', () => {
                const target = jcFindSection(location.hash);
                if (target) jcScrollToSection(target, false);
            });
        }

        /* ── Scroll reveal ──
           One shared observer, exposed on window so the Page Builder can
           register newly-added cards (repeater "+ Add" items, or a whole
           new section spliced in reload-free) — without this, any .sr
           element created after this script ran was never observed, so it
           stayed at opacity:0 forever until the next full page load. */
        const _srObserver = new IntersectionObserver((entries) => {
            entries.forEach(e => { if (e.isIntersecting) e.target.classList.add('in'); });
        }, { threshold: 0.1 });
        window.pbObserveScrollReveal = function(root) {
            if (!root) return;
            if (root.classList && root.classList.contains('sr')) _srObserver.observe(root);
            if (root.querySelectorAll) root.querySelectorAll('.sr').forEach(el => _srObserver.observe(el));
        };
        window.pbObserveScrollReveal(document);

        /* ── Pricing: "Pay monthly / Pay in full" switch ──
           Groups the plans by name ("Monthly …" vs everything else). Only shown
           when both kinds exist; starts on the group holding "Most Popular". */
        <?php if (!$pb_in_builder): ?>
        (function () {
            const tg = document.querySelector('#pricing .price-toggle');
            const cards = [...document.querySelectorAll('#pricing .pricing-grid .price-card')];
            if (!tg || !cards.length) return;
            const groupOf = c => /^\s*monthly/i.test((c.querySelector('.price-tier-name') || c).textContent) ? 'monthly' : 'full';
            const has = g => cards.some(c => groupOf(c) === g);
            if (!has('monthly') || !has('full')) return;
            const pill = tg.querySelector('.price-toggle-pill'), btns = [...tg.querySelectorAll('button')];
            function show(g) {
                cards.forEach(c => { c.hidden = groupOf(c) !== g; if (!c.hidden) c.classList.add('in'); });
                btns.forEach(b => {
                    const on = b.dataset.group === g;
                    b.setAttribute('aria-selected', on ? 'true' : 'false');
                    if (on) { pill.style.width = b.offsetWidth + 'px'; pill.style.transform = 'translateX(' + b.offsetLeft + 'px)'; }
                });
            }
            btns.forEach(b => b.addEventListener('click', () => show(b.dataset.group)));
            tg.hidden = false;
            const feat = cards.find(c => c.classList.contains('price-card-featured'));
            show(feat ? groupOf(feat) : 'monthly');
            window.addEventListener('resize', () => { const on = btns.find(b => b.getAttribute('aria-selected') === 'true'); if (on) show(on.dataset.group); });
        })();
        <?php endif; ?>

        /* ── Stats band: numbers count up the first time they scroll into view ──
           Visitors only: in the builder the numbers are editable text. */
        <?php if (!$pb_in_builder): ?>
        (function () {
            const nums = document.querySelectorAll('.stats-section .stat-n > span:first-child');
            if (!nums.length || !('IntersectionObserver' in window)) return;
            const io = new IntersectionObserver(entries => {
                entries.forEach(e => {
                    if (!e.isIntersecting) return;
                    io.unobserve(e.target);
                    const el = e.target, raw = el.textContent.trim();
                    const m = raw.match(/^([\d,]*\.?\d+)$/);
                    if (!m) return;                                   // "24/7", "A+" — leave as is
                    const end = parseFloat(raw.replace(/,/g, ''));
                    const dec = (raw.split('.')[1] || '').length, comma = raw.includes(',');
                    const fmt = v => { const s = v.toFixed(dec); return comma ? Number(s).toLocaleString('en-US', { minimumFractionDigits: dec }) : s; };
                    el.style.minWidth = el.offsetWidth + 'px';        // no jiggle while counting
                    el.style.display = 'inline-block';
                    const t0 = performance.now(), dur = 1400;
                    (function tick(t) {
                        const p = Math.min(1, (t - t0) / dur), k = 1 - Math.pow(1 - p, 3);
                        el.textContent = p < 1 ? fmt(end * k) : raw;
                        if (p < 1) requestAnimationFrame(tick);
                    })(t0);
                });
            }, { threshold: 0.5 });
            nums.forEach(n => io.observe(n));
        })();
        <?php endif; ?>

        /* ── Inquiry form: per-field validation helpers ── */
        function setFieldError(grpId, show) {
            const grp = document.getElementById(grpId);
            if (!grp) return;
            if (show) grp.classList.add('has-error');
            else      grp.classList.remove('has-error');
        }

        // Clear error on input/change for instant positive feedback
        ['iName','iEmail','iPhone','iBranch','iMessage'].forEach(id => {
            const el = document.getElementById(id);
            if (!el) return;
            const evt = el.tagName === 'SELECT' ? 'change' : 'input';
            const map = { iName:'grp-name', iEmail:'grp-email', iPhone:'grp-phone', iBranch:'grp-branch', iMessage:'grp-message' };
            el.addEventListener(evt, () => setFieldError(map[id], false));
        });

        /* ── Inquiry form submit ── */
        function submitInquiry(e) {
            e.preventDefault();
            if (document.getElementById('submitBtn').disabled) return;   // already on its way
            const name    = document.getElementById('iName').value.trim();
            const email   = document.getElementById('iEmail').value.trim();
            const phone   = document.getElementById('iPhone').value.trim();
            const branchEl = document.getElementById('iBranch');
            const branch  = branchEl ? branchEl.value : '';
            const message = document.getElementById('iMessage').value.trim();
            const statusEl = document.getElementById('inquiryStatus');

            let hasError = false;

            if (!name) {
                setFieldError('grp-name', true); hasError = true;
            }
            if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                setFieldError('grp-email', true); hasError = true;
            }
            if (!phone || !/^09\d{9}$/.test(phone)) {
                setFieldError('grp-phone', true); hasError = true;
            }
            if (!branch) {
                setFieldError('grp-branch', true); hasError = true;
            }
            if (!message) {
                setFieldError('grp-message', true); hasError = true;
            }

            if (hasError) {
                const firstErr = document.querySelector('.f-group.has-error');
                if (firstErr) firstErr.scrollIntoView({ behavior: 'smooth', block: 'center' });
                shakeCard();
                return;
            }

            const btn = document.getElementById('submitBtn');
            btn.disabled = true;
            btn.textContent = window.JcCaptcha && JcCaptcha.enabled ? 'Verifying…' : 'Sending…';
            statusEl.style.display = 'none';

            const fd = new FormData();
            fd.append('action',    'submit_inquiry');
            fd.append('name',      name);
            fd.append('email',     email);
            fd.append('phone',     phone);
            fd.append('branch_id', branch);
            fd.append('message',   message);

            // Bot check first (the handler at the top of this file checks it): a
            // fresh invisible reCAPTCHA token goes in with the inquiry, then
            // Google's picture puzzle's answer if it asks (assets/js/jc-captcha.js)
            const post = (captcha) => {
                const body = new FormData();
                fd.forEach((v, k) => body.append(k, v));
                for (const k in captcha) body.append(k, captcha[k]);
                btn.textContent = 'Sending…';
                return fetch('index.php', { method: 'POST', body }).then(r => r.json());
            };
            const sent = window.JcCaptcha ? JcCaptcha.send('inquiry', post, () => { btn.textContent = 'Verifying…'; }) : post({});
            sent.then(data => inquiryAnswered(data, e.target, btn, statusEl), err => {
                inquiryFailed(err && err.captcha ? err.message : 'Network error. Please try again or call us directly.', btn, statusEl);
            });
        }

        function inquiryAnswered(data, form, btn, statusEl) {
            if (!data.success) { inquiryFailed(data.message, btn, statusEl); return; }
            btn.disabled = false;
            btn.textContent = 'Send Inquiry';
            statusEl.style.cssText = 'display:block;background:#f0fdf4;color:#15803d;border:1px solid #bbf7d0;padding:.85rem 1.1rem;border-radius:10px;font-size:.9rem;font-weight:500;margin-bottom:1rem;';
            statusEl.textContent = data.message;
            form.reset();
            ['grp-name','grp-email','grp-phone','grp-branch','grp-message'].forEach(id => setFieldError(id, false));
            // Lets Jack (assets/js/chatbot.js) show a confirmation in the
            // chat panel when an inquiry it handed off gets submitted.
            window.dispatchEvent(new CustomEvent('jc:inquirySubmitted', { detail: data }));
        }

        function inquiryFailed(message, btn, statusEl) {
            btn.disabled = false;
            btn.textContent = 'Send Inquiry';
            statusEl.style.cssText = 'display:block;background:#fff1f0;color:#dc3545;border:1px solid #fecdd3;padding:.85rem 1.1rem;border-radius:10px;font-size:.9rem;font-weight:500;margin-bottom:1rem;';
            statusEl.textContent = message;
            shakeCard();
        }

        function shakeCard() {
            const card = document.querySelector('.form-card');
            card.animate([
                { transform: 'translateX(0)' },
                { transform: 'translateX(-8px)' },
                { transform: 'translateX(8px)' },
                { transform: 'translateX(-5px)' },
                { transform: 'translateX(5px)' },
                { transform: 'translateX(0)' }
            ], { duration: 400, easing: 'ease-in-out' });
        }
    </script>

<?php if ($pb_edit): ?>
<!-- ══ PAGE BUILDER EDIT MODE ══ -->
<script>
// Section IDs and block types passed from PHP to pb_edit.js
window.PB_SECTION_IDS  = <?= json_encode($pb_section_ids) ?>;
window.PB_SLUG         = <?= json_encode($pb_slug) ?>;
window.PB_API_URL      = <?= json_encode((defined('BASE_URL') ? rtrim(BASE_URL,'/') : '') . '/project_manager/page_builder_api.php?action=') ?>;
window.PB_PARENT_ORIGIN = <?= json_encode(defined('BASE_URL') ? rtrim(BASE_URL,'/') : '') ?>;

// Sprint 28 — powers the inline insert-drawer (createGap() in pb_edit.js).
// Same source as page_builder.php's PB_BLOCK_META/PB_MULTI_INSTANCE
// (includes/block_meta.php) so the two can't drift apart. Deliberately NOT
// sending pre-computed type counts here — the drawer counts live from
// document.querySelectorAll('[data-pb-section-type]') every time it opens,
// which is already always current (every section wrapper on this page
// carries that attribute) and needs no separate mirror to keep in sync.
window.PB_BLOCK_META     = <?= json_encode($block_meta) ?>;
window.PB_MULTI_INSTANCE = <?= json_encode($pb_multi_instance) ?>;
</script>
<style>
/* Section hover outline — added by pb_edit.js */
[data-pb-section-id]:hover > .pb-section-toolbar { opacity: 1; pointer-events: auto; }
/* Image resize handle (Sprint 3b) — appended as the <img>'s next sibling inside
   its existing positioned wrapper (.img-main / .showcase-item, both already
   position:absolute|relative). Hidden by default; shown on hover of either the
   image itself or the handle, via the ~ sibling combinator below — no JS needed
   to toggle visibility. Hero's bg_image never gets one of these (skipped in JS). */
.pb-resize-handle {
    position: absolute;
    top: 50%;
    right: 6px;
    width: 16px;
    height: 16px;
    transform: translateY(-50%);
    border-radius: 50%;
    background: #dc3545;
    border: 2px solid #fff;
    box-shadow: 0 1px 4px rgba(0,0,0,.4);
    cursor: ew-resize;
    opacity: 0;
    pointer-events: none;
    z-index: 6;
    transition: opacity .12s, transform .12s;
}
[data-pb-image="true"]:hover ~ .pb-resize-handle,
.pb-resize-handle:hover {
    opacity: 1;
    pointer-events: auto;
}
.pb-resize-handle:hover { transform: translateY(-50%) scale(1.15); }
/* Image edit hover cursor */
[data-pb-image="true"] { cursor: pointer !important; }
[data-pb-image="true"]:hover { outline: 2px solid #dc3545; outline-offset: 2px; }
/* Repeater items — show remove button on hover */
[data-pb-index]:hover > .pb-item-remove { display: flex !important; }
/* Icon picker trigger hover */
[data-pb-icon-picker="true"]:hover { outline: 2px dashed rgba(220,53,69,.6); outline-offset: 3px; }
/* Map click overlay */
.pb-map-click-overlay {
    position: absolute; inset: 0; z-index: 5;
    cursor: pointer; background: transparent;
    display: flex; align-items: flex-end; justify-content: center;
    padding-bottom: 12px;
}
.pb-map-edit-hint {
    background: rgba(220,53,69,.9); color: #fff;
    font-size: .78rem; font-weight: 600; padding: 6px 14px;
    border-radius: 20px; pointer-events: none; opacity: 0;
    transition: opacity .15s;
}
.pb-map-click-overlay:hover .pb-map-edit-hint { opacity: 1; }
.map-wrap { position: relative; }
/* Spacer block in edit mode */
.pb-spacer-block { position: relative; }
.pb-spacer-handle {
    position: absolute; bottom: 0; left: 0; right: 0; height: 18px;
    background: rgba(220,53,69,.12);
    border-top: 2px solid rgba(220,53,69,.4);
    display: flex; align-items: center; justify-content: center;
    cursor: ns-resize; user-select: none; touch-action: none;
    font-size: .68rem; font-family: sans-serif; color: rgba(220,53,69,.7);
    letter-spacing: .04em; gap: 5px; outline: none;
    transition: background .15s;
}
.pb-spacer-handle:hover,
.pb-spacer-handle:focus { background: rgba(220,53,69,.25); color: #dc3545; }
.pb-spacer-handle:focus { outline: 2px solid rgba(220,53,69,.6); outline-offset: -2px; }
</style>
<script src="<?= defined('BASE_URL') ? rtrim(BASE_URL,'/') : '' ?>/project_manager/pb_edit.js?v=<?php
    // Cache-buster: index.php lives at the JC ROOT, so the correct relative
    // path is ./project_manager/, not ../project_manager/ (which pointed
    // outside the project → filemtime() returned false → ?v= was empty and
    // never changed → browsers served a stale cached pb_edit.js in the
    // canvas iframe, making new fixes appear to "not work" until random
    // cache revalidation). Falls back to time() so a missing file can
    // never silently disable busting again.
    $pb_js = __DIR__ . '/project_manager/pb_edit.js';
    echo is_file($pb_js) ? filemtime($pb_js) : time();
?>"></script><?php endif; ?>

<?php if ($pb_in_builder): ?>
<script>
// Builder canvas (Draft editor or read-only Published view): links and forms
// stay inert. Following one would load another page inside the builder —
// Login, Register, Member Login — where it can sign the PM out or into another
// account, and the inquiry form would send a real inquiry. In-page anchors
// (#about…) still scroll.
document.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('a[href]') : null;
    if (a && (a.getAttribute('href') || '').charAt(0) !== '#') e.preventDefault();
}, true);
document.addEventListener('submit', function (e) { e.preventDefault(); e.stopPropagation(); }, true);
</script>
<?php endif; ?>

<?php if ($pb_view_live): ?>
<div class="pb-live-badge" role="status"><i class="fas fa-eye" aria-hidden="true"></i>Published version · read-only</div>
<style>
.pb-live-badge {
    position: fixed; left: 50%; bottom: 18px; transform: translateX(-50%); z-index: 2147483000;
    display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: 999px;
    background: rgba(17,24,39,.88); color: #fff; font: 600 12px/1.2 Inter, system-ui, sans-serif;
    box-shadow: 0 6px 20px rgba(0,0,0,.25); pointer-events: none;
}
</style>
<?php endif; ?>

<?php if (!$pb_in_builder): // visitor pages only — never inside the builder canvas ?>
<script>
// Bound to 'pageshow' and re-checked LIVE against the server every time,
// rather than trusting a value baked into this page's HTML at render time.
// Two reasons a baked-in value isn't enough on its own:
//   1. Browsers restore this page from back/forward cache (bfcache) on
//      Back/Forward navigation without re-running inline scripts at all —
//      'pageshow' (unlike a plain inline <script>) fires on both a fresh
//      load AND a bfcache restore (event.persisted === true).
//   2. Even with 'pageshow' firing, a bfcache-restored page is still
//      showing whatever HTML was baked in at the ORIGINAL fetch — if the
//      session was destroyed since then, that snapshot doesn't know it.
// So instead of reading a PHP variable, this asks the server "is a staff
// session active right now?" fresh each time, and reuses the exact same
// confirm-then-logout flow either way.
window.addEventListener('pageshow', function () {
    fetch('includes/session_status.php', { cache: 'no-store', credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.active) return;
            var roleLabel = data.role === 'brand_ambassador' ? 'Club Admin'
                          : data.role.replace(/_/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); });
            if (window.confirm("You're still logged in as " + roleLabel + ". Log out now?")) {
                window.location.href = 'logout.php';
            }
        })
        .catch(function () { /* status check failed — don't block the page over it */ });
});
</script>
<?php endif; ?>

<?php if (!$pb_in_builder): ?>
<?php require_once __DIR__ . '/includes/jack_widget.php'; ?>
<?php endif; ?>

</body>

</html>