# ADR-0001 (Astrolabe): The MCP App viewer replaces the chunk viewer

## Status

Proposed — 2026-12-01. Tracked on Deck board 12, card #1762.

**Companion to** nextcloud-mcp-server ADR-043, *MCP Apps — what "general"
means for views, hosts and the contract* (`docs/ADR-043-mcp-apps-generalisation.md`
in that repo, PR #1925, card #1612).
- **ADR-043 owns:** the portable view contract, the server-side tools, and the
  generic host rules (§7, *Astrolabe as a general host*).
- **This ADR owns:** the decisions only Astrolabe can make. Which viewer opens
  from where, how the chunk viewer is retired, what happens to links already
  out there, and what Astrolabe stops offering.
- **Not repeated here:** anything ADR-043 already decides.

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
| AI | "Summarize section" via `TextToTextSummary` / `AnalyzeImages` (`SummaryService`, `/api/v1/summary`, gated on `summary_modes`) | Summarize / Ask via `ui/message` → `AgentLoop` (needs `TextToTextChatWithTools` and the agent enabled) |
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

Every file result opens the MCP App viewer: the result button, a plot click,
and a deep link. This applies only when the server lists the viewer's launch
tool in `tools/list` (ADR-043 §7). The chunk viewer stays for:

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

| Result | Server lists the viewer | Opens |
|---|---|---|
| file, PDF | yes | App viewer |
| file, PDF > 25 MB | yes, but `read_document_bytes` has no `offset` (pre-paging server) | Chunk viewer (the unpaged read would fail) |
| file, non-PDF | yes, with `read_document_text` | App viewer (text mode) |
| file, non-PDF | yes, without `read_document_text` | Chunk viewer (it shows more than excerpts) |
| file, image hit | yes, with paged `read_document_bytes` | App viewer (renders the image) |
| file, image hit | otherwise | Thumbnail only, no Open action |
| file, any | no / listing failed | Chunk viewer |
| non-file | any | Chunk viewer, until the record view is listed |

The size check applies only when the result carries a file size. When the
size is unknown, the app viewer is used.

### 3. Links already in the wild

- **Legacy URLs keep working.** `?doc_type=file&doc_id=…&chunk_start=…&chunk_end=…`
  opens through §2. When the server's `open_document` accepts offsets (ADR-043
  §5, *Focus can be given by offset*), the offsets are passed through.
  Otherwise Astrolabe passes `chunk_index` when the link carries one, and opens
  unfocused when it doesn't.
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
- **What summarizing needs from then on:** the agent. Summarize and Ask in the
  view go through `ui/message`, which Astrolabe advertises only when
  `agent_available` (ADR-043 §7). On an instance with a summary provider but
  no tool-calling provider, summarizing is no longer offered. This is
  accepted.
- **Why:** the old tier summarized one page-scoped passage, a known
  limitation documented in `DocumentViewer.vue`. The agent can read the
  document through MCP tools. Keeping both means two prompt paths and two
  provenance stories.
- **Breaking-change handling:** removing the capability lands with a
  `BREAKING CHANGE:` footer, and its PR names the release. No known consumer
  reads `summary_modes`: nextcloud-mcp-server does not, and only Astrolabe's
  own unit tests do. `agent_available` stays.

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
  - `serverTools` and `openLinks` are always advertised.
  - `serverResources` is not advertised until a resource-read proxy with a URI
    allowlist exists (ADR-043 §7).
- **The confirmation stays a Nextcloud dialog.** The native `confirm()` for
  app-tool writes is swapped for a Nextcloud dialog. Its wording uses the
  tool's `nextcloud-mcp/effect` when listed: "This saves a new copy" for
  `copy`, "This changes your file" for `in_place`.

### 6. What gets deleted, and when

1. **When §1–§3 ship:** nothing is deleted yet. The chunk viewer remains the
   fallback.
2. **Once the summary tier is removed (§4):** the summary code in
   `DocumentViewer.vue` and `utils/chunkViewer.js` goes. This step doesn't wait
   for the others.
3. **Once Astrolabe requires a server with paged bytes and `read_document_text`:**
   the chunk viewer's **file** path goes. That means `PDFViewer.vue`,
   `pdfRangeTransport.js`, `CsvViewer.vue` + `csvTable.js`, and the
   `worker-src blob:` / wasm CSP in `PageController`. Older servers then get
   the app viewer's excerpt-only view for non-PDFs and a size error for huge
   PDFs. That is a degraded path, not a broken one, and the release notes name
   the server version needed.
4. **When the record view is listed:** the rest goes. That means
   `DocumentViewer.vue`, `MarkdownViewer.vue`, `utils/chunkViewer.js`, the
   `api#chunkContext` route and `McpServerClient::getChunkContext`. The MCP
   server keeps `/api/v1/chunk-context` for older Astrolabe installs. Astrolabe
   just stops calling it.

## Testing

Per `tests/README.md`, push each check to the cheapest tier:

- **Unit (property-based):** the §2 viewer-choice function. Generate result ×
  listing × schema combinations and state the table as the model. Also the
  legacy-URL parser in §3, and the error mapping in §5.
- **Contract (Pact):** the `/mcp` interactions Astrolabe reads (`tools/list`
  metadata, `resources/read`, `open_document` `structuredContent`) are
  ADR-043 §9A. Astrolabe adds the consumer side when that card lands.
  Removing `summary_modes` changes no pact, because no consumer pacts it.
- **e2e (Playwright), one flow per feature:**
  - a PDF result opens the app viewer;
  - a legacy chunk link opens the app viewer focused on the passage;
  - a note result opens the chunk viewer;
  - with the agent disabled, the view shows no Summarize/Ask;
  - with the viewer tool missing from the listing, results fall back to the
    chunk viewer.

## Rollout (stacked PRs on this ADR)

Each layer is independently reviewable and safe to ship alone.

1. **Host gating.**
   - Host capabilities follow §5: `message` and `updateModelContext` only with
     the agent.
   - "Open in App" visibility comes from the cached listing (ADR-043 §7), with
     a fail-closed default.
   - Friendly errors in `McpAppHost`.
   - No routing change yet.
2. **Viewer choice and routing.** The §2 function and the single "Open"
   action; plot click and deep links through §2; legacy URLs (§3).
3. **New links carry `chunk_index`.** `SemanticSearchProvider` and
   `CitationCollector`.
4. **Remove the summary tier (§4).** `BREAKING CHANGE:` footer.
5. **Remove the chunk viewer's file path.** §6 step 3, once the server-side
   ADR-043 cards (paged bytes, text mode) have shipped in a release.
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
- Instances without a tool-calling provider lose summarizing (§4).
- The chunk viewer lives on, smaller, as the non-file viewer and the
  older-server fallback, until ADR-043's record view ships.
- Astrolabe's UX now depends on ADR-043's server work for full parity (text
  mode, paging, offsets). §2 keeps that dependency explicit and gated on what
  the server advertises.
