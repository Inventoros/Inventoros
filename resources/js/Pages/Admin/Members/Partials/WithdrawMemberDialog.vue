<script setup>
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Modal from '@/Components/Modal.vue';
import ActionError from '@/Components/ActionError.vue';
import Button from '@/Components/ui/Button.vue';

const props = defineProps({ member: { type: Object, required: true } });
const emit = defineEmits(['close']);
const { t } = useI18n();
const form = useForm({});
function withdraw() {
    if (form.processing) return;
    form.delete(route('organization.members.destroy', props.member.id), {
        preserveScroll: true, onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <Modal show max-width="md" :closeable="!form.processing" @close="emit('close')">
        <div class="space-y-4 rounded-lg border border-border-subtle bg-surface-raised p-6">
            <h2 class="text-base font-semibold text-text-primary">{{ t('admin.members.withdraw') }}</h2>
            <p class="text-sm text-text-secondary">{{ t('admin.members.withdrawHint', { name: member.name }) }}</p>
            <ActionError :errors="form.errors" />
            <div class="flex flex-wrap justify-end gap-2">
                <Button variant="secondary" :disabled="form.processing" @click="emit('close')">{{ t('common.cancel') }}</Button>
                <Button variant="danger" :loading="form.processing" @click="withdraw">{{ t('admin.members.withdraw') }}</Button>
            </div>
        </div>
    </Modal>
</template>
