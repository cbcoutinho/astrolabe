/*!
 * SPDX-FileCopyrightText: 2026 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The message for a hosted MCP server suspended by the hosting gateway.
 *
 * The API answers such a request with HTTP 402 and `code: 'tenant_suspended'`.
 * Only the admin-only endpoints carry a `reason`; users always get the general
 * message. Every message is fixed here: nothing from the response is shown.
 *
 * @param {object|null|undefined} data response body
 * @param {(app: string, text: string) => string} t the `t` from @nextcloud/l10n
 * @param {object} [options] options
 * @param {boolean} [options.admin] whether the message is for an administrator
 * @return {string|null} the translated message, or null when not a suspension
 */
export function suspensionMessage(data, t, { admin = false } = {}) {
	if (data?.code !== 'tenant_suspended') {
		return null
	}
	if (!admin) {
		return t('astrolabe', 'This service is suspended. Contact your administrator.')
	}
	switch (data.reason) {
		case 'payment_overdue':
			return t('astrolabe', 'This service is suspended because a payment is overdue. Contact whoever manages the subscription.')
		case 'subscription_paused':
			return t('astrolabe', 'This service is suspended because the subscription is paused. Contact whoever manages the subscription.')
		default:
			return t('astrolabe', 'This service is suspended. Contact whoever manages the subscription.')
	}
}
