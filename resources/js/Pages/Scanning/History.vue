<script setup>
// The latest scans and what each did: everyone's for an admin, the viewer's
// own otherwise. An admin also sees open sessions and can cancel one that
// someone left open (a pick session holds its order's units until it ends).
// A unit verified without its serial, on a finished verification, can have its
// serial recorded here (the server sends resolve_url when this user may).
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Button from '@/Components/ui/Button.vue';
import TableViewport from '@/Components/ui/TableViewport.vue';
import EmptyState from '@/Components/ui/EmptyState.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import axios from 'axios';
import { useI18n } from 'vue-i18n';
import { ArrowLeft, XCircle } from '@lucide/vue';
import { displayDateTime } from '@/lib/dates';
import { resolveSerialError, resolveSerialPayload } from '@/lib/scanning/recordSerials';

const { t } = useI18n();

defineProps({
    scans: { type: Array, default: () => [] },
    workflow: { type: String, default: '' },
    workflows: { type: Array, default: () => [] },
    allUsers: { type: Boolean, default: false },
    openSessions: { type: Array, default: () => [] },
    stationUrl: { type: String, required: true },
});

const cancelling = ref(null);
const cancelError = ref('');

async function cancelSession(session) {
    if (!window.confirm(t('scanStation.history.cancelConfirm', { user: session.user ?? '', workflow: t(`scanStation.workflows.${session.workflow}`) }))) {
        return;
    }
    cancelling.value = session.id;
    cancelError.value = '';
    try {
        await axios.post(session.cancel_url);
        router.reload({ only: ['openSessions', 'scans'], preserveScroll: true });
    } catch (error) {
        cancelError.value = error?.response?.data?.message || t('scanStation.history.cancelFailed');
    } finally {
        cancelling.value = null;
    }
}

// "Record serial" for a unit verified without it: one form open at a time.
const resolving = ref(null);
const serialText = ref('');
const resolveClientId = ref('');
const resolveBusy = ref(false);
const resolveError = ref('');

function openResolve(scan) {
    resolving.value = scan.id;
    serialText.value = '';
    resolveError.value = '';
    resolveClientId.value = `history-${scan.id}-${Date.now().toString(36)}${Math.random().toString(36).slice(2, 8)}`;
}

function closeResolve() {
    resolving.value = null;
    resolveError.value = '';
}

async function submitResolve(scan) {
    const payload = resolveSerialPayload(serialText.value, resolveClientId.value);
    if (!payload || resolveBusy.value) return;
    resolveBusy.value = true;
    resolveError.value = '';
    try {
        await axios.post(scan.resolve_url, payload);
        closeResolve();
    } catch (error) {
        resolveError.value = resolveSerialError(error?.response) || t('scanStation.station.networkError');
        // A refusal is kept under this client id: the next try needs a new one.
        resolveClientId.value = `${resolveClientId.value.slice(0, 40)}-${Math.random().toString(36).slice(2, 8)}`;
    } finally {
        resolveBusy.value = false;
        router.reload({ only: ['scans'], preserveScroll: true });
    }
}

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

        <section v-if="allUsers" class="mt-6 flex flex-col gap-3" data-testid="open-sessions">
            <h2 class="text-sm font-semibold text-text-primary">{{ t('scanStation.history.openSessions') }}</h2>
            <p class="text-sm text-text-secondary">{{ t('scanStation.history.openSessionsHint') }}</p>
            <p v-if="cancelError" role="alert" class="text-sm text-status-danger">{{ cancelError }}</p>
            <TableViewport
                :label="t('scanStation.history.openSessions')"
                :empty="!openSessions.length"
                class="w-full overflow-x-auto rounded-lg border border-border-subtle bg-surface-raised"
            >
                <template #empty>
                    <EmptyState :title="t('scanStation.history.noOpenSessions')" />
                </template>
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-border-subtle text-xs uppercase tracking-wide text-text-tertiary">
                            <th class="px-3 py-2.5 text-start">{{ t('scanStation.history.started') }}</th>
                            <th class="px-3 py-2.5 text-start">{{ t('scanStation.history.who') }}</th>
                            <th class="px-3 py-2.5 text-start">{{ t('scanStation.history.workflow') }}</th>
                            <th class="px-3 py-2.5 text-start">{{ t('scanStation.station.document') }}</th>
                            <th class="px-3 py-2.5 text-end"><span class="sr-only">{{ t('scanStation.history.actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="session in openSessions" :key="session.id" class="border-b border-border-subtle align-middle text-text-primary last:border-b-0">
                            <td class="whitespace-nowrap px-3 py-2.5">{{ displayDateTime(session.created_at) }}</td>
                            <td class="px-3 py-2.5">{{ session.user }}</td>
                            <td class="px-3 py-2.5">{{ t(`scanStation.workflows.${session.workflow}`) }}</td>
                            <td class="px-3 py-2.5">{{ session.reference ?? '' }}</td>
                            <td class="px-3 py-2.5 text-end">
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    :disabled="cancelling === session.id"
                                    :data-testid="`cancel-session-${session.id}`"
                                    @click="cancelSession(session)"
                                >
                                    <XCircle :size="14" aria-hidden="true" />
                                    {{ t('scanStation.history.cancelSession') }}
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </TableViewport>
        </section>

        <div class="mt-6 flex flex-col gap-4">
            <h2 v-if="allUsers" class="text-sm font-semibold text-text-primary">{{ t('scanStation.history.scans') }}</h2>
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
                                <div v-if="scan.resolve_url" class="mt-2">
                                    <Button
                                        v-if="resolving !== scan.id"
                                        variant="secondary"
                                        size="sm"
                                        :data-testid="`record-serial-${scan.id}`"
                                        @click="openResolve(scan)"
                                    >
                                        {{ t('scanStation.history.recordSerial') }}
                                    </Button>
                                    <form v-else class="flex flex-wrap items-end gap-2" @submit.prevent="submitResolve(scan)">
                                        <div>
                                            <label :for="`record-serial-input-${scan.id}`" class="mb-1 block text-xs font-medium text-text-secondary">{{ t('scanStation.history.serialNumber') }}</label>
                                            <input
                                                :id="`record-serial-input-${scan.id}`"
                                                v-model="serialText"
                                                type="text"
                                                autocomplete="off"
                                                maxlength="255"
                                                class="h-9 w-56 rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary ds-focus-ring"
                                                @keydown.esc.prevent="closeResolve"
                                            />
                                        </div>
                                        <Button type="submit" size="sm" :disabled="resolveBusy || !serialText.trim()">{{ t('scanStation.history.recordSerial') }}</Button>
                                        <Button type="button" variant="secondary" size="sm" @click="closeResolve">{{ t('common.cancel') }}</Button>
                                        <p v-if="resolveError" role="alert" class="w-full text-sm text-status-danger">{{ resolveError }}</p>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </TableViewport>
        </div>
    </AppLayout>
</template>
