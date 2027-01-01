<script setup>
import { useId as useFieldId } from 'vue';
const fieldIdPrefix = useFieldId();
import DialogSurface from '@/Components/DialogSurface.vue';
import { ref } from 'vue';
import { watchModalOpen } from '@/lib/scanning/modalOpen';
import BarcodeScanner from '@/Components/BarcodeScanner.vue';
import axios from 'axios';

import { useI18n } from 'vue-i18n';
const props = defineProps({
    raw: { type: Boolean, default: false },
    show: {
        type: Boolean,
        default: false,
    },
});


const { t } = useI18n();
const emit = defineEmits(['close', 'product-found', 'location-found', 'code-scanned', 'error']);

const manualCode = ref('');
const isLoading = ref(false);
const scannerEnabled = ref(false);
const errorMessage = ref('');
const foundProduct = ref(null);
// Set when the scanned code is a variant's barcode/SKU; emitted alongside
// the product so a form can pick that variant directly.
const foundVariant = ref(null);
const foundLocation = ref(null);
const scannerMode = ref('camera'); // 'camera' or 'manual'

watchModalOpen(() => props.show, {
    onOpen: () => {
        scannerEnabled.value = scannerMode.value === 'camera';
        errorMessage.value = '';
        foundProduct.value = null;
        foundVariant.value = null;
        foundLocation.value = null;
        manualCode.value = '';
    },
    onClose: () => {
        scannerEnabled.value = false;
    },
});

const lookupBarcode = async (code) => {
    if (!code || isLoading.value) return;
    if (props.raw) {
        emit('code-scanned', code);
        return;
    }

    isLoading.value = true;
    errorMessage.value = '';
    foundProduct.value = null;
    foundVariant.value = null;
    foundLocation.value = null;

    try {
        const response = await axios.get(route('barcode.lookup'), { params: { code } });

        // Location QR labels resolve to a storage location, not a product.
        if (response.data.found && response.data.type === 'location') {
            foundLocation.value = response.data.location;
            emit('location-found', response.data.location);
        } else if (response.data.found) {
            foundProduct.value = response.data.product;
            foundVariant.value = response.data.variant ?? null;
            emit('product-found', response.data.product, foundVariant.value);
        } else {
            errorMessage.value = t('components.barcodeScanner.notFound');
        }
    } catch (err) {
        if (err.response?.status === 404) {
            errorMessage.value = t('components.barcodeScanner.notFoundDesc');
        } else if (err.response?.status === 401) {
            errorMessage.value = t('components.barcodeScanner.authRequired');
        } else {
            errorMessage.value = err.response?.data?.message || t('components.barcodeScanner.lookupFailed');
        }
        emit('error', errorMessage.value);
    } finally {
        isLoading.value = false;
    }
};

const onScan = (code) => {
    lookupBarcode(code);
};

const onScanError = (error) => {
    errorMessage.value = error;
};

const submitManualCode = () => {
    if (manualCode.value.trim()) {
        lookupBarcode(manualCode.value.trim());
    }
};

// Each mode button selects its own mode; pressing the one already selected
// changes nothing and keeps what was found.
const setMode = (mode) => {
    if (scannerMode.value === mode) return;
    scannerMode.value = mode;
    scannerEnabled.value = mode === 'camera';
    errorMessage.value = '';
    foundProduct.value = null;
    foundVariant.value = null;
    foundLocation.value = null;
};

const close = () => {
    scannerEnabled.value = false;
    emit('close');
};

const selectProduct = () => {
    if (foundProduct.value) {
        emit('product-found', foundProduct.value, foundVariant.value);
        close();
    }
};
</script>

