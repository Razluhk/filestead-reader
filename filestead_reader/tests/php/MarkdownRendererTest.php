<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Plain PHP runner, no PHPUnit needed:
 *   php tests/php/MarkdownRendererTest.php
 *
 * Needs the vendored dependencies, so it runs where composer/ is present.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../composer/autoload.php';
require_once __DIR__ . '/../../lib/Service/SanitizerProfile.php';
require_once __DIR__ . '/../../lib/Service/HtmlSanitizer.php';
require_once __DIR__ . '/../../lib/Service/DocumentPath.php';
require_once __DIR__ . '/../../lib/Service/MarkdownStylesheet.php';
require_once __DIR__ . '/../../lib/Service/DiagramRenderer.php';
require_once __DIR__ . '/../../lib/Service/EmojiNames.php';
require_once __DIR__ . '/../../lib/Service/MarkdownRenderer.php';

use OCA\FilesteadReader\Service\DiagramRenderer;
use OCA\FilesteadReader\Service\DocumentPath;
use OCA\FilesteadReader\Service\HtmlSanitizer;
use OCA\FilesteadReader\Service\InlineImageResolver;
use OCA\FilesteadReader\Service\MarkdownRenderer;
use OCA\FilesteadReader\Service\MarkdownStylesheet;
use OCA\FilesteadReader\Service\SanitizerProfile;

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

// InlineImageResolver only touches OCP types when a folder is passed, and the
// renderer is given none here, so a bare instance is enough.
require_once __DIR__ . '/../../lib/Service/InlineImageResolver.php';

$diagrams = new DiagramRenderer();

$renderer = new MarkdownRenderer(
    new HtmlSanitizer(),
    new InlineImageResolver(),
    new MarkdownStylesheet(),
    $diagrams,
);

function render(string $markdown): string {
    global $renderer;

    return $renderer->render($markdown, 'note.md', MarkdownStylesheet::THEME_LIGHT);
}

// --- the basics actually render -----------------------------------------

$result = render("# Titel\n\nEin *kursiver* Satz mit `Code`.\n");
check(str_contains($result, '<h1>Titel</h1>'), 'heading is rendered');
check(str_contains($result, '<em>kursiver</em>'), 'emphasis is rendered');
check(str_contains($result, '<code>Code</code>'), 'inline code is rendered');
check(str_contains($result, '<!DOCTYPE html>'), 'a complete document is returned');

// Tables are GitHub flavoured Markdown, not CommonMark, so they need the
// extension to be enabled.
$result = render("| a | b |\n| - | - |\n| 1 | 2 |\n");
check(str_contains($result, '<table>'), 'table is rendered');
check(str_contains($result, '<th>a</th>'), 'table header cell is rendered');
check(str_contains($result, '<div class="md-tablebox"><table>'), 'a table gets a scroll box');

// The column alignment is written in the delimiter row and must survive the
// filter, otherwise every number column silently falls back to left.
$result = render("| a | b | c |\n| :- | :-: | -: |\n| 1 | 2 | 3 |\n");
check(str_contains($result, '<th align="center">b</th>'), 'a centred column keeps its alignment');
check(str_contains($result, '<td align="right">3</td>'), 'a right aligned cell keeps its alignment');
check(str_contains($result, 'td[align=right]'), 'the stylesheet acts on the alignment');
$result = render("<table><tr><td align=\"javascript:alert(1)\">x</td></tr></table>\n");
check(!str_contains($result, 'javascript'), 'an alignment that is not one is dropped');

// Only a table that hangs in the reading column may widen itself towards the
// window. One inside a quote or a list item would tear itself out of the
// indent, so it is marked and the stylesheet leaves it in place.
$result = render("> | a | b |\n> | - | - |\n> | 1 | 2 |\n");
check(str_contains($result, 'md-tablebox md-tablebox-nested'), 'a table in a quote keeps to the quote');
$result = render("- Punkt\n\n  | a | b |\n  | - | - |\n  | 1 | 2 |\n");
check(str_contains($result, 'md-tablebox md-tablebox-nested'), 'a table in a list keeps to the list');

