<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import TableViewport from '@/Components/ui/TableViewport.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { Plus, Eye, Pencil } from '@lucide/vue';
import { IconUsers } from '@/icons';
import { usePermissions } from '@/composables/usePermissions';

const { canVisit } = usePermissions();

defineProps({
    users: Object,
    roles: Array,
    filters: Object,
    addedMemberCount: Number,
});

const { t } = useI18n();

const roleVariant = (role) =>
    ({ admin: 'brand', manager: 'info', member: 'neutral' }[role] || 'neutral');

const thClass = 'px-4 py-2.5 text-start text-xs font-medium text-text-secondary';
</script>

<template>
    <Head :title="t('nav.users')" />

    <AppLayout table-page>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <span data-crumb-root class="text-text-tertiary">{{ t('nav.sections.workspace') }}</span>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ t('admin.users.title') }}</span>
            </div>
        </template>

        <PageHeader :title="t('admin.users.title')" :description="t('admin.users.subtitle')">
            <template #actions>
                <Button v-if="canVisit('users.create')" variant="default" size="sm" as="Link" :href="route('users.create')">
                    <Plus :size="14" />
                    {{ t('admin.users.addUser') }}
                </Button>
            </template>
        </PageHeader>

        <p v-if="addedMemberCount" class="px-4 pb-3 text-sm text-text-secondary">
            <Link v-if="canVisit('organization.members.index')" :href="route('organization.members.index')" class="text-brand hover:underline">
                {{ t('admin.members.addedCount', addedMemberCount) }}
            </Link>
            <span v-else>{{ t('admin.members.addedCount', addedMemberCount) }}</span>
        </p>

        <!-- Users table -->
        <TableViewport class="mt-6 w-full overflow-x-auto rounded-lg border border-border-subtle bg-surface-raised">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-border-subtle">
                        <th :class="thClass">{{ t('common.name') }}</th>
                        <th :class="thClass">{{ t('common.email') }}</th>
                        <th :class="thClass">{{ t('admin.users.role') }}</th>
                        <th :class="[thClass, 'text-end']">{{ t('common.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!users || !users.data || users.data.length === 0">
                        <td colspan="4" class="px-4 py-12 text-center">
                            <div class="flex flex-col items-center gap-3">
                                <IconUsers :size="22" class="text-text-tertiary" />
                                <p class="text-sm font-medium text-text-primary">{{ t('admin.users.noUsersTitle') }}</p>
                                <p class="text-sm text-text-tertiary">{{ t('admin.users.noUsersHint') }}</p>
                                <Button v-if="canVisit('users.create')" variant="default" size="sm" as="Link" :href="route('users.create')">
                                    <Plus :size="14" />
                                    {{ t('admin.users.addUser') }}
                                </Button>
                            </div>
                        </td>
                    </tr>
                    <tr
                        v-for="user in users && users.data ? users.data : []"
                        :key="user.id"
                        class="border-b border-border-subtle transition-colors last:border-b-0 hover:bg-surface-overlay"
                    >
                        <td class="px-4 py-3">
                            <span class="font-medium text-text-primary">{{ user.name }}</span>
                        </td>
                        <td class="px-4 py-3">
                            <span class="cell-truncate text-text-secondary" :title="user.email">{{ user.email }}</span>
                        </td>
                        <td class="px-4 py-3">
                            <Badge :variant="roleVariant(user.role)" size="sm">{{ t(`admin.users.roles.${user.role}`) }}</Badge>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex items-center justify-end gap-1">
                                <Link :href="route('users.show', user.id)" class="rounded-md p-1.5 text-text-tertiary transition-colors hover:bg-surface-overlay hover:text-brand" :title="t('common.view')"><Eye :size="16" /></Link>
                                <Link v-if="canVisit('users.edit')" :href="route('users.edit', user.id)" class="rounded-md p-1.5 text-text-tertiary transition-colors hover:bg-surface-overlay hover:text-status-success" :title="t('common.edit')"><Pencil :size="16" /></Link>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>

            <template #footer>
                <div v-if="users && users.links && users.links.length > 3" class="mt-4 flex flex-col items-center justify-between gap-3 sm:flex-row table-pagination">
                    <p v-if="users.total !== undefined" class="text-xs text-text-tertiary">
                        {{ t('common.showing') }} <span class="font-medium text-text-secondary">{{ users.from }}</span>
                        {{ t('common.to') }} <span class="font-medium text-text-secondary">{{ users.to }}</span>
                        {{ t('common.of') }} <span class="font-medium text-text-secondary">{{ users.total }}</span> {{ t('common.results') }}
                    </p>
                    <nav class="inline-flex items-center gap-1">
                        <template v-for="link in users.links" :key="link.label">
                            <Link
                                v-if="link.url"
                                :href="link.url"
                                :class="[
                                    'inline-flex h-8 min-w-8 items-center justify-center rounded-md border px-2.5 text-xs font-medium transition-colors',
                                    link.active
                                        ? 'border-brand bg-brand-solid text-brand-solid-foreground'
                                        : 'border-border-subtle bg-surface-canvas text-text-secondary hover:bg-surface-overlay',
                                ]"
                                v-html="link.label"
                            />
                            <span role="link" aria-disabled="true" v-else class="inline-flex h-8 min-w-8 cursor-not-allowed items-center justify-center rounded-md border border-border-subtle px-2.5 text-xs text-text-tertiary" v-html="link.label" />
                        </template>
                    </nav>
                </div>
            </template>
        </TableViewport>

        <!-- Pagination -->

    </AppLayout>
</template>
