<script setup>
/**
 * Organization picker for the top strip.
 *
 * Switch between memberships, respond to invitations and open organization pages.
 */
import { computed, ref, onMounted, onUnmounted } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { Building2, Check, ChevronDown } from '@lucide/vue';
import { disclosureKeydown } from '@/lib/disclosureKeyboard';
import { canViewOrganizations, showOrganizationSwitcher } from '@/lib/activeOrganization';
import PendingOrganizationInvitations from '@/Components/PendingOrganizationInvitations.vue';

const { t, n } = useI18n();
const page = usePage();
const isOpen = ref(false);
const dropdownRef = ref(null);
const triggerRef = ref(null);
const onKeydown = (event) => {
    if (event.key === 'Escape' || event.target === triggerRef.value || event.target.closest('[role="listbox"]')) {
        disclosureKeydown(event, dropdownRef.value, isOpen, triggerRef.value);
    }
};

const organizations = computed(() => page.props.auth?.organizations || []);
const active = computed(() => page.props.auth?.organization || null);
const pending = computed(() => page.props.auth?.pendingInvitations);
const triggerLabel = computed(() => {
    const name = active.value?.name;
    if (pending.value?.count) {
        const count = n(pending.value.count);
        return name
            ? t('components.organizationSwitcher.withInvitations', { name, count })
            : t('invitations.pendingCount', { count });
    }
    return name ? t('components.organizationSwitcher.ariaLabel', { name }) : t('components.organizationSwitcher.listLabel');
});

const switchTo = (organization) => {
    isOpen.value = false;
    if (!organization || organization.id === active.value?.id) return;

    router.post(route('organizations.switch'), { organization_id: organization.id }, {
        preserveState: false,
    });
};

const handleClickOutside = (event) => {
    if (dropdownRef.value && !dropdownRef.value.contains(event.target)) {
        isOpen.value = false;
    }
};

onMounted(() => document.addEventListener('click', handleClickOutside));
onUnmounted(() => document.removeEventListener('click', handleClickOutside));
</script>

<template>
    <div v-if="showOrganizationSwitcher(page.props.auth)" ref="dropdownRef" class="sm:relative" data-testid="organization-switcher" @keydown="onKeydown" @focusout="event => { if (!dropdownRef?.contains(event.relatedTarget)) isOpen = false; }">
        <button
            ref="triggerRef"
            type="button"
            @click="isOpen = !isOpen"
            class="relative z-50 flex items-center justify-center gap-1.5 size-11 sm:h-8 sm:w-auto px-2 rounded-md text-xs text-text-secondary hover:text-text-primary hover:bg-surface-overlay transition-colors ds-focus-ring"
            :aria-expanded="isOpen"
            :aria-label="triggerLabel"
            :title="active?.name || ''"
        >
            <Building2 :size="15" />
            <span class="hidden lg:inline max-w-[160px] truncate">{{ active?.name }}</span>
            <span v-if="pending?.count" class="max-sm:absolute max-sm:top-0 max-sm:end-0 rounded-full bg-brand/10 px-1.5 text-brand">{{ n(pending.count) }}</span>
            <ChevronDown :size="14" class="hidden sm:block transition-transform duration-200" :class="isOpen ? 'rotate-180' : ''" />
        </button>

        <div v-if="isOpen" class="fixed inset-0 z-40" aria-hidden="true" @click="isOpen = false; triggerRef?.focus()" />

        <Transition
            enter-active-class="transition ease-out duration-150"
            enter-from-class="opacity-0 -translate-y-1"
            enter-to-class="opacity-100 translate-y-0"
            leave-active-class="transition ease-in duration-100"
            leave-from-class="opacity-100 translate-y-0"
            leave-to-class="opacity-0 -translate-y-1"
        >
            <div
                v-if="isOpen"
                class="absolute inset-x-4 top-full mt-1 sm:inset-x-auto sm:end-0 sm:mt-2 sm:w-64 bg-surface-raised border border-border-subtle rounded-lg shadow-xl overflow-hidden z-50 max-h-80 overflow-y-auto ds-scroll"
            >
                <p class="px-3 pt-2.5 pb-1.5 text-[11px] font-medium uppercase tracking-wide text-text-tertiary">
                    {{ t('components.organizationSwitcher.heading') }}
                </p>
                <div role="listbox" :aria-label="t('components.organizationSwitcher.listLabel')">
                    <button
                        v-for="organization in organizations"
                        :key="organization.id"
                        type="button"
                        role="option"
                        :aria-selected="active?.id === organization.id"
                        @click="switchTo(organization)"
                        :class="[
                            'w-full flex items-center gap-3 px-3 py-2 text-sm transition-colors',
                            active?.id === organization.id
                                ? 'bg-brand/10 text-brand'
                                : 'text-text-secondary hover:text-text-primary hover:bg-surface-overlay'
                        ]"
                    >
                        <span class="flex-1 min-w-0 text-start truncate">{{ organization.name }}</span>
                        <Check v-if="active?.id === organization.id" :size="14" class="shrink-0" />
                    </button>
                </div>
                <PendingOrganizationInvitations v-if="pending?.count" class="border-t border-border-subtle p-3" :invitations="pending.items" />
                <div v-if="canViewOrganizations(page.props.auth)" class="grid gap-1 border-t border-border-subtle p-2">
                    <Link :href="route('organizations.index')" class="rounded px-2 py-1 text-sm text-brand ds-focus-ring" @click="isOpen = false">
                        {{ t('organizations.overview.all') }}
                    </Link>
                    <Link v-if="page.props.auth.canCreateOrganizations" :href="route('organizations.create')" class="rounded px-2 py-1 text-sm text-brand ds-focus-ring" @click="isOpen = false">
                        {{ t('organizations.overview.new') }}
                    </Link>
                </div>
            </div>
        </Transition>
    </div>
</template>