// --- callouts -------------------------------------------------------------

$result = render("> [!WARNING]\n> Das Laufwerk ist voll.\n");
check(str_contains($result, 'class="md-callout md-callout-warning"'), 'a warning quote becomes a callout');
check(str_contains($result, 'md-callout-title'), 'the callout carries a heading');
check(str_contains($result, 'Das Laufwerk ist voll.'), 'the text of the callout survives');
check(!str_contains($result, '[!WARNING]'), 'the marker itself is not shown');
$result = render("> [!note]\n> Klein geschrieben zaehlt auch.\n");
check(str_contains($result, 'md-callout-note'), 'the marker is read regardless of case');
// Compared against the markup, since the class name also appears in the
// stylesheet in the document head.
$result = render("> Ein ganz normales Zitat.\n");
check(!str_contains($result, 'class="md-callout'), 'an ordinary quote stays an ordinary quote');
$result = render("> [!UNFUG]\n> Text\n");
check(!str_contains($result, 'class="md-callout'), 'an unknown marker is left alone');
check(str_contains($result, '[!UNFUG]'), 'and its text stays visible');

// --- emoji short names ----------------------------------------------------

$result = render("Fertig :rocket: und :white_check_mark:\n");
check(str_contains($result, 'Fertig 🚀 und ✅'), 'known short names become characters');
$result = render("Ein :voelligunbekannt: Name\n");
check(str_contains($result, ':voelligunbekannt:'), 'an unknown name stays as it is');
// Inside code the colons are code and must survive as written, otherwise a
// dictionary literal or a ratio turns into a picture.
$result = render("`{'a':rocket:'b'}`\n");
check(str_contains($result, ':rocket:'), 'a short name inside code is left alone');
$result = render("```py\nx = {'a':rocket:'b'}\n```\n");
check(str_contains($result, ':rocket:'), 'a short name inside a code block is left alone');
$result = render(":thumbsup: :+1:\n");
check(str_contains($result, '👍 👍'), 'the plus and minus names work too');

// --- printing -------------------------------------------------------------

check(str_contains($result, '@media print{'), 'the document brings a print style');
check(str_contains($result, 'a[href^="http"]::after'), 'a link prints where it leads');

// --- raw HTML in Markdown is the reason this app exists ------------------

$result = render("Text\n\n<script>alert(document.cookie)</script>\n");
check(!str_contains($result, '<script'), 'raw script element in markdown is removed');
check(!str_contains($result, 'alert('), 'raw script content in markdown is removed');

$result = render("<img src=\"https://tracker.example/p.gif\" onerror=\"alert(1)\">\n");
check(!str_contains($result, 'onerror'), 'event handler on raw html is removed');
check(!str_contains($result, 'tracker.example'), 'remote image reference is dropped');

// A reference that cannot be resolved names the path, not the alt text: that
// is what tells the reader which file is missing and where it belongs.
$result = render("![Ein schoenes Bild](docs/architektur.png)\n");
// Source strings are English since the l10n switch; German comes from l10n/.
check(str_contains($result, 'Image not found: docs/architektur.png'), 'a missing image names its path');
check(!str_contains($result, 'Ein schoenes Bild'), 'the alt text does not stand in for the path');

$result = render("![extern](https://tracker.example/p.png)\n");
check(str_contains($result, 'External image not loaded'), 'a remote image says it was refused, not that it is missing');

$result = render("<iframe src=\"https://example.org\"></iframe>\n");
check(!str_contains($result, '<iframe'), 'raw iframe is removed');

$result = render("<div style=\"background:url(https://tracker.example/x.png)\">t</div>\n");
check(!str_contains($result, 'tracker.example'), 'url() in a style attribute is removed');

// A link written as Markdown must not become a javascript: url.
$result = render("[klick](javascript:alert(1))\n");
check(!str_contains($result, 'javascript:'), 'javascript link is refused');

$result = render("[extern](https://example.org/x)\n");
check(str_contains($result, 'https://example.org/x'), 'http link survives');
check(str_contains($result, 'rel="noopener noreferrer nofollow"'), 'external link gets a safe rel');

