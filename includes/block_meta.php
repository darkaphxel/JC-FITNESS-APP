<?php
// /includes/block_meta.php
// ============================================================
// Sprint 28 — single source of truth for page-block type metadata.
//
// Previously this lived only inside page_builder.php, which meant
// index.php (the file that actually renders inside the builder's iframe)
// had no way to know a block's icon/label, or which types allow more than
// one instance per page. That blocked building any add-block UI that lives
// inside the iframe itself (e.g. the inline insert-drawer) — it could only
// exist in the parent frame, which is why the old floating insert-picker
// modal was a parent-frame overlay computing pixel coordinates instead of
// a normal part of the page layout.
//
// Require this from both page_builder.php and index.php so they can never
// drift out of sync with each other.
// ============================================================

$block_meta = [
    'hero'       => ['icon' => 'fa-image',          'label' => 'Hero'],
    'stats'      => ['icon' => 'fa-chart-bar',      'label' => 'Stats Row'],
    'text_image' => ['icon' => 'fa-align-left',     'label' => 'Text + Image'],
    'quote'      => ['icon' => 'fa-quote-right',    'label' => 'Quote'],
    'features'   => ['icon' => 'fa-th-large',       'label' => 'Feature Cards'],
    'gallery'    => ['icon' => 'fa-images',         'label' => 'Gallery'],
    'pricing'    => ['icon' => 'fa-tags',           'label' => 'Pricing Table'],
    'location'   => ['icon' => 'fa-map-marker-alt', 'label' => 'Location'],
    'spacer'     => ['icon' => 'fa-minus',          'label' => 'Spacer'],
    'freeform'   => ['icon' => 'fa-vector-square',  'label' => 'Freeform'],
    // RS-6 — automatic block: features the top trainer by weighted
    // composite score with PM-approved testimonials. Content resolves
    // live at render from trainer_ratings + homepage_testimonials;
    // block_data stores display options only (heading, max_testimonials).
    'top_trainer' => ['icon' => 'fa-user-graduate', 'label' => 'Elite Coaches'],
    // RS-7/8 — automatic blocks (marketing):
    // gym_testimonials: single-card premium carousel of PM-approved member
    //   feedback — both gym-wide and trainer-specific quotes (unified here
    //   as of the homepage marketing redesign; previously gym-only).
    // transformations: before/after gallery of real member results —
    //   photos from the media library, published per-item by the PM.
    'gym_testimonials' => ['icon' => 'fa-comment-dots', 'label' => 'Real Member Stories'],
    'transformations'  => ['icon' => 'fa-bolt',         'label' => 'Transformations'],
    // newsfeed: news posts edited on the canvas — block_data holds heading,
    //   subtitle and items [{photos: [{src}], tag, date, title, body}]; the first
    //   post is featured and plays its photos as a slideshow. A new section
    //   starts with starter posts (index.php $cms_nf_items).
    'newsfeed'         => ['icon' => 'fa-newspaper',    'label' => 'News & Updates'],
    // gym_pulse (operational satisfaction/sentiment/participation stats)
    // was retired from the public homepage in the marketing redesign — those
    // numbers belong in the PM dashboard, not in front of prospective members.
    // Intentionally removed from this picker so it can't be re-added; the
    // page_builder.php sidebar list falls back to a generic icon/label for
    // any already-placed section of this type (see page_builder.php's
    // `$block_meta[$type] ?? [...]` fallback), so no existing data breaks.
];

// Block types allowed more than once per page — everything else is a
// singleton (one Hero, one Gallery, etc).
$pb_multi_instance = ['spacer', 'stats', 'freeform'];

/**
 * Count active sections per block_type from a $pb_sections-shaped array
 * (each row needs 'block_type' and 'is_active'). Used by both
 * page_builder.php (sidebar / live JS mirror) and index.php (inline
 * insert-drawer's disabled-state at initial render).
 */
function pbComputeTypeCounts(array $pb_sections): array {
    $counts = [];
    foreach ($pb_sections as $s) {
        if (!empty($s['is_active'])) {
            $bt = $s['block_type'];
            $counts[$bt] = ($counts[$bt] ?? 0) + 1;
        }
    }
    return $counts;
}