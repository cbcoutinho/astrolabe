/*!
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest, expect, test } from '@playwright/test'
import { login } from './helpers/login.ts'
import {
	checkSession,
	expectCookieOnlyFollowUpRefused,
	expectNotRefused,
	expectRefused,
	pageRequestToken,
} from './helpers/personSession.ts'

/**
 * Which logins may record a person's confirmation for a person-confirmed tool
 * (nextcloud-mcp-server ADR-047, ADR-0002 §7), against a real Nextcloud: the
 * login listener's marker and the request checks of
 * InteractiveSession::allowsConfirmation(), through the flag-guarded test
 * endpoint (helpers/personSession.ts). No MCP server is involved.
 */

const BASE = process.env.BASE_URL ?? 'http://localhost:8080/index.php/'
const ORIGIN = new URL(BASE).origin
const basic = (user: string, password: string): string => 'Basic ' + Buffer.from(`${user}:${password}`).toString('base64')

/** A fresh app password for admin, minted with the real password. */
async function appPassword(): Promise<string> {
	const context = await apiRequest.newContext({ baseURL: ORIGIN })
	try {
		const response = await context.get('/ocs/v2.php/core/getapppassword?format=json', {
			headers: { 'OCS-APIRequest': 'true', Authorization: basic('admin', 'admin') },
		})
		expect(response.ok(), `minting an app password failed: ${(await response.text()).slice(0, 300)}`).toBe(true)
		const token = (await response.json()).ocs?.data?.apppassword
		expect(typeof token).toBe('string')
		return token as string
	} finally {
		await context.dispose()
	}
}

test.describe('person confirmations: which logins may record one', () => {
	test('the password form passes the session check', async ({ page }) => {
		await login(page)
		const token = await pageRequestToken(page)

		await expectNotRefused(await checkSession(page.request, { requesttoken: token }), 'password form')
	})

	test('the OCS-APIRequest header does not replace the CSRF token', async ({ page }) => {
		await login(page)

		await expectRefused(await checkSession(page.request, { 'OCS-APIRequest': 'true' }), 'OCS header, no CSRF token')
	})

	for (const [name, header] of [
		['an app password by Bearer', async () => `Bearer ${await appPassword()}`],
		['an app password by Basic', async () => basic('admin', await appPassword())],
		['Basic with the real password', async () => basic('admin', 'admin')],
	] as const) {
		test(`${name} is refused, and so is a cookie-only follow-up`, async () => {
			const context = await apiRequest.newContext({ baseURL: ORIGIN })
			try {
				const authorization = await header()
				await expectRefused(await checkSession(context, { Authorization: authorization }), name)
				await expectCookieOnlyFollowUpRefused(context, name)
			} finally {
				await context.dispose()
			}
		})
	}

	test('an app password typed into the login form is refused', async ({ page }) => {
		const password = await appPassword()
		await page.goto('/login')
		await page.getByRole('textbox', { name: 'Account name or email' }).fill('admin')
		await page.getByRole('textbox', { name: 'Password' }).fill(password)
		await page.getByRole('button', { name: 'Log in', exact: true }).click()
		// Either the form refuses the app password (no session at all), or the
		// session it creates holds app_password: never one that may confirm.
		await page.waitForLoadState('networkidle')
		if (/\/login/.test(new URL(page.url()).pathname)) {
			const response = await checkSession(page.request)
			expect([401, 403], 'no session from a refused login').toContain(response.status())
			return
		}
		const token = await pageRequestToken(page)
		await expectRefused(await checkSession(page.request, { requesttoken: token }), 'app password in the login form')
	})
})
