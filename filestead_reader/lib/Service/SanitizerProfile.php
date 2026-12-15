<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Service;

/**
 * The widening a single sanitizer run is allowed to apply.
 *
 * The allow list in HtmlSanitizer is the floor and stays the same for every
 * profile. A profile may only add names to it, never take any away, so no
 * profile can be weaker than the HTML one.
 *
 * Markdown needs two things the HTML profile does not grant: class attributes,
 * because syntax highlighting and footnotes are expressed as classes, and a few
 * structural elements our own renderer emits.
 */
final class SanitizerProfile {
    /**
     * @param list<string> $extraElements elements allowed on top of the floor
     * @param list<string> $extraGlobalAttributes attributes allowed on every element
     * @param list<string> $classPrefixes class names must start with one of these
     */
    private function __construct(
        public readonly array $extraElements,
        public readonly array $extraGlobalAttributes,
        public readonly array $classPrefixes,
    ) {
    }

    /** The original profile: no classes, no additions. */
    public static function html(): self {
        return new self([], [], []);
    }

    /**
     * Markdown output is produced by our own renderer, so the shape of the
     * markup is known. Classes are allowed but only with our own prefixes, so a
     * document cannot reach into styles that were not meant for it.
     */
    public static function markdown(): self {
        return new self(
            // No form elements: task list checkboxes are rewritten to marked up
            // spans by the renderer before the document reaches the sanitizer.
            extraElements: [],
            extraGlobalAttributes: ['class', 'id'],
            classPrefixes: ['md-', 'hljs', 'language-', 'footnote'],
        );
    }

    /** @return bool whether every class name carries an allowed prefix */
    public function acceptsClassValue(string $value): bool {
        if ($this->classPrefixes === []) {
            return false;
        }
        // A class attribute is a space separated list; one foreign name is
        // enough to reject the whole attribute, because keeping the rest would
        // silently change what the author wrote.
        $names = preg_split('/\s+/', trim($value)) ?: [];
        if ($names === [] || $names === ['']) {
            return false;
        }

        foreach ($names as $name) {
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $name)) {
                return false;
            }
            $matched = false;
            foreach ($this->classPrefixes as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ids are only useful as anchors, so the same prefix rule applies.
     *
     * Letters beyond ASCII have to be allowed: a heading anchor is built from
     * the heading text, so a German umlaut or an eszett appears in it, and
     * refusing those would silently break the link from the table of contents.
     */
    public function acceptsIdValue(string $value): bool {
        // The permission to carry an id at all lives in the attribute list;
        // guarding on classPrefixes only happened to work because the shipped
        // profiles either allow both or neither.
        if (!in_array('id', $this->extraGlobalAttributes, true)) {
            return false;
        }

        return preg_match('/^(fn|fnref|footnote|md-)[\p{L}\p{N}_:.-]*$/u', $value) === 1;
    }
}