<template>
    <DialogSurface :show="!!(show)" @close="close">
        <Transition name="modal">
            <div v-if="show" class="fixed inset-0 z-50 flex items-center justify-center">
                <!-- Backdrop -->
                <div class="absolute inset-0 bg-black/50" @click="close"></div>

                <!-- Modal -->
                <div class="relative bg-white dark:bg-surface-raised border border-gray-200 dark:border-border-subtle rounded-lg shadow-xl max-w-md w-full mx-4 max-h-[90vh] overflow-y-auto">
                    <!-- Header -->
                    <div class="flex items-center justify-between px-6 py-4 border-b border-gray-200 dark:border-border-subtle">
                        <h3 class="text-lg font-medium text-gray-900 dark:text-gray-100">
                            {{ t('stockAdjustments.create.scanBarcode') }}
                        </h3>
                        <button type="button" :aria-label="t('common.close')" @click="close" class="text-gray-400 hover:text-gray-500">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    <!-- Body -->
                    <div class="p-6 space-y-4">
                        <!-- Mode Toggle -->
                        <div class="flex items-center justify-center gap-2">
                            <button
                                type="button"
                                :aria-pressed="scannerMode === 'camera'"
                                @click="setMode('camera')"
                                :class="[
                                    'px-4 py-2 text-sm rounded-md transition-colors',
                                    scannerMode === 'camera'
                                        ? 'bg-brand-solid text-white'
                                        : 'bg-gray-100 dark:bg-surface-canvas text-gray-700 dark:text-gray-300'
                                ]"
                            >
                                <svg class="w-4 h-4 inline me-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 13a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                                {{ t('components.barcodeScanner.camera') }}
                            </button>
                            <button
                                type="button"
                                :aria-pressed="scannerMode === 'manual'"
                                @click="setMode('manual')"
                                :class="[
                                    'px-4 py-2 text-sm rounded-md transition-colors',
                                    scannerMode === 'manual'
                                        ? 'bg-brand-solid text-white'
                                        : 'bg-gray-100 dark:bg-surface-canvas text-gray-700 dark:text-gray-300'
                                ]"
                            >
                                <svg class="w-4 h-4 inline me-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                </svg>
                                {{ t('components.barcodeScanner.manualEntry') }}
                            </button>
                        </div>

                        <!-- Camera Scanner -->
                        <div v-if="scannerMode === 'camera'" class="flex justify-center">
                            <BarcodeScanner
                                :enabled="scannerEnabled"
                                :width="300"
                                :height="200"
                                @scan="onScan"
                                @error="onScanError"
                            />
                        </div>

                        <!-- Manual Entry -->
                        <div v-else class="space-y-3">
                            <label :for="fieldIdPrefix + '-1'" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                {{ t('components.barcodeScanner.inputLabel') }}
                            </label>
                            <input :id="fieldIdPrefix + '-1'"
                                v-model="manualCode"
                                type="text"
                                :placeholder="t('components.barcodeScanner.inputPlaceholder')"
                                class="block w-full rounded-md bg-gray-50 dark:bg-surface-canvas border-gray-200 dark:border-border-subtle text-gray-900 dark:text-gray-100 placeholder-gray-500 shadow-sm focus:border-brand focus:ring-brand"
                                @keyup.enter="submitManualCode"
                            />
                            <button
                                @click="submitManualCode"
                                :disabled="!manualCode.trim() || isLoading"
                                class="w-full inline-flex justify-center items-center px-4 py-2 bg-brand-solid border border-transparent rounded-md font-semibold text-xs text-brand-solid-foreground uppercase tracking-widest hover:bg-brand-solid-hover disabled:opacity-50"
                            >
                                <svg v-if="isLoading" class="animate-spin -ms-1 me-2 h-4 w-4 text-white" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                                {{ raw ? t('components.barcodeScanner.useCode') : t('components.barcodeScanner.lookup') }}
                            </button>
                        </div>

                        <!-- Loading State -->
                        <div v-if="isLoading && scannerMode === 'camera'" class="text-center text-gray-500 dark:text-gray-400">
                            <svg class="animate-spin mx-auto h-6 w-6" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                            <p class="mt-2 text-sm">{{ t('components.barcodeScanner.lookingUp') }}</p>
                        </div>

                        <!-- Error Message -->
                        <div v-if="errorMessage" class="p-3 bg-red-100 dark:bg-red-900/30 text-red-700 dark:text-red-400 rounded-md text-sm">
                            {{ errorMessage }}
                        </div>

                        <!-- Found Product -->
                        <div v-if="foundProduct" class="p-4 bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 rounded-md">
                            <h4 class="font-medium text-green-800 dark:text-green-400 mb-2">{{ t('components.barcodeScanner.productFound') }}</h4>
                            <dl class="text-sm space-y-1">
                                <div class="flex justify-between">
                                    <dt class="text-gray-600 dark:text-gray-400">{{ t('common.name') }}:</dt>
                                    <dd class="text-gray-900 dark:text-gray-100 font-medium">{{ foundProduct.name }}</dd>
                                </div>
                                <div v-if="foundVariant" class="flex justify-between">
                                    <dt class="text-gray-600 dark:text-gray-400">{{ t('orders.create.variant') }}:</dt>
                                    <dd class="text-gray-900 dark:text-gray-100 font-medium">{{ foundVariant.title || '-' }}</dd>
                                </div>
                                <div class="flex justify-between">
                                    <dt class="text-gray-600 dark:text-gray-400">SKU:</dt>
                                    <dd class="text-gray-900 dark:text-gray-100">{{ (foundVariant ? foundVariant.sku : foundProduct.sku) || '-' }}</dd>
                                </div>
                                <div class="flex justify-between">
                                    <dt class="text-gray-600 dark:text-gray-400">{{ t('components.barcodeScanner.stock') }}:</dt>
                                    <dd class="text-gray-900 dark:text-gray-100">{{ foundVariant ? foundVariant.stock : foundProduct.stock }}</dd>
                                </div>
                            </dl>
                            <button
                                @click="selectProduct"
                                class="mt-3 w-full inline-flex justify-center items-center px-4 py-2 bg-green-500 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-green-600"
                            >
                                {{ t('components.barcodeScanner.selectProduct') }}
                            </button>
                        </div>

                        <!-- Found Location -->
                        <div v-if="foundLocation" class="rounded-md border border-status-info/20 bg-status-info-soft p-4">
                            <h4 class="mb-2 font-medium text-status-info">{{ t('components.barcodeScanner.locationFound') }}</h4>
                            <p class="text-sm font-medium text-text-primary">{{ foundLocation.name }}</p>
                            <p v-if="foundLocation.code" class="font-mono text-xs text-text-secondary">{{ foundLocation.code }}</p>
                            <p class="mt-1 text-xs text-text-tertiary">
                                {{ [foundLocation.warehouse, foundLocation.aisle && t('components.barcodeScanner.aisle', { value: foundLocation.aisle }), foundLocation.shelf && t('components.barcodeScanner.shelf', { value: foundLocation.shelf }), foundLocation.bin && t('components.barcodeScanner.bin', { value: foundLocation.bin })].filter(Boolean).join(' / ') }}
                            </p>
                            <p class="mt-1 text-xs text-text-secondary">{{ t('components.barcodeScanner.productsHere', { count: foundLocation.product_count }, foundLocation.product_count) }}</p>
                            <a
                                :href="foundLocation.products_url"
                                class="mt-3 inline-flex w-full items-center justify-center rounded-md bg-brand-solid px-4 py-2 text-xs font-semibold text-brand-solid-foreground hover:bg-brand-solid-hover ds-focus-ring"
                            >
                                {{ t('components.barcodeScanner.viewProductsHere') }}
                            </a>
                        </div>

                        <!-- Instructions -->
                        <p v-if="scannerMode === 'camera' && !errorMessage && !foundProduct && !foundLocation && !isLoading" class="text-center text-sm text-gray-500 dark:text-gray-400">
                            {{ t('components.barcodeScanner.cameraHint') }}
                        </p>
                    </div>
                </div>
            </div>
        </Transition>
    </DialogSurface>
</template>

<style scoped>
.modal-enter-active,
.modal-leave-active {
    transition: opacity 0.2s ease;
}

.modal-enter-from,
.modal-leave-to {
    opacity: 0;
}
</style>
