<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Service;

use DOMDocument;
use DOMElement;
use DOMText;
use DOMXPath;
use Highlight\Highlighter;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Attributes\AttributesExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\DescriptionList\DescriptionListExtension;
use League\CommonMark\Extension\Footnote\FootnoteExtension;
use League\CommonMark\Extension\FrontMatter\Exception\InvalidFrontMatterException;
use League\CommonMark\Extension\FrontMatter\FrontMatterExtension;
use League\CommonMark\Extension\FrontMatter\Output\RenderedContentWithFrontMatter;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\MarkdownConverter;
use OCP\Files\Folder;
use OCP\IL10N;
use Throwable;

/**
 * Renders Markdown into a self contained, sandboxed reading page.
 *
 * The whole point of doing this on the server is that the result passes through
 * the same allow list a foreign HTML file does. Markdown may embed raw HTML,
 * and that is exactly where a viewer that renders in the browser gets weak.
 * Here the pipeline is fixed and has no way around the filter:
 *
 *   Markdown -> CommonMark -> post processing -> HtmlSanitizer -> page
 *
 * Nothing in the result reaches the network: images are embedded as data URIs
 * by InlineImageResolver, code is highlighted here, and no script is emitted.
 */
final class MarkdownRenderer {
    /** A table of contents below this many headings is more noise than help. */
    private const TOC_MIN_HEADINGS = 3;

    /** Headings that make it into the table of contents. */
    private const TOC_LEVELS = ['h2', 'h3'];

    /**
     * Holds the fragment while it is a document. Everything directly below it
     * is a block of the reading column itself, which is how a top level table
     * is told apart from one inside a quote or a list item.
     */
    private const ROOT_ID = 'md-root';

    /** The GitHub callout markers, with the heading each one carries. */
    private const CALLOUTS = [
        'note' => 'Note',
        'tip' => 'Tip',
        'important' => 'Important',
        'warning' => 'Warning',
        'caution' => 'Caution',
    ];

    /**
     * Diagram budget of one document. Every block costs up to two Graphviz
     * runs of DiagramRenderer::TIMEOUT_SECONDS each, and PHP's execution time
     * limit does not count the time spent waiting on the process, so without
     * a budget a single crafted file could hold a worker for many minutes.
     * Blocks beyond the budget simply stay code blocks, like on an instance
     * without Graphviz.
     */
    private const DIAGRAM_BUDGET_COUNT = 20;
    private const DIAGRAM_BUDGET_SECONDS = 20;

    /**
     * Bytes all diagrams of one document may add up to. Each single picture
     * may be several megabytes, so a count alone does not bound the page: the
     * data URIs are text in the document, and twenty large ones would weigh
     * more than a hundred megabytes.
     */
    private const DIAGRAM_BUDGET_BYTES = 8 * 1024 * 1024;

    /**
     * Ceiling for the markup the source view produces.
     *
     * The document limit alone is not one: the source view writes something
     * per line, so a file of many short lines costs far more than its own
     * size. A file of ordinary prose lines never comes near this; a file that
     * is mostly line breaks stops here instead of in the memory limit.
     */
    private const MAX_SOURCE_BYTES = 8 * 1024 * 1024;

    public function __construct(
        private readonly HtmlSanitizer $sanitizer,
        private readonly InlineImageResolver $imageResolver,
        private readonly MarkdownStylesheet $stylesheet,
        private readonly DiagramRenderer $diagramRenderer,
        // Nullable so the plain test runners can build the service without a
        // Nextcloud server; without it the English source strings are shown.
        private readonly ?IL10N $l = null,
    ) {
    }

