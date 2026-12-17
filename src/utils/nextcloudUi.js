// Nextcloud's own dialogs, for a plugin's view that asks for them. A view is
// third-party HTML: it gets back only what the user picked.

import { FilePickerClosed, FilePickerType, getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { pickedFiles } from './pluginPages.js'

/** hostCapabilities.experimental key and method prefix (nextcloud_mcp_server/apps/_shared/ui.js). */
export const UI_KEY = 'nextcloud-mcp/ui'
export const UI_CAPABILITY = { pickFiles: {}, openFile: {}, notify: {} }
const MAX_TEXT = 300
// Permission.CREATE in @nextcloud/files.
const PERMISSION_CREATE = 4

/**
 * Nextcloud's file picker.
 *
 * @param {string} title its title
 * @param {'files'|'folders'|'folder'} choose what to choose; 'folder' is one the user can add files to
 * @return {Promise<ReturnType<typeof pickedFiles>>} [] when the user closes it
 */
export async function pickFiles(title, choose) {
	const folders = choose !== 'files'
	const picker = getFilePickerBuilder(title)
		.setMultiSelect(choose !== 'folder')
		.setType(FilePickerType.Choose)
		.allowDirectories(folders)
	if (folders) {
		picker.setMimeTypeFilter(['httpd/unix-directory'])
	}
	if (choose === 'folder') {
		picker.setCanPick((node) => (node.permissions & PERMISSION_CREATE) !== 0)
	}
	// The view's frame keeps the keyboard focus unless it is taken away, and then
	// Tab and Escape never reach the dialog.
	const frame = document.activeElement
	frame?.blur()
	try {
		return pickedFiles(await picker.build().pickNodes())
	} catch (e) {
		if (e instanceof FilePickerClosed) {
			return []
		}
		throw e
	} finally {
		frame?.focus()
	}
}

/**
 * Answer a view's request for one of Nextcloud's dialogs.
 *
 * @param {{ method: string, params?: object }} request the JSON-RPC request
 * @param {string} page the page's title: names who is asking
 * @param {(file: { id: number, title: string }) => void} openFile opens a file in Astrolabe
 * @return {Promise<object>} the JSON-RPC result
 */
export async function answerUiRequest({ method, params = {} }, page, openFile) {
	const text = (value) => (typeof value === 'string' ? value : '').slice(0, MAX_TEXT)
	switch (method) {
		case `${UI_KEY}/pickFiles`:
			return { files: await pickFiles(`${page}: ${text(params.title)}`, ['folders', 'folder'].includes(params.choose) ? params.choose : 'files') }
		case `${UI_KEY}/notify`:
			(params.error === true ? showError : showSuccess)(text(params.text))
			return {}
		case `${UI_KEY}/openFile`:
			if (!Number.isSafeInteger(params.file_id) || params.file_id < 1) {
				throw new Error('file_id must be a positive integer')
			}
			openFile({ id: params.file_id, title: text(params.name) })
			return {}
		default:
			throw new Error(`Method not found: ${text(method)}`)
	}
}
