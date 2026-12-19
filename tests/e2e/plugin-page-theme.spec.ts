/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * A plugin page follows an OS colour-scheme switch on the system-default
 * theme without a reload: the host re-sends the theme and Nextcloud's styles
 * in a host-context-changed, and the view keeps its state. The page comes from
 * a `navigation` launch entry written into app-config, and the view is the
 * probe, so no plugin server is needed.
 */

import type { Frame } from '@playwright/test'

import { expect, test } from './fixtures.ts'
import { withAppConfig } from './helpers/appConfig.ts'
import { luminance } from './helpers/colour.ts'
import { initializedView, stubViewer } from './helpers/mcpApp.ts'

const LABEL = 'Colour probe'
const ENTRY = { uri: 'ui://probe/colour-page', tool: 'open_colour_probe', placement: 'navigation', label: LABEL, icon: '', mime_types: [] }
const DRAFT = 'Draft note for the colour check'

// Relative luminance below DARK_MAX counts as a dark background, above LIGHT_MIN as a light one.
const DARK_MAX = 0.2
const LIGHT_MIN = 0.6

type ProbeWindow = { theme?: string, loadMarker: string, contextChanges: Array<{ theme?: string }> }

function probeState(frame: Frame) {
	return frame.evaluate(() => {
		const w = window as unknown as ProbeWindow
		return { theme: w.theme, background: getComputedStyle(document.body).backgroundColor, changes: w.contextChanges.length }
	})
}

test('a plugin page follows the OS colour scheme without reloading', async ({ authenticatedPage: page }) => {
	const errors: string[] = []
	page.on('pageerror', (e) => errors.push(e.message))

	await withAppConfig(page, { mcpLaunchEntries: [ENTRY] })
	await stubViewer(page, { content: [{ type: 'text', text: 'Opened' }], structuredContent: { title: LABEL }, isError: false })
	await page.emulateMedia({ colorScheme: 'light' })
	await page.goto('/apps/astrolabe')
	await page.locator('.app-navigation-entry__name', { hasText: LABEL }).click()

	const frame = await initializedView(page)
	const start = await probeState(frame)
	expect(start.theme).toBe('light')
	expect(luminance(start.background), `light background ${start.background}`).toBeGreaterThan(LIGHT_MIN)

	await frame.getByRole('textbox', { name: 'Probe note' }).fill(DRAFT)
	const marker = await frame.evaluate(() => (window as unknown as ProbeWindow).loadMarker)

	await page.emulateMedia({ colorScheme: 'dark' })
	await expect.poll(async () => (await probeState(frame)).theme).toBe('dark')
	const dark = await probeState(frame)
	expect(luminance(dark.background), `dark background ${dark.background}`).toBeLessThan(DARK_MAX)

	await page.emulateMedia({ colorScheme: 'light' })
	await expect.poll(async () => (await probeState(frame)).theme).toBe('light')
	const light = await probeState(frame)
	expect(luminance(light.background), `light background ${light.background}`).toBeGreaterThan(LIGHT_MIN)
	// One notification per switch, none for an unchanged theme.
	expect(light.changes).toBe(2)

	// The view was not reloaded: same frame load, and what was typed is still there.
	expect(await frame.evaluate(() => (window as unknown as ProbeWindow).loadMarker)).toBe(marker)
	await expect(frame.getByRole('textbox', { name: 'Probe note' })).toHaveValue(DRAFT)

	// Leaving the page unmounts the host; a switch afterwards reaches no closed bridge.
	const consoleErrors: string[] = []
	page.on('console', (m) => m.type() === 'error' && consoleErrors.push(m.text()))
	await page.getByRole('link', { name: 'Semantic Search' }).click()
	await expect.poll(() => page.frames().some((f) => f.url().includes('/apps/astrolabe/mcp-app/view'))).toBe(false)
	await page.emulateMedia({ colorScheme: 'dark' })
	await page.emulateMedia({ colorScheme: 'light' })
	// Give a listener that was left behind the chance to fail.
	await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => setTimeout(resolve, 200))))
	expect(consoleErrors).toEqual([])
	expect(errors).toEqual([])
})
