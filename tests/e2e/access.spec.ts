/**
 * SPDX-FileCopyrightText: 2025 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * A revoked share closes the document viewer to the user it was shared with.
 *
 * The viewer reads the file as the user (open_document runs under their
 * token), so Nextcloud's own ACL decides, live, with no dependency on the
 * index. That covers the window between losing access and the next sync
 * purging the stale index entry:
 *
 *   1. admin shares a file with bob    → bob's open_document succeeds
 *   2. admin revokes the share         → bob's open_document fails
 *
 * (Never-had-access is already handled by the MCP query-time ACL prefilter,
 * hence the share-then-revoke shape.)
 *
 * Requires the second user "bob" from app-hooks/31-create-second-user.sh.
 */

import { test, expect } from './fixtures.ts'
import { completeAuthorization } from './helpers/authorize.ts'
import { login } from './helpers/login.ts'

const NC = 'http://localhost:8080'
const ADMIN_AUTH = 'Basic ' + Buffer.from('admin:admin').toString('base64')
const BOB = { user: 'bob', password: 'bobpassword123' }

/** Minimal OCS/WebDAV helpers over Node fetch with admin basic auth. */
async function adminFetch(path: string, init: RequestInit = {}): Promise<Response> {
	return fetch(`${NC}${path}`, {
		...init,
		headers: {
			Authorization: ADMIN_AUTH,
			'OCS-APIRequest': 'true',
			...(init.headers ?? {}),
		},
	})
}

test.describe('Astrolabe access checks', () => {
	test('a shared file is reachable, and denied once the share is revoked', async ({ page }) => {
		test.setTimeout(120_000)

		// 1. admin creates a file and shares it with bob (read-only).
		const fileName = `access-test-${Date.now()}.txt`
		const put = await adminFetch(`/remote.php/dav/files/admin/${fileName}`, {
			method: 'PUT',
			body: 'access check fixture',
		})
		expect(put.ok, `WebDAV PUT failed: ${put.status}`).toBeTruthy()

		const shareRes = await adminFetch('/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json', {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: new URLSearchParams({ path: `/${fileName}`, shareType: '0', shareWith: BOB.user, permissions: '1' }).toString(),
		})
		expect(shareRes.ok, `OCS share create failed: ${shareRes.status}`).toBeTruthy()
		const shareJson = await shareRes.json()
		const shareData = shareJson?.ocs?.data ?? {}
		const shareId = String(shareData.id)
		// item_source / file_source is the numeric Nextcloud fileId.
		const fileId = String(shareData.file_source ?? shareData.item_source ?? '')
		expect(fileId).not.toBe('')

		// 2. Log in as bob, authorize the MCP server, and open the shared file
		// the way the viewer does.
		await login(page, BOB.user, BOB.password)
		await completeAuthorization(page)
		const requestToken = await page.evaluate(() => (window as unknown as { OC?: { requestToken?: string } }).OC?.requestToken ?? '')
		expect(requestToken).not.toBe('')

		// The tool result, or the controller's own error as { status }.
		const openDocument = async (): Promise<{ status: number, isError?: boolean }> => {
			const response = await page.request.post('/apps/astrolabe/api/v1/mcp-app/tools/call', {
				data: { uri: 'ui://nextcloud-mcp/document-viewer.html', name: 'open_document', arguments: { file_id: Number(fileId) } },
				headers: { requesttoken: requestToken },
			})
			return { status: response.status(), ...(response.ok() ? await response.json() : {}) }
		}

		// While shared, bob can open it.
		const allowed = await openDocument()
		expect(allowed.status, 'the viewer must be listed for bob').toBe(200)
		expect(allowed.isError ?? false, 'shared file must open').toBe(false)

		// 3. admin revokes the share.
		const del = await adminFetch(`/ocs/v2.php/apps/files_sharing/api/v1/shares/${shareId}`, { method: 'DELETE' })
		expect(del.ok, `OCS share delete failed: ${del.status}`).toBeTruthy()

		// 4. bob can no longer open it, before the next sync would purge the
		// stale index entry.
		await expect.poll(async () => (await openDocument()).isError ?? false, {
			timeout: 30_000,
			intervals: [2_000],
			message: 'open_document should fail once the share is revoked',
		}).toBe(true)
	})
})
