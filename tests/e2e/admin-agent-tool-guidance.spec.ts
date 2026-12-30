/*!
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The admin "Tool guidance for the model" section (ADR 0003): empty shows the
 * built-in guidance as the placeholder, a saved value survives a reload, and
 * "Reset to built-in" brings the built-in guidance back. "Start from built-in"
 * copies the full built-in text into the field without storing it, and a failed
 * load keeps the field and its buttons locked, so that an empty save cannot
 * erase a stored value.
 *
 * The test resets the setting before and after, so it leaves the stored
 * configuration as it found it in this environment (unset).
 */

import { expect, snap, test } from './fixtures.ts'

const CUSTOM = 'Prefer the most specific tool for a question about dates.'
const BUILT_IN_START = 'Your tools search and read this user'
const API = '/apps/astrolabe/api/admin/agent-tool-guidance'

test.describe('Astrolabe admin tool guidance', () => {
	test('"Start from built-in" fills the field with the built-in text and stores nothing', async ({ authenticatedPage: page }) => {
		const requestToken = async () => page.evaluate(() => (window as unknown as { OC?: { requestToken?: string } }).OC?.requestToken ?? '')
		const reset = async () => {
			const res = await page.request.put(API, { headers: { requesttoken: await requestToken() }, data: { value: '' } })
			expect(res.ok()).toBe(true)
		}
		const stored = async () => {
			const res = await page.request.get(API, { headers: { requesttoken: await requestToken() } })
			expect(res.ok()).toBe(true)
			return (await res.json()) as { value: string, builtIn: string }
		}

		await page.goto('/settings/admin/astrolabe')
		await reset()
		try {
			await page.reload()
			const section = page.locator('.agent-tool-guidance')
			const field = section.getByLabel('Tool guidance', { exact: true })
			const start = section.getByRole('button', { name: 'Start from built-in', exact: true })
			await expect(field).toHaveValue('', { timeout: 30_000 })
			const { builtIn } = await stored()
			expect(builtIn).toMatch(new RegExp(`^${BUILT_IN_START}`))

			await expect(start).toBeEnabled()
			await start.click()
			await expect(field).toHaveValue(builtIn)
			await expect(start).toBeHidden()
			expect((await stored()).value).toBe('')

			await page.reload()
			await expect(field).toHaveValue('', { timeout: 30_000 })
			await expect(start).toBeVisible()
		} finally {
			await reset()
		}
	})

	test('a failed load keeps the field and its buttons disabled until a retry succeeds', async ({ authenticatedPage: page }, testInfo) => {
		let fail = true
		await page.route(`**${API}`, async (route) => {
			if (fail && route.request().method() === 'GET') {
				await route.fulfill({ status: 500, contentType: 'application/json', body: '{}' })
				return
			}
			await route.fallback()
		})

		await page.goto('/settings/admin/astrolabe')
		const section = page.locator('.agent-tool-guidance')
		const save = section.getByRole('button', { name: 'Save', exact: true })
		const resetButton = section.getByRole('button', { name: 'Reset to built-in', exact: true })
		await expect(section.getByTestId('tool-guidance-load-error')).toBeVisible({ timeout: 30_000 })
		await expect(save).toBeDisabled()
		await expect(resetButton).toBeDisabled()
		await expect(section.getByRole('button', { name: 'Start from built-in', exact: true })).toBeDisabled()
		await expect(section.getByLabel('Tool guidance', { exact: true })).toBeDisabled()
		await section.getByTestId('tool-guidance-load-error').scrollIntoViewIfNeeded()
		await snap(page, testInfo, 'admin-agent-tool-guidance-load-error')

		fail = false
		await section.getByRole('button', { name: 'Try again', exact: true }).click()
		await expect(section.getByTestId('tool-guidance-load-error')).toBeHidden()
		await expect(save).toBeEnabled()
		await expect(resetButton).toBeEnabled()
	})

	test('shows the built-in guidance, keeps a saved value and resets it', async ({ authenticatedPage: page }, testInfo) => {
		const requestToken = async () => page.evaluate(() => (window as unknown as { OC?: { requestToken?: string } }).OC?.requestToken ?? '')
		const reset = async () => {
			const res = await page.request.put('/apps/astrolabe/api/admin/agent-tool-guidance', {
				headers: { requesttoken: await requestToken() },
				data: { value: '' },
			})
			expect(res.ok()).toBe(true)
		}

		await page.goto('/settings/admin/astrolabe')
		await reset()
		try {
			await page.reload()
			const section = page.locator('.agent-tool-guidance')
			const field = section.getByLabel('Tool guidance', { exact: true })
			await expect(field).toHaveAttribute('placeholder', new RegExp(`^${BUILT_IN_START}`), { timeout: 30_000 })
			await expect(field).toHaveValue('')

			await field.fill(CUSTOM)
			await section.getByRole('button', { name: 'Save', exact: true }).click()
			await expect(page.getByText(/^Tool guidance saved/)).toBeVisible()

			await page.reload()
			await expect(field).toHaveValue(CUSTOM, { timeout: 30_000 })
			await field.scrollIntoViewIfNeeded()
			await snap(page, testInfo, 'admin-agent-tool-guidance-saved')

			await section.getByRole('button', { name: 'Reset to built-in', exact: true }).click()
			await expect(page.getByText(/^Tool guidance reset to built-in/)).toBeVisible()
			await expect(field).toHaveValue('')
			await page.reload()
			await expect(field).toHaveValue('', { timeout: 30_000 })
			await expect(field).toHaveAttribute('placeholder', new RegExp(`^${BUILT_IN_START}`))
		} finally {
			await reset()
		}
	})
})
