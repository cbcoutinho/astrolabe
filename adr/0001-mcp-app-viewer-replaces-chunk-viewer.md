# ADR-0001 (Astrolabe): The MCP App viewer replaces the chunk viewer

## Status

Proposed — 2026-11-30. Tracked on Deck board 12, card #1762.

**Companion to** nextcloud-mcp-server ADR-043, *MCP Apps — what "general"
means for views, hosts and the contract* (`docs/ADR-043-mcp-apps-generalisation.md`
in that repo, PR #1925, card #1612).
Section numbers cited from ADR-043 refer to its revision at commit
`e5f8bb04`. Re-check them when ADR-043 merges, and update them if it was
renumbered.
- **ADR-043 owns:** the portable view contract, the server-side tools, and the
  generic host rules (§7, *Astrolabe as a general host*).
- **This ADR owns:** the decisions only Astrolabe can make. Which viewer opens
  from where, how the chunk viewer is retired, what happens to links already
  out there, and what Astrolabe stops offering.
- **Not repeated here:** anything ADR-043 already decides.

Dates are UTC.

Numbering: Astrolabe ADRs use four digits (`ADR-0001`) so they can't be
confused with the nextcloud-mcp-server ADRs this repo already cites (ADR-027,
ADR-029, ADR-040, …).

## Context

Astrolabe has two document viewers.

| | Chunk viewer | MCP App viewer |
|---|---|---|
| Code | `src/components/DocumentViewer.vue` (+ `PDFViewer.vue`, `CsvViewer.vue`, `MarkdownViewer.vue`, `utils/chunkViewer.js`, `services/pdfRangeTransport.js`) | `src/components/McpAppHost.vue` hosting `ui://nextcloud-mcp/document-viewer.html` via `McpAppController` / `ViewTools` |
| Opened from | "Show chunk" on a result, a 3D-plot click, `?doc_type&doc_id&chunk_start&chunk_end…` deep links (unified search, assistant citations) | "Open in App" on file results, `?app_file_id=` links (assistant `open_document`, the reference widget in the Assistant chat) |
| Data path | `GET /apps/astrolabe/api/chunk-context` → MCP server `/api/v1/chunk-context`; PDF pages fetched by HTTP range straight from WebDAV | MCP JSON-RPC over `/mcp`, proxied per call with the user's minted token |
| Doc types | All indexed types | Files only |
| Formats | PDF (page + bbox), CSV (table), everything else as markdown passage + context | PDF; other files show only excerpts in a drawer |
| AI | "Summarize section" via `TextToTextSummary` / `AnalyzeImages` (`SummaryService`, `/api/v1/summary`; the page hides the button using the same summary modes, from initial state) | Summarize / Ask via `ui/message` → `AgentLoop` (needs `TextToTextChatWithTools` and the agent enabled) |
| Redaction | None | Stage, detect (NER), preview, save a copy |
| Portable | No: Astrolabe-only Vue | Yes: a standard MCP App, also rendered by claude.ai and other hosts |

The MCP App viewer is where new capability lands (redaction, the agent, other
hosts). Keeping two viewers doubles the surface, and the chunk viewer can't
follow the user into other hosts. ADR-043 makes the view general enough to
take over: paged bytes and text (§5), a no-index mode (§2), a `can` object in
launch results (§3), a `deep_link` (§6), and capability-gated hosts (§7).

## Decision drivers

- **One viewer, portable.** The view must keep working in every MCP Apps host.
  Astrolabe adds extras; it never forks the view.
- **Degrade, never break.** Astrolabe and the MCP server ship independently, so
  every choice gates on what the server advertises. Merge or deploy order is
  never assumed (see *Breaking changes* in `CLAUDE.md`).
- **Links outlive releases.** Deep links sit in chat histories, Talk messages
  and bookmarks. Old URLs keep opening something sensible.
- **Don't offer what will fail.** An action is hidden when the runtime can't
  serve it, not shown and then refused.

## Decision

### 1. The MCP App viewer is the primary viewer for files

By default, file results open the MCP App viewer, from the result button, a
plot click or a deep link. This applies only when the server lists the
viewer's launch tool in `tools/list` (ADR-043 §7). §2 lists the exceptions:
large PDFs and CSV or other files on older servers fall back to the chunk
viewer, and image hits on a pre-paging server keep today's thumbnail. The
chunk viewer stays for:

- **Non-file doc types** (notes, Deck cards, calendar, mail, news), until the
  record view from ADR-043 §10 ships. Then they move to it, and the chunk
  viewer is deleted.
- **Files on servers that don't list the viewer.** The chunk viewer is the
  degraded path. A result never has a dead button.

The result row shows **one** "Open" action, not two buttons. It resolves to
the viewer chosen above.

### 2. Which viewer, decided in one place

A pure function decides the viewer from three inputs, and the Vue
components call it rather than deciding themselves:

- the result (`doc_type`, `mime_type`, `match`);
- what the server lists (the cached `ViewTools` listing, sent to the page in
  initial state as a list of launch tools);
- feature probes on the tools' `inputSchema`.

It lives in `src/utils/` and gets unit and property tests.

**Rules are evaluated top to bottom, and the first match wins.**

| # | Result | Server listing | Opens |
|---|---|---|---|
| 1 | non-file | `open_record` listed (record viewer, nextcloud-mcp-server 0.237.0+) and the doc type is one it opens: note, Deck card, news item, mail | Record viewer; otherwise the chunk viewer |
| 2 | file, not an image hit | viewer not listed, or the listing failed | Chunk viewer |
| 3 | file, image hit | viewer listed, with paged `read_document_bytes` (`offset` in its `inputSchema`) | App viewer (renders the image) |
| 4 | file, image hit | otherwise | Thumbnail only, no Open action (as today: the chunk viewer never opens image hits) |
| 5 | file, PDF, known size > 25 MB | `read_document_bytes` without `offset` | Chunk viewer |
| 6 | file, PDF | otherwise | App viewer |
| 7 | file, CSV | the view doesn't yet render tables | Chunk viewer (keeps the table) |
| 8 | file, other | `read_document_text` listed | App viewer (text mode) |
| 9 | file, other | otherwise | Chunk viewer (it shows more than excerpts) |

Notes on the rules:
- **Rule 2 excludes image hits.** An image hit has no passage, so the chunk
  viewer never opens it. Without the exclusion, rule 2 would send image hits
  to the chunk viewer on every server that doesn't list the viewer, which
  contradicts rule 4. Those hits fall through to rule 4 and stay thumbnails.
- **The 25 MB in rule 5** is the server's limit for an *unpaged* read
  (`MAX_BYTES` in nextcloud-mcp-server's `document_viewer.py`, as of commit
  `97043539`). No schema
  publishes it, so Astrolabe hardcodes it as a constant naming that source.
  The rule only applies to pre-paging servers, so the constant doesn't need to
  track later changes. When the result carries no size, rule 6 applies.
  On a pre-paging server, an unknown-size PDF over 25 MB therefore opens the
  app viewer and gets its size error. That degraded case exists from the
  start, not only after §6 step 3.
- **On a paged server, size never matters.** Rule 5 can't match there, so a
  PDF of any size reaches rule 6.
- **Rule 8 covers every other file type**, Office documents included. The
  chunk viewer shows them as the text extracted at indexing, rendered as
  markdown. `read_document_text` serves that same extracted text, so this is
  accepted as parity, not a regression. Per-format layout (tables, slides)
  comes later, like CSV.
- **"Renders tables" in rule 7** is a probe that the ADR-043 CSV card defines.
  Until it exists, the probe evaluates to "doesn't render tables", so CSV
  always goes to the chunk viewer. That is the unit-test model's default.

**Without a confirmed listing, Astrolabe falls back to the chunk viewer.** The listing reaches
the page in initial state, so there is no loading window. A file result
always has an Open action (rule 4 excepted); without a confirmed listing it
opens the chunk viewer. The reference widget, which can only show the app
viewer, keeps today's behaviour and shows an error when the viewer can't be
reached.

### 3. Links already in the wild

- **Legacy URLs keep working, focused.** `?doc_type=file&doc_id=…&chunk_start=…&chunk_end=…`
  opens through §2, and the focus is preserved:
  - when the server's `open_document` takes offsets (ADR-043 §5, *Focus can be
    given by offset*, probed via its `inputSchema`), the offsets are passed
    through;
  - otherwise, when the link carries `chunk_index`, that is passed instead.
    `open_document` has taken `chunk_index` since the POC, so no probe is
    needed;
  - otherwise the link opens in the **chunk viewer**, which can still focus by
    offset. Opening the app viewer unfocused would lose the passage, and that
    is the case for every link already out there on a pre-offset server.
