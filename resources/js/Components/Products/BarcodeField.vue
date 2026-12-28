<script setup>
import { defineAsyncComponent, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { ScanLine } from '@lucide/vue';
import Button from '@/Components/ui/Button.vue';

const BarcodeScannerModal = defineAsyncComponent(() => import('@/Components/BarcodeScannerModal.vue'));

defineProps({
    modelValue: { type: String, default: '' },
    inputClass: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue']);
const { t } = useI18n();

const scanning = ref(false);
// Loaded on first use, then kept so closing it restores focus to the button.
const scannerLoaded = ref(false);

const openScanner = () => {
    scannerLoaded.value = true;
    scanning.value = true;
};

const fill = (code) => {
    emit('update:modelValue', code);
    scanning.value = false;
};
</script>

<template>
    <div class="flex items-center gap-2">
        <input id="barcode" :value="modelValue" type="text" :class="[inputClass, 'min-w-0 flex-1']" @input="emit('update:modelValue', $event.target.value)" />
        <Button variant="secondary" class="shrink-0" :aria-label="t('components.barcodeScanner.title')" :title="t('components.barcodeScanner.title')" @click="openScanner">
            <ScanLine :size="16" />
        </Button>
    </div>
    <!-- Raw mode: the code being entered does not belong to a product yet, so there is nothing to look up. -->
    <BarcodeScannerModal v-if="scannerLoaded" :show="scanning" raw @close="scanning = false" @code-scanned="fill" />
</template>
