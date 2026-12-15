<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

return [
    'routes' => [
        [
            // Delivers the document itself. Only ever loaded as the src of a
            // sandboxed iframe, but hardened for direct top level navigation too.
            'name' => 'document#show',
            'url' => '/document/{fileId}',
            'verb' => 'GET',
        ],
    ],
];
