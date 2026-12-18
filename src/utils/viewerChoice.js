// Which viewer opens a result, and how a link's focus reaches it, decided in
// one place (ADR-0001 §2 and §3). Pure, so the rules are unit-tested; the Vue
// components call these rather than deciding themselves.

/** The viewer's launch tool: its presence in the listing confirms the viewer. */
export const LAUNCH_TOOL = 'open_document'
/** Byte reads; an `offset` argument means they are paged (ADR-043 §5). */
export const BYTES_TOOL = 'read_document_bytes'
/** Text mode for files other than PDFs and images (ADR-043 §5). */
export const TEXT_TOOL = 'read_document_text'
/** The record viewer's launch tool (nextcloud-mcp-server 0.237.0+, ADR-043 §10). */
export const RECORD_TOOL = 'open_record'
/**
 * The doc types open_record opened as of 0.237.0: what the page assumes when
 * the server publishes no `doc_type` enum. Newer servers publish theirs
 * (PageController's `mcpRecordDocTypes`), and recordTypes() reads it, so a
 * type such as `collective_page` opens in the record viewer only when the
 * server lists it. Calendar is not indexed, so it is not one of them.
 */
export const RECORD_TYPES = new Set(['note', 'deck_card', 'news_item', 'mail_message'])

/**
 * The doc types open_record opens, from its `doc_type` enum as the page's
 * initial state carries it: a list of strings. Anything else (null for a
 * server that publishes no enum) is the 0.237.0 default.
 *
 * @param {unknown} raw the `mcpRecordDocTypes` initial state
 * @return {Set<string>}
 */
export function recordTypes(raw) {
	return Array.isArray(raw) ? new Set(raw.filter((t) => typeof t === 'string')) : RECORD_TYPES
}

/** The views McpAppHost embeds, one per launch tool. */
export const DOCUMENT_VIEW_URI = 'ui://nextcloud-mcp/document-viewer.html'
export const RECORD_VIEW_URI = 'ui://nextcloud-mcp/record-viewer.html'

/**
 * The largest PDF an unpaged server reads: `MAX_BYTES` in nextcloud-mcp-server's
 * server/document_viewer.py (as of commit 97043539). No schema publishes it.
 * It only matters for servers without paged reads, so it never needs to track
 * later changes.
 */
export const UNPAGED_PDF_LIMIT = 25 * 1024 * 1024

/**
 * The listing from initial state as name => Set of argument names. Accepts the
 * object PageController sends ({ name: [args] }) and a bare list of names.
 * Anything else is an empty listing.
 *
 * @param {unknown} raw the `mcpAppTools` initial state
 * @return {Map<string, Set<string>>}
 */
export function listing(raw) {
	const tools = new Map()
	if (Array.isArray(raw)) {
		for (const name of raw) {
			if (typeof name === 'string') {
				tools.set(name, new Set())
			}
		}
		return tools
	}
	if (raw && typeof raw === 'object') {
		for (const [name, params] of Object.entries(raw)) {
			tools.set(name, new Set(Array.isArray(params) ? params.filter((p) => typeof p === 'string') : []))
		}
	}
	return tools
}

/**
 * Whether a tool is listed and takes an argument.
 *
 * @param {Map<string, Set<string>>} tools from listing()
 * @param {string} tool tool name
 * @param {string} param argument name
 * @return {boolean}
 */
function takes(tools, tool, param) {
	return tools.get(tool)?.has(param) === true
}

function mimeType(result) {
	const mime = result?.metadata?.mime_type ?? result?.mime_type
	return typeof mime === 'string' ? mime.toLowerCase() : ''
}

function path(result) {
	const p = result?.metadata?.path
	return typeof p === 'string' ? p : ''
}

function isPdf(result) {
	return mimeType(result) === 'application/pdf' || /\.pdf$/i.test(path(result))
}

/**
 * The file's size in bytes, when the result carries one (Deck #1765).
 *
 * @param {object} result a search result
 * @return {number|null}
 */
function size(result) {
	const s = result?.metadata?.size
	return Number.isSafeInteger(s) && s >= 0 ? s : null
}

