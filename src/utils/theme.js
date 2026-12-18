// The theme this page shows, as an MCP App view's host context names it. Pure,
// so it is unit-tested; the body and the media query come in as arguments.

const DARK = '[data-theme-dark], [data-themes*="dark"]'
// The "system default" theme: dark or light as the OS prefers. An explicit
// light theme sets data-theme-light instead, so it stays light.
const SYSTEM = '[data-theme-default]'

/** The media query that says whether the OS prefers dark. */
export const PREFERS_DARK = '(prefers-color-scheme: dark)'

/**
 * The effective theme: an explicit dark theme, or system default while the OS
 * prefers dark, is dark; anything else is light.
 *
 * @param {(selector: string) => boolean} matches whether the body matches a selector
 * @param {boolean} prefersDark whether the OS prefers dark
 * @return {'dark'|'light'}
 */
export function effectiveTheme(matches, prefersDark) {
	return matches(DARK) || (prefersDark && matches(SYSTEM)) ? 'dark' : 'light'
}

/**
 * Call `onChange` whenever the OS colour scheme changes.
 *
 * @param {Pick<MediaQueryList, 'addEventListener'|'removeEventListener'>} query a MediaQueryList for PREFERS_DARK
 * @param {(prefersDark: boolean) => void} onChange gets the new preference
 * @return {() => void} stops listening; calling it again does nothing
 */
export function watchColorScheme(query, onChange) {
	const listener = (event) => onChange(Boolean(event.matches))
	query.addEventListener('change', listener)
	let stopped = false
	return () => {
		if (!stopped) {
			stopped = true
			query.removeEventListener('change', listener)
		}
	}
}
