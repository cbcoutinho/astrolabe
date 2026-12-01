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

import type { Frame, Page } from '@playwright/test'

import { expect, test } from './fixtures.ts'
import { withAppConfig } from './helpers/appConfig.ts'

const FILE_ID = 4242

/** One file hit, so a result row renders. */
async function stubSearch(page: Page): Promise<void> {
	await page.route('**/apps/astrolabe/api/search?**', async (route) => {
		await route.fulfill({
			status: 200,
			contentType: 'application/json',
			body: JSON.stringify({
				success: true,
				algorithm_used: 'hybrid',
				total_documents: 1,
				results: [{
					id: FILE_ID,
					doc_type: 'file',
					title: 'report.pdf',
					excerpt: 'A passage.',
					score: 0.03,
					relevance: 0.9,
					relevance_source: 'fusion_ordinal',
					metadata: { path: '/report.pdf', mime_type: 'application/pdf', chunk_index: 0, total_chunks: 1 },
					chunk_index: 0,
					total_chunks: 1,
					chunk_start_offset: 0,
					chunk_end_offset: 10,
				}],
			}),
		})
	})
}

async function search(page: Page): Promise<void> {
	await page.goto('/apps/astrolabe')
	const input = page.getByRole('textbox', { name: 'Search query' })
	await input.fill('report')
	await input.press('Control+Enter')
	await expect(page.locator('.mcp-result-item')).toHaveCount(1)
}

/**
 * A stand-in view: it runs the ui/initialize handshake, keeps the host's
 * result in `window.initResult`, answers the host's requests, and exposes
 * `window.probe.send` so a test can send the view's own requests.
 */
const PROBE_VIEW = `<!doctype html><html><body><script>
const pending = {}
let next = 0
function send(method, params) {
	const id = ++next
	parent.postMessage({ jsonrpc: '2.0', id, method, params }, '*')
	return new Promise((resolve) => { pending[id] = resolve })
}
window.addEventListener('message', (event) => {
	const m = event.data
	if (!m || m.jsonrpc !== '2.0') return
	if (m.method === undefined && pending[m.id]) {
		pending[m.id](m)
		delete pending[m.id]
	} else if (m.method !== undefined && m.id !== undefined) {
		parent.postMessage({ jsonrpc: '2.0', id: m.id, result: {} }, '*')
	}
})
window.probe = { send }
send('ui/initialize', { protocolVersion: '2026-01-26', appInfo: { name: 'probe', version: '0' }, appCapabilities: {} }).then((m) => {
	window.initResult = m.result
	parent.postMessage({ jsonrpc: '2.0', method: 'ui/notifications/initialized', params: {} }, '*')
})
</script></body></html>`

/** Serve the probe as the view, and answer open_document with `result`. */
async function stubViewer(page: Page, result: Record<string, unknown>): Promise<void> {
	await page.route('**/apps/astrolabe/mcp-app/view?**', async (route) => {
		await route.fulfill({ status: 200, contentType: 'text/html', body: PROBE_VIEW })
	})
	await page.route('**/apps/astrolabe/api/v1/mcp-app/tools/call', async (route) => {
		await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(result) })
	})
}

const OPENED = {
	content: [{ type: 'text', text: 'Opened report.pdf' }],
	structuredContent: { file_id: FILE_ID, title: 'report.pdf', path: '/report.pdf', mime_type: 'application/pdf', chunks: [] },
	isError: false,
}

/** The probe's frame, once the host has answered its ui/initialize. */
async function initializedView(page: Page): Promise<Frame> {
	let frame: Frame | undefined
	await expect.poll(() => {
		frame = page.frames().find((f) => f.url().includes('/apps/astrolabe/mcp-app/view'))
		return frame !== undefined
	}).toBe(true)
	await expect.poll(() => frame!.evaluate(() => Boolean((window as unknown as { initResult?: unknown }).initResult))).toBe(true)
	return frame!
}

async function hostCapabilities(frame: Frame): Promise<Record<string, unknown>> {
	return frame.evaluate(() => (window as unknown as { initResult: { hostCapabilities: Record<string, unknown> } }).initResult.hostCapabilities)
}

test.describe('MCP App host gating', () => {
	test('a listed viewer offers Open in App', async ({ authenticatedPage: page }) => {
		await withAppConfig(page, { mcpAppTools: ['open_document', 'preview_changes'] })
		await stubSearch(page)
		await search(page)

		await expect(page.getByRole('button', { name: 'Open in App' })).toBeVisible()
		await expect(page.getByRole('button', { name: 'Show Chunk' })).toBeVisible()
	})

	test('without the viewer tool in the listing, only Show Chunk remains', async ({ authenticatedPage: page }) => {
		await withAppConfig(page, { mcpAppTools: ['preview_changes'] })
		await stubSearch(page)
		await search(page)

		await expect(page.getByRole('button', { name: 'Show Chunk' })).toBeVisible()
		await expect(page.getByRole('button', { name: 'Open in App' })).toHaveCount(0)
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
