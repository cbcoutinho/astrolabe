/**
 * SPDX-FileCopyrightText: 2025 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Integration tests for the Astrolabe semantic search UI.
 *
 * These tests require:
 * - Nextcloud with Astrolabe, OIDC, and Notes apps installed
 * - MCP server running in login-flow mode with semantic search enabled
 * - Test data seeded via app-hooks (notes created in admin's Notes folder)
 *
 * Vector sync only begins after the user completes the authorization flow,
 * so the search test handles auth → sync wait → search in sequence.
 */

import type { Page } from '@playwright/test'

import { test, expect, snap } from './fixtures.ts'
import { withAppConfig } from './helpers/appConfig.ts'
import { completeAuthorization } from './helpers/authorize.ts'
import { waitForIndexing } from './helpers/indexing.ts'
import { login } from './helpers/login.ts'

test.describe('Astrolabe search', () => {
	test('search UI elements are visible', async ({ authenticatedPage: page }, testInfo) => {
		await page.goto('/apps/astrolabe')

		// Search input
		await expect(page.getByRole('textbox', { name: 'Search query' })).toBeVisible({ timeout: 15000 })

		// Algorithm selector (NcSelect renders a combobox with no accessible
		// name, so match its wrapper class instead of a role+name)
		await expect(page.locator('.mcp-algorithm-select')).toBeVisible()

		// Search button
		await expect(page.getByRole('button', { name: 'Search', exact: true })).toBeVisible()

		// Advanced options toggle
		await expect(page.getByRole('button', { name: 'Advanced options' })).toBeVisible()

		await snap(page, testInfo, 'search page - empty form')
	})

	test('advanced options expand and show controls', async ({ authenticatedPage: page }) => {
		await page.goto('/apps/astrolabe')

		// Click advanced options
		await page.getByRole('button', { name: 'Advanced options' }).click()

		// Scope to the main content area to avoid matching nav items
		const mainContent = page.getByRole('main')

		// Verify document type filters are visible
		await expect(mainContent.getByText('Document Types')).toBeVisible()
		await expect(mainContent.getByText('Notes')).toBeVisible()
		await expect(mainContent.getByText('Deck Cards')).toBeVisible()

		// Result limit field. Exact: the server relevance hint mentions "the
		// result limit" too.
		await expect(mainContent.getByText('Result Limit', { exact: true })).toBeVisible()

		// The captions are tied to their controls, so assistive tech announces
		// them: the grouped controls by fieldset legend, the field by for/id.
		await expect(mainContent.getByRole('group', { name: 'Document Types' })).toBeVisible()
		await expect(mainContent.getByRole('group', { name: 'Folders (files)' })).toBeVisible()
		await expect(mainContent.getByLabel('Result Limit', { exact: true })).toHaveAttribute('type', 'number')

		// Result shape. Dense-only search cannot group passages by document,
		// so the per-document option is offered only for the other algorithms.
		await expect(mainContent.getByLabel('Results per document')).toBeVisible()

		// One relevance control: sent to the server as min_relevance and
		// applied to the rows already shown.
		await expect(mainContent.getByLabel(/^Minimum relevance/)).toBeVisible()
	})

	test('complete authorization and perform search with Plotly visualization', async ({ authenticatedPage: page }) => {
		// This test covers auth + sync + search — needs extra time
		test.setTimeout(360_000)

		// Step 1: Complete the Astrolabe authorization flow
		await completeAuthorization(page)

		// Step 2: Wait for vector sync to index the seeded test data.
		await waitForIndexing()

		// Step 3: Navigate to the main search UI
		await page.goto('/apps/astrolabe')

		// Step 4: Perform a search for the seeded test data
		const searchInput = page.getByRole('textbox', { name: 'Search query' })
		await expect(searchInput).toBeVisible({ timeout: 15000 })
		await searchInput.fill('kubernetes cluster architecture')
		// The query box is a multi-line textarea: Enter inserts a newline,
		// Ctrl/Cmd+Enter submits the search.
		await searchInput.press('Control+Enter')

		// Step 5: Wait for search results, error, or no-results state
		// Use .first() because the results count text also appears in the Plotly heading
		const resultsText = page.getByText(/\d+ results?/).first()
		const noResults = page.getByText('No results found')
		const errorNote = page.locator('.mcp-error')

		const resultOrError = resultsText.or(errorNote).or(noResults)
		await expect(resultOrError).toBeVisible({ timeout: 30000 })

		// Verify we got results (not error or empty)
		if ((await errorNote.count()) > 0) {
			const errorText = await errorNote.textContent()
			throw new Error(`Search failed with error: ${errorText}`)
		}
		await expect(resultsText).toBeVisible()

		// Step 6: Verify search results are displayed
		const resultItems = page.locator('.mcp-result-item')
		const resultCount = await resultItems.count()
		expect(resultCount).toBeGreaterThan(0)

		// Step 7: Verify Plotly 3D visualization rendered (wait for async SVG injection)
		await expect(page.locator('#viz-plot .main-svg').first()).toBeVisible({ timeout: 15000 })

		// Step 8: Verify a result item has expected structure
		const firstResult = resultItems.first()
		await expect(firstResult.locator('.mcp-result-type')).toBeVisible()
		await expect(firstResult.locator('.mcp-result-title')).toBeVisible()

		// No per-result score badge. Asserted ABSENT rather than simply dropped,
		// because the number it used to show was misleading rather than merely
		// redundant: the server's `score` for the default algorithm is an RRF
		// rank artifact bounded by ~2/VECTOR_SEARCH_RRF_K (about 0.033 at k=60),
		// so a near-perfect hit rendered as "3%". Re-adding any raw `score`
		// percentage should fail here.
		await expect(firstResult.locator('.mcp-result-score')).toHaveCount(0)
	})

	test('a user without background indexing is told to enable it', async ({ page, request }, testInfo) => {
		// A new user, so no other spec has stored an app password for them.
		const id = Date.now()
		const user = `unprovisioned-${id}`
		const password = `E2e-${id}-pw!`
		const origin = new URL(process.env.BASE_URL ?? 'http://localhost:8080/index.php/').origin
		const headers = {
			Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64'),
			'OCS-APIRequest': 'true',
		}
		const created = await request.post(`${origin}/ocs/v2.php/cloud/users`, { headers, data: { userid: user, password } })
		expect(created.ok()).toBe(true)

		try {
			await login(page, user, password)
			await page.goto('/apps/astrolabe')
			const input = page.getByRole('textbox', { name: 'Search query' })
			await input.fill('quarterly report')
			const response = page.waitForResponse((r) => r.url().includes('/apps/astrolabe/api/search?'))
			await input.press('Control+Enter')
			expect((await response).status()).toBe(428)

			const note = page.locator('.mcp-error')
			await expect(note).toContainText('enable background indexing')
			await note.scrollIntoViewIfNeeded()
			await snap(page, testInfo, 'search - background indexing not enabled')

			await note.getByRole('button', { name: 'Open settings' }).click()
			await expect(page.locator('#mcp-enable-background-button')).toBeVisible({ timeout: 15_000 })
		} finally {
			await request.delete(`${origin}/ocs/v2.php/cloud/users/${user}`, { headers })
		}
	})

	test('a search that times out offers keyword search instead', async ({ authenticatedPage: page }) => {
		// The server's answer when the MCP server did not reply in time (it was
		// waiting on the embedding service); faked here, since an unresponsive
		// gateway cannot be staged in the e2e stack. Keyword search does not
		// need the embedding service, so the retry is let through.
		const algorithms: string[] = []
		await page.route('**/apps/astrolabe/api/search?**', async (route) => {
			const algorithm = new URL(route.request().url()).searchParams.get('algorithm') ?? ''
			algorithms.push(algorithm)
			if (algorithm !== 'bm25') {
				await route.fulfill({
					status: 504,
					contentType: 'application/json',
					body: JSON.stringify({ success: false, code: 'search_timeout', error: 'The search did not finish in time.' }),
				})
				return
			}
			await route.continue()
		})
		await page.goto('/apps/astrolabe')
		const input = page.getByRole('textbox', { name: 'Search query' })
		await input.fill('quarterly report')
		await input.press('Control+Enter')

		await expect(page.getByText('The embedding service may be starting up or unavailable')).toBeVisible()
		await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible()
		const keyword = page.waitForRequest((r) => r.url().includes('/api/search') && r.url().includes('algorithm=bm25'))
		await page.getByRole('button', { name: 'Search by keyword instead' }).click()
		await keyword
		expect(algorithms.at(-1)).toBe('bm25')
		await expect(page.getByText('The embedding service may be starting up or unavailable')).toHaveCount(0)
	})

	test('a folder filter naming a missing folder says so', async ({ authenticatedPage: page }) => {
		// nextcloud-mcp-server 0.228.0 answers a path_prefixes folder that does
		// not exist with 400 folder_not_found (GH #1982); only a provisioned
		// caller resolves folders. The folder picker cannot choose a missing
		// folder, so the filter is added to the page's real request, which the
		// real controller and MCP server then answer.
		test.setTimeout(120_000)
		await completeAuthorization(page)
		await page.route('**/apps/astrolabe/api/search?**', async (route) => {
			const url = new URL(route.request().url())
			url.searchParams.set('path_prefixes', '/does-not-exist')
			await route.continue({ url: url.toString() })
		})
		await page.goto('/apps/astrolabe')
		const input = page.getByRole('textbox', { name: 'Search query' })
		await input.fill('quarterly report')
		// The server's own answer first, so a filter that never applied fails
		// here rather than as a missing message.
		const response = page.waitForResponse((r) => r.url().includes('/apps/astrolabe/api/search?') && r.url().includes('path_prefixes=%2Fdoes-not-exist'))
		await input.press('Control+Enter')
		const answer = await response
		expect(answer.status()).toBe(400)
		expect((await answer.json()).code).toBe('folder_not_found')

		await expect(page.locator('.mcp-error')).toContainText('Folder not found: /does-not-exist. Check the folder filter.')
	})

	// Escape is ignored while the cursor is in the picker's "Filter file list"
	// box, where the picker puts it: @nextcloud/vue 9.15.0's NcModal listens for
	// Escape without allowInInput. See the fixme test in sar.spec.ts.
	// TODO: nextcloud-libraries/nextcloud-vue#9382. Make this test() once a release fixes it.
	test.fixme('Escape from the folder picker\'s filter box keeps the selected folders', async ({ authenticatedPage: page }) => {
		await page.goto('/apps/astrolabe')
		await page.getByRole('button', { name: 'Advanced options' }).click()
		const chips = page.locator('.mcp-filter-chip')
		const before = await chips.allTextContents()

		await page.getByRole('main').getByRole('button', { name: /^(Choose|Add) folders…$/ }).click()
		const picker = page.getByRole('dialog', { name: /Select folders to search/ })
		await expect(picker.getByRole('textbox', { name: 'Filter file list' })).toBeFocused()
		await page.keyboard.press('Escape')
		await expect(picker).toHaveCount(0)
		expect(await chips.allTextContents()).toEqual(before)
	})

	test('a suspended service says so once, without the gateway reason', async ({ authenticatedPage: page }) => {
		// The controller's answer when the hosting gateway reports the hosted
		// MCP server as suspended. Stubbed: the e2e stack has no gateway.
		await page.route('**/apps/astrolabe/api/search?**', async (route) => {
			await route.fulfill({
				status: 402,
				contentType: 'application/json',
				body: JSON.stringify({ success: false, code: 'tenant_suspended', error: 'This service is suspended.' }),
			})
		})
		await page.goto('/apps/astrolabe')
		const input = page.getByRole('textbox', { name: 'Search query' })
		const message = page.getByText('This service is suspended. Contact your administrator.')
		// A repeated search replaces the message rather than adding a second.
		for (const query of ['quarterly report', 'annual report']) {
			await input.fill(query)
			await input.press('Control+Enter')
			await expect(message).toHaveCount(1)
		}
		await expect(page.getByText('This service is suspended.', { exact: true })).toHaveCount(0)
	})

	test('a slow search says why and can be cancelled', async ({ authenticatedPage: page }) => {
		// Hold the search past the "still searching" threshold (8 s), twice.
		test.setTimeout(60_000)
		await page.route('**/apps/astrolabe/api/search?**', async (route) => {
			await new Promise((resolve) => setTimeout(resolve, 20_000))
			await route.abort().catch(() => {})
		})
		await page.goto('/apps/astrolabe')
		const input = page.getByRole('textbox', { name: 'Search query' })
		await input.fill('quarterly report')
		await input.press('Control+Enter')

		await expect(page.getByText('Still searching. The embedding service may be starting up.')).toBeVisible({ timeout: 15_000 })
		// A new search supersedes the slow one and starts without the hint.
		await input.fill('annual report')
		await input.press('Control+Enter')
		await expect(page.getByText('Still searching.')).toHaveCount(0, { timeout: 3_000 })
		await expect(page.getByText('Still searching. The embedding service may be starting up.')).toBeVisible({ timeout: 15_000 })
		await page.getByRole('button', { name: 'Cancel' }).click()
		await expect(page.getByText('Search cancelled.')).toBeVisible()
		await expect(page.getByText('Still searching.')).toHaveCount(0)
	})

	// The shape /api/v1/search returns for an ADR-042 image hit (no excerpt, no
	// chunk offsets, metadata.match === 'image') beside a text row. Faked: the
	// e2e stack has no image embedding model.
	const mockImageSearch = async (page: Page, previewStatus: number) => {
		await page.route('**/apps/astrolabe/api/search?**', async (route) => {
			await route.fulfill({
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify({
					success: true,
					algorithm_used: 'hybrid',
					total_documents: 2,
					reranked: true,
					results: [{
						id: 10,
						doc_type: 'file',
						title: 'Hummingbird.jpg',
						score: 0.0167,
						relevance: 0.17,
						relevance_source: 'fusion_ordinal',
						metadata: { match: 'image', path: '/Photos/Hummingbird.jpg', chunk_index: 0, total_chunks: 1 },
						path: '/Photos/Hummingbird.jpg',
						chunk_index: 0,
						total_chunks: 1,
					}, {
						id: 11,
						doc_type: 'file',
						title: 'Birds.md',
						excerpt: 'A hummingbird hovers.',
						score: 0.0164,
						relevance: 0.16,
						relevance_source: 'fusion_ordinal',
						metadata: { path: '/Birds.md', chunk_index: 0, total_chunks: 1 },
						chunk_index: 0,
						total_chunks: 1,
						chunk_start_offset: 0,
						chunk_end_offset: 21,
					}],
				}),
			})
		})
		// The file ids above do not exist in the stack, so the preview is faked too.
		await page.route('**/core/preview?**', async (route) => {
			if (previewStatus !== 200) {
				await route.fulfill({ status: previewStatus })
				return
			}
			await route.fulfill({
				status: 200,
				contentType: 'image/png',
				// 1x1 transparent PNG
				body: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', 'base64'),
			})
		})
		await page.goto('/apps/astrolabe')
		const input = page.getByRole('textbox', { name: 'Search query' })
		await input.fill('hummingbird')
		await input.press('Control+Enter')
	}

	test('an image hit the viewer cannot render shows the picture and opens the file', async ({ authenticatedPage: page }) => {
		// A server without paged byte reads: the app viewer cannot render the
		// image either (ADR-0001 §2 rule 2), so it opens in Files.
		await withAppConfig(page, { mcpAppTools: { open_document: ['file_id', 'chunk_index'], read_document_bytes: ['file_id'], read_document_text: ['file_id', 'offset', 'window'] } })
		await mockImageSearch(page, 200)

		const row = page.locator('.mcp-result-item').first()
		const preview = row.locator('.mcp-result-preview img')
		await expect(preview).toBeVisible()
		await expect(preview).toHaveAttribute('src', /\/core\/preview\?fileId=10&/)
		await expect(row.locator('.mcp-result-preview')).toHaveAttribute('href', /\/apps\/files\/files\/10\?/)
		await expect(row.locator('.mcp-open-result')).toHaveCount(0)
		// A text row is unchanged: no preview, and the viewer opens it.
		const textRow = page.locator('.mcp-result-item').nth(1)
		await expect(textRow.locator('.mcp-result-preview')).toHaveCount(0)
		await expect(textRow.locator('.mcp-open-result')).toBeVisible()
	})

	test('an image hit whose preview fails drops the thumbnail but keeps the row', async ({ authenticatedPage: page }) => {
		await mockImageSearch(page, 404)

		const row = page.locator('.mcp-result-item').first()
		await expect(row.locator('.mcp-result-title')).toContainText('Hummingbird.jpg')
		await expect(row.locator('.mcp-result-preview')).toHaveCount(0)
	})
})
