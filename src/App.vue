<template>
	<NcContent appName="astrolabe">
		<NcAppNavigation>
			<template #list>
				<NcAppNavigationItem
					:name="t('astrolabe', 'Semantic Search')"
					:active="activeSection === 'search'"
					@click="activeSection = 'search'">
					<template #icon>
						<Magnify :size="20" />
					</template>
				</NcAppNavigationItem>

				<NcAppNavigationItem
					:name="t('astrolabe', 'Index Status')"
					:active="activeSection === 'status'"
					@click="activeSection = 'status'; $refs.indexStatus.load()">
					<template #icon>
						<ChartBox :size="20" />
					</template>
				</NcAppNavigationItem>

				<!-- Server-advertised pages (ADR-044 §3), e.g. a plugin's. -->
				<NcAppNavigationItem
					v-for="entry in navEntries"
					:key="entry.uri"
					:name="entry.label"
					:active="activeSection === 'view:' + entry.uri"
					@click="openNavEntry(entry)">
					<template #icon>
						<component :is="navIcon(entry.icon)" :size="20" />
					</template>
				</NcAppNavigationItem>
			</template>

			<template #footer>
				<ul class="app-navigation-entry__settings">
					<NcAppNavigationItem
						:name="t('astrolabe', 'Settings')"
						@click="goToSettings">
						<template #icon>
							<Cog :size="20" />
						</template>
					</NcAppNavigationItem>
				</ul>
			</template>
		</NcAppNavigation>

		<NcAppContent>
			<!-- Search Section -->
			<div v-show="activeSection === 'search'" class="mcp-section">
				<div class="mcp-section-header">
					<h2>{{ t('astrolabe', 'Semantic Search') }}</h2>
					<p class="mcp-description">
						{{ t('astrolabe', 'Search your indexed content using semantic similarity. Find documents by meaning, not just keywords.') }}
					</p>
				</div>

				<SearchForm
					v-model:query="query"
					v-model:algorithm="algorithm"
					v-model:selectedDocTypes="selectedDocTypes"
					v-model:limit="limit"
					v-model:granularity="granularity"
					v-model:minRelevance="minRelevance"
					v-model:modifiedAfter="modifiedAfter"
					v-model:modifiedBefore="modifiedBefore"
					v-model:pathPrefixes="pathPrefixes"
					v-model:dateRangeError="dateRangeError"
					:algorithmOptions="algorithmOptions"
					:docTypeOptions="docTypeOptions"
					:relevanceApplies="relevanceApplies"
					:loading="loading"
					@search="performSearch(false)" />

				<!-- Loading State -->
				<div v-if="loading" class="mcp-loading">
					<NcLoadingIcon :size="32" />
					<span>{{ t('astrolabe', 'Searching…') }}</span>
					<!-- A search that needs the embedding service can wait on it
						 for a while (e.g. a GPU starting up): say so, and let the
						 user stop waiting. -->
					<template v-if="searchSlow">
						<span class="mcp-slow-hint">
							{{ t('astrolabe', 'Still searching. The embedding service may be starting up.') }}
						</span>
						<NcButton variant="tertiary" @click="cancelSearch">
							{{ t('astrolabe', 'Cancel') }}
						</NcButton>
					</template>
				</div>

				<!-- Timed out: the embedding service did not answer. Keyword search
					 does not need it, so offer that instead of a dead end. -->
				<NcNoteCard v-if="searchTimedOut" type="warning" class="mcp-error">
					<div>{{ error }}</div>
					<div class="mcp-error-actions">
						<NcButton variant="secondary" @click="performSearch()">
							{{ t('astrolabe', 'Try again') }}
						</NcButton>
						<NcButton
							v-if="canSearchByKeyword"
							variant="primary"
							@click="searchByKeyword">
							{{ t('astrolabe', 'Search by keyword instead') }}
						</NcButton>
					</div>
				</NcNoteCard>

				<!-- The MCP server has no app password for this user, so it
					 cannot search for them until they enable indexing. -->
				<NcNoteCard v-else-if="provisioningRequired" type="info" class="mcp-error">
					<div>{{ error }}</div>
					<div class="mcp-error-actions">
						<NcButton variant="primary" @click="goToSettings">
							{{ t('astrolabe', 'Open settings') }}
						</NcButton>
					</div>
				</NcNoteCard>

				<!-- Error State -->
				<NcNoteCard v-else-if="error" type="error" class="mcp-error">
					<div>{{ error }}</div>
				</NcNoteCard>

				<!-- Results -->
				<div v-if="results.length > 0 && !loading" class="mcp-results">
					<div class="mcp-results-header">
						<span>
							{{ filteredResults.length }} {{ t('astrolabe', 'results') }}
							<span v-if="filteredResults.length !== results.length" class="mcp-filter-info">
								({{ results.length - filteredResults.length }} {{ t('astrolabe', 'filtered by score') }})
							</span>
							<span v-if="rerankedUsed" class="mcp-filter-info">
								· {{ t('astrolabe', 'reranked') }}
							</span>
						</span>
						<span class="mcp-algorithm-badge">{{ algorithmUsed }}</span>
					</div>

					<!-- 3D Visualization -->
					<SearchResultsPlot
						v-if="showVisualization && coordinates.length > 0"
						ref="resultsPlot"
						v-model:showQueryPoint="showQueryPoint"
						:results="filteredResultsAndCoords.results"
						:coordinates="filteredResultsAndCoords.coordinates"
						:queryCoords="queryCoords"
						:scoreRange="scoreRange"
						:uncalibratedRange="uncalibratedRange"
						@select="openResult" />

					<div class="mcp-results-list">
						<SearchResultItem
							v-for="(result, index) in filteredResults"
							:key="result.id || index"
							:result="result"
							:relevancePercent="relevancePercent(result)"
							:previewBroken="!!brokenPreviews[result.id]"
							:viewer="viewerFor(result)"
							:launches="launchesOf(result)"
							@open="openResult"
							@launch="openLaunch"
							@previewError="brokenPreviews[$event.id] = true" />
					</div>
				</div>

				<!-- No Results -->
				<NcEmptyContent
					v-if="searched && results.length === 0 && !loading && !error"
					:name="t('astrolabe', 'No results found')"
					:description="t('astrolabe', 'Try a different query or search algorithm.')">
					<template #icon>
						<Magnify />
					</template>
				</NcEmptyContent>

				<!-- Initial State -->
				<NcEmptyContent
					v-if="!searched && !loading"
					:name="t('astrolabe', 'Semantic Search')"
					:description="t('astrolabe', 'Enter a query above to search your indexed content.')">
					<template #icon>
						<Magnify />
					</template>
				</NcEmptyContent>
			</div>

			<McpAppHost
				v-if="activeNav"
				:key="activeNav.uri"
				page
				:launch="{ uri: activeNav.uri, tool: activeNav.tool, label: activeNav.label }"
				:agentAvailable="agentAvailable"
				@openFile="openResult({ doc_type: 'file', metadata: { path: $event.title }, ...$event })" />

			<!-- Index Status Section -->
			<IndexStatus v-show="activeSection === 'status'" ref="indexStatus" />
		</NcAppContent>

		<McpAppHost
			v-if="mcpApp"
			:key="JSON.stringify(mcpApp)"
			:fileId="mcpApp.fileId ?? null"
			:record="mcpApp.record ?? null"
			:launch="mcpApp.launch ?? null"
			:focus="mcpApp.focus"
			:agentAvailable="agentAvailable"
			@close="mcpApp = null" />
	</NcContent>
