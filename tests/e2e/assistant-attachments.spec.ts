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

/** Set one of Astrolabe's app config values, through the provisioning API. */
async function setAstrolabeConfig(key: string, value: string): Promise<void> {
	const response = await fetch(`${NC}/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/astrolabe/${key}?format=json`, {
		method: 'POST',
		headers: { Authorization: ADMIN_AUTH, 'OCS-APIRequest': 'true', 'Content-Type': 'application/x-www-form-urlencoded' },
		body: new URLSearchParams({ value }).toString(),
	})
	expect(response.ok, `setting astrolabe ${key}`).toBe(true)
}

const AGENT_TASK_TYPES = [
	// The "Chat with AI" entry itself needs the plain chat type.
	'core:text2text:chat',
	'core:text2text:chatwithtools',
	'core:text2text:multimodal-chatwithtools',
	'core:contextagent:interaction',
	'core:contextagent:multimodal-interaction',
]

test.describe('Attachments in the Assistant agent chat', () => {
	let agentTurnedOn = false

	test.beforeAll(async () => {
		test.skip(!(process.env.NEXTCLOUD_VERSION ?? '35').startsWith('35'), 'the multimodal agent type needs Nextcloud 35')
		test.skip(!(await appEnabled('assistant')), 'the Assistant app is not installed in this lane')
		test.skip(!(await appEnabled('astrolabe_e2e_fake_chat')), 'the fake multimodal chat app is not installed in this lane')
		await setAstrolabeConfig('agent_multimodal_chat_available', '1')
		await setAstrolabeConfig('agent_enabled', '1')
		agentTurnedOn = true
	})

	test.afterAll(async () => {
		if (agentTurnedOn) {
			await setAstrolabeConfig('agent_enabled', '0')
		}
	})

	test('an attached PNG reaches the model through the agent', async ({ authenticatedPage: page }) => {
		test.setTimeout(240_000)
		// The agent loop lists the user's MCP tools, which needs the connection.
		await completeAuthorization(page)

		// The Assistant offers the attach button only when all these task types
		// are available. Check them first, so a failure names the missing one.
		// Core caches the list for 60 s, which covers the toggle change above.
		await expect.poll(async () => {
			const response = await page.request.get('/ocs/v2.php/taskprocessing/tasktypes?format=json', {
				headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
			})
			const body = await response.json() as { ocs?: { data?: { types?: Record<string, unknown> } } }
			const types = Object.keys(body.ocs?.data?.types ?? {})
			return AGENT_TASK_TYPES.filter((id) => !types.includes(id))
		}, { message: 'agent task types still missing', timeout: 90_000, intervals: [5_000] }).toEqual([])

		await page.goto('/apps/assistant/')
		const chatEntry = page.getByText('Chat with AI', { exact: true }).first()
		await expect(chatEntry, 'the Assistant offers its chat').toBeVisible({ timeout: 60_000 })
		await chatEntry.click()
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
