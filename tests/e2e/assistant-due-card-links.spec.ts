/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * An agent answer listing due Deck cards links every card on its own line,
 * and each link opens that card (Deck card #895).
 *
 * The lane's fake chat model (tests/e2e/fake-multimodal-chat) calls
 * deck_get_cards_by_due_date for "List due cards." and answers with one line
 * per returned row: its title and its [[L<n>]] marker, which Astrolabe
 * replaces with the row's own link. Two of the seeded cards share a title, so
 * the spec also shows they get two different links.
 *
 * MCP servers before the release whose due-date rows carry doc_type give the
 * rows no link_ref; the fake model then says so and the spec is skipped.
 */

import { expect, snap, test } from './fixtures.ts'
import { openAgentChat, useAgentChat } from './helpers/assistant.ts'
import { completeAuthorization } from './helpers/authorize.ts'

const NC = 'http://localhost:8080'
const DECK = `${NC}/index.php/apps/deck/api/v1.0`
const HEADERS = {
	Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64'),
	'OCS-APIRequest': 'true',
	'Content-Type': 'application/json',
	Accept: 'application/json',
}

// Invented titles no other spec seeds.
const TITLES = ['Repaint the quillwort shed', 'Repaint the quillwort shed', 'Count the lantern stock']

async function deck<T>(path: string, method: string, body?: unknown): Promise<T> {
	const response = await fetch(`${DECK}${path}`, { method, headers: HEADERS, body: body === undefined ? undefined : JSON.stringify(body) })
	if (!response.ok) {
		throw new Error(`Deck ${method} ${path}: ${response.status} ${await response.text()}`)
	}
	return await response.json() as T
}

test.describe('Due cards linked inline in the Assistant agent chat', () => {
	useAgentChat('the agent in the Assistant chat needs Nextcloud 35')

	let boardId: number
	const cardIds: number[] = []

	test.beforeAll(async () => {
		boardId = (await deck<{ id: number }>('/boards', 'POST', { title: 'E2E due links', color: '0082c9' })).id
		const stackId = (await deck<{ id: number }>(`/boards/${boardId}/stacks`, 'POST', { title: 'To do', order: 0 })).id
		const due = new Date(Date.now() + 2 * 24 * 3600 * 1000).toISOString()
		for (const [order, title] of TITLES.entries()) {
			const card = await deck<{ id: number }>(`/boards/${boardId}/stacks/${stackId}/cards`, 'POST', { title, type: 'plain', order, duedate: due })
			cardIds.push(card.id)
		}
	})

	test.afterAll(async () => {
		if (boardId !== undefined) {
			await deck(`/boards/${boardId}`, 'DELETE').catch(() => undefined)
		}
	})

	test('each due card gets its own link on its own line', async ({ authenticatedPage: page }, testInfo) => {
		test.setTimeout(420_000)
		await completeAuthorization(page)
		const chat = await openAgentChat(page)

		const message = chat.getByRole('textbox')
		await expect(message).toBeVisible({ timeout: 60_000 })
		await message.click()
		await message.pressSequentially('What is due soon? List due cards.')
		await chat.locator('.input-area__button-box__button').first().click()

		const answer = page.locator('.message').filter({ hasText: /Fake model: (due cards|no link refs|no attachments)\./ }).last()
		await expect(answer, 'the answer arrives').toBeVisible({ timeout: 240_000 })
		const text = await answer.textContent() ?? ''
		test.skip(text.includes('Fake model: no attachments.'), 'the agent was not offered deck_get_cards_by_due_date in this lane')
		test.skip(
			text.includes('Fake model: no link refs.'),
			"the lane's MCP server returns due-date rows without doc_type, so they get no link_ref",
		)

		for (const id of cardIds) {
			const link = answer.locator(`a[href*="/card/${id}"]`)
			await expect(link, `card ${id} has exactly one link`).toHaveCount(1)
		}
		const same = answer.getByRole('link', { name: TITLES[0], exact: true })
		await expect(same, 'both cards sharing a title are linked').toHaveCount(2)
		const hrefs = await same.evaluateAll((links) => links.map((a) => a.getAttribute('href')))
		expect(new Set(hrefs).size, 'the two same-titled cards link to different cards').toBe(2)
		await answer.scrollIntoViewIfNeeded()
		await snap(page, testInfo, 'assistant-due-cards-linked-inline')

		// Each link opens its own card.
		const href = (await answer.locator(`a[href*="/card/${cardIds[2]}"]`).getAttribute('href'))!
		await page.goto(href)
		await expect(page.getByText(TITLES[2]).first(), 'the link opens that card').toBeVisible({ timeout: 60_000 })
	})
})