/**
 * Which viewer opens a search result. First match wins:
 *
 * 1. non-file → record viewer, when it is listed and opens that doc type
 *    (its `doc_type` enum, see recordTypes())
 * 2. image hit → app viewer, when it is listed with paged byte reads
 * 3. PDF → app viewer, when it is listed, unless the PDF is over the unpaged
 *    limit and the server reads bytes unpaged
 * 4. other file → app viewer, when it is listed with text mode
 * 5. anything else → native: no viewer opens it, and the result opens in its
 *    own Nextcloud app (Files, Notes, Deck, …)
 *
 * Native is also where every result goes when the listing failed or the
 * server predates the viewers (ADR-0001 §2); there is no in-app fallback.
 *
 * @param {object} result a search result (or the minimal one a link builds)
 * @param {Map<string, Set<string>>} tools from listing()
 * @param {Set<string>} [records] the doc types open_record opens, from recordTypes()
 * @return {'app'|'record'|'native'}
 */
export function chooseViewer(result, tools, records = RECORD_TYPES) {
	if (result?.doc_type !== 'file') {
		return tools.has(RECORD_TOOL) && records.has(result?.doc_type) ? 'record' : 'native'
	}
	if (!tools.has(LAUNCH_TOOL)) {
		return 'native'
	}
	const paged = takes(tools, BYTES_TOOL, 'offset')
	if (result.metadata?.match === 'image') {
		return paged ? 'app' : 'native'
	}
	if (isPdf(result)) {
		const bytes = size(result)
		return !paged && bytes !== null && bytes > UNPAGED_PDF_LIMIT ? 'native' : 'app'
	}
	return tools.has(TEXT_TOOL) ? 'app' : 'native'
}

/**
 * The focus the app viewer opens with (§3):
 *
 * - offsets, when open_document takes them (ADR-043 §5);
 * - otherwise chunk_index, which open_document has taken since the POC;
 * - otherwise nothing: the document opens unfocused.
 *
 * @param {{ chunkStart?: number|null, chunkEnd?: number|null, chunkIndex?: number|null }} target what the link or result carries
 * @param {Map<string, Set<string>>} tools from listing()
 * @return {{ chunk_start: number, chunk_end: number }|{ chunk_index: number }|{}}
 */
export function appFocus({ chunkStart = null, chunkEnd = null, chunkIndex = null } = {}, tools) {
	const hasOffsets = Number.isSafeInteger(chunkStart) && Number.isSafeInteger(chunkEnd)
	if (hasOffsets && takes(tools, LAUNCH_TOOL, 'chunk_start') && takes(tools, LAUNCH_TOOL, 'chunk_end')) {
		return { chunk_start: chunkStart, chunk_end: chunkEnd }
	}
	if (Number.isSafeInteger(chunkIndex)) {
		return { chunk_index: chunkIndex }
	}
	return {}
}

/**
 * The focus the record viewer opens with: a passage's offsets, which
 * open_record always takes, or nothing for the whole record.
 *
 * @param {{ chunkStart?: number|null, chunkEnd?: number|null }} target what the link or result carries
 * @return {{ chunk_start: number, chunk_end: number }|{}}
 */
export function recordFocus({ chunkStart = null, chunkEnd = null } = {}) {
	return Number.isSafeInteger(chunkStart) && Number.isSafeInteger(chunkEnd) && chunkStart >= 0 && chunkEnd >= chunkStart
		? { chunk_start: chunkStart, chunk_end: chunkEnd }
		: {}
}

/**
 * A non-negative integer written as plain digits, or null.
 *
 * @param {string|null} value a query parameter
 * @return {number|null}
 */
function digits(value) {
	if (typeof value !== 'string' || !/^\d{1,15}$/.test(value)) {
		return null
	}
	return Number(value)
}

/**
 * A legacy chunk link (`?doc_type&doc_id&chunk_start&chunk_end[&chunk_index]…`)
 * or the `?app_file_id=N[&chunk_index=M]` alias, read strictly: ids and
 * offsets must be plain digits, so `12abc` or `-1` is not a link. An invalid
 * optional `chunk_index` is dropped rather than failing the link.
 *
 * @param {URLSearchParams} params the page's query
 * @return {{ kind: 'chunk', docType: string, docId: number, chunkStart: number, chunkEnd: number, chunkIndex: number|null }
 *   | { kind: 'file', fileId: number, chunkIndex: number|null, view: string|null }
 *   | null}
 */
