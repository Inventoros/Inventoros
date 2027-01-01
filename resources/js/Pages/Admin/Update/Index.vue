<script setup>
import TableViewport from '@/Components/ui/TableViewport.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import axios from 'axios';
import {
    CircleCheck,
    TriangleAlert,
    Info,
    ExternalLink,
    Database,
    Trash2,
    RotateCcw,
} from '@lucide/vue';

import { useI18n } from 'vue-i18n';
import { displayDateTime } from '@/lib/dates';
import { canWithdrawRequest, followHandOff, followRun } from '@/lib/updateStatusPoller';
const props = defineProps({
    currentVersion: String,
    latestRelease: Object,
    updateAvailable: Boolean,
    backups: Array,
    githubRepo: String,
    interruptedUpdate: { type: Object, default: null },
    waitingUpdate: { type: Object, default: null },
    // The PHP version the scheduler (cron) last ran with, and this web PHP.
    schedulerPhpVersion: { type: String, default: null },
    webPhpVersion: { type: String, default: null },
});


const { t } = useI18n();
const isUpdating = ref(false);
const isCheckingUpdate = ref(false);
const isCreatingBackup = ref(false);
const updateProgress = ref([]);
const updateResult = ref(null);
const showBackups = ref(false);
const selectedBackup = ref(null);
const isRestoring = ref(false);
const isRecovering = ref(false);
// The maintenance bypass link for the update, restore or recovery being run.
// Shown before the long request starts, so it stays on screen if that
// request is cut off.
const bypassUrl = ref(null);
// The server's clock just before the run starts: a result recorded from
// then on belongs to this run.
const serverTime = ref(null);

const prepareMaintenanceAccess = async () => {
    const response = await axios.post(route('admin.update.prepare'));
    bypassUrl.value = response.data.bypass_url;
    serverTime.value = response.data.server_time;
};

// No response at all: a proxy or the browser gave up, but the server may
// still be working.
const connectionLost = (error) => !error.response;

