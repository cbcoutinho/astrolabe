/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The Sources list of an agent answer in the Assistant's chat shows no link
 * preview box with the raw Astrolabe address (Nextcloud 35).
 *
 * Astrolabe's reference provider claims its own citation links (doc_type /
 * doc_id) and resolves them to null, so core neither renders a box for them
 * nor falls back to its OpenGraph provider, which showed the raw address.
 *
 * The lane's fake chat model (tests/e2e/fake-multimodal-chat) calls
 * nc_semantic_search with the words after "Search for:", so the answer cites
 * the file this spec indexes. Like the other agent specs, it turns the agent
 * toggle on for its own test and off again afterwards (helpers/assistant.ts).
 */

import { expect, snap, test } from './fixtures.ts'
import { openAgentChat, useAgentChat } from './helpers/assistant.ts'
import { completeAuthorization } from './helpers/authorize.ts'
import { deleteFile, indexedPassage, uploadIndexedFile } from './helpers/indexedFile.ts'

const TXT_NAME = 'astrolabe-e2e-sources-preview.txt'
// Words no seeded note uses, so the citation can only be this file.
const PHRASE = 'Quillwort harbour lantern inventory'
const TEXT = `${PHRASE}.\n\nThe ${PHRASE} is counted every spring and kept in the shed.\n`

/** What a raw Astrolabe citation address looks like as visible text. */
const RAW_CITATION = /\/apps\/astrolabe\/?\?[^\s]*doc_type=/

/** The reference core resolves for a link, as the signed-in user. */
async function resolveReference(page: import('@playwright/test').Page, url: string): Promise<{ status: number, found: boolean, reference: unknown }> {
	const response = await page.request.get(`/ocs/v2.php/references/resolve?${new URLSearchParams({ reference: url, format: 'json' })}`, {
		headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
	})
	const body = await response.json() as { ocs?: { data?: { references?: Record<string, unknown> } } }
	const references = body.ocs?.data?.references ?? {}
	return { status: response.status(), found: url in references, reference: references[url] }
}

test.describe('Sources links in the Assistant agent chat', () => {
	useAgentChat('the agent in the Assistant chat needs Nextcloud 35')

	let fileId: number

	test.beforeAll(async () => {
		fileId = await uploadIndexedFile(TXT_NAME, Buffer.from(TEXT, 'utf8'), 'text/plain')
	})

	test.afterAll(async () => {
		await deleteFile(TXT_NAME)
	})

	test('a cited document gets no preview box with its raw address', async ({ authenticatedPage: page }, testInfo) => {
		test.setTimeout(420_000)
		await completeAuthorization(page)
		await indexedPassage(page, fileId, PHRASE)
		const chat = await openAgentChat(page)

		const message = chat.getByRole('textbox')
		await expect(message).toBeVisible({ timeout: 60_000 })
		await message.click()
		await message.pressSequentially(`Where is the inventory kept? Search for: ${PHRASE}.`)
		// The reference list resolves the answer's first link once it renders.
		const resolving = page.waitForResponse((r) => r.url().includes('/references/resolve'), { timeout: 300_000 }).catch(() => null)
		await chat.locator('.input-area__button-box__button').first().click()

		// Only the chat messages: the generated title can carry the same text.
		const answer = page.locator('.message').filter({ hasText: /Fake model: no attachments\./ }).last()
		await expect(answer, 'the answer arrives').toBeVisible({ timeout: 240_000 })

		const sources = answer.locator('a[href*="doc_type="]')
		await expect(sources.first(), 'the answer cites the indexed file').toBeVisible({ timeout: 30_000 })
		await expect(answer.locator('a[href*="doc_type="]', { hasText: TXT_NAME }).first(), 'the Sources link keeps its label').toBeVisible()
		const href = (await sources.first().getAttribute('href'))!
		expect(href).toMatch(RAW_CITATION)

		// Let the reference list's lookup finish before asserting there is
		// no box (it would render right after the response).
		await resolving
		await expect(answer.getByText(RAW_CITATION), 'no element shows the raw citation address').toHaveCount(0)
		await answer.scrollIntoViewIfNeeded()
		await snap(page, testInfo, 'assistant-sources-no-raw-preview')

		// Core's resolve endpoint, as the signed-in user: the citation link,
		// and an invented one on the same page with a forged title, both
		// resolve to null (no box, no OpenGraph fallback).
		const invented = `${href.split('?')[0]}?doc_type=note&doc_id=7&title=${encodeURIComponent('Forged title')}&chunk_index=2`
		for (const url of [href, invented]) {
			const resolved = await resolveReference(page, url)
			expect(resolved.status, `resolving ${url}`).toBe(200)
			expect(resolved.found, `the response names ${url}`).toBe(true)
			expect(resolved.reference, `${url} resolves to no reference`).toBeNull()
		}
	})
})
