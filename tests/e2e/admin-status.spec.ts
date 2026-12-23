/*!
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The admin page's error card for the server status: a suspension by the
 * hosting gateway shows only the administrator message and the retry button,
 * while any other error keeps the connectivity heading and advice. The status
 * endpoint is stubbed: the e2e stack has no gateway.
 */

import type { Page } from '@playwright/test'

import { expect, snap, test } from './fixtures.ts'

const HEADING = 'Cannot connect to MCP server'
const ADVICE = 'Ensure the MCP server is running and accessible'

async function stubStatus(page: Page, status: number, body: object) {
	await page.route('**/apps/astrolabe/api/admin/server-status**', async (route) => {
		await route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })
	})
}

test.describe('Astrolabe admin server status errors', () => {
	test('a suspension shows only the administrator message', async ({ authenticatedPage: page }, testInfo) => {
		const vectorStatusRequests: string[] = []
		page.on('request', (request) => {
			if (request.url().includes('/apps/astrolabe/api/admin/vector-status')) {
				vectorStatusRequests.push(request.url())
			}
		})
		await stubStatus(page, 402, {
			success: false,
			code: 'tenant_suspended',
			reason: 'payment_overdue',
			error: 'This service is suspended.',
		})
		await page.goto('/settings/admin/astrolabe')

		await expect(page.getByText('This service is suspended because a payment is overdue. Contact whoever manages the subscription.'))
			.toHaveCount(1, { timeout: 30_000 })
		await expect(page.getByRole('button', { name: 'Retry Connection' })).toBeVisible()
		await expect(page.getByText(HEADING)).toHaveCount(0)
		await expect(page.getByText(ADVICE)).toHaveCount(0)
		await expect(page.getByText('This service is suspended.', { exact: true })).toHaveCount(0)
		// snap captures only the viewport, and the message sits below the fold.
		await page.getByText('This service is suspended because a payment is overdue. Contact whoever manages the subscription.')
			.scrollIntoViewIfNeeded()
		await snap(page, testInfo, 'admin status - suspended')
		expect(vectorStatusRequests).toEqual([])
	})

	test('any other error keeps the connectivity heading and advice', async ({ authenticatedPage: page }) => {
		await stubStatus(page, 500, { success: false, error: 'Unexpected HTTP 500 from MCP server' })
		await page.goto('/settings/admin/astrolabe')

		await expect(page.getByText(HEADING)).toBeVisible({ timeout: 30_000 })
		await expect(page.getByText('Unexpected HTTP 500 from MCP server')).toBeVisible()
		await expect(page.getByText(ADVICE)).toBeVisible()
		await expect(page.getByRole('button', { name: 'Retry Connection' })).toBeVisible()
	})
})
