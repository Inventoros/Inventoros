<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import SectionTabs from '@/Components/ui/SectionTabs.vue';
import SectionPanel from '@/Components/ui/SectionPanel.vue';
import EmailConfiguration from './Partials/EmailConfiguration.vue';
import NotificationPreferences from './Partials/NotificationPreferences.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    emailConfig: Object,
    userPreferences: Object,
});

const activeTab = ref('configuration');
const tabs = computed(() => [
    { key: 'configuration', label: t('settings.email.configuration') },
    { key: 'preferences', label: t('settings.notificationPreferences.title') },
]);
</script>

<template>
    <Head :title="t('settings.email.title')" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2 text-xs">
                <Link data-crumb-root :href="route('settings.account.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.sections.workspace') }}</Link>
                <span class="text-text-tertiary">/</span>
                <Link :href="route('settings.index')" class="text-text-tertiary hover:text-text-primary">{{ t('nav.settings') }}</Link>
                <span class="text-text-tertiary">/</span>
                <span class="font-medium text-text-primary">{{ t('settings.email.title') }}</span>
            </div>
        </template>

        <PageHeader :title="t('settings.email.title')" :description="t('settings.email.description')" />

        <SectionTabs v-model="activeTab" class="mt-6" :tabs="tabs" :label="t('settings.email.title')">
            <SectionPanel tab="configuration" class="mt-6">
                <EmailConfiguration :email-config="emailConfig" />
            </SectionPanel>
            <SectionPanel tab="preferences" class="mt-6">
                <NotificationPreferences :preferences="userPreferences" />
            </SectionPanel>
        </SectionTabs>
    </AppLayout>
</template>
