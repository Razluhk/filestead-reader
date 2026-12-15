/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export const THEME_LIGHT = 'light'
export const THEME_DARK = 'dark'

/**
 * Reads a CSS colour and says whether it is a dark surface.
 *
 * Only the notations Nextcloud actually produces for its theme variables are
 * handled: a hex triple or an rgb()/rgba() function.
 *
 * @param {string} color value of a CSS colour property
 * @return {boolean|null} true for dark, false for light, null if unreadable
 */
export function isDarkColor(color) {
	const value = String(color || '').trim().toLowerCase()
	if (value === '') {
		return null
	}

	let rgb = null

	const hex = value.match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/)
	if (hex) {
		const digits = hex[1].length === 3
			? hex[1].split('').map((d) => d + d)
			: [hex[1].slice(0, 2), hex[1].slice(2, 4), hex[1].slice(4, 6)]
		rgb = digits.map((d) => parseInt(d, 16))
	}

	const fn = value.match(/^rgba?\(([^)]+)\)$/)
	if (fn) {
		const parts = fn[1].split(/[\s,/]+/).filter((p) => p !== '').slice(0, 3)
		if (parts.length === 3) {
			const numbers = parts.map((p) => Number.parseFloat(p))
			if (numbers.every((n) => Number.isFinite(n))) {
				rgb = numbers
			}
		}
	}

	if (rgb === null) {
		return null
	}

	// Perceived brightness, the usual weighting; the exact cut only has to
	// separate Nextcloud's light surface from its dark one.
	const brightness = (rgb[0] * 299 + rgb[1] * 587 + rgb[2] * 114) / 1000

	return brightness < 128
}

/**
 * Determines which palette the rendered document should use.
 *
 * The document lives in a sandboxed iframe in an opaque origin and inherits no
 * CSS variables from Nextcloud, so the decision is made out here and travelled
 * to the server as a parameter. Reading Nextcloud's own background is the right
 * source: it already reflects the user's choice, including "follow the system",
 * which a prefers-color-scheme query in the document would get wrong for anyone
 * who picked a fixed theme.
 *
 * @param {Window} [win] window to inspect, injectable for tests
 * @return {string} THEME_LIGHT or THEME_DARK
 */
export function detectTheme(win = typeof window === 'undefined' ? null : window) {
	if (!win?.document?.documentElement || typeof win.getComputedStyle !== 'function') {
		return THEME_LIGHT
	}

	try {
		const styles = win.getComputedStyle(win.document.documentElement)
		for (const property of ['--color-main-background', 'background-color']) {
			const dark = isDarkColor(styles.getPropertyValue(property))
			if (dark !== null) {
				return dark ? THEME_DARK : THEME_LIGHT
			}
		}
	} catch (error) {
		// A window we may not read styles from is not worth failing over.
	}

	return THEME_LIGHT
}
