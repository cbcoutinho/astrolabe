// Nextcloud's own dialogs, for a plugin's view that asks for them. A view is
// third-party HTML: pluginPages.js checks what it asks for.

import { FilePickerClosed, FilePickerType, getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { pickedFiles } from './pluginPages.js'

let picking = false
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
	// A view must not stack pickers on top of each other.
	if (picking) {
		throw new Error('A file picker is already open')
	}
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
	picking = true
	try {
		return pickedFiles(await picker.build().pickNodes())
	} catch (e) {
		if (e instanceof FilePickerClosed) {
			return []
		}
		throw e
	} finally {
		picking = false
		frame?.focus()
	}
}

/**
 * Show a message the user can't miss.
 *
 * @param {string} text the message
 * @param {boolean} error whether it reports a failure
 */
export function notify(text, error) {
	(error ? showError : showSuccess)(text)
}
