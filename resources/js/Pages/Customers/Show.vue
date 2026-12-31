<script setup>
import TableViewport from '@/Components/ui/TableViewport.vue';
import { useCurrency } from '@/composables/useCurrency';

import PluginSlot from '@/Components/PluginSlot.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import StatTile from '@/Components/ui/StatTile.vue';
import InputError from '@/Components/InputError.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatMoney } from '@/lib/money';
import { displayDate } from '@/lib/dates';
import { Pencil, ArrowLeft, Trash2, ShoppingCart, Wallet, PackageOpen, UserPlus, Send, Ban, ExternalLink, LockOpen } from '@lucide/vue';
import { usePermissions } from '@/composables/usePermissions';

const { canVisit, hasPermission } = usePermissions();

const { organizationCurrency } = useCurrency();
const { t } = useI18n();

const props = defineProps({
    pluginComponents: Object,
    customer: Object,
    // The customer's orders, newest first; null when the viewer may not view orders.
    orders: { type: Array, default: null },
    contacts: { type: Array, default: () => [] },
    portal: { type: Object, default: () => ({ enabled: false, canManageContacts: false, login_url: null }) },
});

const canSeeOrders = computed(() => Array.isArray(props.orders));
const orders = computed(() => props.orders || []);

const totalSpend = computed(() =>
    orders.value.reduce((sum, o) => sum + parseFloat(o.total || 0), 0)
);

const formatCurrency = (value) => formatMoney(value, props.customer.currency);

const formatDate = (date) => displayDate(date);

const statusVariant = (status) =>
    ({
        pending: 'warning',
        processing: 'info',
        shipped: 'brand',
        delivered: 'success',
        completed: 'success',
        cancelled: 'danger',
    }[status] || 'neutral');

// Portal contacts: invite, resend, clear the sign-in limit, revoke.
const showInvite = ref(false);
const inviteForm = useForm({ name: '', email: '' });

const sendInvite = () => {
    inviteForm.post(route('customers.contacts.store', props.customer.id), {
        preserveScroll: true,
        onSuccess: () => {
            inviteForm.reset();
            showInvite.value = false;
        },
    });
};

const cancelInvite = () => {
    showInvite.value = false;
    inviteForm.reset();
    inviteForm.clearErrors();
};

const resendInvite = (contact) => {
    router.post(route('customers.contacts.resend', [props.customer.id, contact.id]), {}, { preserveScroll: true });
};

const unlockContact = (contact) => {
    router.post(route('customers.contacts.unlock', [props.customer.id, contact.id]), {}, { preserveScroll: true });
};

const revokeContact = (contact) => {
    if (confirm(t('portal.staff.confirmRevoke', { email: contact.email }))) {
        router.delete(route('customers.contacts.destroy', [props.customer.id, contact.id]), { preserveScroll: true });
    }
};

const contactVariant = (status) => ({ active: 'success', invited: 'warning', revoked: 'neutral' }[status] || 'neutral');

const contactStatusLabel = (status) => t(`portal.staff.statuses.${status}`);

const contactDetail = (contact) => {
    if (contact.status === 'invited') {
        return t('portal.staff.invited', { date: formatDate(contact.invited_at) });
    }
    return contact.last_login_at
        ? t('portal.staff.lastLogin', { date: formatDate(contact.last_login_at) })
        : t('portal.staff.neverSignedIn');
};

const deleteCustomer = () => {
    if (confirm(t('products.confirmDelete', { name: props.customer.name }))) {
        router.delete(route('customers.destroy', props.customer.id));
    }
};

const thClass = 'px-4 py-2.5 text-start text-xs font-medium tracking-tight text-text-secondary';
</script>

