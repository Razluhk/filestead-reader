<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Service;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMProcessingInstruction;
use DOMXPath;
use OCP\IL10N;

/**
 * Rebuilds a document from an allow list.
 *
 * This is the second, independent layer. The sandbox CSP already prevents
 * script execution; the sanitizer additionally removes the constructs that
 * would produce noise or network traffic in the cleaned view. Neither layer is
 * trusted to be complete on its own.
 */
final class HtmlSanitizer {
    /** Elements that are removed together with their whole subtree. */
    private const DROPPED_SUBTREES = [
        'applet', 'audio', 'base', 'basefont', 'button', 'canvas', 'dialog',
        'embed', 'form', 'frame', 'frameset', 'iframe', 'input', 'link',
        'math', 'meta', 'noframes', 'noscript', 'object', 'option', 'output',
        'param', 'portal', 'script', 'select', 'slot', 'source', 'style',
        'svg', 'template', 'textarea', 'track', 'video', 'xmp',
    ];

    /** Elements that survive. Everything else is unwrapped, keeping its text. */
    private const ALLOWED_ELEMENTS = [
        'a', 'abbr', 'address', 'article', 'aside', 'b', 'blockquote', 'br',
        'caption', 'cite', 'code', 'col', 'colgroup', 'dd', 'del', 'details',
        'dfn', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure', 'footer',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'i', 'img',
        'ins', 'kbd', 'li', 'main', 'mark', 'nav', 'ol', 'p', 'pre', 'q',
        's', 'samp', 'section', 'small', 'span', 'strong', 'sub', 'summary',
        'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'time', 'tr',
        'u', 'ul', 'var', 'wbr',
    ];

    /**
     * Attributes allowed on every surviving element.
     *
     * aria-hidden is here because the parser marks decorative parts with it:
     * the "#" of a heading permalink and the line numbers of the source view
     * are noise when read aloud. Dropping the attribute made a screen reader
     * announce them. Only the two defined values pass, see cleanAttributes().
     */
    private const GLOBAL_ATTRIBUTES = ['title', 'lang', 'dir', 'style', 'aria-hidden'];

    /** Additional attributes, per element. */
    private const ELEMENT_ATTRIBUTES = [
        'a' => ['href'],
        'img' => ['src', 'alt', 'width', 'height'],
        'col' => ['span'],
        'colgroup' => ['span'],
        'ol' => ['start', 'reversed', 'type'],
        // align carries the column alignment a Markdown table writes as :---:
        // and would otherwise be dropped here, which silently loses the right
        // aligned number columns that are the point of writing it.
        'td' => ['colspan', 'rowspan', 'headers', 'align'],
        'th' => ['colspan', 'rowspan', 'headers', 'scope', 'abbr', 'align'],
        'time' => ['datetime'],
        'del' => ['datetime'],
        'ins' => ['datetime'],
        'details' => ['open'],
        'table' => ['summary'],
    ];

    private const ALLOWED_LINK_SCHEMES = ['http', 'https', 'mailto'];

    /** Id of the container a fragment is parsed inside of. */
    private const FRAGMENT_ID = 'hv-fragment-root';

    /** Only self contained raster images. SVG can carry script, data: URIs cannot be vetted. */
    private const ALLOWED_IMAGE_PREFIXES = [
        'data:image/png;base64,',
        'data:image/jpeg;base64,',
        'data:image/gif;base64,',
        'data:image/webp;base64,',
    ];

    public function __construct(
        // Nullable so the plain test runners can build the service without a
        // Nextcloud server; without it the English source strings are shown.
        private readonly ?IL10N $l = null,
    ) {
    }

    /**
     * Returns a complete, self contained document built only from allowed nodes.
     */
    public function sanitizeDocument(string $html, string $fileName): string {
        $profile = SanitizerProfile::html();
        $document = $this->parse($html);
        $title = $this->extractTitle($document) ?? $fileName;

        $content = $this->cleanBody($document, $profile);

        // Only a document that lost everything gets the placeholder. A document
        // that is markup without text, an image for instance, must stay as it is.
        if (trim($content) === '') {
            $message = $this->l !== null
                ? $this->l->t('This document has no displayable content.')
                : 'This document has no displayable content.';
            $content = '<p class="filestead-reader-clean__empty">'
                . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        }

        return $this->wrap($title, $content);
    }

    /**
     * Runs the same allow list over a fragment and returns it without a
     * document shell, so a caller can place it inside a page of its own.
     *
     * This is the path the Markdown view takes: the renderer produces the
     * markup, but it passes through exactly the same filter as a foreign HTML
     * file, because Markdown may contain raw HTML written by anyone.
     */
    public function sanitizeFragment(string $html, SanitizerProfile $profile): string {
        // The fragment has to be wrapped in a container libxml knows. Its HTML
        // parser follows HTML 4, so a fragment that starts with an HTML 5
        // element such as <nav> gets placed outside the body and would be lost
        // together with everything inside it.
        $document = $this->parse('<div id="' . self::FRAGMENT_ID . '">' . $html . '</div>');

        $nodes = (new DOMXPath($document))->query('//div[@id="' . self::FRAGMENT_ID . '"]');
        $root = $nodes === false ? null : $nodes->item(0);
        if (!$root instanceof DOMElement) {
            return '';
        }

        return $this->sanitizeRoot($root, $profile);
    }