- **Offsets can go stale.** They point into the indexed text, so after an edit
  and re-index they may land somewhere else.
  - The server resolves them against the *current* index.
  - When no chunk matches, the viewer opens unfocused and says the passage
    could not be found. It never highlights a guess.
  - The chunk viewer behaves the same way today: the MCP server's
    `/api/v1/chunk-context` rejects offsets that don't match an indexed chunk
    (noted in `DocumentViewer.vue`'s `summarizeSection`).
  - For the app viewer, this behaviour is a requirement this ADR places on
    ADR-043 §5 (*Focus can be given by offset*). That section already
    commits the server to resolving offsets. Rollout PR 2 checks the no-match
    case in e2e rather than assuming it. That e2e stubs `tools/call`, so it
    proves only Astrolabe's handling. The server's behaviour is checked by
    the ADR-043 §9A pact. Until that card ships, the gap is open, and rollout
    PR 2's description must say so.
  - If a server advertises offsets but mishandles the no-match case, nothing
    at run time can detect it. The fallback is then a manual Astrolabe change:
    a release that stops passing offsets and uses §3's chunk-viewer route. It
    is reported upstream so ADR-043 can add a marker. Astrolabe adds no
    run-time kill switch for this.
- **New links carry both.** `SemanticSearchProvider::buildResourceUrl` and
  `CitationCollector::deepLink` add `chunk_index` next to the offsets, so new
  links focus correctly on servers either side of that change.
- **One URL shape going forward.** File links keep the `doc_type`/`doc_id`
  form. `?app_file_id=` stays as an accepted alias, because the reference
  widget and stored assistant answers use it. Neither form is retired.
- **The `?app_file_id=` handler stops being a "POC debug route".** It is
  documented as a supported entry point.

### 4. Astrolabe stops offering its own summary tier (breaking)

- **What goes:** "Summarize section", `SummaryService`, `POST /api/v1/summary`,
  `AssistantCapabilities::getSummaryModes()` and the
  `assistant.summary_modes` OCS capability.
- **What summarizing needs from then on:** the agent (`agent_available`
  stays). Summarize and Ask in the
  view go through `ui/message`, which Astrolabe advertises only when
  `agent_available` (ADR-043 §7). On an instance with a summary provider but
  no tool-calling provider, summarizing is no longer offered. This is
  accepted.
- **Why:** the old tier summarized one page-scoped passage, a known
  limitation documented in `DocumentViewer.vue`. The agent can read the
  document through MCP tools. Keeping both means two prompt paths and two
  provenance stories.
- **Deprecate first, then remove.** No known consumer reads `summary_modes`:
  nextcloud-mcp-server does not, and only Astrolabe's own unit tests do.
  Third-party OCS clients might, so the removal follows the deprecation
  window in `CLAUDE.md`:
  1. **Release N:** the UI stops offering the summary tier **for file
     results**, which now open the app viewer and use the agent.
     - `/api/v1/summary` keeps working **fully and unchanged** for other
       clients and logs each use.
     - `summary_modes` stays in the capabilities, documented as deprecated.
     - **Non-file results keep "Summarize section"** in the chunk viewer.
       Their replacement, `ui/message` in the record view, doesn't exist yet,
       so removing it earlier would take Summarize away from notes, Deck,
       calendar, mail and news on every instance, agent or not.
  2. **Release N+1 or later, and only once the record view is listed:** the
     endpoint, `SummaryService` and the capability are removed with a
     `BREAKING CHANGE:` footer. At least one released minor version carries
     the deprecation first. The trigger is the record view, not the
     calendar: if it slips, the removal slips with it.

  N isn't known yet, so each PR's description names its concrete version, as
  `CLAUDE.md` requires. Under `major_version_zero` the footer bumps the minor
  version.
- **What admins see.** The search page hides Summarize when the agent is
  unavailable, without a hint, per "Don't offer what will fail". The **admin
  settings** add the hint instead: when a `TextToTextSummary` provider exists
  but no `TextToTextChatWithTools` provider does, they say that summaries now
  need a tool-calling provider.

### 5. Host behaviour Astrolabe adds on top of ADR-043 §7

- **Errors read like the chunk viewer's.** `McpAppHost` maps upstream failures
  to user messages instead of showing raw text:
  - a lost-access refusal → "You no longer have access to this document.";
  - a missing file → "This document is no longer in the search index.";
  - the MCP server unreachable → the existing admin-facing sentence from
    `McpClientFactory`.

  The page shows them the way it shows chunk viewer errors today.
- **Capabilities match what is wired up.**
  - `message` and `updateModelContext` are advertised only when
    `agent_available`. Model context only feeds the agent, so it has no reader
    otherwise.
  - **Where `agent_available` comes from:** it is
    `AssistantCapabilities::isAgentAvailable()`, which checks the admin switch
    and that a `TextToTextChatWithTools` provider is registered.
    - It is evaluated per request, not cached by Astrolabe. The page gets it in
      initial state. The reference widget (Assistant chat, Talk) reads it from
      the OCS capabilities (`astrolabe.assistant.agent_available`).
    - A page that is already open keeps the value it loaded with until it is
      reloaded. When an admin turns the agent off, a stale `message`
      advertisement fails in the answers panel; it never hangs.
    - It says a provider is *configured*, not that it is *up*. A provider that
      fails at run time surfaces as an error in the answers panel, as it does
      today. It is never a silent hang.
  - `serverTools` and `openLinks` are always advertised.
  - `serverResources` is not advertised until a resource-read proxy with a URI
    allowlist exists (ADR-043 §7).
- **The confirmation stays a Nextcloud dialog.** The native `confirm()` for
  app-tool writes is swapped for a Nextcloud dialog. Its wording uses the
  tool's `nextcloud-mcp/effect` when listed: "This saves a new copy" for
  `copy`, "This changes your file" for `in_place`. When `effect` is absent (a
  pre-ADR-043 server), the dialog still asks, with today's neutral wording
  ("This changes your files. Continue?"). A missing `effect` never skips the
  confirmation.

### 6. What gets deleted, and when

1. **When §1–§3 ship:** nothing is deleted yet. The chunk viewer remains the
   fallback.
2. **Once the summary tier is removed (rollout 4b, after the record view):**
   the summary code in `DocumentViewer.vue` and `utils/chunkViewer.js` goes,
   together with §6 step 4 below.
3. **Once the server-side ADR-043 work (paged bytes, `read_document_text`)
   has shipped in a server release:** the chunk viewer's **PDF and text-file**
   path goes. That means `PDFViewer.vue`, `pdfRangeTransport.js` and the
   `worker-src blob:` / wasm CSP in `PageController`.
   - *What "requires" means here.* Astrolabe drops the §2 fallback rules 5 and
     9. There is no hard version check and no new status field: the probes stay
     the `tools/list` `inputSchema` checks ADR-043 §7 prescribes, rather than a
     second source of truth in `/api/v1/status`.
   - *What older servers get.* They then get the app viewer's excerpt-only view
     for non-PDFs, and a size error for PDFs over 25 MB. That is degraded, not
     broken, but it is a **deliberate loss** of the chunk viewer's text
     rendering on those servers. The changelog entry says so and names the
     server version needed.
   - *Servers that don't list the viewer at all* (§2 rule 2) still open file
     results in `DocumentViewer.vue`, but only through its markdown passage
     path. A PDF shows its passage text and context, not the rendered page.
   - *CSV.* `CsvViewer.vue` + `csvTable.js` stay until the view renders tables
     (§2 rule 7), which the ADR-043 CSV card defines. Once that card has
     shipped, they go with whichever of this step or step 4 comes next.
4. **When the record view is listed:** the rest goes. That means
   `DocumentViewer.vue`, `MarkdownViewer.vue`, `utils/chunkViewer.js`, the
   `api#chunkContext` route and `McpServerClient::getChunkContext`. The MCP
   server keeps `/api/v1/chunk-context` for older Astrolabe installs. Astrolabe
   just stops calling it.

## Testing

Per `tests/README.md`, push each check to the cheapest tier:

- **Unit (property-based):**
  - the §2 viewer-choice function: generate result × listing × schema
    combinations, with the first-match table as the model;
  - the §3 legacy-URL parser;
  - the §5 error mapping.

  The §2 function also gets a totality property: every result × listing
  combination yields exactly one outcome (a viewer or "thumbnail only"), and
  it never throws. Rule 4 is covered here, not in e2e.

  Generators include the near-misses an anchoring or off-by-one bug would let
  through, for example a `doc_id` or offset with a trailing character, a
  negative or non-integer `chunk_index`, or a `doc_type` that differs only in
  case (see *Property-based tests* in `CLAUDE.md`).
- **Contract (Pact):**
  - **The gap.** The `/mcp` interactions Astrolabe reads (`tools/list`
    metadata, `resources/read`, `open_document` `structuredContent`) have no
    pact yet. That is ADR-043 §9A. Its card, *Pact: Astrolabe ⇄ MCP JSON-RPC
    surface* on board 11, is created with the ADR-043 §11 cards, and Astrolabe
    writes the consumer side under it.
  - **Rollout PRs touching `/mcp` consumption** (§2's listing probes, §3's
    offset pass-through) link that card in their description, so the gap
    stays visible and isn't silent.
  - **Removing `summary_modes` and `/api/v1/summary`** (§4) is a change to the
    API surface, so the gate applies.
    - No pact changes, because no consumer pacts either one. Provider
      verification still runs on that PR.
    - PR 1 owns the "agent disabled → no Summarize/Ask" flow. PR 4b only
      drops the e2e for the old Summarize button.
- **Every rollout PR carries the e2e flows for what it changes**, from the list
  below. That is the `CLAUDE.md` review gate; none of them is deferred to a
  later PR.
- **e2e (Playwright), one flow per feature, and the rollout PR that adds it:**

  | Flow | PR |
  |---|---|
  | With the agent disabled, the view shows no Summarize/Ask | 1 |
  | With the agent turned off after the page loaded, Ask/Summarize shows an error in the answers panel, without hanging | 1 |
  | With the viewer tool missing from the listing, results fall back to the chunk viewer | 1 |
  | A lost-access / missing file shows the friendly message in the host | 1 |
  | A PDF result opens the app viewer | 2 |
  | A note result opens the chunk viewer | 2 |
  | A legacy chunk link opens the app viewer focused on the passage | 2 |
  | On a server without offset support, a legacy link without `chunk_index` opens the chunk viewer focused | 2 |
  | Stale offsets open unfocused with a notice | 2 |
  | A unified-search result link carries `chunk_index` and opens focused | 3 |
  | An image hit on a paged server opens and renders in the app viewer (rule 3) | 2 |
  | The search page offers no Summarize; the admin hint shows when only a summary provider exists | 4a |

  Server variants that the docker-compose image can't produce, such as "no
  viewer tool", "no offset support" or "no `effect`", are made by stubbing
  `tools/call` and the initial-state listing with `page.route`, the technique
  `document-viewers.spec.ts` already uses. The suite does not pin an older
  server image.

## Rollout (stacked PRs on this ADR)

Each layer is independently reviewable and safe to ship alone. The order is
a suggested sequence. Only steps 5 and 6 depend on earlier work: server
releases and the record view. 4a can land at any point; 4b waits for the
record view.

1. **Host gating.**
   - Host capabilities follow §5: `message` and `updateModelContext` only with
     the agent.
   - The app-viewer action's visibility comes from the cached listing (ADR-043 §7). It
     is shown only when the listing confirms the viewer, and the existing
     "Show chunk" stays as the fallback (§2's fallback rule).
   - Friendly errors in `McpAppHost`.
   - No routing change yet. PR 1's e2e asserts the positive case (viewer
     listed → app-viewer action shown) as well as the fallback, so the flow
     can fail.
2. **Viewer choice and routing.** The §2 function and the single "Open"
   action; plot click and deep links through §2; legacy URLs (§3).
3. **New links carry `chunk_index`.** `SemanticSearchProvider` and
   `CitationCollector`.
4. **Retire the summary tier (§4).**
   - 4a: file results stop offering it, the endpoint logs on use, and the
     capability is marked deprecated. Also adds the admin hint. Non-file
     results keep Summarize.
   - 4b: after the record view is listed, and at least one released minor
     version after 4a (§4), removal with a `BREAKING CHANGE:` footer. It
     ships with step 6.
5. **Remove the chunk viewer's PDF and text-file path.** §6 step 3, once the
   server-side ADR-043 cards (paged bytes, text mode) have shipped in a
   release. CSV stays on the chunk viewer (§2 rule 7) until the view renders
   tables.
6. **Remove the chunk viewer.** §6 step 4, after the record view.

## Alternatives considered

- **Keep both viewers side by side.** The status quo. Two buttons on every
  file result, two code paths, and features (redaction, the agent, other
  hosts) only in one. Rejected.
- **Rebuild the chunk viewer's formats in Astrolabe Vue around the app view.**
  Only Astrolabe users would get them, and claude.ai users would not. ADR-043
  puts format support in the view (§5). Rejected.
- **Keep the `TextToTextSummary` tier inside the view's Summarize.** The host
  would intercept `ui/message` and answer it without the agent. That makes
  the view's Summarize mean different things per host, and keeps
  `SummaryService` alive for a page-scoped summary. Rejected; see §4.
- **Delete the chunk viewer in one step.** Non-file types would have no viewer
  until the record view ships, and older servers would lose the PDF path.
  Rejected in favour of §6.

## Consequences

- File results get one viewer with redaction and the agent, and it behaves the
  same in Astrolabe and other hosts.
- Instances without a tool-calling provider lose summarizing for **files**
  from 4a (§4), and the admin settings say why. They lose it for non-file
  results once the record view replaces the chunk viewer. Until then,
  non-file results keep the old Summarize everywhere.
- On an older server without paged bytes, PDFs over 25 MB fall back to the
  chunk viewer only when the search result carries a size. Today's search
  results don't, so the fallback is **best-effort**: most such PDFs get the
  viewer's size error until a size field is wired through. After §6 step 3
  they always get the error.
- The chunk viewer lives on, smaller, as the non-file viewer and the
  older-server fallback, until ADR-043's record view ships.
- Astrolabe's UX now depends on ADR-043's server work for full parity (text
  mode, paging, offsets). §2 keeps that dependency explicit and gated on what
  the server advertises.
