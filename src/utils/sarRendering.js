// How a finished SAR export rendered its documents (ADR-040 on the MCP server):
// PDFs with a text layer keep their original layout, redacted in place; all
// other documents are rendered from text. Pure, so the show/hide rules are
// unit-tested; SarCasePanel.vue only formats the result.

/**
 * A count from the server, or 0 when the key is missing or not a
 * non-negative integer.
 *
 * @param {unknown} value one count from `latest_export.rendering`
 * @return {number}
 */
function count(value) {
	return Number.isInteger(value) && value >= 0 ? value : 0
}

/**
 * The rendering counts to show for a case's latest export, or null to hide
 * the line. Hidden unless the export is done and the server sent a
 * `rendering` object: servers that predate the field omit it, and showing
 * zeros there would be wrong. A key missing from a present object counts as
 * 0. Hidden too when both counts are 0 (every document failed), which the
 * export's "not exported" wording already says.
 *
 * @param {unknown} latestExport the case response's `latest_export`
 * @return {{originalLayout: number, text: number}|null}
 */
export function renderingCounts(latestExport) {
	if (!latestExport || typeof latestExport !== 'object' || latestExport.state !== 'done') {
		return null
	}
	const rendering = latestExport.rendering
	if (!rendering || typeof rendering !== 'object' || Array.isArray(rendering)) {
		return null
	}
	const counts = { originalLayout: count(rendering.original_layout), text: count(rendering.text) }
	return counts.originalLayout + counts.text > 0 ? counts : null
}