<template>
    <Head :title="customer.name" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <Link data-crumb-root :href="route('customers.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.sections.workspace') }}</Link>
                <span class="text-text-tertiary">/</span>
                <Link :href="route('customers.index')" class="text-text-tertiary hover:text-text-primary">{{ t('customers.title') }}</Link>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ customer.name }}</span>
            </div>
        </template>

        <PageHeader
            :title="customer.name"
            :description="customer.code ? t('customers.show.code', { code: customer.code }) : customer.company_name || null"
        >
            <template #actions>
                <PluginSlot slot="actions" :components="pluginComponents?.actions" />
                <Badge :variant="customer.is_active ? 'success' : 'neutral'" size="sm" dot>
                    {{ customer.is_active ? t('common.active') : t('common.inactive') }}
                </Badge>
                <Button v-if="canVisit('customers.edit')" variant="default" size="sm" as="Link" :href="route('customers.edit', customer.id)">
                    <Pencil :size="14" />
                    {{ t('common.edit') }}
                </Button>
                <Button variant="secondary" size="sm" as="Link" :href="route('customers.index')">
                    <ArrowLeft :size="14" />
                    {{ t('customers.create.backToCustomers') }}
                </Button>
            </template>
        </PageHeader>

        <!-- Plugin Slot: Header -->
        <PluginSlot slot="header" :components="pluginComponents?.header" />

        <!-- Key metrics -->
        <section v-if="canSeeOrders" class="mt-6 grid grid-cols-1 gap-3 sm:grid-cols-2">
            <StatTile
                :label="t('customers.show.recentOrders')"
                :value="orders.length"
                icon-tone="brand"
            >
                <template #icon><ShoppingCart :size="18" /></template>
            </StatTile>
            <StatTile
                :label="t('common.total')"
                :value="formatCurrency(totalSpend)"
                :hint="customer.currency || organizationCurrency"
                icon-tone="success"
            >
                <template #icon><Wallet :size="18" /></template>
            </StatTile>
        </section>

        <div class="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-3">
            <!-- Main column -->
            <div class="space-y-4 xl:col-span-2">
                <!-- Basic Information -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('customers.show.basicInfo') }}</h3></div>
                    <div class="p-5">
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-6 sm:grid-cols-2">
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('customers.show.customerName') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ customer.name }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('customers.show.companyName') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ customer.company_name || '-' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('customers.show.contactPerson') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ customer.contact_name || '-' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('common.email') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">
                                    <a v-if="customer.email" :href="`mailto:${customer.email}`" class="truncate-fluid text-brand hover:underline" :title="customer.email">
                                        {{ customer.email }}
                                    </a>
                                    <span v-else>-</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('common.phone') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ customer.phone || '-' }}</dd>
                            </div>
                        </dl>
                    </div>
                </Card>

                <!-- Addresses -->
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <!-- Billing Address -->
                    <Card :padded="false">
                        <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('customers.show.billingAddress') }}</h3></div>
                        <div class="p-5">
                            <address class="not-italic text-sm text-text-primary">
                                <template v-if="customer.billing_address || customer.billing_city">
                                    <div v-if="customer.billing_address">{{ customer.billing_address }}</div>
                                    <div v-if="customer.billing_city || customer.billing_state || customer.billing_zip_code">
                                        {{ [customer.billing_city, customer.billing_state, customer.billing_zip_code].filter(Boolean).join(', ') }}
                                    </div>
                                    <div v-if="customer.billing_country">{{ customer.billing_country }}</div>
                                </template>
                                <span v-else class="text-text-tertiary">{{ t('customers.show.noBillingAddress') }}</span>
                            </address>
                        </div>
                    </Card>

                    <!-- Shipping Address -->
                    <Card :padded="false">
                        <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('customers.show.shippingAddress') }}</h3></div>
                        <div class="p-5">
                            <address class="not-italic text-sm text-text-primary">
                                <template v-if="customer.shipping_address || customer.shipping_city">
                                    <div v-if="customer.shipping_address">{{ customer.shipping_address }}</div>
                                    <div v-if="customer.shipping_city || customer.shipping_state || customer.shipping_zip_code">
                                        {{ [customer.shipping_city, customer.shipping_state, customer.shipping_zip_code].filter(Boolean).join(', ') }}
                                    </div>
                                    <div v-if="customer.shipping_country">{{ customer.shipping_country }}</div>
                                </template>
                                <span v-else class="text-text-tertiary">{{ t('customers.show.noShippingAddress') }}</span>
                            </address>
                        </div>
                    </Card>
                </div>

                <!-- Order History -->
                <Card v-if="canSeeOrders" :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('customers.show.recentOrders') }}</h3></div>
                    <div class="p-5">
                        <TableViewport v-if="orders.length > 0" class="w-full overflow-x-auto rounded-lg border border-border-subtle">
                            <table class="min-w-full text-sm">
                                <thead>
                                    <tr class="border-b border-border-subtle">
                                        <th :class="thClass">{{ t('orders.show.orderNumber2') }}</th>
                                        <th :class="thClass">{{ t('purchaseOrders.orderDate') }}</th>
                                        <th :class="thClass">{{ t('common.status') }}</th>
                                        <th :class="[thClass, 'text-end']">{{ t('common.total') }}</th>
                                        <th :class="[thClass, 'text-end']">{{ t('common.actions') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="order in orders.slice(0, 5)"
                                        :key="order.id"
                                        class="border-b border-border-subtle transition-colors last:border-b-0 hover:bg-surface-overlay"
                                    >
                                        <td class="px-4 py-3">
                                            <Link v-if="canVisit('orders.show')" :href="route('orders.show', order.id)" class="font-medium text-brand hover:underline">
                                                {{ order.order_number }}
                                            </Link>
                                            <span v-else class="font-medium text-text-primary">{{ order.order_number }}</span>
                                        </td>
                                        <td class="px-4 py-3 text-text-tertiary">{{ formatDate(order.created_at) }}</td>
                                        <td class="px-4 py-3">
                                            <Badge v-if="order.status" :variant="statusVariant(order.status)" size="sm" dot class="capitalize">
                                                {{ t(`orders.status.${order.status}`) }}
                                            </Badge>
                                            <span v-else class="text-text-tertiary">-</span>
                                        </td>
                                        <td class="px-4 py-3 text-end font-medium tabular-nums text-text-primary">
                                            {{ order.total != null ? formatCurrency(order.total) : '-' }}
                                        </td>
                                        <td class="px-4 py-3 text-end">
                                            <Link v-if="canVisit('orders.show')" :href="route('orders.show', order.id)" class="text-sm text-brand hover:underline">
                                                {{ t('common.view') }}
                                            </Link>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </TableViewport>
                        <div v-else class="flex flex-col items-center gap-2 py-8 text-center">
                            <PackageOpen :size="22" class="text-text-tertiary" />
                            <p class="text-sm text-text-tertiary">{{ t('customers.show.noOrdersYet') }}</p>
                        </div>
                    </div>
                </Card>
            </div>

            <!-- Sidebar -->
            <div class="space-y-4">
                <!-- Business Details -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('customers.show.businessDetails') }}</h3></div>
                    <div class="p-5">
                        <dl class="space-y-3">
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('customers.show.taxIdVat') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ customer.tax_id || '-' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('customers.show.paymentTerms') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ customer.payment_terms || '-' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('customers.show.creditLimit') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">
                                    {{ customer.credit_limit ? formatMoney(customer.credit_limit, customer.currency) : '-' }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('common.currency') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ customer.currency }}</dd>
                            </div>
                            <div v-if="customer.notes" class="border-t border-border-subtle pt-3">
                                <dt class="text-xs text-text-tertiary">{{ t('common.notes') }}</dt>
                                <dd class="mt-1 whitespace-pre-wrap text-sm text-text-primary">{{ customer.notes }}</dd>
                            </div>
                        </dl>
                        <PluginSlot slot="business-details" :components="pluginComponents?.businessDetails" :context="{ customer }" />
                    </div>
                </Card>

                <!-- Portal access -->
                <Card :padded="false">
                    <div class="flex items-start justify-between gap-3 px-5 pt-5">
                        <div>
                            <h3 class="text-sm font-semibold text-text-primary">{{ t('portal.staff.title') }}</h3>
                            <p class="mt-0.5 text-xs text-text-tertiary">{{ t('portal.staff.description') }}</p>
                        </div>
                        <Button
                            v-if="portal.enabled && portal.canManageContacts && !showInvite"
                            variant="secondary"
                            size="xs"
                            @click="showInvite = true"
                        >
                            <UserPlus :size="13" />
                            {{ t('portal.staff.invite') }}
                        </Button>
                    </div>
                    <div class="space-y-4 p-5">
                        <p v-if="!portal.enabled" class="rounded-md border border-border-subtle bg-surface-overlay px-3 py-2 text-xs text-text-secondary">
                            {{ t('portal.staff.disabled') }}
                        </p>

                        <form v-if="showInvite" class="space-y-3 rounded-md border border-border-subtle p-3" @submit.prevent="sendInvite">
                            <div>
                                <label for="contact-name" class="mb-1 block text-xs font-medium text-text-secondary">{{ t('portal.staff.name') }}</label>
                                <input
                                    id="contact-name"
                                    v-model="inviteForm.name"
                                    type="text"
                                    required
                                    maxlength="255"
                                    class="h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary ds-focus-ring"
                                />
                                <InputError class="mt-1" :message="inviteForm.errors.name" />
                            </div>
                            <div>
                                <label for="contact-email" class="mb-1 block text-xs font-medium text-text-secondary">{{ t('portal.staff.email') }}</label>
                                <input
                                    id="contact-email"
                                    v-model="inviteForm.email"
                                    type="email"
                                    required
                                    maxlength="255"
                                    class="h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary ds-focus-ring"
                                />
                                <InputError class="mt-1" :message="inviteForm.errors.email" />
                            </div>
                            <div class="flex justify-end gap-2">
                                <Button variant="ghost" size="sm" @click="cancelInvite">
                                    {{ t('portal.staff.cancel') }}
                                </Button>
                                <Button type="submit" size="sm" :loading="inviteForm.processing" :disabled="inviteForm.processing">
                                    <Send :size="13" />
                                    {{ t('portal.staff.send') }}
                                </Button>
                            </div>
                        </form>

                        <ul v-if="contacts.length" class="divide-y divide-border-subtle">
                            <li v-for="contact in contacts" :key="contact.id" class="py-2.5 first:pt-0 last:pb-0">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <p class="truncate text-sm font-medium text-text-primary">{{ contact.name }}</p>
                                        <p class="truncate text-xs text-text-tertiary">{{ contact.email }}</p>
                                        <p class="mt-0.5 text-xs text-text-tertiary">{{ contactDetail(contact) }}</p>
                                        <p v-if="contact.sign_in_limited" class="mt-0.5 text-xs text-status-warning">{{ t('portal.staff.signInLimited') }}</p>
                                    </div>
                                    <Badge :variant="contactVariant(contact.status)" size="sm">
                                        {{ contactStatusLabel(contact.status) }}
                                    </Badge>
                                </div>
                                <div v-if="portal.canManageContacts" class="mt-1.5 flex flex-wrap gap-1">
                                    <Button
                                        v-if="portal.enabled && contact.status !== 'active'"
                                        variant="ghost"
                                        size="xs"
                                        @click="resendInvite(contact)"
                                    >
                                        <Send :size="12" />
                                        {{ t('portal.staff.resend') }}
                                    </Button>
                                    <Button
                                        v-if="contact.sign_in_limited"
                                        variant="ghost"
                                        size="xs"
                                        @click="unlockContact(contact)"
                                    >
                                        <LockOpen :size="12" />
                                        {{ t('portal.staff.unlock') }}
                                    </Button>
                                    <Button
                                        v-if="contact.status !== 'revoked'"
                                        variant="ghost"
                                        size="xs"
                                        @click="revokeContact(contact)"
                                    >
                                        <Ban :size="12" />
                                        {{ t('portal.staff.revoke') }}
                                    </Button>
                                </div>
                            </li>
                        </ul>
                        <p v-else-if="portal.enabled" class="text-sm text-text-tertiary">{{ t('portal.staff.empty') }}</p>

                        <a
                            v-if="portal.enabled && portal.login_url"
                            :href="portal.login_url"
                            target="_blank"
                            rel="noopener"
                            class="inline-flex items-center gap-1 text-xs text-brand hover:underline"
                        >
                            <ExternalLink :size="12" />
                            {{ t('portal.staff.signInPage') }}
                        </a>
                    </div>
                </Card>

                <!-- Danger Zone -->
                <Card v-if="hasPermission('delete_customers')" :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('orders.show.dangerZone') }}</h3></div>
                    <div class="p-5">
                        <Button variant="danger" class="w-full" @click="deleteCustomer">
                            <Trash2 :size="16" />
                            {{ t('customers.show.deleteCustomer') }}
                        </Button>
                    </div>
                </Card>
            </div>
        </div>

        <!-- Plugin Slot: Footer -->
        <PluginSlot slot="footer" :components="pluginComponents?.footer" />
    </AppLayout>
</template>
