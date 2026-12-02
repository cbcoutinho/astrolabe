// Run: node --test src/utils/viewerChoice.test.mjs
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { appFocus, BYTES_TOOL, chooseViewer, focusMissed, LAUNCH_TOOL, listing, parseLink, RECORD_TOOL, recordFocus, recordFocusMissed, TEXT_TOOL, UNPAGED_PDF_LIMIT } from './viewerChoice.js'

// Seeded, as in mcpAppHost.test.mjs: no property library on the JS side.
function rng(seed) {
	let s = seed >>> 0
	return () => {
		s = (s * 1664525 + 1013904223) >>> 0
		return s / 2 ** 32
	}
}
const RUNS = 2000
const pick = (r, xs) => xs[Math.floor(r() * xs.length)]

// Near-misses included: a doc_type differing only in case or spacing, a MIME
// type in another case, a path whose extension is almost right.
const DOC_TYPES = ['file', 'File', 'FILE', 'file ', 'note', 'Note', 'deck_card', 'deck_card ', 'news_item', 'mail_message', 'mail', 'calendar', 'calendar_event', 'contact', undefined, null, '']
const MIMES = ['application/pdf', 'Application/PDF', 'application/pdfx', 'text/csv', 'TEXT/CSV', 'text/plain', 'text/markdown', 'image/png', 'application/vnd.oasis.opendocument.text', undefined, '', 42]
const PATHS = ['/a/report.pdf', '/a/REPORT.PDF', '/a/report.pdf.txt', '/a/table.csv', '/a/table.csvx', '/a/notes.md', '/a/x', undefined, '']
const MATCHES = ['image', 'Image', 'text', undefined, null]
const SIZES = [undefined, null, 0, 1024, UNPAGED_PDF_LIMIT, UNPAGED_PDF_LIMIT + 1, 10 ** 9, -1, 1.5, '30000000', NaN]
const BYTES_PARAMS = [null, [], ['file_id'], ['file_id', 'offset', 'length'], ['Offset'], ['offset ']]

function genResult(r) {
	const metadata = {}
	if (r() < 0.9) {
		metadata.mime_type = pick(r, MIMES)
	}
	if (r() < 0.7) {
		metadata.path = pick(r, PATHS)
	}
	if (r() < 0.4) {
		metadata.match = pick(r, MATCHES)
	}
	if (r() < 0.5) {
		metadata.size = pick(r, SIZES)
	}
	return { doc_type: r() < 0.7 ? 'file' : pick(r, DOC_TYPES), id: 1, metadata }
}

function genTools(r) {
	const raw = {}
	if (r() < 0.8) {
		raw[pick(r, [LAUNCH_TOOL, LAUNCH_TOOL, LAUNCH_TOOL, 'Open_document', 'open_document '])] = ['file_id']
	}
	const bytes = pick(r, BYTES_PARAMS)
	if (bytes !== null) {
		raw[BYTES_TOOL] = bytes
	}
	if (r() < 0.5) {
		raw[TEXT_TOOL] = ['file_id', 'offset', 'window']
	}
	if (r() < 0.5) {
		raw[pick(r, ['open_record', 'open_record', 'Open_record', 'open_records'])] = ['doc_type', 'doc_id', 'chunk_start', 'chunk_end']
	}
	return raw
}

// The rule table, stated independently of the implementation.
function model(result, raw) {
	const isFile = result.doc_type === 'file'
	if (!isFile) {
		// What open_record opens as of 0.237.0, stated here rather than imported.
		const records = ['note', 'deck_card', 'news_item', 'mail_message']
		return Object.hasOwn(raw, 'open_record') && records.includes(result.doc_type) ? 'record' : 'chunk'
	}
	const listed = Object.hasOwn(raw, LAUNCH_TOOL)
	const paged = Array.isArray(raw[BYTES_TOOL]) && raw[BYTES_TOOL].includes('offset')
	const m = result.metadata
	// Image hits never reach the chunk viewer, listed or not.
	if (m.match === 'image') {
		return listed && paged ? 'app' : 'thumbnail'
	}
	if (!listed) {
		return 'chunk'
	}
	const mime = typeof m.mime_type === 'string' ? m.mime_type.toLowerCase() : ''
	const path = typeof m.path === 'string' ? m.path : ''
	if (mime === 'application/pdf' || path.toLowerCase().endsWith('.pdf')) {
		const known = Number.isSafeInteger(m.size) && m.size >= 0
		return !paged && known && m.size > UNPAGED_PDF_LIMIT ? 'chunk' : 'app'
	}
	if (mime === 'text/csv' || path.toLowerCase().endsWith('.csv')) {
		return 'chunk'
	}
	return Object.hasOwn(raw, TEXT_TOOL) ? 'app' : 'chunk'
}

