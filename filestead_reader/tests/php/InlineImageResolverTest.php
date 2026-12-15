<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Plain PHP runner, no PHPUnit needed:
 *   php tests/php/InlineImageResolverTest.php
 *
 * Exercises the size budgets of InlineImageResolver. The resolver only touches
 * a handful of methods on OCP\Files types, so those types are faked below and
 * the budget logic runs without a Nextcloud server. The important case is a
 * storage whose reported size understates what a read returns: the limits must
 * hold on the bytes actually read, because those are the bytes embedded.
 */

declare(strict_types=1);

namespace OCP\Files {
    if (!interface_exists(Folder::class)) {
        interface Folder {
        }
        interface File {
        }
        class NotFoundException extends \Exception {
        }
        class NotPermittedException extends \Exception {
        }
    }
}

namespace {
    require_once __DIR__ . '/../../lib/Service/DocumentPath.php';
    require_once __DIR__ . '/../../lib/Service/InlineImageResolver.php';

    use OCA\FilesteadReader\Service\InlineImageResolver;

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

    final class FakeFile implements \OCP\Files\File {
        public function __construct(
            private readonly int $reportedSize,
            private readonly string $content,
            private readonly string $mime = 'image/png',
        ) {
        }

        public function getMimeType(): string {
            return $this->mime;
        }

        public function getSize(): int {
            return $this->reportedSize;
        }

        public function getContent(): string {
            return $this->content;
        }
    }

    final class FakeFolder implements \OCP\Files\Folder {
        /** @param array<string, FakeFile> $files */
        public function __construct(
            private readonly string $path,
            private readonly array $files = [],
        ) {
        }

        public function getPath(): string {
            return $this->path;
        }

        public function get(string $path): FakeFile {
            if (!isset($this->files[$path])) {
                throw new \OCP\Files\NotFoundException($path);
            }

            return $this->files[$path];
        }
    }

    /** @param array<string, FakeFile> $files */
    function folderWith(array $files): FakeFolder {
        return new FakeFolder('/chris/files', $files);
    }

    $mib = 1024 * 1024;

    // --- the honest case still works -------------------------------------

    $resolver = new InlineImageResolver();
    $resolver->beginDocument();
    $folder = folderWith(['img.png' => new FakeFile(4, 'PNG!')]);
    $result = $resolver->resolve($folder, $folder, 'img.png');
    check($result === 'data:image/png;base64,' . base64_encode('PNG!'), 'a small honest image is embedded');

    // --- reported size gates stay in place -------------------------------

    $resolver = new InlineImageResolver();
    $resolver->beginDocument();
    $folder = folderWith(['img.png' => new FakeFile(-1, 'PNG!')]);
    check($resolver->resolve($folder, $folder, 'img.png') === null, 'an unknown reported size is refused');

    $resolver = new InlineImageResolver();
    $resolver->beginDocument();
    $folder = folderWith(['img.png' => new FakeFile(3 * $mib, str_repeat('x', 4))]);
    check($resolver->resolve($folder, $folder, 'img.png') === null, 'a reported size above 2 MB is refused');

    // --- the limits hold on the bytes actually read ----------------------

    // Reported small, actually far above the per-image limit: the pre-check
    // passes, the decision on the read bytes must still refuse it.
    $resolver = new InlineImageResolver();
    $resolver->beginDocument();
    $folder = folderWith(['img.png' => new FakeFile(1000, str_repeat('x', 3 * $mib))]);
    check($resolver->resolve($folder, $folder, 'img.png') === null, 'an image whose read bytes exceed 2 MB is refused even when the reported size is small');

    // A read that returns nothing embeds nothing.
    $resolver = new InlineImageResolver();
    $resolver->beginDocument();
    $folder = folderWith(['img.png' => new FakeFile(10, '')]);
    check($resolver->resolve($folder, $folder, 'img.png') === null, 'an empty read is refused');

    // Document budget: six honest images of 1.9 MB spend 11.4 MB. A seventh
    // that reports 100 bytes but reads 1.5 MB would lift the document to
    // 12.9 MB; the budget must be charged with the read bytes and refuse it.
    $honest = new FakeFile((int)(1.9 * $mib), str_repeat('h', (int)(1.9 * $mib)));
    $liar = new FakeFile(100, str_repeat('l', (int)(1.5 * $mib)));
    $files = [];
    for ($i = 0; $i < 6; $i++) {
        $files["img{$i}.png"] = $honest;
    }
    $files['liar.png'] = $liar;

    $resolver = new InlineImageResolver();
    $resolver->beginDocument();
    $folder = folderWith($files);
    $embedded = 0;
    for ($i = 0; $i < 6; $i++) {
        if ($resolver->resolve($folder, $folder, "img{$i}.png") !== null) {
            $embedded++;
        }
    }
    check($embedded === 6, 'six honest images fit into the document budget');
    check($resolver->resolve($folder, $folder, 'liar.png') === null, 'the document budget is charged with the read bytes, not the reported size');

    // beginDocument() resets the budget for the next document.
    $resolver->beginDocument();
    $folder = folderWith(['img.png' => new FakeFile(4, 'PNG!')]);
    check($resolver->resolve($folder, $folder, 'img.png') !== null, 'the budget starts fresh for the next document');

    // --- repeats charge the budget without a second read -------------------

    // A repeated reference reuses the encoded bytes, but every occurrence
    // lands in the page again, so it must keep counting against the budget.
    $resolver = new InlineImageResolver();
    $resolver->beginDocument();
    check($resolver->chargeRepeat(1024), 'a repeat within the budget is charged');
    check(!$resolver->chargeRepeat(0), 'a repeat of zero bytes is refused');
    check(!$resolver->chargeRepeat(13 * $mib), 'a repeat beyond the whole budget is refused');
    check($resolver->chargeRepeat(6 * $mib) && $resolver->chargeRepeat(5 * $mib), 'repeats accumulate');
    check(!$resolver->chargeRepeat(2 * $mib), 'a repeat that would overshoot the budget is refused');
    $resolver->beginDocument();
    check($resolver->chargeRepeat(1), 'beginDocument resets the repeat budget too');

    // --- the mime allow list keeps svg out --------------------------------

    $resolver = new InlineImageResolver();
    $resolver->beginDocument();
    $folder = folderWith(['img.svg' => new FakeFile(4, '<svg>', 'image/svg+xml')]);
    check($resolver->resolve($folder, $folder, 'img.svg') === null, 'svg is never embedded');

    echo $failures === 0 ? "\nall checks passed\n" : "\n{$failures} check(s) failed\n";
    exit($failures === 0 ? 0 : 1);
}