</template>

<script>
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import { markRaw } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import AccountSearch from 'vue-material-design-icons/AccountSearchOutline.vue'
import Basket from 'vue-material-design-icons/BasketOutline.vue'
import Briefcase from 'vue-material-design-icons/BriefcaseOutline.vue'
import ChartBox from 'vue-material-design-icons/ChartBox.vue'
import Clipboard from 'vue-material-design-icons/ClipboardTextOutline.vue'
import Cog from 'vue-material-design-icons/Cog.vue'
import FileDocument from 'vue-material-design-icons/FileDocumentOutline.vue'
import Folder from 'vue-material-design-icons/FolderOutline.vue'
import Inbox from 'vue-material-design-icons/InboxOutline.vue'
import Magnify from 'vue-material-design-icons/Magnify.vue'
import Puzzle from 'vue-material-design-icons/PuzzleOutline.vue'
import ShieldAccount from 'vue-material-design-icons/ShieldAccount.vue'
import ShieldLock from 'vue-material-design-icons/ShieldLockOutline.vue'
import IndexStatus from './components/IndexStatus.vue'
import McpAppHost from './components/McpAppHost.vue'
import SearchForm from './components/SearchForm.vue'
import SearchResultItem from './components/SearchResultItem.vue'
import SearchResultsPlot from './components/SearchResultsPlot.vue'
import { documentUrl } from './utils/documentUrl.js'
import { hasUncalibrated as anyUncalibrated, scoreRange as computeScoreRange, displayRelevance, relevancePredicate, UNCALIBRATED } from './utils/relevance.js'
import { pathFilterApplicable, toRfc3339 } from './utils/searchFilters.js'
import { suspensionMessage } from './utils/suspension.js'
import { appFocus, chooseViewer, launchEntries, launchesFor, listing, parseLink, recordFocus, recordTypes } from './utils/viewerChoice.js'

