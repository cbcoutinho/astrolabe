/**
 * SPDX-FileCopyrightText: 2025 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Integration test for native sync-event delivery.
 *
 * Astrolabe's own event listeners deliver Nextcloud change events straight to
 * the MCP server's webhook ingress (POST /webhooks/nextcloud), replacing the
 * previous "register webhooks via the MCP server / webhook_listeners app" path.
 * The webhook_listeners app is NOT installed in this environment, so this test
 * exercises the native path end-to-end: enable a sync preset in the admin UI,
 * create a brand-new note (Notes preset) or a page written as a file into a
 * collective (Collectives preset), and assert it becomes searchable.
 *
 * Requires:
 * - Nextcloud with Astrolabe, OIDC, Notes and Collectives apps installed
 * - MCP server running with WEBHOOK_SECRET set (so the ingress is mounted) and
 *   mcp_webhook_secret configured on the Nextcloud side to the same value
 *   (both wired in docker-compose.yml + app-hooks/25-configure-mcp-server.sh)
 *
 * Note: the compose environment also runs the periodic polling scanner
 * (VECTOR_SYNC_SCAN_INTERVAL), so this test asserts the integrated outcome
 * (the note is delivered and indexed). The native delivery mechanism itself —
 * envelope shape, secret auth, filtering, enqueue — is covered in isolation by
 * the unit and consumer-pact suites.
 */

import { test, expect } from './fixtures.ts'
import { completeAuthorization } from './helpers/authorize.ts'

const NC_BASE = 'http://localhost:8080'
const NC_AUTH = 'Basic ' + Buffer.from('admin:admin').toString('base64')

