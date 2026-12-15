<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Http;

/**
 * The policy that makes serving foreign HTML from our own domain safe.
 *
 * It is emitted as a raw header, not through Nextcloud's policy object, for two
 * reasons. The policy object cannot express `sandbox` at all, and
 * CSPMiddleware::afterController merges any policy that is not exactly an
 * EmptyContentSecurityPolicy into the default policy, which would silently
 * loosen ours. Response::getHeaders() merges explicitly set headers over the
 * generated one, so the raw header is the value that reaches the browser.
 *
 * `sandbox` without allow-scripts and without allow-same-origin puts the
 * document into an opaque origin: no scripts, no cookies, no localStorage, no
 * access to the embedding page. Unlike the iframe sandbox attribute it also
 * holds when the endpoint is opened as a top level navigation.
 */
final class SandboxPolicy {
    /**
     * The sandbox tokens. Must stay in sync with IFRAME_SANDBOX in
     * src/FilesteadReaderComponent.js.
     *
     * allow-scripts and allow-same-origin must never both appear here: together
     * they let the document remove its own sandbox. allow-popups only lets a
     * link the reader clicks open a new context; without scripts the document
     * cannot open one by itself.
     */
    public const SANDBOX_TOKENS = 'allow-popups allow-popups-to-escape-sandbox';

    public static function header(): string {
        return implode('; ', [
            'sandbox ' . self::SANDBOX_TOKENS,
            // Nothing may be loaded from anywhere by default.
            "default-src 'none'",
            // Inline <style> and style attributes keep the layout intact. Style
            // cannot exfiltrate anything while no external request is allowed.
            "style-src 'unsafe-inline'",
            // Only self contained images. Remote images would leak the reader's
            // IP address and referrer to a third party.
            'img-src data:',
            'font-src data:',
            "frame-ancestors 'self'",
            "form-action 'none'",
            "base-uri 'none'",
        ]) . ';';
    }
}
