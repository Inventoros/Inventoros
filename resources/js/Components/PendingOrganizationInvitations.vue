<script setup>
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import ActionError from '@/Components/ActionError.vue';
import Button from '@/Components/ui/Button.vue';

defineProps({ invitations: { type: Array, required: true } });
const { t, n } = useI18n();
const form = useForm({});
</script>

<template>
    <section>
        <h2 class="text-sm font-semibold text-text-primary">{{ t('invitations.pendingCount', { count: n(invitations.length) }) }}</h2>
        <ActionError :errors="form.errors" />
        <ul class="divide-y divide-border-subtle">
            <li v-for="invitation in invitations" :key="invitation.id" class="space-y-2 py-2">
                <p class="break-words text-sm text-text-primary">{{ invitation.organization }}</p>
                <div class="flex flex-wrap gap-2">
                    <Button size="xs" :disabled="form.processing" @click="form.post(route('account.invitations.accept', invitation.id))">
                        {{ t('invitations.accept') }}
                    </Button>
                    <Button size="xs" variant="secondary" :disabled="form.processing" @click="form.post(route('account.invitations.decline', invitation.id))">
                        {{ t('invitations.decline') }}
                    </Button>
                </div>
            </li>
        </ul>
    </section>
</template>
