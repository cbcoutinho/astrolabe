/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect } from '@playwright/test'

/**
 * Rewrite the search page's app-config initial state, as PageController would
 * provide it on a server in that state (for example one whose listing names,
 * or lacks, the viewer's launch tool).
 */
export async function withAppConfig(page: Page, patch: Record<string, unknown>): Promise<void> {
	await page.route((url) => /\/apps\/astrolabe\/?$/.test(url.pathname), async (route) => {
		if (route.request().resourceType() !== 'document') {
			await route.fallback()
			return
		}
		const response = await route.fetch()
		const html = await response.text()
		const marker = /(id="initial-state-astrolabe-app-config" value=")([^"]*)(")/
		expect(html, 'the page provides app-config').toMatch(marker)
		const body = html.replace(marker, (_m, pre: string, value: string, post: string) => {
			const config = JSON.parse(Buffer.from(value, 'base64').toString('utf8'))
			return pre + Buffer.from(JSON.stringify({ ...config, ...patch })).toString('base64') + post
		})
		// The fetched body is already decoded, and its length changes.
		const headers = { ...response.headers() }
		delete headers['content-encoding']
		delete headers['content-length']
		await route.fulfill({ status: response.status(), headers, body })
	})
}
