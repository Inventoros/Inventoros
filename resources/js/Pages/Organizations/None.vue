<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import FlashMessages from '@/Components/Layout/FlashMessages.vue';
import PendingOrganizationInvitations from '@/Components/PendingOrganizationInvitations.vue';

const { t } = useI18n();
const page = usePage();
</script>

<template>
    <Head :title="t('organizations.overview.none')" />
    <GuestLayout>
        <main class="space-y-5 py-2">
            <h1 class="text-xl font-semibold text-text-primary">{{ t('organizations.overview.none') }}</h1>
            <PendingOrganizationInvitations v-if="page.props.auth.pendingInvitations.count" :invitations="page.props.auth.pendingInvitations.items" />
            <p v-else class="text-sm text-text-secondary">{{ t('organizations.overview.noneHint') }}</p>
            <Link :href="route('logout')" method="post" as="button" class="rounded text-sm font-medium text-brand ds-focus-ring">
                {{ t('portal.nav.signOut') }}
            </Link>
        </main>
        <FlashMessages />
    </GuestLayout>
</template>
