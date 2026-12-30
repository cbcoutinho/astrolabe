# ADR-0003 (Astrolabe): What the Assistant's prompt says, and who may change it

## Status

Proposed — 2026-12-30. Deck card #2877.

Dates are UTC.

## Context

Astrolabe answers Nextcloud Assistant chats as a context-agent provider
(`AbstractContextAgentProvider`, `AgentLoop`). Its system prompt used to be one
constant with two slots (the instance address and a read-only or
confirm-before-write sentence), followed by the `Now:` line and, when sent, the
Assistant's memories.

The Nextcloud Assistant (read in `nextcloud/assistant` at `v4.3.0`) also sends
`user_instructions`, the admin's (and optionally the user's) instructions from
the Assistant settings, but only to a provider whose optional input shape
declares that key. It is the session's stored system message, so a changed
Assistant setting reaches new chats; scheduled tasks build it fresh on every
run. With nothing configured, the Assistant's default text sets a persona,
politeness, clarifying questions, the user's language and markdown.

Prompt wording is tuned often, and each change has needed a release. What the
code enforces does not depend on prompt text: the agent token's scopes and the
MCP server's filtering apply the user's access rights, writes stop at the
server's question and only a confirmation repeats the call, and the Sources
list and viewer links come from tool results only (`CitationCollector`,
`stripViewerLinks()`).

## Decision 1: what belongs where

Astrolabe's prompt says how to use Astrolabe's tools, links and viewer.
Persona, tone, language, format, date style and house rules belong to the
admin, in the Assistant settings.

Inside Astrolabe's part, a paragraph is **code-owned** (always built by code,
never replaceable by the setting of Decision 2) when it carries a value filled
in per turn, or when it describes something the code does and so changes
together with the code. Every other paragraph is **editable guidance**:
wording that adapts the model to the tools, which an admin may tune for their
model.

| Paragraph | Verdict | Reason |
|---|---|---|
| P1: the tools read the user's own content; name the documents used; say so when nothing is found | Editable guidance | The agent needs it to use the tools and to make the Sources list meaningful; an organisation may reasonably tune it, for example to allow general knowledge. |
| P2: titles only, no links of its own, no source list; write an item's `[[L<n>]]` marker after its name | Code-owned | It describes `CitationCollector`. A model that writes its own links produces links that do not work. Reworded slightly to read on its own after the guidance. The marker rule (Deck card #895) is part of P2 for the same reason: `CitationCollector` issues the `link_ref`s and replaces the markers, so the rule describes code, and guidance an admin saves must not be able to drop it. |
| P3: the instance address, and substituting placeholder addresses | Code-owned | Filled in per turn from `IURLGenerator`, the same source as the citation links. |
| P4: prefer `nc_semantic_search` | Editable guidance | Tool choice; tuning it per model is the main reason for the setting. |
| P5: call tools with the declared types, one at a time | Editable guidance | Tool-calling skill differs between models. |
| P6: dates (what remains after the conversion moved to code: ISO 8601 with an offset in tool arguments) | Editable guidance | Date style in answers goes to the admin or to code, never back into this prompt. |
| P7: read-only, or confirm before a write | Code-owned | Chosen per turn by `offersWrites()`; states what `ConfirmationGate` enforces. |
| P8: redaction viewer: call the opening tool again, never reuse a viewer link | Code-owned | Describes `stripViewerLinks()` and the proposal store. |
| `Now:` line | Code-owned | Per turn. |
| Persona, tone, language, markdown, clarifying questions | Left to the admin | The Assistant already sends these; Astrolabe adds none. |

Nothing moves out of the prompt into new code here: P2, P3, P7, P8 and the
`Now:` line are already backed by code.

The system prompt is built in this order, parts separated by a blank line:
the editable guidance; the code-owned paragraphs; the `Now:` line; when sent,
the Assistant's instructions in a labelled block that says they set persona,
tone, language and format and that Astrolabe's statements about tools, links
and sources win a conflict; when sent, the memories block.

Rejected alternatives:

- **Moving P1, P4 and P5 to the admin as well.** An admin who has never seen
  Astrolabe's tools cannot write them, and the Assistant's default text does
  not cover them, so the agent would lose them on most installs.
- **Keeping P1–P8 together as one editable block.** A replacement could drop
  the address, the write sentence or the link rule, and state the opposite of
  what the code does.
- **Making P4 and P8 depend on whether that tool is offered.** Worth doing, but
  it changes behaviour on a decision about the boundary; left for later.

## Decision 2: an Astrolabe admin setting for the editable guidance

Astrolabe gets one admin setting, **Tool guidance for the model** (app config
key `agent_tool_guidance`). It replaces only the editable guidance. The
code-owned paragraphs, the `Now:` line, the Assistant's instructions and the
memories are always added by code, whatever the setting holds. An empty value
means the built-in guidance of the running release. It is read on every turn,
so a change applies from the next message, and it is used for the viewer chat
too, which gets no Assistant instructions.

It is saved through Astrolabe's own admin form and an admin-only route,
`GET`/`PUT /apps/astrolabe/api/admin/agent-tool-guidance`. A value longer than
8,000 characters is refused.

**Stale notice and reset.** On save, Astrolabe stores the SHA-256 of the
built-in guidance the admin saw (`agent_tool_guidance_base`). When the running
release's built-in guidance has a different fingerprint, the admin page shows
that the built-in guidance changed since the value was saved, with the new
built-in text to compare, and a **Reset to built-in** button. Reset deletes
both keys, and so does saving an empty value, a whitespace-only value or the
exact built-in text. `occ config:app:delete astrolabe agent_tool_guidance` is
the command-line way back.

Reasons:

- Prompt wording must be able to change without a release. Only a replacement
  allows that: text added after the built-in prompt cannot fix a built-in
  sentence that misleads a given model.
- Limiting the replacement to the editable guidance keeps the per-turn parts,
  and the statements about what the code does, true and present.
- Nothing the code enforces depends on prompt text, so neither the setting nor
  the Assistant's instructions can switch off confirmations, access rights or
  tool-sourced citations.

Rejected alternatives:

- **No setting, only `user_instructions`.** It does nothing for changing
  wording without a release, and the Assistant's instructions are shared with
  plain chat and every other agent, so tool advice for Astrolabe does not
  belong there.
- **Extra text added after the built-in prompt.** It cannot correct the
  built-in wording, and it duplicates what `user_instructions` already gives:
  two places for the same kind of text.
- **Replacing the whole prompt, with placeholders for the per-turn values.** A
  missing or mistyped placeholder silently drops the address or the write
  sentence; an admin could state the opposite of what the code does; and it
  goes stale with every release.
- **A field in the existing declarative settings form.** It cannot show the
  stale notice or a reset button, and a multi-line prompt does not fit its
  single-line fields.

## Consequences

- Each prompt change in a release that touches the built-in guidance changes
  its fingerprint, and admins with a saved replacement see the stale notice.
- Changing a code-owned paragraph needs a release, by design.
- Since Deck card #895, links the model writes keep their address only when the
  model was given it this turn or in this chat (a row's address, a tool result's
  text, the user's message, an earlier message); any other link loses its
  address in code. P2 stays code-owned and still asks the model not to write
  links, and its marker rule is how an item gets a working link on its own line.
  The Assistant's instructions and the saved tool guidance count as given too,
  so an admin can ask for a link to a policy page.
- Remaining risk: an address inside a document the model read this turn (a
  note's text, a file's content) stays clickable, whoever wrote that document.
  The address check proves only that the model was handed the address, not that
  it is trustworthy; a planted link in a shared document can reach the answer.
