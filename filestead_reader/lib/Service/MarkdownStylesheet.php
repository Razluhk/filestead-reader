<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Service;

/**
 * The stylesheet that is inlined into the rendered Markdown page.
 *
 * It has to be inlined and it has to carry its own colours: the document lives
 * in an opaque origin inside the sandbox, so it inherits nothing from
 * Nextcloud, not the theme variables and not a linked stylesheet. Which of the
 * two palettes applies is therefore decided by the caller, from what the
 * surrounding Nextcloud page currently looks like, and passed in as a theme.
 *
 * prefers-color-scheme is deliberately not used: it would override a user who
 * picked "always light" or "always dark" in Nextcloud.
 */
final class MarkdownStylesheet {
    public const THEME_LIGHT = 'light';
    public const THEME_DARK = 'dark';

    /** @return bool whether the value names a palette we have */
    public static function isKnownTheme(string $theme): bool {
        return $theme === self::THEME_LIGHT || $theme === self::THEME_DARK;
    }

    public function forTheme(string $theme): string {
        $dark = $theme === self::THEME_DARK;

        return ($dark ? $this->darkPalette() : $this->lightPalette())
            . $this->layout()
            . $this->typography()
            . $this->blocks()
            . $this->tables()
            . $this->extras()
            . $this->highlighting()
            . $this->printing();
    }

    /**
     * On paper the reading column is the paper, the dark theme would eat a
     * cartridge, and a table that scrolls has nowhere to scroll to.
     *
     * So printing gets black on white regardless of the theme, the full width
     * of the page, and blocks that are allowed to grow instead of hiding what
     * does not fit. Headings stay with the text below them where the browser
     * supports it, and a link that leaves the document prints where it goes,
     * because on paper the underlining alone says nothing.
     */
    private function printing(): string {
        return '@media print{'
            . ':root{--page:#fff;--ink:#000;--ink-soft:#333;--ink-faint:#555;'
            . '--rule:#bbb;--rule-strong:#888;--surface:#fff;--surface-2:#f2f2f2;'
            . '--accent:#000;--accent-soft:#f2f2f2;--code-ink:#000}'
            . 'html{color-scheme:light}'
            . 'body{font-size:11pt}'
            . '.md-page{max-width:none;padding:0}'
            . '.md-tablebox{margin-inline:0;overflow:visible}'
            . 'table:not(.md-source){min-width:0;width:100%}'
            . 'pre{white-space:pre-wrap;overflow:visible}'
            // On paper the text has to wrap, and a wrapped line no longer sits
            // next to its number, so the numbers go rather than mislead.
            . '.md-source-numbers{display:none}'
            . '.md-source-text{padding-left:0}'
            . 'h1,h2,h3,h4,h5,h6{break-after:avoid}'
            . 'tr,img,pre,blockquote,.md-callout,figure{break-inside:avoid}'
            . '.md-anchor{display:none}'
            . 'a[href^="http"]::after{content:" (" attr(href) ")";'
            . 'font-size:.85em;color:#555;word-break:break-all}'
            . '}';
    }

    private function lightPalette(): string {
        return 'html{color-scheme:light}'
            . ':root{'
            . '--page:#ffffff;--ink:#1c1c1e;--ink-soft:#5b5f66;--ink-faint:#8b9099;'
            . '--rule:#e3e6ea;--rule-strong:#c9ced6;'
            . '--accent:#0082c9;--accent-soft:rgba(0,130,201,.09);'
            . '--surface:#f6f8fa;--surface-2:#eef1f5;'
            . '--code-ink:#24292f;'
            . '--hl-keyword:#8250df;--hl-string:#0a7d33;--hl-comment:#6e7781;'
            . '--hl-number:#0550ae;--hl-title:#953800;--hl-attr:#0550ae;--hl-meta:#6e7781;'
            . '--note:#0969da;--tip:#1a7f37;--important:#8250df;'
            . '--warning:#9a6700;--caution:#cf222e;'
            . '}';
    }

    private function darkPalette(): string {
        return 'html{color-scheme:dark}'
            . ':root{'
            . '--page:#181818;--ink:#ececec;--ink-soft:#b3b6bb;--ink-faint:#8b9099;'
            . '--rule:#333537;--rule-strong:#4a4d50;'
            . '--accent:#4eb0e8;--accent-soft:rgba(78,176,232,.13);'
            . '--surface:#222325;--surface-2:#2a2c2e;'
            . '--code-ink:#e6e6e6;'
            . '--hl-keyword:#d2a8ff;--hl-string:#7ee787;--hl-comment:#8b949e;'
            . '--hl-number:#79c0ff;--hl-title:#ffa657;--hl-attr:#79c0ff;--hl-meta:#8b949e;'
            . '--note:#4eb0e8;--tip:#57ab5a;--important:#a371f7;'
            . '--warning:#d29922;--caution:#e5534b;'
            . '}';
    }

