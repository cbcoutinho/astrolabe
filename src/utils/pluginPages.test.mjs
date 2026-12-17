import assert from 'node:assert/strict'
import { test } from 'node:test'
import { hostStyles, pickedFiles } from './pluginPages.js'

test('styles leave out what the theme does not define', () => {
	const theme = { '--color-main-text': ' #222 ', '--color-primary-element': '#00679e' }
	assert.deepEqual(hostStyles((n) => theme[n] ?? ''), {
		styles: { variables: { '--color-text-primary': '#222' } },
		'nextcloud-mcp/styles': { '--host-accent': '#00679e' },
	})
})

test('a picked node without a usable id is dropped', () => {
	assert.deepEqual(pickedFiles([{ path: '/a/b.txt', basename: 'b.txt', fileid: 5, type: 'file' }, { path: '/c', basename: 'c', type: 'folder' }]), [{ path: '/a/b.txt', name: 'b.txt', file_id: 5, folder: false }])
})
