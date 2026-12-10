<template>
	<div
		class="mcp-result-item"
		:class="'mcp-doc-type-' + (result.doc_type || 'unknown')">
		<div class="mcp-result-header">
			<span class="mcp-result-type">{{ result.doc_type || 'unknown' }}</span>
			<div class="mcp-result-actions">
				<!-- One action; which viewer it opens is decided in one place
					(ADR-0001 §2). A result no viewer opens has none: its title
					link opens it in its own app. -->
				<NcButton
					v-if="viewer !== 'native'"
					variant="tertiary"
					class="mcp-open-result"
					:aria-label="t('astrolabe', 'Open {title}', { title: result.title || t('astrolabe', 'Untitled') })"
					:data-viewer="viewer"
					@click="$emit('open', result)">
					<template #icon>
						<Eye :size="18" />
					</template>
					{{ t('astrolabe', 'Open') }}
				</NcButton>
				<!-- Server-advertised views for this file, e.g. a plugin's
					redaction viewer (launchesFor() in utils/viewerChoice.js). -->
				<NcButton
					v-for="entry in launches"
					:key="entry.uri"
					variant="tertiary"
					class="mcp-launch-result"
					:data-launch-uri="entry.uri"
					@click="$emit('launch', result, entry)">
					<template #icon>
						<OpenInApp :size="18" />
					</template>
					{{ entry.label }}
				</NcButton>
				<NcButton
					v-if="sarCollecting"
					variant="tertiary"
					class="mcp-add-to-sar"
					:disabled="inSar"
					@click="$emit('addToSar', result)">
					<template #icon>
						<PlaylistCheck v-if="inSar" :size="18" />
						<PlaylistPlus v-else :size="18" />
					</template>
					{{ inSar ? t('astrolabe', 'In SAR') : t('astrolabe', 'Add to SAR') }}
				</NcButton>
			</div>
		</div>
		<a
			:href="documentUrl"
			class="mcp-result-title"
			@click.prevent="openDocument">
			{{ result.title || t('astrolabe', 'Untitled') }}
			<OpenInNew :size="14" class="mcp-external-icon" />
		</a>
		<!-- An image hit matched what the picture shows, not a passage of
			text: it has no chunk to view, so show the picture itself. -->
		<a
			v-if="isImageHit && !previewBroken"
			:href="documentUrl"
			class="mcp-result-preview"
			tabindex="-1"
			aria-hidden="true"
			@click.prevent="openDocument">
			<!-- Decorative: the title link beside it names the same file. -->
			<img
				:src="imagePreviewUrl"
				alt=""
				loading="lazy"
				@error="$emit('previewError', result)">
		</a>
		<!--
			Relevance. The bar is drawn for every source because
			all of them are monotone in whatever ordered the
			results; the NUMBER is shown only when the server
			says the value is a calibrated probability. Showing
			a percentage for `fusion_ordinal` would be the same
			mistake as the old score badge, with a better
			number behind it.
		-->
		<div v-if="typeof result.relevance === 'number' && result.relevance_source !== 'exact_match'" class="mcp-relevance">
			<meter
				class="mcp-relevance-bar"
				min="0"
				max="100"
				:value="relevancePercent"
				:title="relevanceTitle"
				:aria-label="relevanceTitle" />
			<span v-if="relevanceCalibrated" class="mcp-relevance-value">
				{{ relevancePercent }}%
			</span>
		</div>
		<div class="mcp-result-metadata">
			<span v-if="result.chunk_index !== undefined && result.total_chunks">
				{{ t('astrolabe', 'Chunk {chunk}/{total}', { chunk: result.chunk_index + 1, total: result.total_chunks }) }}
			</span>
			<span v-if="result.page_number && result.page_count" class="mcp-metadata-separator">
				· {{ t('astrolabe', 'Page {page}/{total}', { page: result.page_number, total: result.page_count }) }}
			</span>
		</div>
	</div>
</template>

<script>
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import Eye from 'vue-material-design-icons/Eye.vue'
import OpenInApp from 'vue-material-design-icons/OpenInApp.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import PlaylistCheck from 'vue-material-design-icons/PlaylistCheck.vue'
import PlaylistPlus from 'vue-material-design-icons/PlaylistPlus.vue'
import { documentUrl } from '../utils/documentUrl.js'
import { isCalibrated } from '../utils/relevance.js'

/**
 * One row of the search results.
 *
 * The relevance percent comes from the parent, because uncalibrated rows are
 * normalised across the whole page (see utils/relevance.js displayRelevance),
 * which one row cannot see.
 */