// Send the long POST and follow the run through the status endpoint, so a
// request cut off by a proxy still ends with the real outcome. Resolves to
// the POST's answer or the result the status recorded; null when there was
// none after 30 minutes (the connection was lost). A run whose process died
// is reported within seconds, and the page reloads its record so Recover
// shows.
const pollOptions = (showProgress) => ({
    getStatus: () => axios.get(route('admin.update.status'), { timeout: 15000 }),
    // Sets the maintenance bypass cookie, so later polls get through.
    openBypass: () => axios.get(bypassUrl.value),
    sleep: (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
    now: () => Date.now(),
    serverTime: serverTime.value,
    onProgress: (lines) => {
        if (showProgress) {
            updateProgress.value = lines.map((line) => line.message);
        }
    },
});

const outcomeResult = ({ outcome, result }) => {
    if (outcome === 'timeout') {
        return null;
    }
    if (outcome === 'interrupted') {
        router.reload({ only: ['interruptedUpdate'] });

        return { success: false, message: t('admin.update.runStopped') };
    }
    if (outcome === 'status') {
        return { success: result.success, message: result.message, new_version: result.success ? result.to_version : null };
    }

    return result;
};

const followOperation = async (send, { showProgress = false } = {}) => outcomeResult(
    await followRun({ send, ...pollOptions(showProgress) }),
);

// The update was handed to the scheduler (see followHandOff()). Resolves
// like followOperation(), or to 'withdrawn' when it was not picked up.
const followScheduledUpdate = async () => {
    const outcome = await followHandOff({
        ...pollOptions(true),
        withdraw: async () => (await axios.post(route('admin.update.withdraw'))).data,
    });

    return outcome.outcome === 'withdrawn' ? 'withdrawn' : outcomeResult(outcome);
};

// Shown while the update waits for the scheduler, or once it runs in this
// request because the scheduler did not pick it up.
const updateNotice = ref(null);

const formatBytes = (bytes) => {
    if (bytes === 0) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
};

const formatDate = (timestamp) => {
    return displayDateTime(new Date(timestamp * 1000));
};

const checkForUpdates = async () => {
    isCheckingUpdate.value = true;
    try {
        const response = await axios.get(route('admin.update.check'));
        if (response.data.success) {
            router.reload();
        }
    } catch (error) {
        console.error('Failed to check for updates:', error);
        alert(t('admin.update.checkFailed'));
    } finally {
        isCheckingUpdate.value = false;
    }
};

const performUpdate = async () => {
    if (!confirm(t('admin.update.confirmUpdate'))) {
        return;
    }

    isUpdating.value = true;
    updateProgress.value = [];
    updateResult.value = null;
    updateNotice.value = null;

    const perform = (data) => followOperation(() => axios.post(route('admin.update.perform'), data, {
        timeout: 600000, // 10 minutes
    }), { showProgress: true });

    try {
        await prepareMaintenanceAccess();
        let result = await perform({});

        // Handed to the scheduler: follow it there. If it was not picked up,
        // run it here once (with a new bypass link, the old one went with
        // the request).
        if (result?.handed_off) {
            updateNotice.value = t('admin.update.handedOff');
            result = await followScheduledUpdate();

            if (result === 'withdrawn') {
                updateNotice.value = t('admin.update.runningInRequest');
                await prepareMaintenanceAccess();
                result = await perform({ in_request: true });
            }
        }

        updateResult.value = result ?? { success: false, message: t('admin.update.connectionLost') };

        if (updateResult.value.success) {
            setTimeout(() => {
                window.location.reload();
            }, 3000);
        }
    } catch (error) {
        console.error('Update failed:', error);
        updateResult.value = {
            success: false,
            message: connectionLost(error)
                ? t('admin.update.connectionLost')
                : (error.response?.data?.message || t('admin.update.updateFailed')),
        };
    } finally {
        isUpdating.value = false;
    }
};

const createBackup = async () => {
    if (!confirm(t('admin.update.confirmBackup'))) {
        return;
    }

    isCreatingBackup.value = true;

    try {
        const response = await axios.post(route('admin.update.backup'));

        if (response.data.success) {
            alert(response.data.message || t('admin.update.backupCreated'));
            router.reload();
        }
    } catch (error) {
        console.error('Backup failed:', error);
        alert(error.response?.data?.message || t('admin.update.backupFailed'));
    } finally {
        isCreatingBackup.value = false;
    }
};

const restoreBackup = async (backupFile) => {
    if (!confirm(t('admin.update.confirmRestore', { file: backupFile }))) {
        return;
    }

    isRestoring.value = true;

    try {
        await prepareMaintenanceAccess();
        const result = await followOperation(() => axios.post(route('admin.update.restore'), {
            backup_file: backupFile,
        }, {
            timeout: 600000, // 10 minutes
        }));

        if (result === null) {
            alert(t('admin.update.connectionLost'));
        } else if (result.success) {
            alert(t('admin.update.restoreCompleted'));
            setTimeout(() => {
                window.location.reload();
            }, 2000);
        } else {
            alert(result.message || t('admin.update.restoreFailed'));
        }
    } catch (error) {
        console.error('Restore failed:', error);
        alert(connectionLost(error) ? t('admin.update.connectionLost') : t('admin.update.restoreError'));
    } finally {
        isRestoring.value = false;
    }
};

// The site runs although the record still needs a restore: it was repaired
// by hand, and restoring the old backup would lose newer data. Offer to
// discard the record instead (or, for an unreadable record, only that).
const offerDiscard = computed(() => {
    const record = props.interruptedUpdate;

    return !!record && (record.corrupt || (record.site_running && record.needs_restore));
});

const interruptedStarted = computed(() => (props.interruptedUpdate?.started_at
    ? displayDateTime(new Date(props.interruptedUpdate.started_at))
    : ''));

const isDiscarding = ref(false);

const recoverConfirmText = () => {
    const record = props.interruptedUpdate;

    if (!record.needs_restore) {
        return t('admin.update.confirmRecoverUp');
    }

    return record.operation === 'restore'
        ? t('admin.update.confirmRecoverRestore', { file: record.backup_file })
        : t('admin.update.confirmRecoverUpdate', { started: interruptedStarted.value });
};

const recoverInterrupted = async () => {
    if (!confirm(recoverConfirmText())) {
        return;
    }

    isRecovering.value = true;

    try {
        await prepareMaintenanceAccess();
        const result = await followOperation(() => axios.post(route('admin.update.recover'), {}, {
            timeout: 600000, // 10 minutes
        }));

        if (result === null) {
            alert(t('admin.update.connectionLost'));
        } else if (result.success) {
            alert(t('admin.update.recoverCompleted'));
            window.location.reload();
        } else {
            alert(result.message || t('admin.update.recoverFailed'));
        }
    } catch (error) {
        console.error('Recovery failed:', error);
        alert(connectionLost(error) ? t('admin.update.connectionLost') : (error.response?.data?.message || t('admin.update.recoverFailed')));
    } finally {
        isRecovering.value = false;
    }
};

const discardInterrupted = async () => {
    if (!confirm(t('admin.update.confirmDiscard'))) {
        return;
    }

    isDiscarding.value = true;

    try {
        const response = await axios.post(route('admin.update.discard'));

        if (response.data.success) {
            router.reload();
        } else {
            alert(response.data.message || t('admin.update.discardFailed'));
        }
    } catch (error) {
        console.error('Discarding the record failed:', error);
        alert(error.response?.data?.message || t('admin.update.discardFailed'));
    } finally {
        isDiscarding.value = false;
    }
};

// An update handed to the scheduler that it has not started. Withdraw is
// offered once it has waited the pickup window.
const loadedAt = Date.now();
const clock = ref(loadedAt);
let clockTimer = null;
onMounted(() => {
    clockTimer = setInterval(() => {
        clock.value = Date.now();
    }, 5000);
});
onBeforeUnmount(() => clearInterval(clockTimer));
const canWithdraw = computed(() => canWithdrawRequest(props.waitingUpdate, clock.value - loadedAt));
const isWithdrawing = ref(false);

const withdrawWaiting = async () => {
    isWithdrawing.value = true;

    try {
        const response = await axios.post(route('admin.update.withdraw'));

        if (!response.data.withdrawn) {
            alert(response.data.message || t('admin.update.withdrawFailed'));
        }
        router.reload();
    } catch (error) {
        console.error('Withdrawing the update failed:', error);
        alert(error.response?.data?.message || t('admin.update.withdrawFailed'));
    } finally {
        isWithdrawing.value = false;
    }
};

const deleteBackup = async (backupFile) => {
    // The backup an unfinished update or restore needs for recovery gets a
    // stronger warning; the server refuses it without that confirmation.
    const recorded = props.interruptedUpdate?.backup_file === backupFile;
    const confirmText = recorded
        ? t('admin.update.confirmDeleteRecordedBackup', { file: backupFile })
        : t('admin.update.confirmDeleteBackup', { file: backupFile });

    if (!confirm(confirmText)) {
        return;
    }

    const send = (force) => axios.delete(route('admin.update.backup.delete'), {
        data: { backup_file: backupFile, force },
    });

    try {
        let response;
        try {
            response = await send(recorded);
        } catch (error) {
            if (error.response?.status !== 409
                || !confirm(t('admin.update.confirmDeleteRecordedBackup', { file: backupFile }))) {
                throw error;
            }
            response = await send(true);
        }

        if (response.data.success) {
            router.reload();
        }
    } catch (error) {
        if (error.response?.status === 409) {
            return;
        }
        console.error('Failed to delete backup:', error);
        alert(t('admin.update.deleteBackupFailed'));
    }
};

// major.minor: a cron PHP of another minor version may lack extensions or
// fall outside the release's supported range.
const minorVersion = (version) => (version ?? '').split('.').slice(0, 2).join('.');
const phpMismatch = computed(() => !!props.schedulerPhpVersion
    && !!props.webPhpVersion
    && minorVersion(props.schedulerPhpVersion) !== minorVersion(props.webPhpVersion));

const thClass = 'px-4 py-2.5 text-start text-xs font-medium tracking-tight text-text-secondary';
</script>

<template>
    <Head :title="t('admin.update.title')" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <Link data-crumb-root :href="route('settings.account.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.sections.workspace') }}</Link>
                <span class="text-text-tertiary">/</span>
                <Link :href="route('settings.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.settings') }}</Link>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ t('nav.updates') }}</span>
            </div>
        </template>

        <PageHeader
            :title="t('admin.update.managerTitle')"
            :description="t('admin.update.subtitle')"
        >
            <template #actions>
                <Button
                    variant="secondary"
                    size="sm"
                    :loading="isCheckingUpdate"
                    :disabled="isCheckingUpdate"
                    @click="checkForUpdates"
                >
                    {{ isCheckingUpdate ? t('admin.update.checking') : t('admin.update.checkForUpdates') }}
                </Button>
            </template>
        </PageHeader>

        <div class="mt-6 space-y-4">
            <!-- Interrupted update or restore -->
            <div
                v-if="interruptedUpdate"
                class="rounded-lg border border-status-warning/30 bg-status-warning-soft p-4"
            >
                <div class="flex items-start gap-3">
                    <TriangleAlert :size="18" class="mt-0.5 shrink-0 text-status-warning" />
                    <div class="min-w-0 flex-1 space-y-2 text-sm">
                        <p class="font-semibold text-text-primary">{{ t('admin.update.interruptedTitle') }}</p>
                        <p v-if="interruptedUpdate.operation === 'update'" class="text-text-secondary">
                            {{ t('admin.update.interruptedUpdateBody', {
                                from: interruptedUpdate.from_version,
                                to: interruptedUpdate.to_version,
                                started: interruptedStarted,
                            }) }}
                        </p>
                        <p v-else-if="interruptedUpdate.operation === 'restore'" class="text-text-secondary">
                            {{ t('admin.update.interruptedRestoreBody', {
                                file: interruptedUpdate.backup_file,
                                started: interruptedStarted,
                            }) }}
                        </p>
                        <template v-if="offerDiscard">
                            <p v-if="!interruptedUpdate.corrupt" class="text-text-secondary">{{ t('admin.update.interruptedRunningBody') }}</p>
                            <Button
                                variant="secondary"
                                size="sm"
                                :loading="isDiscarding"
                                :disabled="isDiscarding"
                                @click="discardInterrupted"
                            >
                                {{ isDiscarding ? t('admin.update.discarding') : t('admin.update.discardRecord') }}
                            </Button>
                        </template>
                        <p v-if="!offerDiscard" class="text-text-secondary">{{ t('admin.update.interruptedHint') }}</p>
                        <Button
                            v-if="!offerDiscard"
                            variant="default"
                            size="sm"
                            :loading="isRecovering"
                            :disabled="isRecovering"
                            @click="recoverInterrupted"
                        >
                            <RotateCcw :size="14" />
                            {{ isRecovering ? t('admin.update.recovering') : t('admin.update.recover') }}
                        </Button>
                    </div>
                </div>
            </div>

            <!-- Update waiting for the scheduler -->
            <div
                v-if="waitingUpdate && !isUpdating"
                class="rounded-lg border border-border-subtle bg-surface-raised p-4"
            >
                <div class="flex items-start gap-3">
                    <Info :size="18" class="mt-0.5 shrink-0 text-brand" />
                    <div class="min-w-0 flex-1 space-y-2 text-sm">
                        <p class="font-semibold text-text-primary">{{ t('admin.update.waitingTitle') }}</p>
                        <p class="text-text-secondary">
                            {{ t('admin.update.waitingBody', { name: waitingUpdate.requested_by ?? '-', minutes: Math.ceil(waitingUpdate.pickup_seconds / 60) }) }}
                        </p>
                        <Button
                            variant="secondary"
                            size="sm"
                            :loading="isWithdrawing"
                            :disabled="isWithdrawing || !canWithdraw"
                            @click="withdrawWaiting"
                        >
                            {{ isWithdrawing ? t('admin.update.withdrawing') : t('admin.update.withdraw') }}
                        </Button>
                    </div>
                </div>
            </div>

            <!-- Maintenance bypass link -->
            <div
                v-if="bypassUrl"
                class="rounded-lg border border-border-subtle bg-surface-raised p-4"
            >
                <div class="flex items-start gap-3">
                    <Info :size="18" class="mt-0.5 shrink-0 text-brand" />
                    <div class="min-w-0 flex-1 space-y-1 text-sm">
                        <p class="font-semibold text-text-primary">{{ t('admin.update.bypassTitle') }}</p>
                        <p class="text-text-secondary">{{ t('admin.update.bypassHint') }}</p>
                        <a :href="bypassUrl" class="block break-all font-mono text-xs text-brand hover:underline">{{ bypassUrl }}</a>
                    </div>
                </div>
            </div>

            <!-- Current Version Card -->
            <Card :padded="false">
                <div class="px-5 pt-5">
                    <h3 class="text-sm font-semibold text-text-primary">{{ t('admin.update.currentVersion') }}</h3>
                </div>
                <div class="p-5">
                    <div class="flex items-center justify-between gap-4">
                        <div class="flex items-center gap-3">
                            <p class="text-3xl font-bold tabular-nums text-brand">{{ currentVersion }}</p>
                            <Badge :variant="updateAvailable ? 'warning' : 'success'" size="md" dot>
                                {{ updateAvailable ? t('admin.update.updateAvailable') : t('admin.update.upToDateBadge') }}
                            </Badge>
                        </div>
                        <component
                            :is="updateAvailable ? TriangleAlert : CircleCheck"
                            :size="40"
                            :class="updateAvailable ? 'text-status-warning' : 'text-status-success'"
                        />
                    </div>
                    <p class="mt-2 text-xs text-text-tertiary">{{ t('admin.update.installedVersion') }}</p>
                </div>
            </Card>

            <!-- Update Available Card -->
            <Card v-if="updateAvailable && latestRelease" :padded="false">
                <div class="flex items-start justify-between gap-4 px-5 pt-5">
                    <div>
                        <h3 class="text-sm font-semibold text-text-primary">{{ t('admin.update.updateAvailable') }}</h3>
                        <p class="mt-0.5 text-xs text-text-secondary">{{ t('admin.update.newVersionReady') }}</p>
                    </div>
                    <Badge variant="brand" size="md">{{ latestRelease.version }}</Badge>
                </div>
                <div class="p-5">
                    <div v-if="latestRelease.name" class="mb-3">
                        <h4 class="text-sm font-semibold text-text-primary">{{ latestRelease.name }}</h4>
                    </div>

                    <div v-if="latestRelease.body" class="mb-4">
                        <h4 class="mb-2 text-xs font-medium uppercase tracking-wider text-text-tertiary">{{ t('admin.update.releaseNotes') }}</h4>
                        <div class="whitespace-pre-wrap rounded-lg border border-border-subtle bg-surface-canvas p-4 text-sm text-text-secondary">{{ latestRelease.body }}</div>
                    </div>

                    <div v-if="latestRelease.html_url" class="mb-4">
                        <a
                            :href="latestRelease.html_url"
                            target="_blank"
                            class="inline-flex items-center gap-1.5 text-sm text-brand hover:underline"
                        >
                            {{ t('admin.update.viewOnGithub') }}
                            <ExternalLink :size="14" />
                        </a>
                    </div>

                    <Button
                        variant="default"
                        class="w-full"
                        :loading="isUpdating"
                        :disabled="isUpdating"
                        @click="performUpdate"
                    >
                        {{ isUpdating ? t('admin.update.updating') : t('admin.update.installUpdate') }}
                    </Button>

                    <p class="mt-2 text-center text-xs text-text-tertiary">
                        {{ t('admin.update.backupNote') }}
                    </p>
                </div>
            </Card>

            <!-- No Update Available -->
            <Card v-else-if="!updateAvailable">
                <div class="flex items-center gap-4">
                    <CircleCheck :size="32" class="shrink-0 text-status-success" />
                    <div>
                        <h3 class="text-sm font-semibold text-text-primary">{{ t('admin.update.upToDate') }}</h3>
                        <p class="mt-0.5 text-sm text-text-secondary">{{ t('admin.update.latestVersion') }}</p>
                    </div>
                </div>
            </Card>

            <!-- Update Progress -->
            <Card v-if="isUpdating || updateResult" :padded="false">
                <div class="px-5 pt-5">
                    <h3 class="text-sm font-semibold text-text-primary">{{ t('admin.update.updateProgress') }}</h3>
                </div>
                <div class="p-5">
                    <p v-if="updateNotice" class="mb-3 text-sm text-text-secondary">{{ updateNotice }}</p>

                    <div v-if="isUpdating" class="space-y-3">
                        <div class="flex items-center gap-3">
                            <span class="h-4 w-4 animate-spin rounded-full border-2 border-brand border-e-transparent"></span>
                            <span class="text-sm text-text-secondary">{{ t('admin.update.updatingApp') }}</span>
                        </div>
                        <div class="h-1.5 w-full overflow-hidden rounded-full bg-surface-sunken">
                            <div class="h-full w-1/3 animate-pulse rounded-full bg-brand-solid"></div>
                        </div>
                    </div>

                    <ol
                        v-if="updateProgress.length > 0"
                        class="mt-4 max-h-60 space-y-1 overflow-y-auto rounded-lg border border-border-subtle bg-surface-canvas p-3 font-mono text-xs text-text-secondary"
                    >
                        <li v-for="(line, index) in updateProgress" :key="index">{{ line }}</li>
                    </ol>

                    <div v-if="updateResult" :class="isUpdating || updateProgress.length > 0 ? 'mt-4' : ''">
                        <div
                            v-if="updateResult.success"
                            class="rounded-lg border border-status-success/20 bg-status-success-soft p-4"
                        >
                            <div class="flex items-start gap-3">
                                <CircleCheck :size="18" class="mt-0.5 shrink-0 text-status-success" />
                                <div class="text-sm text-status-success">
                                    <p class="font-semibold">{{ updateResult.message }}</p>
                                    <p v-if="updateResult.new_version" class="mt-1">
                                        {{ t('admin.update.updatedTo', { version: updateResult.new_version }) }}
                                    </p>
                                    <p class="mt-1">{{ t('admin.update.willReload') }}</p>
                                </div>
                            </div>
                        </div>
                        <div
                            v-else
                            class="rounded-lg border border-status-danger/20 bg-status-danger-soft p-4"
                        >
                            <div class="flex items-start gap-3">
                                <TriangleAlert :size="18" class="mt-0.5 shrink-0 text-status-danger" />
                                <p class="text-sm font-semibold text-status-danger">{{ updateResult.message }}</p>
                            </div>
                        </div>
                    </div>
                </div>
            </Card>

            <!-- Backup Management -->
            <Card :padded="false">
                <div class="flex items-start justify-between gap-4 px-5 pt-5">
                    <div>
                        <h3 class="text-sm font-semibold text-text-primary">{{ t('admin.update.backupManagement') }}</h3>
                        <p class="mt-0.5 text-xs text-text-secondary">
                            {{ t('admin.update.backupHint') }}
                        </p>
                    </div>
                    <Button
                        variant="secondary"
                        size="sm"
                        :loading="isCreatingBackup"
                        :disabled="isCreatingBackup"
                        @click="createBackup"
                    >
                        <Database :size="14" />
                        {{ isCreatingBackup ? t('admin.update.creatingBackup') : t('admin.update.createBackup') }}
                    </Button>
                </div>

                <div class="p-5">
                    <TableViewport
                        v-if="backups && backups.length > 0"
                        class="w-full overflow-x-auto rounded-lg border border-border-subtle bg-surface-raised"
                    >
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-border-subtle">
                                    <th :class="thClass">{{ t('admin.update.filename') }}</th>
                                    <th :class="thClass">{{ t('admin.update.size') }}</th>
                                    <th :class="thClass">{{ t('common.createdAt') }}</th>
                                    <th :class="[thClass, 'text-end']">{{ t('common.actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="backup in backups"
                                    :key="backup.filename"
                                    class="border-b border-border-subtle transition-colors last:border-b-0 hover:bg-surface-overlay"
                                >
                                    <td class="px-4 py-3 font-mono text-xs text-text-secondary">{{ backup.filename }}</td>
                                    <td class="px-4 py-3 tabular-nums text-text-secondary">{{ formatBytes(backup.size) }}</td>
                                    <td class="px-4 py-3 text-text-secondary">{{ formatDate(backup.created_at) }}</td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center justify-end gap-1">
                                            <button
                                                @click="restoreBackup(backup.filename)"
                                                :disabled="isRestoring"
                                                class="rounded-md p-1.5 text-text-tertiary transition-colors hover:bg-surface-sunken hover:text-brand disabled:opacity-50"
                                                :title="t('admin.update.restore')"
                                            >
                                                <RotateCcw :size="16" />
                                            </button>
                                            <button
                                                @click="deleteBackup(backup.filename)"
                                                class="rounded-md p-1.5 text-text-tertiary transition-colors hover:bg-surface-sunken hover:text-status-danger"
                                                :title="t('common.delete')"
                                            >
                                                <Trash2 :size="16" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </TableViewport>

                    <div v-else class="flex flex-col items-center gap-2 py-8 text-center">
                        <Database :size="22" class="text-text-tertiary" />
                        <p class="text-sm text-text-tertiary">{{ t('admin.update.noBackups') }}</p>
                    </div>
                </div>
            </Card>

            <!-- Information Card -->
            <Card :padded="false">
                <div class="px-5 pt-5">
                    <h3 class="text-sm font-semibold text-text-primary">{{ t('admin.update.updateInfo') }}</h3>
                </div>
                <div class="p-5">
                    <ul class="space-y-2.5 text-sm text-text-secondary">
                        <li class="flex items-start gap-2.5">
                            <Info :size="16" class="mt-0.5 shrink-0 text-brand" />
                            <span>{{ t('admin.update.fetchedFromRepo', { repo: githubRepo }) }}</span>
                        </li>
                        <li class="flex items-start gap-2.5">
                            <Info :size="16" class="mt-0.5 shrink-0 text-brand" />
                            <span>{{ t('admin.update.autoBackup') }}</span>
                        </li>
                        <li class="flex items-start gap-2.5">
                            <Info :size="16" class="mt-0.5 shrink-0 text-brand" />
                            <span>{{ t('admin.update.maintenanceMode') }}</span>
                        </li>
                        <li class="flex items-start gap-2.5">
                            <Info :size="16" class="mt-0.5 shrink-0 text-brand" />
                            <span>{{ t('admin.update.autoMigrations') }}</span>
                        </li>
                        <li class="flex items-start gap-2.5">
                            <Info :size="16" class="mt-0.5 shrink-0 text-brand" />
                            <span>
                                {{ t('admin.update.webPhp', { version: webPhpVersion }) }}<br>
                                {{ schedulerPhpVersion
                                    ? t('admin.update.schedulerPhp', { version: schedulerPhpVersion })
                                    : t('admin.update.schedulerPhpUnknown') }}
                            </span>
                        </li>
                    </ul>
                    <div
                        v-if="phpMismatch"
                        class="mt-4 flex items-start gap-2.5 rounded-lg border border-status-warning/30 bg-status-warning-soft p-3 text-sm text-text-secondary"
                    >
                        <TriangleAlert :size="16" class="mt-0.5 shrink-0 text-status-warning" />
                        <span>{{ t('admin.update.phpMismatch', { scheduler: schedulerPhpVersion, web: webPhpVersion }) }} {{ t('admin.update.phpMismatchUpdates') }}</span>
                    </div>
                </div>
            </Card>
        </div>
    </AppLayout>
</template>
