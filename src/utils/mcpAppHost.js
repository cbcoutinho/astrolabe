// Decisions the MCP App host makes, kept pure so they can be unit-tested
// (ADR-0001 §5, rollout step 1).

import { LAUNCH_TOOL, listing } from './viewerChoice.js'

/** The launch tool whose presence in the server's listing confirms the viewer. */
export const VIEWER_LAUNCH_TOOL = LAUNCH_TOOL

/**
 * The capabilities the host advertises in its ui/initialize result: only what
 * is wired up. `message` and `updateModelContext` feed the agent, so they are
 * advertised only when it is available. `serverResources` is never advertised:
 * there is no resource-read proxy with a URI allowlist.
 *
 * `updateModelContext` is also left out when the view has no file to store the
 * context against (`modelContext: false`, the record viewer).
 *
 * @param {{ agentAvailable?: unknown, modelContext?: boolean }} flags what this page knows about the instance and view
 * @return {object} McpUiHostCapabilities
 */
export function hostCapabilities({ agentAvailable, modelContext = true } = {}) {
	const caps = { openLinks: {}, serverTools: {} }
	if (agentAvailable === true) {
		caps.message = { text: {} }
		if (modelContext !== false) {
			caps.updateModelContext = { text: {} }
		}
	}
	return caps
}

/**
 * The OCS capability astrolabe.assistant.agent_available, read from the
 * capabilities object Nextcloud puts in a page's initial state. Anything but
 * an explicit `true` (missing state, another app's page, a malformed value)
 * means no agent, so the host does not advertise `message`.
 *
 * @param {unknown} capabilities the core `capabilities` initial state
 * @return {boolean}
 */
export function agentAvailableFrom(capabilities) {
	return capabilities?.astrolabe?.assistant?.agent_available === true
}

/**
 * Whether the server's listing for the viewer confirms its launch tool.
 * Anything else (no listing, a failed one, an empty one) is "not listed", so
 * the page opens results in their own apps.
 *
 * @param {unknown} tools the `mcpAppTools` initial state (name => argument
 *   names, or a list of names)
 * @return {boolean}
 */
export function isViewerListed(tools) {
	return listing(tools).has(VIEWER_LAUNCH_TOOL)
}

// Upstream wording for a file that is gone, or that this user may no longer
// read. WebDAV answers 404 for a file the user lost access to as well, so
// both read as "gone" unless the refusal is explicit.
const FORBIDDEN = /\b403\b|forbidden|permission denied|access denied|not permitted|no access|not allowed/i
const NOT_FOUND = /\b404\b|not found|does not exist|no longer exists|no such file/i

/**
 * What kind of failure opening a document hit, so the host can show a
 * friendly message instead of raw upstream text.
 *
 * - `unreachable`: McpAppController answered 503 (the MCP server could not be
 *   reached); its `error` is the user-facing sentence from McpClientFactory.
 * - `forbidden` / `not_found`: the file is no longer readable or no longer
 *   there (HTTP 404, or the wording of a tool error result's text).
 * - `host`: any other HTTP error from McpAppController, whose `error` is
 *   already written for users; its wording is never classified.
 * - `other`: anything else, such as an unrecognised tool error.
 *
 * @param {{ status?: unknown, error?: unknown, text?: unknown }} failure an HTTP
 *   status and body error, or the text of a tool result with `isError: true`
 * @return {'unreachable'|'forbidden'|'not_found'|'host'|'other'}
 */
export function failureKind({ status, error, text } = {}) {
	if (status === 503) {
		return 'unreachable'
	}
	if (status === 404) {
		return 'not_found'
	}
	// Any other HTTP error comes from McpAppController itself, whose messages
	// are written for users and never carry upstream text. Its 403s mean "tool
	// not available to this view", not a lost file, so the wording below is not
	// matched against them.
	if (Number.isInteger(status)) {
		return typeof error === 'string' && error !== '' ? 'host' : 'other'
	}
	const raw = typeof text === 'string' ? text : ''
	// Checked before NOT_FOUND: an explicit refusal is the more precise answer.
	if (FORBIDDEN.test(raw)) {
		return 'forbidden'
	}
	if (NOT_FOUND.test(raw)) {
		return 'not_found'
	}
	return 'other'
}

/**
 * The text of a tool result's content blocks, for classifying an error result.
 *
 * @param {unknown} result a CallToolResult
 * @return {string}
 */
export function resultText(result) {
	const content = result && typeof result === 'object' ? result.content : null
	if (!Array.isArray(content)) {
		return ''
	}
	return content.filter((c) => c && typeof c.text === 'string').map((c) => c.text).join('\n')
}

/** Longest summary the host shows (C5); the server never sends a longer one. */
const MAX_SUMMARY = 200

/**
 * What the host asks the person when a call answers 409 (C0.1).
 *
 * - `{ ask: true, title, summary }`: show the dialog. `summary` is the MCP
 *   server's one-line description of a person-confirmed change ('' for an
 *   ordinary write), taken only from the host's own API answer, never from
 *   the view. It is plain text: the caller must render it as text (the
 *   Nextcloud dialog's `text`, `window.confirm`), never as HTML, and must not
 *   HTML-escape it first (`t(…, { escape: false })`), or markup would show as
 *   entities.
 * - `{ ask: false, error }`: refuse without a Continue button, as for
 *   `summary_unavailable`, or for a 409 that asks nothing.
 *
 * @param {unknown} data the 409 response body
 * @param {string} name the tool name, when the answer has no title
 * @return {{ ask: true, title: string, summary: string } | { ask: false, error: string }}
 */
export function confirmationPrompt(data, name) {
	const body = data && typeof data === 'object' ? data : {}
	const error = typeof body.error === 'string' && body.error !== '' ? body.error : 'This change cannot be confirmed.'
	if (body.confirm !== true) {
		return { ask: false, error }
	}
	const title = typeof body.title === 'string' && body.title !== '' ? body.title : name
	return { ask: true, title, summary: plainLine(body.summary) }
}

/**
 * One line of text: control characters (line breaks included) become spaces,
 * and it is cut to the summary's maximum. Markup is left as it is: it is text.
 *
 * @param {unknown} value the text to clean
 * @return {string}
 */
export function plainLine(value) {
	if (typeof value !== 'string') {
		return ''
	}
	let spaced = ''
	let inControlRun = false
	for (const c of value) {
		const control = isControl(c)
		if (!control) {
			spaced += c
		} else if (!inControlRun) {
			spaced += ' '
		}
		inControlRun = control
	}
	return Array.from(spaced.trim()).slice(0, MAX_SUMMARY).join('')
}

/**
 * Whether a character is a C0 or C1 control character or a line or paragraph
 * separator: the characters a one-line summary must not contain.
 *
 * @param {string} c one character
 * @return {boolean}
 */
function isControl(c) {
	const code = c.codePointAt(0) ?? 0
	return code <= 0x1f || (code >= 0x7f && code <= 0x9f) || code === 0x2028 || code === 0x2029
}
