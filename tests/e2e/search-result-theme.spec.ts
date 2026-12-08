/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Per-type result badges follow the colour scheme on the system-default
 * theme: dark tints under a dark OS preference, light tints otherwise, and
 * readable text (WCAG AA, 4.5:1) in both. The search response is faked, so
 * no indexing is needed.
 */

import type { Page } from '@playwright/test'

import { expect, test } from './fixtures.ts'

const STYLED_TYPES = ['note', 'file', 'deck_card', 'calendar', 'contact', 'news_item', 'mail_message']

// Relative luminance below this counts as a dark badge, above LIGHT_MIN as a light one.
const DARK_MAX = 0.2
const LIGHT_MIN = 0.6
const MIN_CONTRAST = 4.5

function parseRgb(css: string): number[] {
	const m = css.match(/rgba?\(([^)]+)\)/)
	if (!m) {
		throw new Error(`Unexpected colour: ${css}`)
	}
	return m[1].split(/[\s,/]+/).filter(Boolean).slice(0, 3).map(Number)
}

function luminance(css: string): number {
	const [r, g, b] = parseRgb(css).map((v) => {
		const c = v / 255
		return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
	})
	return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

function contrast(a: string, b: string): number {
	const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x)
	return (hi + 0.05) / (lo + 0.05)
}

function badgeColours(page: Page) {
	return page.locator('.mcp-result-type').evaluateAll((els) => els.map((el) => {
		const style = getComputedStyle(el)
		return { type: el.textContent?.trim() ?? '', background: style.backgroundColor, color: style.color }
	}))
}

test('result type badges are readable and distinct in dark and light schemes', async ({ authenticatedPage: page }) => {
	await page.route('**/apps/astrolabe/api/search?**', async (route) => {
		await route.fulfill({
			status: 200,
			contentType: 'application/json',
			body: JSON.stringify({
				success: true,
				algorithm_used: 'hybrid',
				total_documents: STYLED_TYPES.length,
				results: STYLED_TYPES.map((docType, i) => ({
					id: 100 + i,
					doc_type: docType,
					title: `Sample ${docType} ${i + 1}`,
					excerpt: 'Invented text for a colour check.',
					score: 0.5 - i * 0.01,
					metadata: { chunk_index: 0, total_chunks: 1 },
					chunk_index: 0,
					total_chunks: 1,
				})),
			}),
		})
	})

	await page.emulateMedia({ colorScheme: 'dark' })
	await page.goto('/apps/astrolabe')
	const input = page.getByRole('textbox', { name: 'Search query' })
	await input.fill('colour check')
	await input.press('Control+Enter')
	await expect(page.locator('.mcp-result-type')).toHaveCount(STYLED_TYPES.length, { timeout: 15_000 })

	for (const [scheme, isDark] of [['dark', true], ['light', false]] as const) {
		await page.emulateMedia({ colorScheme: scheme })
		const badges = await badgeColours(page)
		expect(badges.map((b) => b.type).sort()).toEqual([...STYLED_TYPES].sort())
		for (const badge of badges) {
			const lum = luminance(badge.background)
			if (isDark) {
				expect(lum, `${scheme} ${badge.type} background ${badge.background}`).toBeLessThan(DARK_MAX)
			} else {
				expect(lum, `${scheme} ${badge.type} background ${badge.background}`).toBeGreaterThan(LIGHT_MIN)
			}
			expect(contrast(badge.background, badge.color), `${scheme} ${badge.type} contrast`).toBeGreaterThanOrEqual(MIN_CONTRAST)
		}
		expect(new Set(badges.map((b) => b.background)).size, `${scheme} distinct backgrounds`).toBe(STYLED_TYPES.length)
	}
})