// --- classes: ours are kept, foreign ones are not ------------------------

$result = render("<span class=\"md-task\">a</span><span class=\"eigene-klasse\">b</span>\n");
check(str_contains($result, 'class="md-task"'), 'own class prefix is kept');
check(!str_contains($result, 'eigene-klasse'), 'foreign class is removed');

// --- code highlighting ---------------------------------------------------

$result = render("```php\n<?php echo 'hi';\n```\n");
check(str_contains($result, 'hljs'), 'fenced code with a language is highlighted');
check(str_contains($result, 'hljs-string'), 'a string inside the code is coloured');
check(!str_contains($result, '<?php echo'), 'code is escaped, not executed as markup');

$result = render("```wasfuereinesprache\ntext\n```\n");
check(str_contains($result, '<code'), 'unknown language still renders a code block');

// --- diagrams ------------------------------------------------------------

// A source that reads files from the server is refused outright, whether or
// not Graphviz is installed. This is the check that matters most: the diagram
// text comes from a document and is handed to an external program.
check($diagrams->render('digraph { a [image="/etc/passwd"] }') === null, 'a diagram that loads an image file is refused');
check($diagrams->render('digraph { a [shapefile="/etc/shadow"] }') === null, 'a diagram with shapefile is refused');
check($diagrams->render('digraph { graph [imagepath="/"] a -> b }') === null, 'a diagram with imagepath is refused');
check($diagrams->render('') === null, 'an empty diagram renders nothing');
check($diagrams->render(str_repeat('a', 40000)) === null, 'an oversized diagram is refused');

if ($diagrams->isAvailable()) {
    // Three ways DOT lets the same attribute be written without the plain
    // name ever appearing in front of its equals sign. All three reached the
    // file when only the raw text was searched, so they are the regression
    // guard for the check running on the parsed graph instead.
    check($diagrams->render('digraph { a [image/**/="/etc/passwd"] }') === null,
        'a comment between the attribute and its value does not hide it');
    check($diagrams->render('digraph { a ["image"="/etc/passwd"] }') === null,
        'a quoted attribute name does not hide it');
    check($diagrams->render('digraph { a ["ima"+"ge"="/etc/passwd"] }') === null,
        'an attribute name glued together does not hide it');

    $embedded = $diagrams->render('digraph { rankdir=LR; Anfrage -> Pruefung -> Ausgabe }');
    check(is_string($embedded) && str_starts_with($embedded, 'data:image/png;base64,'), 'a diagram becomes an embedded png');
    check($diagrams->render('digraph { kaputt') === null, 'a broken diagram renders nothing');

    $result = render("```dot\ndigraph { A -> B }\n```\n");
    check(str_contains($result, '<figure class="md-diagram">'), 'a dot block becomes a figure');
    check(str_contains($result, 'src="data:image/png;base64,'), 'the figure carries the rendered image');
    check(!str_contains($result, 'digraph { A -&gt; B }'), 'the source is replaced, not shown next to the picture');

    $result = render("```graphviz\ndigraph { A -> B }\n```\n");
    check(str_contains($result, '<figure class="md-diagram">'), 'graphviz is accepted as a language name too');

    $result = render("```dot\ndigraph { kaputt\n```\n");
    check(str_contains($result, 'md-diagram-failed'), 'a diagram that cannot be drawn says so');

    // Everything else must stay untouched. Compared against the markup, since
    // the class name also appears in the stylesheet in the document head.
    $result = render("```php\n<?php echo 1;\n```\n");
    check(!str_contains($result, '<figure class="md-diagram">'), 'an ordinary code block is not treated as a diagram');
    check(str_contains($result, 'hljs'), 'an ordinary code block is still highlighted');
} else {
    echo "skip - graphviz not installed, diagram rendering not exercised\n";
    $result = render("```dot\ndigraph { A -> B }\n```\n");
    check(str_contains($result, '<code'), 'without graphviz the diagram stays a code block');
}

// --- task lists become text, never form elements -------------------------

$result = render("- [x] erledigt\n- [ ] offen\n");
check(!str_contains($result, '<input'), 'task list emits no form element');
check(str_contains($result, 'md-task-done'), 'a done task is marked');
check(str_contains($result, '☐'), 'an open task keeps a marker');