    /**
     * @param string $markdown the file contents
     * @param string $fileName used as the page title
     * @param string $theme MarkdownStylesheet::THEME_LIGHT or THEME_DARK
     * @param Folder|null $userFolder boundary for image lookups, null disables them
     * @param Folder|null $documentFolder folder the document lives in
     */
    public function render(
        string $markdown,
        string $fileName,
        string $theme,
        ?Folder $userFolder = null,
        ?Folder $documentFolder = null,
    ): string {
        $markdown = $this->normalizeInput($markdown);

        try {
            $converted = $this->converter()->convert($markdown);
        } catch (InvalidFrontMatterException) {
            // Broken YAML between the fences is a written mistake, not a
            // reason to fail the view: the document is shown without the
            // header block, with its front matter left as ordinary text.
            $converted = $this->converter()->convert($this->hideFrontMatter($markdown));
        }
        $body = $converted->getContent();

        $frontMatter = $converted instanceof RenderedContentWithFrontMatter
            ? $converted->getFrontMatter()
            : null;

        // The steps below are order-sensitive; the hard constraints are:
        // renderDiagrams needs the raw textContent of its code blocks, so it
        // must run before highlightCode replaces them with hljs markup;
        // wrapTables reads which tables hang directly in the reading column,
        // so it must run before anything re-parents them; and the table of
        // contents is built last, from the anchors everything else left behind.
        $document = $this->loadFragment($body);
        $this->embedImages($document, $userFolder, $documentFolder);
        $this->rewriteTaskMarkers($document);
        // Before highlighting, so a block that became a picture is not also
        // coloured as source code.
        $this->renderDiagrams($document);
        $this->highlightCode($document);
        $this->wrapTables($document);
        $this->markCallouts($document);
        $this->replaceEmojiNames($document);
        $toc = $this->buildTableOfContents($document);

        $root = $document->getElementById(self::ROOT_ID);
        if (!$root instanceof DOMElement) {
            return $this->wrap($fileName, '', $theme);
        }

        if ($this->firstElement($root) === null && trim((string)$root->textContent) === '') {
            $empty = $document->createElement('p');
            $empty->setAttribute('class', 'md-empty');
            $empty->textContent = $this->t('This file has no content.');
            $root->appendChild($empty);
        }

        $this->placeHead($document, $root, $this->renderFrontMatter($frontMatter) . $toc);

        // One filter for everything, including the parts we generated
        // ourselves. A bug in our own markup is caught by the same net. The
        // tree is handed over as it is; serializing it only to parse it again
        // was a full extra libxml cycle for nothing.
        $safe = $this->sanitizer->sanitizeRoot($root, SanitizerProfile::markdown());

        return $this->wrap($fileName, $safe, $theme);
    }

    /**
     * Shows the file as it was written, with line numbers.
     *
     * Nothing is parsed here, the text is escaped and placed in a code block,
     * so this mode is also the honest answer to "what does the file actually
     * contain" when the rendered view surprises the reader.
     */
    public function renderSource(string $markdown, string $fileName, string $theme): string {
        $lines = explode("\n", $this->normalizeInput($markdown));
        $total = count($lines);

        // Numbers and text are two blocks, not a table row per line. A row per
        // line carried the same content at some seventy-five times the markup,
        // and the DOM step then walked a node per cell: a file of a few
        // million short lines reached the memory limit on the way. Two blocks
        // keep both the markup and the node count proportional to the text.
        $numbers = '';
        $body = '';
        $used = 0;
        $shown = 0;

        foreach ($lines as $index => $line) {
            $escaped = $this->escape($line);
            $number = (string)($index + 1);
            $used += strlen($escaped) + strlen($number) + 2;
            if ($used > self::MAX_SOURCE_BYTES && $shown > 0) {
                break;
            }
            $numbers .= $number . "\n";
            $body .= $escaped . "\n";
            $shown++;
        }

        $content = '';
        if ($shown < $total) {
            // Said before the text, not after it: a reader who stops halfway
            // through a truncated file would never reach a closing note.
            $content .= '<p class="md-source-cut">'
                . $this->escape($this->t(
                    'This file is too long for the source view: only the first %1$s of %2$s lines are shown.',
                    [number_format($shown), number_format($total)],
                ))
                . '</p>';
        }

        $content .= '<div class="md-source">'
            // The numbers are a reading aid, not content: read aloud they
            // would put a number in front of every line.
            . '<pre class="md-source-numbers" aria-hidden="true">' . rtrim($numbers, "\n") . '</pre>'
            . '<pre class="md-source-text">' . rtrim($body, "\n") . '</pre>'
            . '</div>';

        // Runs through the same filter, even though every character was escaped
        // just now: no output of this app leaves without passing the allow list.
        $safe = $this->sanitizer->sanitizeFragment($content, SanitizerProfile::markdown());

        return $this->wrap($fileName, $safe, $theme);
    }

