/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { THEME_DARK, THEME_LIGHT } from './theme.js'

/** HTML modes. */
export const MODE_ORIGINAL = 'original'
export const MODE_CLEAN = 'clean'

/** Markdown modes. */
export const MODE_RENDERED = 'rendered'
export const MODE_SOURCE = 'source'

const HTML_MODES = [MODE_ORIGINAL, MODE_CLEAN]
const MARKDOWN_MODES = [MODE_RENDERED, MODE_SOURCE]
const THEMES = [THEME_LIGHT, THEME_DARK]

/**
 * Builds the app relative path of the viewer document endpoint.
 *
 * Kept free of Nextcloud imports so it can be unit tested; the caller runs the
 * result through generateUrl() to add the web root.
 *
 * @param {string|number} fileId file id of the file to show
 * @param {string} mode one of the mode constants
 * @param {string} [theme] palette for the Markdown modes, ignored otherwise
 * @return {string} app relative path including the query string
 */
export function buildDocumentPath(fileId, mode, theme = null) {
	const markdown = MARKDOWN_MODES.includes(mode)
	if (!markdown && !HTML_MODES.includes(mode)) {
		throw new Error(`unknown viewer mode: ${mode}`)
	}
	const id = String(fileId)
	if (!/^[1-9][0-9]*$/.test(id)) {
		throw new Error(`invalid file id: ${id}`)
	}

	let path = `/apps/filestead_reader/document/${id}?mode=${mode}`

	// The theme only changes the stylesheet of a rendered Markdown page; adding
	// it to the HTML modes would only vary the URL for nothing.
	if (markdown && theme !== null) {
		if (!THEMES.includes(theme)) {
			throw new Error(`unknown theme: ${theme}`)
		}
		path += `&theme=${theme}`
	}

	return path
}

/**
 * The modes offered for a file, in the order they appear in the switch.
 *
 * @param {boolean} isMarkdown whether the file is rendered as Markdown
 * @return {string[]} the available modes, the first one being the default
 */
export function modesFor(isMarkdown) {
	return isMarkdown ? [...MARKDOWN_MODES] : [...HTML_MODES]
}