// --- footnotes and their anchors -----------------------------------------

$result = render("Text mit Fussnote[^1]\n\n[^1]: Die Erklaerung.\n");
check(str_contains($result, 'Die Erklaerung.'), 'footnote text is rendered');
check(str_contains($result, 'footnote'), 'footnote markup survives the filter');
// A fragment link must stay in the document instead of opening a tab.
check(
    preg_match('/<a[^>]+href="#fn[^"]*"[^>]*target=/', $result) !== 1,
    'footnote link does not get target=_blank',
);

// --- table of contents ---------------------------------------------------

// The stylesheet always mentions the class names, so these look for the markup.
$short = render("# T\n\n## Eins\n\n## Zwei\n");
check(!str_contains($short, '<nav class="md-toc"'), 'short documents get no table of contents');

$long = render("# T\n\n## Eins\n\ntext\n\n## Zwei\n\ntext\n\n## Drei\n\ntext\n");
check(str_contains($long, '<nav class="md-toc"'), 'longer documents get a table of contents');
check(str_contains($long, 'href="#md-eins"'), 'table of contents links to the heading anchor');

// A German heading produces an anchor with an umlaut in it. Dropping the id
// would leave the entry in the table of contents pointing at nothing.
$umlaut = render("# T\n\n## Grösse\n\ntext\n\n## Über uns\n\ntext\n\n## Weiss\n\ntext\n");
check(str_contains($umlaut, 'id="md-grösse"'), 'an anchor with an umlaut keeps its id');
check(str_contains($umlaut, 'id="md-über-uns"'), 'an anchor starting with an umlaut keeps its id');

// --- front matter --------------------------------------------------------

$result = render("---\ntitel: Mein Text\nautor: Chris\n---\n\n# Inhalt\n");
check(str_contains($result, 'md-frontmatter'), 'front matter becomes a header block');
// The title comes first; the apparatus follows it. Compared against the markup,
// because the class name also appears in the stylesheet in the document head.
check(
    strpos($result, '<h1>Inhalt</h1>') < strpos($result, '<dl class="md-frontmatter">'),
    'the heading stays above the front matter block',
);
$noTitle = render("---\ntitel: X\n---\n\nNur ein Absatz.\n");
check(
    strpos($noTitle, '<dl class="md-frontmatter">') < strpos($noTitle, 'Nur ein Absatz'),
    'without a heading the block goes to the top',
);
check(str_contains($result, 'Mein Text'), 'front matter value is shown');
check(!str_contains($result, '---'), 'front matter delimiters do not leak into the text');
// Dates are shown as written, not as the Unix timestamp Symfony's YAML
// parser makes of an unquoted date (seen on the station on 2026-10-24).
$dated = render("---\nstand: 2026-10-24\ntermin: 2026-11-03 14:30:00\nnummer: 42\n---\n\nText\n");
check(str_contains($dated, '<dd>2026-10-24</dd>'), 'a bare date in the front matter stays a date');
check(str_contains($dated, '<dd>2026-11-03 14:30</dd>'), 'a date with a time keeps the time');
check(!str_contains($dated, '1792800000'), 'no timestamp leaks into the header block');
check(str_contains($dated, '<dd>42</dd>'), 'numbers are still shown as numbers');

// --- themes --------------------------------------------------------------

$light = $renderer->render('# x', 'a.md', MarkdownStylesheet::THEME_LIGHT);
$dark = $renderer->render('# x', 'a.md', MarkdownStylesheet::THEME_DARK);
check(str_contains($light, 'color-scheme:light'), 'light theme declares a light scheme');
check(str_contains($dark, 'color-scheme:dark'), 'dark theme declares a dark scheme');
check($light !== $dark, 'the two themes produce different pages');
check(MarkdownStylesheet::isKnownTheme('dark'), 'dark is a known theme');
check(!MarkdownStylesheet::isKnownTheme('sepia'), 'an unknown theme is rejected');

// --- source mode ---------------------------------------------------------

