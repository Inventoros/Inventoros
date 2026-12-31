<script setup>
import TableViewport from '@/Components/ui/TableViewport.vue';
import PluginSlot from '@/Components/PluginSlot.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import ApprovalPanel from '@/Components/ApprovalPanel.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, defineAsyncComponent, ref } from 'vue';
import { useBarcodeWedge, useBarcodeLookup } from '@/composables/useBarcodeWedge';
import { useI18n } from 'vue-i18n';
import { ArrowLeft, CheckCircle2, XCircle, ScanLine, RotateCcw } from '@lucide/vue';
import { displayDateTime } from '@/lib/dates';

const BarcodeScannerModal = defineAsyncComponent(() => import('@/Components/BarcodeScannerModal.vue'));

const { t } = useI18n();

const props = defineProps({
    pluginComponents: Object,
    transfer: Object,
    canDispatch: { type: Boolean, default: true },
    canReceive: { type: Boolean, default: true },
    approval: { type: Object, default: () => ({}) },
});

// A transfer held for approval (or rejected) cannot ship or complete. A
// review never holds it: a reviewed scan station move is booked already.
const isReview = computed(() => props.transfer.approval_kind === 'review');
const awaitingApproval = computed(() => !isReview.value && ['pending', 'rejected'].includes(props.transfer.approval_status));

const processing = ref(false);

const statusVariant = (status) =>
    ({
        pending: 'warning',
        prepared: 'info',
        in_transit: 'info',
        completed: 'success',
        cancelled: 'danger',
    }[status] || 'neutral');

const getStatusLabel = (status) => {
    const labels = {
        'pending': t('stockTransfers.statuses.pending'),
        'prepared': t('stockTransfers.statuses.prepared'),
        'in_transit': t('stockTransfers.statuses.in_transit'),
        'completed': t('stockTransfers.statuses.completed'),
        'cancelled': t('stockTransfers.statuses.cancelled'),
    };
    return labels[status] || status;
};

const formatDate = (dateStr) => displayDateTime(dateStr);

const canPrepare = computed(() => props.canDispatch && props.transfer.status === 'pending' && !awaitingApproval.value);
const canShip = computed(() => props.canDispatch && props.transfer.status === 'prepared' && !awaitingApproval.value);
const canComplete = computed(() => !awaitingApproval.value && (
    (props.transfer.status === 'in_transit' && props.canReceive)
    // Completing an unshipped transfer moves stock out of the source, so it
    // needs the same source access as shipping.
    || (props.canDispatch && !props.transfer.is_inter_warehouse && ['pending', 'prepared'].includes(props.transfer.status))
));
const canCancel = computed(() => ['pending', 'prepared', 'in_transit'].includes(props.transfer.status) && !props.transfer.stock_dispatched_at);
const shipping = ref({ shipping_method: props.transfer.shipping_method || '', tracking_number: props.transfer.tracking_number || '' });
const prepareTransfer = () => transitionTransfer('prepare');
const shipTransfer = () => transitionTransfer('ship', shipping.value);
const transitionTransfer = (action, data = {}) => {
    processing.value = true;
    router.post(route(`stock-transfers.${action}`, props.transfer.id), data, { onFinish: () => { processing.value = false; } });
};

const completeTransfer = () => {
    if (!confirm(t('stockTransfers.show.confirmComplete'))) return;
    processing.value = true;
    router.post(route('stock-transfers.complete', props.transfer.id), {}, {
        onFinish: () => { processing.value = false; },
    });
};

const cancelTransfer = () => {
    if (!confirm(t('stockTransfers.show.confirmCancel'))) return;
    processing.value = true;
    router.post(route('stock-transfers.cancel', props.transfer.id), {}, {
        onFinish: () => { processing.value = false; },
    });
};