    /**
     * A reading column, not a full width page: long lines are the single
     * biggest reason rendered Markdown is tiring to read.
     */
    private function layout(): string {
        return '*,*::before,*::after{box-sizing:border-box}'
            . 'html{-webkit-text-size-adjust:100%}'
            . 'body{margin:0;background:var(--page);color:var(--ink);'
            . 'font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;'
            . 'font-size:16px;line-height:1.65;'
            . 'text-rendering:optimizeLegibility;'
            . '-webkit-font-smoothing:antialiased}'
            . '.md-page{max-width:46rem;margin:0 auto;padding:2.5rem 1.5rem 6rem;'
            . 'overflow-wrap:break-word}'
            . '@media(max-width:600px){.md-page{padding:1.5rem 1rem 4rem}body{font-size:15px}}'
            . '.md-page>*:first-child{margin-top:0}';
    }

    private function typography(): string {
        return 'h1,h2,h3,h4,h5,h6{line-height:1.25;font-weight:650;'
            . 'margin:2.2em 0 .6em;letter-spacing:-.011em;scroll-margin-top:1rem}'
            . 'h1{font-size:2em;font-weight:700;margin-top:0;letter-spacing:-.021em}'
            . 'h2{font-size:1.45em;padding-bottom:.3em;border-bottom:1px solid var(--rule)}'
            . 'h3{font-size:1.2em}'
            . 'h4{font-size:1.05em}'
            . 'h5,h6{font-size:1em;color:var(--ink-soft)}'
            . 'p{margin:0 0 1.1em}'
            . 'a{color:var(--accent);text-decoration:underline;'
            . 'text-underline-offset:.15em;text-decoration-thickness:.06em}'
            . 'strong{font-weight:650}'
            . 'small{color:var(--ink-soft)}'
            . 'hr{height:1px;border:0;background:var(--rule);margin:2.5em 0}'
            // The permalink stays out of the way until the heading is hovered.
            . '.md-anchor{float:right;margin-left:.5em;color:var(--ink-faint);'
            . 'text-decoration:none;opacity:0;font-weight:400}'
            . 'h2:hover .md-anchor,h3:hover .md-anchor,h4:hover .md-anchor{opacity:1}'
            // Keyboard users reach the permalink by tabbing, and an invisible
            // element with the focus is a place you cannot see you are in.
            . '.md-anchor:focus,.md-anchor:focus-visible{opacity:1;'
            . 'outline:2px solid var(--accent);outline-offset:2px;border-radius:3px}'
            . 'ul,ol{margin:0 0 1.1em;padding-left:1.6em}'
            . 'li{margin:.25em 0}'
            // Without this the marker inherits the link colour in some engines
            // and the numbers start competing with the text for attention.
            . 'li::marker{color:var(--ink-faint)}'
            . 'li>ul,li>ol{margin-bottom:0}'
            . 'dl{margin:0 0 1.1em}'
            . 'dt{font-weight:650;margin-top:.8em}'
            . 'dd{margin:0 0 .3em 1.4em;color:var(--ink-soft)}';
    }

    private function blocks(): string {
        return 'blockquote{margin:1.4em 0;padding:.1em 0 .1em 1.1em;'
            . 'border-left:3px solid var(--rule-strong);color:var(--ink-soft)}'
            . 'blockquote>*:last-child{margin-bottom:0}'
            . 'code{font-family:ui-monospace,SFMono-Regular,"Cascadia Mono",Consolas,monospace;'
            . 'font-size:.88em;background:var(--surface-2);color:var(--code-ink);'
            . 'padding:.15em .35em;border-radius:4px}'
            . 'pre{margin:1.4em 0;padding:1em 1.1em;background:var(--surface);'
            . 'border:1px solid var(--rule);border-radius:8px;overflow-x:auto;'
            . 'line-height:1.55}'
            . 'pre code{background:none;padding:0;font-size:.85em;color:var(--code-ink)}'
            . 'img{max-width:100%;height:auto;border-radius:6px;display:block;margin:1.4em auto}'
            // An image we refused to load must say so instead of leaving a gap.
            . '.md-image-blocked,.md-image-missing{display:block;width:100%;min-height:2.6em;'
            . 'border:1px dashed var(--rule-strong);border-radius:6px;'
            . 'color:var(--ink-faint);font-size:.85em;font-style:italic;'
            . 'padding:.8em;background:var(--surface)}';
    }

