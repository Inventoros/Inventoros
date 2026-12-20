<script setup>
// The latest scans and what each did: everyone's for an admin, the viewer's
// own otherwise.
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Button from '@/Components/ui/Button.vue';
import TableViewport from '@/Components/ui/TableViewport.vue';
import EmptyState from '@/Components/ui/EmptyState.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { ArrowLeft } from '@lucide/vue';
import { displayDateTime } from '@/lib/dates';

const { t } = useI18n();

defineProps({
    scans: { type: Array, default: () => [] },
    workflow: { type: String, default: '' },
    workflows: { type: Array, default: () => [] },
    allUsers: { type: Boolean, default: false },
    stationUrl: { type: String, required: true },
});

const filter = (event) => {
    const value = event.target.value;
    router.get(route('scan.history'), value ? { workflow: value } : {}, { preserveScroll: true, preserveState: true });
};

const OUTCOME_CLASSES = {
    applied: 'bg-status-success-soft text-status-success',
    recorded: 'bg-status-success-soft text-status-success',
    held: 'bg-status-warning-soft text-status-warning',
    refused: 'bg-status-danger-soft text-status-danger',
    lookup: 'bg-surface-sunken text-text-secondary',
};
const outcomeClass = (outcome) => OUTCOME_CLASSES[outcome] ?? OUTCOME_CLASSES.lookup;
</script>

<template>
    <Head :title="t('scanStation.history.title')" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <span data-crumb-root class="text-text-tertiary">{{ t('nav.sections.workspace') }}</span>
                <span class="text-text-tertiary">/</span>
                <Link :href="stationUrl" class="text-text-tertiary hover:text-text-primary">{{ t('nav.scanStation') }}</Link>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ t('scanStation.history.title') }}</span>
            </div>
        </template>

        <PageHeader :title="t('scanStation.history.title')" :description="t('scanStation.history.description')">
            <template #actions>
                <Button variant="secondary" size="sm" as="Link" :href="stationUrl">
                    <ArrowLeft :size="14" aria-hidden="true" />
                    {{ t('scanStation.commands.back') }}
                </Button>
            </template>
        </PageHeader>

        <div class="mt-6 flex flex-col gap-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <p class="text-sm text-text-secondary" data-testid="history-scope">{{ allUsers ? t('scanStation.history.everyone') : t('scanStation.history.mine') }}</p>
                <div class="w-full sm:w-64">
                    <label for="scan-history-workflow" class="mb-1 block text-xs font-medium text-text-secondary">{{ t('scanStation.history.workflow') }}</label>
                    <select
                        id="scan-history-workflow"
                        :value="workflow"
                        class="h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary ds-focus-ring"
                        @change="filter"
                    >
                        <option value="">{{ t('scanStation.history.all') }}</option>
                        <option v-for="name in workflows" :key="name" :value="name">{{ t(`scanStation.workflows.${name}`) }}</option>
                    </select>
                </div>
            </div>

            <TableViewport
                :label="t('scanStation.history.title')"
                :empty="!scans.length"
                class="w-full overflow-x-auto rounded-lg border border-border-subtle bg-surface-raised"
            >
                <template #empty>
                    <EmptyState :title="t('scanStation.history.empty')" />
                </template>
                <table class="w-full text-sm" data-testid="history-table">
                    <thead>
                        <tr class="border-b border-border-subtle text-xs uppercase tracking-wide text-text-tertiary">
                            <th class="px-3 py-2.5 text-start">{{ t('scanStation.history.when') }}</th>
                            <th v-if="allUsers" class="px-3 py-2.5 text-start">{{ t('scanStation.history.who') }}</th>
                            <th class="px-3 py-2.5 text-start">{{ t('scanStation.history.workflow') }}</th>
                            <th class="px-3 py-2.5 text-start">{{ t('scanStation.history.result') }}</th>
                            <th class="px-3 py-2.5 text-start">{{ t('scanStation.history.message') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="scan in scans" :key="scan.id" class="border-b border-border-subtle align-top text-text-primary last:border-b-0">
                            <td class="whitespace-nowrap px-3 py-2.5">{{ displayDateTime(scan.created_at) }}</td>
                            <td v-if="allUsers" class="px-3 py-2.5">{{ scan.user }}</td>
                            <td class="px-3 py-2.5">{{ t(`scanStation.workflows.${scan.workflow}`) }}</td>
                            <td class="px-3 py-2.5">
                                <span :class="['whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-bold', outcomeClass(scan.outcome)]">{{ t(`scanStation.outcomes.${scan.outcome}`) }}</span>
                            </td>
                            <td class="min-w-64 px-3 py-2.5">
                                <span :class="{ 'line-through': scan.undone }">{{ scan.message }}</span>
                                <span v-if="scan.undone" class="text-text-tertiary"> ({{ t('scanStation.station.undone') }})</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </TableViewport>
        </div>
    </AppLayout>
</template>