export default {
	name: 'SearchResultItem',
	components: {
		NcButton,
		Eye,
		OpenInApp,
		OpenInNew,
		PlaylistCheck,
		PlaylistPlus,
	},

	props: {
		result: {
			type: Object,
			required: true,
		},

		/** The relevance bar's value, 0–100. */
		relevancePercent: {
			type: Number,
			required: true,
		},

		/** An open SAR case is collecting: show "Add to SAR". */
		sarCollecting: {
			type: Boolean,
			default: false,
		},

		/** The result is already in the open SAR case. */
		inSar: {
			type: Boolean,
			default: false,
		},

		/** Which viewer the Open action opens: chooseViewer() in utils/viewerChoice.js. */
		viewer: {
			type: String,
			default: 'native',
		},

		/** Server-advertised views this result opens in: launchesFor(). */
		launches: {
			type: Array,
			default: () => [],
		},

		/** The image preview failed to load before: show no thumbnail. */
		previewBroken: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['open', 'launch', 'addToSar', 'previewError'],

	computed: {
		// ADR-042 image hit: matched by what the picture shows, so it has no
		// excerpt or chunk offsets.
		isImageHit() {
			return this.result.doc_type === 'file' && this.result.metadata?.match === 'image'
		},

		imagePreviewUrl() {
			return generateUrl('/core/preview') + '?' + new URLSearchParams({ fileId: String(this.result.id), x: '256', y: '256', a: '1' })
		},

		documentUrl() {
			return documentUrl(this.result, generateUrl)
		},

		relevanceCalibrated() {
			return isCalibrated(this.result)
		},

		// Tooltip for the relevance bar. Says plainly what the number is and,
		// for the sources that are not probabilities, what it is not -- the bar
		// alone would otherwise read as a confidence to anyone who has seen one
		// before.
		relevanceTitle() {
			// this.t, not a bare t(): this file never imports it — main.js
			// wires it onto globalProperties. A bare call would resolve only via
			// Nextcloud's legacy l10n global, and since this runs for every
			// rendered row, its absence would throw during render rather than
			// just return an untranslated string.
			const pct = this.relevancePercent
			if (this.relevanceCalibrated) {
				return this.t('astrolabe', 'Relevance {pct}% — an estimated probability this result is relevant to your query. Relative to what was found: search always returns its best matches, even when nothing in your files answers the question.', { pct })
			}
			return this.t('astrolabe', 'Relevance {pct}% — ranks results against each other, but is not a probability on this server. A reranker configured on the server would make it a calibrated score.', { pct })
		},
	},

	methods: {
		openDocument() {
			window.open(this.documentUrl, '_blank')
		},
	},
}
</script>

<style scoped lang="scss">
.mcp-result-item {
	padding: 16px;
	background: var(--color-background-hover);
	border-radius: var(--border-radius-large);
	border-inline-start: 4px solid var(--mcp-type-accent, var(--color-primary-element));
	transition: transform 0.15s, box-shadow 0.15s;

	&:hover {
		transform: translateX(4px);
		box-shadow: 0 2px 12px rgba(0, 0, 0, 0.1);
	}

	@media (prefers-reduced-motion: reduce) {
		transition: none;

		&:hover {
			transform: none;
		}
	}
}

.mcp-result-header {
	display: flex;
	justify-content: space-between;
	align-items: center;
	margin-bottom: 8px;
}

.mcp-result-type {
	padding: 2px 8px;
	border-radius: 10px;
	font-size: 11px;
	font-weight: 600;
	text-transform: uppercase;
	background: var(--mcp-type-badge-bg, var(--color-primary-element-light));
	color: var(--mcp-type-badge-fg, var(--color-primary-element));
}

// Document type colours. Each styled type sets three custom properties on
// its row; the border above and the badge rule consume them. The unknown
// type and any type without a rule here fall back to the theme variables.
.mcp-doc-type-note {
	--mcp-type-accent: #1565c0;
	--mcp-type-badge-bg: #e3f2fd;
	--mcp-type-badge-fg: #1565c0;
}

.mcp-doc-type-file {
	--mcp-type-accent: #2e7d32;
	--mcp-type-badge-bg: #e8f5e9;
	--mcp-type-badge-fg: #2e7d32;
}

.mcp-doc-type-deck_card {
	--mcp-type-accent: #ef6c00;
	--mcp-type-badge-bg: #fff3e0;
	--mcp-type-badge-fg: #bf360c;
}

.mcp-doc-type-calendar {
	--mcp-type-accent: #c2185b;
	--mcp-type-badge-bg: #fce4ec;
	--mcp-type-badge-fg: #c2185b;
}

.mcp-doc-type-contact {
	--mcp-type-accent: #7b1fa2;
	--mcp-type-badge-bg: #f3e5f5;
	--mcp-type-badge-fg: #7b1fa2;
}

.mcp-doc-type-news_item {
	--mcp-type-accent: #00838f;
	--mcp-type-badge-bg: #e0f7fa;
	--mcp-type-badge-fg: #00727b;
}

.mcp-doc-type-mail_message {
	--mcp-type-accent: #5e35b1;
	--mcp-type-badge-bg: #ede7f6;
	--mcp-type-badge-fg: #5e35b1;
}

// Dark values: a dark tint of each hue behind a light tint of the same hue
// (badge text at least 4.5:1). Only the property values change.
@mixin mcp-dark-doc-types {
	.mcp-doc-type-note {
		--mcp-type-accent: #90caf9;
		--mcp-type-badge-bg: #0d2b4e;
		--mcp-type-badge-fg: #90caf9;
	}

	.mcp-doc-type-file {
		--mcp-type-accent: #a5d6a7;
		--mcp-type-badge-bg: #13361a;
		--mcp-type-badge-fg: #a5d6a7;
	}

	.mcp-doc-type-deck_card {
		--mcp-type-accent: #ffcc80;
		--mcp-type-badge-bg: #4a2100;
		--mcp-type-badge-fg: #ffcc80;
	}

	.mcp-doc-type-calendar {
		--mcp-type-accent: #f48fb1;
		--mcp-type-badge-bg: #4a0f2a;
		--mcp-type-badge-fg: #f48fb1;
	}

	.mcp-doc-type-contact {
		--mcp-type-accent: #ce93d8;
		--mcp-type-badge-bg: #3a1047;
		--mcp-type-badge-fg: #ce93d8;
	}

	.mcp-doc-type-news_item {
		--mcp-type-accent: #80deea;
		--mcp-type-badge-bg: #003a40;
		--mcp-type-badge-fg: #80deea;
	}

	.mcp-doc-type-mail_message {
		--mcp-type-accent: #b39ddb;
		--mcp-type-badge-bg: #271a4d;
		--mcp-type-badge-fg: #b39ddb;
	}
}

// An explicit dark theme (dark high-contrast included), matched the way
// McpAppHost.vue detects it. No :global() here: Vue scopes only the last
// compound selector (the row), and :global(body) .row would drop the row.
body[data-theme-dark],
body[data-themes*='dark'] {
	@include mcp-dark-doc-types;
}

// The system-default theme follows the OS. Nextcloud marks it on body with
// data-theme-default (data-themes lists "default"); an explicit light theme
// sets data-theme-light instead, so it stays light here.
@media (prefers-color-scheme: dark) {
	body[data-theme-default] {
		@include mcp-dark-doc-types;
	}
}

.mcp-result-title {
	font-weight: 600;
	font-size: 15px;
	color: var(--color-main-text);
	margin-bottom: 6px;
	line-height: 1.4;
	text-decoration: none;
	display: block;

	&:hover {
		color: var(--color-primary-element);
	}
}

.mcp-result-preview {
	display: inline-block;
	margin-bottom: 6px;
}

.mcp-result-preview img {
	display: block;
	max-width: 256px;
	max-height: 256px;
	border-radius: var(--border-radius-large);
}

a.mcp-result-title {
	cursor: pointer;
}

.mcp-relevance {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-top: 6px;
}

// A native <meter>, restyled to the thin bar it replaced. Each engine draws
// the track and the value with its own pseudo-elements. With no low/high/
// optimum set, WebKit only ever uses the optimum pseudo-element; setting
// thresholds would need the suboptimum ones styled too.
.mcp-relevance-bar {
	flex: 0 0 96px;
	width: 96px;
	height: 4px;
	border: 0;
	border-radius: 2px;
	background: var(--color-background-darker);
	overflow: hidden;
	appearance: none;

	&::-webkit-meter-bar {
		height: 4px;
		border: 0;
		border-radius: 2px;
		background: var(--color-background-darker);
	}

	&::-webkit-meter-optimum-value {
		border-radius: 2px;
		background: var(--color-primary-element);
	}

	&::-moz-meter-bar {
		border-radius: 2px;
		background: var(--color-primary-element);
	}
}

.mcp-relevance-value {
	font-size: 0.8em;
	color: var(--color-text-maxcontrast);
	font-variant-numeric: tabular-nums;
}

.mcp-result-metadata {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	margin-bottom: 6px;
	line-height: 1.4;
}

.mcp-result-actions {
	display: flex;
	align-items: center;
	gap: 8px;
}

.mcp-external-icon {
	opacity: 0.5;
	margin-inline-start: 4px;
	vertical-align: middle;
}

.mcp-result-title:hover .mcp-external-icon {
	opacity: 1;
}
</style>
