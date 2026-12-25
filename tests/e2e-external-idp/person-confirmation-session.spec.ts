/*!
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest, expect, test } from '@playwright/test'
import {
	checkSession,
	expectCookieOnlyFollowUpRefused,
	expectNotRefused,
	expectRefused,
	pageRequestToken,
} from '../e2e/helpers/personSession.ts'
import { loginViaKeycloak } from './helpers/keycloak-login.ts'

/**
 * Person confirmations behind user_oidc (nextcloud-mcp-server ADR-047,
 * ADR-0002 §7): single sign-on in the browser may record one, a user_oidc
 * bearer token may not. Through the flag-guarded session-check endpoint.
 */

const BASE = process.env.BASE_URL ?? 'http://localhost:8080/index.php/'
const ORIGIN = new URL(BASE).origin
/** The lane's Keycloak (docker-compose.external-idp.yml) and its Nextcloud client. */
const TOKEN_URL = 'http://localhost:8888/realms/astrolabe-e2e/protocol/openid-connect/token'

/** A Keycloak access token for the lane's user, by the password grant. */
async function keycloakToken(): Promise<string> {
	const context = await apiRequest.newContext()
	try {
		const response = await context.post(TOKEN_URL, {
			form: { grant_type: 'password', client_id: 'nextcloud', client_secret: 'nextcloud-secret-e2e', username: 'alice', password: 'alice', scope: 'openid' },
		})
		expect(response.ok(), `Keycloak refused the password grant: ${(await response.text()).slice(0, 300)}`).toBe(true)
		return String((await response.json()).access_token)
	} finally {
		await context.dispose()
	}
}

test.describe('person confirmations behind an external IdP', () => {
	test('single sign-on in the browser passes the session check', async ({ page }) => {
		await loginViaKeycloak(page)
		const token = await pageRequestToken(page)

		await expectNotRefused(await checkSession(page.request, { requesttoken: token }), 'browser SSO')
	})

	test('a user_oidc bearer token is refused, and so is a cookie-only follow-up', async () => {
		const context = await apiRequest.newContext({ baseURL: ORIGIN })
		try {
			const bearer = `Bearer ${await keycloakToken()}`
			await expectRefused(await checkSession(context, { Authorization: bearer }), 'user_oidc bearer')
			await expectCookieOnlyFollowUpRefused(context, 'user_oidc bearer')
		} finally {
			await context.dispose()
		}
	})

	/**
	 * loginWithApache() skips the login for the user already signed in, so no
	 * event fires and the marker stays (accepted): the request with the header
	 * is refused by the header check, and the browser itself still passes.
	 */
	test('a user_oidc bearer token of the signed-in user is refused by the header check', async ({ page }) => {
		await loginViaKeycloak(page)
		const requesttoken = await pageRequestToken(page)
		const bearer = `Bearer ${await keycloakToken()}`

		await expectRefused(await checkSession(page.request, { Authorization: bearer, requesttoken }), 'same-user bearer')
		await expectNotRefused(await checkSession(page.request, { requesttoken }), 'the browser after it, marker kept')
	})
})
