# Testing guide

How the test suite is organised, what each tier costs, where a new test
belongs, and how to measure the suite. The rules in `CLAUDE.md` (*Testing*,
*Property-based tests (Eris)*) are the short form. This page explains the
reasoning and the numbers behind them.

## Tiers at a glance

| Tier | Run with | Needs | Size | Cost |
|---|---|---|---|---|
| PHP unit | `composer run test:unit` | nothing | 515 tests, 45 files | median 0.4 ms; whole tier ~0.6 s |
| JS unit | `npm run test:unit` | nothing | `src/utils/*.test.mjs` | ms |
| Contract (Pact) | `composer run test:contract` | `ext-ffi`, a Pact broker (skips without one); provider side also needs a running Nextcloud | 1 consumer, 1 provider test class | consumer ms; provider minutes (stack startup) |
| E2E | `npm run test:e2e` (`test:e2e:external-idp` for the IdP lane) | the Docker stack in `tests/e2e/docker-compose.yml` | 34 Playwright tests | seconds per test, plus minutes of stack startup |

Numbers measured 2026-11-28 on `main`.

### What CI spends (one push, measured 2026-11-28)

| Workflow | Jobs | Wall time per job | Notes |
|---|---|---|---|
| `ci.yml` PHPUnit | 3 (PHP 8.2/8.3 × OCP min/max) | 23–37 s | almost all of it is setup; the tests take under 1 s |
| `pact.yml` | consumer + provider + can-i-deploy | 29 s / ~3.7 min / 8 s | the provider job boots Nextcloud |
| `e2e.yml` | 6 lanes (internal/external IdP × NC 33/34/35) | 4.6–8 min | **~37 runner-minutes, most of CI** |

Every e2e spec runs in three Nextcloud versions, and stack startup alone takes
minutes (the `webServer` timeout in `playwright.config.ts` is 15 min for cold
runners). Counting its share of that startup, one more e2e test costs CI orders
of magnitude more than one more unit test, and it adds a flake surface. That ratio drives the rule below.

## Where does a new test belong?

Push every check to the cheapest tier that can catch the bug ("shift left"):

1. **Logic, parsing, escaping, normalising, validation** → PHP unit (or JS
   unit for `src/utils/`). If the inputs form a family (any string, any
   payload, any id list), write an Eris property, not a `#[DataProvider]`
   table.
2. **Our code against a boundary we don't own** (an OCP interface, an
   `IClient` response, a Nextcloud event payload, a model's tool-call output)
   → PHP unit, with the boundary mocked. Start from a *recorded* real payload
   and let a property vary it.
3. **Our wire format with `nextcloud-mcp-server`** → Pact: a consumer pact in
   `tests/contract/Consumer/` when astrolabe calls the MCP server, a provider
   state in `PactProviderStateController` when the MCP server calls astrolabe.
   See [`tests/contract/README.md`](contract/README.md).
4. **Behaviour only a real Nextcloud + MCP server has** (the OAuth/IdP
   authorisation flow, sharing and access checks across users, a page actually
   rendering, sync events reaching the server, search results end to end) →
   Playwright e2e.

E2E tests prove that the wiring works, one flow per feature. They should not
re-check what a unit test already pins: response field mapping, input
validation, error wording, clamping. When an e2e test exists only to check one
of those, move the check to a unit test and delete the e2e test.

Upstream Nextcloud and its apps are not Pact participants (ADR-029 in
nextcloud-mcp-server): for those boundaries the e2e lane against a real
Nextcloud is the contract.

## Keeping e2e cheap

- **Reuse the helpers** in `tests/e2e/helpers/` (`login.ts`, `authorize.ts`,
  `indexing.ts`) and the fixtures in `tests/e2e/fixtures.ts`. Logging in or
  authorising through the UI in every test multiplies the slowest steps.
- **Wait on state, never on time.** `waitForIndexing()` polls the MCP server's
  public `/api/v1/vector-sync/status` with Node `fetch` (no browser cookies, no
  CSRF token). Use `expect.poll` like this for anything asynchronous. Never use
  `page.waitForTimeout` in place of a state check. A short settle after waiting
  on the real response, inside a poll, is fine (`sar.spec.ts`).
- **One flow per feature.** Each extra assertion on a page you already loaded is
  nearly free. Each extra page load or login is not. Prefer extending an
  existing spec's flow over adding a new spec that repeats its setup.
- CI runs with `workers: 1` and `retries: 1`. A test that only passes on retry
  is a flake. Fix it; don't rely on the retry.
- Locally, `reuseExistingServer` keeps the stack up between runs. Start it once
  and iterate with `npx playwright test <spec>`.
