// Run: node --test src/utils/sarRendering.test.mjs
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { renderingCounts } from './sarRendering.js'

const done = (extra) => ({ state: 'done', total: 3, processed: 3, failed: 0, ...extra })

test('hidden when the server predates rendering counts (key absent)', () => {
	assert.equal(renderingCounts(done({})), null)
})

test('hidden when rendering is null', () => {
	assert.equal(renderingCounts(done({ rendering: null })), null)
})

test('shown with both counts when the object is complete', () => {
	assert.deepEqual(
		renderingCounts(done({ rendering: { original_layout: 2, text: 1 } })),
		{ originalLayout: 2, text: 1 },
	)
})

test('a key missing from a present object counts as 0', () => {
	assert.deepEqual(renderingCounts(done({ rendering: { original_layout: 3 } })), { originalLayout: 3, text: 0 })
	assert.deepEqual(renderingCounts(done({ rendering: { text: 3 } })), { originalLayout: 0, text: 3 })
})

test('hidden while the export is running or after it failed', () => {
	for (const state of ['running', 'failed', undefined]) {
		assert.equal(renderingCounts({ state, rendering: { original_layout: 1, text: 1 } }), null)
	}
})

test('hidden when no document was exported (both counts 0)', () => {
	assert.equal(renderingCounts(done({ rendering: { original_layout: 0, text: 0 } })), null)
	assert.equal(renderingCounts(done({ rendering: {} })), null)
})

test('never yields a non-number for malformed input', () => {
	const inputs = [undefined, null, 'done', 42, [], { state: 'done', rendering: [] }, done({ rendering: 'x' }), done({ rendering: { original_layout: '2', text: 1.5 } }), done({ rendering: { original_layout: -1, text: null } }), done({ rendering: { original_layout: NaN, text: 2 } })]
	for (const input of inputs) {
		const result = renderingCounts(input)
		if (result !== null) {
			assert.ok(Number.isInteger(result.originalLayout) && result.originalLayout >= 0)
			assert.ok(Number.isInteger(result.text) && result.text >= 0)
		}
	}
	assert.deepEqual(renderingCounts(done({ rendering: { original_layout: NaN, text: 2 } })), { originalLayout: 0, text: 2 })
})