test('the viewer choice follows the first-match table', () => {
	const r = rng(11)
	const seen = new Set()
	for (let i = 0; i < RUNS; i++) {
		const result = genResult(r)
		const raw = genTools(r)
		const got = chooseViewer(result, listing(raw))
		assert.equal(got, model(result, raw), JSON.stringify({ result, raw }))
		seen.add(got)
	}
	// Not vacuous: every outcome is reached.
	assert.deepEqual([...seen].sort(), ['app', 'chunk', 'record', 'thumbnail'])
})

test('the viewer choice is total: one outcome for anything, never a throw', () => {
	const r = rng(12)
	const junk = [undefined, null, 0, 'x', [], {}, { doc_type: 'file' }, { doc_type: 'file', metadata: null }, { doc_type: 'file', metadata: 'x' }]
	const rawJunk = [undefined, null, 0, 'x', [], {}, [LAUNCH_TOOL], { [LAUNCH_TOOL]: 'x' }, { [LAUNCH_TOOL]: null, [BYTES_TOOL]: {} }]
	for (let i = 0; i < RUNS; i++) {
		const result = r() < 0.5 ? pick(r, junk) : genResult(r)
		const raw = r() < 0.5 ? pick(r, rawJunk) : genTools(r)
		assert.ok(['app', 'record', 'chunk', 'thumbnail'].includes(chooseViewer(result, listing(raw))))
	}
})

test('the table, pinned per rule', () => {
	const viewer = listing({ [LAUNCH_TOOL]: ['file_id'] })
	const paged = listing({ [LAUNCH_TOOL]: ['file_id'], [BYTES_TOOL]: ['file_id', 'offset', 'length'] })
	const text = listing({ [LAUNCH_TOOL]: ['file_id'], [TEXT_TOOL]: ['file_id'] })
	const pdf = (size) => ({ doc_type: 'file', metadata: { mime_type: 'application/pdf', size } })
	// 1, 2
	assert.equal(chooseViewer({ doc_type: 'note', metadata: {} }, paged), 'chunk')
	const records = listing({ [RECORD_TOOL]: ['doc_type', 'doc_id'] })
	for (const docType of ['note', 'deck_card', 'news_item', 'mail_message']) {
		assert.equal(chooseViewer({ doc_type: docType, metadata: {} }, records), 'record')
	}
	// Calendar is not indexed, so open_record does not take it.
	assert.equal(chooseViewer({ doc_type: 'calendar', metadata: {} }, records), 'chunk')
	// The record viewer never opens files.
	assert.equal(chooseViewer({ doc_type: 'file', metadata: { mime_type: 'text/plain' } }, records), 'chunk')
	assert.equal(chooseViewer(pdf(1), listing([])), 'chunk')
	// 3, 4
	assert.equal(chooseViewer({ doc_type: 'file', metadata: { match: 'image', mime_type: 'image/png' } }, paged), 'app')
	assert.equal(chooseViewer({ doc_type: 'file', metadata: { match: 'image', mime_type: 'image/png' } }, viewer), 'thumbnail')
	// Without the viewer an image hit is still a thumbnail, never the chunk viewer.
	assert.equal(chooseViewer({ doc_type: 'file', metadata: { match: 'image' } }, listing([])), 'thumbnail')
	assert.equal(chooseViewer({ doc_type: 'file', metadata: { match: 'image' } }, listing({ [BYTES_TOOL]: ['offset'] })), 'thumbnail')
	// 5, 6: the limit is exclusive, an unknown size opens the app viewer, and a paged server ignores size
	assert.equal(chooseViewer(pdf(UNPAGED_PDF_LIMIT + 1), viewer), 'chunk')
	assert.equal(chooseViewer(pdf(UNPAGED_PDF_LIMIT), viewer), 'app')
	assert.equal(chooseViewer(pdf(undefined), viewer), 'app')
	assert.equal(chooseViewer(pdf(10 ** 9), paged), 'app')
	// 7
	assert.equal(chooseViewer({ doc_type: 'file', metadata: { mime_type: 'text/csv' } }, text), 'chunk')
	// 8, 9
	assert.equal(chooseViewer({ doc_type: 'file', metadata: { mime_type: 'text/plain' } }, text), 'app')
	assert.equal(chooseViewer({ doc_type: 'file', metadata: { mime_type: 'text/plain' } }, viewer), 'chunk')
})

