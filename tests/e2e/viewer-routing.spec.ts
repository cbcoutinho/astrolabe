/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Viewer choice and routing (ADR-0001 rollout step 2): one Open action whose
 * viewer is decided in one place (§2), and links already in the wild opening
 * through the same choice with their focus kept (§3).
 *
 * The server variants (viewer listed or not, offsets accepted or not, paged
 * byte reads or not) are made by rewriting the page's listing with
 * withAppConfig; the viewer's tool calls are answered and recorded by
 * stubViewer. These stubs prove Astrolabe's handling only: what the MCP server
 * does with offsets, including matching none, is ADR-043 §5, checked by the
 * ADR-043 §9A pact once it exists.
 */

import type { Page } from '@playwright/test'

import { expect, test } from './fixtures.ts'
import { withAppConfig } from './helpers/appConfig.ts'
import { FILE_ID, initializedView, OPENED, search, stubSearch, stubViewer } from './helpers/mcpApp.ts'

/** A server that lists the viewer, takes offsets, and pages its byte reads. */
const CURRENT_SERVER = {
	open_document: ['file_id', 'chunk_index', 'chunk_start', 'chunk_end'],
	read_document_bytes: ['file_id', 'offset', 'length'],
}
/** A server from before ADR-043 §5: chunk_index only, unpaged reads. */
const PRE_OFFSET_SERVER = {
	open_document: ['file_id', 'chunk_index'],
	read_document_bytes: ['file_id'],
}

const NOTE_HIT = {
	id: 77,
	doc_type: 'note',
	title: 'Meeting notes',
	excerpt: 'A note passage.',
	score: 0.02,
	relevance: 0.8,
	relevance_source: 'fusion_ordinal',
	metadata: {},
	chunk_index: 0,
	chunk_start_offset: 0,
	chunk_end_offset: 15,
}

const IMAGE_HIT = {
	id: 99,
	doc_type: 'file',
	title: 'diagram.png',
	excerpt: '',
	score: 0.02,
	relevance: 0.7,
	relevance_source: 'fusion_ordinal',
	metadata: { path: '/diagram.png', mime_type: 'image/png', match: 'image' },
}

/** Answer the chunk viewer's context request, so it renders a note or text chunk. */
async function stubChunkContext(page: Page): Promise<string[]> {
	const urls: string[] = []
	await page.route('**/apps/astrolabe/api/chunk-context?**', async (route) => {
		urls.push(route.request().url())
		await route.fulfill({
			status: 200,
			contentType: 'application/json',
			// No page_number: the chunk viewer shows the text passage, with no PDF to fetch.
			body: JSON.stringify({ success: true, chunk_text: 'The passage.', before_context: '', after_context: '' }),
		})
	})
	return urls
}

/** The arguments of the host's open_document call, once it has been made. */
async function openDocumentArgs(calls: { name: string, arguments: Record<string, unknown> }[]): Promise<Record<string, unknown>> {
	await expect.poll(() => calls.some((c) => c.name === 'open_document')).toBe(true)
	return calls.find((c) => c.name === 'open_document')!.arguments
}

function legacyLink(extra: Record<string, string> = {}): string {
	const params = new URLSearchParams({
		doc_type: 'file',
		doc_id: String(FILE_ID),
		chunk_start: '120',
		chunk_end: '480',
		title: 'report.pdf',
		path: '/report.pdf',
		...extra,
	})
	return `/apps/astrolabe/?${params}`
}

test.describe('Viewer choice and routing', () => {
	test('a PDF result opens the app viewer', async ({ authenticatedPage: page }) => {
		await withAppConfig(page, { mcpAppTools: CURRENT_SERVER })
		const calls = await stubViewer(page, OPENED)
		await stubSearch(page)
		await search(page)

		await page.locator('.mcp-open-result').click()

		await initializedView(page)
		expect(await openDocumentArgs(calls)).toMatchObject({ file_id: FILE_ID })
		await expect(page.locator('.mcp-modal-overlay')).toHaveCount(0)
	})

	test('a note result opens the chunk viewer on a server without the record viewer', async ({ authenticatedPage: page }) => {
		// Pinned: the stack's server lists the record viewer (record-view.spec.ts).
		await withAppConfig(page, { mcpAppTools: CURRENT_SERVER, mcpRecordTools: {} })
		const calls = await stubViewer(page, OPENED)
		const context = await stubChunkContext(page)
		await stubSearch(page, [NOTE_HIT])
		await search(page)

		await page.locator('.mcp-open-result').click()

		await expect(page.locator('.mcp-modal-overlay')).toBeVisible()
		await expect.poll(() => context.length).toBeGreaterThan(0)
		expect(calls).toEqual([])
	})

	test('an image hit on a paged server opens the app viewer', async ({ authenticatedPage: page }) => {
		await withAppConfig(page, { mcpAppTools: CURRENT_SERVER })
		const calls = await stubViewer(page, { ...OPENED, structuredContent: { ...OPENED.structuredContent, file_id: 99, mime_type: 'image/png' } })
		await stubSearch(page, [IMAGE_HIT])
		await search(page)

		await page.locator('.mcp-open-result').click()

		await initializedView(page)
		// No passage to focus: the image opens whole.
		expect(await openDocumentArgs(calls)).toEqual({ file_id: 99 })
	})

	test('a legacy chunk link opens the app viewer focused on the passage', async ({ authenticatedPage: page }) => {
		await withAppConfig(page, { mcpAppTools: CURRENT_SERVER })
		const calls = await stubViewer(page, { ...OPENED, structuredContent: { ...OPENED.structuredContent, focus_chunk: 2 } })

		await page.goto(legacyLink())

		await initializedView(page)
		expect(await openDocumentArgs(calls)).toEqual({ file_id: FILE_ID, chunk_start: 120, chunk_end: 480 })
		await expect(page.locator('.mcp-app-notice')).toHaveCount(0)
	})

	test('on a server without offsets, a legacy link without chunk_index opens the chunk viewer focused', async ({ authenticatedPage: page }) => {
		await withAppConfig(page, { mcpAppTools: PRE_OFFSET_SERVER })
		const calls = await stubViewer(page, OPENED)
		const context = await stubChunkContext(page)

		await page.goto(legacyLink())

		await expect(page.locator('.mcp-modal-overlay')).toBeVisible()
		await expect.poll(() => context.length).toBeGreaterThan(0)
		// The chunk viewer focuses by the link's own offsets.
		const asked = new URL(context[0]).searchParams
		expect([asked.get('start'), asked.get('end')]).toEqual(['120', '480'])
		expect(calls).toEqual([])
	})

	test('stale offsets open unfocused with a notice', async ({ authenticatedPage: page }) => {
		await withAppConfig(page, { mcpAppTools: CURRENT_SERVER })
		// The server matched no indexed chunk, so it echoes no focus.
		await stubViewer(page, { ...OPENED, structuredContent: { ...OPENED.structuredContent, focus_chunk: null } })

		await page.goto(legacyLink())

		await initializedView(page)
		await expect(page.locator('.mcp-app-notice')).toContainText('could not be found in the current version')
	})
})
