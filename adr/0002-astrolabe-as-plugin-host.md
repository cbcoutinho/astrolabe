# ADR-0002 (Astrolabe): Astrolabe hosts plugin views and drops its native SAR UI

## Status

Proposed — 2026-12-09. Tracked on Deck board 149, *Plugin Platform & Add-ons*,
card #2258 (with #2260 and #2263 for the work).

**Companion to** nextcloud-mcp-server ADR-044, *Plugins: server, UI and
distribution* (`docs/ADR-044-plugin-platform.md` in that repo, proposed in
cbcoutinho/nextcloud-mcp-server#2122). It depends on that ADR's contract and
stays Proposed until ADR-044 is accepted. It follows the
split of ADR-0001 and ADR-043:

- **ADR-044 owns:** the Plugin protocol, the `nextcloud-mcp/launch` key and its
  placements, plugin namespacing, and the trust model plugin views run under.
- **This ADR owns:** the decisions only Astrolabe can make. Where each placement
  appears in Astrolabe, the full-page view mode, how labels and icons from a
  server are rendered, and how the native SAR UI is retired.
- **Not repeated here:** anything ADR-043, ADR-044 or ADR-0001 already decides.

Dates are UTC.

## Context

ADR-0001 made the MCP App viewer Astrolabe's one viewer. Two kinds of
hard-coding remain.

**Astrolabe knows each view by name.**
- `ViewTools::LAUNCH_TOOLS` maps the two view URIs to their launch tools, and
  `PageController` fetches a listing per URI.
- `viewerChoice.js` exports `DOCUMENT_VIEW_URI` and `RECORD_VIEW_URI`, and
  `McpAppHost.vue` picks between them.
- `McpAppController::callTool` picks the id argument (`file_id` or `doc_id`) by
  URI. Board 12 card #1778 (ADR-043 §7) replaces this with schema validation.

A view the server adds is therefore never offered.

**SAR is built into Astrolabe.**
- *UI:* a "Subject Access Request" navigation section and the case list
  (`SarCases.vue`), the case panel (`SarCasePanel.vue`, `sarRendering.js`), and
  the case sidebar and notices on the search page (`App.vue`).
- *PHP:* proxies for `/api/v1/sar/*` (`ApiController::sar*`,
  `McpServerClient::sarCases`, six routes), case search through `api#search`
  with `sar_case`, and `SearchCapabilities::isSarAvailable` from
  `sar_available` in `/api/v1/status`.

ADR-044 moves SAR and redaction out of the open-source MCP server into a
plugin. The plugin ships its UI as MCP App views: a case view launched from
navigation, and a redaction viewer launched as a file action. Each view's
launch tool carries `nextcloud-mcp/launch`, which says where a host may offer
it.

## Decision drivers

- **No plugin-specific code in Astrolabe.** A server that lists more views gets
  more UI without an Astrolabe release.
- **Degrade, never break** (as in ADR-0001). Astrolabe and the MCP server ship
  independently, so every choice gates on what the server lists.
- **Customers using SAR keep it.** They must never be left without SAR UI
  during the move, whichever versions they run.
- **Content from a server is data.** A plugin's label or icon is never rendered
  as markup in Astrolabe's own interface.

## Decision

### 1. Launch tools come from the listing

- `ViewTools` gains a listing of **every** launch tool: tools in `tools/list`
  that carry `_meta.ui.resourceUri` and `nextcloud-mcp/launch`. It is cached
  like today's per-view listing, and reaches the page in initial state, so
  there is no loading window (ADR-0001 §2).
- **"Is this the view's launch tool?" has one answer, used everywhere.** A
  tool is a view's launch tool when it carries `nextcloud-mcp/launch` and its
  `_meta.ui.resourceUri` is that view. Today `LAUNCH_TOOLS` answers this in two
  places, and both switch to the new rule:
  - finding views to offer (this section and §2);
  - minting scopes: `ViewTools::scopesFor()` gives the launch tool the union of
    the scopes of the view's tools listed for the user, so its result's `can`
    flags describe the whole view. A plugin launch tool gets that union too;
    without it, a plugin view would open with `can` flags narrower than the
    user's grant.
- The per-view tool listing (`forView`) and the relay's allowlist stay as they
  are.
- **Older servers** don't publish `launch`. The fallback is decided **per
  view URI**, with no version check: for a URI in `LAUNCH_TOOLS` whose listed
  tools carry no `nextcloud-mcp/launch`, the map's entry is the launch tool,
  for both finding and minting. This also covers a server with an older core
  and a newer plugin: the plugin's views resolve by `launch`, core's by the
  map. The map is deleted later, in a release whose `BREAKING CHANGE:` footer
  names the first server version that publishes `launch` on core's tools (the
  CHANGELOG entry is the contract, as in `CLAUDE.md`).
