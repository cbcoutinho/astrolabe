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

declare const OC: { requestToken: string }

const NC = 'http://localhost:8080'
const ADMIN_AUTH = 'Basic ' + Buffer.from('admin:admin').toString('base64')
const PDF_NAME = 'astrolabe-e2e-offset-focus.pdf'
const INDEX_TAG = 'vector-index'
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

async function dav(path: string, init: RequestInit): Promise<Response> {
	return fetch(`${NC}/remote.php/dav${path}`, { ...init, headers: { Authorization: ADMIN_AUTH, ...init.headers } })
}

/**
 * The id of the `vector-index` tag, created if the instance has none yet. The
 * server matches the tag by name only (VECTOR_SYNC_TAG); visibility doesn't
 * matter to it, and a visible tag is what a user would apply in Files.
 */
async function indexTagId(): Promise<string> {
	const created = await dav('/systemtags/', {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify({ name: INDEX_TAG, userVisible: true, userAssignable: true }),
	})
	if (created.status === 201) {
		return created.headers.get('Content-Location')!.split('/').pop()!
	}
	expect(created.status, 'the tag exists already').toBe(409)
	const list = await dav('/systemtags/', {
		method: 'PROPFIND',
		headers: { Depth: '1', 'Content-Type': 'application/xml' },
		body: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:id/><oc:display-name/></d:prop></d:propfind>',
	})
	const xml = await list.text()
	const match = [...xml.matchAll(/<oc:id>(\d+)<\/oc:id>\s*<oc:display-name>([^<]*)<\/oc:display-name>/g)]
		.find((m) => m[2] === INDEX_TAG)
	expect(match, 'the existing tag is listed').toBeTruthy()
	return match![1]
}

/** Upload the PDF, tag it for indexing, and return its file id. */
async function uploadTaggedPdf(): Promise<number> {
	const put = await dav(`/files/admin/${PDF_NAME}`, {
		method: 'PUT',
		headers: { 'Content-Type': 'application/pdf' },
		body: new Uint8Array(textPdf(`${PHRASE}. ${PHRASE} keeps its readings stable.`)),
	})
	expect([201, 204]).toContain(put.status)
	const fileId = Number(put.headers.get('OC-FileId')?.replace(/^0*/, '').replace(/oc.*$/, ''))
	expect(fileId).toBeGreaterThan(0)
	const tag = await dav(`/systemtags-relations/files/${fileId}/${await indexTagId()}`, { method: 'PUT' })
	expect([201, 409]).toContain(tag.status)
	return fileId
}

interface Hit { id: number | string, doc_type: string, chunk_index: number, chunk_start_offset: number, chunk_end_offset: number }

/** Search until the server has indexed the PDF, and return its first passage. */
async function indexedPassage(page: Page, fileId: number): Promise<Hit> {
	let hit: Hit | undefined
	await expect.poll(async () => {
		const results: Hit[] = await page.evaluate(async (query) => {
			const res = await fetch(`/apps/astrolabe/api/search?${new URLSearchParams({ query, algorithm: 'hybrid', limit: '20' })}`, {
				headers: { requesttoken: OC.requestToken },
			})
			return res.ok ? (await res.json()).results ?? [] : []
		}, PHRASE)
		hit = results.find((r) => r.doc_type === 'file' && Number(r.id) === fileId)
		return hit !== undefined
	}, { timeout: 240_000, intervals: [5_000] }).toBe(true)
	return hit!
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
		fileId = await uploadTaggedPdf()
	})

	test.afterAll(async () => {
		await dav(`/files/admin/${PDF_NAME}`, { method: 'DELETE' })
	})

	test('a passage link resolves its offsets; offsets matching no chunk show the notice', async ({ authenticatedPage: page }) => {
		test.setTimeout(360_000)
		await completeAuthorization(page)
		const hit = await indexedPassage(page, fileId)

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
