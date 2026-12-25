// Run: node --test src/utils/mcpAppHost.test.mjs
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { agentAvailableFrom, confirmationPrompt, failureKind, hostCapabilities, isViewerListed, plainLine, resultText, VIEWER_LAUNCH_TOOL } from './mcpAppHost.js'

// A small seeded generator: no property library on the JS side, and a fixed
// seed keeps a failure reproducible.
function rng(seed) {
	let s = seed >>> 0
	return () => {
		s = (s * 1664525 + 1013904223) >>> 0
		return s / 2 ** 32
	}
}
const RUNS = 500
const pick = (r, xs) => xs[Math.floor(r() * xs.length)]
const ANY = [undefined, null, true, false, 0, 1, 'true', 'yes', '', [], {}, NaN]
const TOOL_NAMES = ['open_document', 'Open_document', 'open_document ', 'open_documents', 'preview_changes', 'apply_changes', 'read_document_bytes', '']
const NOISE = ['', ' ', '\n', 'Error executing tool open_document: ', 'ünïcødé ', 'Client error ']

test('message and updateModelContext are advertised exactly when the agent is available', () => {
	const r = rng(1)
	for (let i = 0; i < RUNS; i++) {
		const agentAvailable = r() < 0.3 ? true : pick(r, ANY)
		const caps = hostCapabilities({ agentAvailable })
		const on = agentAvailable === true
		assert.equal('message' in caps, on, `agentAvailable=${String(agentAvailable)}`)
		assert.equal('updateModelContext' in caps, on)
		// Always: tool calls and links are wired up whatever the agent does.
		assert.deepEqual(caps.serverTools, {})
		assert.deepEqual(caps.openLinks, {})
		// Never: there is no resource-read proxy.
		assert.equal('serverResources' in caps, false)
	}
})

test('host capabilities: the two shapes, pinned', () => {
	assert.deepEqual(hostCapabilities({ agentAvailable: true }), {
		openLinks: {},
		serverTools: {},
		message: { text: {} },
		updateModelContext: { text: {} },
	})
	assert.deepEqual(hostCapabilities({ agentAvailable: false }), { openLinks: {}, serverTools: {} })
	assert.deepEqual(hostCapabilities(), { openLinks: {}, serverTools: {} })
	// The record viewer: Summarize and Ask, but no file to keep a model context for.
	assert.deepEqual(hostCapabilities({ agentAvailable: true, modelContext: false }), {
		openLinks: {},
		serverTools: {},
		message: { text: {} },
	})
	assert.deepEqual(hostCapabilities({ agentAvailable: false, modelContext: false }), { openLinks: {}, serverTools: {} })
})

test('the widget sees the agent only when the OCS capability is exactly true', () => {
	const r = rng(6)
	for (let i = 0; i < RUNS; i++) {
		const flag = r() < 0.3 ? true : pick(r, ANY)
		const shape = pick(r, ['full', 'no_assistant', 'no_astrolabe', 'bare'])
		const caps = {
			full: { astrolabe: { assistant: { agent_available: flag } } },
			no_assistant: { astrolabe: {} },
			no_astrolabe: { files: { assistant: { agent_available: flag } } },
			bare: pick(r, ANY),
		}[shape]
		const expected = shape === 'full' && flag === true
		assert.equal(agentAvailableFrom(caps), expected, JSON.stringify(caps))
	}
})

test('the viewer counts as listed iff the listing names its launch tool exactly', () => {
	const r = rng(2)
	for (let i = 0; i < RUNS; i++) {
		const listing = r() < 0.15
			? pick(r, ANY)
			: Array.from({ length: Math.floor(r() * 4) }, () => pick(r, TOOL_NAMES))
		const expected = Array.isArray(listing) && listing.some((n) => n === VIEWER_LAUNCH_TOOL)
		assert.equal(isViewerListed(listing), expected, JSON.stringify(listing))
	}
})

test('a failed, empty or missing listing falls back', () => {
	assert.equal(isViewerListed(undefined), false)
	assert.equal(isViewerListed([]), false)
	assert.equal(isViewerListed(['preview_changes']), false)
	assert.equal(isViewerListed(['open_document']), true)
	// The shape PageController sends: name => argument names.
	assert.equal(isViewerListed({ open_document: ['file_id'] }), true)
	assert.equal(isViewerListed({ preview_changes: [] }), false)
})

