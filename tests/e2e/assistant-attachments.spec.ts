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
 */

import { expect, test } from './fixtures.ts'
import { completeAuthorization } from './helpers/authorize.ts'

const NC = 'http://localhost:8080'
const ADMIN_AUTH = 'Basic ' + Buffer.from('admin:admin').toString('base64')

// Invented test file: a 64×64 PNG, one red square on white.
const PNG_NAME = 'Harbour lighthouse sketch.png'
const PNG = Buffer.from(
	'iVBORw0KGgoAAAANSUhEUgAAAEAAAABACAIAAAAlC+aJAAAAVElEQVR42u3ZwQ0AMAgDsey/NJ0CRJGjW8DvpD5fAAAAAAAAAAAAAADmAElvAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD7AB4aAAAAAAAAAAAAgCuAB4I52koXpcXRAAAAAElFTkSuQmCC',
	'base64',
)

/** Whether an app is enabled, through the provisioning API. */
async function appEnabled(appId: string): Promise<boolean> {
	const response = await fetch(`${NC}/ocs/v2.php/cloud/apps?filter=enabled&format=json`, {
		headers: { Authorization: ADMIN_AUTH, 'OCS-APIRequest': 'true' },
	})
	if (!response.ok) {
		return false
	}
	const body = await response.json() as { ocs?: { data?: { apps?: string[] } } }
	return (body.ocs?.data?.apps ?? []).includes(appId)
}

test.describe('Attachments in the Assistant agent chat', () => {
	test.beforeAll(async () => {
		test.skip(!(process.env.NEXTCLOUD_VERSION ?? '35').startsWith('35'), 'the multimodal agent type needs Nextcloud 35')
		test.skip(!(await appEnabled('assistant')), 'the Assistant app is not installed in this lane')
		test.skip(!(await appEnabled('astrolabe_e2e_fake_chat')), 'the fake multimodal chat app is not installed in this lane')
	})

	test('an attached PNG reaches the model through the agent', async ({ authenticatedPage: page }) => {
		test.setTimeout(240_000)
		// The agent loop lists the user's MCP tools, which needs the connection.
		await completeAuthorization(page)

		await page.goto('/apps/assistant/')
		const chatEntry = page.getByText('Chat with AI', { exact: true }).first()
		if (await chatEntry.isVisible().catch(() => false)) {
			await chatEntry.click()
		}
		const newConversation = page.getByRole('button', { name: 'New conversation' }).first()
		if (await newConversation.isVisible().catch(() => false)) {
			await newConversation.click()
		}

		// The attach control exists only when the Assistant sees the multimodal agent type.
		const inputArea = page.locator('.input-area')
		await expect(inputArea.locator('.input-area__attach')).toBeVisible({ timeout: 60_000 })

		const uploaded = page.waitForResponse((r) => r.request().method() === 'POST' && /\/apps\/assistant\/.*input/i.test(r.url()))
		await inputArea.locator('input[type="file"]').setInputFiles({ name: PNG_NAME, mimeType: 'image/png', buffer: PNG })
		expect((await uploaded).ok(), 'the Assistant stored the attachment').toBe(true)

		const message = inputArea.locator('[contenteditable="true"]').first()
		await message.click()
		await message.pressSequentially('What does the attached picture show?')
		await inputArea.locator('.input-area__button-box__button').first().click()

		// The fake model names every file it received, with its MIME type.
		const answer = page.getByText(/Fake model saw: .*Harbour lighthouse sketch\.png \(image\/png\)/)
		await expect(answer.first()).toBeVisible({ timeout: 180_000 })
	})
})