- A launch entry with malformed metadata is skipped, logged once per listing,
  and never breaks the page.

### 2. Where each placement appears

| Placement | In Astrolabe |
|---|---|
| `navigation` | An entry in the app navigation, below the built-in sections (Semantic Search, Index Status), that opens the view full page (§3) |
| `file_action` | On a file result: core's `open_document` stays the single "Open" action that `chooseViewer()` decides (ADR-0001 §2). Other file actions go in the result's action menu, filtered by `applies_to.mime_types` (below) |
| `record_action` | On a non-file result: `open_record` stays "Open" (ADR-0001 §2 rule 1). Others go in the action menu, filtered by `applies_to.doc_types` |
| anything else | Ignored |

- **Filters.** `applies_to.mime_types` entries match a result's MIME type
  case-insensitively, either exactly (`application/pdf`) or by a `type/*`
  wildcard (`image/*`). No other wildcard form is accepted; an entry that is
  neither is ignored. An absent or empty `applies_to` list matches every item.
  `applies_to.doc_types` entries match exactly.
- Navigation entries are ordered by plugin name, then label, so the order is
  stable across reloads.
- A launch tool whose required arguments Astrolabe cannot supply is not
  offered. For `navigation` that means any required argument (the tool is
  called with none). For the actions it means anything other than the item's
  id argument (`file_id`, or `doc_type` + `doc_id`).

### 3. Full-page view mode

- `McpAppHost` gets a page layout beside today's modal: the view fills the
  content area, and the navigation stays visible.
- The page has its own URL, `?app=<launch tool name>`, so it can be bookmarked
  and reloaded. On load the tool must still be listed; otherwise the page shows
  "This feature is not available on this server" and nothing else.
- A view in page mode gets the same host capabilities, relay and confirmation
  dialog as in the modal (ADR-0001 §5). Its launch call goes through the same
  relay (`McpAppController::callTool`) with the current user's token, minted by
  `scopesFor()` as the union of §1; page mode adds no other token path. Opening another view from it, such as
  the case view opening a document in the redaction viewer, uses the modal.

### 4. Rendering server-provided labels and icons

- `label` is shown as plain text: escaped, a single line, truncated to 40
  characters with the full text as the tooltip.
- `icon` is looked up in a fixed map of icon names to the Material Design Icons
  components Astrolabe already uses. An unknown or missing name gets a generic
  "app" icon. Astrolabe never loads an icon from a URL.
- These rules apply to every server, including our own, since ADR-044 lets
  anyone write a plugin.

### 5. Retiring the native SAR UI

In two releases, so that a customer is never left without SAR:

1. **Release N: hide when replaced.** When the listing **for this user**
   contains a `navigation` launch tool from the SAR plugin, Astrolabe hides its
   native SAR section, the case sidebar and the case-search path. The plugin's
   view takes their place. The listing is made with the user's own token and
   omits tools whose scopes it lacks, so a user without the SAR scopes doesn't
   get the view, and keeps the native UI for as long as the server still
   serves the SAR REST API; that UI's calls are refused for the same missing
   scopes, as they are today. Against a server that serves the SAR REST API but
   not the views, the native UI stays exactly as it is today.

   *Why the `sar_` prefix identifies the SAR plugin.* ADR-044 §2 makes every
   plugin tool start with `<plugin name>_`, rejects at startup two installed
   plugins with the same name, and reserves unprefixed names for core. On one
   server, `sar_…` tools can therefore only come from the plugin named `sar`.
   A third party could still publish its own plugin named `sar`, but only an
   operator who installs it instead of ours gets it, and then that plugin is
   the server's SAR. Hiding the native UI in favour of it is the intended
   behaviour.
2. **Release N+1 or later: delete.** Once a server release with the SAR views
   is the oldest that SAR customers run, the native code goes, with a
   `BREAKING CHANGE:` footer naming that version:
   `SarCases.vue`, `SarCasePanel.vue`, `sarRendering.js`, the SAR parts of
   `App.vue`, `ApiController::sar*` and the `sar_case` path of `search`,
   `McpServerClient::sarCases` and its case search, the six `api#sar*` routes,
   and `SearchCapabilities::isSarAvailable`.

Step 2 is gated on what customers run, not on the calendar. ADR-0001 collapsed
its steps into one breaking change because admins with older servers don't
upgrade Astrolabe; here the customers depend on SAR, so the gap between the two
steps is kept.

