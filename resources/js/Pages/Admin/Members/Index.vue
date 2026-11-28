<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { Plus } from '@lucide/vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import ActionError from '@/Components/ActionError.vue';
import Modal from '@/Components/Modal.vue';
import PluginSlot from '@/Components/PluginSlot.vue';
import Badge from '@/Components/ui/Badge.vue';
import Button from '@/Components/ui/Button.vue';
import EmptyState from '@/Components/ui/EmptyState.vue';
import Input from '@/Components/ui/Input.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Pagination from '@/Components/ui/Pagination.vue';
import SectionTabs from '@/Components/ui/SectionTabs.vue';
import SectionPanel from '@/Components/ui/SectionPanel.vue';
import TableViewport from '@/Components/ui/TableViewport.vue';
import { usePermissions } from '@/composables/usePermissions';
import { displayDate } from '@/lib/dates';
import { roleName } from '@/lib/permissionLabels';
import AddMemberDialog from './Partials/AddMemberDialog.vue';
import MemberAccessForm from './Partials/MemberAccessForm.vue';
import WithdrawMemberDialog from './Partials/WithdrawMemberDialog.vue';

const props = defineProps({
    members: Object, filters: Object, baseRoles: Array, roles: Array, warehouses: Array,
    pendingInvitations: Array, pluginComponents: Object,
});
const i18n = useI18n();
const { t } = i18n;
const { canVisit, hasPermission } = usePermissions();
const section = ref('members');
const sections = computed(() => [
    { key: 'members', label: t('nav.members') },
    { key: 'invitations', label: t('admin.members.pending') },
]);
const search = ref(props.filters.search ?? '');
watch(() => props.filters, filters => { search.value = filters.search ?? ''; });
function filterMembers() {
    const term = search.value.trim();
    router.get(route('organization.members.index'), term ? { search: term } : {}, { preserveScroll: true });
}

const adding = ref(false);
const editing = ref(null);
const withdrawing = ref(null);
const editForm = useForm({ role: null, role_ids: [], warehouse_ids: null });
function edit(member) {
    editing.value = member;
    editForm.clearErrors();
    editForm.role = member.role;
    editForm.role_ids = member.roles.map(role => role.id);
    editForm.warehouse_ids = hasPermission('manage_warehouse_users') ? member.warehouses.map(warehouse => warehouse.id) : null;
}
function saveAccess() {
    if (editForm.processing) return;
    const member = editing.value;
    const selectedWarehouses = editForm.warehouse_ids;
    const sameWarehouses = selectedWarehouses === null || (
        selectedWarehouses.length === member.warehouses.length
        && member.warehouses.every(warehouse => selectedWarehouses.includes(warehouse.id))
    );
    editForm.transform(({ role, role_ids, warehouse_ids }) => ({
        role: role === member.role ? null : role,
        role_ids,
        warehouse_ids: sameWarehouses ? null : warehouse_ids,
    })).patch(route('organization.members.update', member.id), {
        preserveScroll: true, onSuccess: () => { editing.value = null; },
    });
}

const invitationForm = useForm({});
function resend(invitation) {
    invitationForm.post(route('organization.invitations.resend', invitation.id), { preserveScroll: true });
}
function revoke(invitation) {
    if (window.confirm(t('admin.members.confirmRevoke', { email: invitation.email }))) {
        invitationForm.delete(route('organization.invitations.destroy', invitation.id), { preserveScroll: true });
    }
}
const thClass = 'px-4 py-2.5 text-start text-xs font-medium text-text-secondary';
const tdClass = 'px-4 py-3 text-text-secondary';
const rowClass = 'border-b border-border-subtle transition-colors last:border-b-0 hover:bg-surface-overlay';
const roleVariant = role => ({ admin: 'brand', manager: 'info', member: 'neutral' }[role] || 'neutral');
</script>

