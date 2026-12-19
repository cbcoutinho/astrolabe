// Run: node --test src/utils/theme.test.mjs
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { effectiveTheme, watchColorScheme } from './theme.js'

// A body with these attributes, matching the selectors the helper asks about
// the way Element.matches would.
function body(attrs) {
	return (selector) => selector.split(',').some((part) => {
		const m = part.trim().match(/^\[([\w-]+)(?:\*="([^"]*)")?\]$/)
		assert.ok(m, `unexpected selector ${part}`)
		const [, name, contains] = m
		return name in attrs && (contains === undefined || attrs[name].includes(contains))
	})
}

const SYSTEM_DEFAULT = { 'data-theme-default': '', 'data-themes': 'default' }
const EXPLICIT_LIGHT = { 'data-theme-light': '', 'data-themes': 'light' }

test('an explicit dark theme is dark, whatever the OS prefers', () => {
	for (const prefersDark of [true, false]) {
		assert.equal(effectiveTheme(body({ 'data-theme-dark': '' }), prefersDark), 'dark')
		assert.equal(effectiveTheme(body({ 'data-themes': 'dark-highcontrast' }), prefersDark), 'dark')
	}
})

test('system default follows the OS preference', () => {
	assert.equal(effectiveTheme(body(SYSTEM_DEFAULT), true), 'dark')
	assert.equal(effectiveTheme(body(SYSTEM_DEFAULT), false), 'light')
})

test('an explicit light theme stays light under a dark OS preference', () => {
	assert.equal(effectiveTheme(body(EXPLICIT_LIGHT), true), 'light')
	assert.equal(effectiveTheme(body(EXPLICIT_LIGHT), false), 'light')
})

test('a body with no theme attributes is light', () => {
	assert.equal(effectiveTheme(body({}), true), 'light')
})

function fakeQuery() {
	const listeners = new Set()
	return {
		listeners,
		addEventListener: (type, l) => type === 'change' && listeners.add(l),
		removeEventListener: (type, l) => type === 'change' && listeners.delete(l),
		fire: (matches) => [...listeners].forEach((l) => l({ matches })),
	}
}

test('watchColorScheme reports each change until stopped', () => {
	const query = fakeQuery()
	const seen = []
	const stop = watchColorScheme(query, (dark) => seen.push(dark))
	query.fire(true)
	query.fire(false)
	assert.deepEqual(seen, [true, false])
	stop()
	assert.equal(query.listeners.size, 0)
	query.fire(true)
	assert.deepEqual(seen, [true, false])
	// Stopping twice (an unmount after a failed mount) is harmless.
	stop()
})