// --- Scan to verify ---------------------------------------------------
// A frontend-only checklist: scanning a product counts one unit against its
// line so the person receiving can confirm the shipment before completing.
// Nothing is saved; completing the transfer works exactly as before.
const verifying = ref(false);
const showScanner = ref(false);
const scanned = ref({});
const scanMessage = ref('');
const scanMessageTone = ref('info');
const { lookup } = useBarcodeLookup();

const scannedFor = (item) => scanned.value[item.id] || 0;
const lineState = (item) => {
    const count = scannedFor(item);
    if (count === item.quantity) return 'match';
    if (count > item.quantity) return 'over';
    return 'short';
};
const allLinesMatch = computed(() =>
    (props.transfer.items || []).length > 0
    && props.transfer.items.every(item => scannedFor(item) === item.quantity)
);

const onVerifyProduct = (product, variant = null) => {
    showScanner.value = false;
    const items = props.transfer.items || [];
    if (!variant && items.some(item => item.product_id === product.id && item.product_variant_id)) {
        scanMessage.value = t('orders.create.chooseVariant');
        scanMessageTone.value = 'warning';
        return;
    }
    // Match the exact variant, filling duplicate lines in order.
    const item = items.find(i => i.product_id === product.id && (i.product_variant_id || null) === (variant?.id || null) && scannedFor(i) < i.quantity)
        || items.find(i => i.product_id === product.id && (i.product_variant_id || null) === (variant?.id || null));
    if (!item) {
        scanMessage.value = t('scanning.notOnTransfer', { name: product.name });
        scanMessageTone.value = 'warning';
        return;
    }
    scanned.value = { ...scanned.value, [item.id]: scannedFor(item) + 1 };
    const over = scannedFor(item) > item.quantity;
    scanMessage.value = over
        ? t('scanning.overScanned', { name: item.product?.name || product.name, scanned: scannedFor(item), expected: item.quantity })
        : t('scanning.verifiedOne', { name: item.product?.name || product.name, scanned: scannedFor(item), expected: item.quantity });
    scanMessageTone.value = over ? 'warning' : 'success';
};

const onVerifyCode = async (code) => {
    try {
        const found = await lookup(code);
        if (!found) {
            scanMessage.value = t('scanning.notFound', { code });
            scanMessageTone.value = 'danger';
            return;
        }
        onVerifyProduct(found.product, found.variant);
    } catch (error) {
        scanMessage.value = t('scanning.lookupFailed');
        scanMessageTone.value = 'danger';
    }
};

const resetVerification = () => {
    scanned.value = {};
    scanMessage.value = '';
};

useBarcodeWedge(onVerifyCode, { enabled: () => verifying.value && canComplete.value && !showScanner.value });

const thClass = 'px-4 py-2.5 text-start text-xs font-medium tracking-tight text-text-secondary';
</script>

