/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Shared setup for the specs that drive Astrolabe's agent in the Assistant's
 * chat (Nextcloud 35 only).
 *
 * The Nextcloud 35 lane installs the Assistant and the test-only app under
 * tests/e2e/fake-multimodal-chat. It keeps Astrolabe's agent toggle off for
 * the other specs, so each agent spec turns it on for its own tests and off
 * again afterwards ({@link useAgentChat}).
 */

import type { Locator, Page } from '@playwright/test'

import { expect, test } from '../fixtures.ts'
import { completeAuthorization } from './authorize.ts'

const NC = 'http://localhost:8080'
const ADMIN_AUTH = 'Basic ' + Buffer.from('admin:admin').toString('base64')

const AGENT_TASK_TYPES = [
	// The "Chat with AI" entry itself needs the plain chat type.
	'core:text2text:chat',
	'core:text2text:chatwithtools',
	'core:text2text:multimodal-chatwithtools',
	'core:contextagent:interaction',
	'core:contextagent:multimodal-interaction',
]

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

/**
 * Inside a `test.describe`: skip it outside the Nextcloud 35 lane with the
 * Assistant and the fake chat app, else turn the agent on before its tests
 * and off after them.
 *
 * @param why35 why the spec needs Nextcloud 35, for the skip reason
 */
export function useAgentChat(why35: string): void {
	let agentTurnedOn = false

	test.beforeAll(async () => {
		test.skip(!(process.env.NEXTCLOUD_VERSION ?? '35').startsWith('35'), why35)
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
}

/**
 * Open a new conversation in the Assistant's chat, once the agent's task
 * types are available, and return its input area.
 */
export async function openAgentChat(page: Page): Promise<Locator> {
	// The agent loop lists the user's MCP tools, which needs the connection.
	await completeAuthorization(page)

	// The Assistant offers the agent (and its attach button) only when all
	// these task types are available. Check them first, so a failure names the
	// missing one. Core caches the list for 60 s, which covers the toggle change.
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
	return page.locator('.input-area')
}
