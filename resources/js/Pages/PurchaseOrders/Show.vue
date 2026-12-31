<script setup>
import TableViewport from '@/Components/ui/TableViewport.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import PluginSlot from '@/Components/PluginSlot.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import SendDocumentModal from '@/Components/SendDocumentModal.vue';
import ApprovalPanel from '@/Components/ApprovalPanel.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { displayCalendarDate, displayDate } from '@/lib/dates';
import { formatMoney } from '@/lib/money';
import { formatTaxRate } from '@/lib/lineTax';
import { ArrowLeft, Pencil, Download, Eye, Send, PackageCheck, Ban, Trash2, CircleCheck } from '@lucide/vue';
import { usePermissions } from '@/composables/usePermissions';

const { canVisit, hasPermission } = usePermissions();

const { t } = useI18n();

const props = defineProps({
    purchaseOrder: Object,
    pluginComponents: Object,
    approval: { type: Object, default: () => ({}) },
    exchangeRate: { type: Object, default: null },
    canRecordExchangeRate: { type: Boolean, default: false },
    // Tax per line rate, then any tax entered as an amount (rate null), each
    // with converted_taxable / converted_tax in the organization currency.
    taxBreakdown: { type: Array, default: () => [] },
});

// Lines that carry their own tax (by rate or as an amount) show net, tax and
// gross; the totals then list the tax per rate.
const showLineTax = computed(() => (props.purchaseOrder.items ?? []).some((item) => item.tax_rate !== null || Number(item.tax) !== 0));
const hasLineTaxRates = computed(() => (props.purchaseOrder.items ?? []).some((item) => item.tax_rate !== null));
const taxLabel = (entry) => (entry.rate !== null
    ? t('tax.byRate', { rate: formatTaxRate(entry.rate), amount: formatCurrency(entry.taxable) })
    : t('tax.otherTax'));
const footSpan = computed(() => (showLineTax.value ? 7 : 5));

// Amounts in the organization's currency, at the PO's own (snapshot) rate.
const foreignCurrency = computed(() => !!props.exchangeRate?.is_foreign_currency);
const rate = computed(() => props.exchangeRate?.rate ?? null);
const formatConverted = (value) => formatMoney(value, props.exchangeRate?.organization_currency);
const convertLine = (value) => (rate.value ? formatConverted(Number(value) * Number(rate.value)) : null);

const rateSourceText = computed(() => {
    const summary = props.exchangeRate;
    if (!summary?.rate) return '';
    const provider = summary.provider_name || summary.provider || '';
    switch (summary.source) {
        case 'manual':
            return summary.set_by_name ? t('exchangeRates.show.enteredBy', { name: summary.set_by_name }) : t('exchangeRates.source.manual');
        case 'confirmed':
            return t('exchangeRates.show.confirmedBy', { provider, name: summary.set_by_name || '-' });
        case 'fallback':
            return t('exchangeRates.show.fromFallback', { provider });
        default:
            return provider;
    }
});

const recordForm = useForm({ exchange_rate: '' });
const recordRate = () => {
    recordForm.post(route('purchase-orders.exchange-rate.record', props.purchaseOrder.id), { preserveScroll: true });
};

// A draft the organization's approval rules cover cannot be sent until it
// is approved, and is frozen while an approver is looking at it.
const awaitingApproval = computed(() =>
    props.purchaseOrder.status === 'draft'
    && props.approval.needs_approval
    && props.purchaseOrder.approval_status !== 'approved'
);
const lockedForApproval = computed(() => props.purchaseOrder.approval_status === 'pending');

const formatCurrency = (value) => {
    return formatMoney(value, props.purchaseOrder.currency);
};

// sent_at is an instant, shown in the viewer's timezone.
const formatDate = (dateString) => {
    if (!dateString) return '-';
    return displayDate(dateString);
};

// order_date, expected_date and received_date are calendar days (date columns).
const formatDay = (dateString) =>
    displayCalendarDate(dateString);

const statusVariant = (status) =>
    ({
        draft: 'neutral',
        sent: 'info',
        partial: 'warning',
        received: 'success',
        cancelled: 'danger',
    }[status] || 'neutral');