<template>
    <Head :title="t('stockTransfers.show.headTitle', { number: transfer.transfer_number })" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <Link data-crumb-root :href="route('stock-transfers.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.sections.workspace') }}</Link>
                <span class="text-text-tertiary">/</span>
                <Link :href="route('stock-transfers.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.stockTransfers') }}</Link>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ transfer.transfer_number }}</span>
            </div>
        </template>

        <PageHeader :title="transfer.transfer_number" :description="t('stockTransfers.show.subtitle')">
            <template #actions>
                <PluginSlot slot="actions" :components="pluginComponents?.actions" />
                <Badge :variant="statusVariant(transfer.status)" size="md" dot>{{ getStatusLabel(transfer.status) }}</Badge>
                <Button variant="secondary" size="sm" as="Link" :href="route('stock-transfers.index')">
                    <ArrowLeft :size="14" />
                    {{ t('stockTransfers.backToList') }}
                </Button>
            </template>
        </PageHeader>

        <!-- Plugin Slot: Header -->
        <PluginSlot slot="header" :components="pluginComponents?.header" />

        <div class="mt-6 space-y-4">
            <ApprovalPanel
                type="stock_transfer"
                :id="transfer.id"
                :status="transfer.approval_status"
                :requester="transfer.transferred_by?.name || null"
                :approver="transfer.approver?.name || null"
                :approved-at="transfer.approved_at"
                :notes="transfer.approval_notes"
                :can-decide="!!approval.can_decide"
                :kind="isReview ? 'review' : 'approval'"
                :reversal-transfer="transfer.reversal_transfer?.transfer_number || null"
            />
            <div v-if="isReview" class="rounded-md border border-border-subtle bg-surface-sunken px-4 py-3 text-sm text-text-secondary" data-testid="review-banner">
                <p>{{ t('stockTransfers.show.reviewBanner') }}</p>
                <Link
                    v-if="transfer.reversal_transfer"
                    :href="route('stock-transfers.show', transfer.reversal_transfer.id)"
                    class="mt-1 inline-flex min-h-11 items-center font-medium text-text-primary underline ds-focus-ring"
                >
                    {{ t('stockTransfers.show.openReversal', { transfer: transfer.reversal_transfer.transfer_number }) }}
                </Link>
            </div>
            <div v-if="transfer.reversed_transfer" class="rounded-md border border-border-subtle bg-surface-sunken px-4 py-3 text-sm text-text-secondary" data-testid="reverses-banner">
                <Link
                    :href="route('stock-transfers.show', transfer.reversed_transfer.id)"
                    class="inline-flex min-h-11 items-center font-medium text-text-primary underline ds-focus-ring"
                >
                    {{ t('stockTransfers.show.reversesTransfer', { transfer: transfer.reversed_transfer.transfer_number }) }}
                </Link>
            </div>
            <!-- Transfer Info -->
            <Card :padded="false">
                <div class="flex items-center justify-between px-5 pt-5">
                    <h3 class="text-sm font-semibold text-text-primary">{{ t('stockTransfers.transferDetails') }}</h3>
                    <Badge :variant="statusVariant(transfer.status)" size="md" dot>{{ getStatusLabel(transfer.status) }}</Badge>
                </div>
                <div class="p-5">
                    <dl class="grid grid-cols-1 gap-6 md:grid-cols-2">
                        <div>
                            <dt class="mb-1 text-xs text-text-tertiary">{{ t('stockTransfers.show.transferNumber') }}</dt>
                            <dd class="text-sm font-medium text-text-primary">{{ transfer.transfer_number }}</dd>
                        </div>
                        <div>
                            <dt class="mb-1 text-xs text-text-tertiary">{{ t('stockTransfers.show.transferredBy') }}</dt>
                            <dd class="text-sm font-medium text-text-primary">{{ transfer.transferred_by?.name || '-' }}</dd>
                        </div>
                        <div>
                            <dt class="mb-1 text-xs text-text-tertiary">{{ t('stockTransfers.fromLocation') }}</dt>
                            <dd class="text-sm font-medium text-text-primary">
                                {{ transfer.from_location?.name }}
                                <span v-if="transfer.from_location?.code" class="text-text-tertiary">({{ transfer.from_location.code }})</span>
                            </dd>
                        </div>
                        <div>
                            <dt class="mb-1 text-xs text-text-tertiary">{{ t('stockTransfers.toLocation') }}</dt>
                            <dd class="text-sm font-medium text-text-primary">
                                {{ transfer.to_location?.name }}
                                <span v-if="transfer.to_location?.code" class="text-text-tertiary">({{ transfer.to_location.code }})</span>
                            </dd>
                        </div>
                        <div>
                            <dt class="mb-1 text-xs text-text-tertiary">{{ t('common.createdAt') }}</dt>
                            <dd class="text-sm font-medium text-text-primary">{{ formatDate(transfer.created_at) }}</dd>
                        </div>
                        <div v-if="transfer.completed_at">
                            <dt class="mb-1 text-xs text-text-tertiary">{{ t('stockTransfers.show.completedAt') }}</dt>
                            <dd class="text-sm font-medium text-text-primary">{{ formatDate(transfer.completed_at) }}</dd>
                        </div>
                        <div v-if="transfer.completer">
                            <dt class="mb-1 text-xs text-text-tertiary">{{ t('stockTransferCompleter.completedBy') }}</dt>
                            <dd class="text-sm font-medium text-text-primary">{{ transfer.completer.name }}</dd>
                        </div>
                    </dl>

                    <div v-if="transfer.notes" class="mt-6 border-t border-border-subtle pt-6">
                        <p class="mb-1 text-xs text-text-tertiary">{{ t('common.notes') }}</p>
                        <p class="text-sm text-text-primary">{{ transfer.notes }}</p>
                    </div>
                </div>
            </Card>

            <!-- Transfer Items -->
            <Card :padded="false">
                <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('stockTransfers.transferItems') }}</h3></div>
                <div class="p-5">
                    <TableViewport class="w-full overflow-x-auto rounded-lg border border-border-subtle">
                        <table class="min-w-full">
                            <thead>
                                <tr class="border-b border-border-subtle">
                                    <th :class="thClass">{{ t('common.product') }}</th>
                                    <th :class="thClass">SKU</th>
                                    <th :class="[thClass, 'text-end']">{{ t('common.quantity') }}</th>
                                    <th :class="thClass">{{ t('common.notes') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in transfer.items" :key="item.id" class="border-b border-border-subtle transition-colors last:border-b-0 hover:bg-surface-overlay">
                                    <td class="whitespace-nowrap px-4 py-3 text-sm font-medium text-text-primary">
                                        {{ item.product?.name || '-' }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-sm text-text-tertiary">
                                        {{ item.product?.sku || '-' }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-end text-sm font-medium tabular-nums text-text-primary">
                                        {{ item.quantity }}
                                    </td>
                                    <td class="cell-wrap px-4 py-3 text-sm text-text-tertiary">
                                        {{ item.notes || '-' }}
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr class="border-t border-border-subtle">
                                    <td colspan="2" class="px-4 py-3 text-sm font-medium text-text-primary">{{ t('common.total') }}</td>
                                    <td class="px-4 py-3 text-end text-sm font-bold tabular-nums text-text-primary">
                                        {{ transfer.items?.reduce((sum, item) => sum + item.quantity, 0) || 0 }}
                                    </td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </TableViewport>
                </div>
            </Card>

            <!-- Scan to verify (frontend-only checklist) -->
            <Card v-if="canComplete" :padded="false">
                <div class="flex flex-wrap items-center justify-between gap-2 px-5 pt-5">
                    <h3 class="text-sm font-semibold text-text-primary">{{ t('scanning.verifyTitle') }}</h3>
                    <Badge v-if="verifying" :variant="allLinesMatch ? 'success' : 'warning'" size="md" dot>
                        {{ allLinesMatch ? t('scanning.allMatch') : t('scanning.notYetMatched') }}
                    </Badge>
                </div>
                <div class="p-5">
                    <p class="text-xs text-text-tertiary">{{ t('scanning.verifyHint') }}</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <Button
                            v-if="!verifying"
                            variant="secondary"
                            size="lg"
                            class="min-h-11"
                            @click="verifying = true"
                        >
                            <ScanLine :size="16" />
                            {{ t('scanning.startVerify') }}
                        </Button>
                        <template v-else>
                            <Button size="lg" class="min-h-11" @click="showScanner = true">
                                <ScanLine :size="16" />
                                {{ t('scanning.scan') }}
                            </Button>
                            <Button variant="secondary" size="lg" class="min-h-11" @click="resetVerification">
                                <RotateCcw :size="16" />
                                {{ t('scanning.reset') }}
                            </Button>
                        </template>
                    </div>

                    <p
                        v-if="scanMessage"
                        class="mt-3 text-sm font-medium"
                        :class="{
                            'text-status-success': scanMessageTone === 'success',
                            'text-status-warning': scanMessageTone === 'warning',
                            'text-status-danger': scanMessageTone === 'danger',
                        }"
                        role="status"
                        aria-live="polite"
                    >
                        {{ scanMessage }}
                    </p>

                    <ul v-if="verifying" class="mt-4 divide-y divide-border-subtle rounded-lg border border-border-subtle">
                        <li
                            v-for="item in transfer.items"
                            :key="`verify-${item.id}`"
                            class="flex min-h-11 flex-wrap items-center justify-between gap-2 px-4 py-2"
                            :class="{
                                'bg-status-success-soft': lineState(item) === 'match',
                                'bg-status-warning-soft': lineState(item) === 'over',
                            }"
                        >
                            <span class="min-w-0 text-sm font-medium text-text-primary">
                                {{ item.product?.name || '-' }}
                                <span class="block text-xs font-normal text-text-tertiary">{{ item.product?.sku || '' }}</span>
                            </span>
                            <span class="flex items-center gap-2 text-sm tabular-nums">
                                <span :class="lineState(item) === 'match' ? 'text-status-success' : lineState(item) === 'over' ? 'text-status-warning' : 'text-text-secondary'">
                                    {{ t('scanning.scannedOfExpected', { scanned: scannedFor(item), expected: item.quantity }) }}
                                </span>
                                <CheckCircle2 v-if="lineState(item) === 'match'" :size="16" class="text-status-success" />
                            </span>
                        </li>
                    </ul>
                </div>
            </Card>

            <!-- Actions -->
            <Card v-if="canPrepare || canShip || canComplete || canCancel" :padded="false">
                <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('common.actions') }}</h3></div>
                <div class="p-5">
                    <div v-if="canShip" class="mb-4 grid gap-3 sm:grid-cols-2">
                        <label class="text-sm">{{ t('shipping.service') }}<input v-model="shipping.shipping_method" class="mt-1 block w-full rounded-md border border-border-subtle bg-surface-canvas px-3 py-2 ds-focus-ring" /></label>
                        <label class="text-sm">{{ t('shipping.trackingNumber') }}<input v-model="shipping.tracking_number" class="mt-1 block w-full rounded-md border border-border-subtle bg-surface-canvas px-3 py-2 ds-focus-ring" /></label>
                    </div>
                    <div class="flex flex-wrap gap-3">
                        <Button v-if="canPrepare" :loading="processing" :disabled="processing" @click="prepareTransfer">{{ t('stockTransfers.show.prepareTransfer') }}</Button>
                        <Button v-if="canShip" :loading="processing" :disabled="processing" @click="shipTransfer">{{ t('stockTransfers.show.shipTransfer') }}</Button>
                        <Button
                            v-if="canComplete"
                            variant="default"
                            :loading="processing"
                            :disabled="processing"
                            @click="completeTransfer"
                        >
                            <CheckCircle2 :size="16" />
                            {{ processing ? t('stockTransfers.show.processing') : transfer.stock_dispatched_at ? t('stockTransfers.show.receiveTransfer') : t('stockTransfers.show.completeTransfer') }}
                        </Button>
                        <Button
                            v-if="canCancel"
                            variant="danger"
                            :loading="processing"
                            :disabled="processing"
                            @click="cancelTransfer"
                        >
                            <XCircle :size="16" />
                            {{ processing ? t('stockTransfers.show.processing') : t('stockTransfers.show.cancelTransfer') }}
                        </Button>
                    </div>
                    <p v-if="canComplete && !transfer.stock_dispatched_at" class="mt-3 text-xs text-text-tertiary">
                        {{ t('stockTransfers.show.completeHint') }}
                    </p>
                </div>
            </Card>
        </div>

        <!-- Barcode Scanner Modal (scan to verify) -->
        <BarcodeScannerModal
            :show="showScanner"
            @close="showScanner = false"
            @product-found="onVerifyProduct"
        />

        <!-- Plugin Slot: Footer -->
        <PluginSlot slot="footer" :components="pluginComponents?.footer" />
    </AppLayout>
</template>