    /**
     * Runs the allow list over the children of an element that already lives
     * in a DOM and returns their cleaned markup.
     *
     * This is the entry for a caller that built the document itself: the
     * Markdown renderer hands its finished tree over directly instead of
     * serializing it only to have it parsed again. The filter decides on the
     * very nodes it walks, and the output is serialized from those cleaned
     * nodes, so nothing squeezes between inspection and output.
     */
    public function sanitizeRoot(DOMElement $root, SanitizerProfile $profile): string {
        $this->cleanChildren($root, $profile);

        return $this->serializeChildren($root);
    }

    /** @return string the cleaned inner markup of the body element */
    private function cleanBody(DOMDocument $document, SanitizerProfile $profile): string {
        $body = $document->getElementsByTagName('body')->item(0);
        if (!$body instanceof DOMElement) {
            return '';
        }

        $this->cleanChildren($body, $profile);

        return $this->serializeChildren($body);
    }

    /** @return string the markup of every child, in document order */
    private function serializeChildren(DOMElement $parent): string {
        $document = $parent->ownerDocument;
        if ($document === null) {
            return '';
        }

        $content = '';
        foreach ($parent->childNodes as $child) {
            $content .= (string)$document->saveHTML($child);
        }

        return $content;
    }

    private function parse(string $html): DOMDocument {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        // The meta declaration makes DOMDocument read the bytes as UTF-8; it is
        // dropped again by the allow list. LIBXML_NONET forbids any network
        // access during parsing, and without LIBXML_NOENT no entity is expanded.
        $document->loadHTML(
            '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $document;
    }

    private function extractTitle(DOMDocument $document): ?string {
        $node = $document->getElementsByTagName('title')->item(0);
        if ($node === null) {
            return null;
        }
        $title = trim($node->textContent);

        return $title === '' ? null : $title;
    }

    private function cleanChildren(DOMNode $parent, SanitizerProfile $profile): void {
        // Snapshot first: the live child list shifts while we remove nodes.
        $children = [];
        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            $this->cleanNode($child, $profile);
        }
    }

    private function cleanNode(DOMNode $node, SanitizerProfile $profile): void {
        if ($node instanceof DOMComment || $node instanceof DOMProcessingInstruction) {
            // Conditional comments are markup to some parsers, so they go.
            $node->parentNode?->removeChild($node);
            return;
        }

        if (!$node instanceof DOMElement) {
            // Text and CDATA are kept as they are; they cannot execute.
            return;
        }

        $name = strtolower($node->nodeName);

        if (in_array($name, self::DROPPED_SUBTREES, true)) {
            $node->parentNode?->removeChild($node);
            return;
        }

        $this->cleanChildren($node, $profile);

        if (!in_array($name, self::ALLOWED_ELEMENTS, true)
            && !in_array($name, $profile->extraElements, true)) {
            $this->unwrap($node);
            return;
        }

        $this->cleanAttributes($node, $name, $profile);
    }

    /** Replaces an element by its children, so its text survives. */
    private function unwrap(DOMElement $node): void {
        $parent = $node->parentNode;
        if ($parent === null) {
            return;
        }
        while ($node->firstChild !== null) {
            $parent->insertBefore($node->firstChild, $node);
        }
        $parent->removeChild($node);
    }

    private function cleanAttributes(DOMElement $node, string $name, SanitizerProfile $profile): void {
        $allowed = array_merge(
            self::GLOBAL_ATTRIBUTES,
            $profile->extraGlobalAttributes,
            self::ELEMENT_ATTRIBUTES[$name] ?? [],
        );

        $attributes = [];
        foreach ($node->attributes ?? [] as $attribute) {
            $attributes[] = $attribute->nodeName;
        }

        foreach ($attributes as $attributeName) {
            $lower = strtolower($attributeName);

            // The allow list is what removes onclick, onerror and every other
            // event handler; no allowed name starts with "on". The second
            // condition is a guard for the day someone adds one by mistake.
            if (!in_array($lower, $allowed, true) || str_starts_with($lower, 'on')) {
                $node->removeAttribute($attributeName);
                continue;
            }

            $value = $node->getAttribute($attributeName);
            $cleaned = match ($lower) {
                'href' => $this->cleanLink($value),
                'src' => $this->cleanImageSource($value),
                'style' => $this->cleanStyle($value),
                'align' => $this->cleanAlignment($value),
                'class' => $profile->acceptsClassValue($value) ? $value : null,
                'id' => $profile->acceptsIdValue($value) ? $value : null,
                'aria-hidden' => in_array(strtolower($value), ['true', 'false'], true)
                    ? strtolower($value)
                    : null,
                default => $value,
            };

            if ($cleaned === null) {
                $node->removeAttribute($attributeName);
                continue;
            }
            if ($cleaned !== $value) {
                $node->setAttribute($attributeName, $cleaned);
            }
        }

        if ($name === 'a' && $node->hasAttribute('href')) {
            // A fragment link stays inside the document and must not be turned
            // into a new tab, otherwise a table of contents or a footnote back
            // reference opens an empty window instead of jumping.
            if (str_starts_with($node->getAttribute('href'), '#')) {
                $node->removeAttribute('target');
                $node->removeAttribute('rel');
            } else {
                // The cleaned view is rendered inside a sandbox that forbids
                // navigation, so a link may only ever open a new context.
                $node->setAttribute('target', '_blank');
                $node->setAttribute('rel', 'noopener noreferrer nofollow');
            }
        }
        if ($name === 'a' && !$node->hasAttribute('href')) {
            $node->removeAttribute('target');
            $node->removeAttribute('rel');
        }
    }

