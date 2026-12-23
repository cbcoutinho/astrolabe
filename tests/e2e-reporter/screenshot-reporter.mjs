/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

import { renderEvidenceHtml, writeEvidenceFile } from './render.mjs'

/**
 * Default output: <repo root>/e2e-evidence/e2e-screenshots.html, resolved from
 * this file's location so it does not depend on the working directory or on
 * which Playwright config runs the reporter. CI renames and uploads it per lane.
 */
export const DEFAULT_OUTPUT_FILE = fileURLToPath(new URL('../../e2e-evidence/e2e-screenshots.html', import.meta.url))

/**
 * Playwright reporter that collects every image attachment (named snap()
 * screenshots and the automatic on-failure ones) into one self-contained HTML
 * page.
 */
export default class ScreenshotReporter {

	/**
	 * @param {{ outputFile?: string }} [options] reporter options
	 */
	constructor(options = {}) {
		this.outputFile = options.outputFile ?? DEFAULT_OUTPUT_FILE
		/** @type {import('./render.mjs').EvidenceEntry[]} */
		this.entries = []
	}

	printsToStdio() {
		return false
	}

	/**
	 * @param {{ titlePath(): string[] }} test the Playwright TestCase
	 * @param {{ status: string, attachments: Array<{ name: string, contentType: string, body?: Buffer, path?: string }> }} result the TestResult
	 */
	onTestEnd(test, result) {
		const images = []
		for (const attachment of result.attachments ?? []) {
			if (typeof attachment.contentType !== 'string' || !attachment.contentType.startsWith('image/')) {
				continue
			}
			let body = attachment.body
			if (!body && attachment.path) {
				try {
					body = readFileSync(attachment.path)
				} catch {
					continue
				}
			}
			if (!body) {
				continue
			}
			images.push({ name: attachment.name, contentType: attachment.contentType, body })
		}
		this.entries.push({
			titlePath: test.titlePath().filter((segment) => segment !== ''),
			status: result.status,
			images,
		})
	}

	onEnd() {
		const html = renderEvidenceHtml(this.entries)
		if (writeEvidenceFile(this.outputFile, html)) {
			console.warn(`e2e screenshots written to ${this.outputFile}`)
		}
	}

}
