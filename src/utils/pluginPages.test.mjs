import assert from 'node:assert/strict'
import { test } from 'node:test'
import { answerUiRequest, hostStyles, pickedFiles, UI_KEY } from './pluginPages.js'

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

const calls = []
const dialogs = {
	pickFiles: async (title, choose) => {
		calls.push(['pick', title, choose])
		return []
	},
	notify: (text, error) => calls.push(['notify', text, error]),
	openFile: (file) => calls.push(['open', file]),
}
const ask = (method, params) => answerUiRequest({ method: `${UI_KEY}/${method}`, params }, 'Page', dialogs)

test('a view gets only known methods, with checked arguments', async () => {
	calls.length = 0
	await ask('pickFiles', { title: 'x'.repeat(400), choose: 'everything' })
	await ask('pickFiles', { title: 7, choose: 'folder' })
	await ask('notify', { text: 'done', error: 'yes' })
	await ask('notify', { text: 'failed', error: true })
	await ask('openFile', { file_id: 9, name: { not: 'text' } })
	assert.deepEqual(calls, [
		['pick', `Page: ${'x'.repeat(300)}`, 'files'],
		['pick', 'Page: ', 'folder'],
		['notify', 'done', false],
		['notify', 'failed', true],
		['open', { id: 9, title: '' }],
	])
})

test('a file id must be a positive integer', async () => {
	for (const fileId of [0, -1, 1.5, '9', Number.NaN, undefined]) {
		await assert.rejects(ask('openFile', { file_id: fileId }), /positive integer/)
	}
	await assert.rejects(answerUiRequest({ method: 'tools/call' }, 'Page', dialogs), /Method not found/)
})
