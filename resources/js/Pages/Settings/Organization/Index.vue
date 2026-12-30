<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import SectionTabs from '@/Components/ui/SectionTabs.vue';
import SectionPanel from '@/Components/ui/SectionPanel.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { ExternalLink, Users } from '@lucide/vue';

import { useI18n } from 'vue-i18n';
import { usePermissions } from '@/composables/usePermissions';

const { canVisit } = usePermissions();
const props = defineProps({
    organization: Object,
    user: Object,
    approvalSettings: { type: Object, default: () => ({}) },
    backorderSettings: { type: Object, default: () => ({}) },
    scanningSettings: { type: Object, default: () => ({}) },
    canManageOrganization: { type: Boolean, default: false },
    can: { type: Object, default: () => ({ manageOrganization: false, viewUsers: false }) },
    portal: { type: Object, default: () => ({ enabled: false, login_url: null }) },
    currencies: { type: Array, default: () => [] },
    timezones: { type: Array, default: () => [] },
});


const { t } = useI18n();
const activeTab = ref('general');
const logoInput = ref(null);
const logoForm = useForm({ logo: null });
const uploadLogo = () => logoForm.post(route('settings.organization.logo.store'), {
    preserveScroll: true,
    onSuccess: () => {
        logoForm.reset();
        if (logoInput.value) logoInput.value.value = '';
    },
});
const removeLogo = () => logoForm.delete(route('settings.organization.logo.destroy'), { preserveScroll: true });

// General settings form
const generalForm = useForm({
    name: props.organization.name || '',
    email: props.organization.email || '',
    phone: props.organization.phone || '',
    address: props.organization.address || '',
    city: props.organization.city || '',
    state: props.organization.state || '',
    zip: props.organization.zip || '',
    country: props.organization.country || '',
});

const submitGeneral = () => {
    generalForm.patch(route('settings.organization.update.general'), {
        preserveScroll: true,
    });
};

// Regional settings form
const regionalForm = useForm({
    currency: props.organization.currency || 'USD',
    timezone: props.organization.timezone || 'UTC',
    date_format: props.organization.date_format || 'Y-m-d',
    time_format: props.organization.time_format || 'H:i',
});

const submitRegional = () => {
    regionalForm.patch(route('settings.organization.update.regional'), {
        preserveScroll: true,
    });
};

// Server-provided capability flags (never infer from user.is_admin, which is
// an accessor the serialized user does not carry).
const canManage = computed(() => !!(props.can?.manageOrganization ?? props.canManageOrganization));
const canViewUsers = computed(() => !!props.can?.viewUsers);

// Customer portal on/off
const portalSaving = ref(false);
const setPortalEnabled = (enabled) => {
    router.patch(route('settings.organization.update.portal'), { portal_enabled: enabled }, {
        preserveScroll: true,
        onStart: () => { portalSaving.value = true; },
        onFinish: () => { portalSaving.value = false; },
    });
};

// Approval workflows. All off by default; a blank threshold means every
// request of that kind needs approval once the workflow is on.
const approvalsForm = useForm({
    purchase_orders_enabled: !!props.approvalSettings.purchase_orders_enabled,
    purchase_orders_threshold: props.approvalSettings.purchase_orders_threshold ?? '',
    stock_adjustments_enabled: !!props.approvalSettings.stock_adjustments_enabled,
    stock_adjustments_quantity_threshold: props.approvalSettings.stock_adjustments_quantity_threshold ?? '',
    stock_adjustments_value_threshold: props.approvalSettings.stock_adjustments_value_threshold ?? '',
    stock_transfers_enabled: !!props.approvalSettings.stock_transfers_enabled,
    stock_transfers_mode: props.approvalSettings.stock_transfers_mode === 'review_after' ? 'review_after' : 'before',
    admins_can_self_approve: props.approvalSettings.admins_can_self_approve ?? true,
    orders_enabled: !!props.approvalSettings.orders_enabled,
});

