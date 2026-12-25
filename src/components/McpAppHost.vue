<template>
	<div :class="{ 'mcp-app-overlay': !inline && !page }" @click.self="close" @keydown.esc="close">
		<div v-if="collapsed" class="mcp-app-superseded">
			<span>{{ t('astrolabe', 'Superseded by a later proposal') }}</span>
			<NcButton variant="tertiary" @click="showSuperseded = true">
				{{ t('astrolabe', 'Show') }}
			</NcButton>
		</div>
		<div v-show="!collapsed"
			ref="shell"
			class="mcp-app-shell"
			:class="{ fullscreen: displayMode === 'fullscreen', inline, page }">
			<h2 v-if="page" class="mcp-app-page-title">
				{{ title }}
			</h2>
			<div v-else class="mcp-app-bar">
				<strong>{{ title }}</strong>
				<NcButton v-if="compact"
					class="mcp-app-bar-action"
					variant="primary"
					@click="displayMode = 'fullscreen'">
					{{ t('astrolabe', 'Open viewer') }}
				</NcButton>
				<NcButton v-if="(!inline && !page) || displayMode === 'fullscreen'"
					class="mcp-app-bar-action"
					variant="tertiary"
					@click="close">
					{{ t('astrolabe', 'Close') }}
				</NcButton>
			</div>
			<!-- The card has no answers panel, so an error shows here. -->
			<NcNoteCard v-if="compact && error" type="error" class="mcp-app-card-error">
				{{ error }}
			</NcNoteCard>
			<NcNoteCard v-if="notice" type="warning" class="mcp-app-notice">
				{{ notice }}
			</NcNoteCard>
			<!-- Hidden, not removed, while compact: removing the iframe would reload the view. -->
			<div class="mcp-app-body" :class="{ compact }">
				<iframe
					ref="frame"
					:src="viewUrl"
					:title="title"
					sandbox="allow-scripts"
					:style="{ height: frameHeight + 'px' }" />
				<aside v-if="answers.length || error" class="mcp-app-side">
					<div class="mcp-app-side-bar">
						<strong>{{ t('astrolabe', 'Assistant') }}</strong>
						<NcButton variant="tertiary" :aria-label="t('astrolabe', 'Hide the answers panel')" @click="closeSide">
							{{ t('astrolabe', 'Hide') }}
						</NcButton>
					</div>
					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>
					<div v-for="(a, i) in answers" :key="i" class="mcp-app-answer">
						<p class="q" :title="a.question">
							{{ label(a.question) }}
						</p>
						<NcLoadingIcon v-if="a.pending" />
						<p v-else-if="a.failed" class="a failed">
							{{ a.answer }}
						</p>
						<NcRichText
							v-else
							class="a"
							:text="a.answer"
							useMarkdown />
					</div>
				</aside>
			</div>
		</div>
	</div>
</template>

<script>
// MCP Apps host (ext io.modelcontextprotocol/ui), exploratory POC. The protocol
// (initialize handshake, version negotiation, notifications) is ext-apps'
// AppBridge; this component supplies only the Nextcloud parts. The view runs
// opaque-origin (sandbox without allow-same-origin) from our own route, and
// every tool call is proxied through McpAppController with the user's token,
// so the bridge gets no MCP client of its own.
import { AppBridge, PostMessageTransport } from '@modelcontextprotocol/ext-apps/app-bridge'
import axios from '@nextcloud/axios'
import { showConfirmation, showError } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRichText from '@nextcloud/vue/components/NcRichText'
import { confirmationPrompt, failureKind, hostCapabilities, resultText } from '../utils/mcpAppHost.js'
import { notify, pickFiles } from '../utils/nextcloudUi.js'
import { answerUiRequest, hostStyles, UI_CAPABILITY, UI_KEY } from '../utils/pluginPages.js'
import { effectiveTheme, PREFERS_DARK, watchColorScheme } from '../utils/theme.js'
import { DOCUMENT_VIEW_URI, focusMissed, RECORD_TOOL, RECORD_VIEW_URI, recordFocusMissed } from '../utils/viewerChoice.js'

