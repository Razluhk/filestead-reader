<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Service;

use OCP\ICache;
use OCP\ICacheFactory;

/**
 * Turns a diagram written as text into an embedded image, using Graphviz.
 *
 * Rendering on the server is what lets diagrams exist here at all: the document
 * runs in a sandbox without scripts, so a client side library like Mermaid is
 * not an option. The result is an ordinary PNG in a data URI, exactly like an
 * embedded photo, and the sandbox stays as strict as it was.
 *
 * Graphviz is optional. Without it the code block simply stays a code block,
 * because a viewer that fails when a system package is missing would be worse
 * than one that shows the source.
 *
 * The source of a diagram is text somebody else wrote, and it is handed to an
 * external program, so three things are deliberate:
 * - the process is started without a shell, so nothing can be injected
 * - it is killed after a timeout, so a pathological graph cannot occupy a
 *   worker forever
 * - attributes that make Graphviz read files from disk are refused outright
 */
final class DiagramRenderer {
    /** Languages of a fenced block that are treated as a diagram. */
    public const LANGUAGES = ['dot', 'graphviz'];

    /** Where the binary is looked for. No shell, so no PATH lookup. */
    private const BINARIES = ['/usr/bin/dot', '/usr/local/bin/dot', '/opt/homebrew/bin/dot'];

    /** A diagram source longer than this is refused unrendered. */
    private const MAX_SOURCE_BYTES = 32768;

    /** A rendered image larger than this is dropped rather than embedded. */
    private const MAX_IMAGE_BYTES = 4 * 1024 * 1024;

    private const TIMEOUT_SECONDS = 8;

    /**
     * Attributes that make Graphviz open files. A diagram is text from a
     * document, so it must not be able to read the server's disk and paint the
     * contents into the picture.
     */
    private const FORBIDDEN_ATTRIBUTES = [
        'image', 'imagepath', 'imagescale', 'imagepos', 'shapefile',
        'fontpath', 'epsf', 'stylesheet',
    ];

    /**
     * The result of a render is a pure function of the source, so it is worth
     * remembering: the same diagram viewed again costs a cache lookup instead
     * of two Graphviz processes. Failures are remembered too, because a source
     * that runs into the timeout would otherwise cost those seconds on every
     * single view. Oversized results are simply not cached.
     */
    private const CACHE_SECONDS = 3600;
    private const CACHE_MAX_BYTES = 512 * 1024;

    private ?string $binary = null;
    private bool $binaryResolved = false;
    private ?ICache $cache = null;
    private bool $cacheResolved = false;

    public function __construct(
        // Nullable so the plain test runners can build the service without a
        // Nextcloud server; without it every render runs Graphviz.
        private readonly ?ICacheFactory $cacheFactory = null,
    ) {
    }

    /** @return bool whether diagrams can be rendered at all on this instance */
    public function isAvailable(): bool {
        return $this->binary() !== null;
    }

    /**
     * @param string $source the diagram as written in the document
     * @return string|null a data URI, or null if it could not be rendered
     */
    /**
     * @param float|null $deadline unix time this call must not run past, so a
     *                             caller with a budget for the whole document
     *                             cannot be overrun by one late diagram
     */
    public function render(string $source, ?float $deadline = null): ?string {
        $binary = $this->binary();
        if ($binary === null) {
            return null;
        }
        if (trim($source) === '' || strlen($source) > self::MAX_SOURCE_BYTES) {
            return null;
        }
        // First gate on the raw text. It cannot be the deciding one, but it
        // keeps the ordinary attempt from ever reaching the parser, which
        // opens the referenced file while it canonicalizes.
        if ($this->readsFiles($source) || $this->usesHtmlLabel($source)) {
            return null;
        }

        $key = sha1($source);
        $cached = $this->cache()?->get($key);
        if (is_string($cached)) {
            // The empty string marks a source that could not be drawn.
            return $cached === '' ? null : $cached;
        }

        $uri = $this->draw($binary, $source, $deadline);

        if (strlen($uri ?? '') <= self::CACHE_MAX_BYTES) {
            $this->cache()?->set($key, $uri ?? '', self::CACHE_SECONDS);
        }

        return $uri;
    }

    private function draw(string $binary, string $source, ?float $deadline): ?string {
        // Reading the source as text can only ever be a first gate, so the
        // decision is made on the parsed graph instead. See canonicalize().
        $source = $this->canonicalize($binary, $source, $deadline);
        if ($source === null || $this->readsFiles($source) || $this->usesHtmlLabel($source)) {
            return null;
        }

        $png = $this->run($binary, $source, $deadline, '-Tpng', '-Gdpi=144');
        if ($png === null || $png === '' || strlen($png) > self::MAX_IMAGE_BYTES) {
            return null;
        }
        // Trust the bytes only if they really are a PNG: anything else has no
        // business being handed to the browser as one.
        if (!str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
            return null;
        }

        return 'data:image/png;base64,' . base64_encode($png);
    }

    private function cache(): ?ICache {
        if (!$this->cacheResolved) {
            $this->cacheResolved = true;
            $this->cache = $this->cacheFactory?->createLocal('filestead_reader.diagrams');
        }

        return $this->cache;
    }