// The icons a server-advertised page may name: a fixed set, so a server never
// chooses what the page loads. Anything else gets the puzzle piece.
const NAV_ICONS = {
	'account-search-outline': AccountSearch,
	'basket-outline': Basket,
	'briefcase-outline': Briefcase,
	'clipboard-text-outline': Clipboard,
	'file-document-outline': FileDocument,
	'folder-outline': Folder,
	'inbox-outline': Inbox,
	'puzzle-outline': Puzzle,
	'shield-account': ShieldAccount,
	'shield-lock-outline': ShieldLock,
}
// After this long a search is probably waiting on the embedding service.
const SLOW_SEARCH_MS = 8000

export default {
	name: 'App',
	components: {
		NcContent,
		NcAppNavigation,
		NcAppNavigationItem,
		NcAppContent,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
		NcEmptyContent,
		IndexStatus,
		SearchForm,
		SearchResultItem,
		SearchResultsPlot,
		McpAppHost,
		Magnify,
		ChartBox,
		Cog,
	},

	data() {
		// Read the page's initial state once (loadState reads the DOM each call).
		const appConfig = loadState('astrolabe', 'app-config', {})
		// Query algorithms the MCP server advertises. Distinguish three
		// states: `null` = the field was absent (older backend / unknown) ⇒ treat
		// permissively as "all"; a populated array ⇒ gate to it; an explicit `[]`
		// (vector sync off) ⇒ nothing is available. Collapsing `[]` into "all"
		// would offer Hybrid on a server that supports nothing, so every search
		// would hit the 422 backstop.
		const supportedSearchTypes = Array.isArray(appConfig.supportedSearchTypes)
			? appConfig.supportedSearchTypes
			: null
		// Default to hybrid when the server offers it (or when unknown), else the
		// first advertised type, else '' when nothing is available — so the
		// initially-selected algorithm is always one the server can serve.
		const defaultAlgorithm = (supportedSearchTypes === null || supportedSearchTypes.includes('hybrid'))
			? 'hybrid'
			: (supportedSearchTypes[0] ?? '')
		return {
			activeSection: 'search',
			// Search state
			query: '',
			algorithm: defaultAlgorithm,
			// Query types the server can serve; gates algorithmOptions below.
			supportedSearchTypes,
			selectedDocTypes: [],
			// ADR-027 modified-date range filter. Bound to native
			// <input type="datetime-local"> (local wall-clock); serialized to
			// RFC 3339 (UTC) before sending. Empty string ⇒ open bound.
			modifiedAfter: '',
			modifiedBefore: '',
			dateRangeError: null,
			// ADR-027 Phase 2 path filter. Applies to file results only; sent as
			// a newline-separated path_prefixes list to the backend (OR-ed
			// MatchText on file_path). Newline is used because, unlike a comma,
			// it can't appear in a POSIX path. Folders are picked from the user's
			// Nextcloud files via the native folder picker, so the values are
			// always valid server paths.
			pathPrefixes: [],
			limit: 20,
			// Result shape: 'chunk' (best-matching passages, a long document can
			// occupy several rows) or 'document' (one row per document). The
			// server supported this all along; this page never asked for it.
			granularity: 'chunk',
			// The one relevance control, percent. Sent as `min_relevance`, which
			// the server applies before the trim to `limit` so the page
			// backfills with qualifying rows, and applied to the rows already
			// shown (isRelevant) so moving it takes effect at once. It used to
			// be two sliders, one per side; on a server that reports
			// `relevance` both cut on the same value, so one is enough.
			minRelevance: 0,
			// Image hits whose /core/preview failed: the row drops the
			// thumbnail rather than show a broken-image icon.
			brokenPreviews: {},
			// Whether the LAST response was actually reranked. The server asks
			// for it whenever it can, but reranking degrades to retrieval order
			// instead of failing, so this reports what happened.
			rerankedUsed: false,
			loading: false,
			error: null,
			// A search still running after SLOW_SEARCH_MS, and one that timed
			// out waiting on the embedding service (the server's 504).
			searchSlow: false,
			searchTimedOut: false,
			provisioningRequired: false,
			results: [],
			algorithmUsed: '',
			searched: false,
			// Visualization state
			// Admin-controlled gate (initial state from PageController). When
			// false the Plotly panel is hidden and search skips PCA. Defaults
			// to true so the panel shows if the flag is ever absent.
			showVisualization: appConfig.showVisualization ?? true,
			// Per-user effective doc types (admin ∩ user) for the type filter;
			// empty/absent = show all (backend still intersects server-side).
			enabledDocTypes: appConfig.enabledDocTypes ?? [],
			coordinates: [],
			queryCoords: [],
			showQueryPoint: true,
			// The open MCP App viewer, or null: { fileId, focus } for the document
			// viewer (focus as appFocus() returns it), { record: { docType, docId }, focus }
			// for the record viewer (focus as recordFocus() returns it).
			mcpApp: null,
			// The server's cached listings for both views (tool => argument names),
			// from which chooseViewer() picks each result's viewer (ADR-0001 §2). A
			// failed or empty listing opens results in their own Nextcloud apps.
			viewerTools: markRaw(new Map([...listing(appConfig.mcpAppTools), ...listing(appConfig.mcpRecordTools)])),
			// The doc types the record viewer opens, from open_record's
			// `doc_type` enum (e.g. collective_page on newer servers).
			recordDocTypes: markRaw(recordTypes(appConfig.mcpRecordDocTypes)),
			launchEntries: markRaw(launchEntries(appConfig.mcpLaunchEntries)),
			// Whether the agent answers the viewer's Summarize/Ask, as this page
			// loaded it (kept until reload; a stale value fails in the answers panel).
			agentAvailable: appConfig.agentAvailable === true,
		}
	},

	computed: {
		navEntries() {
			return this.launchEntries.filter((e) => e.placement === 'navigation')
		},

		// The server-advertised page shown, or undefined.
		activeNav() {
			return this.navEntries.find((e) => this.activeSection === 'view:' + e.uri)
		},

		// Keyword search runs without the embedding service: the way out of a
		// search that timed out waiting on it.
		canSearchByKeyword() {
			return this.algorithm !== 'bm25' && this.algorithmOptions.some((opt) => opt.id === 'bm25')
		},

		algorithmOptions() {
			const all = [
				{ id: 'hybrid', label: this.t('astrolabe', 'Hybrid') },
				{ id: 'semantic', label: this.t('astrolabe', 'Semantic') },
				{ id: 'bm25', label: this.t('astrolabe', 'Keyword (BM25)') },
				// Every document containing the phrase, unranked (server
				// `algorithm: "exact"`). Offered only when advertised.
				{ id: 'exact', label: this.t('astrolabe', 'Exact phrase (every document)') },
			]
			// Only offer query types the MCP server advertises: an explicit `[]`
			// (vector sync off) hides all three; otherwise offer the advertised
			// set (all three when sync is on). `null` = the server didn't advertise
			// the set (older backend) ⇒ show all (the backend still rejects an
			// unsupported algorithm 422-side).
			const offered = this.supportedSearchTypes === null
				// An older server that does not advertise its set predates
				// "exact", so it is never offered on a guess.
				? all.filter((opt) => opt.id !== 'exact')
				: all.filter((opt) => this.supportedSearchTypes.includes(opt.id))
			return offered
		},

		docTypeOptions() {
			const all = [
				{ id: 'note', label: this.t('astrolabe', 'Notes') },
				{ id: 'file', label: this.t('astrolabe', 'Files') },
				{ id: 'deck_card', label: this.t('astrolabe', 'Deck Cards') },
				{ id: 'calendar', label: this.t('astrolabe', 'Calendar') },
				{ id: 'contact', label: this.t('astrolabe', 'Contacts') },
				{ id: 'news_item', label: this.t('astrolabe', 'News') },
				{ id: 'mail_message', label: this.t('astrolabe', 'Mail') },
				{ id: 'collective_page', label: this.t('astrolabe', 'Collectives') },
			]
			// Only offer doc types enabled for this user (admin ∩ user). When the
			// server didn't provide the set (older backend), show all — the search
			// backend still intersects with the effective set server-side.
			if (!this.enabledDocTypes || this.enabledDocTypes.length === 0) {
				return all
			}
			return all.filter((opt) => this.enabledDocTypes.includes(opt.id))
		},

		// Score RANGE (both ends) over this page -- see utils/relevance.js for
		// why the slider is relative-to-top wherever the value is not
		// comparable across queries (RRF ~0.033 max, DBSF can go negative).
		scoreRange() {
			return computeScoreRange(this.results)
		},

		// Range over the rows whose `relevance` is a model's raw scale with no
		// fitted curve (a non-bge reranker, dense cosine, DBSF). Bars and plot
		// markers for those rows are normalised across it, so a low-scale
		// reranker (amazon.rerank-v1 puts good hits near 0.2) does not draw
		// every bar near-empty.
		uncalibratedRange() {
			return computeScoreRange(this.results.filter((r) => r.relevance_source === UNCALIBRATED))
		},

		// Relevance means nothing for an exact phrase search: every result is
		// a match, none is "more" relevant. The slider is greyed out for it.
		relevanceApplies() {
			return this.algorithm !== 'exact'
		},

		// Any row whose relevance has no fitted curve. The slider then cuts
		// relative-to-top on those rows (an absolute cut on a raw model scale
		// drops good results), and min_relevance is not sent: the server would
		// apply it absolutely to the same raw value.
		hasUncalibrated() {
			return anyUncalibrated(this.results)
		},

		// The cut the slider applies, and the one thing it must agree with is
		// what the row displays. Absolute when the server reports `relevance`,
		// because that value means the same thing on every query and every
		// deployment -- which is precisely what the old relative cut could not
		// offer, and why it had to be relative.
		// THE cut, in one place. The list and the plot both consume this, so
		// their agreement is structural rather than two branches that happen to
		// match -- which is exactly the drift the comment on
		// filteredResultsAndCoords warns about.
		isRelevant() {
			if (!this.relevanceApplies) {
				return () => true
			}
			return relevancePredicate(this.results, this.minRelevance)
		},

		filteredResults() {
			return this.results.filter(this.isRelevant)
		},

		// Parallel arrays used by the plot (SearchResultsPlot). The coordinate guard is
		// defensive against API drift so the plot never sees holes; the
		// list view (filteredResults) intentionally stays independent so
		// it still renders when PCA coordinates are unavailable.
		filteredResultsAndCoords() {
			// Same predicate as filteredResults by construction, so the plot and
			// the list cannot disagree about which results exist.
			const keep = this.isRelevant
			return this.results.reduce((acc, r, i) => {
				if (keep(r) && this.coordinates[i] !== undefined) {
					acc.results.push(r)
					acc.coordinates.push(this.coordinates[i])
				}
				return acc
			}, { results: [], coordinates: [] })
		},
	},

	watch: {
		// Leaving a server-advertised page drops it from the URL.
		activeSection(section) {
			const params = new URLSearchParams(window.location.search)
			if (!section.startsWith('view:') && params.has('app_view') && !params.has('app_file_id')) {
				window.history.replaceState({}, '', window.location.pathname)
			}
		},

		// Keep the chosen algorithm one that is offered.
		algorithmOptions(opts) {
			if (opts.length > 0 && !opts.some((opt) => opt.id === this.algorithm)) {
				this.algorithm = opts[0].id
			}
		},

		// Switching to dense-only search drops "One row per document", which
		// it cannot serve, so the next search does not fail with a 422.
		algorithm(value) {
			if (value === 'semantic' && this.granularity === 'document') {
				this.granularity = 'chunk'
			}
		},

		docTypeOptions(opts) {
			// Drop any selected doc type that is no longer offered (e.g. the
			// user/admin disabled its source), so an invisible selection can't
			// silently restrict results. The backend also intersects, so this is
			// UX hygiene, not a security gate.
			const valid = new Set(opts.map((o) => o.id))
			const trimmed = this.selectedDocTypes.filter((id) => valid.has(id))
			if (trimmed.length !== this.selectedDocTypes.length) {
				this.selectedDocTypes = trimmed
			}
		},

		minRelevance() {
			// Debounce so rapid slider drags don't trigger many Plotly.newPlot
			// calls (each tears down and rebuilds the WebGL scene).
			if (this._minRelevanceTimer) {
				clearTimeout(this._minRelevanceTimer)
			}
			this._minRelevanceTimer = setTimeout(() => {
				this._minRelevanceTimer = null
				this.$refs.resultsPlot?.render()
			}, 150)
		},
	},

	created() {
		// Non-reactive instance state. Storing it in data() would make
		// Vue observe a timer ID, with no template benefit.
		this._minRelevanceTimer = null
	},

	mounted() {
		// A shared link opens its result (ADR-0001 §3)
		this.handleUrlParameters()
	},

	beforeUnmount() {
		clearTimeout(this.slowSearchTimer)
		this.searchAbort?.abort()
		if (this._minRelevanceTimer) {
			clearTimeout(this._minRelevanceTimer)
			this._minRelevanceTimer = null
		}
	},

	methods: {
		navIcon(name) {
			return NAV_ICONS[name] ?? Puzzle
		},

		// Shown in the URL (?app_view=…), so the page can be reloaded and linked.
		openNavEntry(entry) {
			this.activeSection = 'view:' + entry.uri
			window.history.replaceState({}, '', window.location.pathname + '?' + new URLSearchParams({ app_view: entry.uri }))
		},

		handleUrlParameters() {
			// Parse URL parameters
			const urlParams = new URLSearchParams(window.location.search)
			// ?app_view=<uri> alone: a server-advertised page, if this user's listing has it.
			const nav = urlParams.has('app_file_id') ? undefined : this.navEntries.find((e) => e.uri === urlParams.get('app_view'))
			if (nav) {
				this.activeSection = 'view:' + nav.uri
				return
			}
			const link = parseLink(urlParams)
			// ?app_file_id=<fileid>[&chunk_index=<n>]: a supported alias that opens
			// the MCP App viewer directly. The reference widget and stored
			// assistant answers link this way (ADR-0001 §3).
			if (link?.kind === 'file') {
				this.mcpApp = link.view
					// A plugin's view; its launch tool from the listing, else the server picks it.
					? { fileId: link.fileId, launch: { uri: link.view, tool: this.launchEntries.find((e) => e.uri === link.view)?.tool ?? null } }
					: { fileId: link.fileId, focus: link.chunkIndex === null ? {} : { chunk_index: link.chunkIndex } }
			}

			// A chunk link (?doc_type&doc_id&chunk_start&chunk_end…), including
			// every one already shared: it opens through the same choice as a
			// search result, keeping its focus (ADR-0001 §3).
			if (link?.kind === 'chunk') {
				// Construct a minimal result object
				const result = {
					doc_type: link.docType,
					id: link.docId,
					chunk_start_offset: link.chunkStart,
					chunk_end_offset: link.chunkEnd,
					title: urlParams.get('title') ?? '',
					metadata: {},
				}

				// Add optional metadata
				const path = urlParams.get('path')
				if (path) {
					result.metadata.path = path
				}
				const pageNumber = urlParams.get('page_number')
				if (pageNumber) {
					result.page_number = parseInt(pageNumber, 10)
				}
				if (link.chunkIndex !== null) {
					result.chunk_index = link.chunkIndex
				}
				const totalChunks = urlParams.get('total_chunks')
				if (totalChunks !== null) {
					result.total_chunks = parseInt(totalChunks, 10)
				}
				// Access-check identifiers, so a stale deep-link gets the same
				// local re-check as a live search result for every doc type
				// (missing ones just fall through to the MCP backstop).
				const boardId = urlParams.get('board_id')
				if (boardId) {
					result.metadata.board_id = boardId
				}
				const mailboxId = urlParams.get('mailbox_id')
				if (mailboxId) {
					result.metadata.mailbox_id = mailboxId
				}
				const calendarUri = urlParams.get('calendar_uri')
				if (calendarUri) {
					result.metadata.calendar_uri = calendarUri
				}
				// Not an access check: the page's deep link in Collectives.
				const collectiveId = urlParams.get('collective_id')
				if (collectiveId) {
					result.metadata.collective_id = collectiveId
				}

				// Clear URL parameters to avoid reopening on navigation
				window.history.replaceState({}, '', window.location.pathname)

				// No viewer opens it: go to its own app in this tab. A new tab
				// opened on page load, with no click, would be a blocked popup.
				if (this.viewerFor(result) === 'native') {
					window.location.assign(documentUrl(result, generateUrl))
					return
				}
				this.$nextTick(() => {
					this.openResult(result)
				})
			}
		},

		async performSearch() {
			const queryText = this.query.trim()
			if (!queryText) {
				return
			}

			// ADR-027: validate the modified-date range client-side so an
			// inverted range is caught in the browser, not after a round-trip.
			// The server-side guard remains the authoritative backstop.
			const modifiedAfter = toRfc3339(this.modifiedAfter)
			const modifiedBefore = toRfc3339(this.modifiedBefore)
			if (modifiedAfter && modifiedBefore
				&& new Date(modifiedAfter) > new Date(modifiedBefore)) {
				this.dateRangeError = this.t('astrolabe', '"Modified after" must be on or before "Modified before".')
				return
			}
			this.dateRangeError = null

			this.loading = true
			this.error = null
			this.searchTimedOut = false
			this.provisioningRequired = false
			// A stale "reranked" label must not sit next to this search's
			// error or results.
			this.rerankedUsed = false
			this.searched = true
			this.coordinates = []
			this.queryCoords = []

			// Cancellable, and flagged as slow once it has taken long enough that
			// it is probably waiting on the embedding service. A newer search
			// supersedes this one: it aborts it, and owns the shared state.
			this.searchAbort?.abort()
			const controller = new AbortController()
			this.searchAbort = controller
			clearTimeout(this.slowSearchTimer)
			// A superseded search may have been slow; this one has just started.
			this.searchSlow = false
			this.slowSearchTimer = setTimeout(() => {
				this.searchSlow = true
			}, SLOW_SEARCH_MS)

			try {
				const url = generateUrl('/apps/astrolabe/api/search')
				const params = {
					query: queryText,
					algorithm: this.algorithm,
					// The server caps a page at 100.
					limit: Math.min(parseInt(this.limit) || 20, 100),
					// Skip the PCA computation entirely when the admin has
					// disabled the visualization panel.
					include_pca: this.showVisualization,
				}

				// Result shape. 'document' asks for one row per document rather
				// than per passage -- the shape 'which files mention X' wants.
				params.granularity = this.granularity

				// Applied by the server BEFORE it trims to `limit`, so a filtered
				// request still returns a full page of qualifying rows. Only
				// sent when actually filtering, and never for an exact search,
				// which has no relevance to cut on.
				// Known limit: keyed on the PREVIOUS response's sources, so the first
				// search after switching to an uncalibrated reranker still sends it;
				// the client cut corrects from the next search on.
				if (this.relevanceApplies && this.minRelevance > 0 && !this.hasUncalibrated) {
					params.min_relevance = this.minRelevance / 100
				}

				if (this.selectedDocTypes.length > 0) {
					params.doc_types = this.selectedDocTypes.join(',')
				}

				// RFC 3339 date bounds (UTC); omit open bounds entirely.
				if (modifiedAfter) {
					params.modified_after = modifiedAfter
				}
				if (modifiedBefore) {
					params.modified_before = modifiedBefore
				}

				// Path filter (files only) — only send when files are in scope so
				// it can't zero out a non-file search. Folders are joined with a
				// newline (which can't appear in a POSIX path, unlike a comma) and
				// the backend ORs them together.
				if (pathFilterApplicable(this.selectedDocTypes) && this.pathPrefixes.length) {
					params.path_prefixes = this.pathPrefixes.join('\n')
				}

				const response = await axios.get(url, { params, signal: controller.signal })

				if (response.data.success) {
					this.results = response.data.results || []
					// A preview may exist by now (generated since the last search).
					this.brokenPreviews = {}
					this.algorithmUsed = response.data.algorithm_used || this.algorithm
					// What the server actually did, not what was asked for --
					// reranking degrades to retrieval order rather than failing.
					this.rerankedUsed = response.data.reranked === true
					this.coordinates = response.data.coordinates_3d || []
					this.queryCoords = response.data.query_coords || []

					// Render visualization after DOM updates
					if (this.coordinates.length > 0) {
						this.$nextTick(() => {
							this.$refs.resultsPlot?.render()
						})
					}
				} else {
					this.error = response.data.error || this.t('astrolabe', 'Search failed')
					this.results = []
				}
			} catch (err) {
				if (axios.isCancel(err)) {
					// Cancelled by the user, or superseded by a newer search (which
					// then owns the error and results).
					if (this.searchAbort === controller) {
						this.error = this.t('astrolabe', 'Search cancelled.')
					}
					return
				}
				console.error('Search error:', err)
				const suspended = suspensionMessage(err.response?.data, this.t)
				if (err.response?.data?.code === 'search_timeout') {
					this.searchTimedOut = true
					this.error = this.canSearchByKeyword
						? this.t('astrolabe', 'The search did not finish in time. The embedding service may be starting up or unavailable. Try again shortly, or search by keyword, which does not need it.')
						: this.t('astrolabe', 'The search did not finish in time. Try again shortly.')
				} else if (err.response?.data?.code === 'provisioning_required') {
					this.provisioningRequired = true
					this.error = this.t('astrolabe', 'To search your content, enable background indexing in your Astrolabe settings.')
				} else if (err.response?.data?.code === 'folder_not_found') {
					const folders = (err.response.data.folders || []).join(', ')
					this.error = folders
						? this.t('astrolabe', 'Folder not found: {folders}. Check the folder filter.', { folders })
						: this.t('astrolabe', 'A folder in the folder filter was not found.')
				} else if (err.response?.data?.code === 'folder_lookup_failed') {
					this.error = this.t('astrolabe', 'The folder filter could not be checked. Try again shortly.')
				} else if (suspended) {
					this.error = suspended
				} else if (err.response && err.response.data && err.response.data.error) {
					// A 422 from the MCP server carries a readable `message`
					// next to its machine-readable `error` token: show that.
					this.error = err.response.data.message || err.response.data.error
				} else if (err.response && err.response.status === 503) {
					this.error = this.t('astrolabe', 'Search service unavailable. Please try again later.')
				} else {
					this.error = this.t('astrolabe', 'Network error. Please try again.')
				}
				this.results = []
			} finally {
				if (this.searchAbort === controller) {
					this.searchAbort = null
					clearTimeout(this.slowSearchTimer)
					this.searchSlow = false
					this.loading = false
				}
			}
		},

		cancelSearch() {
			this.searchAbort?.abort()
		},

		searchByKeyword() {
			this.algorithm = 'bm25'
			this.performSearch()
		},

		// Uncalibrated rows are normalised across this page's range (see
		// displayRelevance); others show their own value, clamped rather than
		// trusting the [0,1] contract: an out-of-range value
		// from a future server would otherwise render a negative-width or
		// >100% bar, which looks like a UI bug rather than a data problem.
		relevancePercent(result) {
			return Math.round(displayRelevance(result, this.uncalibratedRange) * 100)
		},

		goToSettings() {
			window.location.href = generateUrl('/settings/user/astrolabe')
		},

		/**
		 * Which viewer a result's Open action opens (ADR-0001 §2).
		 *
		 * @param {object} result a search result
		 * @return {'app'|'record'|'native'}
		 */
		viewerFor(result) {
			const viewer = chooseViewer(result, this.viewerTools, this.recordDocTypes)
			// Both views take an id of at least 1, as plain digits: Number('') or
			// Number(true) would read as 0 or 1. Anything else opens natively.
			if ((viewer === 'app' || viewer === 'record') && (!/^\d{1,15}$/.test(String(result.id)) || Number(result.id) < 1)) {
				return 'native'
			}
			return viewer
		},

		/**
		 * The focus open_document gets for a result (§3).
		 *
		 * @param {object} result a search result, or the minimal one a link builds
		 * @return {object}
		 */
		focusFor(result) {
			return appFocus({
				chunkStart: result.chunk_start_offset ?? null,
				chunkEnd: result.chunk_end_offset ?? null,
				chunkIndex: result.chunk_index ?? null,
			}, this.viewerTools)
		},

		/**
		 * The server-advertised views a result opens in (ADR-044 §3).
		 *
		 * @param {object} result a search result
		 * @return {Array<object>}
		 */
		launchesOf(result) {
			return launchesFor(result, this.launchEntries)
		},

		/**
		 * Open a result's file in a server-advertised view.
		 *
		 * @param {object} result a search result launchesOf() offered entry for
		 * @param {{ uri: string, tool: string }} entry the launch entry
		 */
		openLaunch(result, entry) {
			this.mcpApp = { fileId: Number(result.id), launch: { uri: entry.uri, tool: entry.tool } }
		},

		/**
		 * Open a search result, a plot point or a link in the viewer viewerFor() picks.
		 *
		 * @param {object} result a search result, or the minimal one a link builds
		 */
		openResult(result) {
			const viewer = this.viewerFor(result)
			if (viewer === 'app') {
				this.mcpApp = { fileId: Number(result.id), focus: this.focusFor(result) }
			} else if (viewer === 'record') {
				this.mcpApp = {
					record: { docType: result.doc_type, docId: Number(result.id) },
					focus: recordFocus({ chunkStart: result.chunk_start_offset ?? null, chunkEnd: result.chunk_end_offset ?? null }),
				}
			} else {
				// No viewer opens it: open it in its own app, as the title link does.
				window.open(documentUrl(result, generateUrl), '_blank', 'noopener')
			}
		},
	},
}
</script>

