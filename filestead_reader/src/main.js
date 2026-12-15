/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { DefaultType, registerFileAction } from '@nextcloud/files'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'

import FilesteadReaderComponent from './FilesteadReaderComponent.js'

const APP_ID = 'filestead_reader'

const HTML_MIMES = ['text/html', 'application/xhtml+xml']

const MARKDOWN_MIMES = ['text/markdown']

const SUPPORTED_MIMES = [...HTML_MIMES, ...MARKDOWN_MIMES]

const ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M4 3h16a1 1 0 0 1 1 1v16a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1Zm1 4v12h14V7H5Zm4.1 2.6 1.4 1.4-1.6 1.6 1.6 1.6-1.4 1.4-3-3 3-3Zm5.8 0 3 3-3 3-1.4-1.4 1.6-1.6-1.6-1.6 1.4-1.4Z"/></svg>'

const ICON_MARKDOWN = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M4 3h16a1 1 0 0 1 1 1v16a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1Zm1 4v12h14V7H5Zm2 9V10h2l2 2.5L14 10h2v6h-2v-3.1l-2 2.4-2-2.4V16H7Z"/></svg>'

/**
 * Registering with the Viewer means the document opens in the same frame that
 * shows images and PDFs, in every place that uses the Viewer: Files, Talk,
 * favourites, shared with me.
 *
 * Known limitation of viewer 6.0.0: registerHandler() walks the mime list and
 * skips every mime another handler claimed first, with nothing but a console
 * error. The Text app claims text/html and text/markdown before us, so in
 * practice only the application/xhtml+xml slot is ours. That is enough, because
 * openWith() resolves the handler by id across all slots, but if an app ever
 * claims application/xhtml+xml as well, our handler becomes unreachable and the
 * click silently falls back to whoever claimed the other types.
 *
 * @return {boolean} whether the handler could be registered
 */
function registerHandler() {
	if (!window.OCA?.Viewer?.registerHandler) {
		return false
	}

	window.OCA.Viewer.registerHandler({
		id: APP_ID,
		group: null,
		mimes: SUPPORTED_MIMES,
		component: FilesteadReaderComponent,
	})

	return true
}

if (!registerHandler()) {
	// The Viewer initialises on DOMContentLoaded; if our script runs first we
	// simply try again once the document is ready.
	document.addEventListener('DOMContentLoaded', registerHandler, { once: true })
}

/** @param {object} node a Files node, may be undefined while sorting */
const isMarkdown = (node) => MARKDOWN_MIMES.includes(node?.mime)

/**
 * The Text app claims text/html and text/markdown for its own readers and
 * registers those handlers before us, so the Viewer's own "view" action would
 * pick Text. This action takes the click instead and names the handler
 * explicitly.
 *
 * Files sorts the enabled actions by `order` and takes the first one that
 * declares a default, so the negative order is what makes this one win over
 * the Viewer's action, which carries no order at all.
 *
 * For Markdown this means the click opens the reading view and the Text editor
 * moves into the context menu, which is the trade this app is for.
 *
 * An admin who wants the click to stay where it was turns the default off
 * (occ config:app:set filestead_reader default_action --value=no); the action then
 * sits in the menu with an ordinary order and claims no default. The server
 * provides the flag as initial state on every page.
 */
const takesTheClick = loadState(APP_ID, 'default_action', true) !== false

registerFileAction({
	id: 'filestead_reader:view',
	displayName: ({ nodes }) => (isMarkdown(nodes?.[0])
		? t(APP_ID, 'Open in reading view')
		: t(APP_ID, 'Open in HTML view')),
	iconSvgInline: ({ nodes }) => (isMarkdown(nodes?.[0]) ? ICON_MARKDOWN : ICON),
	order: takesTheClick ? -100 : 50,
	...(takesTheClick ? { default: DefaultType.DEFAULT } : {}),
	enabled: ({ nodes }) => nodes.length === 1
		&& nodes[0].type === 'file'
		&& SUPPORTED_MIMES.includes(nodes[0].mime)
		&& !!window.OCA?.Viewer?.openWith,
	async exec({ nodes }) {
		// openWith pins the handler; a plain open() would fall back to
		// whichever handler claimed the mime type first.
		window.OCA.Viewer.openWith(APP_ID, { path: nodes[0].path })
		return null
	},
})
