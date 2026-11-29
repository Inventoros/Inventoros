<script setup>
import { ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { Plus } from '@lucide/vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import PluginSlot from '@/Components/PluginSlot.vue';
import Badge from '@/Components/ui/Badge.vue';
import Button from '@/Components/ui/Button.vue';
import Card from '@/Components/ui/Card.vue';
import EmptyState from '@/Components/ui/EmptyState.vue';
import Input from '@/Components/ui/Input.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Pagination from '@/Components/ui/Pagination.vue';

const props = defineProps({
    organizations: { type: Object, required: true },
    filters: { type: Object, required: true },
    metrics: Object,
    pluginComponents: Object,
});
const page = usePage();
const { t, te, n } = useI18n();
const search = ref(props.filters.search);
const metricLabels = {
    members: 'nav.members',
    warehouses: 'warehouses.title',
    active_products: 'organizations.overview.activeProducts',
    low_stock: 'organizations.overview.lowStock',
    open_orders: 'portal.dashboard.openOrders',
    orders_30d: 'organizations.overview.orders30d',
    shipments_30d: 'organizations.overview.shipments30d',
    receipts_30d: 'organizations.overview.receipts30d',
};

function label(key) {
    if (Object.hasOwn(metricLabels, key)) return t(metricLabels[key]);
    return te(key) ? t(key) : key.replaceAll('_', ' ');
}
function filter() {
    const term = search.value.trim();
    router.get(route('organizations.index'), term ? { search: term } : {});
}
function visit(organization, destination) {
    router.post(route('organizations.switch'), { organization_id: organization.id, destination }, { preserveState: false });
}
</script>

<template>
    <Head :title="t('components.organizationSwitcher.listLabel')" />
    <AppLayout>
        <PageHeader :title="t('components.organizationSwitcher.listLabel')">
            <template #actions>
                <Button v-if="page.props.auth.canCreateOrganizations" as="Link" :href="route('organizations.create')" size="sm">
                    <Plus :size="14" />{{ t('organizations.overview.new') }}
                </Button>
            </template>
        </PageHeader>
        <PluginSlot slot="header" :components="pluginComponents?.header" />
        <form class="my-5 flex flex-wrap items-end gap-2" @submit.prevent="filter">
            <div>
                <label for="organization-search" class="mb-1 block text-sm font-medium text-text-secondary">{{ t('organizations.overview.search') }}</label>
                <Input id="organization-search" v-model="search" type="search" maxlength="255" />
            </div>
            <Button variant="secondary" type="submit">{{ t('common.search') }}</Button>
            <Button v-if="filters.search" as="Link" variant="ghost" :href="route('organizations.index')">{{ t('common.clear') }}</Button>
        </form>
        <EmptyState v-if="!organizations.data.length" :title="t('common.noResults')" :filtered="!!filters.search" @clear="router.get(route('organizations.index'))" />
        <Card v-else :padded="false">
            <ul class="divide-y divide-border-subtle">
                <li v-for="organization in organizations.data" :key="organization.id" class="grid gap-4 p-4 md:grid-cols-[minmax(0,1fr)_auto] md:items-start">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="break-words font-semibold text-text-primary">{{ organization.name }}</h2>
                            <Badge v-if="organization.home" size="sm">{{ t('admin.members.home') }}</Badge>
                            <span v-if="organization.role" class="text-sm text-text-secondary">{{ t(`admin.users.roles.${organization.role}`) }}</span>
                        </div>
                        <dl v-if="metrics" class="mt-3 grid grid-cols-2 gap-x-6 gap-y-3 sm:grid-cols-4">
                            <div v-for="(value, key) in metrics[organization.id]" :key="key" class="min-w-0">
                                <dt class="text-xs text-text-secondary">{{ label(key) }}</dt>
                                <dd class="mt-0.5 text-base font-semibold tabular-nums text-text-primary">{{ typeof value === 'number' ? n(value) : value }}</dd>
                            </div>
                        </dl>
                        <p v-else class="mt-2 text-xs text-text-tertiary">{{ t('common.loading') }}</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 md:justify-end">
                        <Button v-if="organization.canManageMembers" variant="link" size="sm" @click="visit(organization, 'organization.members.index')">{{ t('nav.members') }}</Button>
                        <Button v-if="organization.canViewSettings" variant="link" size="sm" @click="visit(organization, 'settings.organization.index')">{{ t('nav.settings') }}</Button>
                        <PluginSlot slot="organization-actions" :components="pluginComponents?.organizationActions" :context="{ organization }" />
                        <Button v-if="organization.id !== page.props.auth.organization?.id" variant="secondary" size="sm" @click="visit(organization)">{{ t('organizations.overview.switch') }}</Button>
                        <Badge v-else size="sm" variant="brand">{{ t('common.active') }}</Badge>
                    </div>
                </li>
            </ul>
        </Card>
        <Pagination :paginator="organizations" />
    </AppLayout>
</template>