const submitApprovals = () => {
    approvalsForm
        .transform((data) => ({
            ...data,
            purchase_orders_threshold: data.purchase_orders_threshold === '' ? null : data.purchase_orders_threshold,
            stock_adjustments_quantity_threshold: data.stock_adjustments_quantity_threshold === '' ? null : data.stock_adjustments_quantity_threshold,
            stock_adjustments_value_threshold: data.stock_adjustments_value_threshold === '' ? null : data.stock_adjustments_value_threshold,
        }))
        .patch(route('settings.organization.update.approvals'), { preserveScroll: true });
};

// Backorders. Master switch off by default; default_allow seeds a new
// product's "allow backorder" toggle.
const backordersForm = useForm({
    enabled: !!props.backorderSettings.enabled,
    default_allow: !!props.backorderSettings.default_allow,
});

const submitBackorders = () => {
    backordersForm.patch(route('settings.organization.update.backorders'), { preserveScroll: true });
};

// Scan station. verify_serial_substitution: Verify may record a free serial
// it scanned on the order line ("Record scanned serials" on Done).
const scanningForm = useForm({
    verify_serial_substitution: props.scanningSettings.verify_serial_substitution !== false,
});

const submitScanning = () => {
    scanningForm.patch(route('settings.organization.update.scanning'), { preserveScroll: true });
};

const toggleRow = 'flex items-start gap-3 min-h-11 py-2';
const toggleBox = 'mt-0.5 h-5 w-5 shrink-0 rounded border-border-strong text-brand ds-focus-ring disabled:opacity-60';

const fieldLabel = 'mb-1 block text-sm font-medium text-text-secondary';
const fieldInput = 'h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary placeholder:text-text-tertiary ds-focus-ring disabled:cursor-not-allowed disabled:opacity-60';
const fieldArea = 'w-full rounded-md border border-border-subtle bg-surface-canvas px-3 py-2 text-sm text-text-primary placeholder:text-text-tertiary ds-focus-ring';
const fieldError = 'mt-1 text-xs text-status-danger';

const tabs = computed(() => [
    { key: 'general', label: t('settings.organization.generalInfo') },
    { key: 'regional', label: t('settings.organization.regionalSettings') },
    { key: 'approvals', label: t('approvals.settings.tab') },
    { key: 'backorders', label: t('backorders.settings.tab') },
    { key: 'scanning', label: t('scanStation.settings.tab') },
    ...(canViewUsers.value ? [{ key: 'users', label: t('settings.organization.userManagement') }] : []),
    { key: 'portal', label: t('portal.settings.tab') },
]);
</script>

