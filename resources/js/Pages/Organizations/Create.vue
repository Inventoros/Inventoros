<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import CurrencySelect from '@/Components/CurrencySelect.vue';
import PluginSlot from '@/Components/PluginSlot.vue';
import Card from '@/Components/ui/Card.vue';
import FormActions from '@/Components/ui/FormActions.vue';
import FormErrorSummary from '@/Components/ui/FormErrorSummary.vue';
import Input from '@/Components/ui/Input.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import { useCurrency } from '@/composables/useCurrency';

const props = defineProps({
    timezone: { type: String, required: true },
    timezones: { type: Array, required: true },
    pluginComponents: Object,
});
const { t } = useI18n();
const { organizationCurrency } = useCurrency();
const form = useForm({
    name: '',
    currency: organizationCurrency.value,
    timezone: props.timezone,
    create_warehouse: true,
    warehouse_name: t('organizations.create.mainWarehouse'),
    plugins: {},
});

const errors = ref(null);
const targets = {
    name: 'name', currency: 'currency', timezone: 'timezone',
    create_warehouse: 'create_warehouse', warehouse_name: 'warehouse_name',
};
function submit() {
    form.post(route('organizations.store'), { onError: () => nextTick(() => errors.value?.focus()) });
}
const fieldLabel = 'mb-1 block text-sm font-medium text-text-secondary';
const selectClass = 'h-9 w-full rounded-md border border-border-subtle bg-surface-canvas px-3 text-sm text-text-primary ds-focus-ring';
</script>

<template>
    <Head :title="t('organizations.create.title')" />
    <AppLayout>
        <PageHeader :title="t('organizations.create.title')" />
        <form class="mt-6 max-w-2xl space-y-4" @submit.prevent="submit">
            <FormErrorSummary ref="errors" :errors="form.errors" :targets="targets" />
            <Card>
                <div class="space-y-5">
                    <div>
                        <label for="name" :class="fieldLabel">{{ t('settings.organization.orgName') }}</label>
                        <Input id="name" v-model="form.name" required maxlength="255" :invalid="!!form.errors.name" />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="currency" :class="fieldLabel">{{ t('common.currency') }}</label>
                            <CurrencySelect id="currency" v-model="form.currency" required :class="selectClass" :aria-invalid="!!form.errors.currency" />
                        </div>
                        <div>
                            <label for="timezone" :class="fieldLabel">{{ t('settings.organization.timezone') }}</label>
                            <select id="timezone" v-model="form.timezone" required :class="selectClass" :aria-invalid="!!form.errors.timezone">
                                <option v-for="zone in timezones" :key="zone" :value="zone">{{ zone }}</option>
                            </select>
                        </div>
                    </div>
                    <div class="space-y-3 border-t border-border-subtle pt-5">
                        <label class="flex items-center gap-2 text-sm font-medium text-text-primary">
                            <input id="create_warehouse" v-model="form.create_warehouse" type="checkbox" class="rounded border-border-subtle ds-focus-ring" />
                            {{ t('organizations.create.firstWarehouse') }}
                        </label>
                        <div v-if="form.create_warehouse">
                            <label for="warehouse_name" :class="fieldLabel">{{ t('warehouses.fields.name') }}</label>
                            <Input id="warehouse_name" v-model="form.warehouse_name" required maxlength="255" :invalid="!!form.errors.warehouse_name" />
                        </div>
                    </div>
                </div>
            </Card>
            <PluginSlot slot="before-submit" :components="pluginComponents?.beforeSubmit" :context="{ form }" />
            <FormActions :label="t('organizations.create.title')" :cancel-href="route('dashboard')" :processing="form.processing" />
        </form>
    </AppLayout>
</template>