// Below this width (px) an inline viewer is too cramped to use (the Assistant
// modal's chat column is ~270px), so the widget shows a card that opens it
// fullscreen instead. Deliberately just under the ~565px that column gets
// with the conversation list collapsed, where the viewer is still usable.
const NARROW = 560

export default {
	name: 'McpAppHost',
	components: { NcButton, NcLoadingIcon, NcNoteCard, NcRichText },
	props: {
		// The document viewer's file, or null when `record` is set.
		fileId: { type: Number, default: null },
		// The record viewer's record, { docType, docId }: opens it instead of a file.
		record: { type: Object, default: null },
		// A server-advertised view to open fileId in instead of the document
		// viewer, { uri, tool }, from launchEntries() (ADR-044 §3): its launch
		// tool gets only the file_id (and a proposal). A null tool (a chat link
		// names only the view) lets the server pick the view's launch tool.
		launch: { type: Object, default: null },
		// The reference widget's focus (reference.js reads it from the link).
		chunkIndex: { type: Number, default: null },
		// The launch tool's focus arguments, as appFocus() returns them for
		// open_document ({ chunk_start, chunk_end } or { chunk_index }) and
		// recordFocus() for open_record; overrides chunkIndex.
		focus: { type: Object, default: null },
		// Embedded as a reference widget (e.g. Assistant chat) instead of a modal.
		inline: { type: Boolean, default: false },
		// A page of the app's own, opened from its navigation (a `navigation`
		// launch): no file, so the launch tool gets no arguments, and it fills
		// the content area instead of floating over it.
		page: { type: Boolean, default: false },
		// Shared with reference.js: { superseded } once a later message opens this file.
		state: { type: Object, default: null },
		// Opaque id of model-proposed redactions; the server swaps it for redact_text.
		proposal: { type: String, default: null },
		// AssistantCapabilities::isAgentAvailable() as this page loaded it: gates
		// the `message` and `updateModelContext` capabilities (ADR-0001 §5).
		agentAvailable: { type: Boolean, default: false },
	},

	emits: ['close', 'openFile'],
	data() {
		return {
			viewUrl: generateUrl('/apps/astrolabe/mcp-app/view?uri={uri}', { uri: this.launch?.uri ?? (this.record ? RECORD_VIEW_URI : DOCUMENT_VIEW_URI) }),
			// A page is titled by its navigation label until its launch tool names one.
			title: (this.page && this.launch?.label) || t('astrolabe', 'Document'),
			displayMode: 'inline',
			narrow: false,
			frameHeight: 600,
			answers: [],
			error: '',
			notice: '',
			openResult: null,
			viewReady: false,
			showSuperseded: false,
		}
	},

	computed: {
		// Hidden, not unmounted: the iframe keeps its state if shown again.
		collapsed() {
			return Boolean(this.state?.superseded) && !this.showSuperseded
		},

		// Inline in a column too narrow for the viewer: show a card that opens it fullscreen.
		compact() {
			return this.inline && this.narrow && this.displayMode !== 'fullscreen'
		},

		// The view this host embeds, which also names the tools it may call.
		viewUri() {
			return this.launch?.uri ?? (this.record ? RECORD_VIEW_URI : DOCUMENT_VIEW_URI)
		},
	},

	watch: {
		// Superseded while fullscreen: leave fullscreen too, so no hidden popover stays open.
		collapsed(isCollapsed) {
			if (isCollapsed && this.displayMode === 'fullscreen') {
				this.displayMode = 'inline'
			}
		},

		// Teleporting the shell would move the iframe and reload the view
		// (losing staged regions). Fullscreen instead lifts it into the popover
		// top layer, which does not move it, and hides NC's header/navigation
		// for browsers without popover support.
		displayMode(mode) {
			document.body.classList.toggle('mcp-app-fullscreen', mode === 'fullscreen')
			this.topLayer(mode === 'fullscreen')
			this.bridge?.sendHostContextChange({ displayMode: mode })
		},
	},

	mounted() {
		if (!this.page && (this.record ? !(Number.isInteger(this.record.docId) && typeof this.record.docType === 'string') : !Number.isInteger(this.fileId))) {
			this.error = t('astrolabe', 'This result has no ID to open.')
			return
		}
		if (this.inline) {
			// Not in data(): it needs no reactivity.
			this.widthObserver = new ResizeObserver(([entry]) => {
				this.narrow = entry.contentRect.width < NARROW
			})
			this.widthObserver.observe(this.$el)
			// Set now, not on the observer's first callback, so a narrow widget never flashes the viewer.
			this.narrow = this.$el.clientWidth < NARROW
		}
		// Not in data(): a Vue proxy would break the bridge's private fields.
		this.bridge = this.createBridge()
		this.stopThemeWatch = watchColorScheme(window.matchMedia(PREFERS_DARK), () => this.sendTheme())
		const win = this.$refs.frame.contentWindow
		this.bridge.connect(new PostMessageTransport(win, win)).catch((e) => {
			this.error = e.message
		})
		// The host calls the tool itself, then pushes the result once the view is initialized.
		const launchTool = this.launch ? this.launch.tool : (this.record ? RECORD_TOOL : 'open_document')
		this.callTool(launchTool ?? '', this.toolArgs(), false, !launchTool).then((r) => {
			if (r?.isError) {
				// Not pushed to the view: it would show the raw upstream text.
				this.error = this.openError({ text: resultText(r) })
				return
			}
			this.openResult = r
			this.title = r.structuredContent?.title || this.title
			// Offsets point into the indexed text, so after an edit and re-index
			// they may match nothing. The view then opens unfocused; say so
			// rather than leave the user looking for the passage (ADR-0001 §3).
			// Relies on ADR-043 §5: a server that takes offsets echoes the chunk
			// it resolved as focus_chunk. Pinned by board 11 card #1769. The record
			// viewer answers `focus` instead (ADR-043 §10).
			if ((this.record ? recordFocusMissed : focusMissed)(this.requestedFocus(), r)) {
				this.notice = t('astrolabe', 'The passage this link points to could not be found in the current version of the document.')
			}
			this.pushResult()
		}).catch((e) => {
			this.error = this.openError({ status: e.response?.status, error: e.response?.data?.error })
		})
	},

	beforeUnmount() {
		this.widthObserver?.disconnect()
		this.stopThemeWatch?.()
		document.body.classList.remove('mcp-app-fullscreen')
		this.topLayer(false)
		const bridge = this.bridge
		bridge?.teardownResource({ reason: 'closed' })
			.catch(() => {})
			.finally(() => bridge.close())
	},

	methods: {
		createBridge() {
			const themed = this.themeContext()
			// What ui/initialize answers with: sendTheme() compares against it.
			this.sentTheme = themed.theme
			const bridge = new AppBridge(null, { name: 'Astrolabe', version: '0' }, {
				...hostCapabilities({ agentAvailable: this.agentAvailable, modelContext: !this.record && !this.page }),
				...(this.page && { experimental: { [UI_KEY]: UI_CAPABILITY } }),
			}, {
				hostContext: {
					// An OS colour-scheme switch re-sends these (sendTheme), so the view follows it without a reload.
					...themed,
					displayMode: this.displayMode,
					availableDisplayModes: ['inline', 'fullscreen'],
					containerDimensions: { maxHeight: Math.round(window.innerHeight * 0.85) },
					locale: document.documentElement.lang || 'en',
					platform: 'web',
				},
			})
			bridge.oninitialized = () => {
				this.viewReady = true
				// A switch between createBridge() and now was not sent: send it now.
				this.sendTheme()
				this.pushResult()
			}
			bridge.oncalltool = async ({ name, arguments: args }) => {
				let prompt
				try {
					return await this.callTool(name, args || {})
				} catch (err) {
					// The server says which calls write (409 + confirm). The view is
					// third-party HTML, so the user's say-so is asked here, in the host,
					// where the view cannot click for them. For an ordinary write a
					// session could POST confirmed itself (the guard is against the
					// view); for a person-confirmed tool (nextcloud-mcp-server ADR-047)
					// the dialog shows the server's summary of the change, and only a
					// browser login's confirmation is recorded for the server.
					if (err.response?.status !== 409) {
						throw new Error(err.response?.data?.error || err.message, { cause: err })
					}
					prompt = confirmationPrompt(err.response.data, name)
				}
				if (!prompt.ask) {
					// summary_unavailable: nothing to confirm, so no Continue button.
					showError(prompt.error)
					return { content: [{ type: 'text', text: prompt.error }], isError: true }
				}
				// The summary is plain text from this host's API, never from the view:
				// substituted unescaped, and the dialogs render it as text, not HTML.
				const plain = { escape: false }
				const title = prompt.title
				const summary = prompt.summary
				// shortcut: the document viewer still asks with native confirm(); pages use Nextcloud's dialog, move the viewer over too if it jars.
				let ok
				if (this.page) {
					const text = summary
						? t('astrolabe', '“{page}” wants to make this change: {summary}', { page: this.title, summary }, undefined, plain)
						: t('astrolabe', '“{page}” wants to do this. It can change your files.', { page: this.title })
					ok = await showConfirmation({
						name: title,
						text,
						labelConfirm: t('astrolabe', 'Continue'),
						labelReject: t('astrolabe', 'Cancel'),
					})
				} else {
					ok = window.confirm(summary
						? t('astrolabe', 'The document viewer wants to: {title}. {summary} Continue?', { title, summary }, undefined, plain)
						: t('astrolabe', 'The document viewer wants to: {title}. This changes your files. Continue?', { title }))
				}
				if (!ok) {
					return { content: [{ type: 'text', text: 'The user cancelled the change.' }], isError: true }
				}
				try {
					return await this.callTool(name, args || {}, true)
				} catch (err) {
					throw new Error(err.response?.data?.error || err.message, { cause: err })
				}
			}
			// Handled only when advertised (hostCapabilities): without the agent
			// nothing answers a message or reads the model context.
			if (this.agentAvailable) {
				bridge.onmessage = async (params) => {
					// Fire and forget: ask() reports its own failure in the side panel.
					void this.ask(params.content?.map((c) => c.text).filter(Boolean).join('\n') || '')
					return {}
				}
			}
			// Stored against the file, so only the document viewer has a context to keep.
			if (this.agentAvailable && !this.record && !this.page) {
				bridge.onupdatemodelcontext = async (params) => {
					// Kept server-side so the user's next chat turn sees the viewer's state.
					const text = params.content?.map((c) => c.text).filter(Boolean).join('\n')
					if (text) {
						axios.post(generateUrl('/apps/astrolabe/api/v1/mcp-app/model-context'), { fileId: this.fileId, text }).catch(() => {})
					}
					return {}
				}
			}
			if (this.page) {
				bridge.fallbackRequestHandler = (request) => answerUiRequest(request, this.title, { pickFiles, notify, openFile: (file) => this.$emit('openFile', file) })
			}
			bridge.onopenlink = async ({ url }) => {
				if (/^https?:\/\//.test(url || '')) {
					window.open(url, '_blank', 'noopener')
				}
				return {}
			}
			bridge.onrequestdisplaymode = async ({ mode }) => {
				this.displayMode = mode === 'fullscreen' ? 'fullscreen' : 'inline'
				return { mode: this.displayMode }
			}
			bridge.onsizechange = ({ height }) => {
				if (this.displayMode === 'inline' && height) {
					this.frameHeight = Math.min(height, Math.round(window.innerHeight * 0.85))
				}
			}
			return bridge
		},

		// The theme, and for a page Nextcloud's look, as this page shows them now.
		themeContext() {
			const body = document.body
			const theme = effectiveTheme((selector) => body.matches(selector), window.matchMedia(PREFERS_DARK).matches)
			return {
				...(this.page && hostStyles((name) => getComputedStyle(body).getPropertyValue(name))),
				theme,
			}
		},

		// Tell an initialized view the theme changed; nothing when it has not.
		sendTheme() {
			if (!this.viewReady || !this.bridge) {
				return
			}
			const context = this.themeContext()
			if (context.theme === this.sentTheme) {
				return
			}
			this.sentTheme = context.theme
			this.bridge.sendHostContextChange(context)
		},

		// First line, capped: a Summarize "question" is the whole passage.
		label(question) {
			const line = (question || '').trim().split('\n', 1)[0]
			return line.length > 80 ? line.slice(0, 79) + '…' : line
		},

		// The focus open_document is asked for: the given one, else chunkIndex.
		requestedFocus() {
			if (this.focus) {
				return this.focus
			}
			return this.chunkIndex === null ? {} : { chunk_index: this.chunkIndex }
		},

		toolArgs() {
			if (this.page) {
				return {}
			}
			if (this.record) {
				return { doc_type: this.record.docType, doc_id: this.record.docId, ...this.requestedFocus() }
			}
			const args = this.launch ? { file_id: this.fileId } : { file_id: this.fileId, ...this.requestedFocus() }
			if (this.proposal) {
				args.proposal = this.proposal
			}
			return args
		},

		pushResult() {
			if (!this.viewReady || !this.openResult) {
				return
			}
			// JSON copies: Vue's reactive proxies are not structured-cloneable.
			this.bridge.sendToolInput({ arguments: JSON.parse(JSON.stringify(this.toolArgs())) })
			this.bridge.sendToolResult(JSON.parse(JSON.stringify(this.openResult)))
		},

		/**
		 * The message shown when opening the document failed, worded for people
		 * rather than the raw upstream text.
		 *
		 * @param {{ status?: number, error?: string, text?: string }} failure what failed
		 * @return {string}
		 */
		openError(failure) {
			switch (failureKind(failure)) {
				case 'forbidden':
					return t('astrolabe', 'You no longer have access to this document.')
				case 'not_found':
					return t('astrolabe', 'This document is no longer in the search index.')
				// McpClientFactory's sentence, passed through by McpAppController.
				case 'unreachable':
					return failure.error || t('astrolabe', 'Astrolabe could not reach the MCP server, so it cannot search your content. An administrator needs to check the connection settings.')
				// McpAppController's own errors are written for users.
				case 'host':
					return failure.error
				default:
					return t('astrolabe', 'The document could not be opened.')
			}
		},

		async callTool(name, args, confirmed = false, launch = false) {
			const { data } = await axios.post(generateUrl('/apps/astrolabe/api/v1/mcp-app/tools/call'), { name, arguments: args, uri: this.viewUri, confirmed, launch })
			return data
		},

		/**
		 * Show the shell in (or take it out of) the top layer. In the Assistant
		 * modal, a transformed ancestor makes `position: fixed` relative to the
		 * modal, so a fullscreen shell overflowed the screen and its tray was
		 * unreachable. The top layer ignores every ancestor.
		 *
		 * @param {boolean} on whether the shell should cover the viewport
		 */
		topLayer(on) {
			const el = this.$refs.shell
			if (!el?.showPopover) {
				return
			}
			if (on && !el.matches(':popover-open')) {
				el.setAttribute('popover', 'manual')
				el.showPopover()
			} else if (!on && el.hasAttribute('popover')) {
				if (el.matches(':popover-open')) {
					el.hidePopover()
				}
				el.removeAttribute('popover')
			}
		},

		close() {
			if (this.inline || this.page) {
				// Inline: closing only leaves fullscreen; the widget stays in the chat.
				this.displayMode = 'inline'
				return
			}
			this.$emit('close')
		},

		// Closing drops the answers (a pending one is discarded when it lands:
		// ask() mutates an entry no longer in the list) and the error.
		closeSide() {
			this.answers = []
			this.error = ''
		},

		// ui/message: answered by the agent in the side panel, not the chat.
		async ask(question) {
			this.answers.unshift({ question, answer: '', pending: true, failed: false })
			// Mutate the reactive proxy, not the raw object, or nothing re-renders.
			const entry = this.answers[0]
			try {
				const { data } = await axios.post(generateUrl('/apps/astrolabe/api/v1/mcp-app/message'), {
					// The viewer state reaches the model server-side, fenced as data.
					text: question,
				})
				entry.answer = data.output
			} catch (err) {
				entry.failed = true
				entry.answer = t('astrolabe', 'The assistant could not answer: {error}', { error: err.response?.data?.error || err.message })
			}
			entry.pending = false
		},
	},
}
</script>

