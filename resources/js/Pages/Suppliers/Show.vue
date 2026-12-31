<script setup>
import TableViewport from '@/Components/ui/TableViewport.vue';
import { useCurrency } from '@/composables/useCurrency';

import AppLayout from '@/Layouts/AppLayout.vue';
import PluginSlot from '@/Components/PluginSlot.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import SupplierRating from '@/Components/SupplierRating.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { formatMoney } from '@/lib/money';
import { Pencil, ArrowLeft, Trash2, PackageOpen } from '@lucide/vue';
import { usePermissions } from '@/composables/usePermissions';

const { canVisit, hasPermission } = usePermissions();

const { organizationCurrency } = useCurrency();
const { t } = useI18n();

const props = defineProps({
    supplier: Object,
    pluginComponents: Object,
});

const deleteSupplier = () => {
    if (confirm(t('products.confirmDelete', { name: props.supplier.name }))) {
        router.delete(route('suppliers.destroy', props.supplier.id));
    }
};

// A linked product's cost is in the link's currency (set when the link was
// made), which can differ from the supplier's current currency.
const formatCurrency = (value, currency = null) => {
    return formatMoney(value, currency || props.supplier.currency);
};

// Only http(s) websites become links; anything else saved before validation
// was tightened is shown as plain text.
const isWebUrl = (url) => typeof url === 'string' && /^https?:\/\//i.test(url);

const thClass = 'px-4 py-2.5 text-start text-xs font-medium text-text-secondary';
</script>

