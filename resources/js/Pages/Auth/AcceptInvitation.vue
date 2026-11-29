<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    organization: String,
    email: String,
    name: String,
    step: String,
    action: String,
    declineUrl: String,
});

const { t } = useI18n();
const form = useForm({
    name: props.name ?? '',
    password: '',
    password_confirmation: '',
});

function submit() {
    form.post(props.action, {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
}
</script>

<template>
    <GuestLayout>
        <Head :title="t('invitations.join', { organization })" />
        <h1 class="text-xl font-semibold text-text-primary">{{ t('invitations.join', { organization }) }}</h1>
        <p class="mt-2 break-all text-sm text-text-secondary">{{ email }}</p>

        <div v-if="step === 'choose'" class="mt-6 flex flex-wrap items-center gap-4">
            <Link :href="route('login')" class="text-sm underline ds-focus-ring">{{ t('auth.login.submit') }}</Link>
            <Link :href="action" class="text-sm underline ds-focus-ring">{{ t('invitations.createAccount') }}</Link>
        </div>
        <div v-else-if="step === 'wrongAccount'" class="mt-4 space-y-4">
            <p>{{ t('invitations.wrongAccount') }}</p>
            <Link :href="route('logout')" method="post" as="button" class="text-sm underline ds-focus-ring">
                {{ t('auth.verifyEmail.logOut') }}
            </Link>
        </div>
        <form v-else class="mt-6 space-y-4" @submit.prevent="submit">
            <template v-if="step === 'register'">
                <div>
                    <InputLabel for="name" :value="t('auth.register.name')" />
                    <TextInput id="name" v-model="form.name" class="mt-1 block w-full" required maxlength="255" autocomplete="name" />
                    <InputError :message="form.errors.name" />
                </div>
                <div>
                    <InputLabel for="password" :value="t('auth.register.password')" />
                    <TextInput id="password" v-model="form.password" class="mt-1 block w-full" type="password" required autocomplete="new-password" />
                    <InputError :message="form.errors.password" />
                </div>
                <div>
                    <InputLabel for="password_confirmation" :value="t('auth.register.confirmPassword')" />
                    <TextInput id="password_confirmation" v-model="form.password_confirmation" class="mt-1 block w-full" type="password" required autocomplete="new-password" />
                    <InputError :message="form.errors.password_confirmation" />
                </div>
            </template>
            <InputError :message="form.errors.invitation" />
            <PrimaryButton :disabled="form.processing">{{ t('invitations.accept') }}</PrimaryButton>
            <Link v-if="declineUrl" :href="declineUrl" method="post" as="button" class="ms-4 text-sm underline ds-focus-ring">
                {{ t('invitations.decline') }}
            </Link>
            <Link v-else :href="route('login')" class="ms-4 text-sm underline ds-focus-ring">{{ t('auth.login.submit') }}</Link>
        </form>
    </GuestLayout>
</template>