    /**
     * A wide table is the one block a reading column cannot serve: squeezed
     * into 46rem it shows a third of itself, and an overlay scrollbar that only
     * appears on hover makes the rest look cut off rather than scrolled away.
     *
     * So the renderer puts every table into a box of its own, and that box is
     * the one thing allowed to leave the column: negative side margins widen it
     * symmetrically until it reaches the window minus a gutter, which keeps it
     * centred on the window rather than pushed off to one side. The scrollbar
     * is drawn permanently, and it scrolls sideways only. There is no height
     * limit, because a reader must always see every row of a table by scrolling
     * the document itself - a nested vertical scrollport hid the rest of long
     * tables behind a second scrollbar. That also rules out a sticky header
     * row: sticky positions against the nearest scrolling ancestor, and the box
     * never scrolls vertically.
     *
     * The table inside keeps its own width: narrower than the box it is centred
     * by its auto margins, wider than the box those margins collapse to zero
     * and the box scrolls. It never falls below the reading column, so a two
     * column table still spans the text it belongs to.
     *
     * On a window that is narrower than the reading column the margins would
     * turn positive and squeeze the box, so they stop at zero.
     *
     * The source view is excluded. It is a table only to carry line numbers,
     * it must not scroll inside itself, and it brings its own display mode.
     */
    private function tables(): string {
        return '.md-tablebox{margin:1.4em min(0px,calc(50% - 50vw + 1.5rem));'
            . 'overflow-x:auto;'
            . 'scrollbar-width:thin;scrollbar-color:var(--rule-strong) transparent}'
            // Chromium learned the standard scrollbar properties late, so the
            // same permanent scrollbar is spelled out a second time for it.
            . '.md-tablebox::-webkit-scrollbar{width:10px;height:10px}'
            . '.md-tablebox::-webkit-scrollbar-track{background:transparent}'
            . '.md-tablebox::-webkit-scrollbar-thumb{'
            . 'background:var(--rule-strong);border-radius:5px}'
            . 'table:not(.md-source){border-collapse:collapse;margin:0 auto;'
            . 'font-size:.94em;width:fit-content;min-width:min(100%,43rem)}'
            // A quote or a list item is indented, not centred, so the widening
            // above would measure from the wrong middle and pull the table out
            // of the bar or the indent it belongs to. Inside them the box stays
            // where it is and only scrolls.
            . '.md-tablebox-nested{margin-inline:0}'
            . '.md-tablebox-nested>table{min-width:100%}'
            . 'th,td{border:1px solid var(--rule);padding:.5em .75em;text-align:left;'
            . 'vertical-align:top}'
            // The alignment a table writes as :---: arrives as an align
            // attribute, and the browser treats that as the weakest possible
            // hint - the rule above would win. So it is spelled out here.
            . 'th[align=center],td[align=center]{text-align:center}'
            . 'th[align=right],td[align=right]{text-align:right}'
            . 'th[align=left],td[align=left]{text-align:left}'
            . 'th{background:var(--surface-2);font-weight:650}'
            // A collapsed border belongs to the table, not to the cell, so the
            // line under the header is drawn inside the cell instead.
            . 'thead th{box-shadow:inset 0 -1px 0 var(--rule)}'
            . 'tbody tr:nth-child(even) td{background:var(--surface)}';
    }

