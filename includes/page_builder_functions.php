<?php
// /includes/page_builder_functions.php
// Helper functions for the Homepage Page Builder.
// All DB writes use logCmsAction() — defined below.
//
// CMS CLEANUP (post-Sprint 29): logCmsAction() used to live in
// includes/cms_functions.php. When the legacy cms.php module was removed
// from the project manager (superseded by the page builder), this function
// was the only thing in cms_functions.php still being called — by this file
// (11 call sites) and page_builder_api.php (2 call sites) — so it moved
// here and cms_functions.php was deleted. Do NOT re-add a require for
// cms_functions.php anywhere.
//
// CMS-4: pbSanitizeRichHtml()/pbSafeUrlScheme() (html_sanitizer.php) are
// required here rather than by every caller, since savePageSection() below
// is the single choke point where richtext block_data gets sanitized
// before storage, and saveSiteSection() (CMS-3) needs pbSafeUrlScheme()
// for nav/footer link URLs.
require_once __DIR__ . '/html_sanitizer.php';

// ══════════════════════════════════════════════════════════════
//  AUDIT TRAIL
// ══════════════════════════════════════════════════════════════

if (!function_exists('logCmsAction')) {
    /**
     * Write an entry to audit_logs for any page-builder action.
     * (Moved verbatim from the retired includes/cms_functions.php.)
     *
     * NOTE: table_name is logged as 'cms_content' for historical continuity —
     * the PM audit trail (reports.php / audit_trail.php) filters on this
     * value, so changing it would orphan the existing log history.
     *
     * @param string $action     'INSERT' | 'UPDATE' | 'DELETE' | 'PUBLISH' |
     *                           'REORDER' | 'RESTORE' | 'TOGGLE' |
     *                           'PB_UPLOAD_MEDIA' | 'PB_DELETE_MEDIA'
     * @param int    $record_id  section_id / element_id / media_id per action
     * @param int    $user_id    Session user performing the action
     * @param array  $data       Optional payload stored as JSON in new_data
     */
    function logCmsAction(string $action, int $record_id, int $user_id, array $data = []): void {
        $db = Database::getInstance();
        try {
            $db->query(
                "INSERT INTO audit_logs
                     (user_id, action, table_name, record_id, new_data, ip_address, user_agent)
                 VALUES
                     (:uid, :action, 'cms_content', :rid, :data, :ip, :ua)"
            )->bind(':uid',    $user_id)
             ->bind(':action', $action)
             ->bind(':rid',    $record_id)
             ->bind(':data',   json_encode($data))
             ->bind(':ip',     $_SERVER['REMOTE_ADDR']     ?? '')
             ->bind(':ua',     $_SERVER['HTTP_USER_AGENT'] ?? '')
             ->execute();
        } catch (Exception $e) {
            // Never let audit logging crash the main request
            error_log("logCmsAction error: " . $e->getMessage());
        }
    }
}

// ══════════════════════════════════════════════════════════════
//  READ HELPERS
// ══════════════════════════════════════════════════════════════

/**
 * Return published sections for a given page slug, ordered for rendering.
 * Used by index.php to render the LIVE public site.
 * Only returns rows where is_active=1 AND is_published=1.
 */
function getPageSections(string $slug = 'homepage'): array {
    $db = Database::getInstance();
    try {
        return $db->query(
            "SELECT * FROM page_sections
             WHERE page_slug = :slug AND is_active = 1 AND is_published = 1 AND is_deleted = 0
             ORDER BY display_order ASC, section_id ASC"
        )->bind(':slug', $slug)->resultSet();
    } catch (Exception $e) {
        error_log("getPageSections error: " . $e->getMessage());
        return [];
    }
}

/**
 * Return DRAFT sections for preview — is_active=1 regardless of is_published.
 * Used by index.php?pb_preview=1 to render the draft state for the PM.
 */
function getDraftPageSections(string $slug = 'homepage'): array {
    $db = Database::getInstance();
    try {
        return $db->query(
            "SELECT * FROM page_sections
             WHERE page_slug = :slug AND is_active = 1 AND is_deleted = 0
             ORDER BY display_order ASC, section_id ASC"
        )->bind(':slug', $slug)->resultSet();
    } catch (Exception $e) {
        error_log("getDraftPageSections error: " . $e->getMessage());
        return [];
    }
}

/**
 * Return ALL sections for a slug (including inactive) — for the builder canvas.
 * Joins users twice to show creator / updater names.
 */
function getAllPageSections(string $slug = 'homepage'): array {
    $db = Database::getInstance();
    try {
        return $db->query(
            "SELECT s.*,
                    CONCAT(u.first_name,' ',u.last_name)                             AS created_by_name,
                    CONCAT(COALESCE(u2.first_name,''),' ',COALESCE(u2.last_name,'')) AS updated_by_name
             FROM page_sections s
             LEFT JOIN users u  ON s.created_by = u.user_id
             LEFT JOIN users u2 ON s.updated_by = u2.user_id
             WHERE s.page_slug = :slug AND s.is_deleted = 0
             ORDER BY s.display_order ASC, s.section_id ASC"
        )->bind(':slug', $slug)->resultSet();
    } catch (Exception $e) {
        error_log("getAllPageSections error: " . $e->getMessage());
        return [];
    }
}

/**
 * F2 — Load active freeform child elements for one or more freeform blocks.
 * Returns a map: [ section_id => [ element_row, ... ] ], each ordered by
 * z_index then element_id. Used by index.php to render freeform contents.
 * section_ids come from our own page_sections rows (never user input), so
 * they are cast to int and inlined into IN() — injection-safe.
 */
function getFreeformElements(array $section_ids): array {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $section_ids),
        function ($v) { return $v > 0; }
    )));
    if (empty($ids)) return [];

    $in = implode(',', $ids); // all ints — injection-safe
    $db = Database::getInstance();
    try {
        $rows = $db->query(
            "SELECT * FROM page_freeform_elements
             WHERE section_id IN ($in) AND is_active = 1
             ORDER BY section_id ASC, z_index ASC, element_id ASC"
        )->resultSet();
    } catch (Exception $e) {
        error_log("getFreeformElements error: " . $e->getMessage());
        return [];
    }

    $map = [];
    foreach ($rows as $r) {
        $map[(int)$r['section_id']][] = $r;
    }
    return $map;
}

// ══════════════════════════════════════════════════════════════
//  WRITE HELPERS
// ══════════════════════════════════════════════════════════════

