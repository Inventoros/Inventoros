<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import EmptyState from '@/Components/ui/EmptyState.vue';
import Pagination from '@/Components/ui/Pagination.vue';
import TableViewport from '@/Components/ui/TableViewport.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { RotateCcw, Trash2 } from '@lucide/vue';
import { displayDateTime } from '@/lib/dates';

defineProps({
    supported: { type: Boolean, required: true },
    retentionDays: { type: Number, required: true },
    jobs: { type: Object, default: null },
});

const { t } = useI18n();
const busy = ref(false);
const retryCommand = 'php artisan queue:retry all';
const thClass = 'px-4 py-3 text-start text-xs font-medium uppercase tracking-wider text-text-tertiary';

const options = () => ({
    preserveScroll: true,
    onStart: () => (busy.value = true),
    onFinish: () => (busy.value = false),
});

const retry = (job) => router.post(route('settings.failed-jobs.retry', job.uuid), {}, options());

const retryAll = () => {
    if (confirm(t('failedJobs.confirmRetryAll'))) {
        router.post(route('settings.failed-jobs.retry-all'), {}, options());
    }
};

const destroy = (job) => {
    if (confirm(t('failedJobs.confirmDelete'))) {
        router.delete(route('settings.failed-jobs.destroy', job.uuid), options());
    }
};
</script>

<template>
    <Head :title="t('failedJobs.title')" />
    <AppLayout>
        <template #header>
            <Link :href="route('settings.index')" class="text-sm text-text-secondary hover:text-text-primary">{{ t('settings.title') }}</Link>
        </template>
        <PageHeader :title="t('failedJobs.title')" :description="t('failedJobs.description')" />

        <Card v-if="!supported" class="mt-6">
            <p class="text-sm text-text-secondary">{{ t('failedJobs.unsupported') }}</p>
            <code dir="ltr" class="mt-2 block font-mono text-sm text-text-primary">{{ retryCommand }}</code>
        </Card>

        <template v-else>
            <div class="mt-6 flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-text-secondary">{{ t('failedJobs.retention', { days: retentionDays }) }}</p>
                <Button v-if="jobs.total > 0" variant="secondary" :disabled="busy" @click="retryAll">
                    <RotateCcw :size="14" aria-hidden="true" />{{ t('failedJobs.retryAll') }}
                </Button>
            </div>

            <Card class="mt-4" :padded="false">
                <EmptyState v-if="!jobs.data.length" :title="t('failedJobs.emptyTitle')" :description="t('failedJobs.emptyDescription')" />
                <TableViewport v-else :label="t('failedJobs.title')" class="w-full overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-border-subtle">
                                <th :class="thClass">{{ t('failedJobs.job') }}</th>
                                <th :class="thClass">{{ t('failedJobs.queue') }}</th>
                                <th :class="thClass">{{ t('failedJobs.failedAt') }}</th>
                                <th :class="thClass">{{ t('failedJobs.error') }}</th>
                                <th :class="[thClass, 'text-end']">{{ t('common.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border-subtle">
                            <tr v-for="job in jobs.data" :key="job.uuid" class="align-top">
                                <td class="px-4 py-3">
                                    <p class="break-all font-mono text-xs text-text-primary">{{ job.name || t('failedJobs.unknownJob') }}</p>
                                    <p v-if="!job.retryable" class="mt-1 text-xs text-status-warning">{{ job.reason === 'import_upload_gone' ? t('failedJobs.importAgain') : t('failedJobs.cannotRetry') }}</p>
                                </td>
                                <td class="px-4 py-3 text-text-secondary">{{ job.connection }} / {{ job.queue }}</td>
                                <td class="px-4 py-3 text-text-secondary">{{ displayDateTime(job.failed_at) }}</td>
                                <td class="min-w-64 break-words px-4 py-3 text-xs text-text-secondary" dir="ltr">{{ job.error }}</td>
                                <td class="px-4 py-3">
                                    <div class="flex justify-end gap-2">
                                        <Button v-if="job.retryable" size="sm" variant="secondary" :disabled="busy" @click="retry(job)">
                                            <RotateCcw :size="14" aria-hidden="true" />{{ t('failedJobs.retry') }}
                                        </Button>
                                        <Button size="sm" variant="ghost" :disabled="busy" @click="destroy(job)">
                                            <Trash2 :size="14" aria-hidden="true" />{{ t('common.delete') }}
                                        </Button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </TableViewport>
            </Card>
            <Pagination :paginator="jobs" />
        </template>
    </AppLayout>
</template>
