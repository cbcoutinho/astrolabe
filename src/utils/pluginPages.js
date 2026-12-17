// What a plugin's view gets from this page: Nextcloud's look, and the files the
// user picked. Pure, so it is unit-tested.

// The MCP Apps names for Nextcloud's theme variables.
const STYLES = {
	'--color-background-primary': '--color-main-background',
	'--color-background-secondary': '--color-background-hover',
	'--color-background-tertiary': '--color-background-dark',
	'--color-background-danger': '--color-error',
	'--color-background-success': '--color-success',
	'--color-background-warning': '--color-warning',
	'--color-text-primary': '--color-main-text',
	'--color-text-secondary': '--color-text-maxcontrast',
	'--color-text-danger': '--color-text-error',
	'--color-text-success': '--color-text-success',
	'--color-text-warning': '--color-warning-text',
	'--color-border-primary': '--color-border-maxcontrast',
	'--color-border-secondary': '--color-border',
	'--font-sans': '--font-face',
	'--font-text-sm-size': '--font-size-small',
	'--font-text-md-size': '--default-font-size',
	'--border-radius-md': '--border-radius-element',
	'--border-radius-lg': '--border-radius-container',
}
// What that list has no name for (nextcloud_mcp_server/apps/_shared/ui.css).
const OWN_STYLES = {
	'--host-accent': '--color-primary-element',
	'--host-on-accent': '--color-primary-element-text',
	'--host-accent-hover': '--color-primary-element-hover',
	'--host-accent-soft': '--color-primary-element-light',
	'--host-on-accent-soft': '--color-primary-element-light-text',
	'--host-control-height': '--default-clickable-area',
}

/**
 * The host context that gives a view Nextcloud's look.
 *
 * @param {(name: string) => string} read the value of a CSS variable on this page
 * @return {object} part of McpUiHostContext
 */
export function hostStyles(read) {
	const values = (names) => Object.fromEntries(Object.entries(names).map(([k, v]) => [k, read(v).trim()]).filter(([, v]) => v !== ''))
	return { styles: { variables: values(STYLES) }, 'nextcloud-mcp/styles': values(OWN_STYLES) }
}

/**
 * What a view or page needs of the files picked: { path, name, file_id, folder }.
 *
 * @param {Array<object>} nodes @nextcloud/files nodes
 * @return {Array<{ path: string, name: string, file_id: number, folder: boolean }>}
 */
export function pickedFiles(nodes) {
	return nodes
		.map((n) => ({ path: n.path, name: n.basename, file_id: Number(n.fileid ?? n.id), folder: n.type === 'folder' }))
		.filter((f) => Number.isSafeInteger(f.file_id) && f.file_id > 0)
}
