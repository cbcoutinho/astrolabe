/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * File attachments in the Assistant's agent chat (Nextcloud 35 only).
 *
 * The Nextcloud 35 lane installs the Assistant and the test-only app under
 * tests/e2e/fake-multimodal-chat (app-hooks/post-installation/22-…). That app's
 * fake multimodal chat model answers with the name and MIME type of every file
 * it was given, so the answer proves the whole path: the Assistant sends the
 * attachment to Astrolabe's multimodal agent, which checks it in the user's
 * folder and forwards it to the model.
 *
 * The lane keeps Astrolabe's agent toggle off for the other specs, so this
 * spec turns it on for its own test and off again afterwards.
 */

import { expect, test } from './fixtures.ts'
import { openAgentChat, useAgentChat } from './helpers/assistant.ts'

// Invented test file: a 64×64 PNG, one red square on white.
const PNG_NAME = 'Harbour lighthouse sketch.png'
const PNG = Buffer.from(
	'iVBORw0KGgoAAAANSUhEUgAAAEAAAABACAIAAAAlC+aJAAAAVElEQVR42u3ZwQ0AMAgDsey/NJ0CRJGjW8DvpD5fAAAAAAAAAAAAAADmAElvAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD7AB4aAAAAAAAAAAAAgCuAB4I52koXpcXRAAAAAElFTkSuQmCC',
	'base64',
)

test.describe('Attachments in the Assistant agent chat', () => {
	useAgentChat('the multimodal agent type needs Nextcloud 35')

	test('an attached PNG reaches the model through the agent', async ({ authenticatedPage: page }) => {
		test.setTimeout(240_000)
		const inputArea = await openAgentChat(page)
		// The attach control exists only when the Assistant sees the multimodal agent type.
		await expect(inputArea.locator('.input-area__attach')).toBeVisible({ timeout: 60_000 })

		const uploaded = page.waitForResponse((r) => r.request().method() === 'POST' && /\/apps\/assistant\/.*input/i.test(r.url()))
		await inputArea.locator('input[type="file"]').setInputFiles({ name: PNG_NAME, mimeType: 'image/png', buffer: PNG })
		expect((await uploaded).ok(), 'the Assistant stored the attachment').toBe(true)

		const message = inputArea.getByRole('textbox')
		await message.click()
		await message.pressSequentially('What does the attached picture show?')
		await inputArea.locator('.input-area__button-box__button').first().click()

		// The fake model names every file it received, with its MIME type.
		const answer = page.getByText(/Fake model saw: .*Harbour lighthouse sketch\.png \(image\/png\)/)
		await expect(answer.first()).toBeVisible({ timeout: 180_000 })
	})
})
