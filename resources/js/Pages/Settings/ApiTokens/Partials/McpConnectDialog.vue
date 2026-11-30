<script setup>
import DialogSurface from '@/Components/DialogSurface.vue';
import { mcpClientConfigs } from '@/lib/mcpClients';
import { X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    show: { type: Boolean, default: false },
    url: { type: String, required: true },
    // The token just created, or null: it is never known again later.
    token: { type: String, default: null },
});
const emit = defineEmits(['close']);

const { t } = useI18n();

const CLIENTS = [
    { key: 'claudeCode', name: 'Claude Code', hint: 'mcpClaudeCodeHint' },
    { key: 'claudeDesktop', name: 'Claude Desktop', hint: 'mcpClaudeDesktopHint' },
    { key: 'cursor', name: 'Cursor', hint: 'mcpCursorHint' },
    { key: 'other', name: null, hint: 'mcpOtherHint' },
];
const selected = ref('claudeCode');
const client = computed(() => CLIENTS.find(({ key }) => key === selected.value));
const config = computed(() => mcpClientConfigs(props.url, props.token ?? 'YOUR_TOKEN')[selected.value]);

const copied = ref(null);
const copy = async (what, text) => {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = what;
        setTimeout(() => {
            copied.value = null;
        }, 2000);
    } catch (err) {
        console.error('Failed to copy:', err);
    }
};
watch([() => props.show, selected], () => {
    copied.value = null;
});

const copyButton = 'shrink-0 rounded-md text-xs text-brand hover:underline ds-focus-ring';
const codeBox = 'rounded-md border border-border-subtle bg-surface-canvas p-3 font-mono text-xs text-text-primary';
</script>

<template>
    <DialogSurface :show="show" @close="emit('close')">
        <div class="fixed inset-0 z-50 flex items-center justify-center">
            <div class="fixed inset-0 bg-black/50" @click="emit('close')"></div>
            <div class="relative mx-4 my-8 max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl border border-border-subtle bg-surface-raised p-6 shadow-lg">
                <div class="mb-4 flex items-center justify-between gap-3">
                    <h3 class="text-base font-semibold text-text-primary">{{ t('settings.apiTokens.mcpTitle') }}</h3>
                    <button
                        type="button"
                        class="rounded-md p-1.5 text-text-tertiary transition-colors hover:bg-surface-overlay hover:text-text-primary ds-focus-ring"
                        :aria-label="t('common.close')"
                        @click="emit('close')"
                    >
                        <X :size="18" />
                    </button>
                </div>

                <p class="text-sm text-text-secondary">{{ t('settings.apiTokens.mcpDescription') }}</p>

                <div class="mt-4">
                    <div class="mb-1 flex items-center justify-between gap-3">
                        <span class="text-sm font-medium text-text-secondary">{{ t('settings.apiTokens.mcpAddress') }}</span>
                        <button type="button" :class="copyButton" @click="copy('url', url)">
                            {{ copied === 'url' ? t('settings.apiTokens.copied') : t('settings.apiTokens.copy') }}
                        </button>
                    </div>
                    <code class="block break-all" :class="codeBox" dir="ltr">{{ url }}</code>
                </div>

                <div class="mt-4">
                    <label for="mcp-client" class="mb-1 block text-sm font-medium text-text-secondary">{{ t('settings.apiTokens.mcpClient') }}</label>
                    <select
                        id="mcp-client"
                        v-model="selected"
                        class="h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary ds-focus-ring"
                    >
                        <option v-for="{ key, name } in CLIENTS" :key="key" :value="key">{{ name ?? t('settings.apiTokens.mcpOther') }}</option>
                    </select>
                </div>

                <div class="mt-4">
                    <div class="mb-1 flex items-start justify-between gap-3">
                        <p class="text-sm text-text-secondary">{{ t(`settings.apiTokens.${client.hint}`) }}</p>
                        <button type="button" :class="copyButton" @click="copy('config', config)">
                            {{ copied === 'config' ? t('settings.apiTokens.copied') : t('settings.apiTokens.copy') }}
                        </button>
                    </div>
                    <pre class="overflow-x-auto whitespace-pre-wrap break-all" :class="codeBox" dir="ltr">{{ config }}</pre>
                    <p class="mt-2 text-xs text-text-tertiary">
                        {{ token ? t('settings.apiTokens.mcpTokenFilledIn') : t('settings.apiTokens.mcpTokenNeeded') }}
                    </p>
                </div>
            </div>
        </div>
    </DialogSurface>
</template>