- **Show UI changes with a named screenshot.** A UI change adds or extends an
  e2e spec that calls `snap(page, testInfo, '<view> - <state>')` (exported
  from `fixtures.ts`, defined in `helpers/screenshot.ts`) at the step that shows
  the changed view. Take one or two per spec, not one per step, and never add a
  test just for a screenshot. `snap` captures only the viewport, so first
  scroll the element the spec is about into view
  (`locator.scrollIntoViewIfNeeded()`). The reporter in `tests/e2e-reporter/` writes every
  image attachment, including the automatic on-failure screenshots, to
  `e2e-evidence/e2e-screenshots.html`. CI publishes that file per lane and links
  it in a PR comment. Screenshots are public: show only the e2e stack's own test
  data.

## Keeping the unit tier fast

The whole PHP unit tier runs in well under a second. Keep it that way:

- **Mock OCP interfaces, never boot Nextcloud.** `tests/unit/bootstrap.php`
  and `stubs.php` provide what the unit tests need, and a test that needs more
  belongs in e2e.
- **Logic buried in a service with injected dependencies** should be extracted
  into a pure static function (e.g. `ToolCallParser::parse`,
  `WebhookEventFilter::matches`), so it can be
  property-tested directly without building mocks per example.
- The slowest unit tests are properties, at 10–140 ms each. That's fine. A
  property that takes seconds usually has an unbounded nested generator (see
  `withMaxSize` below).

## Writing properties: lessons and traps

CLAUDE.md has the house rules. These are the traps behind them, with the fix
for each.

**Which tables to convert.** Convert a `#[DataProvider]` table whose rows are
samples of a family: any path, any payload shape, any rejected input. Keep a
table whose rows each pin a separate decision, such as one wording, one status
code mapping, or one clamping boundary.
A row that documents an incident becomes a plain example test next to the
property.

**Couple input and expected output.** Draw the parts the answer depends on, and
state the expected verdict from those parts, not by re-running the code's
logic. `testNotesFilterMatchesExactlyTheTopLevelNotesFolder` in
`WebhookEventFilterTest` draws a parent folder and a folder name and expects a
match exactly when `$parent === '' && $folder === 'Notes'`. For more complex
cases, `Generators::map` over a `tuple` can return `[$input, $expected]`.

**Trust-boundary checks** (validators, guards) get two properties:
- *accepts exactly the valid set*: draw a valid input, or one broken by a
  single rule, together with the expected verdict;
- *throws only the documented exception* over arbitrary input.

The token check in the summary scratch store (since removed) mixed
three generators to do this: mostly-valid characters, a valid token with one
bad character at the start, middle or end, and valid characters at any length.
Only the near-miss generator found the PCRE `$` bug (it also matches before a
trailing `\n`). That bug was pinned as an example test until the code went.

**While a found bug is unfixed**, pin it as a separate example test that
asserts the *correct* behaviour and starts with
`$this->expectException(\PHPUnit\Framework\ExpectationFailedException::class);`.
This is PHPUnit's equivalent of a strict xfail: it passes while the bug exists
and fails ("exception … is thrown") the moment it is fixed. Restrict the
property's generator to the inputs the bug doesn't touch, and say so in the
docblock. Don't skip the whole property: that hides every other input it
covers. When the fix lands, remove the `expectException`, widen the generator,
and keep the example test.

**Response parsers** (shift left) get a *faithful parse* property: a generated
well-formed response parses to exactly the generated values. A parser that
documents an exception also gets *never throws except that exception* over
arbitrary input. Where the code both writes and reads a format, add a
round-trip (`parse(encode($x)) === $x`).
`ToolCallParserTest::testEveryProviderEncodingReadsBackAsTheCallsItCarries`
is the round-trip; `testAnyJsonYieldsOnlyWellFormedCalls` and
`testAnyTextIsEitherRejectedAsNotJsonOrParsed` are the "never throws" pair.

**PHP-specific generation traps:**
- `Generators::string()` draws printable ASCII 33–126 only. Build strings with
  `PropertyGenerators::text()`, whose `AWKWARD` alphabet holds whitespace,
  newlines, quotes, path and regex metacharacters, and multibyte UTF-8.
- Each alphabet element is a whole character, so drawn text is always valid
  UTF-8. If you need invalid UTF-8 (to test that `json_encode` failure is
  handled), draw raw bytes deliberately and expect the `\JsonException`.
- **Numeric-string array keys become ints.** `['1' => x]` has key `1`, so a
  round-trip through an array can fail for reasons outside the code under test.
  Draw keys from an alphabet without digits (`ToolCallParserTest::encodedCall`
  does).
- **`json_decode(..., true)` can't tell `{}` from `[]`**, and `1e999` decodes
  to `INF`, which `json_encode` then refuses. A "never throws" property over
  JSON should include both.
