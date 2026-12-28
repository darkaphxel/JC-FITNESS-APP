<?php
// /includes/html_sanitizer.php
// Server-side HTML allow-list for CMS richtext fields (CMS-4).
//
// No HTMLPurifier in vendor/ and this environment has no reliable internet
// access for `composer require` — hand-rolled DOMDocument allow-list per
// the sprint ticket's stated fallback. Used by savePageSection() in
// includes/page_builder_functions.php to sanitize richtext block_data
// fields (hero.subtext, quote.text, text_image.heading/body) BEFORE
// they're written to page_sections.block_data. Those fields are then
// echoed raw on the public site, so this is the only line of defense
// against stored XSS — do not weaken the allow-list without re-auditing
// every call site that echoes richtext raw.

if (!function_exists('pbSafeUrlScheme')) {
    /**
     * True if $url is safe to place inside an href/src attribute:
     * relative/scheme-relative URLs, or an explicit http/https/mailto/tel
     * scheme. Rejects javascript:, data:, vbscript:, and anything else.
     */
    function pbSafeUrlScheme(string $url): bool {
        $url = trim($url);
        if ($url === '') return true; // empty is harmless, caller decides whether to keep it

        // Strip control chars / whitespace the way browsers do before scheme-sniffing
        // (e.g. "java\tscript:alert(1)" is a real bypass browsers still parse as javascript:).
        $stripped = preg_replace('/[\x00-\x20]+/', '', $url);

        // No colon before the first '/', '?', or '#' → relative URL, always safe.
        $stopAt = strcspn($stripped, '/?#');
        $prefix = substr($stripped, 0, $stopAt);
        if (strpos($prefix, ':') === false) return true;

        if (!preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $stripped, $m)) {
            // Has a colon before any '/?#' but doesn't look like a URI scheme
            // (e.g. "not:a:scheme" from odd input) — treat as unsafe by default.
            return false;
        }
        $scheme = strtolower($m[1]);
        return in_array($scheme, ['http', 'https', 'mailto', 'tel'], true);
    }
}

if (!function_exists('pbSanitizeRichHtml')) {
    /**
     * Allow-list HTML sanitizer for richtext CMS fields.
     *
     * Allowed tags: p, br, strong, em, b, i, u, ul, ol, li, a, h2, h3, h4, span.
     * Allowed attributes: a[href], span[class] only — everything else,
     * including every on* handler, is stripped from every tag.
     * href values with a javascript:/data:/vbscript: scheme are dropped
     * (the <a> is kept, just without an href).
     *
     * Tags not on the allow-list are unwrapped (children kept, tag
     * dropped) EXCEPT script/style/iframe/object/embed/noscript, whose
     * entire subtree (including text content) is removed outright.
     */
    function pbSanitizeRichHtml(?string $html): string {
        $html = trim((string)$html);
        if ($html === '') return '';

        // b/i: what the canvas's Bold/Italic (execCommand) inserts in Chrome/Edge
        $allowedTags  = ['p', 'br', 'strong', 'em', 'b', 'i', 'u', 'ul', 'ol', 'li', 'a', 'h2', 'h3', 'h4', 'span'];
        $allowedAttrs = ['a' => ['href'], 'span' => ['class']];
        $dropEntirely = ['script', 'style', 'iframe', 'object', 'embed', 'noscript'];

        $doc = new DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        // Wrap in a container + explicit UTF-8 meta so DOMDocument doesn't
        // mis-decode multibyte input; LIBXML_HTML_NO*DTD avoids <!DOCTYPE>/
        // <html><body> wrapper noise ending up in saveHTML() output.
        $wrapped = '<?xml encoding="UTF-8"><div id="__pb_root__">' . $html . '</div>';
        $doc->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        $root = $doc->getElementById('__pb_root__');
        if (!$root) return '';

        pbSanitizeWalk($doc, $root, $allowedTags, $allowedAttrs, $dropEntirely);

        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }
        return trim($out);
    }
}

if (!function_exists('pbSanitizeWalk')) {
    /**
     * Recursive allow-list walk. Mutates $doc in place: strips disallowed
     * attributes from kept elements, unwraps disallowed-but-safe elements,
     * and removes disallowed dangerous elements (with their subtree).
     */
    function pbSanitizeWalk(DOMDocument $doc, DOMNode $node, array $allowedTags, array $allowedAttrs, array $dropEntirely): void {
        // Snapshot children first — we mutate the tree (remove/replace) as we go,
        // which would desync a live NodeList mid-iteration.
        $children = iterator_to_array($node->childNodes);

        foreach ($children as $child) {
            if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                continue; // text is always safe
            }
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                // Comments, PIs, etc. — never keep.
                $node->removeChild($child);
                continue;
            }

            /** @var DOMElement $child */
            $tag = strtolower($child->tagName);

            if (in_array($tag, $dropEntirely, true)) {
                $node->removeChild($child);
                continue;
            }

            // Recurse before deciding unwrap/keep, so nested disallowed tags
            // are already cleaned up either way.
            pbSanitizeWalk($doc, $child, $allowedTags, $allowedAttrs, $dropEntirely);

            if (!in_array($tag, $allowedTags, true)) {
                // Unwrap: splice this element's (already-sanitized) children
                // in its place, then drop the element itself.
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }

            // Kept tag — strip every attribute except the allow-listed ones.
            $keep = $allowedAttrs[$tag] ?? [];
            foreach (iterator_to_array($child->attributes ?? []) as $attr) {
                /** @var DOMAttr $attr */
                if (!in_array(strtolower($attr->name), $keep, true)) {
                    $child->removeAttribute($attr->name);
                }
            }
            if ($tag === 'a' && $child->hasAttribute('href')) {
                $href = $child->getAttribute('href');
                if (!pbSafeUrlScheme($href)) {
                    $child->removeAttribute('href');
                }
            }
        }
    }
}
