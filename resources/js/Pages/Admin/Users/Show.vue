<script setup>
import DialogSurface from '@/Components/DialogSurface.vue';
import ActionError from '@/Components/ActionError.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { roleName, permissionLabel, permissionCategoryLabel } from '@/lib/permissionLabels';
import { displayDate } from '@/lib/dates';
import { Pencil, ArrowLeft, Trash2, X, AlertTriangle, CheckCircle2 } from '@lucide/vue';
import { usePermissions } from '@/composables/usePermissions';

const { canVisit, hasPermission } = usePermissions();
const page = usePage();

const props = defineProps({
    user: Object,
    permissions: { type: Object, default: () => ({}) },
    effectivePermissions: { type: Array, default: () => [] },
    otherOrganizationCount: Number,
});

const { t, te } = useI18n();
const i18n = { t, te };
const showDeleteModal = ref(false);
const deleteForm = useForm({});
const deleting = computed(() => deleteForm.processing);
const isOwnAccount = computed(() => props.user.id === page.props.auth.user.id);
watch(showDeleteModal, () => deleteForm.clearErrors());
const permissionSearch = ref('');
const filteredPermissions = computed(() => Object.entries(props.permissions)
    .map(([category, permissions]) => [category, permissions.filter((permission) =>
        `${permission.value} ${permissionLabel(permission, i18n)}`.toLocaleLowerCase()
            .includes(permissionSearch.value.toLocaleLowerCase()),
    )])
    .filter(([, permissions]) => permissions.length));

const deleteUser = () => {
    if (deleting.value || isOwnAccount.value || !hasPermission('delete_users')) return;
    deleteForm.delete(route('users.destroy', props.user.id), {
        preserveScroll: true,
        onSuccess: () => { showDeleteModal.value = false; },
    });
};

const roleVariant = (role) =>
    ({
        admin: 'brand',
        manager: 'info',
        member: 'neutral',
    }[role] || 'neutral');
</script>

