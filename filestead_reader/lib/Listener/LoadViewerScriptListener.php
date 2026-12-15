<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Listener;

use OCA\FilesteadReader\AppInfo\Application;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;
use OCP\Util;

/**
 * Registers the viewer handler on every rendered page.
 *
 * The Viewer can be opened from many apps, not only from Files: Talk, shares,
 * favourites. Loading on the generic template event is what makes a click on an
 * HTML file behave the same everywhere. The script is a few kilobytes and does
 * nothing but hand a component to OCA.Viewer.
 *
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 */
final class LoadViewerScriptListener implements IEventListener {
    /**
     * App config key: "yes" (default) makes the reading view the action a
     * click runs; "no" leaves it as a menu entry and the click where it was.
     * Set with: occ config:app:set filestead_reader default_action --value=no
     */
    public const DEFAULT_ACTION_KEY = 'default_action';

    public function __construct(
        private readonly IInitialState $initialState,
        private readonly IAppConfig $appConfig,
    ) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof BeforeTemplateRenderedEvent) {
            return;
        }

        $this->initialState->provideInitialState(
            self::DEFAULT_ACTION_KEY,
            $this->appConfig->getValueString(Application::APP_ID, self::DEFAULT_ACTION_KEY, 'yes') !== 'no',
        );

        // Must run after the Viewer app, otherwise OCA.Viewer does not exist yet.
        Util::addScript(Application::APP_ID, 'main', 'viewer');
        Util::addStyle(Application::APP_ID, 'main');
    }
}
