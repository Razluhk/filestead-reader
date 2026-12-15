/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Guards the constants that exist on both sides of the language boundary.
 * PHP cannot import JS and vice versa, so the values are written down twice;
 * these checks are what turns a forgotten second edit into a red test instead
 * of a silently broken feature. The PHP side is read as text on purpose: the
 * point is to compare the sources, not to execute them.
 */

import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

import { describe, expect, it } from 'vitest'

import {
	MODE_CLEAN,
	MODE_ORIGINAL,
	MODE_RENDERED,
	MODE_SOURCE,
} from '../../src/urls.js'
import { THEME_DARK, THEME_LIGHT } from '../../src/theme.js'

const appRoot = join(dirname(fileURLToPath(import.meta.url)), '..', '..')

const read = (path) => readFileSync(join(appRoot, path), 'utf8')

/** Extracts the single quoted strings of a `NAME = [...]` list in a source. */
const listIn = (source, name) => {
	const match = source.match(new RegExp(`${name}\\s*=\\s*\\[([^\\]]*)\\]`, 's'))
	if (!match) {
		return null
	}
	return [...match[1].matchAll(/'([^']+)'/g)].map((entry) => entry[1])
}

/** Extracts the value of a `NAME = '...'` string constant in a source. */
const stringIn = (source, name) => {
	const match = source.match(new RegExp(`${name}\\s*=\\s*'([^']*)'`))
	return match ? match[1] : null
}

describe('constants shared between PHP and JS', () => {
	it('mime lists match across Application.php, main.js and the component', () => {
		const php = read('lib/AppInfo/Application.php')
		const mainJs = read('src/main.js')
		const component = read('src/FilesteadReaderComponent.js')

		const phpHtml = listIn(php, 'HTML_MIMES')
		const phpMarkdown = listIn(php, 'MARKDOWN_MIMES')
		expect(phpHtml).not.toBeNull()
		expect(phpMarkdown).not.toBeNull()

		expect(listIn(mainJs, 'HTML_MIMES')).toEqual(phpHtml)
		expect(listIn(mainJs, 'MARKDOWN_MIMES')).toEqual(phpMarkdown)
		expect(listIn(component, 'MARKDOWN_MIMES')).toEqual(phpMarkdown)
	})

	it('mode constants match DocumentController.php', () => {
		const php = read('lib/Controller/DocumentController.php')

		expect(stringIn(php, 'MODE_ORIGINAL')).toBe(MODE_ORIGINAL)
		expect(stringIn(php, 'MODE_CLEAN')).toBe(MODE_CLEAN)
		expect(stringIn(php, 'MODE_RENDERED')).toBe(MODE_RENDERED)
		expect(stringIn(php, 'MODE_SOURCE')).toBe(MODE_SOURCE)
	})

	it('theme constants match MarkdownStylesheet.php', () => {
		const php = read('lib/Service/MarkdownStylesheet.php')

		expect(stringIn(php, 'THEME_LIGHT')).toBe(THEME_LIGHT)
		expect(stringIn(php, 'THEME_DARK')).toBe(THEME_DARK)
	})

	it('iframe sandbox tokens match SandboxPolicy.php', () => {
		const php = read('lib/Http/SandboxPolicy.php')
		const component = read('src/FilesteadReaderComponent.js')

		const phpTokens = stringIn(php, 'SANDBOX_TOKENS')
		expect(phpTokens).not.toBeNull()
		expect(stringIn(component, 'IFRAME_SANDBOX')).toBe(phpTokens)
	})
})
