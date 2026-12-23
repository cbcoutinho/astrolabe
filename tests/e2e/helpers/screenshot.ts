/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page, TestInfo } from '@playwright/test'

/**
 * Attach a named screenshot of the current viewport to the test.
 *
 * The screenshot reporter (tests/e2e-reporter/) collects these into
 * e2e-evidence/e2e-screenshots.html, which CI links on the PR. Take one or
 * two per spec, at the step that shows the UI the spec is about.
 *
 * @param page the page to capture (viewport only, never fullPage)
 * @param testInfo the running test's info
 * @param name a descriptive name, shown as the caption
 */
export async function snap(page: Page, testInfo: TestInfo, name: string): Promise<void> {
	const body = await page.screenshot()
	await testInfo.attach(name, { body, contentType: 'image/png' })
}
