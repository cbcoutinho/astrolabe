/**
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Real files the MCP server indexes, for specs that run against the real
 * server with nothing stubbed. The server indexes only files carrying its
 * `vector-index` system tag (VECTOR_SYNC_TAG), so a spec uploads a file, tags
 * it, and waits for it to show up in search.
 */

import type { Page } from '@playwright/test'

import { expect } from '@playwright/test'

declare const OC: { requestToken: string }

const NC = 'http://localhost:8080'
const ADMIN_AUTH = 'Basic ' + Buffer.from('admin:admin').toString('base64')
const INDEX_TAG = 'vector-index'

/** A WebDAV request as admin. */
export async function dav(path: string, init: RequestInit): Promise<Response> {
	return fetch(`${NC}/remote.php/dav${path}`, { ...init, headers: { Authorization: ADMIN_AUTH, ...init.headers } })
}

/**
 * The id of the `vector-index` tag, created if the instance has none yet. The
 * server matches the tag by name only; visibility doesn't matter to it, and a
 * visible tag is what a user would apply in Files.
 */
async function indexTagId(): Promise<string> {
	const created = await dav('/systemtags/', {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify({ name: INDEX_TAG, userVisible: true, userAssignable: true }),
	})
	if (created.status === 201) {
		return created.headers.get('Content-Location')!.split('/').pop()!
	}
	expect(created.status, 'the tag exists already').toBe(409)
	const list = await dav('/systemtags/', {
		method: 'PROPFIND',
		headers: { Depth: '1', 'Content-Type': 'application/xml' },
		body: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:id/><oc:display-name/></d:prop></d:propfind>',
	})
	const xml = await list.text()
	const match = [...xml.matchAll(/<oc:id>(\d+)<\/oc:id>\s*<oc:display-name>([^<]*)<\/oc:display-name>/g)]
		.find((m) => m[2] === INDEX_TAG)
	expect(match, 'the existing tag is listed').toBeTruthy()
	return match![1]
}

/** Upload a file to admin's root, tag it for indexing, and return its file id. */
export async function uploadIndexedFile(name: string, body: Buffer, contentType: string): Promise<number> {
	const put = await dav(`/files/admin/${name}`, {
		method: 'PUT',
		headers: { 'Content-Type': contentType },
		body: new Uint8Array(body),
	})
	expect([201, 204]).toContain(put.status)
	const fileId = Number(put.headers.get('OC-FileId')?.replace(/^0*/, '').replace(/oc.*$/, ''))
	expect(fileId).toBeGreaterThan(0)
	const tag = await dav(`/systemtags-relations/files/${fileId}/${await indexTagId()}`, { method: 'PUT' })
	expect([201, 409]).toContain(tag.status)
	return fileId
}

/** Delete a file from admin's root. */
export async function deleteFile(name: string): Promise<void> {
	await dav(`/files/admin/${name}`, { method: 'DELETE' })
}

export interface Hit {
	title?: string
	id: number | string
	doc_type: string
	chunk_index: number
	chunk_start_offset: number
	chunk_end_offset: number
}

/** Search until a result matches, and return the first that does. */
export async function searchUntil(page: Page, query: string, matches: (hit: Hit) => boolean): Promise<Hit> {
	let hit: Hit | undefined
	await expect.poll(async () => {
		const results: Hit[] = await page.evaluate(async (q) => {
			const res = await fetch(`/apps/astrolabe/api/search?${new URLSearchParams({ query: q, algorithm: 'hybrid', limit: '20' })}`, {
				headers: { requesttoken: OC.requestToken },
			})
			return res.ok ? (await res.json()).results ?? [] : []
		}, query)
		hit = results.find(matches)
		return hit !== undefined
	}, { timeout: 240_000, intervals: [5_000] }).toBe(true)
	return hit!
}

/** Search until the server has indexed the file, and return its first passage. */
export async function indexedPassage(page: Page, fileId: number, query: string): Promise<Hit> {
	return searchUntil(page, query, (r) => r.doc_type === 'file' && Number(r.id) === fileId)
}
