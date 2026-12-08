/**
 * SPDX-FileCopyrightText: 2025 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect } from '@playwright/test'

/** The user both examples provision (alice / password). */
export const EXAMPLE_USER = { username: 'alice', password: 'password' }

/** Log in through Authelia (examples/external-idp-authelia). */
async function authelia(page: Page): Promise<void> {
	await page.waitForURL(/auth\.astrolabe\.test:9091/, { timeout: 30000 })
	await page.locator('#username-textfield').fill(EXAMPLE_USER.username)
	await page.locator('#password-textfield').fill(EXAMPLE_USER.password)
	await page.locator('#password-textfield').press('Enter')

	// Authelia asks for consent on the first authorization of a client.
	const accept = page.getByRole('button', { name: /accept/i })
	const backOnNextcloud = page.waitForURL(/nc\.astrolabe\.test:8080/, { timeout: 30000 })
	const consent = accept.waitFor({ timeout: 30000 }).then(() => accept.click())
	await Promise.race([backOnNextcloud, consent])
}

/** Log in through authentik (examples/external-idp-authentik). */
async function authentik(page: Page): Promise<void> {
	await page.waitForURL(/auth\.astrolabe\.test:9000/, { timeout: 60000 })
	// authentik's default flow asks for the username, then the password, on
	// separate stages. Its form is built from web components; CSS locators
	// reach into their (open) shadow roots.
	const uid = page.locator('input[name="uidField"]')
	await uid.fill(EXAMPLE_USER.username)
	await uid.press('Enter')
	// Wait for the password stage itself: filling earlier hits an input that the
	// stage then replaces, and the submit fails with "This field is required".
	const password = page.getByPlaceholder(/enter your password/i)
	await expect(password).toBeVisible({ timeout: 30000 })
	await password.fill(EXAMPLE_USER.password)
	await page.getByRole('button', { name: /continue|log in/i }).click()
	// The blueprint uses the implicit-consent flow, so there is no consent stage.
}

const LOGIN = { authelia, authentik } as const
export type ExampleIdp = keyof typeof LOGIN

/** The IdP under test, from EXAMPLE_IDP. */
export function exampleIdp(): ExampleIdp {
	const idp = process.env.EXAMPLE_IDP ?? ''
	if (!(idp in LOGIN)) {
		throw new Error(`EXAMPLE_IDP must be one of ${Object.keys(LOGIN).join(', ')}; got ${JSON.stringify(idp)}`)
	}
	return idp as ExampleIdp
}

/**
 * Log in to Nextcloud through the example's IdP, via user_oidc's "Log in with
 * <provider>" link on the Nextcloud login page.
 */
export async function loginViaIdp(page: Page, idp: ExampleIdp): Promise<void> {
	await page.goto('/login')
	await page.getByRole('link', { name: new RegExp(idp, 'i') }).click()
	await LOGIN[idp](page)
	await page.waitForURL(/nc\.astrolabe\.test:8080/, { timeout: 60000 })
	await expect(page.locator('#user-menu, .header-right')).toBeVisible({ timeout: 30000 })
}