$result = $renderer->renderSource("# Titel\n<script>alert(1)</script>\n", 'a.md', 'light');
check(str_contains($result, 'md-source'), 'source mode renders the source block');
check(!str_contains($result, '<script'), 'source mode escapes html instead of emitting it');
check(str_contains($result, '&lt;script&gt;'), 'source mode shows the markup as text');
check(str_contains($result, '# Titel'), 'source mode shows the markdown unrendered');
// Spec change: the source view used to be a table with a row per line, which
// cost some seventy-five times the file in markup and drove long files into
// the memory limit. Numbers and text are two blocks now.
check(str_contains($result, 'md-source-numbers'), 'source mode has a line number column');
check(str_contains($result, "1\n2\n3"), 'the numbers run one per line');
check(str_contains($result, 'aria-hidden="true"'), 'the numbers are hidden from screen readers');

// The markup a source view produces has to stay proportional to the file.
// A file of bare line breaks is the worst case: nothing but numbers.
$manyLines = str_repeat("\n", 20000);
$result = $renderer->renderSource($manyLines, 'many.md', MarkdownStylesheet::THEME_LIGHT);
$ratio = strlen($result) / strlen($manyLines);
check($ratio < 10, sprintf('source markup stays proportional to the file (x%.1f)', $ratio));

// A file too long for the view says so instead of being rendered whole.
$huge = str_repeat("\n", 4 * 1024 * 1024);
$result = $renderer->renderSource($huge, 'huge.md', MarkdownStylesheet::THEME_LIGHT);
check(str_contains($result, 'md-source-cut'), 'an over-long file is cut with a notice');
check(strlen($result) < 20 * 1024 * 1024, 'the cut actually bounds the output');

// --- graphviz must not read files -----------------------------------------
// Only meaningful where dot exists; elsewhere every diagram stays a code
// block anyway and the checks would prove nothing.
if ($diagrams->isAvailable()) {
    // An HTML-like label carries its own way to the disk: a table cell with
    // <IMG SRC="..."> makes Graphviz read that file and draw it into the
    // picture. Tried against the running instance, a server image really was
    // embedded, so the whole diagram is refused.
    $htmlLabel = "```dot\ndigraph { a [label=<<TABLE><TR><TD>"
        . "<IMG SRC=\"/var/www/html/core/img/logo/logo.png\"/></TD></TR></TABLE>>] }\n```\n";
    $result = render($htmlLabel);
    check(!str_contains($result, 'data:image/png'), 'a diagram with an html label is not drawn');
    check(str_contains($result, 'md-diagram-failed'), 'the refused diagram says so');

    // A label that merely contains angle brackets as text is not an html
    // label and must keep working: the parser tells the two apart, we do not.
    $textLabel = "```dot\ndigraph { a [label=\"<nicht html>\"] }\n```\n";
    $result = render($textLabel);
    check(str_contains($result, 'data:image/png'), 'a text label with angle brackets still renders');

    // The classic file reading attributes stay refused.
    $imageAttribute = "```dot\ndigraph { a [image=\"/var/www/html/core/img/logo/logo.png\"] }\n```\n";
    $result = render($imageAttribute);
    check(!str_contains($result, 'data:image/png'), 'a diagram with an image attribute is not drawn');
}

// --- broken front matter does not take the page down ----------------------
// Invalid YAML between the fences used to throw all the way out of the
// renderer, so the endpoint answered with a framework error page instead of
// a sandboxed one.
$broken = "---\ntitle: \"unterminated\n\tbad: value\nlist: [1, 2\n---\n\n# Ueberschrift\n\nText.\n";
$result = render($broken);
check(str_contains($result, '<h1>Ueberschrift</h1>'), 'a document with broken front matter still renders');
check(str_contains($result, 'unterminated'), 'the broken front matter is shown as text');
// The stylesheet names every class, so the markup itself has to be matched.
check(!str_contains($result, '<dl class="md-frontmatter">'), 'no metadata block is built from unparsable front matter');

// Valid front matter is untouched by that fallback.
$result = render("---\ntitel: Gut\n---\n\n# Da\n");
check(str_contains($result, '<dl class="md-frontmatter">'), 'valid front matter still becomes a metadata block');

