/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineConfig } from 'vite'

export default defineConfig({
	build: {
		emptyOutDir: false,
		lib: {
			entry: 'src/main.js',
			formats: ['iife'],
			name: 'FilesteadReader',
			fileName: () => 'main.js',
		},
		outDir: 'js',
		rollupOptions: {
			output: {
				assetFileNames: 'main.[ext]',
				banner: '/* SPDX-FileCopyrightText: 2026 Razluhk\\n * SPDX-License-Identifier: AGPL-3.0-or-later */',
			},
		},
	},
})
