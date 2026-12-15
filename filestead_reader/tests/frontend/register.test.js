/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/router', () => ({
	generateUrl: (path) => `/index.php${path}`,
}))
vi.mock('@nextcloud/l10n', () => ({
	t: (app, text) => text,
}))

const actions = []
vi.mock('@nextcloud/files', () => ({
	DefaultType: Object.freeze({ DEFAULT: 'default', HIDDEN: 'hidden' }),
	registerFileAction: (action) => actions.push(action),
}))

// The admin switch arrives as initial state; the tests set it per case.
const initialState = { default_action: undefined }
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) => (initialState[key] === undefined ? fallback : initialState[key]),
}))

/**
 * The same validation the Viewer app applies in registerHandler(). Copied from
 * viewer 6.0.0, so a handler that fails here would be rejected there as well.
 *
 * @param {object} handler the handler to validate
 * @return {string|undefined} the error message, or undefined when valid
 */
function validateHandler({ id, mimes, mimesAliases, component }) {
	if (!id || id.trim() === '' || typeof id !== 'string') {
		return "The handler doesn't have a valid id"
	}
	if (!(mimes && Array.isArray(mimes)) && !mimesAliases) {
		return 'Handler needs a valid mime array or mimesAliases'
	}
	if (!component || (typeof component !== 'object' && typeof component !== 'function')) {
		return "The handler doesn't have a valid component"
	}
	return undefined
}

describe('viewer handler registration', () => {
	let registered
	let openedWith

	beforeEach(async () => {
		registered = []
		openedWith = []
		actions.length = 0
		vi.resetModules()
		globalThis.window = {
			OCA: {
				Viewer: {
					registerHandler: (handler) => registered.push(handler),
					openWith: (...args) => openedWith.push(args),
				},
			},
		}
		globalThis.document = {
			addEventListener: () => {},
		}
		await import('../../src/main.js')
	})

	it('registers exactly one handler', () => {
		expect(registered).toHaveLength(1)
	})

	it('passes the validation the viewer applies', () => {
		expect(validateHandler(registered[0])).toBeUndefined()
	})

	it('claims the html and markdown mime types', () => {
		expect(registered[0].mimes).toEqual([
			'text/html',
			'application/xhtml+xml',
			'text/markdown',
		])
	})

	it('registers a default file action that outranks the viewer action', () => {
		// Files sorts by (order || 0) and takes the first action with a default,
		// so a negative order is what beats the viewer action, which has none.
		expect(actions).toHaveLength(1)
		expect(actions[0].default).toBe('default')
		expect(actions[0].order).toBeLessThan(0)
	})

	it('takes the click unless the admin turned that off', async () => {
		// No state at all (a page without the listener) keeps the default on.
		expect(actions[0].default).toBe('default')

		initialState.default_action = false
		actions.length = 0
		vi.resetModules()
		await import('../../src/main.js')
		expect(actions).toHaveLength(1)
		expect(actions[0].default).toBeUndefined()
		expect(actions[0].order).toBeGreaterThan(0)
		// Still offered in the menu for the same files.
		const node = { type: 'file', mime: 'text/markdown', path: '/a.md' }
		expect(actions[0].enabled({ nodes: [node] })).toBe(true)

		initialState.default_action = true
		actions.length = 0
		vi.resetModules()
		await import('../../src/main.js')
		expect(actions[0].default).toBe('default')
		initialState.default_action = undefined
	})

	it('offers itself only for the file types it can show', () => {
		const node = { type: 'file', mime: 'text/html', path: '/a.html' }
		expect(actions[0].enabled({ nodes: [node] })).toBe(true)
		expect(actions[0].enabled({ nodes: [{ ...node, mime: 'text/markdown' }] })).toBe(true)
		expect(actions[0].enabled({ nodes: [{ ...node, mime: 'text/plain' }] })).toBe(false)
		expect(actions[0].enabled({ nodes: [node, node] })).toBe(false)
	})

	it('names the action after the file type it was invoked on', () => {
		const html = [{ type: 'file', mime: 'text/html', path: '/a.html' }]
		const markdown = [{ type: 'file', mime: 'text/markdown', path: '/a.md' }]
		expect(actions[0].displayName({ nodes: html })).toContain('HTML')
		expect(actions[0].displayName({ nodes: markdown })).toContain('reading view')
		// Files may ask for the label before a selection exists.
		expect(typeof actions[0].displayName({ nodes: [] })).toBe('string')
		expect(typeof actions[0].iconSvgInline({ nodes: [] })).toBe('string')
	})

	it('pins our handler when it opens the viewer', async () => {
		// A plain open() would fall back to the Text app, which claims
		// text/html as well and registers earlier.
		await actions[0].exec({ nodes: [{ path: '/kontakt.html' }] })
		expect(openedWith).toEqual([['filestead_reader', { path: '/kontakt.html' }]])
	})
})

