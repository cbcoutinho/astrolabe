/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Text mode against the real MCP server (ADR-0001 §2 rule 8, ADR-043 §5).
 *
 * viewer-routing.spec.ts proves the routing with the listing stubbed. Here
 * nothing is stubbed: the server lists read_document_text (0.235.0+), so a
 * plain-text search result opens the app viewer rather than the chunk viewer.
 * open_document answers with mode "text", and the view reads the file in pages
 * of text through Astrolabe's tool proxy, then marks the passage it was opened on.
 */

import type { Frame, Response } from '@playwright/test'

import { expect, test } from './fixtures.ts'
import { completeAuthorization } from './helpers/authorize.ts'
import { deleteFile, indexedPassage, uploadIndexedFile } from './helpers/indexedFile.ts'

const TXT_NAME = 'astrolabe-e2e-text-mode.txt'
// Words no seeded note uses, so the hit can only be this file.
const PHRASE = 'Vellichor tidewater ledger reconciliation'
const TEXT = `${PHRASE}.\n\nThe ${PHRASE} runs every quarter and keeps its totals stable.\n`

/** Matches the response to the view's tools/call for one tool. A body that is not JSON is not a match. */
function toolCall(name: string): (r: Response) => boolean {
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

test.describe('Text mode on the real MCP server', () => {
	let fileId: number

	test.beforeAll(async () => {
		fileId = await uploadIndexedFile(TXT_NAME, Buffer.from(TEXT, 'utf8'), 'text/plain')
	})

	test.afterAll(async () => {
		await deleteFile(TXT_NAME)
	})

	test('a text file result opens the app viewer, which reads and marks the passage', async ({ authenticatedPage: page }) => {
		test.setTimeout(360_000)
		await completeAuthorization(page)
		const hit = await indexedPassage(page, fileId, PHRASE)

		// The chunk viewer fetches its passage from chunk-context; the app viewer never does.
		const chunkContext: string[] = []
		page.on('request', (r) => {
			if (r.url().includes('/api/chunk-context')) {
				chunkContext.push(r.url())
			}
		})
		await page.goto('/apps/astrolabe')
		const input = page.getByRole('textbox', { name: 'Search query' })
		await input.fill(PHRASE)
		await input.press('Control+Enter')
		const row = page.locator('.mcp-result-item', { has: page.locator('.mcp-result-title', { hasText: TXT_NAME }) })
		await expect(row).toHaveCount(1)

		// Both responses are awaited together, so neither is left pending if the other fails.
		const [opened, text] = await Promise.all([
			page.waitForResponse(toolCall('open_document')),
			page.waitForResponse(toolCall('read_document_text')),
			row.locator('.mcp-open-result').click(),
		])

		const launch = (await opened.json()).structuredContent
		expect(launch).toMatchObject({ file_id: fileId, mode: 'text', focus_chunk: hit.chunk_index })

		expect(text.status()).toBe(200)
		const page0 = (await text.json()).structuredContent
		expect(page0).toMatchObject({ offset: 0, length: expect.any(Number), size: expect.any(Number), etag: expect.any(String), text: expect.any(String) })
		expect(page0.text).toContain(PHRASE)
		// A small file fits in one page of text. The server counts offset, length and
		// size in code points, so this holds for any text, not only ASCII.
		expect(page0.length).toBe(page0.size)

		let frame: Frame | undefined
		await expect.poll(() => {
			frame = page.frames().find((f) => f.url().includes('/apps/astrolabe/mcp-app/view'))
			return frame !== undefined
		}), { timeout: 15_000 }).toBe(true)
		await expect(frame!.locator('pre.text')).toContainText(PHRASE)
		await expect(frame!.locator(`pre.text mark[data-chunk="${hit.chunk_index}"]`)).toHaveCount(1)
		expect(chunkContext).toEqual([])
	})
})