<style>
body.mcp-app-fullscreen #header,
body.mcp-app-fullscreen .app-navigation,
body.mcp-app-fullscreen #app-navigation-vue {
	visibility: hidden !important;
}
</style>

<style scoped>
.mcp-app-overlay { position: fixed; inset: 0; background: rgba(0, 0, 0, .5); z-index: 10000; display: flex; align-items: center; justify-content: center; }

.mcp-app-shell { background: var(--color-main-background); border-radius: var(--border-radius-large); width: min(1200px, 95vw); max-height: 95vh; display: flex; flex-direction: column; overflow: hidden; }

.mcp-app-shell.inline { width: 100%; max-height: none; border: 1px solid var(--color-border); }

.mcp-app-shell.page .mcp-app-bar { padding-inline-start: calc(var(--default-clickable-area) + 16px); }

.mcp-app-shell.page { width: 100%; height: calc(100vh - var(--header-height, 50px)); max-height: none; border-radius: 0; }

/* Clears the button that opens the navigation. */
.mcp-app-page-title { margin: 0; padding: 44px 24px 16px var(--default-clickable-area); font-size: 22px; font-weight: 600; }

.mcp-app-shell.inline.fullscreen { position: fixed; inset: 0; z-index: 10000; }

.mcp-app-shell.fullscreen { width: 100vw; height: 100vh; max-height: 100vh; border-radius: 0; }