<template>
    <Head :title="t('nav.members')" />
    <AppLayout table-page>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <span data-crumb-root class="text-text-tertiary">{{ t('nav.sections.workspace') }}</span>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ t('nav.members') }}</span>
            </div>
        </template>
        <PageHeader :title="t('nav.members')">
            <template #actions>
                <Button size="sm" @click="adding = true"><Plus :size="14" />{{ t('admin.members.add') }}</Button>
            </template>
        </PageHeader>
        <PluginSlot slot="header" page="organization.members.index" :components="pluginComponents?.header" />

        <SectionTabs v-model="section" class="table-frame px-4" :tabs="sections" :label="t('nav.members')">
            <SectionPanel tab="members" class="table-frame">
                <form class="flex flex-wrap items-end gap-2 py-3" @submit.prevent="filterMembers">
                    <div>
                        <label for="member-search" class="mb-1 block text-sm font-medium text-text-secondary">{{ t('admin.members.searchPeople') }}</label>
                        <Input id="member-search" v-model="search" type="search" maxlength="255" />
                    </div>
                    <Button type="submit" variant="secondary">{{ t('common.search') }}</Button>
                    <Button v-if="filters.search" as="Link" variant="ghost" :href="route('organization.members.index')">{{ t('common.clear') }}</Button>
                </form>
                <TableViewport :label="t('nav.members')" :empty="!members.data.length" class="w-full overflow-x-auto rounded-lg border border-border-subtle bg-surface-raised">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-border-subtle">
                                <th :class="thClass">{{ t('common.name') }}</th>
                                <th :class="thClass">{{ t('common.email') }}</th>
                                <th :class="thClass">{{ t('admin.users.show.organization') }}</th>
                                <th :class="thClass">{{ t('admin.users.create.baseRole') }}</th>
                                <th :class="thClass">{{ t('admin.users.show.additionalRoles') }}</th>
                                <th :class="thClass">{{ t('nav.warehouses') }}</th>
                                <th :class="thClass">{{ t('admin.users.show.memberSince') }}</th>
                                <th :class="[thClass, 'text-end']">{{ t('common.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="member in members.data" :key="member.id" :class="rowClass">
                                <td class="px-4 py-3 font-medium text-text-primary">{{ member.name }}</td>
                                <td :class="tdClass">{{ member.email }}</td>
                                <td :class="tdClass">
                                    <Badge v-if="member.kind === 'home'" size="sm" variant="neutral">{{ t('admin.members.home') }}</Badge>
                                    <Badge v-else size="sm" variant="info">{{ member.home_organization
                                        ? t('admin.members.from', { organization: member.home_organization.name })
                                        : t('admin.members.added') }}</Badge>
                                </td>
                                <td :class="tdClass">
                                    <Badge v-if="member.role" :variant="roleVariant(member.role)" size="sm">{{ t(`admin.users.roles.${member.role}`) }}</Badge>
                                    <span v-else>-</span>
                                </td>
                                <td :class="tdClass">
                                    <div class="flex flex-wrap gap-1">
                                        <Badge v-for="role in member.roles" :key="role.id" variant="brand" size="sm">{{ roleName(role, i18n) }}</Badge>
                                        <span v-if="!member.roles.length">-</span>
                                    </div>
                                </td>
                                <td :class="tdClass">
                                    <div class="flex flex-wrap gap-1">
                                        <Badge v-for="warehouse in member.warehouses" :key="warehouse.id" variant="neutral" size="sm">{{ warehouse.name }}</Badge>
                                        <span v-if="!member.warehouses.length">-</span>
                                    </div>
                                </td>
                                <td :class="[tdClass, 'whitespace-nowrap']">{{ displayDate(member.joined_at) }}</td>
                                <td :class="tdClass">
                                    <div class="flex flex-wrap items-center justify-end gap-1">
                                        <Button v-if="member.can.edit" variant="ghost" size="xs" @click="edit(member)">{{ t('admin.members.editAccess') }}</Button>
                                        <Button v-if="member.can.remove" variant="ghost" size="xs" @click="withdrawing = member">{{ t('admin.members.withdraw') }}</Button>
                                        <Button v-if="member.kind === 'home' && canVisit('users.edit')" as="Link" variant="link" size="xs" :href="route('users.edit', member.id)">
                                            {{ t('admin.members.manageAccount') }}
                                        </Button>
                                        <PluginSlot slot="member-actions" page="organization.members.index" :components="pluginComponents?.memberActions" :context="{ member }" />
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <template #empty><EmptyState :title="t('common.noResults')" /></template>
                    <template #footer><Pagination :paginator="members" compact /></template>
                </TableViewport>
            </SectionPanel>
            <SectionPanel tab="invitations" class="table-frame">
                <ActionError :errors="invitationForm.errors" />
                <TableViewport :label="t('admin.members.pending')" :empty="!pendingInvitations.length" class="w-full overflow-x-auto rounded-lg border border-border-subtle bg-surface-raised">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-border-subtle">
                                <th :class="thClass">{{ t('common.email') }}</th>
                                <th :class="thClass">{{ t('common.name') }}</th>
                                <th :class="thClass">{{ t('admin.users.create.baseRole') }}</th>
                                <th :class="thClass">{{ t('reservations.expires') }}</th>
                                <th :class="[thClass, 'text-end']">{{ t('common.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="invitation in pendingInvitations" :key="invitation.id" :class="rowClass">
                                <td :class="tdClass">{{ invitation.email }}</td>
                                <td :class="tdClass">{{ invitation.name || '-' }}</td>
                                <td :class="tdClass">{{ t(`admin.users.roles.${invitation.role}`) }}</td>
                                <td :class="tdClass">{{ displayDate(invitation.expires_at) }}</td>
                                <td :class="tdClass">
                                    <div class="flex flex-wrap justify-end gap-1">
                                        <Button variant="ghost" size="xs" :disabled="invitationForm.processing" @click="resend(invitation)">{{ t('portal.staff.resend') }}</Button>
                                        <Button variant="ghost" size="xs" :disabled="invitationForm.processing" @click="revoke(invitation)">{{ t('settings.apiTokens.revoke') }}</Button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <template #empty><EmptyState :title="t('admin.members.noPending')" /></template>
                </TableViewport>
            </SectionPanel>
        </SectionTabs>
        <PluginSlot slot="footer" page="organization.members.index" :components="pluginComponents?.footer" />

        <AddMemberDialog v-if="adding" :base-roles="baseRoles" :roles="roles" :warehouses="warehouses"
            @saved="section = $event" @close="adding = false" />
        <WithdrawMemberDialog v-if="withdrawing" :member="withdrawing" @close="withdrawing = null" />
        <Modal :show="!!editing" max-width="lg" :closeable="!editForm.processing" @close="editing = null">
            <form v-if="editing" class="space-y-5 rounded-lg border border-border-subtle bg-surface-raised p-6" @submit.prevent="saveAccess">
                <h2 class="text-base font-semibold text-text-primary">{{ t('admin.members.editAccessFor', { name: editing.name }) }}</h2>
                <fieldset :disabled="editForm.processing">
                    <MemberAccessForm :form="editForm" :base-roles="baseRoles" :roles="roles" :warehouses="warehouses"
                        :role-locked="!editing.can.remove" />
                </fieldset>
                <ActionError :errors="editForm.errors" />
                <div class="flex flex-wrap justify-end gap-2">
                    <Button variant="secondary" :disabled="editForm.processing" @click="editing = null">{{ t('common.cancel') }}</Button>
                    <Button type="submit" :loading="editForm.processing">{{ t('common.saveChanges') }}</Button>
                </div>
            </form>
        </Modal>
    </AppLayout>
</template>