// --- empty and odd input -------------------------------------------------

$result = render('');
check(str_contains($result, 'md-empty'), 'an empty file says so');

$result = render("\xEF\xBB\xBF# Mit BOM\n");
check(str_contains($result, '<h1>Mit BOM</h1>'), 'a byte order mark does not break the heading');

$result = render("Zeile1\r\nZeile2\r\n");
check(str_contains($result, 'Zeile1'), 'windows line endings are handled');

// --- path resolution, the part that must not let anyone out --------------

check(DocumentPath::resolve('bild.png', 'notizen') === 'notizen/bild.png', 'relative image resolves next to the document');
check(DocumentPath::resolve('unter/bild.png', 'notizen') === 'notizen/unter/bild.png', 'subfolder reference resolves');
check(DocumentPath::resolve('/bilder/x.png', 'notizen') === 'bilder/x.png', 'leading slash means the top of the user folder');
check(DocumentPath::resolve('../bild.png', 'notizen') === 'bild.png', 'one level up stays inside the user folder');
check(DocumentPath::resolve('../../bild.png', 'notizen') === null, 'walking above the user folder is refused');
check(DocumentPath::resolve('../../../etc/passwd', 'a/b') === null, 'deep traversal is refused');
check(DocumentPath::resolve('%2e%2e%2f%2e%2e%2fx.png', 'a') === null, 'url encoded traversal is refused');
check(DocumentPath::resolve('https://example.org/x.png', 'a') === null, 'absolute url is not a local file');
check(DocumentPath::resolve('//example.org/x.png', 'a') === null, 'protocol relative url is not a local file');
check(DocumentPath::resolve('data:image/png;base64,AAA', 'a') === null, 'data uri is not a local file');
check(DocumentPath::resolve('bild.png?v=2', 'a') === 'a/bild.png', 'a query string is stripped');
check(DocumentPath::resolve('mein%20bild.png', 'a') === 'a/mein bild.png', 'percent encoding is decoded');
check(DocumentPath::resolve('', 'a') === null, 'an empty reference is refused');
check(DocumentPath::resolve("x\0.png", 'a') === null, 'a null byte is refused');

// --- the profile decides what markdown may widen -------------------------

$profile = SanitizerProfile::markdown();
check($profile->acceptsClassValue('md-task'), 'own class is accepted');
check($profile->acceptsClassValue('hljs-keyword'), 'highlighter class is accepted');
check(!$profile->acceptsClassValue('md-task fremd'), 'one foreign name rejects the whole attribute');
check(!$profile->acceptsClassValue(''), 'an empty class attribute is rejected');
check(!SanitizerProfile::html()->acceptsClassValue('md-task'), 'the html profile accepts no classes at all');

// --- every class the renderer emits passes the markdown profile -----------
// A class with a prefix the profile does not know would be stripped silently:
// the feature would arrive unstyled, with no error anywhere. This walks the
// renderer source for emitted class literals and runs every token through the
// profile, so a new prefix has to be added on both sides to stay green.
$rendererSource = (string)file_get_contents(__DIR__ . '/../../lib/Service/MarkdownRenderer.php');
$emittedClasses = [];
preg_match_all("/setAttribute\\('class', '([^']+)'/", $rendererSource, $foundAttributes);
preg_match_all('/class="([A-Za-z0-9_ -]+)"/', $rendererSource, $foundLiterals);
foreach (array_merge($foundAttributes[1], $foundLiterals[1]) as $list) {
    foreach (preg_split('/\s+/', trim($list)) ?: [] as $name) {
        if ($name !== '') {
            $emittedClasses[$name] = true;
        }
    }
}
check($emittedClasses !== [], 'the guard actually found emitted classes');
$markdownProfile = SanitizerProfile::markdown();
foreach (array_keys($emittedClasses) as $name) {
    check($markdownProfile->acceptsClassValue($name), "emitted class '{$name}' passes the profile");
}

echo "\n";
if ($failures > 0) {
    echo "{$failures} check(s) failed\n";
    exit(1);
}
echo "all checks passed\n";
