/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

import { THEME_LIGHT, detectTheme } from './theme.js'
import {
	MODE_CLEAN,
	MODE_ORIGINAL,
	MODE_RENDERED,
	MODE_SOURCE,
	buildDocumentPath,
	modesFor,
} from './urls.js'

const APP_ID = 'filestead_reader'

const MARKDOWN_MIMES = ['text/markdown']

/**
 * The sandbox attribute mirrors the Content-Security-Policy the server sends
 * and must stay in sync with SandboxPolicy::SANDBOX_TOKENS.
 *
 * allow-scripts and allow-same-origin must never both appear here: together
 * they let the framed document remove its own sandbox.
 */
const IFRAME_SANDBOX = 'allow-popups allow-popups-to-escape-sandbox'

/**
 * Label and explanation of every mode, keyed by mode.
 *
 * The values are the English source strings; they double as translation keys,
 * so they must stay literal copies of what l10n/*.json translates.
 */
const MODE_LABELS = {
	[MODE_ORIGINAL]: {
		label: 'Original',
		title: 'Shows the document unchanged, without scripts and without external content.',
	},
	[MODE_CLEAN]: {
		label: 'Cleaned',
		title: 'Shows only text, structure and embedded images from an allow list.',
	},
	[MODE_RENDERED]: {
		label: 'Rendered',
		title: 'Shows the document as typeset text, with tables, footnotes and highlighted code.',
	},
	[MODE_SOURCE]: {
		label: 'Source',
		title: 'Shows the file unchanged, line by line.',
	},
}

/** Handler id the Text app registers with the Viewer. */
const TEXT_HANDLER_ID = 'text'

/**
 * Whether the file may be changed.
 *
 * The Viewer hands the permissions through as the WebDAV letters, but not every
 * caller fills them in. An unknown value is treated as editable, because the
 * editor itself falls back to a read only view; a value that is present and
 * says otherwise is respected.
 *
 * @param {string|number|null} permissions the permissions of the file
 * @return {boolean} whether to offer the edit mode
 */
export function mayEdit(permissions) {
	if (permissions === null || permissions === undefined || permissions === '') {
		return true
	}
	if (typeof permissions === 'number') {
		// OC.PERMISSION_UPDATE
		return (permissions & 2) === 2
	}

	return String(permissions).includes('W')
}

/**
 * Viewer handler component for both file types this app serves.
 *
 * Written with a Vue 2 style render(h), because that is what the Viewer app
 * mounts it with. It deliberately renders no scripts of its own; the whole
 * document lives inside the sandboxed iframe.
 */
