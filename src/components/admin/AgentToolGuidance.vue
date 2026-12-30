<template>
	<NcSettingsSection
		:name="t('astrolabe', 'Tool guidance for the model')"
		:description="t('astrolabe', 'How the Assistant\'s model should use Astrolabe\'s tools: which tool to prefer and how to call them. Leave it empty to use the built-in guidance of this release. Changes apply from the next message.')">
		<div class="agent-tool-guidance">
			<p class="help-text">
				{{ t('astrolabe', 'Persona, tone, language, format, date style and house rules belong in the Assistant settings (Administration → Artificial intelligence → Assistant); they apply to plain chat and to Astrolabe, in new chats. The address of this Nextcloud, the rules on links and sources, confirmations and the current date are always added by Astrolabe: this text cannot switch off confirmations, permissions or the attached Sources.') }}
			</p>
			<p class="help-text">
				{{ t('astrolabe', 'To reset from the command line: occ config:app:delete astrolabe agent_tool_guidance') }}
			</p>

			<NcNoteCard v-if="loadError"
				type="error"
				class="load-error"
				data-testid="tool-guidance-load-error">
				<p>{{ t('astrolabe', 'Could not load the tool guidance. The field stays locked so that a save cannot overwrite the stored value.') }}</p>
				<NcButton :disabled="loading" @click="load">
					{{ t('astrolabe', 'Try again') }}
				</NcButton>
			</NcNoteCard>

			<NcNoteCard v-if="stale"
				type="warning"
				class="stale-notice"
				data-testid="tool-guidance-stale">
				<p>{{ t('astrolabe', 'The built-in guidance has changed since this value was saved. Compare it with the new built-in guidance below, then save again or reset.') }}</p>
				<pre class="built-in">{{ builtIn }}</pre>
			</NcNoteCard>

			<NcTextArea
				v-model="value"
				:label="t('astrolabe', 'Tool guidance')"
				:placeholder="builtIn"
				:disabled="locked"
				:maxlength="maxChars"
				resize="vertical"
				:rows="12" />

			<div class="actions">
				<NcButton variant="primary" :disabled="locked" @click="save(value)">
					{{ t('astrolabe', 'Save') }}
				</NcButton>
				<NcButton v-if="value === ''" :disabled="locked" @click="startFromBuiltIn">
					{{ t('astrolabe', 'Start from built-in') }}
				</NcButton>
				<NcButton :disabled="locked" @click="save('')">
					{{ t('astrolabe', 'Reset to built-in') }}
				</NcButton>
			</div>
		</div>
	</NcSettingsSection>
</template>

<script setup>
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard, NcSettingsSection } from '@nextcloud/vue'
import { computed, onMounted, ref } from 'vue'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'

/** Same limit as AgentLoop::MAX_GUIDANCE_CHARS. */
const maxChars = 8000

const value = ref('')
const builtIn = ref('')
const stale = ref(false)
const loading = ref(true)
const saving = ref(false)
/** True only after a GET succeeded: until then a save could erase the stored value. */
const loaded = ref(false)
const loadError = ref(false)

const locked = computed(() => !loaded.value || loading.value || saving.value)

const url = () => generateUrl('/apps/astrolabe/api/admin/agent-tool-guidance')

function apply(data) {
	value.value = data.value ?? ''
	builtIn.value = data.builtIn ?? ''
	stale.value = data.stale === true
}

async function load() {
	loading.value = true
	loadError.value = false
	try {
		apply((await axios.get(url())).data)
		loaded.value = true
	} catch {
		loaded.value = false
		loadError.value = true
		showError(t('astrolabe', 'Could not load the tool guidance'))
	} finally {
		loading.value = false
	}
}

/** Copies the built-in guidance into the field to edit it; nothing is saved until Save. */
function startFromBuiltIn() {
	value.value = builtIn.value
}

async function save(next) {
	saving.value = true
	try {
		apply((await axios.put(url(), { value: next })).data)
		showSuccess(value.value === '' ? t('astrolabe', 'Tool guidance reset to built-in') : t('astrolabe', 'Tool guidance saved'))
	} catch (e) {
		showError(e?.response?.data?.error ?? t('astrolabe', 'Could not save the tool guidance'))
	} finally {
		saving.value = false
	}
}

onMounted(load)
</script>

<style scoped>
.help-text {
	color: var(--color-text-maxcontrast);
	margin-bottom: 8px;
}

.built-in {
	white-space: pre-wrap;
	font-size: 0.9em;
}

.load-error p {
	margin-bottom: 8px;
}

.actions {
	display: flex;
	gap: 8px;
	margin-top: 8px;
}
</style>