const FORBIDDEN_WORDS = ['403 Forbidden', 'Permission denied', 'access denied', 'You are not allowed to read this file']
const NOT_FOUND_WORDS = ['404 Not Found', 'File not found', 'The file does not exist', 'no such file']
const NEUTRAL_WORDS = ['Something broke', 'timeout', 'Internal error 500', 'file_id must be an integer']

test('a tool error maps to the kind its wording names; an HTTP error body is never classified by wording', () => {
	const r = rng(3)
	for (let i = 0; i < RUNS; i++) {
		const family = pick(r, ['forbidden', 'not_found', 'neutral'])
		const words = pick(r, { forbidden: FORBIDDEN_WORDS, not_found: NOT_FOUND_WORDS, neutral: NEUTRAL_WORDS }[family])
		const message = pick(r, NOISE) + (r() < 0.5 ? words.toUpperCase() : words) + pick(r, NOISE)
		// As a tool error result's text, or as an HTTP error body.
		const asText = r() < 0.5
		const status = asText ? undefined : pick(r, [400, 403, 409, 500, 502])
		const failure = asText ? { text: message } : { status, error: message }
		const expected = asText ? (family === 'neutral' ? 'other' : family) : 'host'
		assert.equal(failureKind(failure), expected, JSON.stringify(failure))
	}
})

// Whole open_document error texts as the MCP server's tool layer words them
// ("Error executing tool <name>: <cause>", the cause often an httpx status
// error from WebDAV), pinned so a change to the patterns shows up here.
const OPEN_DOCUMENT_ERRORS = [
	["Error executing tool open_document: Client error '404 Not Found' for url 'http://internal.example/remote.php/dav/files/alice/a.pdf'", 'not_found'],
	["Error executing tool open_document: Client error '403 Forbidden' for url 'http://internal.example/remote.php/dav/files/alice/a.pdf'", 'forbidden'],
	['Error executing tool open_document: File not found: /Documents/a.pdf', 'not_found'],
	['Error executing tool open_document: File 42 does not exist', 'not_found'],
	['Error executing tool open_document: Permission denied', 'forbidden'],
	["Error executing tool open_document: Client error '401 Unauthorized' for url 'http://internal.example/remote.php/dav'", 'other'],
	["Error executing tool open_document: Server error '500 Internal Server Error' for url 'http://internal.example/remote.php/dav'", 'other'],
	['Error executing tool open_document: 1 validation error for open_document\nfile_id\n  Input should be a valid integer', 'other'],
]

test('open_document error texts, pinned', () => {
	for (const [text, expected] of OPEN_DOCUMENT_ERRORS) {
		assert.equal(failureKind({ text }), expected, text)
	}
})

test("McpAppController's own errors show as written, even when they sound like a lost file", () => {
	assert.equal(failureKind({ status: 403, error: "Tool 'open_document' is not available to this app" }), 'host')
	assert.equal(failureKind({ status: 403, error: 'Not allowed to call this tool' }), 'host')
	assert.equal(failureKind({ status: 400, error: 'Tool not found' }), 'host')
	assert.equal(failureKind({ status: 502, error: 'The MCP server could not complete the request' }), 'host')
	// An HTTP error with no body text falls back to the generic message.
	assert.equal(failureKind({ status: 403 }), 'other')
	assert.equal(failureKind({ status: 401, error: '' }), 'other')
})

test('503 is the unreachable server and 404 a missing file, whatever the text', () => {
	const r = rng(4)
	for (let i = 0; i < RUNS; i++) {
		const error = pick(r, [...FORBIDDEN_WORDS, ...NOT_FOUND_WORDS, ...NEUTRAL_WORDS, undefined, ''])
		assert.equal(failureKind({ status: 503, error }), 'unreachable')
		assert.equal(failureKind({ status: 404, error }), 'not_found')
	}
})

