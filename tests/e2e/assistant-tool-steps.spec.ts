/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The agent's tool steps in the Assistant chat while it works (Nextcloud 35).
 *
 * The lane's fake chat model (tests/e2e/fake-multimodal-chat) asks for one
 * offered read tool on the first call of a turn and answers on the call that
 * carries the tool's result, after waiting 5 s. Astrolabe's options-aware
 * provider reports the tool's label as intermediate output when the call
 * starts and returns, and the Assistant shows each streamed source as a chip
 * under the pending message. So the chip appears first, then the answer.
 *
 * Like assistant-attachments.spec.ts, the spec turns the agent toggle on for
 * its own test and off again afterwards.
 */

import { expect, snap, test } from './fixtures.ts'
import { completeAuthorization } from './helpers/authorize.ts'

const NC = 'http://localhost:8080'
const ADMIN_AUTH = 'Basic ' + Buffer.from('admin:admin').toString('base64')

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

test.describe('Tool steps in the Assistant agent chat', () => {
	let agentTurnedOn = false

	test.beforeAll(async () => {
		test.skip(!(process.env.NEXTCLOUD_VERSION ?? '35').startsWith('35'), 'intermediate output from the agent needs Nextcloud 35')
		test.skip(!(await appEnabled('assistant')), 'the Assistant app is not installed in this lane')
		test.skip(!(await appEnabled('astrolabe_e2e_fake_chat')), 'the fake chat app is not installed in this lane')
		await setAstrolabeConfig('agent_multimodal_chat_available', '1')
		await setAstrolabeConfig('agent_enabled', '1')
		agentTurnedOn = true
	})

	test.afterAll(async () => {
		if (agentTurnedOn) {
			await setAstrolabeConfig('agent_enabled', '0')
		}
	})

	test('the tool step shows while the answer is pending', async ({ authenticatedPage: page }, testInfo) => {
		test.setTimeout(240_000)
		// The agent loop lists the user's MCP tools, which needs the connection.
		await completeAuthorization(page)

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

		const inputArea = page.locator('.input-area')
		const message = inputArea.getByRole('textbox')
		await expect(message).toBeVisible({ timeout: 60_000 })
		await message.click()
		await message.pressSequentially('Which notes do I have about the harbour?')
		await inputArea.locator('.input-area__button-box__button').first().click()

		const answer = page.getByText(/Fake model: no attachments\./)
		// While the agent works, the Assistant shows each streamed source as a chip.
		const step = page.locator('.message__streamed-sources').filter({ hasText: /\S/ }).first()
		await expect(step, 'a tool step is shown while the answer is pending').toBeVisible({ timeout: 180_000 })
		await expect(answer, 'the answer is not there yet').toHaveCount(0)
		const label = (await step.innerText()).trim()
		expect(label, 'the step names a tool, not the question').not.toContain('harbour')
		await step.scrollIntoViewIfNeeded()
		await snap(page, testInfo, 'assistant-tool-step')

		await expect(answer.first()).toBeVisible({ timeout: 120_000 })
	})
})