<template>
    <Head :title="t('admin.users.show.titleWithName', { name: user.name })" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <Link data-crumb-root :href="route('users.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.sections.workspace') }}</Link>
                <span class="text-text-tertiary">/</span>
                <Link :href="route('users.index')" class="text-text-tertiary hover:text-text-primary">{{ t('admin.users.title') }}</Link>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ user.name }}</span>
            </div>
        </template>

        <PageHeader :title="user.name" :description="t('admin.userDetails')">
            <template #actions>
                <Badge :variant="roleVariant(user.role)" size="sm" dot class="capitalize">{{ t(`admin.users.roles.${user.role}`) }}</Badge>
                <Button v-if="canVisit('users.edit')" variant="default" size="sm" as="Link" :href="route('users.edit', user.id)">
                    <Pencil :size="14" />
                    {{ t('admin.users.show.editUser') }}
                </Button>
                <Button variant="secondary" size="sm" as="Link" :href="route('users.index')">
                    <ArrowLeft :size="14" />
                    {{ t('admin.users.show.backToUsers') }}
                </Button>
            </template>
        </PageHeader>

        <div class="mt-6 grid grid-cols-1 gap-4 lg:grid-cols-3">
            <!-- Main Info -->
            <div class="space-y-4 lg:col-span-2">
                <!-- User Information -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('admin.users.show.userInfo') }}</h3></div>
                    <div class="p-5">
                        <dl class="space-y-4">
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('admin.users.show.fullName') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ user.name }}</dd>
                            </div>

                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('admin.users.show.emailAddress') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ user.email }}</dd>
                            </div>

                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('admin.users.show.primaryRole') }}</dt>
                                <dd class="mt-1">
                                    <Badge :variant="roleVariant(user.role)" size="sm" class="capitalize">{{ t(`admin.users.roles.${user.role}`) }}</Badge>
                                </dd>
                            </div>

                            <div v-if="user.roles && user.roles.length > 0">
                                <dt class="text-xs text-text-tertiary">{{ t('admin.users.show.additionalRoles') }}</dt>
                                <dd class="mt-2 flex flex-wrap gap-2">
                                    <Badge
                                        v-for="role in user.roles"
                                        :key="role.id"
                                        variant="brand"
                                        size="sm"
                                    >
                                        {{ roleName(role, i18n) }}
                                    </Badge>
                                </dd>
                            </div>
                        </dl>
                        <div v-if="otherOrganizationCount" class="mt-4 space-y-1 border-t border-border-subtle pt-4 text-sm">
                            <p class="font-medium text-text-primary">{{ t('admin.members.otherCount', otherOrganizationCount) }}</p>
                            <p class="text-text-secondary">{{ t('admin.members.credentialsHint') }}</p>
                        </div>
                    </div>
                </Card>

                <Card>
                    <h3 class="text-sm font-semibold text-text-primary">{{ t('admin.users.show.effectivePermissions') }}</h3>
                    <p class="mt-2 text-sm text-text-secondary">{{ t('admin.users.show.effectivePermissionsHint') }}</p>
                    <label for="permission-search" class="mt-4 block text-sm text-text-secondary">{{ t('common.search') }}</label>
                    <input id="permission-search" v-model="permissionSearch" type="search" class="mt-1 h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm ds-focus-ring" />
                        <div class="mt-4 max-h-96 overflow-y-auto space-y-4 ds-focus-ring" tabindex="0" role="region" :aria-label="t('admin.users.show.effectivePermissions')">
                        <p v-if="!filteredPermissions.length" role="status" class="text-sm text-text-secondary">{{ t('common.noResults') }}</p>
                        <div v-for="[category, permissions] in filteredPermissions" :key="category">
                            <h4 class="text-xs font-medium text-text-tertiary">{{ permissionCategoryLabel(category, i18n) }}</h4>
                            <ul class="mt-2 space-y-2">
                                <li v-for="permission in permissions" :key="permission.value" class="flex items-center justify-between gap-3 text-sm">
                                    <span>{{ permissionLabel(permission, i18n) }}</span>
                                    <Badge :variant="effectivePermissions.includes(permission.value) ? 'success' : 'neutral'" size="sm">
                                        {{ t(effectivePermissions.includes(permission.value) ? 'admin.users.show.allowed' : 'admin.users.show.notGranted') }}
                                    </Badge>
                                </li>
                            </ul>
                        </div>
                    </div>
                </Card>

                <!-- Organization -->
                <Card v-if="user.organization" :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('settings.organization.title') }}</h3></div>
                    <div class="p-5">
                        <dl class="space-y-4">
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('admin.users.show.orgName') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">{{ user.organization.name }}</dd>
                            </div>

                            <div v-if="user.organization.address">
                                <dt class="text-xs text-text-tertiary">{{ t('common.address') }}</dt>
                                <dd class="mt-1 whitespace-pre-line text-sm text-text-primary">{{ user.organization.address }}</dd>
                            </div>
                        </dl>
                    </div>
                </Card>
            </div>

            <!-- Sidebar -->
            <div class="space-y-4">
                <!-- Account Details -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('admin.users.show.accountDetails') }}</h3></div>
                    <div class="p-5">
                        <dl class="space-y-4">
                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('admin.users.show.memberSince') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">
                                    {{ displayDate(user.created_at) }}
                                </dd>
                            </div>

                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('common.updatedAt') }}</dt>
                                <dd class="mt-1 text-sm text-text-primary">
                                    {{ displayDate(user.updated_at) }}
                                </dd>
                            </div>

                            <div>
                                <dt class="text-xs text-text-tertiary">{{ t('admin.users.show.emailVerified') }}</dt>
                                <dd class="mt-1">
                                    <Badge v-if="user.email_verified_at" variant="success" size="sm" dot>
                                        <CheckCircle2 :size="12" />
                                        {{ t('admin.users.show.verified') }}
                                    </Badge>
                                    <Badge v-else variant="warning" size="sm" dot>
                                        <AlertTriangle :size="12" />
                                        {{ t('admin.users.show.notVerified') }}
                                    </Badge>
                                </dd>
                            </div>
                        </dl>
                    </div>
                </Card>

                <!-- Actions -->
                <Card :padded="false">
                    <div class="px-5 pt-5"><h3 class="text-sm font-semibold text-text-primary">{{ t('common.actions') }}</h3></div>
                    <div class="p-5 space-y-3">
                        <Button v-if="canVisit('users.edit')" variant="default" class="w-full" as="Link" :href="route('users.edit', user.id)">
                            <Pencil :size="16" />
                            {{ t('admin.users.show.editUser') }}
                        </Button>
                        <Button v-if="hasPermission('delete_users')" variant="danger" class="w-full" :disabled="isOwnAccount" :aria-describedby="isOwnAccount ? 'own-account-delete-hint' : undefined" @click="showDeleteModal = true">
                            <Trash2 :size="16" />
                            {{ t('admin.users.show.deleteUser') }}
                        </Button>
                        <p v-if="hasPermission('delete_users') && isOwnAccount" id="own-account-delete-hint" class="text-sm text-text-secondary">{{ t('admin.users.show.ownAccountHint') }}</p>
                    </div>
                </Card>
            </div>
        </div>

        <!-- Delete Confirmation Modal -->
        <DialogSurface :show="!!(showDeleteModal)" @close="showDeleteModal = false">
            <div v-if="showDeleteModal" class="fixed inset-0 z-50 flex items-center justify-center" @click="showDeleteModal = false">
                <div class="fixed inset-0 bg-black/50"></div>

                <div class="relative mx-4 w-full max-w-md rounded-xl border border-border-subtle bg-surface-raised p-6 shadow-lg" @click.stop>
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="text-base font-semibold text-text-primary">
                            {{ t('admin.users.show.deleteUser') }}
                        </h3>
                        <button
                            type="button"
                            :aria-label="t('common.close')"
                            @click="showDeleteModal = false"
                            class="text-text-tertiary transition-colors hover:text-text-primary"
                        >
                            <X :size="18" />
                        </button>
                    </div>

                    <div class="mb-6">
                        <p class="mb-4 text-sm text-text-secondary">
                            {{ t('admin.users.show.confirmDelete', { name: user.name }) }}
                        </p>
                        <div class="rounded-lg border border-status-warning/20 bg-status-warning-soft p-4">
                            <div class="flex items-start gap-3">
                                <AlertTriangle :size="20" class="mt-0.5 shrink-0 text-status-warning" />
                                <div class="text-sm text-status-warning">
                                    <p class="font-semibold">{{ t('admin.users.show.cannotUndo') }}</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <ActionError :errors="deleteForm.errors" />
                    <div class="flex justify-end gap-3">
                        <Button variant="secondary" @click="showDeleteModal = false" :disabled="deleting">
                            {{ t('common.cancel') }}
                        </Button>
                        <Button variant="danger" :loading="deleting" :disabled="deleting" @click="deleteUser">
                            <span v-if="deleting">{{ t('common.deleting') }}</span>
                            <span v-else>{{ t('admin.users.show.deleteUser') }}</span>
                        </Button>
                    </div>
                </div>
            </div>
        </DialogSurface>
    </AppLayout>
</template>