    private function converter(): MarkdownConverter {
        $environment = new Environment([
            // Raw HTML is deliberately allowed through the parser. Stripping it
            // here would only hide it from the sanitizer, which is the layer
            // that is actually meant to judge it.
            'html_input' => 'allow',
            // Still refused early: a javascript: link never has a good reason.
            'allow_unsafe_links' => false,
            'max_nesting_level' => 100,
            'heading_permalink' => [
                'html_class' => 'md-anchor',
                'id_prefix' => 'md',
                'fragment_prefix' => 'md',
                'insert' => 'after',
                'min_heading_level' => 2,
                'max_heading_level' => 4,
                'symbol' => '#',
                'aria_hidden' => true,
            ],
            'footnote' => [
                'container_class' => 'footnotes',
                'ref_class' => 'footnote-ref',
                'backref_class' => 'footnote-backref',
            ],
        ]);

        $environment->addExtension(new CommonMarkCoreExtension());

        // The GitHub flavoured parts are added one by one rather than through
        // GithubFlavoredMarkdownExtension, to leave out DisallowedRawHtml.
        // That extension escapes tags like <script> into visible text, which
        // would put the script source in front of the reader and hide the
        // element from the sanitizer, the layer that would drop it together
        // with its content. One filter decides, and it is the stricter one.
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new StrikethroughExtension());
        $environment->addExtension(new AutolinkExtension());
        $environment->addExtension(new TaskListExtension());
        $environment->addExtension(new FootnoteExtension());
        $environment->addExtension(new DescriptionListExtension());
        $environment->addExtension(new AttributesExtension());
        // Own data parser: the stock one turns unquoted dates into timestamps.
        $environment->addExtension(new FrontMatterExtension(new DatedFrontMatterParser()));
        $environment->addExtension(new HeadingPermalinkExtension());