<template>
    <Head :title="t('settings.organization.title')" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <Link data-crumb-root :href="route('settings.account.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.sections.workspace') }}</Link>
                <span class="text-text-tertiary">/</span>
                <Link :href="route('settings.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.settings') }}</Link>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ t('settings.organization.title') }}</span>
            </div>
        </template>

        <PageHeader :title="t('settings.organization.title')" :description="t('settings.organization.description')" />

        <SectionTabs v-model="activeTab" :tabs="tabs" :label="t('settings.organization.title')" class="mt-6">
        <!-- General Information Tab -->
        <SectionPanel tab="general" class="mt-6">
            <Card class="mb-4">
                <form @submit.prevent="uploadLogo" class="space-y-3">
                    <label for="organization-logo" :class="fieldLabel">{{ t('settings.organization.logoTitle') }}</label>
                    <img v-if="organization.logo_url" :src="organization.logo_url" :alt="organization.name" class="h-16 w-16 object-contain" />
                    <p class="text-sm text-text-secondary">{{ t('settings.organization.logoHint') }}</p>
                    <template v-if="canManage">
                        <input id="organization-logo" ref="logoInput" type="file" accept="image/png,image/jpeg,image/webp" :disabled="logoForm.processing" class="block w-full text-sm text-text-secondary ds-focus-ring" @change="logoForm.logo = $event.target.files[0] || null" />
                        <p v-if="logoForm.errors.logo" :class="fieldError">{{ logoForm.errors.logo }}</p>
                        <div class="flex gap-2">
                            <Button type="submit" :disabled="!logoForm.logo || logoForm.processing" :loading="logoForm.processing">{{ t('common.save') }}</Button>
                            <Button v-if="organization.logo_url" type="button" variant="secondary" :disabled="logoForm.processing" @click="removeLogo">{{ t('settings.organization.logoRemove') }}</Button>
                        </div>
                    </template>
                </form>
            </Card>
            <Card :padded="false">
                <form @submit.prevent="submitGeneral">
                    <div class="px-5 pt-5">
                        <h3 class="text-sm font-semibold text-text-primary">{{ t('settings.organization.orgInfo') }}</h3>
                    </div>
                    <div class="p-5">
                        <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div>
                                <label for="name" :class="fieldLabel">{{ t('settings.organization.orgName') }}</label>
                                <input
                                    id="name"
                                    v-model="generalForm.name"
                                    type="text"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                />
                                <p v-if="generalForm.errors.name" :class="fieldError">{{ generalForm.errors.name }}</p>
                            </div>
                            <div>
                                <label for="email" :class="fieldLabel">{{ t('common.email') }}</label>
                                <input
                                    id="email"
                                    v-model="generalForm.email"
                                    type="email"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                />
                                <p v-if="generalForm.errors.email" :class="fieldError">{{ generalForm.errors.email }}</p>
                            </div>
                            <div>
                                <label for="phone" :class="fieldLabel">{{ t('common.phone') }}</label>
                                <input
                                    id="phone"
                                    v-model="generalForm.phone"
                                    type="text"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                />
                                <p v-if="generalForm.errors.phone" :class="fieldError">{{ generalForm.errors.phone }}</p>
                            </div>
                            <div>
                                <label for="address" :class="fieldLabel">{{ t('common.address') }}</label>
                                <input
                                    id="address"
                                    v-model="generalForm.address"
                                    type="text"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                />
                                <p v-if="generalForm.errors.address" :class="fieldError">{{ generalForm.errors.address }}</p>
                            </div>
                            <div>
                                <label for="city" :class="fieldLabel">{{ t('common.city') }}</label>
                                <input
                                    id="city"
                                    v-model="generalForm.city"
                                    type="text"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                />
                                <p v-if="generalForm.errors.city" :class="fieldError">{{ generalForm.errors.city }}</p>
                            </div>
                            <div>
                                <label for="state" :class="fieldLabel">{{ t('common.stateProvince') }}</label>
                                <input
                                    id="state"
                                    v-model="generalForm.state"
                                    type="text"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                />
                                <p v-if="generalForm.errors.state" :class="fieldError">{{ generalForm.errors.state }}</p>
                            </div>
                            <div>
                                <label for="zip" :class="fieldLabel">{{ t('common.zipPostalCode') }}</label>
                                <input
                                    id="zip"
                                    v-model="generalForm.zip"
                                    type="text"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                />
                                <p v-if="generalForm.errors.zip" :class="fieldError">{{ generalForm.errors.zip }}</p>
                            </div>
                            <div>
                                <label for="country" :class="fieldLabel">{{ t('common.country') }}</label>
                                <input
                                    id="country"
                                    v-model="generalForm.country"
                                    type="text"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                />
                                <p v-if="generalForm.errors.country" :class="fieldError">{{ generalForm.errors.country }}</p>
                            </div>
                        </div>

                        <div v-if="canManage" class="mt-6 flex justify-end">
                            <Button type="submit" variant="default" :loading="generalForm.processing" :disabled="generalForm.processing">
                                {{ t('common.saveChanges') }}
                            </Button>
                        </div>
                    </div>
                </form>
            </Card>
        </SectionPanel>

        <!-- Regional Settings Tab -->
        <SectionPanel tab="regional" class="mt-6">
            <Card :padded="false">
                <form @submit.prevent="submitRegional">
                    <div class="px-5 pt-5">
                        <h3 class="text-sm font-semibold text-text-primary">{{ t('settings.organization.regionalSettings') }}</h3>
                    </div>
                    <div class="p-5">
                        <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div>
                                <label for="currency" :class="fieldLabel">{{ t('common.currency') }}</label>
                                <select
                                    id="currency"
                                    v-model="regionalForm.currency"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                >
                                    <option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }} - {{ currency.name }}</option>
                                </select>
                                <p v-if="regionalForm.errors.currency" :class="fieldError">{{ regionalForm.errors.currency }}</p>
                            </div>
                            <div>
                                <label for="timezone" :class="fieldLabel">{{ t('settings.organization.timezone') }}</label>
                                <select
                                    id="timezone"
                                    v-model="regionalForm.timezone"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                >
                                    <option v-for="zone in timezones" :key="zone" :value="zone">{{ zone }}</option>
                                </select>
                                <p v-if="regionalForm.errors.timezone" :class="fieldError">{{ regionalForm.errors.timezone }}</p>
                            </div>
                            <div>
                                <label for="date_format" :class="fieldLabel">{{ t('settings.organization.dateFormat') }}</label>
                                <input
                                    id="date_format"
                                    v-model="regionalForm.date_format"
                                    type="text"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                    placeholder="Y-m-d"
                                />
                                <p v-if="regionalForm.errors.date_format" :class="fieldError">{{ regionalForm.errors.date_format }}</p>
                            </div>
                            <div>
                                <label for="time_format" :class="fieldLabel">{{ t('settings.organization.timeFormat') }}</label>
                                <input
                                    id="time_format"
                                    v-model="regionalForm.time_format"
                                    type="text"
                                    :class="fieldInput"
                                    :disabled="!canManage"
                                    placeholder="H:i"
                                />
                                <p v-if="regionalForm.errors.time_format" :class="fieldError">{{ regionalForm.errors.time_format }}</p>
                            </div>
                        </div>

                        <div v-if="canManage" class="mt-6 flex justify-end">
                            <Button type="submit" variant="default" :loading="regionalForm.processing" :disabled="regionalForm.processing">
                                {{ t('common.saveChanges') }}
                            </Button>
                        </div>
                    </div>
                </form>
            </Card>
        </SectionPanel>

        <!-- Approvals Tab -->
        <SectionPanel tab="approvals" class="mt-6">
            <Card :padded="false">
                <form @submit.prevent="submitApprovals">
                    <div class="px-5 pt-5">
                        <h3 class="text-sm font-semibold text-text-primary">{{ t('approvals.settings.title') }}</h3>
                        <p class="mt-1 text-sm text-text-secondary">{{ t('approvals.settings.description') }}</p>
                    </div>
                    <div class="space-y-6 p-5">
                        <!-- Purchase orders -->
                        <fieldset class="space-y-2">
                            <label :class="toggleRow">
                                <input v-model="approvalsForm.purchase_orders_enabled" type="checkbox" :class="toggleBox" :disabled="!canManage" />
                                <span>
                                    <span class="block text-sm font-medium text-text-primary">{{ t('approvals.settings.purchaseOrders') }}</span>
                                    <span class="block text-xs text-text-tertiary">{{ t('approvals.settings.purchaseOrdersHelp') }}</span>
                                </span>
                            </label>
                            <div v-if="approvalsForm.purchase_orders_enabled" class="ps-8 sm:max-w-xs">
                                <label for="po_threshold" :class="fieldLabel">{{ t('approvals.settings.poThreshold') }}</label>
                                <input id="po_threshold" v-model="approvalsForm.purchase_orders_threshold" type="number" min="0" step="0.01" inputmode="decimal" :class="fieldInput" :disabled="!canManage" :placeholder="t('approvals.settings.everyOne')" />
                                <p v-if="approvalsForm.errors.purchase_orders_threshold" :class="fieldError">{{ approvalsForm.errors.purchase_orders_threshold }}</p>
                            </div>
                        </fieldset>

                        <!-- Stock adjustments -->
                        <fieldset class="space-y-2">
                            <label :class="toggleRow">
                                <input v-model="approvalsForm.stock_adjustments_enabled" type="checkbox" :class="toggleBox" :disabled="!canManage" />
                                <span>
                                    <span class="block text-sm font-medium text-text-primary">{{ t('approvals.settings.stockAdjustments') }}</span>
                                    <span class="block text-xs text-text-tertiary">{{ t('approvals.settings.stockAdjustmentsHelp') }}</span>
                                </span>
                            </label>
                            <div v-if="approvalsForm.stock_adjustments_enabled" class="grid grid-cols-1 gap-4 ps-8 sm:grid-cols-2">
                                <div>
                                    <label for="adj_qty_threshold" :class="fieldLabel">{{ t('approvals.settings.quantityThreshold') }}</label>
                                    <input id="adj_qty_threshold" v-model="approvalsForm.stock_adjustments_quantity_threshold" type="number" min="0" step="1" inputmode="numeric" :class="fieldInput" :disabled="!canManage" :placeholder="t('approvals.settings.noLimit')" />
                                    <p v-if="approvalsForm.errors.stock_adjustments_quantity_threshold" :class="fieldError">{{ approvalsForm.errors.stock_adjustments_quantity_threshold }}</p>
                                </div>
                                <div>
                                    <label for="adj_value_threshold" :class="fieldLabel">{{ t('approvals.settings.valueThreshold') }}</label>
                                    <input id="adj_value_threshold" v-model="approvalsForm.stock_adjustments_value_threshold" type="number" min="0" step="0.01" inputmode="decimal" :class="fieldInput" :disabled="!canManage" :placeholder="t('approvals.settings.noLimit')" />
                                    <p v-if="approvalsForm.errors.stock_adjustments_value_threshold" :class="fieldError">{{ approvalsForm.errors.stock_adjustments_value_threshold }}</p>
                                </div>
                                <p class="text-xs text-text-tertiary sm:col-span-2">{{ t('approvals.settings.thresholdHelp') }}</p>
                            </div>
                        </fieldset>

                        <!-- Stock transfers -->
                        <fieldset class="space-y-2">
                            <label :class="toggleRow">
                                <input v-model="approvalsForm.stock_transfers_enabled" type="checkbox" :class="toggleBox" :disabled="!canManage" />
                                <span>
                                    <span class="block text-sm font-medium text-text-primary">{{ t('approvals.settings.stockTransfers') }}</span>
                                    <span class="block text-xs text-text-tertiary">{{ t('approvals.settings.stockTransfersHelp') }}</span>
                                </span>
                            </label>
                            <div v-if="approvalsForm.stock_transfers_enabled" class="space-y-2 ps-8" role="radiogroup" :aria-label="t('approvals.settings.stationMoves')" data-testid="stock-transfers-mode">
                                <p class="text-xs font-medium text-text-secondary">{{ t('approvals.settings.stationMoves') }}</p>
                                <label :class="toggleRow">
                                    <input v-model="approvalsForm.stock_transfers_mode" type="radio" name="stock_transfers_mode" value="before" class="mt-0.5 h-5 w-5 shrink-0 border-border-strong text-brand ds-focus-ring disabled:opacity-60" :disabled="!canManage" />
                                    <span>
                                        <span class="block text-sm font-medium text-text-primary">{{ t('approvals.settings.transfersBefore') }}</span>
                                        <span class="block text-xs text-text-tertiary">{{ t('approvals.settings.transfersBeforeHelp') }}</span>
                                    </span>
                                </label>
                                <label :class="toggleRow">
                                    <input v-model="approvalsForm.stock_transfers_mode" type="radio" name="stock_transfers_mode" value="review_after" class="mt-0.5 h-5 w-5 shrink-0 border-border-strong text-brand ds-focus-ring disabled:opacity-60" :disabled="!canManage" />
                                    <span>
                                        <span class="block text-sm font-medium text-text-primary">{{ t('approvals.settings.transfersReviewAfter') }}</span>
                                        <span class="block text-xs text-text-tertiary">{{ t('approvals.settings.transfersReviewAfterHelp') }}</span>
                                    </span>
                                </label>
                                <p v-if="approvalsForm.errors.stock_transfers_mode" :class="fieldError">{{ approvalsForm.errors.stock_transfers_mode }}</p>
                            </div>
                        </fieldset>

                        <!-- Sales orders -->
                        <label :class="toggleRow">
                            <input v-model="approvalsForm.orders_enabled" type="checkbox" :class="toggleBox" :disabled="!canManage" />
                            <span>
                                <span class="block text-sm font-medium text-text-primary">{{ t('approvals.settings.orders') }}</span>
                                <span class="block text-xs text-text-tertiary">{{ t('approvals.settings.ordersHelp') }}</span>
                            </span>
                        </label>

                        <!-- Self-approval -->
                        <label :class="[toggleRow, 'border-t border-border-subtle pt-4']">
                            <input v-model="approvalsForm.admins_can_self_approve" type="checkbox" :class="toggleBox" :disabled="!canManage" />
                            <span>
                                <span class="block text-sm font-medium text-text-primary">{{ t('approvals.settings.adminsSelfApprove') }}</span>
                                <span class="block text-xs text-text-tertiary">{{ t('approvals.settings.adminsSelfApproveHelp') }}</span>
                            </span>
                        </label>

                        <div v-if="canManage" class="flex justify-end">
                            <Button type="submit" variant="default" :loading="approvalsForm.processing" :disabled="approvalsForm.processing">
                                {{ t('common.saveChanges') }}
                            </Button>
                        </div>
                    </div>
                </form>
            </Card>
        </SectionPanel>

        <!-- Backorders Tab -->
        <SectionPanel tab="backorders" class="mt-6">
            <Card :padded="false">
                <form @submit.prevent="submitBackorders">
                    <div class="px-5 pt-5">
                        <h3 class="text-sm font-semibold text-text-primary">{{ t('backorders.settings.title') }}</h3>
                        <p class="mt-1 text-sm text-text-secondary">{{ t('backorders.settings.description') }}</p>
                    </div>
                    <div class="space-y-6 p-5">
                        <!-- Master switch -->
                        <label :class="toggleRow">
                            <input v-model="backordersForm.enabled" type="checkbox" :class="toggleBox" :disabled="!canManage" />
                            <span>
                                <span class="block text-sm font-medium text-text-primary">{{ t('backorders.settings.enabled') }}</span>
                                <span class="block text-xs text-text-tertiary">{{ t('backorders.settings.enabledHelp') }}</span>
                            </span>
                        </label>

                        <!-- Default for new products -->
                        <label :class="toggleRow">
                            <input v-model="backordersForm.default_allow" type="checkbox" :class="toggleBox" :disabled="!canManage || !backordersForm.enabled" />
                            <span>
                                <span class="block text-sm font-medium text-text-primary">{{ t('backorders.settings.defaultAllow') }}</span>
                                <span class="block text-xs text-text-tertiary">{{ t('backorders.settings.defaultAllowHelp') }}</span>
                            </span>
                        </label>

                        <div v-if="canManage" class="flex justify-end">
                            <Button type="submit" variant="default" :loading="backordersForm.processing" :disabled="backordersForm.processing">
                                {{ t('common.saveChanges') }}
                            </Button>
                        </div>
                    </div>
                </form>
            </Card>
        </SectionPanel>

        <!-- Scan station Tab -->
        <SectionPanel tab="scanning" class="mt-6">
            <Card :padded="false">
                <form @submit.prevent="submitScanning">
                    <div class="px-5 pt-5">
                        <h3 class="text-sm font-semibold text-text-primary">{{ t('scanStation.settings.title') }}</h3>
                        <p class="mt-1 text-sm text-text-secondary">{{ t('scanStation.settings.description') }}</p>
                    </div>
                    <div class="space-y-6 p-5">
                        <label :class="toggleRow">
                            <input v-model="scanningForm.verify_serial_substitution" type="checkbox" :class="toggleBox" :disabled="!canManage" data-testid="verify-serial-substitution" />
                            <span>
                                <span class="block text-sm font-medium text-text-primary">{{ t('scanStation.settings.verifySerialSubstitution') }}</span>
                                <span class="block text-xs text-text-tertiary">{{ t('scanStation.settings.verifySerialSubstitutionHelp') }}</span>
                            </span>
                        </label>

                        <div v-if="canManage" class="flex justify-end">
                            <Button type="submit" variant="default" :loading="scanningForm.processing" :disabled="scanningForm.processing">
                                {{ t('common.saveChanges') }}
                            </Button>
                        </div>
                    </div>
                </form>
            </Card>
        </SectionPanel>

        <!-- Customer Portal Tab -->
        <SectionPanel tab="portal" class="mt-6">
            <Card :padded="false">
                <div class="flex items-start justify-between gap-4 px-5 pt-5">
                    <div>
                        <h3 class="text-sm font-semibold text-text-primary">{{ t('portal.settings.title') }}</h3>
                        <p class="mt-0.5 text-sm text-text-secondary">{{ t('portal.settings.description') }}</p>
                    </div>
                    <Badge :variant="portal.enabled ? 'success' : 'neutral'" size="sm" dot>
                        {{ portal.enabled ? t('common.active') : t('common.inactive') }}
                    </Badge>
                </div>
                <div class="space-y-4 p-5">
                    <p class="text-sm text-text-primary">
                        {{ portal.enabled ? t('portal.settings.enabled') : t('portal.settings.disabled') }}
                    </p>
                    <div v-if="portal.login_url" class="rounded-md border border-border-subtle bg-surface-overlay px-3 py-2">
                        <p class="text-xs text-text-tertiary">{{ t('portal.settings.loginUrl') }}</p>
                        <a
                            v-if="portal.enabled"
                            :href="portal.login_url"
                            target="_blank"
                            rel="noopener"
                            class="mt-0.5 inline-flex items-center gap-1 break-all text-sm text-brand hover:underline"
                        >
                            {{ portal.login_url }}
                            <ExternalLink :size="12" class="shrink-0" />
                        </a>
                        <p v-else class="mt-0.5 break-all text-sm text-text-secondary">{{ portal.login_url }}</p>
                    </div>
                    <p class="text-xs text-text-tertiary">{{ t('portal.settings.hint') }}</p>

                    <div v-if="canManage" class="flex justify-end">
                        <Button
                            :variant="portal.enabled ? 'secondary' : 'default'"
                            :loading="portalSaving"
                            :disabled="portalSaving"
                            @click="setPortalEnabled(!portal.enabled)"
                        >
                            {{ portal.enabled ? t('portal.settings.turnOff') : t('portal.settings.turnOn') }}
                        </Button>
                    </div>
                </div>
            </Card>
        </SectionPanel>

        <!-- User Management Tab -->
        <SectionPanel tab="users" v-if="canViewUsers" class="mt-6">
            <Card>
                <div class="flex flex-col items-center gap-3 py-12 text-center">
                    <Users :size="40" class="text-text-tertiary" />
                    <h3 class="text-sm font-semibold text-text-primary">{{ t('settings.organization.userManagement') }}</h3>
                    <p class="text-sm text-text-secondary">
                        {{ t('settings.organization.userMgmtHint') }}
                    </p>
                    <Button v-if="canVisit('users.index')" variant="default" as="Link" :href="route('users.index')">
                        {{ t('settings.organization.goToUserMgmt') }}
                    </Button>
                </div>
            </Card>
        </SectionPanel>
        </SectionTabs>
    </AppLayout>
</template>
