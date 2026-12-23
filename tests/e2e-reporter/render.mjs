/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { dirname } from 'node:path'

/**
 * Pure rendering of the e2e screenshot evidence page.
 *
 * The page is a single self-contained HTML file: an inline <style>, no
 * <script>, no <link> and no external resource. Every image is a data: URI.
 */

const ESCAPES = {
	'&': '&amp;',
	'<': '&lt;',
	'>': '&gt;',
	'"': '&quot;',
	"'": '&#39;',
}

/**
 * Escape text for HTML element content and quoted attribute values.
 *
 * @param {unknown} value the value to escape (converted with String())
 * @return {string} the escaped text
 */
export function escapeHtml(value) {
	return String(value).replace(/[&<>"']/g, (c) => ESCAPES[c])
}

const STYLE = `
body { font-family: system-ui, sans-serif; margin: 2rem; color: #222; background: #fafafa; }
h1 { font-size: 1.4rem; }
section { margin: 0 0 2rem; padding: 1rem; background: #fff; border: 1px solid #ddd; border-radius: 6px; }
h2 { font-size: 1.1rem; margin: 0 0 .5rem; }
.status { display: inline-block; padding: .1rem .5rem; border-radius: 4px; font-size: .85rem; background: #eee; }
.status-passed { background: #d4f4dd; }
.status-failed, .status-timedOut, .status-interrupted { background: #fbd5d5; }
figure { margin: 1rem 0 0; }
figcaption { font-family: ui-monospace, monospace; font-size: .9rem; margin-bottom: .25rem; }
img { max-width: 100%; border: 1px solid #ccc; }
`

/**
 * @typedef {object} EvidenceImage
 * @property {string} name attachment name
 * @property {string} contentType MIME type, image/*
 * @property {Buffer|Uint8Array} body the image bytes
 */

/**
 * @typedef {object} EvidenceEntry
 * @property {string[]} titlePath the test's title path
 * @property {string} status the test result status
 * @property {EvidenceImage[]} images the test's image attachments
 */

/**
 * Render the evidence page.
 *
 * @param {EvidenceEntry[]} entries one entry per test result
 * @return {string|null} the HTML, or null when no entry has an image
 */
export function renderEvidenceHtml(entries) {
	const withImages = entries.filter((e) => e.images && e.images.length > 0)
	if (withImages.length === 0) {
		return null
	}

	const sections = withImages.map((entry) => {
		const title = escapeHtml(entry.titlePath.join(' › '))
		const status = escapeHtml(entry.status)
		const figures = entry.images.map((img) => {
			const name = escapeHtml(img.name)
			const src = `data:${escapeHtml(img.contentType)};base64,${Buffer.from(img.body).toString('base64')}`
			return `<figure><figcaption>${name}</figcaption><img src="${src}" alt="${name}"></figure>`
		}).join('\n')
		return `<section><h2>${title}</h2><span class="status status-${status}">${status}</span>\n${figures}</section>`
	}).join('\n')

	return `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>E2E screenshots</title>
<style>${STYLE}</style>
</head>
<body>
<h1>E2E screenshots</h1>
${sections}
</body>
</html>
`
}

/**
 * Write the evidence file, or remove a stale one when there is nothing to show.
 *
 * @param {string} outputFile absolute path of the HTML file
 * @param {string|null} html the rendered page, or null
 * @return {boolean} true when a file was written
 */
export function writeEvidenceFile(outputFile, html) {
	if (html === null) {
		rmSync(outputFile, { force: true })
		return false
	}
	mkdirSync(dirname(outputFile), { recursive: true })
	writeFileSync(outputFile, html)
	return true
}
