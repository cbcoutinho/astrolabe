/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The agent's tool steps in the Assistant chat while it works (Nextcloud 35).
 *
 * The lane's fake chat model (tests/e2e/fake-multimodal-chat) asks for one
 * offered read tool on the first call of a turn, after waiting 3 s, and answers
 * on the call that carries the tool's result, after waiting 5 s. The first
 * wait matters: Nextcloud stores intermediate output at most once every 2 s
 * after the task row's last update, so a step reported right after the task
 * starts would never reach a client that polls. Astrolabe's options-aware
 * provider reports the tool's label as intermediate output when the call
 * starts and returns, and the Assistant shows each streamed source as a chip
 * under the pending message. So the chip appears first, then the answer.
 *
 * Like assistant-attachments.spec.ts, the spec turns the agent toggle on for
 * its own test and off again afterwards (helpers/assistant.ts).
 */

import { expect, snap, test } from './fixtures.ts'
import { openAgentChat, useAgentChat } from './helpers/assistant.ts'

test.describe('Tool steps in the Assistant agent chat', () => {
	useAgentChat('intermediate output from the agent needs Nextcloud 35')

	test('the tool step shows while the answer is pending', async ({ authenticatedPage: page }, testInfo) => {
		test.setTimeout(240_000)
		const inputArea = await openAgentChat(page)
		const message = inputArea.getByRole('textbox')
		await expect(message).toBeVisible({ timeout: 60_000 })
		await message.click()
		await message.pressSequentially('Which notes do I have about the harbour?')

		// Look for the answer only in the chat messages: the chat's generated
		// title (header and sidebar) can carry the same text.
		const answer = page.locator('.message').getByText(/Fake model: no attachments\./)
		await inputArea.locator('.input-area__button-box__button').first().click()

		// While the agent works, the Assistant shows each streamed source as a chip.
		const step = page.locator('.message__streamed-sources').filter({ hasText: /\S/ }).first()
		await expect(step, 'a tool step is shown while the answer is pending').toBeVisible({ timeout: 180_000 })
		await expect(answer, 'the answer is not there yet').toHaveCount(0)
		const label = (await step.innerText()).trim()
		expect(label, 'the step names a tool, not the question').not.toContain('harbour')
		await step.scrollIntoViewIfNeeded()
		await snap(page, testInfo, 'assistant-tool-step')

		await expect(answer.first(), 'the answer arrives').toBeVisible({ timeout: 120_000 })
	})
})