describe('mayEdit', () => {
	let mayEdit

	beforeEach(async () => {
		vi.resetModules()
		mayEdit = (await import('../../src/FilesteadReaderComponent.js')).mayEdit
	})

	it('reads the webdav permission letters', () => {
		expect(mayEdit('RGDNVW')).toBe(true)
		expect(mayEdit('RGD')).toBe(false)
	})

	it('reads the numeric permissions', () => {
		expect(mayEdit(31)).toBe(true)
		expect(mayEdit(1)).toBe(false)
	})

	it('assumes editable when the caller said nothing', () => {
		// The editor itself falls back to read only, so a missing value must
		// not hide the button on every caller that does not fill it in.
		for (const value of [null, undefined, '']) {
			expect(mayEdit(value)).toBe(true)
		}
	})
})

describe('viewer handler component', () => {
	let component

	beforeEach(async () => {
		vi.resetModules()
		// A known starting point: no Text app, so tests that do not care about
		// the edit button never see one, whatever ran before them.
		globalThis.window = { OCA: { Viewer: { openWith: () => {} } } }
		component = (await import('../../src/FilesteadReaderComponent.js')).default
	})

	/**
	 * Minimal stand in for Vue 2's createElement, recording the tree.
	 *
	 * @param {string} tag element tag
	 * @param {object} data element data
	 * @param {Array|string} children element children
	 * @return {object} the recorded node
	 */
	function h(tag, data, children) {
		return { tag, data: data ?? {}, children: children ?? [] }
	}

	/**
	 * @param {object} overrides state overrides for the render context
	 * @return {object} the rendered tree
	 */
	function render(overrides = {}) {
		const context = {
			fileid: 42,
			mime: 'text/html',
			filename: '/kontakt.html',
			basename: 'kontakt.html',
			permissions: 'RGDNVW',
			mode: null,
			theme: 'light',
			shownModes: [],
			setMode() {},
			openInEditor() {},
			urlFor: component.methods.urlFor,
			...overrides,
		}
		// Resolved in dependency order, the way Vue would.
		const computed = ['isMarkdown', 'canEdit', 'availableModes', 'activeMode',
			'documentUrl', 'mountedModes', 'frameTitle', 'notice']
		for (const name of computed) {
			context[name] = component.computed[name].call(context)
		}

		return component.render.call(context, h)
	}

	/**
	 * @param {object} node the rendered tree
	 * @return {object[]} every iframe, in the order they are mounted
	 */
	function framesOf(node) {
		return node.children
			.find((child) => child.data.class === 'filestead-reader__frames')
			?.children ?? []
	}

	/**
	 * @param {object} node the rendered tree
	 * @return {object} the iframe the reader is looking at
	 */
	function iframeOf(node) {
		return framesOf(node).find((frame) => !frame.data.class['filestead-reader__frame--hidden'])
	}

	/**
	 * @param {object} node the rendered tree
	 * @return {string[]} the labels of the buttons in the switch
	 */
	function labelsOf(node) {
		return node.children
			.find((child) => child.data.class === 'filestead-reader__modes')
			.children.map((button) => button.children)
	}

	it('renders an iframe pointing at the hardened endpoint', () => {
		expect(iframeOf(render()).data.attrs.src)
			.toBe('/index.php/apps/filestead_reader/document/42?mode=original')
	})

	it('follows the selected mode', () => {
		expect(iframeOf(render({ mode: 'clean' })).data.attrs.src)
			.toBe('/index.php/apps/filestead_reader/document/42?mode=clean')
	})

	it('opens a markdown file in the rendered mode and passes the theme', () => {
		const tree = render({ mime: 'text/markdown', basename: 'notiz.md', theme: 'dark' })
		expect(iframeOf(tree).data.attrs.src)
			.toBe('/index.php/apps/filestead_reader/document/42?mode=rendered&theme=dark')
	})

	it('offers the source mode for markdown and the clean mode for html', () => {
		expect(labelsOf(render())).toEqual(['Original', 'Cleaned'])
		expect(labelsOf(render({ mime: 'text/markdown' }))).toEqual(['Rendered', 'Source'])
	})

	it('falls back to the default mode when the file type changed under it', () => {
		// The Viewer reuses the instance when paging on, so a mode picked for
		// the previous file can be one this file does not have.
		const tree = render({ mime: 'text/markdown', mode: 'clean' })
		expect(iframeOf(tree).data.attrs.src)
			.toBe('/index.php/apps/filestead_reader/document/42?mode=rendered&theme=light')
	})

	it('sandboxes the iframe without scripts and without same origin', () => {
		const sandbox = iframeOf(render()).data.attrs.sandbox
		expect(sandbox).toBe('allow-popups allow-popups-to-escape-sandbox')
		expect(sandbox).not.toContain('allow-scripts')
		expect(sandbox).not.toContain('allow-same-origin')
	})

	// The frame of a mode that was open stays mounted, otherwise going back to
	// it would reload the document and put the reader at the top of the file
	// again. Only one frame is ever visible.
	it('keeps a frame for every mode that was open', () => {
		const tree = render({ mode: 'clean', shownModes: ['original'] })
		const frames = framesOf(tree)
		expect(frames.map((frame) => frame.data.key)).toEqual(['original', 'clean'])
		expect(frames.map((frame) => frame.data.class['filestead-reader__frame--hidden']))
			.toEqual([true, false])
		expect(frames[0].data.attrs.src)
			.toBe('/index.php/apps/filestead_reader/document/42?mode=original')
	})

	it('takes the hidden frames out of the reach of the keyboard', () => {
		const hidden = framesOf(render({ mode: 'clean', shownModes: ['original'] }))[0]
		expect(hidden.data.attrs.tabindex).toBe('-1')
		expect(hidden.data.attrs['aria-hidden']).toBe('true')
	})

	it('remembers the mode being left, including the one it started in', () => {
		const context = {
			mode: null,
			activeMode: 'original',
			shownModes: [],
			setMode: component.methods.setMode,
		}
		context.setMode('clean')
		expect(context.shownModes).toEqual(['original'])
		expect(context.mode).toBe('clean')
	})

	it('drops the frames of the previous file', () => {
		const context = { mode: 'clean', shownModes: ['original', 'clean'], reportReady() {} }
		component.watch.fileid.call(context)
		expect(context.shownModes).toEqual([])
		expect(context.mode).toBe(null)
	})

	it('renders no script element of its own', () => {
		const tags = render().children.map((child) => child.tag)
		expect(tags).not.toContain('script')
	})

	it('tells the viewer it is ready', () => {
		const emitted = []
		const context = {
			$emit: (...args) => emitted.push(args),
			reportReady: component.methods.reportReady,
		}
		component.mounted.call(context)
		expect(emitted).toEqual([['update:loaded', true]])
	})

	it('prefers the mixin doneLoading, which also sets the isLoaded flag', () => {
		// Emitting update:loaded by hand leaves the mixin's isLoaded flag false,
		// and the mixin's active watcher then never reports the next file as
		// loaded: the spinner would stay up when the user pages on.
		const emitted = []
		let doneCalled = 0
		const context = {
			$emit: (...args) => emitted.push(args),
			doneLoading: () => { doneCalled++ },
			reportReady: component.methods.reportReady,
		}
		component.mounted.call(context)
		expect(doneCalled).toBe(1)
		expect(emitted).toEqual([])
	})

	it('reports ready again when the viewer swaps the file into a mounted instance', () => {
		let doneCalled = 0
		const context = {
			doneLoading: () => { doneCalled++ },
			reportReady: component.methods.reportReady,
		}
		component.watch.fileid.call(context)
		expect(doneCalled).toBe(1)
	})

	it('offers the edit button only when it can actually work', () => {
		const markdown = { mime: 'text/markdown', filename: '/notiz.md' }
		const withText = { OCA: { Text: {}, Viewer: { openWith: () => {} } } }

		// No Text app on this page: no button, rather than one that fails.
		globalThis.window = { OCA: { Viewer: { openWith: () => {} } } }
		expect(labelsOf(render(markdown))).toEqual(['Rendered', 'Source'])

		globalThis.window = withText
		expect(labelsOf(render(markdown))).toEqual(['Rendered', 'Source', 'Edit'])

		// A file we may not write stays read only.
		expect(labelsOf(render({ ...markdown, permissions: 'RGD' })))
			.toEqual(['Rendered', 'Source'])

		// The Viewer refuses a path that is not absolute, so do not offer it.
		expect(labelsOf(render({ ...markdown, filename: 'notiz.md' })))
			.toEqual(['Rendered', 'Source'])

		// HTML stays without an edit button.
		expect(labelsOf(render())).toEqual(['Original', 'Cleaned'])
	})

	it('keeps showing the document; editing is a way out, not a mode', () => {
		globalThis.window = { OCA: { Text: {}, Viewer: { openWith: () => {} } } }
		const tree = render({ mime: 'text/markdown', filename: '/notiz.md' })

		expect(iframeOf(tree).data.attrs.src)
			.toBe('/index.php/apps/filestead_reader/document/42?mode=rendered&theme=light')
	})

	it('hands the open viewer to the Text handler by id', () => {
		// A plain open() would land back on us, because our own file action
		// claims the click for markdown.
		const calls = []
		globalThis.window = {
			OCA: { Text: {}, Viewer: { openWith: (...args) => calls.push(args) } },
		}
		const context = {
			canEdit: true,
			filename: '/ordner/notiz.md',
			openInEditor: component.methods.openInEditor,
		}
		context.openInEditor()

		expect(calls).toEqual([['text', { path: '/ordner/notiz.md' }]])
	})

	it('does nothing when editing is not possible', () => {
		const calls = []
		globalThis.window = {
			OCA: { Viewer: { openWith: (...args) => calls.push(args) } },
		}
		const context = {
			canEdit: false,
			filename: '/notiz.md',
			openInEditor: component.methods.openInEditor,
		}
		context.openInEditor()

		expect(calls).toEqual([])
	})

	it('renders a message instead of throwing when there is no file id', () => {
		const context = {
			fileid: null,
			mode: 'original',
			activeMode: 'original',
			urlFor: component.methods.urlFor,
		}
		const url = component.computed.documentUrl.call(context)
		expect(url).toBeNull()

		const tree = component.render.call(
			{ ...context, documentUrl: null, frameTitle: '' },
			h,
		)
		expect(iframeOf(tree)).toBeUndefined()
		expect(JSON.stringify(tree)).toContain('cannot be displayed')
	})
})
