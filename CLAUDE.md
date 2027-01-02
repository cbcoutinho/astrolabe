# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with
code in this repository.

## Repo shape

This repo (`cbcoutinho/astrolabe`) houses **four deployable artifacts** plus a
white-label variant:

```
lib/, src/, appinfo/, templates/   Astrolabe Nextcloud app (PHP + Vue) — the primary artifact
website/                           Next.js static marketing site → GitHub Pages (astrolabecloud.com)
docs/                              Fumadocs (Next.js) docs site → Vercel (docs.astrolabecloud.com)
branding-scoutai.json, scoutai.css "ScoutAI" white-label build of the Nextcloud app
adr/                               Astrolabe ADRs: decisions only this app can make (ADR-0001…; four digits, distinct from nextcloud-mcp-server's ADR-0xx)
```

**The Astrolabe Nextcloud app** (repo root) is the management UI + native search
integration for the `nextcloud-mcp-server` backend. PHP lives under `lib/`
(namespace `OCA\Astrolabe\`), the Vue/JS frontend under `src/` (`App.vue`,
`adminSettings.js`, `personalSettings.js`, `components/`), built with Vite. App
manifest: `appinfo/info.xml` + `appinfo/routes.php`. Requires **Nextcloud 33+**
and **PHP 8.2+**; published to the Nextcloud App Store via the release workflows.

### API surface

- **Provides** an HTTP API at `/apps/astrolabe/api/v1/*` (search, webhooks,
  visualization, `background-sync/credentials/{userId}`, …) and OCS capabilities
  (`OCA\Astrolabe\Capabilities`, e.g.
  `astrolabe.semantic_search.enabled_doc_types`). `openapi.json` at the repo root
  documents the surface.
- **Consumes** the MCP server's `/api/v1/*` API via
  `lib/Service/McpServerClient.php`.

## Commands

### Nextcloud app (PHP + Vue, repo root)

```bash
composer install
composer run test:unit          # PHPUnit unit suite (tests/unit/phpunit.xml)
composer run test:contract      # Pact contract suite (tests/contract/phpunit.xml)
composer run psalm              # static analysis (psalm.xml + psalm-baseline.xml)
composer run cs:check           # PHP-CS-Fixer (cs:fix to apply)
composer run rector             # Rector
composer run openapi            # regenerate openapi.json

npm ci
npm run build                   # vite build (dev: npm run dev / npm run watch)
npm run lint                    # eslint src
npm run test:unit               # node --test over src/**/*.test.mjs + tests/e2e-reporter/**/*.test.mjs
npm run stylelint
npm run test:e2e                # Playwright e2e (playwright.config.ts); test:e2e:ui for the UI
```

### website/ and docs/

`website/` is a static Next.js export deployed to GitHub Pages (dev server on
:3001); `docs/` is a Fumadocs Next.js app deployed on Vercel (dev server on
:3002). Each has its own `package.json`; they're path-scoped in CI
(`landing-pages.yml`, `docs.yml`).

## Testing

**Read `tests/README.md` before adding tests.** It has the tier costs, the
rule for which tier a test belongs in, e2e and unit-speed rules, the Eris
traps behind the rules below, and how to benchmark the suite. The short form:
push every check to the cheapest tier that catches the bug. Logic, parsing and
validation go in unit tests (properties for input families). Our wire format
with the MCP server goes in Pact. Only behaviour that needs a real Nextcloud +
MCP server goes in e2e, one flow per feature. Every e2e spec runs in every CI
lane (IdP mode × Nextcloud version), each taking minutes, while the whole unit
tier takes about a second.

Three suites, all under `tests/`:

- **Unit** — PHPUnit, `tests/unit/` (namespace `OCA\Astrolabe\Tests\Unit\`), run
  via `composer run test:unit`. Mocked service/controller/listener tests.
- **Contract (Pact, ADR-029)** — `tests/contract/` (namespace
  `OCA\Astrolabe\Tests\Contract\`), `composer run test:contract`, uses
  `pact-foundation/pact-php` (needs `ext-ffi`). Astrolabe plays **both** roles:
  - **consumer** of `nextcloud-mcp-server`'s `/api/v1/*`
    (`Consumer/McpServerClientPactTest.php`), and
  - **provider** of its own credentials-status API + OCS capabilities
    (`Provider/CredentialsPactVerifyTest.php`).
  The homelab Pact broker is Tailscale-only (`pact-broker.internal.coutinho.io`);
  tests skip when `PACT_BROKER`/creds are unset. See `tests/contract/README.md`.
- **E2E** — Playwright, `tests/e2e/` (`playwright.config.ts`), `npm run test:e2e`,
  runs against a real Nextcloud + MCP server via `tests/e2e/docker-compose.yml`.
  A UI change adds or extends an e2e spec that attaches a named screenshot of
  the changed view with `snap(page, testInfo, name)` (from `tests/e2e/fixtures.ts`
  or `tests/e2e/helpers/screenshot.ts`), one or two per spec, not one per step.
  `snap` captures only the viewport, so the spec first scrolls the element it
  is about into view (`locator.scrollIntoViewIfNeeded()`). The reporter in `tests/e2e-reporter/` collects them into
  `e2e-evidence/e2e-screenshots.html`, and CI publishes that file per lane and
  links it on the PR. To sign in to this stack by hand, see
  [Signing in locally](#signing-in-locally).

### Property-based tests (Eris)

Unit tier only. When a test's inputs form a family, test a property instead of
listing cases in a `#[DataProvider]`. Pure functions (parsers, escapers,
normalizers, guards) are tested with
[Eris](https://github.com/giorgiosironi/eris) properties inside the unit suite
(`use Eris\TestTrait;`, then `$this->forAll(...)->then(...)`). Properties have
found real bugs here that example tables missed: PCRE `$` letting a trailing
`\n` through `ScratchImageStore::assertToken`, and a greedy uid match in the
Notes webhook filter. Mocked controller/service tests stay example-based.

- **Build strings with `PropertyGenerators::text()`**, not `Generators::string()`:
  Eris's string generator only draws printable ASCII 33–126 — no whitespace,
  newline or multibyte UTF-8, which are exactly the characters that break things.
- **State a property, not a reimplementation**: round-trips, idempotence,
  "never fails on arbitrary input", "output can't contain X", or equivalence
  with a model the test can state independently.
- **Couple input and expected output.** Draw the parts the answer depends on
  and state the verdict from them (`WebhookEventFilterTest`'s Notes filter
  property), or `Generators::map` a `tuple` to `[$input, $expected]`.
- **Never discard an input with a bare early `return`** in `then`: Eris counts
  it as a passing example. Prefer, in order: a generator that only produces
  what the test covers; `->when(...)` for a condition across several drawn
  values (Eris then fails the test if fewer than 50% of examples are evaluated;
  the threshold is the `Eris\Attributes\ErisRatio` attribute in
  `vendor/giorgiosironi/eris/src/Attributes/`); `Generators::suchThat` for a condition on one
  generator. A `return` is fine only to end a branch whose outcome was already
  asserted, such as a `catch` of the documented exception, after
  `$this->addToAssertionCount(1)`.
- **Parsers of untrusted input** (webhook payloads, MCP server responses,
  model tool-call output) get a "never throws except the documented exception"
  property over arbitrary JSON and text (`ToolCallParserTest`).
- **Keep an example test when it pins a single decision**, not a family of
  inputs: one wording, one status mapping, one clamping boundary.
- **Pin every bug a property found as a plain example test.** Eris has no
  `@example` and no failure database, so a fixed bug is otherwise only re-found
  by chance.
- **Build mocks inside the `then` closure.** Expectations such as
  `expects($this->once())` accumulate across all ~100 examples.
- **Cap the size of nested generators** with `->withMaxSize(n)`: Eris sizes
  every nested `seq` independently (default 200), so `seq` of `seq` of `text`
  exhausts memory.
- **Check the property isn't vacuous**: bias generators (`frequency`) so that
  inputs actually reach the branch being checked, and break the code once
  on purpose to see that the property fails. For a validator, sample the
  generator (`Eris\Sample`) and count accepted versus rejected inputs. Also
  generate the near-misses an off-by-one or anchoring bug would let through,
  such as a valid value plus one bad character or a valid alphabet at any
  length. Uniformly random input almost never produces them.
- **Reproduce a failure with the printed seed**:
  `ERIS_SEED=<seed> vendor/bin/phpunit -c tests/unit/phpunit.xml --filter <test>`.
- Logic buried in a service with injected dependencies should be extracted into
  a pure static function so it can be property-tested directly.

### Testing requirements for new API surface (MANDATORY — review gate)

Any PR that **adds or changes API surface** — an `/apps/astrolabe/api/v1/*`
route, an OCS capability, or a call into the MCP server's `/api/v1/*` — MUST
ship, in the same PR, with:

- **End-to-end** coverage exercising the real flow (Playwright `tests/e2e/`), and
- **Contract (Pact)** coverage for every cross-service boundary it touches — a
  consumer pact when astrolabe calls the MCP server, provider verification when
  astrolabe serves the app.

**Reviewers (including the Claude review bot) must flag any such PR that lacks
this coverage** as a required change under "Test coverage". If a needed tier does
not exist yet, the PR must call that out explicitly and open/track a follow-up
card (Deck board 11 "Contract Testing") — never leave the gap silent.

Known gaps (tracked on board 11):

- Provider verification (`pact.yml`) replays only what nextcloud-mcp-server
  pacts against astrolabe: the credentials-status endpoint and OCS
  capabilities. Its states are seeded by the TEST-ONLY provider-state endpoint
  (`POST /apps/astrolabe/api/v1/test/pact-provider-state`, 404 unless the system
  config `astrolabe.pact_state_endpoint_enabled` is set). Any other astrolabe
  route the MCP server starts calling needs a consumer pact there and a state
  handler here.
- `can-i-deploy` (`pact.yml`) fails on a failed verification, but only warns when
  production has not verified a changed pact yet (Deck #1462).
- `ci.yml`'s summary gate does **not** include the e2e or pact jobs — they run as
  separate workflows (`e2e.yml`, `pact.yml`) with their own gates.

## Signing in locally

For the e2e stack in `tests/e2e/docker-compose.yml`:

- **Start it:** `npm run build`, then
  `docker compose -f tests/e2e/docker-compose.yml up -d` (`npm run test:e2e`
  starts the same stack itself through `tests/e2e/start-server.js`).
- **Address:** Nextcloud is on `http://localhost:8080`. Sign in at
  `http://localhost:8080/index.php/login`. The Astrolabe UI is
  `http://localhost:8080/index.php/apps/astrolabe/` (the `baseURL` in
  `playwright.config.ts` plus `/apps/astrolabe`).
- **Users:**
  - `admin` / `admin`: the admin, from `NEXTCLOUD_ADMIN_USER` /
    `NEXTCLOUD_ADMIN_PASSWORD` in `tests/e2e/docker-compose.yml`.
  - `bob` / `bobpassword123`: a non-admin user (display name "Bob"). Its
    password comes from
    `tests/e2e/app-hooks/post-installation/31-create-second-user.sh`.
- **What to type:** the user name in "Account name or email", the password in
  "Password", then click "Log in" (as `tests/e2e/helpers/login.ts` does).
- **Wrong sign-in:** the browser stays on the login page and Nextcloud shows
  its wrong-login message. Brute-force protection is off in this stack
  (`tests/e2e/app-hooks/post-installation/00-configure-nextcloud.sh`), so you
  can try again right away.
- **Keycloak as the identity provider:** see the overlay
  `tests/e2e/docker-compose.external-idp.yml` (its header says how to start it)
  and `tests/README.md` for its `npm run test:e2e:external-idp` lane.

## CI / workflows

`.github/workflows/`: `ci.yml` (build + lint + psalm + phpunit unit, matrix PHP
8.2/8.3), `e2e.yml` (Playwright against docker-compose), `pact.yml` (consumer
publish + provider verify + `can-i-deploy`),
`pact-record-deployment.yml` (records prod deploys after a release),
`landing-pages.yml` (website → GitHub Pages), `docs.yml` (docs typecheck/build),
`release-please.yml` (keeps the release PR open; merging it tags and calls
`release.yml`).

## Breaking changes: gate on versions, never on merge order

This app is **0.x**, so breaking changes are allowed. What is required is that a
breaking change is **discoverable by version** — not that deploys happen in a
particular sequence.

**Do not write "merge X first" / "deploy A before B" in a PR description.** This
app ships through the Nextcloud App Store and `nextcloud-mcp-server` ships as a
container; they are versioned and released independently, and any given instance
may run any combination. Merge order describes one moment and is invalidated by
a rollback, a staged rollout, or an admin who simply updates one and not the
other. A version recorded against the change stays true forever.

### What is required

1. **A `BREAKING CHANGE:` footer on the commit that lands it**, naming what
   changed. release-please is configured with `bump-minor-pre-major`
   (`release-please-config.json`), so that footer bumps the **minor** version
   and writes the entry into the changelog keyed to the released version, and
   the release PR updates `appinfo/info.xml` and `package.json` with it. That
   changelog entry is the contract.
2. **State the version in the PR description** — "stops calling X as of 0.38.0" —
   rather than naming another PR to merge first. Cross-repo PRs may link each
   other for context; they must not claim an ordering requirement.
3. **Gate on advertised capability, not on an assumed deployment.** The MCP
   server exposes `management_api_version` and `supported_search_types` from
   `GET /api/v1/status`; `SearchCapabilities` already reads them to hide UI the
   server cannot serve. That is the pattern to extend — it degrades correctly
   against any server version rather than assuming one.

### Why this matters here

An admin running an older MCP server must get a degraded feature, not a broken
page. Conversely, when this app stops calling an endpoint, older servers still
offering it are unaffected. If a change genuinely cannot degrade on either side,
that is a signal the endpoint needed a deprecation window — keep it, log on use,
remove it a version later — not a merge-order note.

## Conventions

- PHP 8.2+, Nextcloud 33+; commits follow **Conventional Commits**, which
  drive the release PR (`release-please-config.json`).
- PRs are squash-merged: the **PR title** becomes the commit and the changelog
  entry, so give it the type with the largest effect in the PR (`feat` over
  `fix` over `test`). A `BREAKING CHANGE:` footer counts from any commit in it.
- A PR that only touches folders outside the app package (`exclude-paths` in
  `release-please-config.json`, such as `tests/` and `website/`) starts no release,
  whatever its title.
- Psalm baseline (`psalm-baseline.xml`) must not regress; run `composer run psalm`.
- The Pact broker is homelab Tailscale-only — contract tests are env-gated and
  skip cleanly off the tailnet.
- Cross-repo work (this repo + `nextcloud-mcp-server` + `astrolabe-cloud-website`
  + gitops/terraform) is tracked on the shared Nextcloud Deck boards; contract
  testing gaps live on board **11**.
