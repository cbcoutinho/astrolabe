/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Stubs for the MCP App viewer specs. Server variants the docker-compose stack
 * cannot produce are made with page.route: search results are answered here,
 * the viewer's tool calls are answered (and recorded) here, and the view
 * itself is a small probe that speaks the MCP Apps handshake and records what
 * the host sent.
 */

import type { Frame, Page, Response } from '@playwright/test'

import { expect } from '@playwright/test'

export const FILE_ID = 4242

/** A PDF hit with a passage, as the search API returns it. */
export const PDF_HIT = {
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
}

/** Answer the search with `results` (one PDF hit by default), so result rows render. */
export async function stubSearch(page: Page, results: Record<string, unknown>[] = [PDF_HIT]): Promise<void> {
	await page.route('**/apps/astrolabe/api/search?**', async (route) => {
		await route.fulfill({
			status: 200,
			contentType: 'application/json',
			body: JSON.stringify({ success: true, algorithm_used: 'hybrid', total_documents: results.length, results }),
		})
	})
}

export async function search(page: Page, rows = 1): Promise<void> {
	await page.goto('/apps/astrolabe')
	const input = page.getByRole('textbox', { name: 'Search query' })
	await input.fill('report')
	await input.press('Control+Enter')
	await expect(page.locator('.mcp-result-item')).toHaveCount(rows)
}

/**
 * A stand-in view: it runs the ui/initialize handshake, keeps the host's
 * result in `window.initResult`, answers the host's requests, and exposes
 * `window.probe.send` so a test can send the view's own requests. Like a real
 * view it applies the host context (the background from the styles, the
 * colour scheme from the theme) at initialize and on every
 * host-context-changed, which it keeps in `window.contextChanges`.
 * `window.loadMarker` is new on every load of the frame.
 */
const PROBE_VIEW = `<!doctype html><html><body><textarea id="probe-note" aria-label="Probe note"></textarea><script>
window.loadMarker = String(Math.random())
window.contextChanges = []
function apply(ctx) {
	const bg = ctx && ctx.styles && ctx.styles.variables && ctx.styles.variables['--color-background-primary']
	if (bg) document.body.style.background = bg
	if (ctx && ctx.theme) {
		document.documentElement.style.colorScheme = ctx.theme
		window.theme = ctx.theme
	}
}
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
	} else if (m.method === 'ui/notifications/host-context-changed') {
		window.contextChanges.push(m.params)
		apply(m.params)
	} else if (m.method !== undefined && m.id !== undefined) {
		parent.postMessage({ jsonrpc: '2.0', id: m.id, result: {} }, '*')
	}
})
window.probe = { send }
send('ui/initialize', { protocolVersion: '2026-01-26', appInfo: { name: 'probe', version: '0' }, appCapabilities: {} }).then((m) => {
	window.initResult = m.result
	apply(m.result && m.result.hostContext)
	parent.postMessage({ jsonrpc: '2.0', method: 'ui/notifications/initialized', params: {} }, '*')
})
</script></body></html>`

/** One tool call the host proxied, as McpAppController received it. */
export interface ToolCall {
	name: string
	arguments: Record<string, unknown>
}

/**
 * Serve the probe as the view, and answer every tool call with `result`.
 * Returns the calls, in order, so a test can assert what the host asked for.
 */
export async function stubViewer(page: Page, result: Record<string, unknown>): Promise<ToolCall[]> {
	const calls: ToolCall[] = []
	await page.route('**/apps/astrolabe/mcp-app/view?**', async (route) => {
		await route.fulfill({ status: 200, contentType: 'text/html', body: PROBE_VIEW })
	})
	await page.route('**/apps/astrolabe/api/v1/mcp-app/tools/call', async (route) => {
		calls.push(route.request().postDataJSON() as ToolCall)
		await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(result) })
	})
	return calls
}

export const OPENED = {
	content: [{ type: 'text', text: 'Opened report.pdf' }],
	structuredContent: { file_id: FILE_ID, title: 'report.pdf', path: '/report.pdf', mime_type: 'application/pdf', chunks: [] },
	isError: false,
}

/** The probe's frame, once the host has answered its ui/initialize. */
export async function initializedView(page: Page): Promise<Frame> {
	let frame: Frame | undefined
	await expect.poll(() => {
		frame = page.frames().find((f) => f.url().includes('/apps/astrolabe/mcp-app/view'))
		return frame !== undefined
	}).toBe(true)
	await expect.poll(() => frame!.evaluate(() => Boolean((window as unknown as { initResult?: unknown }).initResult))).toBe(true)
	return frame!
}

export function hostCapabilities(frame: Frame): Promise<Record<string, unknown>> {
	return frame.evaluate(() => (window as unknown as { initResult: { hostCapabilities: Record<string, unknown> } }).initResult.hostCapabilities)
}

/** Matches the response to a view's tools/call for one tool. A body that is not JSON is not a match. */
export function toolCall(name: string): (r: Response) => boolean {
	return (r) => {
		if (!r.url().includes('/api/v1/mcp-app/tools/call')) {
			return false
		}
		try {
			return (r.request().postDataJSON() as { name?: string } | null)?.name === name
		} catch {
			return false
		}
	}
}

/** The embedded view's frame, once it has loaded. */
export async function viewFrame(page: Page): Promise<Frame> {
	let frame: Frame | undefined
	await expect.poll(() => {
		frame = page.frames().find((f) => f.url().includes('/apps/astrolabe/mcp-app/view'))
		return frame !== undefined
	}, { timeout: 15_000 }).toBe(true)
	return frame!
}