test.describe('Astrolabe native sync', () => {
	test('enabling the Notes preset delivers a new note to the MCP server', async ({ authenticatedPage: page }) => {
		test.setTimeout(360_000)

		// Step 1: authorize so the MCP server discovers the user and starts
		// indexing (native delivery still needs the user's app password on the
		// MCP side to fetch content over WebDAV).
		await completeAuthorization(page)

		// The requesttoken is required for state-changing POSTs and for the
		// session-authenticated search endpoint.
		const requestToken = await page.evaluate(() => (window as unknown as { OC?: { requestToken?: string } }).OC?.requestToken ?? '')
		expect(requestToken).not.toBe('')

		// Step 2: enable the Notes sync preset through the admin UI so its native
		// listeners subscribe (this also verifies the reworked admin panel).
		await page.goto('/settings/admin/astrolabe')
		const notesCard = page.locator('.webhook-preset-card', { hasText: 'Notes' })
		await expect(notesCard).toBeVisible({ timeout: 30_000 })
		// If a previous run left it enabled, we're already good; otherwise enable.
		const enableButton = notesCard.getByRole('button', { name: 'Enable' })
		if (await enableButton.count() > 0) {
			await enableButton.click()
			await expect(notesCard.getByText('Enabled')).toBeVisible({ timeout: 15_000 })
		}

		// Step 3: create a uniquely identifiable note via WebDAV, under the
		// Notes folder so it matches the Notes preset's path filter.
		const marker = `astrolabe-native-sync-marker-${Date.now()}`
		const noteName = `native-sync-${Date.now()}.md`
		const putRes = await fetch(`${NC_BASE}/remote.php/dav/files/admin/Notes/${noteName}`, {
			method: 'PUT',
			headers: { Authorization: NC_AUTH },
			body: `Kubernetes cluster note. Unique phrase: ${marker}.`,
		})
		expect(putRes.ok, `WebDAV PUT failed: HTTP ${putRes.status}`).toBeTruthy()

		// Step 4: poll the session-authenticated search endpoint until the new
		// note is indexed and returned for its unique marker phrase.
		let lastCount = -1
		await expect.poll(
			async () => {
				const res = await page.request.get('/apps/astrolabe/api/search', {
					params: { query: marker, algorithm: 'hybrid', limit: '10', include_pca: 'false' },
					headers: { requesttoken: requestToken },
				})
				if (!res.ok()) {
					return false
				}
				const data = await res.json()
				const results: Array<{ title?: string, excerpt?: string }> = data.results ?? []
				lastCount = results.length
				return results.some((r) => (r.title ?? '').includes(marker) || (r.excerpt ?? '').includes(marker))
			},
			{ timeout: 240_000, intervals: [5_000], message: `note "${noteName}" never became searchable (last result count: ${lastCount})` },
		).toBe(true)
	})

	test('enabling the Collectives preset delivers a page written as a file', async ({ authenticatedPage: page }) => {
		test.setTimeout(420_000)

		await completeAuthorization(page)
		const requestToken = await page.evaluate(() => (window as unknown as { OC?: { requestToken?: string } }).OC?.requestToken ?? '')
		expect(requestToken).not.toBe('')

		// Step 1: enable collectives_sync from the admin UI. It is listed only
		// because the e2e stack installs Collectives.
		await page.goto('/settings/admin/astrolabe')
		const collectivesCard = page.locator('.webhook-preset-card', { hasText: 'Collectives' })
		await expect(collectivesCard).toBeVisible({ timeout: 30_000 })
		const enableButton = collectivesCard.getByRole('button', { name: 'Enable' })
		if (await enableButton.count() > 0) {
			await enableButton.click()
			await expect(collectivesCard.getByText('Enabled')).toBeVisible({ timeout: 15_000 })
		}

		// Step 2: create an invented collective (unique per run, so a rerun
		// against the same stack does not collide with an earlier one).
		const runId = Date.now()
		const collectiveName = `Field Guide ${runId}`
		const ocsHeaders = { Authorization: NC_AUTH, 'OCS-APIRequest': 'true', Accept: 'application/json', 'Content-Type': 'application/json' }
		const createRes = await fetch(`${NC_BASE}/ocs/v2.php/apps/collectives/api/v1.0/collectives`, {
			method: 'POST',
			headers: ocsHeaders,
			body: JSON.stringify({ name: collectiveName }),
		})
		expect(createRes.ok, `creating the collective failed: HTTP ${createRes.status}`).toBeTruthy()

		// The member's Collectives folder is a per-user setting (a hidden
		// `/.Collectives` by default in recent versions). A PROPFIND on the
		// user's root sets the mounts up, which also initialises the setting.
		await fetch(`${NC_BASE}/remote.php/dav/files/admin/`, { method: 'PROPFIND', headers: { Authorization: NC_AUTH, Depth: '0' } })
		const folderRes = await fetch(`${NC_BASE}/ocs/v2.php/apps/collectives/api/v1.0/settings/user/user_folder`, { headers: ocsHeaders })
		const folderData = folderRes.ok ? await folderRes.json() : null
		const userFolder: string = folderData?.ocs?.data?.user_folder || '/.Collectives'

		// Step 3: write a page into the collective as a plain file over WebDAV,
		// the way the desktop client would.
		const marker = `astrolabe-collectives-sync-marker-${runId}`
		const pagePath = [...userFolder.split('/').filter(Boolean), collectiveName, 'Tide tables.md']
			.map(encodeURIComponent)
			.join('/')
		const putRes = await fetch(`${NC_BASE}/remote.php/dav/files/admin/${pagePath}`, {
			method: 'PUT',
			headers: { Authorization: NC_AUTH },
			body: `# Tide tables\n\nHigh and low water for the harbour. Unique phrase: ${marker}.`,
		})
		expect(putRes.ok, `WebDAV PUT failed: HTTP ${putRes.status}`).toBeTruthy()

		// Step 4: the page comes back as a collective_page result.
		let lastTypes: string[] = []
		await expect.poll(
			async () => {
				const res = await page.request.get('/apps/astrolabe/api/search', {
					params: { query: marker, algorithm: 'hybrid', limit: '10', include_pca: 'false' },
					headers: { requesttoken: requestToken },
				})
				if (!res.ok()) {
					return false
				}
				const data = await res.json()
				const results: Array<{ doc_type?: string, title?: string, excerpt?: string }> = data.results ?? []
				lastTypes = results.map((r) => r.doc_type ?? '?')
				return results.some((r) => r.doc_type === 'collective_page'
					&& ((r.title ?? '').includes('Tide tables') || (r.excerpt ?? '').includes(marker)))
			},
			{ timeout: 300_000, intervals: [5_000], message: `the page never became searchable as collective_page (last result types: ${lastTypes.join(', ')})` },
		).toBe(true)
	})
})