/* Undo the UA popover box (centred, bordered, fit-content). */
.mcp-app-shell.fullscreen:popover-open { inset: 0; margin: 0; padding: 0; border: 0; max-width: none; color: inherit; }

.mcp-app-superseded { display: flex; justify-content: space-between; align-items: center; padding: 4px 12px; border: 1px dashed var(--color-border); border-radius: var(--border-radius-large); color: var(--color-text-maxcontrast); }

.mcp-app-bar { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 8px 12px; border-bottom: 1px solid var(--color-border); }

.mcp-app-bar strong { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

.mcp-app-bar-action { flex-shrink: 0; }

.mcp-app-card-error, .mcp-app-notice { margin: 8px 12px; }

.mcp-app-body { display: flex; min-height: 0; flex: 1; }

.mcp-app-body.compact { display: none; }

.mcp-app-body iframe { flex: 1; border: 0; min-width: 0; }

.fullscreen .mcp-app-body iframe, .page .mcp-app-body iframe { height: auto !important; }

.mcp-app-side { width: 340px; overflow: auto; padding: 12px; border-inline-start: 1px solid var(--color-border); }

.mcp-app-side-bar { display: flex; justify-content: space-between; align-items: center; margin: -4px 0 8px; }

.mcp-app-answer { margin-bottom: 16px; }

.mcp-app-answer .q { font-weight: bold; }

.mcp-app-answer .a.failed { white-space: pre-wrap; color: var(--color-error-text); }
</style>