const statusLabels = computed(() => ({
    draft: t('purchaseOrders.status.draft'),
    sent: t('purchaseOrders.status.sent'),
    partial: t('purchaseOrders.status.partial'),
    received: t('purchaseOrders.status.received'),
    cancelled: t('purchaseOrders.status.cancelled'),
}));

const showSendModal = ref(false);

// Drafts are sent for the first time; orders already with the supplier can be re-sent.
const canSend = computed(() => ['draft', 'sent', 'partial'].includes(props.purchaseOrder.status) && !awaitingApproval.value);
const isResend = computed(() => props.purchaseOrder.status !== 'draft');

// An order placed some other way (the supplier's website, a phone call) can be
// marked sent without an email, under the same approval rules as sending.
const canMarkSent = computed(() =>
    props.purchaseOrder.status === 'draft'
    && (props.purchaseOrder.items?.length || 0) > 0
    && !awaitingApproval.value
    && hasPermission('edit_purchase_orders')
);
const markingSent = ref(false);

const markSent = () => {
    if (markingSent.value || !confirm(t('purchaseOrders.show.confirmMarkSent', { number: props.purchaseOrder.po_number }))) {
        return;
    }
    router.post(route('purchase-orders.mark-sent', props.purchaseOrder.id), {}, {
        preserveScroll: true,
        onStart: () => { markingSent.value = true; },
        onFinish: () => { markingSent.value = false; },
    });
};

// queued_at is stamped when the email is queued, sent_at when it is delivered;
// a queued_at newer than sent_at means the latest send has not gone out yet.
const emailQueued = computed(() => {
    const { queued_at: queuedAt, sent_at: sentAt } = props.purchaseOrder;
    return Boolean(queuedAt) && (!sentAt || new Date(sentAt) < new Date(queuedAt));
});

// sent_to is left out for users who may not see the supplier's email.
const sentSummary = computed(() => {
    const to = props.purchaseOrder.sent_to;
    if (emailQueued.value) {
        const date = formatDate(props.purchaseOrder.queued_at);
        return to ? t('documentEmail.queuedOn', { to, date }) : t('documentEmail.queuedOnDate', { date });
    }
    if (!props.purchaseOrder.sent_at) {
        return null;
    }
    const date = formatDate(props.purchaseOrder.sent_at);
    return to ? t('documentEmail.sentOn', { to, date }) : t('documentEmail.sentOnDate', { date });
});

const cancelPO = () => {
    if (confirm(t('purchaseOrders.show.confirmCancel'))) {
        router.post(route('purchase-orders.cancel', props.purchaseOrder.id));
    }
};

const deletePO = () => {
    if (confirm(t('purchaseOrders.confirmDelete', { number: props.purchaseOrder.po_number }))) {
        router.delete(route('purchase-orders.destroy', props.purchaseOrder.id));
    }
};

const thClass = 'px-4 py-2.5 text-start text-xs font-medium tracking-tight text-text-secondary';
</script>

