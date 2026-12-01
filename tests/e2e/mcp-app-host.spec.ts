/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * MCP App host gating (ADR-0001 rollout step 1): the app-viewer action follows
 * the server's listing, the host advertises only what is wired up, upstream
 * failures read like the chunk viewer's, and a stale `message` advertisement
 * ends in an error rather than a spinner.
 *
 * Server variants the docker-compose stack cannot produce are made with
 * page.route: the page's app-config initial state is rewritten in the HTML,
 * the viewer's tool calls are answered here, and the view itself is a small
 * probe that speaks the MCP Apps handshake and records what the host sent.
 * The view's own buttons are nextcloud-mcp-server work (ADR-043), so nothing
 * here asserts on them.
 */

import { expect, test } from './fixtures.ts'
import { withAppConfig } from './helpers/appConfig.ts'
import { FILE_ID, hostCapabilities, initializedView, OPENED, search, stubSearch, stubViewer } from './helpers/mcpApp.ts'

test.describe('MCP App host gating', () => {
	test('a listed viewer: a file result opens the app viewer', async ({ authenticatedPage: page }) => {
		await withAppConfig(page, { mcpAppTools: { open_document: ['file_id', 'chunk_index'], preview_changes: [] } })
		await stubSearch(page)
		await search(page)

		await expect(page.getByRole('button', { name: 'Open', exact: true })).toHaveAttribute('data-viewer', 'app')
	})

	test('without the viewer tool in the listing, results fall back to the chunk viewer', async ({ authenticatedPage: page }) => {
		await withAppConfig(page, { mcpAppTools: { preview_changes: [] } })
		await stubSearch(page)
		await search(page)

		await expect(page.getByRole('button', { name: 'Open', exact: true })).toHaveAttribute('data-viewer', 'chunk')
	})

	test('with the agent disabled, the host does not advertise message', async ({ authenticatedPage: page }) => {
		await withAppConfig(page, { agentAvailable: false })
		await stubViewer(page, OPENED)
		await page.goto(`/apps/astrolabe?app_file_id=${FILE_ID}`)

		const caps = await hostCapabilities(await initializedView(page))
		expect(caps).not.toHaveProperty('message')
		expect(caps).not.toHaveProperty('updateModelContext')
		expect(caps).not.toHaveProperty('serverResources')
		expect(caps).toHaveProperty('serverTools')
		expect(caps).toHaveProperty('openLinks')
	})

	test('a missing file shows the friendly message, not the upstream text', async ({ authenticatedPage: page }) => {
		const upstream = "Error executing tool open_document: Client error '404 Not Found' for url 'http://internal.example/remote.php/dav'"
		await withAppConfig(page, { agentAvailable: false })
		await stubViewer(page, { content: [{ type: 'text', text: upstream }], isError: true })
		await page.goto(`/apps/astrolabe?app_file_id=${FILE_ID}`)

		const side = page.locator('.mcp-app-side')
		await expect(side).toContainText('This document is no longer in the search index.')
		await expect(side).not.toContainText('internal.example')
	})

	test('with the agent turned off after the page loaded, Ask ends in an error', async ({ authenticatedPage: page }) => {
		// The page loaded while the agent was available, so it advertises
		// message. The e2e stack has no agent, so the real message route now
		// refuses (McpAppController::message).
		await withAppConfig(page, { agentAvailable: true })
		await stubViewer(page, OPENED)
		await page.goto(`/apps/astrolabe?app_file_id=${FILE_ID}`)
		const frame = await initializedView(page)
		expect(await hostCapabilities(frame)).toHaveProperty('message')

		const reply = page.waitForResponse('**/apps/astrolabe/api/v1/mcp-app/message')
		await frame.evaluate(() => (window as unknown as { probe: { send: (m: string, p: unknown) => Promise<unknown> } }).probe
			.send('ui/message', { role: 'user', content: [{ type: 'text', text: 'Summarize this document' }] }))
		expect((await reply).status()).toBe(503)

		const answer = page.locator('.mcp-app-answer')
		await expect(answer.locator('.a.failed')).toContainText('The assistant could not answer')
		await expect(answer.locator('.a.failed')).toContainText('The assistant is not available.')
		await expect(page.locator('.mcp-app-side .loading-icon, .mcp-app-side [class*="loading-icon"]')).toHaveCount(0)
	})
})
