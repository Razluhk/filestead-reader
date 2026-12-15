/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'

import { THEME_DARK, THEME_LIGHT, detectTheme, isDarkColor } from '../../src/theme.js'

/**
 * @param {object} properties the CSS properties the fake window reports
 * @return {object} a window stand in
 */
function windowWith(properties) {
	return {
		document: { documentElement: {} },
		getComputedStyle: () => ({
			getPropertyValue: (name) => properties[name] ?? '',
		}),
	}
}

describe('isDarkColor', () => {
	it('reads the hex notation', () => {
		expect(isDarkColor('#ffffff')).toBe(false)
		expect(isDarkColor('#181818')).toBe(true)
		expect(isDarkColor('#FFF')).toBe(false)
		expect(isDarkColor('#000')).toBe(true)
	})

	it('reads the rgb notation', () => {
		expect(isDarkColor('rgb(255, 255, 255)')).toBe(false)
		expect(isDarkColor('rgb(24, 24, 24)')).toBe(true)
		expect(isDarkColor('rgba(24, 24, 24, 0.9)')).toBe(true)
	})

	it('says nothing about what it cannot read', () => {
		for (const value of ['', '   ', 'transparent', 'var(--x)', null, undefined]) {
			expect(isDarkColor(value)).toBeNull()
		}
	})
})

describe('detectTheme', () => {
	it('follows the nextcloud background variable', () => {
		expect(detectTheme(windowWith({ '--color-main-background': '#181818' })))
			.toBe(THEME_DARK)
		expect(detectTheme(windowWith({ '--color-main-background': '#ffffff' })))
			.toBe(THEME_LIGHT)
	})

	it('falls back to the computed background when the variable is empty', () => {
		expect(detectTheme(windowWith({ 'background-color': 'rgb(20, 20, 20)' })))
			.toBe(THEME_DARK)
	})

	it('defaults to light when nothing can be read', () => {
		expect(detectTheme(windowWith({}))).toBe(THEME_LIGHT)
		expect(detectTheme(null)).toBe(THEME_LIGHT)
		expect(detectTheme({})).toBe(THEME_LIGHT)
	})

	it('survives a window that refuses to hand out styles', () => {
		const hostile = {
			document: { documentElement: {} },
			getComputedStyle: () => { throw new Error('denied') },
		}
		expect(detectTheme(hostile)).toBe(THEME_LIGHT)
	})
})
