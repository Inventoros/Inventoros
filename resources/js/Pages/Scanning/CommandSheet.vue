<script setup>
// Printable sheet of command barcodes (Code 128, drawn by the core
// BarcodeService). Scanning one at the station does the same as its key.
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Button from '@/Components/ui/Button.vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { ArrowLeft, Printer } from '@lucide/vue';

const { t } = useI18n();

defineProps({
    groups: { type: Object, required: true },
    stationUrl: { type: String, required: true },
});

function label(code) {
    const [name, value] = code.replace(/^CMD:/, '').split(':');

    if (name === 'QTY') return t('scanStation.commands.labels.QTY', { qty: value });
    if (name === 'REASON') return t('scanStation.commands.labels.REASON', { reason: t(`scanStation.reasons.${value.toLowerCase()}`) });
    if (name === 'MODE') return t('scanStation.commands.labels.MODE', { workflow: t(`scanStation.workflows.${value.toLowerCase()}`) });

    return t(`scanStation.commands.labels.${name}`);
}

const print = () => window.print();
</script>

<template>
    <Head :title="t('scanStation.commands.title')" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <span data-crumb-root class="text-text-tertiary">{{ t('nav.sections.workspace') }}</span>
                <span class="text-text-tertiary">/</span>
                <Link :href="stationUrl" class="text-text-tertiary hover:text-text-primary">{{ t('nav.scanStation') }}</Link>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ t('scanStation.commands.title') }}</span>
            </div>
        </template>

        <div class="scan-command-sheet flex flex-col gap-6">
            <PageHeader :title="t('scanStation.commands.title')" :description="t('scanStation.commands.description')">
                <template #actions>
                    <Button size="sm" @click="print">
                        <Printer :size="14" aria-hidden="true" />
                        {{ t('scanStation.commands.print') }}
                    </Button>
                    <Button variant="secondary" size="sm" as="Link" :href="stationUrl">
                        <ArrowLeft :size="14" aria-hidden="true" />
                        {{ t('scanStation.commands.back') }}
                    </Button>
                </template>
            </PageHeader>

            <section v-for="(codes, group) in groups" :key="group" :aria-labelledby="`command-group-${group}`">
                <h2 :id="`command-group-${group}`" class="mb-3 text-base font-semibold text-text-primary">{{ t(`scanStation.commands.groups.${group}`) }}</h2>
                <ul class="grid grid-cols-1 gap-3 sm:grid-cols-[repeat(auto-fill,minmax(14rem,1fr))]">
                    <!-- Barcodes need a white quiet zone to scan, in both themes. -->
                    <li
                        v-for="item in codes"
                        :key="item.code"
                        class="flex break-inside-avoid flex-col items-center gap-1.5 rounded-lg border border-border-subtle bg-white px-3 py-4 text-neutral-900"
                        data-testid="command-card"
                    >
                        <img :src="item.image" :alt="item.code" class="h-[60px] max-w-full" />
                        <span class="text-center font-bold">{{ label(item.code) }}</span>
                        <span class="font-mono text-xs">{{ item.code }}</span>
                    </li>
                </ul>
            </section>
        </div>
    </AppLayout>
</template>

<style scoped>
@media print {
    .scan-command-sheet :deep(.page-header-actions) {
        display: none;
    }
}
</style>