**What changes for SAR users.** Collecting documents into a case no longer
happens on Astrolabe's search page with a case sidebar. It happens in the SAR
view, which brings its own search (ADR-044 §7, card #2262). The view must reach
parity with today's case workflow before step 1 can hide anything. Card #2262
holds that checklist.

### 6. Tools a view may call without opening it (amendment, 2026-12-20)

Deck card #2422. Until now a view could call only the tools bound to it through
`_meta.ui.resourceUri`, and binding a tool also makes MCP Apps hosts open the
view on every model call of it. The server now publishes a tool a view may call
*without* opening it: no `resourceUri`, and the views it serves in
`_meta["nextcloud-mcp/views"]` (nextcloud-mcp-server ADR-043 §4,
`app_tool(..., opens_view=False)`).

**Host rule.** View `U` may call tool `T` when all of these hold:

- `T._meta.ui.resourceUri === U`, or `T` carries a well-formed
  `nextcloud-mcp/views` marker that contains `U`;
- `T`'s visibility (default `["model", "app"]`) includes `"app"`;
- `T` publishes well-formed `nextcloud-mcp/scopes`.

A marker is well formed when it is a JSON array of 1 to 16 distinct strings,
each a view URI as `ViewTools::isViewUri` accepts it (`ui://`, at most 512
bytes, no whitespace, control character, `"`, `<` or `>`). Anything else is
ignored as a whole (fail closed).

**The marker grants the call only.**

- `nextcloud-mcp/launch` is read only from a tool bound through `resourceUri`.
  A marked tool is never a view's launch tool, so it never appears in
  `launchEntries()`, and a built-in view's launch tool (`LAUNCH_TOOLS`) must be
  bound to it.
- Every other check applies to marked tools unchanged: anything not read-only is
  a write the host confirms, except `effect: "record"`; title, params and enums
  are read as for a bound tool. `scopesFor()` gives the launch tool the union of
  every listed tool, marked ones included.
- The listing cache moved to `astrolabe-mcp-app-tools-v7`, so a listing cached
  before the upgrade does not hide marked tools for up to its 300 s TTL.

**Versions.** Astrolabe 0.65.0 is the first release that reads the marker; its
CHANGELOG entry is written by commitizen from this change's `feat` commit.
Against a server that publishes no marker, listings are exactly as before.
Astrolabe 0.64.x and earlier drop a marked tool from the view's listing, so the
view's call to it is refused with 403 `Tool '<name>' is not available to this
app`; the view's bound tools and launch keep working. Astrolabe does not
advertise the rule in `hostCapabilities`: other MCP Apps hosts allow such calls
without advertising them, so a view reacts to a refused call instead.

### 7. Person-confirmed tools: the host records the person's confirmation (amendment, 2026-12-25)

Deck card #2611, companion to nextcloud-mcp-server ADR-047
(`docs/ADR-047-person-confirmed-approvals.md` in that repo). For an ordinary
write the host dialog is a UX step against the sandboxed view: the person's own
session could send `confirmed=true` itself. For a tool the server publishes as
person-confirmed it becomes an authorization step, because the MCP server runs
such a tool only after consuming a confirmation that only this host writes.

**Which tools.** A tool whose `tools/list` entry carries
`_meta["nextcloud-mcp/person"]: true` (C7) and that the listing makes a write.
Any other value, or no key, is an ordinary tool. The flag is read into the
view's listing (`ViewTools`, cache `astrolabe-mcp-app-tools-v8`). Everything
below applies to such tools only; every other relayed call is unchanged,
including an ordinary approval (a write carrying `arguments.approval` without
the flag) from any session.

**The summary in the dialog.** An unconfirmed call fetches, with the user's
token, the summary the MCP server bound to the approval token at mint
(`POST /api/v1/approvals/summary`, C6, keyed by the SHA-256 of
`arguments.approval`) and answers `409 {confirm: true, title, summary}` (C0.1).
`McpAppHost.vue` shows the summary as plain text beside the tool title. It
never comes from the view's message. Without one (`404`, an error, an older
server) the answer is `409 {confirm: false, code: "summary_unavailable"}` and
the host shows the error with no Continue button. A call without a non-empty
`arguments.approval` gets `400`.

**The recording duty.** A confirmed call is checked, then recorded, then
forwarded, in that order (`McpAppController::callPersonTool()`):

1. the session checks below, else `403 {code: "interactive_session_required"}`
   (C0.3);
2. one row `{user_id, tool, token_hash, created_at, expires_at}` in
   `astrolabe_approval_conf` (C2): only the lowercase hex SHA-256 of the token
   (C1), never the token, 600 s lifetime (C4), a later record for the same user
   and hash replacing the earlier one. A failed write answers `503` and nothing
   is forwarded;
3. the call itself.

**The session marker.** A listener on `PostLoginEvent` and
`UserLoggedInWithCookieEvent` (`InteractiveLoginListener`) sets the session key
`astrolabe_interactive_login` to `1` (C0.2) for a login whose request has no
`Authorization` or `AUTHORIZATION-APP-API` header, whose session has no
`app_password`, and that is not a token login. It removes the key for any
other login, so a header login into an existing session does not keep it. The
listener's docblock lists which event each login type fires. A confirmed call
then needs, besides the marker, no such header on the request, no
`app_password` in the session, and a CSRF token checked by
`InteractiveSession` itself, since `IRequest::passesCSRFCheck()` accepts an
`OCS-APIRequest` header in place of one. Accepted exception: a `user_oidc`
bearer token of the user already signed in to that session runs no login, so
the marker stays; that request is still refused by the header check. People
signed in before the release have no marker and must log in once more.

**The consumption endpoint (C3).** `POST /apps/astrolabe/api/v1/approvals/confirmations/consume`,
admin-only like `credentials#getCredentials` (no `#[NoAdminRequired]`), called
by the MCP server with its client-credentials token and the body
`{user_id, tool, token_hash}`. It deletes at most one unexpired matching row
and answers `200 {confirmed: true, confirmed_at}` only when that delete removed
exactly one row; otherwise `404 {confirmed: false}`, and `400` for a malformed
body. It purges expired rows and never lists any.

**Test-only endpoint.** The e2e lanes run against the pinned MCP server image,
which has no person-confirmed tool yet, and Astrolabe has one MCP server URL
per instance, so the fake MCP server's person-confirmed tool
(`tests/fake-mcp-server/server.php`) cannot be listed there. The lanes'
login-type tests therefore call `POST /apps/astrolabe/api/v1/test/person-session-check`,
which runs the same `InteractiveSession::allowsConfirmation()` as `callTool`.
Like the pact provider-state endpoint it answers `404` unless the system
config flag `astrolabe.person_session_check_endpoint_enabled` is true, which
only the lanes' setup hook sets. **It must never be enabled in production.**

## Testing

Per `tests/README.md`, each check in the cheapest tier:

- **Unit (property-based):** parsing launch entries from a listing (malformed
  `_meta` never throws; skipped entries are counted), placement routing
  including the required-argument rule, and the label and icon rules of §4
  with generated hostile strings.
- **Contract (Pact):** Astrolabe's consumer pact for the MCP JSON-RPC surface
  covers `nextcloud-mcp/launch` on core's launch tools. The SAR REST
  interactions leave Astrolabe's consumer pact in step 2 of §5. The server
  drops their provider states only after that, so verification never runs
  against a pact that still expects routes the server removed.
- **e2e (Playwright),** using stubbed listings (`page.route`, as in ADR-0001),
  so no test depends on a server image with plugins:

  | Flow | Card |
  |---|---|
  | A `navigation` launch tool shows a navigation entry that opens its view full page; the URL reloads into the same view | #2260 |
  | A `file_action` launch tool appears in a matching result's action menu and opens its view in the modal | #2260 |
  | A listing without `launch` (older server) still opens the document and record viewers | #2260 |
  | A hostile label renders as text, and an unknown icon gets the generic icon | #2260 |
  | With the SAR launch tool listed, no native SAR UI shows; without it, the native SAR UI shows unchanged | #2263 |

## Rollout

1. **Generic launch entries** (card #2260, after board 12 #1778): §1, §2 and §4,
   including `scopesFor()`'s launch-tool check, with the per-URI
   `LAUNCH_TOOLS` fallback. No user-visible change against current
   servers.
2. **Full-page mode** (card #2260): §3.
3. **Hide the native SAR UI when replaced** (card #2263, §5 step 1). Ships once
   the SAR view meets the parity checklist of card #2262.
4. **Delete the native SAR UI** (card #2263, §5 step 2).

## Alternatives considered

- **Keep SAR in Astrolabe and gate it on `sar_available`.** Today's model.
  Every plugin would need Astrolabe code, and the UI would exist only in
  Astrolabe. Rejected by ADR-044.
- **Let plugins contribute Vue components to Astrolabe.** Couples plugins to
  Astrolabe's build and release cycle, and gives plugin code same-origin access
  to Nextcloud. Rejected.
- **A server-provided menu in `/api/v1/status`.** A second source of truth
  beside `tools/list`, which ADR-043 §7 already rejected for views.
- **Delete the native SAR UI in one step,** as ADR-0001 did with the chunk
  viewer. Rejected because customers depend on SAR (§5).

## Consequences

- Any plugin that ships views appears in Astrolabe without an Astrolabe
  release, and so does any future core view.
- Astrolabe loses about 700 lines of SAR Vue, six routes and their proxies, and
  the SAR capability check.
- The navigation now shows entries Astrolabe doesn't control. The label and
  icon rules (§4) and the existing view sandbox are what keep them contained.
- SAR users move from the search page's case sidebar to the SAR view's own
  search.
