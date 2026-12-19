/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * WCAG relative luminance and contrast of computed CSS colours.
 */

function parseRgb(css: string): number[] {
	const m = css.match(/rgba?\(([^)]+)\)/)
	if (!m) {
		throw new Error(`Unexpected colour: ${css}`)
	}
	return m[1].split(/[\s,/]+/).filter(Boolean).slice(0, 3).map(Number)
}

/** Relative luminance (0 black … 1 white) of an `rgb()`/`rgba()` colour. */
export function luminance(css: string): number {
	const [r, g, b] = parseRgb(css).map((v) => {
		const c = v / 255
		return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
	})
	return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

/** WCAG contrast ratio of two colours. */
export function contrast(a: string, b: string): number {
	const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x)
	return (hi + 0.05) / (lo + 0.05)
}