        return new MarkdownConverter($environment);
    }

    /**
     * Takes the fences off an opening front matter block so the parser reads
     * it as text instead of trying to make YAML of it again.
     */
    private function hideFrontMatter(string $markdown): string {
        if (!str_starts_with($markdown, "---\n")) {
            return $markdown;
        }

        $end = strpos($markdown, "\n---", 3);
        if ($end === false) {
            return $markdown;
        }

        // Kept as an indented block: the lines stay visible exactly as they
        // were written, which is what lets the author see the mistake.
        $block = substr($markdown, 4, $end - 3);
        $rest = substr($markdown, $end + 4);

        return "````\n" . rtrim($block, "\n") . "\n````\n" . $rest;
    }

    /** Strips a BOM and normalizes line endings, which CommonMark expects. */
    private function normalizeInput(string $markdown): string {
        if (str_starts_with($markdown, "\xEF\xBB\xBF")) {
            $markdown = substr($markdown, 3);
        }
        if (!mb_check_encoding($markdown, 'UTF-8')) {
            // A file saved as latin1 would otherwise render as broken glyphs.
            $converted = mb_convert_encoding($markdown, 'UTF-8', 'Windows-1252');
            $markdown = is_string($converted) ? $converted : $markdown;
        }

        return str_replace(["\r\n", "\r"], "\n", $markdown);
    }

    private function loadFragment(string $html): DOMDocument {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">'
            . '<div id="' . self::ROOT_ID . '">' . $html . '</div>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $document;
    }

    /**
     * Replaces references to files in the instance by embedded bytes. Every
     * src that is not resolvable is left alone and dropped by the sanitizer.
     */
    private function embedImages(DOMDocument $document, ?Folder $userFolder, ?Folder $documentFolder): void {
        // Without the folders nothing can be looked up, but the images still
        // have to be reported: the sanitizer would drop them silently and the
        // reader would see a gap with no explanation.
        $canResolve = $userFolder !== null && $documentFolder !== null;
        if ($canResolve) {
            $this->imageResolver->beginDocument();
        }

        // Each distinct reference is read and encoded once; a repeat reuses the
        // data URI. The budget is still charged per occurrence, because every
        // occurrence puts the bytes into the page again.
        $memo = [];

        foreach ($this->elements($document, '//img[@src]') as $image) {
            $source = $image->getAttribute('src');
            if (str_starts_with($source, 'data:')) {
                continue;
            }

            if (array_key_exists($source, $memo)) {
                [$uri, $bytes] = $memo[$source];
                $embedded = $uri !== null && $this->imageResolver->chargeRepeat($bytes)
                    ? $uri
                    : null;
            } else {
                $embedded = $canResolve
                    ? $this->imageResolver->resolve($userFolder, $documentFolder, $source)
                    : null;
                $memo[$source] = [$embedded, $embedded === null ? 0 : $this->embeddedBytes($embedded)];
            }
            if ($embedded !== null) {
                $image->setAttribute('src', $embedded);
                continue;
            }

            // Saying so is better than a broken image icon: the reader can tell
            // a deliberately blocked remote image from a file that is missing.
            // The reference itself is named, not the alt text, because that is
            // what tells the reader which file to put where.
            // The reference is only named for local ones. A remote URL would
            // put the foreign host in front of the reader as text, and it says
            // nothing useful: that image was refused on purpose, not lost.
            $remote = is_string(parse_url($source, PHP_URL_SCHEME)) || str_starts_with($source, '//');
            $note = $document->createElement('span');
            $note->setAttribute('class', $remote ? 'md-image-blocked' : 'md-image-missing');
            $note->textContent = $remote
                ? $this->t('External image not loaded')
                : $this->t('Image not found: %s', [$this->shorten($source)]);
            $image->parentNode?->replaceChild($note, $image);
        }
    }

    /**
     * Puts every table into a scroll box of its own.
     *
     * The box is what may be wider than the reading column, and it is the box
     * that scrolls sideways. The table inside keeps its natural width, so a
     * narrow table stays narrow and can be centred, while a wide one fills the
     * strip and scrolls. Doing this on the table element itself is what tilted
     * the layout: one element cannot both be the centred content and the
     * scrolling frame around it.
     *
     * A table inside a quote or a list item is marked as such, because only a
     * box that hangs directly in the reading column may widen itself towards
     * the window. The stylesheet explains why: the widening is measured from
     * the centre of the surrounding block, and a quote or list item is indented
     * rather than centred, so the same measurement would tear the table out of
     * the quote bar it belongs to.
     */
    private function wrapTables(DOMDocument $document): void {
        foreach ($this->elements($document, '//table') as $table) {
            $parent = $table->parentNode;
            if ($parent === null) {
                continue;
            }

            $inColumn = $parent instanceof DOMElement
                && $parent->getAttribute('id') === self::ROOT_ID;

            $box = $document->createElement('div');
            $box->setAttribute('class', $inColumn ? 'md-tablebox' : 'md-tablebox md-tablebox-nested');
            $parent->replaceChild($box, $table);
            $box->appendChild($table);
        }
    }

    /**
     * Turns a quote that opens with [!NOTE] and its siblings into a callout.
     *
     * The notation comes from GitHub and is by now written everywhere, so a
     * reader who meets it here should see the box they expect rather than a
     * quote whose first line is a stray marker. Nothing is parsed twice: the
     * quote is already a quote, this only names it and takes the marker out of
     * the text.
     */
    private function markCallouts(DOMDocument $document): void {
        foreach ($this->elements($document, '//blockquote') as $quote) {
            $paragraph = $this->firstElement($quote);
            if ($paragraph === null || strtolower($paragraph->nodeName) !== 'p') {
                continue;
            }

            $first = $paragraph->firstChild;
            if (!$first instanceof DOMText) {
                continue;
            }
            if (preg_match('/^\s*\[!(' . implode('|', array_keys(self::CALLOUTS)) . ')\]\s*/i',
                    $first->nodeValue ?? '', $found) !== 1) {
                continue;
            }

            $kind = strtolower($found[1]);
            $quote->setAttribute('class', 'md-callout md-callout-' . $kind);

            // What is left of the first line after the marker is the text the
            // author wrote, so only the marker itself goes.
            $first->nodeValue = (string)substr((string)$first->nodeValue, strlen($found[0]));
            if (trim($paragraph->textContent) === '' && $this->firstElement($paragraph) === null) {
                $quote->removeChild($paragraph);
            }

            $title = $document->createElement('p', $this->t(self::CALLOUTS[$kind]));
            $title->setAttribute('class', 'md-callout-title');
            $quote->insertBefore($title, $quote->firstChild);
        }
    }

    /**
     * Writes out the emoji short names, :rocket: and its kind.
     *
     * Done on the text of the finished document rather than on the Markdown,
     * for two reasons: a name inside a code block or a code span is code and
     * must stay legible as written, and the colons of a link or an attribute
     * are never touched this way because those are not text nodes.
     *
     * A name that is not in the list stays as it was. Guessing at it would be
     * worse than leaving the reader with what the author typed.
     */
    private function replaceEmojiNames(DOMDocument $document): void {
        $names = EmojiNames::all();
        $texts = $this->elements(
            $document,
            '//text()[not(ancestor::code) and not(ancestor::pre)]',
            DOMText::class,
        );

        foreach ($texts as $text) {
            $value = (string)$text->nodeValue;
            if (!str_contains($value, ':')) {
                continue;
            }

            $replaced = (string)preg_replace_callback(
                '/:([a-z0-9_+-]{1,40}):/i',
                static fn (array $found): string => $names[strtolower($found[1])] ?? $found[0],
                $value,
            );
            if ($replaced !== $value) {
                $text->nodeValue = $replaced;
            }
        }
    }

    /**
     * @return int the raw bytes a data URI carries, from its base64 length.
     *             Off by at most two padding bytes, which is nothing against
     *             a budget measured in megabytes.
     */
    private function embeddedBytes(string $dataUri): int {
        $comma = strpos($dataUri, ',');
        $payload = $comma === false ? 0 : strlen($dataUri) - $comma - 1;

        return intdiv($payload * 3, 4);
    }

    /** @return DOMElement|null the first child element, text nodes skipped */
    private function firstElement(DOMElement $node): ?DOMElement {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Task list items arrive as disabled checkboxes. A form element has no
     * business in a reading view, so they become marked up text instead.
     */
    private function rewriteTaskMarkers(DOMDocument $document): void {
        foreach ($this->elements($document, '//input') as $input) {
            $parent = $input->parentNode;
            if ($parent === null) {
                continue;
            }
            if (strtolower($input->getAttribute('type')) !== 'checkbox') {
                $parent->removeChild($input);
                continue;
            }

            $done = $input->hasAttribute('checked');
            $marker = $document->createElement('span', $done ? '☑' : '☐');
            $marker->setAttribute('class', $done ? 'md-task md-task-done' : 'md-task');
            $parent->replaceChild($marker, $input);

            if ($parent instanceof DOMElement) {
                // Lets the stylesheet pull the list item out of the bullet
                // list without touching ordinary items.
                $parent->setAttribute('class', trim($parent->getAttribute('class') . ' md-taskitem'));
            }
        }
    }

    /**
     * Replaces diagram blocks by the picture they describe.
     *
     * A block that cannot be rendered is left exactly as it is and ends up as
     * an ordinary code block, which is also what happens on an instance
     * without Graphviz.
     */
    private function renderDiagrams(DOMDocument $document): void {
        if (!$this->diagramRenderer->isAvailable()) {
            return;
        }

        $rendered = 0;
        $spentBytes = 0;
        $deadline = microtime(true) + self::DIAGRAM_BUDGET_SECONDS;

        foreach ($this->elements($document, '//pre/code[@class]') as $code) {
            $language = $this->languageOf($code->getAttribute('class'));
            if ($language === null
                || !in_array(strtolower($language), DiagramRenderer::LANGUAGES, true)) {
                continue;
            }

            $pre = $code->parentNode;
            if (!$pre instanceof DOMElement || $pre->parentNode === null) {
                continue;
            }

            if ($rendered >= self::DIAGRAM_BUDGET_COUNT
                || $spentBytes >= self::DIAGRAM_BUDGET_BYTES
                || microtime(true) > $deadline) {
                $note = $document->createElement('span');
                $note->setAttribute('class', 'md-diagram-failed');
                $note->textContent = $this->t('Diagram limit for this document reached, block kept as source');
                $pre->parentNode->insertBefore($note, $pre);
                continue;
            }
            $rendered++;

            // The deadline goes along, so a diagram started just before it
            // cannot run its own full timeout on top of the document budget.
            $embedded = $this->diagramRenderer->render($code->textContent, $deadline);
            if ($embedded !== null) {
                $spentBytes += strlen($embedded);
            }

            if ($embedded === null) {
                // Saying nothing would leave the reader wondering why the
                // block looks like source instead of a picture.
                $note = $document->createElement('span');
                $note->setAttribute('class', 'md-diagram-failed');
                $note->textContent = $this->t('Diagram could not be drawn');
                $pre->parentNode->insertBefore($note, $pre);
                continue;
            }

            $figure = $document->createElement('figure');
            $figure->setAttribute('class', 'md-diagram');
            $image = $document->createElement('img');
            $image->setAttribute('src', $embedded);
            $image->setAttribute('alt', $this->t('Diagram'));
            $figure->appendChild($image);
            $pre->parentNode->replaceChild($figure, $pre);
        }
    }

    /** Colours fenced code blocks that declare a language. */
    private function highlightCode(DOMDocument $document): void {
        $highlighter = new Highlighter();
        $highlighter->setAutodetectLanguages([]);

        foreach ($this->elements($document, '//pre/code[@class]') as $code) {
            $language = $this->languageOf($code->getAttribute('class'));
            if ($language === null) {
                continue;
            }

            try {
                $result = $highlighter->highlight($language, $code->textContent);
            } catch (Throwable) {
                // Unknown language, or a highlighter that gave up: the plain
                // code block is a perfectly good fallback.
                continue;
            }

            $this->replaceChildrenWithHtml($document, $code, $result->value);
            $code->setAttribute('class', 'language-' . $result->language . ' hljs');
        }
    }

    private function languageOf(string $classAttribute): ?string {
        foreach (preg_split('/\s+/', trim($classAttribute)) ?: [] as $class) {
            if (str_starts_with($class, 'language-')) {
                $language = substr($class, strlen('language-'));

                return preg_match('/^[A-Za-z0-9#+_-]{1,30}$/', $language) === 1 ? $language : null;
            }
        }

        return null;
    }

    /** Parses a snippet and moves its nodes into the target element. */
    private function replaceChildrenWithHtml(DOMDocument $document, DOMElement $target, string $html): void {
        $fragment = $document->createDocumentFragment();
        // The highlighter emits well formed spans, but a failure here must not
        // wipe the code: only replace once we know the parse worked.
        $previous = libxml_use_internal_errors(true);
        $ok = $fragment->appendXML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$ok || !$fragment->hasChildNodes()) {
            return;
        }

        while ($target->firstChild !== null) {
            $target->removeChild($target->firstChild);
        }
        $target->appendChild($fragment);
    }

    /**
     * Builds a table of contents from the permalink anchors the parser placed
     * in the headings. Returns an empty string for short documents.
     */
    private function buildTableOfContents(DOMDocument $document): string {
        $entries = [];
        $query = implode(' | ', array_map(
            static fn (string $tag): string => '//' . $tag . '//a[@class="md-anchor"]',
            self::TOC_LEVELS,
        ));

        foreach ($this->elements($document, $query) as $anchor) {
            $heading = $anchor->parentNode;
            if (!$heading instanceof DOMElement) {
                continue;
            }
            $id = $anchor->getAttribute('id');
            $title = trim(str_replace('#', '', $heading->textContent));
            if ($id === '' || $title === '') {
                continue;
            }
            $entries[] = ['id' => $id, 'title' => $title, 'level' => strtolower($heading->nodeName)];
        }

        if (count($entries) < self::TOC_MIN_HEADINGS) {
            return '';
        }

        $items = '';
        foreach ($entries as $entry) {
            $items .= '<li class="md-toc-' . ($entry['level'] === 'h2' ? 'main' : 'sub') . '">'
                . '<a href="#' . $this->escape($entry['id']) . '">'
                . $this->escape($entry['title'])
                . '</a></li>';
        }

        return '<nav class="md-toc"><p class="md-toc-title">'
            . $this->escape($this->t('Contents')) . '</p><ul>' . $items . '</ul></nav>';
    }

    /**
     * Puts the generated header block behind the document's own title.
     *
     * A page that opens with metadata and a table of contents makes the reader
     * hunt for what the document is even called, so the title goes first and
     * the apparatus follows it. Documents that do not start with a heading get
     * the block up front, where there is nothing to push it behind.
     */
    private function placeHead(DOMDocument $document, DOMElement $root, string $head): void {
        if ($head === '') {
            return;
        }

        // The head block is our own markup, built with escaped text, so it is
        // well formed XML by construction and a fragment can take it directly.
        $fragment = $document->createDocumentFragment();
        $previous = libxml_use_internal_errors(true);
        $ok = $fragment->appendXML($head);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok || !$fragment->hasChildNodes()) {
            return;
        }

        $first = null;
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMText && trim((string)$child->nodeValue) === '') {
                continue;
            }
            $first = $child;
            break;
        }

        if ($first instanceof DOMElement && strtolower($first->nodeName) === 'h1') {
            // insertBefore() with a null reference appends at the end.
            $root->insertBefore($fragment, $first->nextSibling);
            return;
        }

        $root->insertBefore($fragment, $root->firstChild);
    }

    /** Renders YAML front matter as a small header block instead of stray text. */
    private function renderFrontMatter(mixed $frontMatter): string {
        if (!is_array($frontMatter) || $frontMatter === []) {
            return '';
        }

        $rows = '';
        foreach ($frontMatter as $key => $value) {
            $flat = $this->flattenFrontMatterValue($value);
            if ($flat === null) {
                continue;
            }
            $rows .= '<dt>' . $this->escape((string)$key) . '</dt>'
                . '<dd>' . $this->escape($flat) . '</dd>';
        }

        if ($rows === '') {
            return '';
        }

        return '<dl class="md-frontmatter">' . $rows . '</dl>';
    }

    /** @return string|null a one line representation, or null if there is none */
    private function flattenFrontMatterValue(mixed $value): ?string {
        if (is_bool($value)) {
            return $value ? $this->t('yes') : $this->t('no');
        }
        if ($value instanceof \DateTimeInterface) {
            // A bare date stays a date; a time is shown only when one was given.
            return $value->format($value->format('H:i:s') === '00:00:00' ? 'Y-m-d' : 'Y-m-d H:i');
        }
        if (is_scalar($value)) {
            return (string)$value;
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $flat = $this->flattenFrontMatterValue($item);
                if ($flat !== null && $flat !== '') {
                    $parts[] = $flat;
                }
            }

            return $parts === [] ? null : implode(', ', $parts);
        }

        return null;
    }

    /**
     * @param class-string $type what the query is expected to yield
     * @return list<DOMElement|DOMText>
     */
    private function elements(DOMDocument $document, string $query, string $type = DOMElement::class): array {
        $nodes = (new DOMXPath($document))->query($query);
        if ($nodes === false) {
            return [];
        }

        // Snapshot, because the callers replace nodes while iterating.
        $elements = [];
        foreach ($nodes as $node) {
            if ($node instanceof $type) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /** Keeps a long reference from blowing up the line it is reported in. */
    private function shorten(string $value): string {
        $value = trim($value);
        if (mb_strlen($value) <= 120) {
            return $value;
        }

        return mb_substr($value, 0, 117) . '...';
    }

    private function escape(string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Translates through Nextcloud when available, in tests the source shows. */
    private function t(string $text, array $parameters = []): string {
        if ($this->l !== null) {
            return $this->l->t($text, $parameters);
        }

        return $parameters === [] ? $text : vsprintf($text, $parameters);
    }

    /** @return string language the page declares, matching the shown strings */
    private function languageCode(): string {
        return $this->l !== null ? $this->l->getLanguageCode() : 'en';
    }

    private function wrap(string $fileName, string $content, string $theme): string {
        $title = $fileName !== '' ? $fileName : 'Markdown';

        return '<!DOCTYPE html>' . "\n"
            . '<html lang="' . $this->escape($this->languageCode()) . '"><head>' . "\n"
            . '<meta charset="utf-8">' . "\n"
            . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
            . '<title>' . $this->escape($title) . '</title>' . "\n"
            . '<style>' . $this->stylesheet->forTheme($theme) . '</style>' . "\n"
            . '</head><body class="md-body"><main class="md-page">' . "\n"
            . $content . "\n"
            . '</main></body></html>' . "\n";
    }
}