test('failureKind never throws and always returns a known kind', () => {
	const r = rng(5)
	const kinds = new Set(['unreachable', 'forbidden', 'not_found', 'host', 'other'])
	for (let i = 0; i < RUNS; i++) {
		const failure = { status: pick(r, [...ANY, 403, 404, 503, 502]), error: pick(r, [...ANY, 'x']), text: pick(r, [...ANY, 'y']) }
		assert.ok(kinds.has(failureKind(failure)))
	}
	assert.equal(failureKind(), 'other')
})

test('word boundaries: a 403 or 404 inside a longer number is not a status', () => {
	assert.equal(failureKind({ text: 'file 14035 failed' }), 'other')
	assert.equal(failureKind({ text: 'id 40412' }), 'other')
})

test('resultText joins text blocks and ignores the rest', () => {
	assert.equal(resultText({ content: [{ type: 'text', text: 'a' }, { type: 'image' }, { type: 'text', text: 'b' }] }), 'a\nb')
	for (const v of ANY) {
		assert.equal(resultText(v), '')
		assert.equal(resultText({ content: v }), '')
	}
})

test('a person-confirmed 409 asks with the server summary, as text', () => {
	const prompt = confirmationPrompt({ error: 'x', confirm: true, title: 'Submit answers', summary: 'Rename 2 files' }, 'example_submit')
	assert.deepEqual(prompt, { ask: true, title: 'Submit answers', summary: 'Rename 2 files' })
})

test('a summary containing HTML markup is kept verbatim, to be shown as text', () => {
	const markup = '<img src=x onerror="alert(1)"> & <b>bold</b>'
	const prompt = confirmationPrompt({ confirm: true, title: 'T', summary: markup }, 'n')
	// Neither stripped nor entity-escaped: the dialog renders it with textContent.
	assert.equal(prompt.summary, markup)
	assert.ok(!prompt.summary.includes('&lt;'))
})

test('summary_unavailable refuses without asking', () => {
	const prompt = confirmationPrompt({ error: 'No summary', confirm: false, code: 'summary_unavailable' }, 'n')
	assert.deepEqual(prompt, { ask: false, error: 'No summary' })
})

test('a 409 that does not say confirm: true never asks', () => {
	const r = rng(7)
	for (let i = 0; i < RUNS; i++) {
		const confirm = pick(r, ANY)
		const prompt = confirmationPrompt({ confirm, title: 't', summary: 's' }, 'n')
		assert.equal(prompt.ask, confirm === true, `confirm=${String(confirm)}`)
		if (!prompt.ask) {
			assert.equal(typeof prompt.error, 'string')
			assert.ok(prompt.error.length > 0)
		}
	}
	assert.equal(confirmationPrompt(null, 'n').ask, false)
	assert.equal(confirmationPrompt('confirm', 'n').ask, false)
})

test('an ordinary write asks with its title and no summary', () => {
	assert.deepEqual(confirmationPrompt({ confirm: true, title: 'Save a Changed Copy' }, 'apply_changes'), { ask: true, title: 'Save a Changed Copy', summary: '' })
	assert.deepEqual(confirmationPrompt({ confirm: true }, 'apply_changes'), { ask: true, title: 'apply_changes', summary: '' })
})

test('plainLine keeps one line of at most 200 characters', () => {
	const r = rng(11)
	const parts = ['a', 'é', '<', '>', '\n', '\r', '\t', '\u2028', ' ', '😀', '\u0000']
	for (let i = 0; i < RUNS; i++) {
		const n = Math.floor(r() * 260)
		let s = ''
		for (let j = 0; j < n; j++) {
			s += pick(r, parts)
		}
		const line = plainLine(s)
		const codes = Array.from(line, (c) => c.codePointAt(0))
		assert.ok(!codes.some((code) => code <= 0x1f || code === 0x2028 || code === 0x2029), JSON.stringify(s))
		assert.ok(Array.from(line).length <= 200)
	}
	assert.equal(plainLine(42), '')
})

test('plainLine turns each run of control characters into one space and keeps other spaces', () => {
	assert.equal(plainLine('Rename\r\n\u00852  files\n'), 'Rename 2  files')
	assert.equal(plainLine('\u2028\tA\u0000B'), 'A B')
})
