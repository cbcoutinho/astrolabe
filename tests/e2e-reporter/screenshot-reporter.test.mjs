/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, it, beforeEach, afterEach } from 'node:test'
import assert from 'node:assert/strict'
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

import ScreenshotReporter, { DEFAULT_OUTPUT_FILE } from './screenshot-reporter.mjs'
import { escapeHtml, renderEvidenceHtml } from './render.mjs'

const fakeTest = (...titles) => ({ titlePath: () => ['', ...titles] })
const fakeResult = (status, attachments) => ({ status, attachments })
const b64 = (bytes) => Buffer.from(bytes).toString('base64')

let dir
let outputFile

beforeEach(() => {
	dir = mkdtempSync(join(tmpdir(), 'e2e-reporter-'))
	outputFile = join(dir, 'nested', 'e2e-screenshots.html')
})

afterEach(() => {
	rmSync(dir, { recursive: true, force: true })
})

function run(reporter, cases) {
	for (const [test, result] of cases) {
		reporter.onTestEnd(test, result)
	}
	reporter.onEnd({ status: 'passed' })
}

describe('ScreenshotReporter', () => {
	it('embeds images from body and from path under title path, status and name', () => {
		const pathBytes = Buffer.from([0x89, 0x50, 0x4e, 0x47, 1, 2, 3])
		const imagePath = join(dir, 'failure.png')
		writeFileSync(imagePath, pathBytes)
		const bodyBytes = Buffer.from([9, 8, 7, 6])

		run(new ScreenshotReporter({ outputFile }), [
			[fakeTest('chromium', 'search.spec.ts', 'search page shows'), fakeResult('passed', [
				{ name: 'search page - empty form', contentType: 'image/png', body: bodyBytes },
				{ name: 'trace', contentType: 'application/zip', body: Buffer.from('zip-bytes') },
				{ name: 'notes', contentType: 'text/plain', body: Buffer.from('plain text') },
			])],
			[fakeTest('chromium', 'status.spec.ts', 'broken flow'), fakeResult('failed', [
				{ name: 'screenshot', contentType: 'image/png', path: imagePath },
			])],
		])

		const html = readFileSync(outputFile, 'utf8')
		assert.match(html, /<h2>chromium › search\.spec\.ts › search page shows<\/h2>/)
		assert.match(html, /<h2>chromium › status\.spec\.ts › broken flow<\/h2>/)
		assert.ok(html.includes('>passed<'))
		assert.ok(html.includes('>failed<'))
		assert.ok(html.includes(`<figcaption>search page - empty form</figcaption><img src="data:image/png;base64,${b64(bodyBytes)}" alt="search page - empty form">`))
		assert.ok(html.includes(`<figcaption>screenshot</figcaption><img src="data:image/png;base64,${b64(pathBytes)}" alt="screenshot">`))
		assert.ok(!html.includes('application/zip'))
		assert.ok(!html.includes('text/plain'))
		assert.ok(!html.includes(b64(Buffer.from('zip-bytes'))))
		assert.ok(!html.includes('<h2> ›'), 'empty title segments are dropped')
	})

	it('escapes titles and names and references nothing but data: URIs', () => {
		const nasty = '<script>&"\''
		run(new ScreenshotReporter({ outputFile }), [
			[fakeTest(nasty), fakeResult('timedOut', [
				{ name: nasty, contentType: 'image/png', body: Buffer.from([1]) },
			])],
		])

		const html = readFileSync(outputFile, 'utf8')
		const escaped = '&lt;script&gt;&amp;&quot;&#39;'
		assert.ok(html.includes(`<h2>${escaped}</h2>`))
		assert.ok(html.includes(`<figcaption>${escaped}</figcaption>`))
		assert.ok(html.includes(`alt="${escaped}"`))
		assert.ok(!html.toLowerCase().includes('<script'))
		assert.ok(!html.toLowerCase().includes('<link'))
		const refs = [...html.matchAll(/\b(?:src|href)\s*=\s*["']?([^"'\s>]*)/gi)].map((m) => m[1])
		assert.ok(refs.length > 0)
		for (const ref of refs) {
			assert.ok(ref.startsWith('data:'), `unexpected reference ${ref}`)
		}
	})

	it('writes no file and removes a stale one when the run has no images', () => {
		const stale = join(dir, 'e2e-screenshots.html')
		writeFileSync(stale, '<p>old run</p>')

		run(new ScreenshotReporter({ outputFile: stale }), [
			[fakeTest('passes without images'), fakeResult('passed', [
				{ name: 'log', contentType: 'text/plain', body: Buffer.from('x') },
			])],
			[fakeTest('failure image already deleted'), fakeResult('failed', [
				{ name: 'screenshot', contentType: 'image/png', path: join(dir, 'gone.png') },
			])],
		])

		assert.equal(existsSync(stale), false)
	})

	it('writes nothing and does not fail when there is no stale file either', () => {
		run(new ScreenshotReporter({ outputFile }), [[fakeTest('t'), fakeResult('passed', [])]])
		assert.equal(existsSync(outputFile), false)
	})

	it('does not print to stdio', () => {
		assert.equal(new ScreenshotReporter().printsToStdio(), false)
	})

	it('defaults to e2e-evidence/e2e-screenshots.html in the repository root', () => {
		const repoRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..')
		assert.equal(DEFAULT_OUTPUT_FILE, join(repoRoot, 'e2e-evidence', 'e2e-screenshots.html'))
		assert.ok(existsSync(join(repoRoot, 'playwright.config.ts')))
		assert.equal(new ScreenshotReporter().outputFile, DEFAULT_OUTPUT_FILE)
	})
})

describe('renderEvidenceHtml', () => {
	it('returns null when no entry has an image', () => {
		assert.equal(renderEvidenceHtml([]), null)
		assert.equal(renderEvidenceHtml([{ titlePath: ['a'], status: 'passed', images: [] }]), null)
	})

	it('escapes the content type', () => {
		const html = renderEvidenceHtml([{ titlePath: ['a'], status: 'passed', images: [{ name: 'n', contentType: 'image/"x', body: Buffer.from([1]) }] }])
		assert.ok(html.includes('data:image/&quot;x;base64,'))
	})
})

describe('escapeHtml', () => {
	it('escapes the five HTML metacharacters', () => {
		assert.equal(escapeHtml('a&b<c>d"e\'f'), 'a&amp;b&lt;c&gt;d&quot;e&#39;f')
	})
})