<template>
    <Head :title="purchaseOrder.po_number" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <Link data-crumb-root :href="route('purchase-orders.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.sections.workspace') }}</Link>
                <span class="text-text-tertiary">/</span>
                <Link :href="route('purchase-orders.index')" class="text-text-tertiary hover:text-text-primary">{{ t('purchaseOrders.title') }}</Link>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ purchaseOrder.po_number }}</span>
            </div>
        </template>

        <PageHeader
            :title="purchaseOrder.po_number"
            :description="t('purchaseOrders.show.orderDateOn', { date: formatDay(purchaseOrder.order_date) })"
        >
            <template #actions>
                <PluginSlot slot="actions" :components="pluginComponents?.actions" />
                <Badge :variant="statusVariant(purchaseOrder.status)" size="sm" dot>
                    {{ statusLabels[purchaseOrder.status] || purchaseOrder.status }}
                </Badge>
                <Button
                    variant="secondary"
                    size="sm"
                    as="a"
                    :href="route('purchase-orders.invoice.download', purchaseOrder.id)"
                >
                    <Download :size="14" />
                    {{ t('purchaseOrders.show.downloadPdf') }}
                </Button>
                <Button
                    variant="secondary"
                    size="sm"
                    as="a"
                    :href="route('purchase-orders.invoice.preview', purchaseOrder.id)"
                    target="_blank"
                >
                    <Eye :size="14" />
                    {{ t('purchaseOrders.show.previewPdf') }}
                </Button>
                <Button
                    v-if="(purchaseOrder.status === 'draft' && !lockedForApproval) && canVisit('purchase-orders.edit')"
                    variant="default"
                    size="sm"
                    as="Link"
                    :href="route('purchase-orders.edit', purchaseOrder.id)"
                >
                    <Pencil :size="14" />
                    {{ t('common.edit') }}
                </Button>
                <Button
                    v-if="(purchaseOrder.status === 'sent' || purchaseOrder.status === 'partial') && canVisit('purchase-orders.receive')"
                    variant="default"
                    size="sm"
                    as="Link"
                    :href="route('purchase-orders.receive', purchaseOrder.id)"
                >
                    <PackageCheck :size="14" />
                    {{ t('purchaseOrders.show.receiveItems') }}
                </Button>
                <Button variant="secondary" size="sm" as="Link" :href="route('purchase-orders.index')">
                    <ArrowLeft :size="14" />
                    {{ t('common.back') }}
                </Button>
            </template>
        </PageHeader>

        <!-- Plugin Slot: Header -->
        <PluginSlot slot="header" :components="pluginComponents?.header" />

        <ApprovalPanel
            class="mt-6"
            type="purchase_order"
            :id="purchaseOrder.id"
            :status="purchaseOrder.approval_status"
            :needs-approval="purchaseOrder.status === 'draft' && !!approval.needs_approval"
            :requester="purchaseOrder.approval_requester?.name || null"
            :approver="purchaseOrder.approver?.name || null"
            :approved-at="purchaseOrder.approved_at"
            :notes="purchaseOrder.approval_notes"
            :can-decide="!!approval.can_decide"
            :can-submit="!!approval.can_submit"
            :submit-url="route('purchase-orders.submit-approval', purchaseOrder.id)"
        />

        <div class="mt-6 grid grid-cols-1 gap-4 xl:grid-cols-3">
            <!-- Left Column: Order Details & Items -->
            <div class="space-y-4 xl:col-span-2">
                <!-- Order Details -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('purchaseOrders.show.orderDetails') }}</h3></div>
                    <div class="p-5">
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-6 sm:grid-cols-2">
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('purchaseOrders.supplier') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">
                                    <span v-if="purchaseOrder.supplier && !canVisit('suppliers.show')">{{ purchaseOrder.supplier.name }}</span>
                                    <Link v-else-if="purchaseOrder.supplier" :href="route('suppliers.show', purchaseOrder.supplier.id)" class="text-brand hover:underline">
                                        {{ purchaseOrder.supplier.name }}
                                    </Link>
                                    <span v-else>-</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('purchaseOrders.show.createdBy') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ purchaseOrder.creator?.name || '-' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('purchaseOrders.orderDate') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ formatDay(purchaseOrder.order_date) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('purchaseOrders.show.expectedDelivery') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ formatDay(purchaseOrder.expected_date) }}</dd>
                            </div>
                            <div v-if="purchaseOrder.received_date">
                                <dt class="text-xs text-text-tertiary">{{ t('purchaseOrders.show.receivedDate') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ formatDay(purchaseOrder.received_date) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('common.currency') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ purchaseOrder.currency }}</dd>
                            </div>
                        </dl>
                        <div v-if="purchaseOrder.notes" class="mt-6">
                            <dt class="text-xs text-text-tertiary">{{ t('common.notes') }}</dt>
                            <dd class="mt-1 whitespace-pre-wrap text-sm text-text-secondary">{{ purchaseOrder.notes }}</dd>
                        </div>
                    </div>
                </Card>

                <!-- Items -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('purchaseOrders.show.itemsCount', { count: purchaseOrder.items?.length || 0 }) }}</h3></div>
                    <div class="p-5">
                        <!-- Phones: one card per line, so cost and total stay in view. -->
                        <ul class="space-y-3 sm:hidden">
                            <li
                                v-for="item in purchaseOrder.items"
                                :key="item.id"
                                class="rounded-lg border border-border-subtle bg-surface-canvas p-4"
                            >
                                <p class="text-sm font-medium text-text-primary">
                                    <span v-if="item.product && !canVisit('products.show')">{{ item.product_name }}</span>
                                    <Link v-else-if="item.product" :href="route('products.show', item.product.id)" class="text-brand hover:underline">{{ item.product_name }}</Link>
                                    <span v-else>{{ item.product_name }}</span>
                                </p>
                                <p v-if="item.receiving_location" class="text-xs text-text-secondary">{{ t('variantReplenishment.receiveAt', { location: item.receiving_location.name, warehouse: item.receiving_location.warehouse?.name }) }}</p>
                                <p v-if="item.variant" class="text-xs text-text-secondary">{{ t('orders.create.variant') }}: {{ item.variant.title }}</p>
                                <p class="text-xs text-text-tertiary">SKU: {{ item.sku || '-' }}</p>
                                <p v-if="item.supplier_sku" class="text-xs text-text-tertiary">{{ t('purchaseOrders.show.supplierSkuLine', { sku: item.supplier_sku }) }}</p>
                                <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                                    <div>
                                        <dt class="text-xs text-text-tertiary">{{ t('purchaseOrders.show.ordered') }}</dt>
                                        <dd class="tabular-nums text-text-primary">{{ item.quantity_ordered }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs text-text-tertiary">{{ t('purchaseOrders.show.received') }}</dt>
                                        <dd
                                            class="tabular-nums"
                                            :class="item.quantity_received >= item.quantity_ordered ? 'text-status-success' : item.quantity_received > 0 ? 'text-status-warning' : 'text-text-tertiary'"
                                        >{{ item.quantity_received }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs text-text-tertiary">{{ t('purchaseOrders.create.unitCost') }}</dt>
                                        <dd class="tabular-nums text-text-secondary">{{ formatCurrency(item.unit_cost) }}</dd>
                                        <dd v-if="foreignCurrency && rate" class="text-xs tabular-nums text-text-tertiary">{{ convertLine(item.unit_cost) }}</dd>
                                    </div>
                                    <template v-if="showLineTax">
                                        <div>
                                            <dt class="text-xs text-text-tertiary">{{ t('tax.net') }}</dt>
                                            <dd class="tabular-nums text-text-secondary">{{ formatCurrency(item.subtotal) }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs text-text-tertiary">{{ t('tax.lineTax') }}<template v-if="item.tax_rate !== null"> ({{ formatTaxRate(item.tax_rate) }})</template></dt>
                                            <dd class="tabular-nums text-text-secondary">{{ formatCurrency(item.tax) }}</dd>
                                        </div>
                                    </template>
                                    <div>
                                        <dt class="text-xs text-text-tertiary">{{ showLineTax ? t('tax.gross') : t('common.total') }}</dt>
                                        <dd class="font-medium tabular-nums text-text-primary">{{ formatCurrency(item.total) }}</dd>
                                        <dd v-if="foreignCurrency && rate" class="text-xs tabular-nums text-text-tertiary">{{ convertLine(item.total) }}</dd>
                                    </div>
                                </dl>
                            </li>
                        </ul>
                        <dl class="mt-4 space-y-2 border-t border-border-subtle pt-3 text-sm sm:hidden">
                            <div class="flex justify-between">
                                <dt class="text-text-secondary">{{ t('common.subtotal') }}</dt>
                                <dd class="font-medium tabular-nums text-text-primary">{{ formatCurrency(purchaseOrder.subtotal) }}</dd>
                            </div>
                            <template v-if="hasLineTaxRates">
                                <div v-for="entry in taxBreakdown" :key="entry.rate ?? 'other'" class="flex justify-between gap-3">
                                    <dt class="text-text-secondary">{{ taxLabel(entry) }}</dt>
                                    <dd class="tabular-nums text-text-primary">{{ formatCurrency(entry.tax) }}</dd>
                                </div>
                            </template>
                            <div v-else-if="purchaseOrder.tax > 0" class="flex justify-between">
                                <dt class="text-text-secondary">{{ t('common.tax') }}</dt>
                                <dd class="tabular-nums text-text-primary">{{ formatCurrency(purchaseOrder.tax) }}</dd>
                            </div>
                            <div v-if="purchaseOrder.shipping > 0" class="flex justify-between">
                                <dt class="text-text-secondary">{{ t('common.shipping') }}</dt>
                                <dd class="tabular-nums text-text-primary">{{ formatCurrency(purchaseOrder.shipping) }}</dd>
                            </div>
                            <div class="flex justify-between border-t border-border-subtle pt-2">
                                <dt class="font-bold text-text-primary">{{ t('common.total') }}</dt>
                                <dd class="font-bold tabular-nums text-brand">{{ formatCurrency(purchaseOrder.total) }}</dd>
                            </div>
                        </dl>

                        <TableViewport class="hidden w-full overflow-x-auto rounded-lg border border-border-subtle sm:block">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-b border-border-subtle">
                                        <th :class="thClass">{{ t('common.product') }}</th>
                                        <th :class="thClass">SKU</th>
                                        <th :class="thClass">{{ t('purchaseOrders.show.ordered') }}</th>
                                        <th :class="thClass">{{ t('purchaseOrders.show.received') }}</th>
                                        <th :class="thClass">{{ t('purchaseOrders.create.unitCost') }}</th>
                                        <th v-if="showLineTax" :class="thClass">{{ t('tax.net') }}</th>
                                        <th v-if="showLineTax" :class="thClass">{{ t('tax.lineTax') }}</th>
                                        <th :class="thClass">{{ showLineTax ? t('tax.gross') : t('common.total') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="item in purchaseOrder.items" :key="item.id" class="border-b border-border-subtle transition-colors last:border-b-0 hover:bg-surface-overlay">
                                        <td class="cell-wrap min-w-[12rem] px-4 py-3 text-sm text-text-primary">
                                            <span v-if="item.product && !canVisit('products.show')">{{ item.product_name }}</span>
                                            <Link v-else-if="item.product" :href="route('products.show', item.product.id)" class="text-brand hover:underline">
                                                {{ item.product_name }}
                                            </Link>
                                            <span v-else>{{ item.product_name }}</span>
                                            <span v-if="item.variant" class="block text-xs text-text-secondary">{{ t('orders.create.variant') }}: {{ item.variant.title }}</span>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3 text-sm text-text-tertiary">
                                            {{ item.sku || '-' }}
                                            <span v-if="item.receiving_location" class="block text-xs text-text-secondary">{{ t('variantReplenishment.receiveAt', { location: item.receiving_location.name, warehouse: item.receiving_location.warehouse?.name }) }}</span>
                                            <span v-if="item.supplier_sku" class="block text-xs text-text-tertiary">
                                                {{ t('purchaseOrders.show.supplierSkuLine', { sku: item.supplier_sku }) }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-sm tabular-nums text-text-primary">
                                            {{ item.quantity_ordered }}
                                        </td>
                                        <td class="px-4 py-3 text-sm tabular-nums">
                                            <span :class="[
                                                item.quantity_received >= item.quantity_ordered
                                                    ? 'text-status-success'
                                                    : item.quantity_received > 0
                                                        ? 'text-status-warning'
                                                        : 'text-text-tertiary'
                                            ]">
                                                {{ item.quantity_received }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-sm tabular-nums text-text-tertiary">
                                            {{ formatCurrency(item.unit_cost) }}
                                            <span v-if="foreignCurrency && rate" class="block text-xs">{{ convertLine(item.unit_cost) }}</span>
                                        </td>
                                        <td v-if="showLineTax" class="px-4 py-3 text-sm tabular-nums text-text-secondary">
                                            {{ formatCurrency(item.subtotal) }}
                                        </td>
                                        <td v-if="showLineTax" class="px-4 py-3 text-sm tabular-nums text-text-secondary">
                                            {{ formatCurrency(item.tax) }}
                                            <span v-if="item.tax_rate !== null" class="block text-xs text-text-tertiary">{{ formatTaxRate(item.tax_rate) }}</span>
                                        </td>
                                        <td class="px-4 py-3 text-sm font-medium tabular-nums text-text-primary">
                                            {{ formatCurrency(item.total) }}
                                            <span v-if="foreignCurrency && rate" class="block text-xs font-normal text-text-tertiary">{{ convertLine(item.total) }}</span>
                                        </td>
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr class="border-t border-border-subtle">
                                        <td :colspan="footSpan" class="px-4 py-3 text-end text-sm font-medium text-text-secondary">{{ t('common.subtotal') }}:</td>
                                        <td class="px-4 py-3 text-sm font-medium tabular-nums text-text-primary">{{ formatCurrency(purchaseOrder.subtotal) }}</td>
                                    </tr>
                                    <template v-if="hasLineTaxRates">
                                        <tr v-for="entry in taxBreakdown" :key="entry.rate ?? 'other'">
                                            <td :colspan="footSpan" class="px-4 py-3 text-end text-sm font-medium text-text-secondary">{{ taxLabel(entry) }}:</td>
                                            <td class="px-4 py-3 text-sm tabular-nums text-text-primary">{{ formatCurrency(entry.tax) }}</td>
                                        </tr>
                                    </template>
                                    <tr v-else-if="purchaseOrder.tax > 0">
                                        <td :colspan="footSpan" class="px-4 py-3 text-end text-sm font-medium text-text-secondary">{{ t('common.tax') }}:</td>
                                        <td class="px-4 py-3 text-sm tabular-nums text-text-primary">{{ formatCurrency(purchaseOrder.tax) }}</td>
                                    </tr>
                                    <tr v-if="purchaseOrder.shipping > 0">
                                        <td :colspan="footSpan" class="px-4 py-3 text-end text-sm font-medium text-text-secondary">{{ t('common.shipping') }}:</td>
                                        <td class="px-4 py-3 text-sm tabular-nums text-text-primary">{{ formatCurrency(purchaseOrder.shipping) }}</td>
                                    </tr>
                                    <tr class="border-t border-border-subtle">
                                        <td :colspan="footSpan" class="px-4 py-3 text-end text-sm font-bold text-text-primary">{{ t('common.total') }}:</td>
                                        <td class="px-4 py-3 text-sm font-bold tabular-nums text-brand">{{ formatCurrency(purchaseOrder.total) }}</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </TableViewport>
                    </div>
                </Card>
            </div>

            <!-- Right Column: Status & Actions -->
            <div class="space-y-4">
                <!-- Plugin Slot: Sidebar -->
                <PluginSlot slot="sidebar" :components="pluginComponents?.sidebar" />

                <!-- Status -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('common.status') }}</h3></div>
                    <div class="p-5">
                        <Badge :variant="statusVariant(purchaseOrder.status)" size="md" dot>
                            {{ statusLabels[purchaseOrder.status] || purchaseOrder.status }}
                        </Badge>
                        <p v-if="sentSummary" class="mt-3 text-xs text-text-secondary">{{ sentSummary }}</p>
                    </div>
                </Card>

                <!-- Order Summary -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('orders.show.orderSummary') }}</h3></div>
                    <div class="p-5">
                        <dl class="space-y-3">
                            <div class="flex justify-between text-sm">
                                <dt class="text-text-secondary">{{ t('common.subtotal') }}</dt>
                                <dd class="font-medium tabular-nums text-text-primary">{{ formatCurrency(purchaseOrder.subtotal) }}</dd>
                            </div>
                            <template v-if="hasLineTaxRates">
                                <div v-for="entry in taxBreakdown" :key="entry.rate ?? 'other'" class="flex justify-between gap-3 text-sm">
                                    <dt class="text-text-secondary">{{ taxLabel(entry) }}</dt>
                                    <dd class="font-medium tabular-nums text-text-primary">{{ formatCurrency(entry.tax) }}</dd>
                                </div>
                            </template>
                            <div v-else-if="purchaseOrder.tax > 0" class="flex justify-between text-sm">
                                <dt class="text-text-secondary">{{ t('common.tax') }}</dt>
                                <dd class="font-medium tabular-nums text-text-primary">{{ formatCurrency(purchaseOrder.tax) }}</dd>
                            </div>
                            <div v-if="purchaseOrder.shipping > 0" class="flex justify-between text-sm">
                                <dt class="text-text-secondary">{{ t('common.shipping') }}</dt>
                                <dd class="font-medium tabular-nums text-text-primary">{{ formatCurrency(purchaseOrder.shipping) }}</dd>
                            </div>
                            <div class="border-t border-border-subtle pt-3 flex items-center justify-between">

                                    <dt class="text-sm font-semibold text-text-primary">{{ t('common.total') }}</dt>
                                    <dd class="text-xl font-bold tabular-nums text-brand">{{ formatCurrency(purchaseOrder.total) }}</dd>

                            </div>
                            <div v-if="foreignCurrency && exchangeRate.converted.total !== null" class="flex justify-between text-sm">
                                <dt class="text-text-secondary">{{ t('exchangeRates.po.totalIn', { currency: exchangeRate.organization_currency }) }}</dt>
                                <dd class="font-semibold tabular-nums text-text-primary">{{ formatConverted(exchangeRate.converted.total) }}</dd>
                            </div>
                        </dl>
                    </div>
                </Card>

                <!-- Exchange rate -->
                <Card v-if="foreignCurrency" :padded="false" data-testid="po-exchange-rate-summary">
                    <div class="flex items-center justify-between gap-2 px-5 pt-5">
                        <h3 class="text-sm font-semibold text-text-primary">{{ t('exchangeRates.po.title') }}</h3>
                        <Badge v-if="exchangeRate.locked" variant="neutral" size="sm">{{ t('exchangeRates.show.locked') }}</Badge>
                        <Badge v-else-if="exchangeRate.rate" variant="info" size="sm">{{ t('exchangeRates.show.draftRate') }}</Badge>
                    </div>
                    <div class="p-5 text-sm">
                        <template v-if="exchangeRate.rate">
                            <p class="tabular-nums font-medium text-text-primary">1 {{ exchangeRate.from }} = {{ exchangeRate.rate }} {{ exchangeRate.to }}</p>
                            <p class="mt-1 text-xs text-text-secondary">
                                {{ rateSourceText }}<template v-if="exchangeRate.effective_date"> &middot; {{ formatDay(exchangeRate.effective_date) }}</template>
                            </p>
                            <p v-if="!exchangeRate.provider_available" class="mt-1 text-xs text-text-tertiary">{{ t('exchangeRates.show.providerGone') }}</p>
                            <p class="mt-1 text-xs text-text-tertiary">
                                {{ exchangeRate.locked ? t('exchangeRates.show.lockedHelp', { date: formatDate(exchangeRate.locked_at) }) : t('exchangeRates.show.draftHelp') }}
                            </p>
                            <dl class="mt-4 space-y-2 border-t border-border-subtle pt-3">
                                <div class="flex justify-between">
                                    <dt class="text-text-secondary">{{ t('common.subtotal') }}</dt>
                                    <dd class="tabular-nums text-text-primary">{{ formatConverted(exchangeRate.converted.subtotal) }}</dd>
                                </div>
                                <template v-if="hasLineTaxRates">
                                    <div v-for="entry in taxBreakdown" :key="entry.rate ?? 'other'" class="flex justify-between gap-3">
                                        <dt class="text-text-secondary">{{ entry.rate !== null ? t('tax.byRate', { rate: formatTaxRate(entry.rate), amount: formatConverted(entry.converted_taxable) }) : t('tax.otherTax') }}</dt>
                                        <dd class="tabular-nums text-text-primary">{{ formatConverted(entry.converted_tax) }}</dd>
                                    </div>
                                </template>
                                <div v-else-if="Number(exchangeRate.converted.tax) > 0" class="flex justify-between">
                                    <dt class="text-text-secondary">{{ t('common.tax') }}</dt>
                                    <dd class="tabular-nums text-text-primary">{{ formatConverted(exchangeRate.converted.tax) }}</dd>
                                </div>
                                <div v-if="Number(exchangeRate.converted.shipping) > 0" class="flex justify-between">
                                    <dt class="text-text-secondary">{{ t('common.shipping') }}</dt>
                                    <dd class="tabular-nums text-text-primary">{{ formatConverted(exchangeRate.converted.shipping) }}</dd>
                                </div>
                                <div class="flex justify-between">
                                    <dt class="font-semibold text-text-primary">{{ t('common.total') }}</dt>
                                    <dd class="font-semibold tabular-nums text-text-primary">{{ formatConverted(exchangeRate.converted.total) }}</dd>
                                </div>
                            </dl>
                        </template>
                        <template v-else>
                            <p class="text-status-warning">{{ t('exchangeRates.show.notRecorded', { from: purchaseOrder.currency, to: exchangeRate.organization_currency }) }}</p>
                            <form v-if="canRecordExchangeRate" class="mt-3 space-y-2" @submit.prevent="recordRate">
                                <label for="record_exchange_rate" class="block text-xs text-text-secondary">{{ t('exchangeRates.po.manualLabel', { from: purchaseOrder.currency, to: exchangeRate.organization_currency }) }}</label>
                                <input id="record_exchange_rate" v-model="recordForm.exchange_rate" type="number" step="any" min="0" inputmode="decimal" class="h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary ds-focus-ring" />
                                <p v-if="recordForm.errors.exchange_rate" class="text-xs text-status-danger">{{ recordForm.errors.exchange_rate }}</p>
                                <p class="text-xs text-text-tertiary">{{ t('exchangeRates.show.recordHelp') }}</p>
                                <Button type="submit" variant="secondary" size="sm" :loading="recordForm.processing" :disabled="recordForm.processing || !recordForm.exchange_rate">
                                    {{ t('exchangeRates.show.record') }}
                                </Button>
                            </form>
                        </template>
                    </div>
                </Card>

                <!-- Actions -->
                <Card
                    v-if="purchaseOrder.status === 'draft' || purchaseOrder.status === 'sent' || purchaseOrder.status === 'partial'"
                    :padded="false"
                >
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('common.actions') }}</h3></div>
                    <div class="space-y-3 p-5">
                        <Button
                            v-if="canSend"
                            :variant="isResend ? 'secondary' : 'default'"
                            class="w-full"
                            @click="showSendModal = true"
                        >
                            <Send :size="16" />
                            {{ isResend ? t('documentEmail.resendPo') : t('documentEmail.sendPo') }}
                        </Button>
                        <template v-if="canMarkSent">
                            <Button
                                variant="secondary"
                                class="w-full"
                                :disabled="markingSent"
                                @click="markSent"
                            >
                                <CircleCheck :size="16" />
                                {{ t('purchaseOrders.show.markSent') }}
                            </Button>
                            <p class="text-xs text-text-tertiary">
                                {{ t('purchaseOrders.show.markSentHint') }}
                            </p>
                        </template>
                        <p v-if="awaitingApproval" class="text-xs text-text-tertiary">
                            {{ t('approvals.poSendBlocked') }}
                        </p>
                        <Button
                            v-if="(purchaseOrder.status === 'sent' || purchaseOrder.status === 'partial') && canVisit('purchase-orders.receive')"
                            variant="default"
                            class="w-full"
                            as="Link"
                            :href="route('purchase-orders.receive', purchaseOrder.id)"
                        >
                            <PackageCheck :size="16" />
                            {{ t('purchaseOrders.show.receiveItems') }}
                        </Button>
                        <Button
                            v-if="(purchaseOrder.status === 'draft' && !lockedForApproval) && canVisit('purchase-orders.edit')"
                            variant="secondary"
                            class="w-full"
                            as="Link"
                            :href="route('purchase-orders.edit', purchaseOrder.id)"
                        >
                            <Pencil :size="16" />
                            {{ t('purchaseOrders.show.editPo') }}
                        </Button>
                        <Button
                            v-if="(purchaseOrder.status === 'draft' || purchaseOrder.status === 'sent') && hasPermission('edit_purchase_orders')"
                            variant="secondary"
                            class="w-full"
                            @click="cancelPO"
                        >
                            <Ban :size="16" />
                            {{ t('purchaseOrders.show.cancelOrder') }}
                        </Button>
                    </div>
                </Card>

                <!-- Danger Zone -->
                <Card v-if="purchaseOrder.status === 'draft' && hasPermission('delete_purchase_orders')" :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('orders.show.dangerZone') }}</h3></div>
                    <div class="p-5">
                        <Button variant="danger" class="w-full" @click="deletePO">
                            <Trash2 :size="16" />
                            {{ t('purchaseOrders.show.deleteOrder') }}
                        </Button>
                        <p class="mt-2 text-xs text-text-tertiary">
                            {{ t('purchaseOrders.show.cannotUndo') }}
                        </p>
                    </div>
                </Card>
            </div>
        </div>

        <!-- Plugin Slot: Footer -->
        <PluginSlot slot="footer" :components="pluginComponents?.footer" />

        <SendDocumentModal
            :show="showSendModal"
            :title="t('documentEmail.sendPoTitle')"
            :description="t('documentEmail.sendPoDescription', { number: purchaseOrder.po_number })"
            :action="route('purchase-orders.send', purchaseOrder.id)"
            :default-to="purchaseOrder.supplier?.email || ''"
            :attachment-name="`${purchaseOrder.po_number}.pdf`"
            :submit-label="isResend ? t('documentEmail.resendPo') : t('documentEmail.sendPo')"
            @close="showSendModal = false"
        />
    </AppLayout>
</template>
