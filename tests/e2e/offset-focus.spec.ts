/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Focus by offset against the real MCP server (ADR-0001 §3, ADR-043 §5).
 *
 * viewer-routing.spec.ts proves Astrolabe's handling with the server stubbed.
 * This spec checks the server's half with nothing stubbed: open_document takes
 * a passage's chunk_start/chunk_end and echoes the chunk it resolved as
 * structuredContent.focus_chunk, or null when the offsets match no chunk. The
 * view then reads the PDF in pages (read_document_bytes with offset, 0.233.0+)
 * through Astrolabe's tool proxy.
 *
 * Files are indexed only when they carry the server's `vector-index` system
 * tag, so the spec uploads a small text PDF, tags it, and waits for it to show
 * up in search.
 */

import type { Page } from '@playwright/test'

import { expect, test } from './fixtures.ts'
import { completeAuthorization } from './helpers/authorize.ts'
import { deleteFile, indexedPassage, uploadIndexedFile } from './helpers/indexedFile.ts'

const PDF_NAME = 'astrolabe-e2e-offset-focus.pdf'
// Words no seeded note uses, so the hit can only be this file.
const PHRASE = 'Quillworth barometric lattice calibration'

/** A one-page PDF with a real text layer, so the server extracts and indexes it. */
function textPdf(text: string): Buffer {
	const stream = `BT /F1 12 Tf 40 700 Td (${text}) Tj ET`
	const objects = [
		'<</Type/Catalog/Pages 2 0 R>>',
		'<</Type/Pages/Kids[3 0 R]/Count 1>>',
		'<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]/Resources<</Font<</F1 4 0 R>>>>/Contents 5 0 R>>',
		'<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>',
		`<</Length ${stream.length}>>stream\n${stream}\nendstream`,
	]
	let out = '%PDF-1.4\n'
	const offsets: number[] = []
	objects.forEach((body, i) => {
		offsets.push(out.length)
		out += `${i + 1} 0 obj${body}endobj\n`
	})
	const xref = out.length
	out += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`
	out += offsets.map((o) => `${String(o).padStart(10, '0')} 00000 n \n`).join('')
	out += `trailer<</Size ${objects.length + 1}/Root 1 0 R>>\nstartxref\n${xref}\n%%EOF\n`
	return Buffer.from(out, 'latin1')
}

/** Open the legacy passage link and return open_document's real structuredContent. */
async function openLink(page: Page, fileId: number, start: number, end: number): Promise<Record<string, unknown>> {
	const opened = page.waitForResponse((r) => r.url().includes('/api/v1/mcp-app/tools/call')
		&& (r.request().postData() ?? '').includes('"open_document"'))
	const params = new URLSearchParams({
		doc_type: 'file',
		doc_id: String(fileId),
		chunk_start: String(start),
		chunk_end: String(end),
		title: PDF_NAME,
		path: `/${PDF_NAME}`,
	})
	await page.goto(`/apps/astrolabe/?${params}`)
	const res = await opened
	expect(JSON.parse(res.request().postData()!).arguments).toMatchObject({ file_id: fileId, chunk_start: start, chunk_end: end })
	const body = await res.json()
	return body.structuredContent ?? body.result?.structuredContent ?? {}
}

test.describe('Focus by offset on the real MCP server', () => {
	let fileId: number

	test.beforeAll(async () => {
		fileId = await uploadIndexedFile(PDF_NAME, textPdf(`${PHRASE}. ${PHRASE} keeps its readings stable.`), 'application/pdf')
	})

	test.afterAll(async () => {
		await deleteFile(PDF_NAME)
	})

	test('a passage link resolves its offsets; offsets matching no chunk show the notice', async ({ authenticatedPage: page }) => {
		test.setTimeout(360_000)
		await completeAuthorization(page)
		const hit = await indexedPassage(page, fileId, PHRASE)

		// The view fetches the PDF itself, through the host's tool proxy.
		const bytes = page.waitForResponse((r) => r.url().includes('/api/v1/mcp-app/tools/call')
			&& (r.request().postDataJSON() as { name?: string } | null)?.name === 'read_document_bytes')
		const focused = await openLink(page, fileId, hit.chunk_start_offset, hit.chunk_end_offset)
		// Resolved to the very chunk the search hit came from, not just any chunk.
		expect(focused.focus_chunk).toBe(hit.chunk_index)
		await expect(page.locator('iframe').first()).toBeVisible()

		// A paged read (ADR-043 §5) answers with its window of the file, not the
		// whole file: the proxy passes the paged result through unchanged.
		const read = await bytes
		expect(read.status()).toBe(200)
		const firstPage = (await read.json()).structuredContent ?? {}
		expect(firstPage).toMatchObject({ offset: 0, length: expect.any(Number), size: expect.any(Number), etag: expect.any(String) })
		expect(firstPage.length).toBeLessThanOrEqual(firstPage.size)
		await expect(page.locator('.mcp-app-notice')).toHaveCount(0)

		// One past the passage's end: ADR-043 §5 resolves offsets only on an exact
		// match with a stored chunk, so nothing matches and focus_chunk is null.
		const stale = await openLink(page, fileId, hit.chunk_start_offset, hit.chunk_end_offset + 1)
		expect(stale.focus_chunk).toBeNull()
		await expect(page.locator('.mcp-app-notice')).toContainText('could not be found in the current version')
	})
})
