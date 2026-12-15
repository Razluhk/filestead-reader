<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Service;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;

/**
 * Turns image references that point into the instance into embedded data URIs.
 *
 * A Markdown note that shows a screenshot next to it is the normal case, and
 * dropping those images would make the view useless for real notes. The
 * document itself must still not be able to make a request, so the bytes are
 * inlined here, on the server, and the sandbox keeps forbidding every network
 * access afterwards.
 *
 * What is deliberately not resolved:
 * - absolute URLs of any scheme, they would be a request to a third party
 * - SVG, because it can carry script and would then sit in the document as a
 *   data URI the sanitizer cannot look into
 * - anything outside the user's own folder, checked on the resolved path so
 *   that ../ cannot walk out
 */
final class InlineImageResolver {
    /** A single image above this size is skipped rather than inlined. */
    public const MAX_IMAGE_BYTES = 2 * 1024 * 1024;

    /** Budget for all images of one document together. */
    public const MAX_TOTAL_BYTES = 12 * 1024 * 1024;

    /** Mime types that may be embedded, mapped to the data URI prefix. */
    private const EMBEDDABLE = [
        'image/png' => 'data:image/png;base64,',
        'image/jpeg' => 'data:image/jpeg;base64,',
        'image/gif' => 'data:image/gif;base64,',
        'image/webp' => 'data:image/webp;base64,',
    ];

    private int $spentBytes = 0;

    /**
     * Starts a fresh budget. The service is shared within a request, so the
     * total must not carry over from one document to the next.
     */
    public function beginDocument(): void {
        $this->spentBytes = 0;
    }

    /**
     * Resolves one image reference.
     *
     * @param Folder $userFolder the user's own folder, the outer boundary
     * @param Folder $documentFolder folder the Markdown file itself lives in
     * @param string $reference the src as written in the document
     * @return string|null the data URI, or null if it must not be embedded
     */
    public function resolve(Folder $userFolder, Folder $documentFolder, string $reference): ?string {
        $path = $this->toUserRelativePath($userFolder, $documentFolder, $reference);
        if ($path === null) {
            return null;
        }

        try {
            $node = $userFolder->get($path);
        } catch (NotFoundException | NotPermittedException) {
            return null;
        }
        if (!$node instanceof File) {
            return null;
        }

        $prefix = self::EMBEDDABLE[strtolower($node->getMimeType())] ?? null;
        if ($prefix === null) {
            return null;
        }

        $size = $node->getSize();
        if ($size <= 0 || $size > self::MAX_IMAGE_BYTES) {
            return null;
        }
        if ($this->spentBytes + $size > self::MAX_TOTAL_BYTES) {
            return null;
        }

        try {
            $content = $node->getContent();
        } catch (NotPermittedException | NotFoundException) {
            return null;
        }
        // The reported size above was only a cheap pre-filter. Storage backends
        // may report fewer bytes than a read returns (external storage,
        // encryption, a write between stat and read), so the limits are decided
        // again on what was actually read - the bytes that would be embedded.
        $actual = strlen($content);
        if ($actual === 0 || $actual > self::MAX_IMAGE_BYTES) {
            return null;
        }
        if ($this->spentBytes + $actual > self::MAX_TOTAL_BYTES) {
            return null;
        }
        $this->spentBytes += $actual;

        return $prefix . base64_encode($content);
    }

    /**
     * Charges the budget for one more occurrence of an already resolved image.
     *
     * A repeated reference is not read or encoded again, but its bytes land in
     * the output once more, so the document budget has to count them again.
     *
     * @return bool whether the budget still covers the repeat
     */
    public function chargeRepeat(int $bytes): bool {
        if ($bytes <= 0) {
            return false;
        }
        if ($this->spentBytes + $bytes > self::MAX_TOTAL_BYTES) {
            return false;
        }
        $this->spentBytes += $bytes;

        return true;
    }

    /**
     * Maps a reference written in the document to a path below the user folder.
     *
     * @return string|null the path relative to the user folder, or null if the
     *                     reference is not a local one or leaves the folder
     */
    private function toUserRelativePath(Folder $userFolder, Folder $documentFolder, string $reference): ?string {
        $directory = $this->relativeToUser($userFolder, $documentFolder);
        if ($directory === null) {
            return null;
        }

        return DocumentPath::resolve($reference, $directory);
    }

    /** @return string|null the document folder path relative to the user folder */
    private function relativeToUser(Folder $userFolder, Folder $documentFolder): ?string {
        $root = rtrim($userFolder->getPath(), '/');
        $here = rtrim($documentFolder->getPath(), '/');

        if ($here === $root) {
            return '';
        }
        if (!str_starts_with($here, $root . '/')) {
            // The document is not below this user folder at all; refusing is
            // the only safe answer.
            return null;
        }

        return substr($here, strlen($root) + 1);
    }
}