test('focus: offsets when open_document takes them, else chunk_index, else the chunk viewer', () => {
	const r = rng(13)
	const ints = [null, undefined, 0, 7, 120, -1, 1.5, NaN, '7']
	const launchParams = [[], ['file_id', 'chunk_index'], ['file_id', 'chunk_index', 'chunk_start', 'chunk_end'], ['chunk_start'], ['Chunk_start', 'chunk_end']]
	for (let i = 0; i < RUNS; i++) {
		const target = { chunkStart: pick(r, ints), chunkEnd: pick(r, ints), chunkIndex: pick(r, ints) }
		const params = pick(r, launchParams)
		const got = appFocus(target, listing({ [LAUNCH_TOOL]: params }))
		const int = (v) => Number.isSafeInteger(v)
		const offsets = int(target.chunkStart) && int(target.chunkEnd)
		let expected
		if (offsets && params.includes('chunk_start') && params.includes('chunk_end')) {
			expected = { chunk_start: target.chunkStart, chunk_end: target.chunkEnd }
		} else if (int(target.chunkIndex)) {
			expected = { chunk_index: target.chunkIndex }
		} else {
			expected = offsets ? null : {}
		}
		assert.deepEqual(got, expected, JSON.stringify({ target, params }))
	}
})

const DIGITS = ['0', '7', '4242', '123456789012345']
// Each would slip through a parseInt-based reader.
const NEAR_MISS = ['7a', ' 7', '7 ', '-7', '+7', '7.0', '1e3', '0x10', '', '7\n', '١٢', '1234567890123456']

test('links: ids and offsets are plain digits, or there is no link', () => {
	const r = rng(14)
	for (let i = 0; i < RUNS; i++) {
		const good = r() < 0.5
		const value = () => (good || r() < 0.6 ? pick(r, DIGITS) : pick(r, NEAR_MISS))
		const docId = value()
		const start = value()
		const end = value()
		const params = new URLSearchParams({ doc_type: pick(r, ['file', 'note', 'File']), doc_id: docId, chunk_start: start, chunk_end: end })
		const valid = [docId, start, end].every((v) => DIGITS.includes(v)) && Number(end) >= Number(start)
		const link = parseLink(params)
		assert.equal(link !== null, valid, params.toString())
		if (link) {
			assert.equal(link.docId, Number(docId))
			assert.equal(link.docType, params.get('doc_type'))
		}
	}
})

test('links: a malformed chunk_index is dropped, not trusted', () => {
	const r = rng(15)
	for (let i = 0; i < RUNS; i++) {
		const ci = r() < 0.5 ? pick(r, DIGITS) : pick(r, NEAR_MISS)
		const chunk = parseLink(new URLSearchParams({ doc_type: 'file', doc_id: '5', chunk_start: '0', chunk_end: '9', chunk_index: ci }))
		const file = parseLink(new URLSearchParams({ app_file_id: '5', chunk_index: ci }))
		const expected = DIGITS.includes(ci) ? Number(ci) : null
		assert.equal(chunk.chunkIndex, expected, ci)
		assert.equal(file.chunkIndex, expected, ci)
	}
})

