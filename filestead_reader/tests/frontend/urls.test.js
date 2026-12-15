/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'

import {
	MODE_CLEAN,
	MODE_ORIGINAL,
	MODE_RENDERED,
	MODE_SOURCE,
	buildDocumentPath,
	modesFor,
} from '../../src/urls.js'

describe('buildDocumentPath', () => {
	it('builds the original mode path', () => {
		expect(buildDocumentPath(42, MODE_ORIGINAL))
			.toBe('/apps/filestead_reader/document/42?mode=original')
	})

	it('builds the clean mode path from a string id', () => {
		expect(buildDocumentPath('42', MODE_CLEAN))
			.toBe('/apps/filestead_reader/document/42?mode=clean')
	})

	it('builds the markdown modes', () => {
		expect(buildDocumentPath(7, MODE_RENDERED))
			.toBe('/apps/filestead_reader/document/7?mode=rendered')
		expect(buildDocumentPath(7, MODE_SOURCE))
			.toBe('/apps/filestead_reader/document/7?mode=source')
	})

	it('appends the theme to markdown modes only', () => {
		expect(buildDocumentPath(7, MODE_RENDERED, 'dark'))
			.toBe('/apps/filestead_reader/document/7?mode=rendered&theme=dark')
		// The theme changes nothing for an HTML document, so it stays out of
		// the URL rather than splitting the cache for nothing.
		expect(buildDocumentPath(7, MODE_ORIGINAL, 'dark'))
			.toBe('/apps/filestead_reader/document/7?mode=original')
	})

	it('refuses an unknown theme', () => {
		expect(() => buildDocumentPath(7, MODE_RENDERED, 'sepia')).toThrow()
	})

	it('refuses an unknown mode', () => {
		expect(() => buildDocumentPath(42, 'raw')).toThrow()
	})

	it('refuses editing, which is not a mode of this endpoint', () => {
		expect(() => buildDocumentPath(42, 'edit')).toThrow()
	})

	it('refuses ids that are not plain positive integers', () => {
		for (const id of ['', '0', '007', '1x', '../7', undefined, null]) {
			expect(() => buildDocumentPath(id, MODE_ORIGINAL)).toThrow()
		}
	})
})

describe('modesFor', () => {
	it('offers the reading modes for markdown and the html modes otherwise', () => {
		expect(modesFor(true)).toEqual([MODE_RENDERED, MODE_SOURCE])
		expect(modesFor(false)).toEqual([MODE_ORIGINAL, MODE_CLEAN])
	})


	it('returns a fresh array the caller may not corrupt', () => {
		const modes = modesFor(true)
		modes.push('nonsense')
		expect(modesFor(true)).toEqual([MODE_RENDERED, MODE_SOURCE])
	})
})
