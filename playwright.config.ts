/**
 * SPDX-FileCopyrightText: 2025 Astrolabe contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineConfig, devices } from '@playwright/test'

/**
 * Playwright configuration for Astrolabe E2E tests.
 *
 * Uses docker-compose to start Nextcloud + MCP server infrastructure.
 * See tests/e2e/start-server.js for the server lifecycle management.
 */
export default defineConfig({
	testDir: './tests/e2e',
	testMatch: '**/*.spec.ts',

	// Prevent test.only from landing in CI
	forbidOnly: !!process.env.CI,

	// Retry on CI only
	retries: process.env.CI ? 1 : 0,

	// Serial on CI (single docker-compose stack), parallel locally
	workers: process.env.CI ? 1 : undefined,

	// CI: blob (mergeable), dot (quick logs), github (PR annotations), html
	// (playwright-report/, uploaded with the e2e report artifact)
	// Local: html report with traces
	// Both: screenshot evidence page, e2e-evidence/e2e-screenshots.html
	reporter: process.env.CI
		? [['blob'], ['dot'], ['github'], ['html', { outputFolder: 'playwright-report', open: 'never' }], ['./tests/e2e-reporter/screenshot-reporter.mjs']]
		: [['html'], ['./tests/e2e-reporter/screenshot-reporter.mjs']],

	use: {
		baseURL: process.env.BASE_URL ?? 'http://localhost:8080/index.php/',
		trace: 'on-first-retry',
		screenshot: 'only-on-failure',
	},

	projects: [
		{
			name: 'chromium',
			use: {
				...devices['Desktop Chrome'],
			},
		},
	],

	webServer: {
		// Starts docker-compose with Nextcloud + MCP server
		command: 'node tests/e2e/start-server.js',
		// Poll MCP health endpoint — this is the last service to start
		// (depends on Nextcloud being healthy first)
		url: 'http://localhost:8000/health/ready',
		reuseExistingServer: !process.env.CI,
		stderr: 'pipe',
		stdout: 'pipe',
		// Allow up to 15 minutes for containers to start. Nextcloud's first-run
		// install plus the MCP server startup can take well over 5 minutes on a
		// cold CI runner (the MCP server only starts once Nextcloud is healthy).
		timeout: 15 * 60 * 1000,
	},
})