<style scoped lang="scss">
@use './styles/section.scss';

// Loading and error states
.mcp-slow-hint {
	flex-basis: 100%;
	text-align: center;
}

.mcp-error-actions {
	display: flex;
	gap: 8px;
	margin-top: 8px;
}

.mcp-error {
	margin: 16px 0;
}

.mcp-error-detail {
	margin-top: 6px;
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	overflow-wrap: break-word;
	font-family: monospace;
}

// Results
.mcp-results {
	margin-top: 24px;
}

.mcp-results-header {
	display: flex;
	justify-content: space-between;
	align-items: center;
	margin-bottom: 16px;
	padding-bottom: 12px;
	border-bottom: 1px solid var(--color-border);
	color: var(--color-text-maxcontrast);
}

.mcp-algorithm-badge {
	padding: 4px 10px;
	border-radius: 12px;
	font-size: 12px;
	font-weight: 600;
	text-transform: uppercase;
	background: var(--color-background-dark);
}

.mcp-filter-info {
	font-size: 12px;
	color: var(--color-text-lighter);
	font-weight: normal;
}

.mcp-results-list {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

// Navigation footer
.app-navigation-entry__settings {
	height: auto !important;
	overflow: hidden !important;
	flex: 0 0 auto;
	padding: 3px;
	padding-top: 0 !important;
	margin: 0 3px;
}
</style>

<style lang="scss">
/* Fix for double margin/padding issue when nested in #content. Scoped to this
   app's own NcContent: the server's settings page is an NcContent too
   (#content-vue), and an unscoped rule stripped its header offset. */
#content-vue.app-astrolabe {
	margin-top: 0 !important;
	margin-inline-start: 0 !important;
}
</style>
