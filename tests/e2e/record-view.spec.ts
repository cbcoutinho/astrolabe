/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The record viewer against the real MCP server (ADR-0001 §2 rule 1, ADR-043 §10).
 *
 * Nothing is stubbed. The server lists open_record (0.237.0+), so a note result
 * opens the record viewer rather than the chunk viewer. The host launches
 * open_record with the passage's offsets; the server answers the note's live
 * text with `focus` on that passage, and the view marks it.
 *
 * The note is one the stack seeds (app-hooks/post-installation), indexed like
 * every note: no tag is needed.
 */

import { expect, test } from './fixtures.ts'
import { completeAuthorization } from './helpers/authorize.ts'
import { searchUntil } from './helpers/indexedFile.ts'
import { waitForIndexing } from './helpers/indexing.ts'
import { toolCall, viewFrame, watchChunkViewer } from './helpers/mcpApp.ts'

const NOTE_TITLE = 'Kubernetes Cluster Architecture'
// From that note's Networking section, so the passage is the note's own.
const QUERY = 'Cilium CNI eBPF datapath pod networking'

test.describe('The record viewer on the real MCP server', () => {
	test('a note result opens the record viewer, which marks the passage', async ({ authenticatedPage: page }) => {
		test.setTimeout(360_000)
		await completeAuthorization(page)
		await waitForIndexing()
		const hit = await searchUntil(page, QUERY, (r) => r.doc_type === 'note' && r.title === NOTE_TITLE)

		const chunkContext = watchChunkViewer(page)
		await page.goto('/apps/astrolabe')
		const input = page.getByRole('textbox', { name: 'Search query' })
		await input.fill(QUERY)
		await input.press('Control+Enter')
		const row = page.locator('.mcp-result-item.mcp-doc-type-note', { has: page.locator('.mcp-result-title', { hasText: NOTE_TITLE }) }).first()
		await expect(row.locator('.mcp-open-result')).toHaveAttribute('data-viewer', 'record')

		const [opened] = await Promise.all([
			page.waitForResponse(toolCall('open_record')),
			row.locator('.mcp-open-result').click(),
		])

		expect(opened.status()).toBe(200)
		expect(opened.request().postDataJSON()).toMatchObject({
			uri: 'ui://nextcloud-mcp/record-viewer.html',
			arguments: { doc_type: 'note', doc_id: Number(hit.id), chunk_start: hit.chunk_start_offset, chunk_end: hit.chunk_end_offset },
		})
		const record = (await opened.json()).structuredContent
		expect(record).toMatchObject({ doc_type: 'note', doc_id: Number(hit.id), text: expect.stringContaining('Cilium') })
		// The note is unchanged since it was indexed, so its offsets still match.
		expect(record.focus).toEqual({ start: expect.any(Number), end: expect.any(Number) })

		const frame = await viewFrame(page)
		expect(decodeURIComponent(frame.url())).toContain('record-viewer.html')
		await expect(frame.locator('pre#text')).toContainText('Cilium')
		await expect(frame.locator('pre#text mark')).toHaveCount(1)
		await expect(page.locator('.mcp-app-notice')).toHaveCount(0)
		expect(chunkContext).toEqual([])
	})
})
