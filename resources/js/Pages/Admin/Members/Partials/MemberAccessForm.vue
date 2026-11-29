<script setup>
import { useI18n } from 'vue-i18n';
import { roleName } from '@/lib/permissionLabels';

defineProps({
    form: { type: Object, required: true },
    baseRoles: { type: Array, required: true },
    roles: { type: Array, required: true },
    warehouses: { type: Array, required: true },
    roleLocked: Boolean,
});

const i18n = useI18n();
const { t } = i18n;
const legend = 'mb-1 block text-sm font-medium text-text-secondary';
const choices = 'max-h-40 space-y-1 overflow-y-auto rounded-lg border border-border-subtle bg-surface-canvas p-2';
const choice = 'flex cursor-pointer items-center gap-3 rounded p-2 text-sm text-text-primary hover:bg-surface-sunken';
const checkbox = 'rounded border-border-subtle bg-surface-canvas text-brand ds-focus-ring';
</script>

<template>
    <div class="space-y-4">
        <div>
            <label for="access-role" :class="legend">{{ t('admin.users.create.baseRole') }}</label>
            <select id="access-role" v-model="form.role" :disabled="roleLocked"
                class="h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary ds-focus-ring">
                <option v-if="roleLocked" :value="form.role">{{ form.role ? t(`admin.users.roles.${form.role}`) : '-' }}</option>
                <template v-else>
                    <option v-if="!form.role" :value="null" disabled>{{ t('admin.users.edit.selectRole') }}</option>
                    <option v-for="role in baseRoles" :key="role" :value="role">{{ t(`admin.users.roles.${role}`) }}</option>
                </template>
            </select>
        </div>
        <fieldset v-if="roles.length">
            <legend :class="legend">{{ t('admin.members.customRoles') }}</legend>
            <div :class="choices">
                <label v-for="role in roles" :key="role.id" :class="choice">
                    <input v-model="form.role_ids" type="checkbox" :value="role.id" :class="checkbox" />
                    {{ roleName(role, i18n) }}
                </label>
            </div>
        </fieldset>
        <fieldset v-if="form.warehouse_ids !== null && warehouses.length">
            <legend :class="legend">{{ t('nav.warehouses') }}</legend>
            <div :class="choices">
                <label v-for="warehouse in warehouses" :key="warehouse.id" :class="choice">
                    <input v-model="form.warehouse_ids" type="checkbox" :value="warehouse.id" :class="checkbox" />
                    {{ warehouse.name }}
                </label>
            </div>
        </fieldset>
    </div>
</template>
