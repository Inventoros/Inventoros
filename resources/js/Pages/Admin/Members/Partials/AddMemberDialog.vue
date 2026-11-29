<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Modal from '@/Components/Modal.vue';
import ActionError from '@/Components/ActionError.vue';
import Button from '@/Components/ui/Button.vue';
import Input from '@/Components/ui/Input.vue';
import SectionTabs from '@/Components/ui/SectionTabs.vue';
import SectionPanel from '@/Components/ui/SectionPanel.vue';
import { usePermissions } from '@/composables/usePermissions';
import MemberAccessForm from './MemberAccessForm.vue';

defineProps({ baseRoles: Array, roles: Array, warehouses: Array });
const emit = defineEmits(['close', 'saved']);
const { t } = useI18n();
const { hasPermission } = usePermissions();
const tab = ref('colleague');
const tabs = computed(() => [
    { key: 'colleague', label: t('admin.members.colleague') },
    { key: 'email', label: t('admin.members.inviteByEmail') },
]);
const form = useForm({
    user_id: null, email: '', name: '', role: 'member', role_ids: [],
    warehouse_ids: hasPermission('manage_warehouse_users') ? [] : null,
});
const query = ref('');
const users = ref([]);
const loading = ref(false);
const failed = ref(false);
const retry = ref(0);
watch(tab, () => form.clearErrors());
watch([tab, query, retry], ([mode, search], previous, onCleanup) => {
    if (mode !== 'colleague') return;
    const controller = new AbortController();
    loading.value = true;
    failed.value = false;
    users.value = [];
    form.user_id = null;
    const timer = setTimeout(async () => {
        try {
            const response = await axios.get(route('organization.members.addable'), {
                params: { search: search.trim() }, signal: controller.signal,
            });
            if (!controller.signal.aborted) users.value = response.data.users;
        } catch {
            if (!controller.signal.aborted) failed.value = true;
        } finally {
            if (!controller.signal.aborted) loading.value = false;
        }
    }, search ? 250 : 0);
    onCleanup(() => { clearTimeout(timer); controller.abort(); });
}, { immediate: true });

function submit() {
    const colleague = tab.value === 'colleague';
    if (form.processing || (colleague && !form.user_id)) return;
    form.transform(({ user_id, email, name, role, role_ids, warehouse_ids }) => ({
        ...(colleague ? { user_id } : { email, name }),
        role,
        role_ids,
        warehouse_ids: warehouse_ids?.length ? warehouse_ids : null,
    })).post(colleague ? route('organization.members.store') : route('organization.invitations.store'), {
        preserveScroll: true,
        onSuccess: () => {
            emit('saved', colleague ? 'members' : 'invitations');
            emit('close');
        },
    });
}
const label = 'mb-1 block text-sm font-medium text-text-secondary';
</script>

<template>
    <Modal show max-width="lg" :closeable="!form.processing" @close="emit('close')">
        <form class="space-y-5 rounded-lg border border-border-subtle bg-surface-raised p-6" @submit.prevent="submit">
            <h2 class="text-base font-semibold text-text-primary">{{ t('admin.members.add') }}</h2>
            <fieldset class="min-w-0 space-y-4" :disabled="form.processing">
                <SectionTabs v-model="tab" :tabs="tabs" :label="t('admin.members.add')">
                    <SectionPanel tab="colleague">
                        <label for="colleague-search" :class="label">{{ t('admin.members.searchPeople') }}</label>
                        <Input id="colleague-search" v-model="query" type="search" maxlength="255" autocomplete="off" />
                        <div class="mt-2 text-sm text-text-secondary" aria-live="polite">
                            <p v-if="loading">{{ t('common.loading') }}</p>
                            <div v-else-if="failed" class="flex items-center gap-2">
                                {{ t('admin.members.lookupFailed') }}
                                <Button size="sm" variant="secondary" @click="retry++">{{ t('common.retry') }}</Button>
                            </div>
                            <p v-else-if="!users.length">{{ t('common.noResults') }}</p>
                        </div>
                        <fieldset v-if="users.length" class="max-h-40 overflow-y-auto rounded-lg border border-border-subtle bg-surface-canvas p-2">
                            <legend class="sr-only">{{ t('admin.members.colleague') }}</legend>
                            <label v-for="user in users" :key="user.id" class="flex cursor-pointer items-center gap-3 rounded p-2 hover:bg-surface-sunken">
                                <input v-model="form.user_id" type="radio" name="colleague" :value="user.id" class="border-border-subtle text-brand ds-focus-ring" />
                                <span class="min-w-0 text-sm">
                                    <span class="block font-medium text-text-primary">{{ user.name }}</span>
                                    <span class="block break-all text-text-secondary">{{ user.email }}</span>
                                </span>
                            </label>
                        </fieldset>
                    </SectionPanel>
                    <SectionPanel tab="email">
                        <fieldset class="space-y-3" :disabled="tab !== 'email'">
                            <div>
                                <label for="invite-email" :class="label">{{ t('common.email') }}</label>
                                <Input id="invite-email" v-model="form.email" type="email" maxlength="255" required />
                            </div>
                            <div>
                                <label for="invite-name" :class="label">{{ t('common.name') }} ({{ t('common.optional') }})</label>
                                <Input id="invite-name" v-model="form.name" maxlength="255" />
                            </div>
                        </fieldset>
                    </SectionPanel>
                </SectionTabs>
                <MemberAccessForm :form="form" :base-roles="baseRoles" :roles="roles" :warehouses="warehouses" />
            </fieldset>
            <ActionError :errors="form.errors" />
            <div class="flex flex-wrap justify-end gap-2">
                <Button variant="secondary" :disabled="form.processing" @click="emit('close')">{{ t('common.cancel') }}</Button>
                <Button type="submit" :loading="form.processing" :disabled="tab === 'colleague' && !form.user_id">
                    {{ tab === 'colleague' ? t('admin.members.add') : t('portal.staff.send') }}
                </Button>
            </div>
        </form>
    </Modal>
</template>
