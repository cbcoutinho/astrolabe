/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from './fixtures.ts'
import { completeAuthorization } from './helpers/authorize.ts'

/**
 * A subject access request, end to end, on the SAR plugin's own page inside
 * Astrolabe: create it, add a document, share it with another user, redact, and
 * read the archive from Nextcloud.
 *
 * Needs an MCP server with the SAR plugin enabled (which needs the embedding
 * gateway's /v1/ner, stubbed in nextcloud-mcp-server's compose stack). Its menu
 * entry is missing otherwise, and the test skips saying so.
 */

const NC = new URL(process.env.BASE_URL ?? 'http://localhost:8080/index.php/').origin
const AUTH = { Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64') }

async function nc(method: string, path: string, body?: unknown): Promise<Response> {
	return fetch(NC + path, {
		method,
		headers: { ...AUTH, 'OCS-APIRequest': 'true', Accept: 'application/json', 'Content-Type': 'application/json' },
		body: body === undefined ? undefined : JSON.stringify(body),
	})
}

test('a subject access request is collected, shared and redacted', async ({ authenticatedPage: page }) => {
	test.setTimeout(360_000)
	page.setDefaultTimeout(30_000)
	const id = Date.now()
	const name = `SAR-e2e-${id}`
	const colleague = `sar-e2e-${id}`
	const folder = `/remote.php/dav/files/admin/Subject access requests/${name}`

	await completeAuthorization(page)
	await page.goto('/apps/astrolabe')
	const entry = page.locator('.app-navigation-entry__name', { hasText: 'Subject access requests' })
	const available = await entry.waitFor({ timeout: 15_000 }).then(() => true, () => false)
	test.skip(!available, 'MCP server does not offer subject access requests')

	const note = await (await nc('POST', '/index.php/apps/notes/api/v1/notes', {
		title: `Letter re Karen Smith ${id}`,
		content: `Jane Doe met Karen Smith about zorblat${id}. Tom Brown took notes.`,
		category: '',
	})).json()
	const user = await nc('POST', '/ocs/v2.php/cloud/users', { userid: colleague, password: `E2e-${id}-pw!` })
	expect(user.ok).toBe(true)

	try {
		await entry.click()
		await expect(page.getByRole('heading', { name: 'Subject access requests', level: 2 })).toBeVisible()
		const view = page.frameLocator('.mcp-app-shell.page iframe')
		await view.getByRole('button', { name: 'New request' }).click()
		await view.getByLabel(/^Name/).fill(name)
		await view.getByLabel(/^Subject/).fill('Jane Doe')
		await view.getByRole('button', { name: 'Create request' }).click()
		await expect(view.getByRole('heading', { name })).toBeVisible()

		// Steps that can change files ask first, in Nextcloud's own dialog.
		const agree = () => page.getByRole('dialog').getByRole('button', { name: 'Continue' }).click()

		// Search until the note is indexed, then add it.
		const result = view.getByRole('checkbox', { name: new RegExp(`^Select .*${id}`) })
		await expect.poll(async () => {
			await view.getByRole('textbox', { name: 'Search', exact: true }).fill(`zorblat${id}`)
			const responded = page.waitForResponse((r) => r.url().includes('/mcp-app/tools/call'))
			await view.getByRole('button', { name: 'Search', exact: true }).click()
			await responded
			await page.waitForTimeout(500)
			return result.count()
		}, { timeout: 240_000, intervals: [5_000] }).toBe(1)
		await result.check()
		await view.getByRole('button', { name: 'Add 1 selected' }).click()
		await expect(view.getByRole('heading', { name: 'Documents (1)' })).toBeVisible()

		// The plugin opens Nextcloud's own file picker, not one of its own.
		await view.getByRole('button', { name: 'Add files…' }).click()
		const picker = page.getByRole('dialog', { name: /Choose files to add/ })
		await expect(picker).toBeVisible()
		// Closed with its X: Escape from the filter box is the fixme test below.
		await picker.getByRole('button', { name: 'Close', exact: true }).click()
		await expect(picker).toHaveCount(0)

		// Share it: the colleague gets the folder, and loses it again.
		const shares = async () => (await (await nc('GET', '/ocs/v2.php/apps/files_sharing/api/v1/shares')).json())
			.ocs.data.filter((s: { share_with: string }) => s.share_with === colleague)
		await view.getByText('Sharing (only you)').click()
		await view.getByRole('textbox', { name: 'Share with' }).fill(colleague)
		await view.getByRole('button', { name: 'Find', exact: true }).click()
		await view.getByRole('button', { name: `user: ${colleague}` }).click()
		await agree()
		const unshare = view.getByRole('button', { name: `Stop sharing with ${colleague}` })
		await expect(unshare).toBeVisible()
		expect((await shares()).map((s: { path: string }) => s.path)).toEqual([`/Subject access requests/${name}`])
		await unshare.click()
		await agree()
		await expect(unshare).toHaveCount(0)
		expect(await shares()).toEqual([])

		await view.getByRole('button', { name: 'Send for review' }).click()
		await agree()
		await view.getByRole('button', { name: 'Redact and export' }).click()
		await agree()
		await expect(view.getByText(`${name}-v1.zip`).first()).toBeVisible({ timeout: 120_000 })

		const archive = await nc('GET', `${folder}/${name}-v1.zip`)
		expect(archive.ok).toBe(true)
		// Zip entry names are stored uncompressed: the document's filename
		// carries the redacted title.
		const bytes = Buffer.from(await archive.arrayBuffer()).toString('latin1')
		expect(bytes).toContain('documents/001-Letter-re-[PERSON_1]')
		expect(bytes).not.toContain('Karen-Smith')
	} finally {
		await nc('DELETE', `/index.php/apps/notes/api/v1/notes/${note.id}`)
		await nc('DELETE', folder)
		await nc('DELETE', `/ocs/v2.php/cloud/users/${colleague}`)
	}
})

// Escape does not close Nextcloud's file picker while the cursor is in its
// "Filter file list" box, which is where the picker puts it. The cause is in
// @nextcloud/vue 9.15.0 (the latest release): NcModal registers its Escape
// hotkey with useHotKey({ allowInModal: true }) but without allowInInput, and
// useHotKey ignores keys whose target is an <input>. Not an Astrolabe bug.
// TODO: link the nextcloud-libraries/nextcloud-vue issue here, and turn this
// back into test() once a release that fixes it lands (search.spec.ts too).
test.fixme('Escape from the file picker\'s filter box adds nothing and gives the view its focus back', async ({ authenticatedPage: page }) => {
	test.setTimeout(120_000)
	page.setDefaultTimeout(30_000)
	const name = `SAR-e2e-esc-${Date.now()}`
	const folder = `/remote.php/dav/files/admin/Subject access requests/${name}`

	await completeAuthorization(page)
	await page.goto('/apps/astrolabe')
	const entry = page.locator('.app-navigation-entry__name', { hasText: 'Subject access requests' })
	const available = await entry.waitFor({ timeout: 15_000 }).then(() => true, () => false)
	test.skip(!available, 'MCP server does not offer subject access requests')

	try {
		await entry.click()
		const frame = page.locator('.mcp-app-shell.page iframe')
		const view = page.frameLocator('.mcp-app-shell.page iframe')
		await view.getByRole('button', { name: 'New request' }).click()
		await view.getByLabel(/^Name/).fill(name)
		await view.getByLabel(/^Subject/).fill('Jane Doe')
		await view.getByRole('button', { name: 'Create request' }).click()
		await expect(view.getByRole('heading', { name })).toBeVisible()
		const documents = view.getByRole('heading', { name: /^Documents \(\d+\)$/ })
		const before = await documents.textContent()

		await view.getByRole('button', { name: 'Add files…' }).click()
		const picker = page.getByRole('dialog', { name: /Choose files to add/ })
		await expect(picker.getByRole('textbox', { name: 'Filter file list' })).toBeFocused()
		await page.keyboard.press('Escape')
		await expect(picker).toHaveCount(0)
		await expect(documents).toHaveText(before ?? '')

		// The view has the keyboard again: Tab moves focus to one of its controls.
		await expect(frame).toBeFocused()
		await page.keyboard.press('Tab')
		await expect(view.locator(':focus')).toHaveCount(1)
	} finally {
		await nc('DELETE', folder)
	}
})