    /**
     * Only the three alignments a table column can have. An attribute that
     * reaches the browser as a value it does not know is dead weight, and an
     * unchecked one is an opening nobody needs.
     */
    private function cleanAlignment(string $value): ?string {
        $value = strtolower(trim($value));

        return in_array($value, ['left', 'center', 'right'], true) ? $value : null;
    }

    private function cleanLink(string $value): ?string {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (str_starts_with($value, '#')) {
            return $value;
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);
        if (!is_string($scheme)) {
            // Relative links would resolve against our own app route and
            // silently point somewhere else than the author meant.
            return null;
        }

        return in_array(strtolower($scheme), self::ALLOWED_LINK_SCHEMES, true) ? $value : null;
    }

    private function cleanImageSource(string $value): ?string {
        $value = trim($value);
        foreach (self::ALLOWED_IMAGE_PREFIXES as $prefix) {
            if (stripos($value, $prefix) === 0) {
                return $value;
            }
        }

        return null;
    }

    private function cleanStyle(string $value): ?string {
        // Searched in the form the browser will read, not the one that was
        // written: CSS lets every character of a name be escaped, so a plain
        // search for "url(" never sees \75rl( although the browser does.
        $lower = strtolower($this->decodeCss($value));
        // url() would pull a remote resource, expression() and behaviour are
        // legacy script vectors, @import loads a foreign stylesheet.
        foreach (['url(', 'expression', '@import', 'javascript:', 'behavior', '-moz-binding'] as $forbidden) {
            if (str_contains($lower, $forbidden)) {
                return null;
            }
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Undoes the two things CSS allows purely for spelling: comments between
     * tokens, and backslash escapes inside a name. The result is only ever
     * looked at, never handed out - what the browser gets is what was written,
     * because the browser resolves both of them the same way we just did.
     *
     * A hex escape may be up to six digits and may end in one space, which is
     * a separator and not part of the character. Anything else after the
     * backslash stands for itself.
     */
    private function decodeCss(string $value): string {
        $value = (string)preg_replace('#/\*.*?\*/#s', '', $value);

        return (string)preg_replace_callback(
            '/\\\\(?:([0-9a-fA-F]{1,6})[ \t\r\n\f]?|(.))/su',
            static function (array $found): string {
                if (($found[1] ?? '') !== '') {
                    $code = (int)hexdec($found[1]);

                    // Zero and the surrogate range have no character to stand
                    // for; leaving them as they are keeps the text harmless.
                    return $code > 0 && $code < 0xD800 || $code > 0xDFFF && $code <= 0x10FFFF
                        ? mb_chr($code, 'UTF-8')
                        : '';
                }

                return $found[2] ?? '';
            },
            $value,
        );
    }

    private function wrap(string $title, string $content): string {
        // The language of the surrounding shell, not of the document: only the
        // placeholder above is our text, everything else is the file's own.
        $language = $this->l !== null ? $this->l->getLanguageCode() : 'en';

        return '<!DOCTYPE html>' . "\n"
            . '<html lang="' . htmlspecialchars($language, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"><head>' . "\n"
            . '<meta charset="utf-8">' . "\n"
            . '<title>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</title>' . "\n"
            . '<style>' . $this->baseStyle() . '</style>' . "\n"
            . '</head><body class="filestead-reader-clean">' . "\n"
            . $content . "\n"
            . '</body></html>' . "\n";
    }

    private function baseStyle(): string {
        return 'html{color-scheme:light}'
            . 'body{margin:0;padding:24px;background:#fff;color:#1a1a1a;'
            . 'font-family:system-ui,-apple-system,"Segoe UI",sans-serif;line-height:1.55;'
            . 'font-size:15px;word-wrap:break-word}'
            . 'img{max-width:100%;height:auto}'
            . 'table{border-collapse:collapse;max-width:100%}'
            . 'td,th{border:1px solid #d0d0d0;padding:4px 8px}'
            . 'pre{overflow-x:auto;background:#f5f5f5;padding:12px;border-radius:6px}'
            . 'a{color:#0b6ac2}'
            . '.filestead-reader-clean__empty{color:#666;font-style:italic}';
    }
}
