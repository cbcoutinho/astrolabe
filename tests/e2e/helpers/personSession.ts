/*!
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, APIResponse, Page } from '@playwright/test'

import { expect } from '@playwright/test'

/**
 * The TEST-ONLY endpoint that runs the session check of a confirmed call to a
 * person-confirmed tool (InteractiveSession::allowsConfirmation(), the one
 * McpAppController::callTool() runs; nextcloud-mcp-server ADR-047). It is
 * 404 unless app-hooks/post-installation/00-configure-nextcloud.sh set its
 * system flag. The lanes' MCP server image has no person-confirmed tool yet
 * and Astrolabe has one MCP server per instance, so the fake MCP server's
 * person tool cannot be listed here without breaking the other specs.
 */
export const SESSION_CHECK = '/apps/astrolabe/api/v1/test/person-session-check'

/** C0.3: the refusal of a confirmation outside a person's browser session. */
export const REFUSAL_CODE = 'interactive_session_required'

/** Asks the session check, with the given headers. */
export async function checkSession(request: APIRequestContext, headers: Record<string, string> = {}): Promise<APIResponse> {
	return request.post(SESSION_CHECK, { headers, failOnStatusCode: false })
}

/** The answer is the C0.3 refusal: 403 with code interactive_session_required. */
export async function expectRefused(response: APIResponse, what: string): Promise<void> {
	const body = await response.text()
	expect(response.status(), `${what}: expected the C0.3 refusal, got ${body.slice(0, 300)}`).toBe(403)
	expect(JSON.parse(body).code, what).toBe(REFUSAL_CODE)
}

/** The browser cases assert only that the answer is not the C0.3 refusal. */
export async function expectNotRefused(response: APIResponse, what: string): Promise<void> {
	const body = await response.text()
	expect(response.status(), `${what}: the endpoint must be enabled in this lane`).not.toBe(404)
	const refused = response.status() === 403 && body.includes(REFUSAL_CODE)
	expect(refused, `${what}: a browser login must pass the session check, got ${body.slice(0, 300)}`).toBe(false)
}

/** The CSRF token of the browser page's session. */
export async function pageRequestToken(page: Page): Promise<string> {
	const token = await page.evaluate(() => (window as unknown as { OC?: { requestToken?: string } }).OC?.requestToken ?? '')
	expect(token, 'the page carries a Nextcloud requesttoken').not.toBe('')
	return token
}

/**
 * A request that sends only the cookies an earlier header login returned,
 * with a CSRF token fetched with those cookies. When that login returned no
 * session cookie there is no session to reuse: the request is then not
 * authenticated at all, which refuses it too, and is reported as such.
 */
export async function expectCookieOnlyFollowUpRefused(request: APIRequestContext, what: string): Promise<void> {
	const state = await request.storageState()
	const hasSession = state.cookies.some((c) => /^(oc[a-z0-9]+|nc_session_id|nc_token)$/.test(c.name))
	const csrf = await request.get('/csrftoken', { failOnStatusCode: false })
	const token = csrf.ok() ? String((await csrf.json()).token ?? '') : ''
	const response = await checkSession(request, token ? { requesttoken: token } : {})
	if (!hasSession) {
		expect([401, 403], `${what}: no session cookie came back, so the follow-up must not be authenticated`).toContain(response.status())
		return
	}
	await expectRefused(response, `${what}, cookie-only follow-up`)
}
