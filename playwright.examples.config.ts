/**
 * SPDX-FileCopyrightText: 2025 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineConfig, devices } from '@playwright/test'

/**
 * Playwright configuration for the **example-stack** E2E lanes.
 *
 * Runs tests/e2e-examples against one of the stacks under examples/
 * (external-idp-authelia or external-idp-authentik), chosen by EXAMPLE_IDP.
 * The workflow starts the stack itself (docker compose in the example's
 * directory), so there is no webServer here.
 *
 * The examples use the hostnames nc.astrolabe.test and auth.astrolabe.test so
 * that the OIDC issuer is the same for the browser and the containers. Rather
 * than editing /etc/hosts, Chromium maps both to 127.0.0.1, and the specs make
 * their HTTP calls from inside the page so they use the same mapping.
 *
 *   EXAMPLE_IDP=authelia npx playwright test --config playwright.examples.config.ts
 */
export default defineConfig({
	testDir: './tests/e2e-examples',
	testMatch: '**/*.spec.ts',

	forbidOnly: !!process.env.CI,
	retries: process.env.CI ? 1 : 0,
	workers: 1,

	reporter: process.env.CI
		? [['blob'], ['dot'], ['github'], ['html', { outputFolder: 'playwright-report', open: 'never' }], ['./tests/e2e-reporter/screenshot-reporter.mjs']]
		: [['list'], ['./tests/e2e-reporter/screenshot-reporter.mjs']],

	use: {
		baseURL: 'http://nc.astrolabe.test:8080/index.php/',
		// The Authelia example serves OIDC over https with a self-signed CA.
		ignoreHTTPSErrors: true,
		trace: 'on-first-retry',
		screenshot: 'only-on-failure',
		launchOptions: {
			args: ['--host-resolver-rules=MAP nc.astrolabe.test 127.0.0.1, MAP auth.astrolabe.test 127.0.0.1'],
		},
	},

	projects: [
		{
			name: 'chromium',
			use: { ...devices['Desktop Chrome'] },
		},
	],
})