<template>
    <Head :title="supplier.name" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <Link data-crumb-root :href="route('suppliers.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.sections.workspace') }}</Link>
                <span class="text-text-tertiary">/</span>
                <Link :href="route('suppliers.index')" class="text-text-tertiary hover:text-text-primary">{{ t('suppliers.title') }}</Link>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ supplier.name }}</span>
            </div>
        </template>

        <PageHeader :title="supplier.name" :description="supplier.code ? t('suppliers.show.code', { code: supplier.code }) : t('suppliers.show.supplierDetails')">
            <template #actions>
                <Badge :variant="supplier.is_active ? 'success' : 'neutral'" size="sm" dot>
                    {{ supplier.is_active ? t('common.active') : t('common.inactive') }}
                </Badge>
                <Button v-if="canVisit('suppliers.edit')" variant="default" size="sm" as="Link" :href="route('suppliers.edit', supplier.id)">
                    <Pencil :size="14" />
                    {{ t('common.edit') }}
                </Button>
                <Button variant="secondary" size="sm" as="Link" :href="route('suppliers.index')">
                    <ArrowLeft :size="14" />
                    {{ t('common.back') }}
                </Button>
            </template>
        </PageHeader>

        <!-- Plugin Slot: Header -->
        <PluginSlot slot="header" :components="pluginComponents?.header" />

        <div class="mt-6 grid grid-cols-1 gap-4 xl:grid-cols-3">
            <!-- Main Info -->
            <div class="space-y-4 xl:col-span-2">
                <!-- Contact Information -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('suppliers.show.contactInfo') }}</h3></div>
                    <div class="p-5">
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-6 sm:grid-cols-2">
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('suppliers.show.contactPerson') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ supplier.contact_name || '-' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('common.email') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">
                                    <a v-if="supplier.email" :href="`mailto:${supplier.email}`" class="truncate-fluid text-brand hover:underline" :title="supplier.email">
                                        {{ supplier.email }}
                                    </a>
                                    <span v-else>-</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('common.phone') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ supplier.phone || '-' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('suppliers.show.website') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">
                                    <a v-if="isWebUrl(supplier.website)" :href="supplier.website" target="_blank" rel="noopener noreferrer" class="text-brand hover:underline">
                                        {{ supplier.website }}
                                    </a>
                                    <span v-else-if="supplier.website">{{ supplier.website }}</span>
                                    <span v-else>-</span>
                                </dd>
                            </div>
                        </dl>
                    </div>
                </Card>

                <!-- Address -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('common.address') }}</h3></div>
                    <div class="p-5">
                        <p class="text-sm text-text-primary">
                            <template v-if="supplier.address || supplier.city || supplier.state || supplier.zip_code || supplier.country">
                                <span v-if="supplier.address">{{ supplier.address }}<br></span>
                                <span v-if="supplier.city">{{ supplier.city }}, </span>
                                <span v-if="supplier.state">{{ supplier.state }} </span>
                                <span v-if="supplier.zip_code">{{ supplier.zip_code }}<br></span>
                                <span v-if="supplier.country">{{ supplier.country }}</span>
                            </template>
                            <template v-else>
                                <span class="text-text-tertiary">{{ t('suppliers.show.noAddress') }}</span>
                            </template>
                        </p>
                    </div>
                </Card>

                <!-- Products -->
                <Card :padded="false">
                    <div class="flex items-center justify-between px-5 pt-5">
                        <h3 class="text-sm font-semibold text-text-primary">{{ t('suppliers.show.products') }}</h3>
                        <Badge variant="brand" size="sm">{{ supplier.products?.length || 0 }}</Badge>
                    </div>
                    <div class="p-5">
                        <TableViewport v-if="supplier.products?.length > 0" class="w-full overflow-x-auto rounded-lg border border-border-subtle">
                            <table class="min-w-full text-sm">
                                <thead>
                                    <tr class="border-b border-border-subtle">
                                        <th :class="thClass">{{ t('common.product') }}</th>
                                        <th :class="thClass">SKU</th>
                                        <th :class="thClass">{{ t('suppliers.show.supplierSku') }}</th>
                                        <th :class="[thClass, 'text-end']">{{ t('suppliers.show.costPrice') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="product in supplier.products" :key="product.id" class="border-b border-border-subtle transition-colors last:border-b-0 hover:bg-surface-overlay">
                                        <td class="px-4 py-3">
                                            <div class="flex items-center gap-2">
                                                <Link v-if="canVisit('products.show')" :href="route('products.show', product.id)" class="text-sm font-medium text-brand hover:underline">
                                                    {{ product.name }}
                                                </Link>
                                                <span v-else class="text-sm font-medium text-text-primary">{{ product.name }}</span>
                                                <Badge v-if="product.pivot?.is_primary" variant="brand" size="sm">{{ t('productSuppliers.primary') }}</Badge>
                                            </div>
                                        </td>
                                        <td class="px-4 py-3 text-sm text-text-tertiary">{{ product.sku }}</td>
                                        <td class="px-4 py-3 text-sm text-text-tertiary">{{ product.pivot?.supplier_sku || '-' }}</td>
                                        <td class="px-4 py-3 text-end text-sm tabular-nums text-text-secondary">{{ product.pivot?.cost_price != null ? formatCurrency(product.pivot.cost_price, product.pivot.cost_currency) : '-' }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </TableViewport>
                        <div v-else class="flex flex-col items-center gap-2 py-8 text-center">
                            <PackageOpen :size="22" class="text-text-tertiary" />
                            <p class="text-sm text-text-tertiary">{{ t('suppliers.show.noProducts') }}</p>
                        </div>
                    </div>
                </Card>
            </div>

            <!-- Sidebar -->
            <div class="space-y-4">
                <!-- Business Details Card -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('suppliers.show.businessDetails') }}</h3></div>
                    <div class="p-5">
                        <dl class="space-y-3">
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('suppliers.rating.label') }}</dt>
                                <dd class="mt-1"><SupplierRating :model-value="supplier.rating" /></dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('suppliers.show.supplierCode') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ supplier.code || '-' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('suppliers.show.paymentTerms') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ supplier.payment_terms || '-' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('common.currency') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ supplier.currency || organizationCurrency }}</dd>
                            </div>
                        </dl>
                    </div>
                </Card>

                <!-- Notes Card -->
                <Card v-if="supplier.notes" :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('common.notes') }}</h3></div>
                    <div class="p-5">
                        <p class="whitespace-pre-wrap text-sm text-text-secondary">{{ supplier.notes }}</p>
                    </div>
                </Card>

                <!-- Danger Zone -->
                <Card v-if="hasPermission('delete_suppliers')" :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('orders.show.dangerZone') }}</h3></div>
                    <div class="p-5">
                        <Button variant="danger" class="w-full" @click="deleteSupplier">
                            <Trash2 :size="14" />
                            {{ t('suppliers.show.deleteSupplier') }}
                        </Button>
                        <p class="mt-2 text-xs text-text-tertiary">
                            {{ t('suppliers.show.deleteWarning') }}
                        </p>
                    </div>
                </Card>
            </div>
        </div>

        <!-- Plugin Slot: Footer -->
        <PluginSlot slot="footer" :components="pluginComponents?.footer" />
    </AppLayout>
</template>
