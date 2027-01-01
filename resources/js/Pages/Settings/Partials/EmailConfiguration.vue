<script setup>
import { useId as useFieldId } from 'vue';
const fieldIdPrefix = useFieldId();
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Button from '@/Components/ui/Button.vue';
import Badge from '@/Components/ui/Badge.vue';

const { t } = useI18n();

const props = defineProps({
    emailConfig: Object,
});

const form = useForm({
    provider: props.emailConfig.provider || 'smtp',
    from_address: props.emailConfig.from_address || '',
    from_name: props.emailConfig.from_name || '',
    smtp: {
        host: props.emailConfig.smtp?.host || '',
        port: props.emailConfig.smtp?.port || 587,
        username: props.emailConfig.smtp?.username || '',
        password: props.emailConfig.smtp?.password || '',
        encryption: props.emailConfig.smtp?.encryption || 'tls',
    },
    mailgun: {
        domain: props.emailConfig.mailgun?.domain || '',
        secret: props.emailConfig.mailgun?.secret || '',
    },
    sendgrid: {
        api_key: props.emailConfig.sendgrid?.api_key || '',
    },
});

const testEmailAddress = ref('');
const sendingTest = ref(false);
const testResult = ref(null);

const submit = () => {
    form.post(route('settings.email.update'), {
        preserveScroll: true,
    });
};

const sendTestEmail = () => {
    if (!testEmailAddress.value) return;

    sendingTest.value = true;
    testResult.value = null;

    axios.post(route('settings.email.test'), {
        test_email: testEmailAddress.value
    }).then(() => {
        testResult.value = { ok: true, message: t('settings.email.testSuccess') };
    }).catch(error => {
        testResult.value = { ok: false, message: error.response?.data?.message || error.message };
    }).finally(() => {
        sendingTest.value = false;
    });
};

const fieldLabel = 'mb-1 block text-sm font-medium text-text-secondary';
const fieldInput = 'h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary placeholder:text-text-tertiary ds-focus-ring';
const fieldArea = 'w-full rounded-md border border-border-subtle bg-surface-canvas px-3 py-2 text-sm text-text-primary placeholder:text-text-tertiary ds-focus-ring';
const fieldError = 'mt-1 text-xs text-status-danger';
</script>