export function parseLink(params) {
	const chunkIndex = digits(params.get('chunk_index'))
	const fileId = digits(params.get('app_file_id'))
	if (fileId !== null) {
		// `app_view`: a server-advertised view to open the file in (ADR-044 §3).
		const view = params.get('app_view')
		return { kind: 'file', fileId, chunkIndex, view: typeof view === 'string' && /^ui:\/\/[^\s"<>]{1,507}$/.test(view) ? view : null }
	}
	const docType = params.get('doc_type')
	const docId = digits(params.get('doc_id'))
	const chunkStart = digits(params.get('chunk_start'))
	const chunkEnd = digits(params.get('chunk_end'))
	if (!docType || docId === null || chunkStart === null || chunkEnd === null || chunkEnd < chunkStart) {
		return null
	}
	return { kind: 'chunk', docType, docId, chunkStart, chunkEnd, chunkIndex }
}

/**
 * Whether the app viewer was given offsets and the server resolved them to no
 * chunk: `open_document` echoes the focused chunk as `focus_chunk`, absent or
 * null when the offsets matched no indexed chunk (ADR-043 §5).
 *
 * Only offsets count. A `chunk_index` is not resolved against the index, and
 * a server without offset support was never sent offsets, so neither can
 * show a false "not found".
 *
 * @param {object} focus the arguments appFocus() returned
 * @param {unknown} result the open_document CallToolResult
 * @return {boolean}
 */
export function focusMissed(focus, result) {
	const asked = Boolean(focus) && typeof focus === 'object' && 'chunk_start' in focus
	return asked && !Number.isSafeInteger(result?.structuredContent?.focus_chunk)
}

/**
 * The same for the record viewer: `open_record` answers `focus` as
 * `{ start, end }` in the record's live text, or null when the offsets
 * matched no indexed passage (ADR-043 §10).
 *
 * @param {object} focus the arguments recordFocus() returned
 * @param {unknown} result the open_record CallToolResult
 * @return {boolean}
 */
export function recordFocusMissed(focus, result) {
	const asked = Boolean(focus) && typeof focus === 'object' && 'chunk_start' in focus
	const found = result?.structuredContent?.focus
	return asked && !(found && typeof found === 'object' && Number.isSafeInteger(found.start) && Number.isSafeInteger(found.end))
}

/**
 * The launch entries from initial state (PageController's `mcpLaunchEntries`,
 * ViewTools::launchEntries()): server-advertised views beyond the built-in
 * ones, such as a plugin's redaction viewer (ADR-044 §3): a `file_action`
 * opens a file in the view, a `navigation` entry is a page of its own in the
 * app's navigation. Anything malformed is dropped, so a bad entry offers
 * nothing. `icon` is the server's icon name, or '' (NAV_ICONS picks).
 *
 * @param {unknown} raw the initial state
 * @return {Array<{ uri: string, tool: string, placement: string, label: string, icon: string, mimeTypes: Set<string> }>}
 */
export function launchEntries(raw) {
	if (!Array.isArray(raw)) {
		return []
	}
	return raw.filter((e) => e && typeof e === 'object'
		&& (e.placement === 'file_action' || e.placement === 'navigation')
		&& typeof e.uri === 'string' && e.uri.startsWith('ui://')
		&& typeof e.tool === 'string' && e.tool !== ''
		&& typeof e.label === 'string' && e.label !== ''
		&& Array.isArray(e.mime_types))
		.map((e) => ({
			uri: e.uri,
			tool: e.tool,
			placement: e.placement,
			label: e.label,
			icon: typeof e.icon === 'string' ? e.icon : '',
			mimeTypes: new Set(e.mime_types.filter((m) => typeof m === 'string').map((m) => m.toLowerCase())),
		}))
}

/**
 * The launch entries a search result offers: a file hit with an id, whose
 * MIME type an entry applies to (a .pdf path counts as application/pdf, as in
 * chooseViewer()). Image hits have no file to open as such and get none.
 *
 * @param {object} result a search result
 * @param {ReturnType<typeof launchEntries>} entries from launchEntries()
 * @return {ReturnType<typeof launchEntries>}
 */
export function launchesFor(result, entries) {
	if (result?.doc_type !== 'file' || result.metadata?.match === 'image'
		|| !/^\d{1,15}$/.test(String(result.id)) || Number(result.id) < 1) {
		return []
	}
	const mime = isPdf(result) ? 'application/pdf' : mimeType(result)
	return entries.filter((e) => e.placement === 'file_action' && e.mimeTypes.has(mime))
}
