<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\AppInfo;

use OCA\FilesteadReader\Listener\LoadViewerScriptListener;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;

final class Application extends App implements IBootstrap {
    public const APP_ID = 'filestead_reader';

    /** Mime types served as HTML documents. */
    public const HTML_MIMES = [
        'text/html',
        'application/xhtml+xml',
    ];

    /**
     * Mime types rendered as Markdown. Nextcloud maps every Markdown extension
     * it knows (md, markdown, mdown, mdwn, mkd) onto this single type.
     */
    public const MARKDOWN_MIMES = [
        'text/markdown',
    ];

    /** Mime types the viewer handler is registered for. */
    public const SUPPORTED_MIMES = [
        ...self::HTML_MIMES,
        ...self::MARKDOWN_MIMES,
    ];

    /** Documents above this size are refused instead of streamed into a dialog. */
    public const MAX_DOCUMENT_BYTES = 5 * 1024 * 1024;

    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void {
        $context->registerEventListener(
            BeforeTemplateRenderedEvent::class,
            LoadViewerScriptListener::class,
        );
    }

    public function boot(IBootContext $context): void {
    }
}
