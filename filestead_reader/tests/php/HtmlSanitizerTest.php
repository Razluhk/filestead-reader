<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Plain PHP runner, no PHPUnit needed: php tests/php/HtmlSanitizerTest.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/Service/SanitizerProfile.php';
require_once __DIR__ . '/../../lib/Service/HtmlSanitizer.php';

use OCA\FilesteadReader\Service\HtmlSanitizer;

$failures = 0;

function check(bool $condition, string $message): void {
    global $failures;
    if ($condition) {
        echo "ok   - {$message}\n";
        return;
    }
    $failures++;
    echo "FAIL - {$message}\n";
}

$sanitizer = new HtmlSanitizer();

// Script tags disappear together with their content.
$result = $sanitizer->sanitizeDocument(
    '<html><body><p>Hallo</p><script>alert(document.cookie)</script></body></html>',
    'a.html',
);
check(!str_contains($result, '<script'), 'script element is removed');
check(!str_contains($result, 'alert('), 'script content is removed');
check(str_contains($result, '<p>Hallo</p>'), 'ordinary text survives');

// Event handlers are removed even on allowed elements.
$result = $sanitizer->sanitizeDocument(
    '<body><img src="data:image/png;base64,AAA" onerror="alert(1)" alt="x"></body>',
    'a.html',
);
check(!str_contains($result, 'onerror'), 'onerror attribute is removed');
check(str_contains($result, 'data:image/png;base64,AAA'), 'inline png source survives');

// Handler names nobody knows yet are removed too, because the allow list is a
// positive list rather than a list of forbidden attributes.
$result = $sanitizer->sanitizeDocument(
    '<body><p onsomethingnew="x()">t</p></body>',
    'a.html',
);
check(!str_contains($result, 'onsomethingnew'), 'unknown on* attribute is removed');

// javascript: and relative links are dropped, http links are kept.
$result = $sanitizer->sanitizeDocument(
    '<body><a href="javascript:alert(1)">a</a>'
    . '<a href="/settings/admin">b</a>'
    . '<a href="https://example.org/x">c</a></body>',
    'a.html',
);
check(!str_contains($result, 'javascript:'), 'javascript: href is removed');
check(!str_contains($result, '/settings/admin'), 'relative href is removed');
check(str_contains($result, 'https://example.org/x'), 'https href survives');
check(str_contains($result, 'rel="noopener noreferrer nofollow"'), 'kept links get a safe rel');

// A link inside the document stays inside it: turning an anchor into a new tab
// would break every table of contents and every footnote back reference.
$result = $sanitizer->sanitizeDocument(
    '<body><a href="#kapitel">zum Kapitel</a><h2 id="kapitel">K</h2></body>',
    'a.html',
);
check(str_contains($result, 'href="#kapitel"'), 'fragment link survives');
check(!str_contains($result, 'target="_blank"'), 'fragment link does not open a new tab');

// Remote and svg image sources are refused, so nothing is fetched.
$result = $sanitizer->sanitizeDocument(
    '<body><img src="https://tracker.example/pixel.gif" alt="a">'
    . '<img src="data:image/svg+xml;base64,AAA" alt="b"></body>',
    'a.html',
);
check(!str_contains($result, 'tracker.example'), 'remote image source is removed');
check(!str_contains($result, 'svg+xml'), 'svg data source is removed');

// Style survives, but never as a resource loader.
$result = $sanitizer->sanitizeDocument(
    '<body><p style="color:red">a</p>'
    . '<p style="background:url(https://tracker.example/p.png)">b</p></body>',
    'a.html',
);
check(str_contains($result, 'style="color:red"'), 'harmless inline style survives');
check(!str_contains($result, 'tracker.example'), 'style with url() is removed');

// The same loader, spelled the way CSS allows: \75 is u, and a comment may
// stand between two tokens. The browser reads both, so the filter must too.
$result = $sanitizer->sanitizeDocument(
    '<body><p style="background:\\75rl(https://tracker.example/a.png)">a</p>'
    . '<p style="background:\\000075 rl(https://tracker.example/b.png)">b</p>'
    . '<p style="color:red/**/;background:url(https://tracker.example/c.png)">c</p></body>',
    'a.html',
);
check(!str_contains($result, 'tracker.example'), 'an escaped url() is removed as well');
check(!str_contains($result, 'style='), 'none of the three survives');

// Embedding elements are removed entirely.
$result = $sanitizer->sanitizeDocument(
    '<body><iframe src="https://example.org"></iframe>'
    . '<object data="x.swf"></object>'
    . '<form action="https://example.org"><input name="p"></form>'
    . '<style>body{background:url(https://tracker.example/x)}</style>'
    . '<p>rest</p></body>',
    'a.html',
);
foreach (['<iframe', '<object', '<form', '<input', 'tracker.example'] as $needle) {
    check(!str_contains($result, $needle), "embedding construct {$needle} is removed");
}
// The only style element left must be the viewer's own base stylesheet.
check(substr_count($result, '<style>') === 1, 'author style element is removed');
check(!str_contains($result, 'body{background'), 'author style rules are removed');
check(str_contains($result, '<p>rest</p>'), 'content after removed elements survives');

// Comments go, because some parsers treat conditional comments as markup.
$result = $sanitizer->sanitizeDocument('<body><!--[if IE]><script>x()</script><![endif]--><p>t</p></body>', 'a.html');
check(!str_contains($result, '<!--'), 'comments are removed');

// Unknown elements are unwrapped so their text is not lost.
$result = $sanitizer->sanitizeDocument('<body><marquee>lauftext</marquee></body>', 'a.html');
check(!str_contains($result, '<marquee'), 'unknown element is unwrapped');
check(str_contains($result, 'lauftext'), 'text of an unwrapped element survives');

// The title comes from the document, and is escaped.
$result = $sanitizer->sanitizeDocument('<html><head><title>Mein "Bericht"</title></head><body><p>t</p></body></html>', 'a.html');
check(str_contains($result, 'Mein &quot;Bericht&quot;'), 'document title is escaped into the head');
$result = $sanitizer->sanitizeDocument('<body><p>t</p></body>', 'fallback.html');
check(str_contains($result, '<title>fallback.html</title>'), 'file name is the title fallback');

// UTF-8 must survive the DOM round trip.
$result = $sanitizer->sanitizeDocument('<body><p>Grüße, Straße, 🎉</p></body>', 'a.html');
check(str_contains($result, 'Grüße, Straße, 🎉'), 'utf-8 content is preserved');

// Empty and broken input must not produce a fatal.
$result = $sanitizer->sanitizeDocument('', 'a.html');
// Source strings are English since the l10n switch; German comes from l10n/.
check(str_contains($result, 'no displayable content'), 'empty input yields the placeholder');
$result = $sanitizer->sanitizeDocument('<div><p>unclosed', 'a.html');
check(str_contains($result, 'unclosed'), 'unbalanced markup is recovered');

// No external entity may be resolved during parsing.
$xxe = '<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><body><p>&xxe;</p></body>';
$result = $sanitizer->sanitizeDocument($xxe, 'a.html');
check(!str_contains($result, 'root:'), 'external entity is not expanded');

echo $failures === 0 ? "\nall checks passed\n" : "\n{$failures} check(s) failed\n";
exit($failures === 0 ? 0 : 1);