- **Mock expectations accumulate across examples.** A mock built outside
  `forAll` with `expects($this->once())` sees ~100 calls and fails. Build mocks
  inside the `then` closure, or use `createStub` when no call count matters.
- **Code that fails closed swallows a mock's own failure.** `never()` and
  `once()` report by throwing from the mocked call, so a `catch (\Throwable)`
  in the code under test turns that failure into a passing DENIED. Count the
  calls in a `willReturnCallback` closure and assert the count afterwards
  (`FileAccessVerifierTest::testDeniedForAnyInvalidFileIdWithoutPath`).
- **PHP warnings fail the run.** `tests/unit/phpunit.xml` sets `failOnWarning`
  and `failOnRisky`, so a "never throws" property also catches a `foreach` over
  a scalar or an undefined index. In a mutation check, look at the exit code,
  not only the `OK` line: "OK, but there were issues!" is a failure.
- **An early `return` in `then` counts as a passing example.** After asserting
  in a `catch`, call `$this->addToAssertionCount(1)` before returning so PHPUnit
  doesn't mark the test risky, and so the return isn't an accidental skip.
- `Generators::elements` shrinks towards its first element, and a single
  value inside `oneOf` is drawn rarely. Put the valid case first and pin
  single values as example tests.
- A uniform character draw almost never produces the one dangerous character.
  Bias with `Generators::frequency` (`ToolCallParserTest::junkDocument`,
  `ViewToolsTest`) and add a near-miss generator.

**Pure functions:**
- **A rule that ANDs several conditions** (all keys required, every segment
  valid): break exactly one condition per example. If the generator breaks one
  *or more*, a mutant that drops a single clause survives.
- **"Never throws" over random text** almost never reaches the success
  branch. Mix in structured-but-wrong inputs whose fields are usually in range.
  `junkDocument` gives most entries a usable `name` for exactly this reason.
- **A controller-level table over an input family**: move the family onto a
  property of the pure helper, and keep one controller-level case for the
  wiring.

### Ordering bugs: operation-sequence properties

Eris has no rule-based state machine, but the same idea works with a generated
list of operations. Use it for a store whose correctness depends on the *order*
of operations, such as expiry, store-then-delete, or purges across users
(`BackgroundSyncCredentialStorage`, the `ScratchImageStore` sweep, the
agent-conversation expiry):

1. Draw `Generators::seq(Generators::oneOf(...))` of operation tuples, e.g.
   `['store', $user, $value]`, `['delete', $user]`, `['tick', $seconds]`, with
   `->withMaxSize(15)`.
2. Replay them against the real store, with its OCP dependency (`IConfig`, a
   `Folder`) stubbed over an in-memory array, and against a plain PHP array
   model. After **every** step, compare the whole store with the model in one
   invariant, not with individual `get`s.
3. Use an explicit integer clock that a `tick` operation advances. Never sleep.
   Code that calls `time()` directly (`ScratchImageStore`,
   `BackgroundSyncCredentialStorage`) needs the clock injected first, which is
   not done yet: use `OCP\AppFramework\Utility\ITimeFactory`, as the
   background jobs do, or extract the cutoff logic into a pure function that
   takes `$now`.
   Use tiny max-ages so `mtime === cutoff` actually happens.
4. Draw users from a small set (`elements('alice', 'bob')`) so operations
   collide on the same key.
5. Plant an ordering bug and check that the property fails before you trust it.

**Mutation-check every property.** Break the code under test, see the property
fail, then restore the source. A mutant that survives means either a starved
generator or a mutation on a branch your inputs never reach. Check which one it
is before calling the property weak.

## Benchmarking the suite

### Unit tier, locally

```bash
# Whole tier with per-test timings in JUnit XML
vendor/bin/phpunit -c tests/unit/phpunit.xml --log-junit /tmp/unit.xml

# Slowest tests
python3 -c 'import xml.etree.ElementTree as E; t=E.parse("/tmp/unit.xml"); \
  [print(round(float(c.get("time"))*1000), c.get("class"), c.get("name")) \
   for c in sorted(t.iter("testcase"), key=lambda c: -float(c.get("time")))[:15]]'

# Run one property more often while developing it
# (temporarily add #[\Eris\Attributes\ErisRepeat(repeat: 1000)] to the test)
vendor/bin/phpunit -c tests/unit/phpunit.xml --filter testName
```

### CI

```bash
RUN=<run id of a CI / E2E Tests / Pact run>
gh run view $RUN --json jobs \
  --jq '.jobs[] | "\(((.completedAt|fromdateiso8601)-(.startedAt|fromdateiso8601)))s \(.name)"'
```

Per-step durations of the e2e lanes (stack startup vs tests) come from
`gh run view $RUN -v`, or from the job's step list in the API.