<template>
    <div class="rounded-lg border border-border-subtle bg-surface-overlay shadow-xs">
        <div class="border-b border-border-subtle px-6 py-5">
            <h3 class="text-lg font-medium text-text-primary">
                {{ t('settings.email.configuration') }}
            </h3>
            <p class="mt-1 text-sm text-text-tertiary">
                {{ t('settings.email.configDescription') }}
                {{ t('settings.email.adminOnly') }}
            </p>
        </div>

        <form @submit.prevent="submit" class="space-y-6 px-6 py-5">
            <!-- Email Provider -->
            <div>
                <label :for="fieldIdPrefix + '-1'" :class="fieldLabel">
                    {{ t('settings.email.provider') }}
                </label>
                <select :id="fieldIdPrefix + '-1'" v-model="form.provider" :class="fieldInput">
                    <option value="smtp">{{ t('settings.email.smtp') }}</option>
                    <option value="phpmail">{{ t('settings.email.phpMail') }}</option>
                    <option value="mailgun">{{ t('settings.email.mailgun') }}</option>
                    <option value="sendgrid">{{ t('settings.email.sendgrid') }}</option>
                </select>
                <p v-if="form.errors['provider']" :class="fieldError">{{ form.errors['provider'] }}</p>
            </div>

            <!-- From Address -->
            <div>
                <label :for="fieldIdPrefix + '-2'" :class="fieldLabel">
                    {{ t('settings.email.fromEmail') }}
                </label>
                <input :id="fieldIdPrefix + '-2'"
                    v-model="form.from_address"
                    type="email"
                    required
                    :class="fieldInput"
                    placeholder="noreply@yourcompany.com"
                />
                <p v-if="form.errors.from_address" :class="fieldError">{{ form.errors.from_address }}</p>
            </div>

            <!-- From Name -->
            <div>
                <label :for="fieldIdPrefix + '-3'" :class="fieldLabel">
                    {{ t('settings.email.fromName') }}
                </label>
                <input :id="fieldIdPrefix + '-3'"
                    v-model="form.from_name"
                    type="text"
                    required
                    :class="fieldInput"
                    :placeholder="t('settings.email.fromNamePlaceholder')"
                />
                <p v-if="form.errors.from_name" :class="fieldError">{{ form.errors.from_name }}</p>
            </div>

            <!-- SMTP Settings -->
            <div v-if="form.provider === 'smtp'" class="space-y-4 rounded-lg border border-border-subtle bg-surface-canvas p-4">
                <h4 class="font-medium text-text-primary">{{ t('settings.email.smtpConfig') }}</h4>

                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div>
                        <label :for="fieldIdPrefix + '-4'" :class="fieldLabel">
                            {{ t('settings.email.host') }}
                        </label>
                        <input :id="fieldIdPrefix + '-4'"
                            v-model="form.smtp.host"
                            type="text"
                            :class="fieldInput"
                            placeholder="smtp.gmail.com"
                        />
                        <p v-if="form.errors['smtp.host']" :class="fieldError">{{ form.errors['smtp.host'] }}</p>
                    </div>

                    <div>
                        <label :for="fieldIdPrefix + '-5'" :class="fieldLabel">
                            {{ t('settings.email.port') }}
                        </label>
                        <input :id="fieldIdPrefix + '-5'"
                            v-model.number="form.smtp.port"
                            type="number"
                            :class="fieldInput"
                            placeholder="587"
                        />
                        <p v-if="form.errors['smtp.port']" :class="fieldError">{{ form.errors['smtp.port'] }}</p>
                    </div>
                </div>

                <div>
                    <label :for="fieldIdPrefix + '-6'" :class="fieldLabel">
                        {{ t('settings.email.username') }}
                    </label>
                    <input :id="fieldIdPrefix + '-6'"
                        v-model="form.smtp.username"
                        type="text"
                        :class="fieldInput"
                    />
                    <p v-if="form.errors['smtp.username']" :class="fieldError">{{ form.errors['smtp.username'] }}</p>
                </div>

                <div>
                    <label :for="fieldIdPrefix + '-7'" :class="fieldLabel">
                        {{ t('settings.email.password') }}
                    </label>
                    <input :id="fieldIdPrefix + '-7'"
                        v-model="form.smtp.password"
                        type="password"
                        :class="fieldInput"
                        :placeholder="emailConfig.smtp?.password_set ? t('settings.email.secretSaved') : t('settings.email.passwordHint')"
                        autocomplete="new-password"
                    />
                    <p v-if="form.errors['smtp.password']" :class="fieldError">{{ form.errors['smtp.password'] }}</p>
                </div>

                <div>
                    <label :for="fieldIdPrefix + '-8'" :class="fieldLabel">
                        {{ t('settings.email.encryption') }}
                    </label>
                    <select
                        :id="fieldIdPrefix + '-8'"
                        v-model="form.smtp.encryption"
                        :class="fieldInput"
                        :aria-describedby="fieldIdPrefix + '-8-hint'"
                    >
                        <option value="tls">{{ t('settings.email.tls') }}</option>
                        <option value="ssl">{{ t('settings.email.ssl') }}</option>
                        <option value="none">{{ t('settings.email.none') }}</option>
                    </select>
                    <p v-if="form.errors['smtp.encryption']" :class="fieldError">{{ form.errors['smtp.encryption'] }}</p>
                    <p :id="fieldIdPrefix + '-8-hint'" class="mt-1 text-xs text-text-tertiary">
                        {{ t('settings.email.encryptionHint') }}
                    </p>
                </div>
            </div>

            <!-- Mailgun Settings -->
            <div v-if="form.provider === 'mailgun'" class="space-y-4 rounded-lg border border-border-subtle bg-surface-canvas p-4">
                <h4 class="font-medium text-text-primary">{{ t('settings.email.mailgunConfig') }}</h4>

                <div>
                    <label :for="fieldIdPrefix + '-9'" :class="fieldLabel">
                        {{ t('settings.email.domain') }}
                    </label>
                    <input :id="fieldIdPrefix + '-9'"
                        v-model="form.mailgun.domain"
                        type="text"
                        :class="fieldInput"
                        placeholder="mg.yourcompany.com"
                    />
                    <p v-if="form.errors['mailgun.domain']" :class="fieldError">{{ form.errors['mailgun.domain'] }}</p>
                </div>

                <div>
                    <label :for="fieldIdPrefix + '-10'" :class="fieldLabel">
                        {{ t('settings.email.apiSecret') }}
                    </label>
                    <input :id="fieldIdPrefix + '-10'"
                        v-model="form.mailgun.secret"
                        type="password"
                        :class="fieldInput"
                        :placeholder="emailConfig.mailgun?.secret_set ? t('settings.email.secretSaved') : 'key-...'"
                        autocomplete="new-password"
                    />
                    <p v-if="form.errors['mailgun.secret']" :class="fieldError">{{ form.errors['mailgun.secret'] }}</p>
                </div>
            </div>

            <!-- SendGrid Settings -->
            <div v-if="form.provider === 'sendgrid'" class="space-y-4 rounded-lg border border-border-subtle bg-surface-canvas p-4">
                <h4 class="font-medium text-text-primary">{{ t('settings.email.sendgridConfig') }}</h4>

                <div>
                    <label :for="fieldIdPrefix + '-11'" :class="fieldLabel">
                        {{ t('settings.email.apiKey') }}
                    </label>
                    <input :id="fieldIdPrefix + '-11'"
                        v-model="form.sendgrid.api_key"
                        type="password"
                        :class="fieldInput"
                        :placeholder="emailConfig.sendgrid?.api_key_set ? t('settings.email.secretSaved') : 'SG....'"
                        autocomplete="new-password"
                    />
                    <p v-if="form.errors['sendgrid.api_key']" :class="fieldError">{{ form.errors['sendgrid.api_key'] }}</p>
                </div>
            </div>

            <!-- Test Email -->
            <div class="border-t border-border-subtle pt-6">
                <h4 class="mb-3 font-medium text-text-primary">{{ t('settings.email.testEmail') }}</h4>
                <div class="flex gap-2">
                    <input
                        v-model="testEmailAddress"
                        type="email"
                        :aria-label="t('settings.email.testEmailAddress')"
                        placeholder="test@example.com"
                        :class="['flex-1', fieldInput]"
                    />
                    <Button
                        type="button"
                        variant="secondary"
                        :loading="sendingTest"
                        :disabled="!testEmailAddress || sendingTest"
                        @click="sendTestEmail"
                    >
                        {{ sendingTest ? t('settings.email.sending') : t('settings.email.sendTest') }}
                    </Button>
                </div>
                <div v-if="testResult" class="mt-3">
                    <Badge :variant="testResult.ok ? 'success' : 'danger'">{{ testResult.message }}</Badge>
                </div>
            </div>

            <!-- Submit Button -->
            <div class="flex justify-end border-t border-border-subtle pt-6">
                <Button
                    type="submit"
                    variant="default"
                    :loading="form.processing"
                    :disabled="form.processing"
                >
                    {{ form.processing ? t('common.saving') : t('settings.email.saveSettings') }}
                </Button>
            </div>
        </form>
    </div>
</template>
