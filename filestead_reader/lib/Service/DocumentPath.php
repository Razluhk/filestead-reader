<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Service;

/**
 * Maps a reference written inside a document onto a path below the user folder.
 *
 * Pure string work on purpose: this is the part that decides whether a
 * reference may leave the user's own folder, and it is the part worth testing
 * without a running Nextcloud around it.
 */
final class DocumentPath {
    /**
     * @param string $reference the src as written in the document
     * @param string $documentDirectory the document's folder, relative to the
     *                                  user folder, '' for the top level
     * @return string|null path relative to the user folder, or null if the
     *                     reference is not local or escapes the folder
     */
    public static function resolve(string $reference, string $documentDirectory): ?string {
        $reference = trim($reference);
        if ($reference === '' || str_contains($reference, "\0")) {
            return null;
        }

        // A query or fragment has no meaning for a stored file and would
        // otherwise become part of the name we look up.
        $reference = preg_replace('/[?#].*$/', '', $reference) ?? '';
        if ($reference === '') {
            return null;
        }

        // Protocol relative and absolute URLs are foreign by definition. Note
        // that parse_url reads "c:\path" as a scheme, which is wanted here.
        if (str_starts_with($reference, '//') || is_string(parse_url($reference, PHP_URL_SCHEME))) {
            return null;
        }

        $decoded = rawurldecode($reference);
        if (str_contains($decoded, "\0")) {
            return null;
        }

        // A leading slash reads as "from the top of my own files", which is how
        // people write it in notes; everything else is relative to the document.
        $base = str_starts_with($decoded, '/') ? '' : trim($documentDirectory, '/');
        $normalized = self::normalize($base . '/' . ltrim($decoded, '/'));

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Collapses . and .. segments and refuses anything that walks above the
     * root, before any file is touched.
     *
     * @return string the normalized path, or '' if the reference escapes
     */
    public static function normalize(string $path): string {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    // One step above the user folder is already out of bounds.
                    return '';
                }
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }
}
