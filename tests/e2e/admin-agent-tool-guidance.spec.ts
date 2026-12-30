/*!
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The admin "Tool guidance for the model" section (ADR 0003): empty shows the
 * built-in guidance as the placeholder, a saved value survives a reload, and
 * "Reset to built-in" brings the built-in guidance back.
 *
 * The test resets the setting before and after, so it leaves the stored
 * configuration as it found it in this environment (unset).
 */

import { expect, snap, test } from './fixtures.ts'

const CUSTOM = 'Prefer the most specific tool for a question about dates.'
const BUILT_IN_START = 'Your tools search and read this user'

test.describe('Astrolabe admin tool guidance', () => {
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
