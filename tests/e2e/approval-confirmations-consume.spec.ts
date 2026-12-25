/*!
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest, expect, test } from '@playwright/test'
import { createHash } from 'node:crypto'

/**
 * C3 against a real Nextcloud: the MCP server consumes a person confirmation
 * through POST /apps/astrolabe/api/v1/approvals/confirmations/consume
 * (nextcloud-mcp-server ADR-047, ADR-0002 §7). It is admin-only and single
 * use. The row is seeded through the TEST-ONLY pact provider-state endpoint
 * (enabled by app-hooks/post-installation/00-configure-nextcloud.sh), the
 * same state the MCP server's consumer pact uses: recording one through
 * callTool needs a person-confirmed tool in the listing, which the lane's
 * pinned MCP server does not publish yet.
 */

const BASE = process.env.BASE_URL ?? 'http://localhost:8080/index.php/'
const ORIGIN = new URL(BASE).origin
const CONSUME = '/apps/astrolabe/api/v1/approvals/confirmations/consume'
const PROVIDER_STATE = '/apps/astrolabe/api/v1/test/pact-provider-state'
const basic = (user: string, password: string): string => 'Basic ' + Buffer.from(`${user}:${password}`).toString('base64')

/** Invented values: a user of the stack, an invented tool and token. */
const USER = 'bob'
const TOOL = 'example_e2e_person_tool'
const TOKEN = 'e2e-invented-approval-token'
const TOKEN_HASH = createHash('sha256').update(TOKEN, 'utf8').digest('hex')

test.describe('person confirmations: the C3 consume route', () => {
	test('a seeded confirmation is consumed once, by an admin only', async () => {
		const context = await apiRequest.newContext({ baseURL: ORIGIN })
		try {
			const body = { user_id: USER, tool: TOOL, token_hash: TOKEN_HASH }
			const seeded = await context.post(PROVIDER_STATE, {
				data: { state: 'a confirmation exists for user, tool and hash', action: 'setup', params: { user_id: USER, tool: TOOL, token: TOKEN } },
				failOnStatusCode: false,
			})
			expect(seeded.status(), `seeding failed: ${(await seeded.text()).slice(0, 300)}`).toBe(200)

			// Its own context, so bob's session cookie never reaches the admin calls.
			const bob = await apiRequest.newContext({ baseURL: ORIGIN })
			try {
				const notAdmin = await bob.post(CONSUME, { data: body, headers: { Authorization: basic('bob', 'bobpassword123') }, failOnStatusCode: false })
				expect(notAdmin.status(), 'a non-admin must not consume').not.toBe(200)
			} finally {
				await bob.dispose()
			}

			const admin = { Authorization: basic('admin', 'admin') }
			const malformed = await context.post(CONSUME, { data: { user_id: USER, tool: TOOL, token_hash: 'not-a-hash' }, headers: admin, failOnStatusCode: false })
			expect(malformed.status()).toBe(400)

			const first = await context.post(CONSUME, { data: body, headers: admin, failOnStatusCode: false })
			expect(first.status(), `first consume: ${(await first.text()).slice(0, 300)}`).toBe(200)
			const confirmed = await first.json()
			expect(confirmed.confirmed).toBe(true)
			expect(Number.isInteger(confirmed.confirmed_at)).toBe(true)

			const again = await context.post(CONSUME, { data: body, headers: admin, failOnStatusCode: false })
			expect(again.status()).toBe(404)
			expect(await again.json()).toEqual({ confirmed: false })
		} finally {
			await context.dispose()
		}
	})
})
