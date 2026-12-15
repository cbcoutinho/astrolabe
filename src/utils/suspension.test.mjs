// Run: node --test src/utils/suspension.test.mjs
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { suspensionMessage } from './suspension.js'

// Stand-in translator that marks the text, so the tests see it went through t().
const t = (app, text) => `[${app}] ${text}`

const USER = '[astrolabe] This service is suspended. Contact your administrator.'
const ADMIN = '[astrolabe] This service is suspended. Contact whoever manages the subscription.'
const reasons = ['payment_overdue', 'subscription_paused', 'something_else', null, undefined, 42]

test('users get the general message whatever the reason', () => {
	for (const reason of reasons) {
		assert.equal(suspensionMessage({ code: 'tenant_suspended', reason }, t), USER)
		assert.equal(suspensionMessage({ code: 'tenant_suspended', reason }, t, { admin: false }), USER)
	}
	assert.equal(suspensionMessage({ code: 'tenant_suspended' }, t), USER)
})

test('administrators get the message for a known reason', () => {
	assert.equal(
		suspensionMessage({ code: 'tenant_suspended', reason: 'payment_overdue' }, t, { admin: true }),
		'[astrolabe] This service is suspended because a payment is overdue. Contact whoever manages the subscription.',
	)
	assert.equal(
		suspensionMessage({ code: 'tenant_suspended', reason: 'subscription_paused' }, t, { admin: true }),
		'[astrolabe] This service is suspended because the subscription is paused. Contact whoever manages the subscription.',
	)
})

test('administrators get the general message for a missing or unknown reason', () => {
	assert.equal(suspensionMessage({ code: 'tenant_suspended' }, t, { admin: true }), ADMIN)
	for (const reason of ['something_else', null, 42, { text: 'x' }]) {
		assert.equal(suspensionMessage({ code: 'tenant_suspended', reason }, t, { admin: true }), ADMIN)
	}
})

test('null for any other body', () => {
	for (const data of [null, undefined, {}, { code: 'search_timeout' }, { error: 'tenant_suspended' }, { code: 'TENANT_SUSPENDED' }]) {
		assert.equal(suspensionMessage(data, t), null)
		assert.equal(suspensionMessage(data, t, { admin: true }), null)
	}
})