test('links: the shapes, pinned', () => {
	assert.deepEqual(parseLink(new URLSearchParams('doc_type=file&doc_id=42&chunk_start=10&chunk_end=20&chunk_index=3')), { kind: 'chunk', docType: 'file', docId: 42, chunkStart: 10, chunkEnd: 20, chunkIndex: 3 })
	assert.deepEqual(parseLink(new URLSearchParams('app_file_id=42')), { kind: 'file', fileId: 42, chunkIndex: null })
	// End before start, or a missing piece: not a link.
	assert.equal(parseLink(new URLSearchParams('doc_type=file&doc_id=42&chunk_start=20&chunk_end=10')), null)
	assert.equal(parseLink(new URLSearchParams('doc_type=file&doc_id=42&chunk_start=10')), null)
	assert.equal(parseLink(new URLSearchParams('')), null)
	assert.equal(parseLink(new URLSearchParams('app_file_id=12abc')), null)
	// The alias wins over chunk parameters in the same URL: it names the file outright.
	assert.deepEqual(parseLink(new URLSearchParams('app_file_id=7&doc_type=note&doc_id=9&chunk_start=0&chunk_end=5')), { kind: 'file', fileId: 7, chunkIndex: null })
})

test('a focus is missed only when one was asked for and the server echoed none', () => {
	const found = { structuredContent: { focus_chunk: 3 } }
	const none = { structuredContent: { focus_chunk: null } }
	assert.equal(focusMissed({ chunk_start: 0, chunk_end: 9 }, none), true)
	assert.equal(focusMissed({ chunk_start: 0, chunk_end: 9 }, { structuredContent: {} }), true)
	assert.equal(focusMissed({ chunk_start: 0, chunk_end: 9 }, found), false)
	assert.equal(focusMissed({ chunk_index: 3 }, found), false)
	// Nothing asked: an unfocused open is not a miss.
	assert.equal(focusMissed({}, none), false)
	assert.equal(focusMissed(null, none), false)
	// A chunk_index is never "not found": a server that does not echo
	// focus_chunk must not show the notice on every chunk_index link.
	assert.equal(focusMissed({ chunk_index: 3 }, undefined), false)
	assert.equal(focusMissed({ chunk_index: 3 }, { structuredContent: {} }), false)
})

test('parseLink never throws and returns a link or null for any query', () => {
	const r = rng(16)
	const KEYS = ['doc_type', 'doc_id', 'chunk_start', 'chunk_end', 'chunk_index', 'app_file_id', 'title', 'x']
	const VALUES = [...DIGITS, ...NEAR_MISS, 'file', '%', '&', '=', '\u0000', 'é', '..', '[]']
	for (let i = 0; i < RUNS; i++) {
		const params = new URLSearchParams()
		for (let k = Math.floor(r() * 7); k > 0; k--) {
			params.append(pick(r, KEYS), pick(r, VALUES))
		}
		const link = parseLink(params)
		assert.ok(link === null || link.kind === 'chunk' || link.kind === 'file', params.toString())
	}
})

test('record focus: offsets when both are valid, else the whole record', () => {
	assert.deepEqual(recordFocus({ chunkStart: 0, chunkEnd: 10 }), { chunk_start: 0, chunk_end: 10 })
	assert.deepEqual(recordFocus({ chunkStart: 5, chunkEnd: 5 }), { chunk_start: 5, chunk_end: 5 })
	for (const [chunkStart, chunkEnd] of [[null, 10], [0, null], [-1, 10], [10, 9], [1.5, 10], [0, NaN], ['0', '10'], [undefined, undefined]]) {
		assert.deepEqual(recordFocus({ chunkStart, chunkEnd }), {}, JSON.stringify([chunkStart, chunkEnd]))
	}
	assert.deepEqual(recordFocus(), {})
})

test('a record focus is missed only when offsets were asked for and no passage came back', () => {
	const asked = { chunk_start: 0, chunk_end: 10 }
	const result = (focus) => ({ structuredContent: { focus } })
	assert.equal(recordFocusMissed(asked, result({ start: 0, end: 10 })), false)
	assert.equal(recordFocusMissed(asked, result(null)), true)
	assert.equal(recordFocusMissed(asked, {}), true)
	assert.equal(recordFocusMissed(asked, result({ start: '0', end: 10 })), true)
	// A whole-record open asked for nothing, so nothing was missed.
	assert.equal(recordFocusMissed({}, result(null)), false)
	assert.equal(recordFocusMissed(null, result(null)), false)
})