export default {
	name: 'FilesteadReaderComponent',

	props: {
		// The Viewer passes the whole file info; only id and mime are needed,
		// because the document is fetched through our own hardened endpoint and
		// never through the WebDAV source URL.
		fileid: {
			type: [Number, String],
			default: null,
		},
		mime: {
			type: String,
			default: '',
		},
		filename: {
			type: String,
			default: '',
		},
		basename: {
			type: String,
			default: '',
		},
		permissions: {
			type: [String, Number],
			default: null,
		},
	},

	data() {
		return {
			mode: null,
			// Read once, when the document is opened: the framed page cannot
			// see Nextcloud's theme variables and gets the answer baked in.
			theme: THEME_LIGHT,
			// Every mode the reader has been in stays mounted, see render().
			shownModes: [],
		}
	},

	computed: {
		isMarkdown() {
			return MARKDOWN_MIMES.includes(this.mime)
		},

		canEdit() {
			// Our script runs on every page, the Text app's does not, so a
			// missing Text app has to stay a normal case rather than a button
			// that does nothing. The path has to be absolute, the Viewer
			// rejects anything else.
			return this.isMarkdown
				&& mayEdit(this.permissions)
				&& String(this.filename).startsWith('/')
				&& typeof window?.OCA?.Viewer?.openWith === 'function'
				&& window?.OCA?.Text !== undefined
		},

		availableModes() {
			return modesFor(this.isMarkdown)
		},

		activeMode() {
			// A mode left over from a previously shown file of the other type
			// would be rejected by the endpoint, so fall back to the default.
			return this.availableModes.includes(this.mode)
				? this.mode
				: this.availableModes[0]
		},

		documentUrl() {
			return this.urlFor(this.activeMode)
		},

		/**
		 * The modes that currently have an iframe, the active one included.
		 *
		 * Kept in the order they were first opened, so switching back and forth
		 * never reorders the elements and Vue can leave them alone.
		 */
		mountedModes() {
			return this.shownModes.includes(this.activeMode)
				? this.shownModes
				: [...this.shownModes, this.activeMode]
		},

		frameTitle() {
			return t(APP_ID, 'Content of {name}', { name: this.basename || this.filename })
		},

		notice() {
			return this.isMarkdown
				? t(APP_ID, 'Isolated reading view: typeset on the server, without scripts. Images from this Nextcloud are embedded, external content is not loaded.')
				: t(APP_ID, 'Isolated view: no scripts, no cookies, no connection to your Nextcloud account. External images and fonts are not loaded.')
		},
	},

	created() {
		this.theme = detectTheme()
	},

	mounted() {
		this.reportReady()
		// Nextcloud switches its palette by restyling the page in place, the
		// component is not remounted. The frames got the theme baked into their
		// URL, so they have to be told; watching the root element's attributes
		// is how a change of --color-main-background becomes visible here.
		// The frames then reload with the other stylesheet, which costs the
		// reading position, but showing the wrong palette until the file is
		// reopened would be worse.
		if (typeof MutationObserver === 'function' && document?.documentElement) {
			this.themeObserver = new MutationObserver(() => {
				const theme = detectTheme()
				if (theme !== this.theme) {
					this.theme = theme
				}
			})
			for (const target of [document.documentElement, document.body]) {
				if (target) {
					this.themeObserver.observe(target, {
						attributes: true,
						attributeFilter: ['class', 'style', 'data-themes', 'data-theme-dark', 'data-theme-light'],
					})
				}
			}
		}
	},

	beforeDestroy() {
		if (this.themeObserver) {
			this.themeObserver.disconnect()
			this.themeObserver = null
		}
	},

	watch: {
		// The Viewer reuses an already mounted instance when the user pages to
		// the next file, so mounted() does not run again.
		fileid() {
			this.mode = null
			// The frames belong to the file that was open, not to the next one.
			this.shownModes = []
			this.reportReady()
		},
	},

	methods: {
		setMode(mode) {
			if (!this.shownModes.includes(this.mode ?? this.activeMode)) {
				// The mode being left has to be remembered before the switch,
				// because until now it was only implied by the default.
				this.shownModes = [...this.shownModes, this.activeMode]
			}
			this.mode = mode
		},

		/**
		 * @param {string} mode one of the modes this file offers
		 * @return {string|null} the endpoint url, null if the file has no id
		 */
		urlFor(mode) {
			// A caller that opens the viewer without a file id would otherwise
			// throw inside render() and leave an empty modal behind.
			try {
				return generateUrl(buildDocumentPath(this.fileid, mode, this.theme))
			} catch (error) {
				return null
			}
		},

		/**
		 * Hands the open Viewer over to the Text app.
		 *
		 * Deliberately not an embedded editor: openWith() only sets the
		 * handler and reopens, so this stays a single call against an id the
		 * Text app registers anyway, instead of a dependency on its embedding
		 * API. The trade is that there is no way back to the reading view
		 * other than closing and opening the file again.
		 */
		openInEditor() {
			if (!this.canEdit) {
				return
			}
			window.OCA.Viewer.openWith(TEXT_HANDLER_ID, { path: this.filename })
		},

		/**
		 * The Viewer keeps its spinner until the handler reports itself ready.
		 * The iframe loads on its own afterwards and shows its own progress.
		 *
		 * doneLoading() comes from the Mime mixin the Viewer injects into every
		 * handler component; it also sets the isLoaded flag the mixin's own
		 * active watcher needs. Emitting the event by hand would leave that flag
		 * false and the spinner stuck on the next file. The fallback keeps the
		 * component usable outside the Viewer, for example in tests.
		 */
		reportReady() {
			if (typeof this.doneLoading === 'function') {
				this.doneLoading()
				return
			}
			this.$emit('update:loaded', true)
		},
	},

	render(h) {
		if (this.documentUrl === null) {
			return h('div', { class: 'filestead-reader' }, [
				h('p', { class: 'filestead-reader__notice' }, t(
					APP_ID,
					'This file cannot be displayed.',
				)),
			])
		}

		const modeButton = (mode) => h('button', {
			class: {
				'filestead-reader__mode': true,
				'filestead-reader__mode--active': this.activeMode === mode,
			},
			attrs: {
				type: 'button',
				title: t(APP_ID, MODE_LABELS[mode].title),
				'aria-pressed': String(this.activeMode === mode),
			},
			on: {
				click: () => this.setMode(mode),
			},
		}, t(APP_ID, MODE_LABELS[mode].label))

		const buttons = this.availableModes.map(modeButton)
		if (this.canEdit) {
			buttons.push(h('button', {
				class: 'filestead-reader__mode filestead-reader__mode--edit',
				attrs: {
					type: 'button',
					title: t(APP_ID, "Opens the file in Nextcloud's Text editor."),
				},
				on: {
					click: () => this.openInEditor(),
				},
			}, t(APP_ID, 'Edit')))
		}

		return h('div', { class: 'filestead-reader' }, [
			h('div', {
				class: 'filestead-reader__modes',
				attrs: {
					role: 'group',
					'aria-label': t(APP_ID, 'Display mode'),
				},
			}, buttons),
			// One frame per mode the reader has opened, stacked, all but the
			// active one hidden. Switching the src instead would reload the
			// document and drop the reader back to the top of a long file;
			// the frame of a mode that is only hidden keeps its position.
			// Hidden rather than unmounted, and hidden by visibility instead
			// of display, so the page keeps its layout and its scrolling.
			h('div', { class: 'filestead-reader__frames' }, this.mountedModes.map((mode) => {
				const active = mode === this.activeMode

				return h('iframe', {
					key: mode,
					class: {
						'filestead-reader__frame': true,
						'filestead-reader__frame--hidden': !active,
					},
					attrs: {
						src: this.urlFor(mode),
						sandbox: IFRAME_SANDBOX,
						referrerpolicy: 'no-referrer',
						title: this.frameTitle,
						// A hidden frame is out of the document for everyone:
						// no tab stop, nothing read out.
						'aria-hidden': active ? null : 'true',
						tabindex: active ? null : '-1',
					},
				})
			})),
			h('p', { class: 'filestead-reader__notice' }, this.notice),
		])
	},
}