    private function extras(): string {
        return '.md-toc{margin:0 0 2.4em;padding:1em 1.2em;background:var(--surface);'
            . 'border:1px solid var(--rule);border-radius:8px;font-size:.94em}'
            . '.md-toc-title{margin:0 0 .5em;font-weight:650;font-size:.82em;'
            . 'letter-spacing:.07em;text-transform:uppercase;color:var(--ink-faint)}'
            . '.md-toc ul{margin:0;padding:0;list-style:none}'
            . '.md-toc li{margin:.2em 0}'
            . '.md-toc-sub{padding-left:1.1em;font-size:.95em}'
            . '.md-toc a{color:var(--ink);text-decoration:none}'
            . '.md-toc a:hover{color:var(--accent);text-decoration:underline}'
            . '.md-frontmatter{margin:0 0 2em;padding:.9em 1.2em;background:var(--accent-soft);'
            . 'border:1px solid var(--rule);border-radius:8px;font-size:.9em;'
            . 'display:grid;grid-template-columns:auto 1fr;gap:.15em .9em}'
            . '.md-frontmatter dt{margin:0;color:var(--ink-faint);font-weight:600}'
            . '.md-frontmatter dd{margin:0;color:var(--ink)}'
            // A callout is a quote that says what kind of quote it is, so it
            // keeps the bar of a quote and only gains a colour and a heading.
            . '.md-callout{padding:.9em 1.1em;border-left-width:4px;border-radius:0 8px 8px 0;'
            . 'background:var(--surface);color:var(--ink)}'
            . '.md-callout>*:last-child{margin-bottom:0}'
            . '.md-callout-title{margin:0 0 .4em;font-weight:650;font-size:.9em;'
            . 'letter-spacing:.03em;text-transform:uppercase;color:var(--callout)}'
            . '.md-callout{--callout:var(--ink-faint);border-left-color:var(--callout)}'
            . '.md-callout-note{--callout:var(--note)}'
            . '.md-callout-tip{--callout:var(--tip)}'
            . '.md-callout-important{--callout:var(--important)}'
            . '.md-callout-warning{--callout:var(--warning)}'
            . '.md-callout-caution{--callout:var(--caution)}'
            . '.md-taskitem{list-style:none;margin-left:-1.4em}'
            . '.md-task{color:var(--ink-faint);margin-right:.4em;font-size:1.05em}'
            . '.md-task-done{color:var(--accent)}'
            . '.footnotes{margin-top:3em;padding-top:1.2em;border-top:1px solid var(--rule);'
            . 'font-size:.9em;color:var(--ink-soft)}'
            // The footnote extension opens the block with a rule of its own,
            // which would sit right on top of the border above.
            . '.footnotes>hr:first-child{display:none}'
            . '.footnote-ref{font-size:.8em;vertical-align:super;text-decoration:none}'
            . '.footnote-backref{text-decoration:none;margin-left:.3em}'
            . '.md-empty{color:var(--ink-faint);font-style:italic}'
            // A diagram is a figure, not a photo. A wide flow chart squeezed
            // into the reading column becomes unreadable, so it may reach past
            // the text on both sides, bounded so a narrow window never gets a
            // horizontal scrollbar of its own.
            . '.md-diagram{margin:1.8em calc(50% - min(50vw, 34rem));'
            . 'padding:0 1rem;overflow-x:auto;text-align:center}'
            . '.md-diagram img{display:inline-block;margin:0;max-width:100%;height:auto;'
            . 'border-radius:0}'
            . '.md-diagram-failed{display:block;margin:1.4em 0;padding:.8em;'
            . 'border:1px dashed var(--rule-strong);border-radius:6px;'
            . 'color:var(--ink-faint);font-size:.85em;font-style:italic;'
            . 'background:var(--surface)}'
            // Source view: a reading column would wrap code that was never
            // meant to wrap, so the page widens when it holds the source table.
            . '.md-page:has(.md-source){max-width:72rem}'
            // Numbers and text are two blocks side by side. They line up
            // because both carry the same font and line height and neither
            // wraps: a wrapped text line would push the numbers out of step
            // with it, which is why the text column scrolls instead.
            . '.md-source{display:flex;align-items:flex-start;'
            . 'font-family:ui-monospace,SFMono-Regular,"Cascadia Mono",Consolas,monospace;'
            . 'font-size:.85em;line-height:1.6;margin:0}'
            . '.md-source pre{margin:0;padding:0;background:none;border:0;'
            . 'white-space:pre;font:inherit;line-height:inherit}'
            . '.md-source-numbers{flex:none;text-align:right;padding-right:1.1em;'
            . 'color:var(--ink-faint);user-select:none;'
            . 'border-right:1px solid var(--rule)}'
            . '.md-source-text{flex:1;min-width:0;padding-left:1.1em;'
            . 'overflow-x:auto;color:var(--code-ink)}'
            . '.md-source-cut{margin:0 0 1em;padding:.6em .9em;border-radius:6px;'
            . 'background:var(--surface);color:var(--ink-soft);font-size:.9em}';
    }

    /** Colour roles for the highlighter output, grouped by meaning. */
    private function highlighting(): string {
        return '.hljs-comment,.hljs-quote{color:var(--hl-comment);font-style:italic}'
            . '.hljs-keyword,.hljs-selector-tag,.hljs-literal,.hljs-type,'
            . '.hljs-doctag,.hljs-meta-keyword{color:var(--hl-keyword)}'
            . '.hljs-string,.hljs-regexp,.hljs-addition,.hljs-symbol,'
            . '.hljs-bullet,.hljs-template-tag{color:var(--hl-string)}'
            . '.hljs-number,.hljs-variable,.hljs-template-variable,'
            . '.hljs-selector-attr,.hljs-selector-pseudo,.hljs-link{color:var(--hl-number)}'
            . '.hljs-title,.hljs-section,.hljs-name,.hljs-selector-id,'
            . '.hljs-selector-class,.hljs-built_in,.hljs-class{color:var(--hl-title)}'
            . '.hljs-attr,.hljs-attribute,.hljs-params,.hljs-property{color:var(--hl-attr)}'
            . '.hljs-meta,.hljs-comment .hljs-doctag{color:var(--hl-meta)}'
            . '.hljs-deletion{color:#b3261e}'
            . '.hljs-emphasis{font-style:italic}'
            . '.hljs-strong{font-weight:650}';
    }
}
