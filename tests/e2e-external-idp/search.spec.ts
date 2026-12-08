/**
 * SPDX-FileCopyrightText: 2025 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * External-IdP regression test for GH #324.
 *
 * Deployment under test: Nextcloud is an OIDC *client* of Keycloak
 * (`user_oidc`), and the `oidc` identity-provider app is NOT installed. In that
 * deployment every Astrolabe API call that mints a per-user MCP token dies with
 *
 *   Class "OCA\OIDCIdentityProvider\Event\TokenGenerationRequestEvent" not found
 *
 * because McpTokenMinter hard-references an `oidc`-app class. Search must work
 * against an external IdP, and must never fail with a PHP fatal.
 *
 * The lane also maps the Nextcloud UID to the Keycloak username, not the `sub`,
 * and checks that the user finds their own note: with the UID ≠ `sub`, an MCP
 * server that took `sub` as the UID answered 200 with zero results.
 */

import type { Page } from '@playwright/test'
import type { Hit } from '../e2e/helpers/indexedFile.ts'

import { expect, test } from '@playwright/test'
import { completeAuthorization } from '../e2e/helpers/authorize.ts'
import { loginViaKeycloak } from './helpers/keycloak-login.ts'

/**
 * The lane's Keycloak user (tests/e2e/keycloak/realm-export.json). The provider
 * hook maps the Nextcloud UID to the username, so UID and `sub` differ on
 * purpose: that is the setup in which nextcloud-mcp-server < 0.249.0 searched
 * the wrong collection (it took `sub` as the UID).
 */
const KEYCLOAK_USERNAME = 'alice'
/** The realm pins this user's id, which Keycloak issues as the `sub` claim. */
const KEYCLOAK_SUB = '11111111-1111-4111-8111-111111111111'

/** The CSRF token of the current Nextcloud page's session. */
async function sessionRequestToken(page: Page): Promise<string> {
	const token = await page.evaluate(() => (window as unknown as { OC?: { requestToken?: string } }).OC?.requestToken ?? '')
	expect(token, 'the page carries a Nextcloud requesttoken').not.toBe('')
	return token
}

test.describe('Astrolabe search behind an external IdP', () => {
	test.beforeEach(async ({ page }) => {
		await loginViaKeycloak(page)
	})

	test('this lane really is running on user_oidc, not oidc', async ({ page }) => {
		// Guards the premise of the test below: if a future change flipped this
		// lane back to the `oidc` app, search would pass for the wrong reason.
		const userOidc = await page.request.get('/apps/user_oidc/api/v1/provider')
		expect(userOidc.status(), 'user_oidc must be installed in this lane').toBeLessThan(500)

		// Nextcloud 404s routes belonging to a disabled app. `GET
		// /apps/oidc/authorize` (LoginRedirector#authorize) is registered
		// whenever the oidc app is enabled — with no query parameters it
		// answers 4xx-but-not-404 — so a 404 here means the app is genuinely
		// absent rather than merely unhappy with the request.
		const oidc = await page.request.get('/apps/oidc/authorize')
		expect(oidc.status(), 'the oidc identity-provider app must be absent').toBe(404)
	})

	test('the Nextcloud UID is the Keycloak username, not the Keycloak sub', async ({ page }) => {
		// Ask Nextcloud itself which account this session belongs to.
		const requestToken = await sessionRequestToken(page)
		const res = await page.request.get('/ocs/v2.php/cloud/user?format=json', {
			headers: { 'OCS-APIRequest': 'true', requesttoken: requestToken },
		})
		const body = await res.text()
		expect(res.status(), `could not read the logged-in user: ${body.slice(0, 800)}`).toBe(200)
		const uid: string = JSON.parse(body).ocs?.data?.id

		expect(
			uid,
			`the lane must not map the Nextcloud UID to the Keycloak sub (got "${uid}"); `
			+ 'see app-hooks/post-installation/15-setup-keycloak-provider.sh',
		).not.toBe(KEYCLOAK_SUB)
		expect(
			uid,
			'the Nextcloud UID must be the Keycloak username; the lane must not map the UID to sub',
		).toBe(KEYCLOAK_USERNAME)
	})

	test('search finds a note the Keycloak user owns, never a token-mint failure', async ({ page }) => {
		test.setTimeout(360_000)

		// The MCP server needs the user's app password to read their notes.
		await completeAuthorization(page)
		await page.goto('/apps/astrolabe')
		const requestToken = await sessionRequestToken(page)

		// A note owned by the logged-in user, created with their own session.
		// The MCP server's scanner polls each provisioned user's Notes app, so
		// no admin step (tag, sync preset) is needed for it to be indexed.
		const stamp = Date.now()
		const marker = `zephyr-lantern-${stamp}`
		const created = await page.request.post('/apps/notes/api/v1/notes', {
			headers: { requesttoken: requestToken },
			data: {
				title: `External IdP probe ${stamp}`,
				content: `# External IdP probe ${stamp}\nUnique phrase: ${marker}.\n`
					+ 'This note exists only to prove the logged-in user finds their own documents.\n',
			},
		})
		expect(created.ok(), `creating the probe note failed: ${(await created.text()).slice(0, 800)}`).toBe(true)
		const noteId = String((await created.json()).id)

		// Search through the UI once: it must never be a token-mint failure.
		const searchBox = page.getByRole('textbox', { name: 'Search query' })
		await expect(searchBox).toBeVisible({ timeout: 15000 })
		await searchBox.fill(marker)
		const responsePromise = page.waitForResponse(
			(r) => r.url().includes('/apps/astrolabe/api/search'),
			{ timeout: 60000 },
		)
		await page.getByRole('button', { name: 'Search', exact: true }).click()
		const response = await responsePromise
		const uiBody = await response.text()
		expect(response.status(), `search failed behind an external IdP: ${uiBody.slice(0, 800)}`).toBe(200)
		expect(JSON.parse(uiBody)).toMatchObject({ success: true })

		// Poll until the note itself comes back. An empty or unrelated result
		// set is a failure: that is how a UID mismatch (searching another
		// user's collection) shows up.
		const deadline = Date.now() + 240_000
		let lastCount = -1
		let found = false
		while (!found && Date.now() < deadline) {
			const res = await page.request.get('/apps/astrolabe/api/search', {
				params: { query: marker, algorithm: 'hybrid', limit: '20' },
				headers: { requesttoken: requestToken },
			})
			const body = await res.text()
			expect(res.status(), `search failed behind an external IdP: ${body.slice(0, 800)}`).toBe(200)
			const results: Array<Hit & { excerpt?: string }> = JSON.parse(body).results ?? []
			lastCount = results.length
			found = results.some((r) => (r.doc_type === 'note' && String(r.id) === noteId)
				|| (r.title ?? '').includes(marker) || (r.excerpt ?? '').includes(marker))
			if (!found) {
				await page.waitForTimeout(5_000)
			}
		}
		expect(
			found,
			`search never returned the user's own note for "${marker}" (last result count: ${lastCount})`,
		).toBe(true)
	})
})
