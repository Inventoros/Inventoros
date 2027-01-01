<script setup>
import { useId as useFieldId } from 'vue';
const fieldIdPrefix = useFieldId();
import { ref, watch } from 'vue';
import axios from 'axios';
import QuickAddModal from './QuickAddModal.vue';

import { useI18n } from 'vue-i18n';
const props = defineProps({
    show: {
        type: Boolean,
        default: false
    },
    productName: {
        type: String,
        default: ''
    },
    categoryId: {
        type: [Number, String],
        default: null
    }
});


const { t } = useI18n();
const emit = defineEmits(['apply', 'close']);

const skuPatterns = ref({ variables: [], presets: [] });
const selectedPattern = ref('');
const customPattern = ref('');
const skuPreview = ref('');
const skuGenerating = ref(false);
const loading = ref(false);

// Load patterns when modal opens
watch(() => props.show, async (newValue) => {
    if (newValue) {
        await loadSKUPatterns();
    } else {
        // Reset state when closed
        selectedPattern.value = '';
        customPattern.value = '';
        skuPreview.value = '';
    }
});

const loadSKUPatterns = async () => {
    loading.value = true;
    try {
        const response = await axios.get(route('sku.patterns'));
        skuPatterns.value = response.data;
    } catch (error) {
        console.error('Error loading SKU patterns:', error);
    } finally {
        loading.value = false;
    }
};

const generateSKUPreview = async (pattern) => {
    if (!pattern) {
        skuPreview.value = '';
        return;
    }

    skuGenerating.value = true;
    try {
        const response = await axios.post(route('sku.generate'), {
            pattern: pattern,
            product_name: props.productName || null,
            category_id: props.categoryId || null,
        });
        skuPreview.value = response.data.sku;
    } catch (error) {
        console.error('Error generating SKU:', error);
        skuPreview.value = t('components.skuGenerator.previewError');
    } finally {
        skuGenerating.value = false;
    }
};

const selectPreset = (preset) => {
    selectedPattern.value = preset.pattern;
    customPattern.value = '';
    generateSKUPreview(preset.pattern);
};

const onCustomPatternInput = () => {
    selectedPattern.value = '';
    generateSKUPreview(customPattern.value);
};

const applySKU = () => {
    if (skuPreview.value && skuPreview.value !== t('components.skuGenerator.previewError')) {
        emit('apply', skuPreview.value);
        emit('close');
    }
};

const close = () => {
    emit('close');
};
</script>

<template>
    <QuickAddModal
        :show="show"
        :title="t('components.skuGenerator.title')"
        :loading="loading"
        max-width="2xl"
        @close="close"
    >
        <div class="space-y-4">
            <!-- Preset Patterns -->
            <div>
                <label class="block text-sm font-medium text-gray-600 dark:text-gray-300 mb-2">
                    {{ t('components.skuGenerator.presetPattern') }}
                </label>
                <div class="grid grid-cols-2 gap-2">
                    <button
                        v-for="preset in skuPatterns.presets"
                        :key="preset.pattern"
                        type="button"
                        :aria-pressed="selectedPattern === preset.pattern"
                        @click="selectPreset(preset)"
                        :class="[
                            'p-3 text-start rounded-lg border-2 transition',
                            selectedPattern === preset.pattern
                                ? 'border-brand bg-brand/10'
                                : 'border-gray-200 dark:border-border-subtle hover:border-brand/50'
                        ]"
                    >
                        <div class="font-medium text-sm text-gray-900 dark:text-gray-100">{{ preset.name }}</div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 font-mono mt-1">{{ preset.example }}</div>
                    </button>
                </div>
            </div>

            <div class="relative">
                <div class="absolute inset-0 flex items-center">
                    <div class="w-full border-t border-gray-200 dark:border-border-subtle"></div>
                </div>
                <div class="relative flex justify-center text-sm">
                    <span class="px-2 bg-white dark:bg-surface-raised text-gray-500 dark:text-gray-400">{{ t('components.skuGenerator.or') }}</span>
                </div>
            </div>

            <!-- Custom Pattern -->
            <div>
                <label :for="fieldIdPrefix + '-1'" class="block text-sm font-medium text-gray-600 dark:text-gray-300 mb-2">
                    {{ t('components.skuGenerator.customPattern') }}
                </label>
                <input :id="fieldIdPrefix + '-1'"
                    v-model="customPattern"
                    @input="onCustomPatternInput"
                    type="text"
                    class="block w-full rounded-md bg-gray-50 dark:bg-surface-canvas border-gray-200 dark:border-border-subtle text-gray-900 dark:text-gray-100 placeholder-gray-500 shadow-sm focus:border-brand focus:ring-brand"
                    :placeholder="t('components.skuGenerator.patternExample', { example: '{category}-{year}-{number}' })"
                />
            </div>

            <!-- Available Variables -->
            <div class="p-4 bg-gray-50 dark:bg-surface-canvas rounded-lg">
                <p class="text-sm font-medium text-gray-600 dark:text-gray-300 mb-2">{{ t('components.skuGenerator.availableVars') }}:</p>
                <div class="grid grid-cols-2 gap-2">
                    <div v-for="variable in skuPatterns.variables" :key="variable.key" class="text-xs">
                        <code class="px-1 py-0.5 bg-gray-200 dark:bg-surface-raised rounded text-brand">{{ variable.key }}</code>
                        <span class="text-gray-600 dark:text-gray-400 ms-1">{{ variable.description }}</span>
                    </div>
                </div>
            </div>

            <!-- Preview -->
            <div v-if="skuPreview || skuGenerating" class="p-4 bg-brand/20 rounded-lg border border-brand">
                <p class="text-sm font-medium text-gray-300 mb-2">{{ t('components.skuGenerator.preview') }}:</p>
                <div v-if="skuGenerating" class="flex items-center gap-2">
                    <div class="animate-spin rounded-full h-4 w-4 border-b-2 border-brand"></div>
                    <span class="text-sm text-gray-400">{{ t('components.skuGenerator.generating') }}</span>
                </div>
                <p v-else class="text-lg font-mono font-bold text-brand">{{ skuPreview }}</p>
            </div>
        </div>

        <template #actions>
            <button
                type="button"
                @click="close"
                class="px-4 py-2 bg-surface-canvas text-gray-600 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-surface-canvas/50"
            >
                {{ t('common.cancel') }}
            </button>
            <button
                type="button"
                @click="applySKU"
                :disabled="!skuPreview || skuPreview === t('components.skuGenerator.previewError')"
                class="px-4 py-2 bg-brand-solid text-brand-solid-foreground rounded-md hover:bg-brand-solid-hover disabled:opacity-50"
            >
                {{ t('components.skuGenerator.applySku') }}
            </button>
        </template>
    </QuickAddModal>
</template>
