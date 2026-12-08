/**
 * SPDX-FileCopyrightText: 2025 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Checks that an example stack under examples/ works as documented: a user
 * signs in through the third-party IdP, gets a Nextcloud account named after
 * their username, and finds their own note with Astrolabe search.
 *
 * Both examples map the Nextcloud UID to the IdP username while the IdP issues
 * an opaque `sub` (Authelia's default, authentik's default `sub_mode`), and both
 * keep user_oidc's bearer audience check on. The MCP server (>= 0.249.0) learns
 * the caller's account by asking Nextcloud about their bearer token; if the
 * token's `aud` lacks the Nextcloud client id, Nextcloud answers 401, the server
 * falls back to `sub`, and search returns nothing. That is what the last
 * assertion catches.
 */

import type { Page } from '@playwright/test'
import type { Hit } from '../e2e/helpers/indexedFile.ts'

import { expect, test } from '@playwright/test'
import { completeAuthorization } from '../e2e/helpers/authorize.ts'
import { EXAMPLE_USER, exampleIdp, loginViaIdp } from './helpers/idp-login.ts'

/**
 * An HTTP call made from inside the page, so it uses the browser's session and
 * its hostname mapping (see playwright.examples.config.ts).
 */
async function inPage(page: Page, path: string, init: { method?: string, body?: unknown } = {}): Promise<{ status: number, body: string }> {
	return page.evaluate(async ({ path, method, body }) => {
		const oc = (window as unknown as { OC: { requestToken: string, webroot: string } }).OC
		const res = await fetch(`${oc.webroot}${path}`, {
			method: method ?? 'GET',
			headers: {
				requesttoken: oc.requestToken,
				'OCS-APIRequest': 'true',
				...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
			},
			body: body === undefined ? undefined : JSON.stringify(body),
		})
		return { status: res.status, body: await res.text() }
	}, { path, method: init.method, body: init.body })
}

const idp = exampleIdp()

test(`${idp} example: the user finds their own note`, async ({ page }) => {
	test.setTimeout(480_000)

	await loginViaIdp(page, idp)

	// The account is the IdP username, not the opaque `sub`.
	const user = await inPage(page, '/ocs/v2.php/cloud/user?format=json')
	expect(user.status, `could not read the logged-in user: ${user.body.slice(0, 800)}`).toBe(200)
	expect(
		JSON.parse(user.body).ocs?.data?.id,
		'the example maps the Nextcloud UID to the IdP username (--mapping-uid=preferred_username)',
	).toBe(EXAMPLE_USER.username)

	// The MCP server needs the user's app password to read their notes.
	await completeAuthorization(page)
	await page.goto('/apps/astrolabe')

	const stamp = Date.now()
	const marker = `zephyr-lantern-${stamp}`
	const created = await inPage(page, '/index.php/apps/notes/api/v1/notes', {
		method: 'POST',
		body: { title: `Example probe ${stamp}`, content: `# Example probe\nUnique phrase: ${marker}.\n` },
	})
	expect(created.status, `creating the probe note failed: ${created.body.slice(0, 800)}`).toBe(200)
	const noteId = String(JSON.parse(created.body).id)

	// Poll until the note comes back. HTTP 200 with zero results is the failure
	// this guards against: the server searched the `sub`'s (empty) collection.
	const deadline = Date.now() + 300_000
	let lastCount = -1
	let found = false
	while (!found && Date.now() < deadline) {
		const res = await inPage(page, `/index.php/apps/astrolabe/api/search?query=${encodeURIComponent(marker)}&algorithm=hybrid&limit=20`)
		expect(res.status, `search failed: ${res.body.slice(0, 800)}`).toBe(200)
		const results: Array<Hit & { excerpt?: string }> = JSON.parse(res.body).results ?? []
		lastCount = results.length
		found = results.some((r) => (r.doc_type === 'note' && String(r.id) === noteId)
			|| (r.title ?? '').includes(marker) || (r.excerpt ?? '').includes(marker))
		if (!found) {
			await page.waitForTimeout(5_000)
		}
	}
	expect(
		found,
		`search never returned the user's own note for "${marker}" (last result count: ${lastCount}). `
		+ 'If the MCP server logs a 401 from /cloud/user, the IdP access token lacks the Nextcloud client id in `aud`.',
	).toBe(true)
})