/**
 * Save (INSERT or UPDATE) a page section as a DRAFT.
 * Saves with is_published = 0. Call publishPageSections() to go live.
 *
 * $data['section_id'] > 0  → UPDATE
 * $data['section_id'] == 0 → INSERT
 *
 * @return int  The section_id (new or existing)
 * @throws Exception  Re-thrown so the AJAX handler can surface the message
 */
function savePageSection(array $data, int $user_id): int {
    $db = Database::getInstance();

    // CMS-4 — allow-list richtext fields before they're ever written to
    // block_data. This is the only sanitization choke point: index.php
    // echoes hero.subtext/text_image.body raw by design (they carry
    // formatting), so whatever lands in the DB here is what goes live.
    if (is_array($data['block_data'])) {
        $data['block_data'] = pbSanitizeBlockData($data['block_type'] ?? '', $data['block_data']);
    }

    $json = is_array($data['block_data'])
        ? json_encode($data['block_data'], JSON_UNESCAPED_UNICODE)
        : $data['block_data'];

    try {
        if (!empty($data['section_id'])) {
            // An edit only changes content. Whether the section is on the page
            // (is_active: archive / restore) or deleted is owned by
            // archivePageSections() / restoreArchivedSections() / deletePageSection(),
            // and its position by reorderPageSections(). A late autosave (debounced
            // edit, image picker, undo) arriving after an archive or delete used to
            // rewrite is_active = 1 here, silently un-archiving the section or
            // reviving a deleted one as a ghost (active AND deleted). Saves for a
            // deleted section are dropped.
            $cur = $db->query(
                "SELECT is_deleted FROM page_sections WHERE section_id = :id AND page_slug = :slug"
            )->bind(':id', (int)$data['section_id'])->bind(':slug', $data['page_slug'] ?? 'homepage')->single();
            if (!$cur || (int)$cur['is_deleted'] === 1) return (int)$data['section_id'];

            // CMS-2 — snapshot the pre-update row before it's overwritten.
            pbSnapshotSectionVersion((int)$data['section_id'], $user_id);

            // display_order only when a caller sets it on purpose (version revert);
            // the canvas sends a placeholder 999 that would drop the section to the bottom.
            $setOrder = isset($data['display_order']);

            // ── UPDATE (keeps is_published unchanged — must re-publish to go live) ──
            $q = $db->query(
                "UPDATE page_sections
                 SET block_data    = :data,
                     " . ($setOrder ? "display_order = :ord," : "") . "
                     is_published  = 0,
                     updated_by    = :uid
                 WHERE section_id  = :id AND page_slug = :slug AND is_deleted = 0"
            )->bind(':data',   $json)
             ->bind(':uid',    $user_id)
             ->bind(':id',     (int)$data['section_id'])
             ->bind(':slug',   $data['page_slug'] ?? 'homepage');
            if ($setOrder) $q->bind(':ord', (int)$data['display_order']);
            $q->execute();

            logCmsAction('UPDATE', (int)$data['section_id'], $user_id,
                ['table' => 'page_sections', 'block_type' => $data['block_type'] ?? '', 'state' => 'draft']);
            return (int)$data['section_id'];

        } else {
            // ── INSERT as draft ──────────────────────────────────────────────────
            $db->query(
                "INSERT INTO page_sections
                     (page_slug, block_type, block_data, display_order, is_active, is_published, created_by)
                 VALUES
                     (:slug, :type, :data, :ord, :active, 0, :uid)"
            )->bind(':slug',   $data['page_slug']  ?? 'homepage')
             ->bind(':type',   $data['block_type'])
             ->bind(':data',   $json)
             ->bind(':ord',    (int)($data['display_order'] ?? 999))
             ->bind(':active', (int)($data['is_active']     ?? 1))
             ->bind(':uid',    $user_id)
             ->execute();

            $id = (int)$db->lastInsertId();
            logCmsAction('INSERT', $id, $user_id,
                ['table' => 'page_sections', 'block_type' => $data['block_type'], 'state' => 'draft']);
            return $id;
        }
    } catch (Exception $e) {
        error_log("savePageSection error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * Fetch the current row for a singleton block type (e.g. 'pricing') on a page,
 * regardless of publish state. Singleton block types only ever have one row,
 * so unlike getPageSections()/getDraftPageSections() this returns that one
 * row directly instead of a filtered list.
 *
 * Used by payments.php to read the pricing block's current tiers before
 * syncing a Payment Plan change into it.
 *
 * @return array|null  The row, or null if this block type has no row yet.
 */
function getSingletonSection(string $slug, string $block_type): ?array {
    $db = Database::getInstance();
    try {
        $row = $db->query(
            "SELECT * FROM page_sections
             WHERE page_slug = :slug AND block_type = :type AND is_deleted = 0
             ORDER BY display_order ASC, section_id ASC
             LIMIT 1"
        )->bind(':slug', $slug)->bind(':type', $block_type)->single();
        return $row ?: null;
    } catch (Exception $e) {
        error_log("getSingletonSection error: " . $e->getMessage());
        return null;
    }
}

/**
 * Save a section's block_data AND publish it immediately — scoped to just
 * this one section_id. Unlike savePageSection() + publishPageSections(),
 * this never sets is_published on any other row, so it can't push out
 * unrelated unpublished edits sitting elsewhere in the builder.
 *
 * $data['section_id'] > 0  → UPDATE that row
 * $data['section_id'] == 0 → INSERT a new row
 *
 * @return int  The section_id (new or existing)
 * @throws Exception  Re-thrown so the caller can decide how to handle it
 */
function saveAndPublishSingleSection(array $data, int $user_id): int {
    $db = Database::getInstance();

    $json = is_array($data['block_data'])
        ? json_encode($data['block_data'], JSON_UNESCAPED_UNICODE)
        : $data['block_data'];

    try {
        if (!empty($data['section_id'])) {
            $db->query(
                "UPDATE page_sections
                 SET block_data    = :data,
                     display_order = :ord,
                     is_active     = :active,
                     is_published  = 1,
                     updated_by    = :uid
                 WHERE section_id  = :id AND page_slug = :slug"
            )->bind(':data',   $json)
             ->bind(':ord',    (int)($data['display_order'] ?? 0))
             ->bind(':active', (int)($data['is_active']     ?? 1))
             ->bind(':uid',    $user_id)
             ->bind(':id',     (int)$data['section_id'])
             ->bind(':slug',   $data['page_slug'] ?? 'homepage')
             ->execute();

            logCmsAction('UPDATE', (int)$data['section_id'], $user_id,
                ['table' => 'page_sections', 'block_type' => $data['block_type'] ?? '', 'state' => 'published', 'source' => 'payment_sync']);
            return (int)$data['section_id'];

        } else {
            $db->query(
                "INSERT INTO page_sections
                     (page_slug, block_type, block_data, display_order, is_active, is_published, created_by)
                 VALUES
                     (:slug, :type, :data, :ord, :active, 1, :uid)"
            )->bind(':slug',   $data['page_slug']  ?? 'homepage')
             ->bind(':type',   $data['block_type'])
             ->bind(':data',   $json)
             ->bind(':ord',    (int)($data['display_order'] ?? 999))
             ->bind(':active', (int)($data['is_active']     ?? 1))
             ->bind(':uid',    $user_id)
             ->execute();

            $id = (int)$db->lastInsertId();
            logCmsAction('INSERT', $id, $user_id,
                ['table' => 'page_sections', 'block_type' => $data['block_type'], 'state' => 'published', 'source' => 'payment_sync']);
            return $id;
        }
    } catch (Exception $e) {
        error_log("saveAndPublishSingleSection error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * PUBLISH — set is_published = 1 for all active sections of a slug.
 * This is the ONLY function that makes changes visible on the live site.
 * Called by the Publish button AJAX action in page_builder_tab.php.
 *
 * @throws Exception  Re-thrown so the AJAX handler can surface the message
 */
function publishPageSections(string $slug, int $user_id): int {
    $db = Database::getInstance();
    try {
        $db->query(
            "UPDATE page_sections
             SET is_published = 1, updated_by = :uid
             WHERE page_slug = :slug AND is_active = 1 AND is_deleted = 0"
        )->bind(':uid',  $user_id)
         ->bind(':slug', $slug)
         ->execute();

        // Count how many were published
        $count = (int)($db->query(
            "SELECT COUNT(*) AS cnt FROM page_sections
             WHERE page_slug = :slug AND is_active = 1 AND is_published = 1"
        )->bind(':slug', $slug)->single()['cnt'] ?? 0);

        logCmsAction('PUBLISH', 0, $user_id,
            ['table' => 'page_sections', 'page_slug' => $slug, 'published_count' => $count]);

        return $count;
    } catch (Exception $e) {
        error_log("publishPageSections error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * Batch-update display_order for a list of section_ids.
 * Called after every drag-drop reorder in the builder.
 * Does NOT reset is_published — reorder is a visual change that
 * takes effect on next Publish click.
 *
 * @param array $ordered  [ [section_id => int, display_order => int], ... ]
 */
function reorderPageSections(array $ordered, string $slug, int $user_id): void {
    $db  = Database::getInstance();
    $pdo = $db->getConnection();
    try {
        $stmt = $pdo->prepare(
            "UPDATE page_sections
             SET display_order = :ord, updated_by = :uid, is_published = 0
             WHERE section_id = :id AND page_slug = :slug"
        );
        foreach ($ordered as $row) {
            $stmt->execute([
                ':ord'  => (int)$row['display_order'],
                ':uid'  => $user_id,
                ':id'   => (int)$row['section_id'],
                ':slug' => $slug,
            ]);
        }
        logCmsAction('REORDER', 0, $user_id,
            ['page_slug' => $slug, 'count' => count($ordered), 'state' => 'draft']);
    } catch (Exception $e) {
        error_log("reorderPageSections error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * Soft-delete a section. Sets is_deleted = 1 (distinct from a HIDE, which
 * only sets is_active = 0). is_active/is_published are also cleared so the
 * section leaves the live site and the canvas immediately. The is_deleted
 * flag is what getAllPageSections() filters on, so a deleted section no
 * longer reappears in the sidebar overview after a reload.
 */
function deletePageSection(int $section_id, int $user_id): void {
    $db = Database::getInstance();
    try {
        $db->query(
            "UPDATE page_sections
             SET is_deleted = 1, is_active = 0, is_published = 0, updated_by = :uid
             WHERE section_id = :id"
        )->bind(':uid', $user_id)->bind(':id', $section_id)->execute();
        logCmsAction('DELETE', $section_id, $user_id, ['table' => 'page_sections']);
    } catch (Exception $e) {
        error_log("deletePageSection error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * Sprint 27 — reverse a soft-delete. Deletes never actually remove the row
 * (see deletePageSection above), so undoing one is just flipping the same
 * three flags back. Restoring republishes immediately — it undoes a delete
 * the PM just made (canvas undo), so the section returns exactly as it was.
 * Returns the block_type so the caller can restore sidebar/panel state
 * without a second round trip.
 */
function restorePageSection(int $section_id, int $user_id): string {
    $db = Database::getInstance();
    try {
        $row = $db->query(
            "SELECT block_type FROM page_sections WHERE section_id = :id"
        )->bind(':id', $section_id)->single();
        if (!$row) throw new Exception('Section not found.');

        $db->query(
            "UPDATE page_sections
             SET is_deleted = 0, is_active = 1, is_published = 1, updated_by = :uid
             WHERE section_id = :id"
        )->bind(':uid', $user_id)->bind(':id', $section_id)->execute();
        logCmsAction('RESTORE', $section_id, $user_id, ['table' => 'page_sections']);

        return (string)$row['block_type'];
    } catch (Exception $e) {
        error_log("restorePageSection error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * A section's status in the builder's Sections panel:
 * 'archived' — off the page and the live site, kept in the Archived view;
 * 'draft'    — on the page, with changes that aren't published yet;
 * 'live'     — on the live site as shown.
 */
function pbSectionState(array $section): string {
    if (empty($section['is_active'])) return 'archived';
    return empty($section['is_published']) ? 'draft' : 'live';
}

/**
 * Block types index.php draws inside another section's layout (the Quote is
 * part of the Text + Image section), so they only show while that section is
 * on the page.
 */
const PB_NESTED_BLOCKS = ['quote' => 'text_image'];

/**
 * The Sections panel's rows for a page, in page order: id, block type and
 * status. A nested block whose section is archived also gets 'hidden_by'
 * (that section's block type), so the panel can say it isn't shown.
 * Used for the panel's first render and by the section_states re-sync.
 */
function pbSectionPanelRows(array $sections): array {
    $onPage = [];
    foreach ($sections as $s) {
        if (!empty($s['is_active'])) $onPage[$s['block_type']] = true;
    }
    $rows = [];
    foreach ($sections as $s) {
        $row = ['id' => (int)$s['section_id'], 'type' => $s['block_type'], 'state' => pbSectionState($s)];
        $container = PB_NESTED_BLOCKS[$s['block_type']] ?? null;
        if ($container && $row['state'] !== 'archived' && empty($onPage[$container])) $row['hidden_by'] = $container;
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Archive sections: they leave the live site and the canvas immediately but
 * stay in the builder (Sections panel → Archived), unlike deletePageSection().
 * Only sections on $slug that are on the page (not deleted or already
 * archived) are touched. Returns the section_ids actually archived.
 */
function archivePageSections(array $ids, string $slug, int $user_id): array {
    $db = Database::getInstance();
    try {
        $done = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $db->query(
                "UPDATE page_sections SET is_active = 0, is_published = 0, updated_by = :uid
                 WHERE section_id = :id AND page_slug = :slug AND is_deleted = 0 AND is_active = 1"
            )->bind(':uid', $user_id)->bind(':id', $id)->bind(':slug', $slug)->execute();
            if ($db->rowCount() > 0) {
                $done[] = $id;
                logCmsAction('ARCHIVE', $id, $user_id, ['table' => 'page_sections', 'page_slug' => $slug]);
            }
        }
        return $done;
    } catch (Exception $e) {
        error_log("archivePageSections error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * Restore archived sections to the page as drafts: back on the canvas, and
 * live again with the next Publish. A one-per-page block type (anything not
 * in $multi_instance) is skipped while another section of that type is
 * already on the page.
 * Returns ['restored' => section_ids, 'skipped' => [['section_id', 'block_type'], ...]].
 */
function restoreArchivedSections(array $ids, string $slug, array $multi_instance, int $user_id): array {
    $db = Database::getInstance();
    try {
        $restored = [];
        $skipped  = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $row = $db->query(
                "SELECT block_type FROM page_sections
                 WHERE section_id = :id AND page_slug = :slug AND is_deleted = 0 AND is_active = 0"
            )->bind(':id', $id)->bind(':slug', $slug)->single();
            if (!$row) continue;

            if (!in_array($row['block_type'], $multi_instance, true)) {
                $onPage = $db->query(
                    "SELECT COUNT(*) AS n FROM page_sections
                     WHERE page_slug = :slug AND block_type = :bt AND is_active = 1 AND is_deleted = 0"
                )->bind(':slug', $slug)->bind(':bt', $row['block_type'])->single();
                if ((int)($onPage['n'] ?? 0) > 0) {
                    $skipped[] = ['section_id' => $id, 'block_type' => $row['block_type']];
                    continue;
                }
            }

            $db->query(
                "UPDATE page_sections SET is_active = 1, is_published = 0, updated_by = :uid
                 WHERE section_id = :id"
            )->bind(':uid', $user_id)->bind(':id', $id)->execute();
            $restored[] = $id;
            logCmsAction('RESTORE', $id, $user_id, ['table' => 'page_sections', 'page_slug' => $slug, 'from' => 'archived']);
        }
        return ['restored' => $restored, 'skipped' => $skipped];
    } catch (Exception $e) {
        error_log("restoreArchivedSections error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * Check whether there are any unpublished (draft) changes for a slug.
 * Returns true if at least one active section has is_published = 0.
 */
function hasDraftChanges(string $slug = 'homepage'): bool {
    $db = Database::getInstance();
    try {
        $row = $db->query(
            "SELECT COUNT(*) AS cnt FROM page_sections
             WHERE page_slug = :slug AND is_active = 1 AND is_published = 0 AND is_deleted = 0"
        )->bind(':slug', $slug)->single();
        return (int)($row['cnt'] ?? 0) > 0;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Decode block_data JSON safely.
 * Always returns an array — never false/null.
 */
function blockData(array $section): array {
    if (is_array($section['block_data'])) return $section['block_data'];
    $decoded = json_decode($section['block_data'] ?? '{}', true);
    return is_array($decoded) ? $decoded : [];
}
// ══════════════════════════════════════════════════════════════
//  FREEFORM ELEMENT WRITE HELPERS (F3a — add only)
// ══════════════════════════════════════════════════════════════

/**
 * Mark a section as draft (is_published = 0) without touching block_data.
 * Used after a freeform element is added so the existing Publish flow +
 * "Unpublished changes" badge pick up the change. No element-level publish
 * column is needed — the block-level flag gates element visibility on live.
 */
function markSectionUnpublished(int $section_id, int $user_id): void {
    $db = Database::getInstance();
    try {
        $db->query(
            "UPDATE page_sections SET is_published = 0, updated_by = :uid
             WHERE section_id = :id"
        )->bind(':uid', $user_id)->bind(':id', $section_id)->execute();
    } catch (Exception $e) {
        error_log("markSectionUnpublished error: " . $e->getMessage());
    }
}

/**
 * Verify a section exists, is active, not deleted, and is a freeform block.
 * Guards the add endpoint so elements can't attach to the wrong block.
 */
function isFreeformBlock(int $section_id): bool {
    $db = Database::getInstance();
    try {
        $row = $db->query(
            "SELECT block_type, is_active, is_deleted
             FROM page_sections WHERE section_id = :id"
        )->bind(':id', $section_id)->single();
        return $row
            && $row['block_type'] === 'freeform'
            && (int)$row['is_active'] === 1
            && (int)($row['is_deleted'] ?? 0) === 0;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Elements (text, images, shapes, frames) can be placed on any section that's
 * on its page: a Freeform block is all elements, a pre-made section shows
 * them on a layer over its content (index.php pbSectionOverlay()).
 */
function isElementHostSection(int $section_id): bool {
    $db = Database::getInstance();
    try {
        $row = $db->query(
            "SELECT is_active, is_deleted FROM page_sections WHERE section_id = :id"
        )->bind(':id', $section_id)->single();
        return $row && (int)$row['is_active'] === 1 && (int)($row['is_deleted'] ?? 0) === 0;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * F3a — Add a freeform child element (is_active = 1). New elements default to
 * the top of the z-stack and the bottom of the mobile stack. Marks the parent
 * block draft so it must be re-published to go live. Returns new element_id.
 *
 * NOTE: does NOT reference an element-level is_published column, so it works
 * whether or not that column exists in the database.
 * @throws Exception
 */
function addFreeformElement(int $section_id, array $data, int $user_id): int {
    $db = Database::getInstance();
    try {
        $nx = $db->query(
            "SELECT COALESCE(MAX(z_index),0)+1 AS nz, COALESCE(MAX(mobile_order),0)+1 AS nmo
             FROM page_freeform_elements WHERE section_id = :sid AND is_active = 1"
        )->bind(':sid', $section_id)->single();
        $nextZ  = (int)($nx['nz']  ?? 1);
        $nextMo = (int)($nx['nmo'] ?? 1);

        $etype = ($data['element_type'] ?? 'text') === 'image' ? 'image' : 'text';

        $db->query(
            "INSERT INTO page_freeform_elements
                (section_id, element_type, z_index, pos_x, pos_y, width, height,
                 mobile_order, content, image_src, image_alt, text_style, is_active)
             VALUES
                (:sid, :etype, :z, :x, :y, :w, :h, :mo, :content, :img, :alt, :ts, 1)"
        )->bind(':sid',     $section_id)
         ->bind(':etype',   $etype)
         ->bind(':z',       (int)($data['z_index']      ?? $nextZ))
         ->bind(':x',       (int)($data['pos_x']        ?? 24))
         ->bind(':y',       (int)($data['pos_y']        ?? 24))
         ->bind(':w',       (int)($data['width']        ?? ($etype === 'image' ? 280 : 240)))
         ->bind(':h',       (int)($data['height']       ?? ($etype === 'image' ? 200 : 60)))
         ->bind(':mo',      (int)($data['mobile_order'] ?? $nextMo))
         ->bind(':content', $data['content']    ?? ($etype === 'text' ? 'New text' : null))
         ->bind(':img',     $data['image_src']  ?? null)
         ->bind(':alt',     $data['image_alt']  ?? null)
         ->bind(':ts',      $data['text_style'] ?? null)
         ->execute();

        $id = (int)$db->lastInsertId();
        markSectionUnpublished($section_id, $user_id);
        logCmsAction('INSERT', $id, $user_id,
            ['table' => 'page_freeform_elements', 'section_id' => $section_id, 'element_type' => $etype]);
        return $id;
    } catch (Exception $e) {
        error_log("addFreeformElement error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * F3b — Update a freeform element's geometry (pos_x/pos_y now; width/height/
 * z_index/mobile_order accepted too for later sprints). Marks the parent block
 * draft. Only the whitelisted integer fields present in $data are written.
 * @throws Exception
 */
function updateFreeformElement(int $element_id, array $data, int $user_id): void {
    $db = Database::getInstance();
    try {
        $row = $db->query(
            "SELECT section_id FROM page_freeform_elements
             WHERE element_id = :id AND is_active = 1"
        )->bind(':id', $element_id)->single();
        if (!$row) throw new Exception('Element not found.');
        $sid = (int)$row['section_id'];

        $allowed = ['pos_x','pos_y','width','height','z_index','mobile_order'];
        $fields  = [];
        foreach ($allowed as $f) {
            if (isset($data[$f])) $fields[$f] = (int)$data[$f];
        }
        // F6/F7 — string fields (content, text_style JSON, image_src, image_alt)
        $strFields = [];
        if (isset($data['content']))    $strFields['content']    = (string)$data['content'];
        if (isset($data['image_src']))  $strFields['image_src']  = (string)$data['image_src'];
        if (isset($data['image_alt']))  $strFields['image_alt']  = (string)$data['image_alt'];
        if (isset($data['text_style'])) {
            $ts = $data['text_style'];
            if (is_array($ts)) $ts = json_encode($ts);
            // only store if it is valid JSON (column has a json_valid CHECK)
            if (is_string($ts) && json_decode($ts) !== null) $strFields['text_style'] = $ts;
        }
        if (empty($fields) && empty($strFields)) return; // nothing to change

        $sets = [];
        foreach ($fields as $f => $v)    $sets[] = "$f = :$f";
        foreach ($strFields as $f => $v) $sets[] = "$f = :$f";
        $q = $db->query("UPDATE page_freeform_elements SET " . implode(', ', $sets) . " WHERE element_id = :id");
        foreach ($fields as $f => $v)    $q->bind(":$f", $v);
        foreach ($strFields as $f => $v) $q->bind(":$f", $v);
        $q->bind(':id', $element_id)->execute();

        markSectionUnpublished($sid, $user_id);
        logCmsAction('UPDATE', $element_id, $user_id,
            ['table' => 'page_freeform_elements', 'section_id' => $sid, 'fields' => array_keys($fields)]);
    } catch (Exception $e) {
        error_log("updateFreeformElement error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * F3c — Soft-delete a freeform element (is_active = 0) and mark its parent
 * block draft so the change must be published. Mirrors the section delete
 * model (immediate removal from canvas; gone from live once published).
 * @throws Exception
 */
function deleteFreeformElement(int $element_id, int $user_id): void {
    $db = Database::getInstance();
    try {
        $row = $db->query(
            "SELECT section_id FROM page_freeform_elements WHERE element_id = :id"
        )->bind(':id', $element_id)->single();
        $sid = (int)($row['section_id'] ?? 0);

        $db->query(
            "UPDATE page_freeform_elements SET is_active = 0 WHERE element_id = :id"
        )->bind(':id', $element_id)->execute();

        if ($sid) markSectionUnpublished($sid, $user_id);
        logCmsAction('DELETE', $element_id, $user_id,
            ['table' => 'page_freeform_elements', 'section_id' => $sid]);
    } catch (Exception $e) {
        error_log("deleteFreeformElement error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * F6.1 — Fetch a single freeform element row by id (for reload-free add:
 * the API returns the new row so the client can inject it into the DOM).
 */
function getFreeformElementById(int $element_id): ?array {
    $db = Database::getInstance();
    try {
        $row = $db->query(
            "SELECT * FROM page_freeform_elements WHERE element_id = :id"
        )->bind(':id', $element_id)->single();
        return $row ?: null;
    } catch (Exception $e) {
        error_log("getFreeformElementById error: " . $e->getMessage());
        return null;
    }
}

/**
 * F6b — Ensure a text_style value is valid JSON (the column has a json_valid
 * CHECK). Returns '{}' for anything malformed so the UPDATE never fails.
 */
function _ffValidStyle($ts): string {
    if (is_array($ts)) $ts = json_encode($ts);
    if (is_string($ts) && $ts !== '' && json_decode($ts) !== null) return $ts;
    return '{}';
}

/**
 * F8 — Reconcile a freeform block's elements to a snapshot (used by undo).
 * Listed elements are updated AND reactivated; any active element of this
 * section NOT in the list is soft-deactivated. Element ids are preserved,
 * so undoing a delete simply reactivates the soft-deleted row, and undoing
 * an add deactivates it. One atomic pass — no per-operation gaps.
 */
function applyFreeformSnapshot(int $section_id, array $elements, int $user_id): void {
    $db = Database::getInstance();
    try {
        $keep = [];
        foreach ($elements as $el) {
            $eid = (int)($el['element_id'] ?? 0);
            if ($eid <= 0) continue;
            $keep[] = $eid;
            $db->query(
                "UPDATE page_freeform_elements SET
                    pos_x = :px, pos_y = :py, width = :w, height = :h,
                    z_index = :z, mobile_order = :mo,
                    content = :c, image_src = :isrc, image_alt = :ialt,
                    text_style = :ts, is_active = 1
                 WHERE element_id = :id AND section_id = :sid"
            )->bind(':px', (int)($el['pos_x'] ?? 0))
             ->bind(':py', (int)($el['pos_y'] ?? 0))
             ->bind(':w',  (int)($el['width'] ?? 0))
             ->bind(':h',  (int)($el['height'] ?? 0))
             ->bind(':z',  (int)($el['z_index'] ?? 1))
             ->bind(':mo', (int)($el['mobile_order'] ?? 1))
             ->bind(':c',  (string)($el['content'] ?? ''))
             ->bind(':isrc', (string)($el['image_src'] ?? ''))
             ->bind(':ialt', (string)($el['image_alt'] ?? ''))
             ->bind(':ts', _ffValidStyle($el['text_style'] ?? null))
             ->bind(':id', $eid)
             ->bind(':sid', $section_id)
             ->execute();
        }

        if (count($keep) > 0) {
            $in = implode(',', array_map('intval', $keep));
            $db->query(
                "UPDATE page_freeform_elements SET is_active = 0
                 WHERE section_id = :sid AND is_active = 1 AND element_id NOT IN ($in)"
            )->bind(':sid', $section_id)->execute();
        } else {
            $db->query(
                "UPDATE page_freeform_elements SET is_active = 0
                 WHERE section_id = :sid AND is_active = 1"
            )->bind(':sid', $section_id)->execute();
        }

        markSectionUnpublished($section_id, $user_id);
    } catch (Exception $e) {
        error_log("applyFreeformSnapshot error: " . $e->getMessage());
        throw $e;
    }
}

// ══════════════════════════════════════════════════════════════
//  CMS-4 — RICHTEXT SANITIZATION
// ══════════════════════════════════════════════════════════════

/**
 * Which block_data keys hold richtext for a given block_type — mirrors
 * the 'richtext' field entries in pb_edit.js's PB_BLOCKS config (the
 * only 4 fields marked richtext there). Anything not listed here is left
 * untouched by savePageSection() (either plain text, already
 * htmlspecialchars()'d at render, or a non-text field).
 */
function pbRichtextFieldsFor(string $block_type): array {
    static $map = [
        'hero'       => ['subtext'],
        'quote'      => ['text'],
        'text_image' => ['heading', 'body'],
        // section headings with an accent word (<span class="hi">)
        'gallery'    => ['heading'],
        'location'   => ['heading'],
    ];
    return $map[$block_type] ?? [];
}

/**
 * Run the richtext fields of a block_data array through the CMS-4
 * allow-list sanitizer. Non-richtext fields pass through unchanged.
 * Text styles (_styles, at the top level and on repeater items) and the
 * section style (_section) are reduced to their allowed values.
 */
function pbSanitizeBlockData(string $block_type, array $block_data): array {
    foreach (pbRichtextFieldsFor($block_type) as $field) {
        if (isset($block_data[$field]) && is_string($block_data[$field]) && $block_data[$field] !== '') {
            $block_data[$field] = pbSanitizeRichHtml($block_data[$field]);
        }
    }
    return pbCleanStylesDeep($block_data);
}

// ══════════════════════════════════════════════════════════════
//  TEXT + SECTION STYLES (fonts, sizes, colors on any section)
// ══════════════════════════════════════════════════════════════
// The builder's text toolbar styles freeform text and every text field of the
// pre-made sections the same way. A field's style is saved in its section's
// block_data: _styles[field] for top-level fields, item._styles[field] for
// repeater items; a section's background is _section.bg. Values are checked
// here on save AND again before they're written into a style attribute.

/** Font choices — keep in step with PB_FONTS in pb_edit.js. */
const PB_FONT_STACKS = [
    'heading'   => 'var(--ff-disp), sans-serif',
    'body'      => 'var(--ff-body), sans-serif',
    'serif'     => 'Georgia, "Times New Roman", serif',
    'sans'      => 'system-ui, -apple-system, Arial, sans-serif',
    'mono'      => '"Courier New", monospace',
    'verdana'   => 'Verdana, Geneva, sans-serif',
    'trebuchet' => '"Trebuchet MS", Helvetica, sans-serif',
    'palatino'  => '"Palatino Linotype", Palatino, serif',
    'impact'    => 'Impact, Haettenschweiler, sans-serif',
    'comic'     => '"Comic Sans MS", "Comic Sans", cursive',
];

function pbCleanColor($c): ?string {
    return (is_string($c) && preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $c)) ? strtolower($c) : null;
}

function pbCleanNumber($v, float $min, float $max): ?float {
    if (!is_numeric($v)) return null;
    $n = (float)$v;
    return ($n >= $min && $n <= $max) ? round($n, 2) : null;
}

/** A text style reduced to the keys and values the builder can set. */
function pbCleanTextStyle($ts): array {
    if (!is_array($ts)) return [];
    $out = [];
    if (isset($ts['font_family']) && isset(PB_FONT_STACKS[$ts['font_family']])) $out['font_family'] = $ts['font_family'];
    if (($n = pbCleanNumber($ts['font_size'] ?? null, 6, 200)) !== null)       $out['font_size'] = $n;
    if (in_array((string)($ts['font_weight'] ?? ''), ['300', '400', '500', '600', '700', '800', '900', 'bold', 'normal'], true)) $out['font_weight'] = (string)$ts['font_weight'];
    if (in_array($ts['font_style'] ?? '', ['italic', 'normal'], true))        $out['font_style'] = $ts['font_style'];
    if (in_array($ts['text_decoration'] ?? '', ['underline', 'line-through', 'none'], true)) $out['text_decoration'] = $ts['text_decoration'];
    if (($c = pbCleanColor($ts['color'] ?? null)) !== null)                   $out['color'] = $c;
    if (in_array($ts['text_align'] ?? '', ['left', 'center', 'right', 'justify'], true)) $out['text_align'] = $ts['text_align'];
    if (in_array($ts['text_transform'] ?? '', ['uppercase', 'none'], true))   $out['text_transform'] = $ts['text_transform'];
    if (($n = pbCleanNumber($ts['letter_spacing'] ?? null, -5, 40)) !== null)  $out['letter_spacing'] = $n;
    if (($n = pbCleanNumber($ts['line_height'] ?? null, 0.6, 4)) !== null)     $out['line_height'] = $n;
    return $out;
}

/**
 * CSS for a text style. Sizes from 28px up shrink with the screen (never
 * below 55%), so a big heading still fits a phone.
 */
function pbTextStyleCss($ts): string {
    $ts  = pbCleanTextStyle($ts);
    $css = '';
    if (isset($ts['font_family'])) $css .= 'font-family:' . PB_FONT_STACKS[$ts['font_family']] . ';';
    if (isset($ts['font_size'])) {
        $px   = $ts['font_size'];
        $css .= $px >= 28
            ? 'font-size:clamp(' . round($px * 0.55, 1) . 'px,' . round($px / 12, 3) . 'vw,' . $px . 'px);'
            : 'font-size:' . $px . 'px;';
    }
    foreach (['font_weight' => 'font-weight', 'font_style' => 'font-style', 'text_decoration' => 'text-decoration',
              'color' => 'color', 'text_align' => 'text-align', 'text_transform' => 'text-transform'] as $k => $prop) {
        if (isset($ts[$k])) $css .= $prop . ':' . $ts[$k] . ';';
    }
    if (isset($ts['letter_spacing'])) $css .= 'letter-spacing:' . $ts['letter_spacing'] . 'px;';
    if (isset($ts['line_height']))    $css .= 'line-height:' . $ts['line_height'] . ';';
    return $css;
}

/** A section's own style (_section): its background color. */
function pbCleanSectionStyle($s): array {
    if (!is_array($s)) return [];
    $bg = pbCleanColor($s['bg'] ?? null);
    return $bg !== null ? ['bg' => $bg] : [];
}

/** Clean every _styles map and _section in block_data, including inside repeater items. */
function pbCleanStylesDeep(array $data): array {
    foreach ($data as $k => $v) {
        if ($k === '_styles') {
            $map = [];
            foreach ((is_array($v) ? $v : []) as $field => $ts) {
                $ts = pbCleanTextStyle($ts);
                if ($ts && is_string($field) && preg_match('/^[a-z0-9_]{1,40}$/i', $field)) $map[$field] = $ts;
            }
            $data[$k] = $map;
        } elseif ($k === '_section') {
            $data[$k] = pbCleanSectionStyle($v);
        } elseif (is_array($v)) {
            $data[$k] = pbCleanStylesDeep($v);
        }
    }
    return $data;
}

// ══════════════════════════════════════════════════════════════
//  CMS-2 — VERSION HISTORY + REVERT
// ══════════════════════════════════════════════════════════════

/** Keep at most this many past versions per section (oldest pruned first). */
const PB_VERSION_RETENTION = 20;

/**
 * Snapshot a section's CURRENT (pre-update) row into page_section_versions.
 * Called by savePageSection() right before its UPDATE overwrites the row —
 * never called on INSERT, since there's nothing to snapshot yet. Non-fatal
 * on failure: a versioning hiccup must never block the actual save.
 */
function pbSnapshotSectionVersion(int $section_id, int $user_id): void {
    if (!$section_id) return;
    $db = Database::getInstance();
    try {
        $row = $db->query(
            "SELECT page_slug, block_type, block_data, display_order, is_published
             FROM page_sections WHERE section_id = :id"
        )->bind(':id', $section_id)->single();
        if (!$row) return; // nothing to snapshot (shouldn't happen — section_id came from an UPDATE target)

        $db->query(
            "INSERT INTO page_section_versions
                 (section_id, page_slug, block_type, block_data, display_order, is_published, saved_by)
             VALUES (:sid, :slug, :type, :data, :ord, :pub, :uid)"
        )->bind(':sid',  $section_id)
         ->bind(':slug', $row['page_slug'])
         ->bind(':type', $row['block_type'])
         ->bind(':data', $row['block_data'])
         ->bind(':ord',  (int)$row['display_order'])
         ->bind(':pub',  (int)$row['is_published'])
         ->bind(':uid',  $user_id)
         ->execute();

        pbPruneSectionVersions($section_id);
    } catch (Exception $e) {
        error_log("pbSnapshotSectionVersion error: " . $e->getMessage());
    }
}

/** Delete all but the most recent PB_VERSION_RETENTION versions for a section. */
function pbPruneSectionVersions(int $section_id): void {
    $db = Database::getInstance();
    try {
        $keep = PB_VERSION_RETENTION;
        $db->query(
            "DELETE FROM page_section_versions
             WHERE section_id = :sid AND id NOT IN (
                 SELECT id FROM (
                     SELECT id FROM page_section_versions
                     WHERE section_id = :sid2
                     ORDER BY saved_at DESC, id DESC
                     LIMIT $keep
                 ) t
             )"
        )->bind(':sid', $section_id)->bind(':sid2', $section_id)->execute();
    } catch (Exception $e) {
        error_log("pbPruneSectionVersions error: " . $e->getMessage());
    }
}

/**
 * List saved versions for a section, newest first, with the saving user's
 * name joined in for display. $limit is clamped 1-100 and interpolated
 * directly (validated int, never user input) — PDO can't bind LIMIT.
 */
function getSectionVersions(int $section_id, int $limit = 20): array {
    $db = Database::getInstance();
    try {
        $limit = max(1, min(100, $limit));
        return $db->query(
            "SELECT v.*, CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,'')) AS saved_by_name
             FROM page_section_versions v
             LEFT JOIN users u ON v.saved_by = u.user_id
             WHERE v.section_id = :id
             ORDER BY v.saved_at DESC, v.id DESC
             LIMIT $limit"
        )->bind(':id', $section_id)->resultSet();
    } catch (Exception $e) {
        error_log("getSectionVersions error: " . $e->getMessage());
        return [];
    }
}

/**
 * Restore a section's block_data/display_order to a past version. Goes
 * through savePageSection() (as a normal draft UPDATE), so the revert
 * itself is snapshotted too — reverts are undoable, no extra code needed —
 * and it must still be Published to go live, same as any other edit.
 *
 * @return array  The updated page_sections row (for reload-free UI refresh)
 * @throws Exception
 */
function revertSectionToVersion(int $version_id, int $user_id): array {
    $db = Database::getInstance();
    try {
        $version = $db->query(
            "SELECT * FROM page_section_versions WHERE id = :id"
        )->bind(':id', $version_id)->single();
        if (!$version) throw new Exception('Version not found.');

        $section_id = (int)$version['section_id'];
        $block_data = json_decode($version['block_data'], true);
        if (!is_array($block_data)) $block_data = [];

        savePageSection([
            'section_id'    => $section_id,
            'page_slug'     => $version['page_slug'],
            'block_type'    => $version['block_type'],
            'block_data'    => $block_data,
            'display_order' => (int)$version['display_order'],
            'is_active'     => 1,
        ], $user_id);

        logCmsAction('REVERT', $section_id, $user_id,
            ['table' => 'page_sections', 'version_id' => $version_id]);

        $updated = $db->query("SELECT * FROM page_sections WHERE section_id = :id")
            ->bind(':id', $section_id)->single();
        return $updated ?: [];
    } catch (Exception $e) {
        error_log("revertSectionToVersion error: " . $e->getMessage());
        throw $e;
    }
}

// ══════════════════════════════════════════════════════════════
//  CMS-1 — MULTI-PAGE SUPPORT
// ══════════════════════════════════════════════════════════════

/** All non-deleted pages, in creation order. Powers the builder's Pages tab. */
function getPages(): array {
    $db = Database::getInstance();
    try {
        return $db->query("SELECT * FROM pages WHERE is_deleted = 0 ORDER BY id ASC")->resultSet();
    } catch (Exception $e) {
        error_log("getPages error: " . $e->getMessage());
        return [];
    }
}

function getPageBySlug(string $slug): ?array {
    $db = Database::getInstance();
    try {
        $row = $db->query(
            "SELECT * FROM pages WHERE page_slug = :slug AND is_deleted = 0"
        )->bind(':slug', $slug)->single();
        return $row ?: null;
    } catch (Exception $e) {
        error_log("getPageBySlug error: " . $e->getMessage());
        return null;
    }
}

/**
 * Resolve an untrusted slug (query param / JSON payload field) to a real,
 * non-deleted page_slug — falls back to 'homepage' for anything
 * missing/malformed/unknown. The '__site__' pseudo-page (nav/footer,
 * CMS-3) is a distinct, deliberately-not-listed value and never goes
 * through this function — callers that need to allow it check for the
 * literal '__site__' themselves before calling this.
 */
function resolvePageSlug(?string $requested): string {
    if (!$requested) return 'homepage';
    $clean = preg_replace('/[^a-z0-9_-]/', '', strtolower($requested));
    if ($clean === '' || $clean === '__site__') return 'homepage';
    return getPageBySlug($clean) ? $clean : 'homepage';
}

/**
 * Create a new page. Validates slug format + uniqueness before inserting.
 * @throws Exception
 */
function createPage(string $slug, string $title, int $user_id): array {
    $slug  = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($slug)));
    $title = trim($title);
    if ($slug === '' || strlen($slug) > 80) throw new Exception('Please enter a valid page slug (letters, numbers, hyphens).');
    if ($slug === '__site__') throw new Exception('That slug is reserved.');
    if ($title === '') $title = ucwords(str_replace(['-', '_'], ' ', $slug));

    $db = Database::getInstance();
    try {
        $existing = $db->query("SELECT id FROM pages WHERE page_slug = :slug")
            ->bind(':slug', $slug)->single();
        if ($existing) throw new Exception('A page with that slug already exists.');

        $db->query(
            "INSERT INTO pages (page_slug, page_title, is_published) VALUES (:slug, :title, 1)"
        )->bind(':slug', $slug)->bind(':title', $title)->execute();
        $id = (int)$db->lastInsertId();

        logCmsAction('INSERT', $id, $user_id, ['table' => 'pages', 'page_slug' => $slug]);
        return ['id' => $id, 'page_slug' => $slug, 'page_title' => $title, 'is_published' => 1];
    } catch (Exception $e) {
        error_log("createPage error: " . $e->getMessage());
        throw $e;
    }
}

/**
 * Soft-delete a page. Refuses to delete 'homepage' — the whole public
 * site's default render depends on it existing. Leaves the page's
 * page_sections rows in place (unreachable once the page is gone, same
 * as any other soft-delete in this codebase); they're simply orphaned,
 * not destroyed, in case the page needs to come back.
 * @throws Exception
 */
function deletePage(int $id, int $user_id): void {
    $db = Database::getInstance();
    try {
        $page = $db->query("SELECT page_slug FROM pages WHERE id = :id AND is_deleted = 0")
            ->bind(':id', $id)->single();
        if (!$page) throw new Exception('Page not found.');
        if ($page['page_slug'] === 'homepage') throw new Exception('The homepage cannot be deleted.');

        $db->query("UPDATE pages SET is_deleted = 1 WHERE id = :id")->bind(':id', $id)->execute();
        logCmsAction('DELETE', $id, $user_id, ['table' => 'pages', 'page_slug' => $page['page_slug']]);
    } catch (Exception $e) {
        error_log("deletePage error: " . $e->getMessage());
        throw $e;
    }
}

// ══════════════════════════════════════════════════════════════
//  CMS-3 — SITE-WIDE NAV / FOOTER (page_slug = '__site__')
// ══════════════════════════════════════════════════════════════

/** Fetch the current nav/footer row (regardless of publish state — there's only ever one). */
function getSiteSection(string $block_type): ?array {
    return getSingletonSection('__site__', $block_type);
}

/**
 * Save + immediately publish a nav/footer row. Unlike per-page canvas
 * blocks (draft until the PM clicks Publish), the Site tab is a plain
 * settings form — saving it should go live right away. Still goes
 * through savePageSection(), so it gets a version-history row for free.
 * Nav/footer link URLs are passed through pbSafeUrlScheme() and blanked
 * out if they use a disallowed scheme (defense in depth alongside
 * whatever the Site-tab form itself does).
 * @throws Exception
 */
function saveSiteSection(string $block_type, array $block_data, int $user_id): int {
    if (!in_array($block_type, ['navigation', 'footer'], true)) {
        throw new Exception('Invalid site section type.');
    }

    if ($block_type === 'navigation' && !empty($block_data['items']) && is_array($block_data['items'])) {
        foreach ($block_data['items'] as &$item) {
            if (!empty($item['url']) && !pbSafeUrlScheme((string)$item['url'])) $item['url'] = '';
        }
        unset($item);
    }
    if ($block_type === 'footer' && !empty($block_data['columns']) && is_array($block_data['columns'])) {
        foreach ($block_data['columns'] as &$col) {
            if (!empty($col['links']) && is_array($col['links'])) {
                foreach ($col['links'] as &$link) {
                    if (!empty($link['url']) && !pbSafeUrlScheme((string)$link['url'])) $link['url'] = '';
                }
                unset($link);
            }
        }
        unset($col);
    }

    $existing  = getSiteSection($block_type);
    $sectionId = savePageSection([
        'section_id'    => $existing['section_id'] ?? 0,
        'page_slug'     => '__site__',
        'block_type'    => $block_type,
        'block_data'    => $block_data,
        'display_order' => 0,
        'is_active'     => 1,
    ], $user_id);

    publishPageSections('__site__', $user_id);
    return $sectionId;
}