    /**
     * Rewrites the source into the canonical form Graphviz itself produces,
     * and returns null if it cannot be parsed at all.
     *
     * The point is which parser decides. DOT lets an attribute name be written
     * in ways that no pattern over the raw text catches: a comment may sit
     * between the name and its equals sign (image/**\/=), the name may be
     * quoted ("image"=), and quoted pieces may be joined ("ima"+"ge"=). All
     * three were tried against Graphviz and all three reached the file, so a
     * text filter alone is not a barrier but a speed bump.
     *
     * Canonical output has none of that: comments are gone, names are plain,
     * concatenation is resolved. The rendered picture is then drawn from the
     * canonical text, so what was inspected is exactly what is drawn.
     */
    private function canonicalize(string $binary, string $source, ?float $deadline = null): ?string {
        $canonical = $this->run($binary, $source, $deadline, '-Tcanon');
        if ($canonical === null || trim($canonical) === ''
            || strlen($canonical) > self::MAX_SOURCE_BYTES) {
            return null;
        }

        return $canonical;
    }

    /**
     * Looks for an attribute that would make Graphviz open a file. Matching on
     * the name alone is blunt, and that is the point: a diagram that mentions
     * one of these is refused rather than cleaned up, because a partially
     * understood source is not something to guess at.
     */
    private function readsFiles(string $source): bool {
        foreach (self::FORBIDDEN_ATTRIBUTES as $attribute) {
            // preg_quote so a name added to the list later can never be read
            // as regex syntax; the pattern must always match the literal name.
            if (preg_match('/\b' . preg_quote($attribute, '/') . '\s*=/i', $source) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Says whether the graph uses an HTML-like label.
     *
     * These are a second door to the disk, and the attribute names above do
     * not guard it: a label may hold a table with <IMG SRC="/some/file">, and
     * Graphviz reads that file and draws it into the picture. Tried against
     * the running instance, an image of the server was embedded successfully,
     * so this is a way to read files the web server can reach, not a mere
     * lookup. Graphviz has no switch to forbid it: GV_FILE_PATH was meant to
     * confine file access and does nothing in 2.42.
     *
     * The decision is made on the canonical form, where the two kinds of
     * label are told apart by the parser rather than guessed at: a text label
     * always comes back quoted, even when its text is full of angle brackets,
     * and an HTML-like label always comes back in angle brackets. So an
     * unquoted "=<" is exactly the HTML case, whatever the source looked like.
     * The whole diagram is refused: an HTML label carries the layout the
     * author wanted, and drawing it without the parts we removed would be a
     * picture nobody asked for.
     */
    private function usesHtmlLabel(string $canonical): bool {
        return preg_match('/=\s*</', $canonical) === 1;
    }

    /**
     * Runs Graphviz with the source on stdin and returns what it wrote.
     *
     * @param string ...$arguments the output format and any layout options
     * @return string|null null on any failure, including the timeout
     */
    private function run(string $binary, string $source, ?float $deadline, string ...$arguments): ?string {
        // Two processes run per diagram, so the per-process timeout alone says
        // nothing about how long a document takes. Whoever holds a budget for
        // the whole page passes it in, and no single run may outlive it.
        $seconds = self::TIMEOUT_SECONDS;
        if ($deadline !== null) {
            $seconds = min($seconds, $deadline - microtime(true));
            if ($seconds <= 0) {
                return null;
            }
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        // The command is an array, so it is executed directly instead of
        // through a shell: the source can never become part of a command line.
        $process = @proc_open(
            array_merge([$binary], $arguments),
            $descriptors,
            $pipes,
            null,
            // An empty environment keeps anything the web server carries around
            // out of the render, and GV_FILE_PATH would reopen the file door.
            ['PATH' => '/usr/bin:/bin'],
        );
        if (!is_resource($process)) {
            return null;
        }

        fwrite($pipes[0], $source);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $until = microtime(true) + $seconds;
        $open = [1 => $pipes[1], 2 => $pipes[2]];

        while ($open !== []) {
            $remaining = $until - microtime(true);
            if ($remaining <= 0) {
                $this->terminate($process, $pipes, $open);
                return null;
            }

            $read = array_values($open);
            $write = null;
            $except = null;
            // Split into seconds and microseconds: truncating a remainder
            // below one second to zero would turn the wait into a busy loop.
            $waitSeconds = (int)$remaining;
            $waitMicroseconds = (int)(($remaining - $waitSeconds) * 1000000);
            $ready = @stream_select($read, $write, $except, $waitSeconds, $waitMicroseconds);
            if ($ready === false) {
                $this->terminate($process, $pipes, $open);
                return null;
            }
            if ($ready === 0) {
                continue;
            }

            foreach ($read as $stream) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && feof($stream))) {
                    foreach ($open as $index => $candidate) {
                        if ($candidate === $stream) {
                            fclose($candidate);
                            unset($open[$index]);
                        }
                    }
                    continue;
                }
                // Only stdout is kept; stderr is drained so a chatty Graphviz
                // cannot fill its pipe and block forever.
                if ($stream === $pipes[1]) {
                    $output .= $chunk;
                    if (strlen($output) > self::MAX_IMAGE_BYTES) {
                        $this->terminate($process, $pipes, $open);
                        return null;
                    }
                }
            }
        }

        $status = proc_close($process);

        return $status === 0 ? $output : null;
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     * @param array<int, resource> $open
     */
    private function terminate($process, array $pipes, array $open): void {
        foreach ($open as $stream) {
            fclose($stream);
        }
        unset($pipes);
        proc_terminate($process, 9);
        proc_close($process);
    }

    private function binary(): ?string {
        if ($this->binaryResolved) {
            return $this->binary;
        }
        $this->binaryResolved = true;

        foreach (self::BINARIES as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                $this->binary = $candidate;
                break;
            }
        }

        return $this->binary;
    }
}
