// Runs with Node's built-in test runner: `npm run test:js`.
//
// A field the server validates must show its validation error on the page,
// or a refused save looks like a save that did nothing: the button stops
// spinning and the user never learns which field was wrong. For every
// useForm({...}) in a component, each field's error has to be rendered
// (form.errors.field, form.errors[`field.${i}`], fieldErrorAttrs('field')),
// or the whole error bag has to be shown
// (a v-for over form.errors, ActionError, FormErrorSummary).
//
// Checkbox fields (a boolean start value) are skipped: they cannot fail.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fieldsWithoutErrors } from './support/formFields.js';

const root = join(import.meta.dirname, '..', '..', 'resources', 'js');

// file -> fields whose error is shown some other way, with the reason.
const EXEMPT = {
    // The server reports a bad token or recovery code under `email` / `code`.
    'Pages/Auth/ResetPassword.vue': ['form.token'],
    'Pages/Portal/Auth/ResetPassword.vue': ['form.token'],
    'Pages/Auth/TwoFactorChallenge.vue': ['form.recovery_code'],
    // Plugin-owned fields: the plugin's own components render their errors.
    'Pages/Customers/Create.vue': ['form.plugin_fields'],
    'Pages/Customers/Edit.vue': ['form.plugin_fields'],
    // Posted with fetch(); the page shows the installer's own error message.
    'Pages/Install/Admin.vue': ['form.organization_name', 'form.admin_name', 'form.admin_email', 'form.admin_password', 'form.admin_password_confirmation'],
    'Pages/Install/Database.vue': ['form.driver', 'form.host', 'form.port', 'form.database', 'form.username', 'form.password'],
    // A GET filter form: nothing is validated.
    'Pages/Stock/Index.vue': ['form.search', 'form.warehouse_id', 'form.location_id', 'form.out_of_stock', 'form.include_zero', 'form.sort_by', 'form.sort_dir'],
    // Set by the page, not typed: the order the return is for, the kind of payment.
    'Pages/Returns/Create.vue': ['form.order_id'],
    'Pages/Orders/Show.vue': ['paymentForm.type'],
};

// Pages still to fix; each entry leaves this list with its fix.
const PENDING = {
    'Pages/Admin/Roles/Create.vue': ['form.permission_set_ids'],
    'Pages/Orders/Show.vue': ['paymentForm.notes'],
    'Pages/Plugins/Index.vue': ['uploadForm.plugin'],
    'Pages/PurchaseOrders/Edit.vue': ['form.shipping'],
    'Pages/Reports/Builder/Create.vue': ['form.description', 'form.filters', 'form.sort', 'form.chart_type', 'form.chart_field'],
    'Pages/Reports/Builder/Edit.vue': ['form.description', 'form.filters', 'form.sort', 'form.chart_type', 'form.chart_field'],
    'Pages/Settings/Partials/EmailConfiguration.vue': ['form.provider', 'form.mailgun', 'form.sendgrid'],
    'Pages/Settings/Shipping.vue': ['form.default_parcel'],
};

function vueFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return vueFiles(path);
        return name.endsWith('.vue') ? [path] : [];
    });
}

test('the scanner finds fields whose error is never shown', () => {
    const missing = fieldsWithoutErrors(`
<script setup>
const form = useForm({ name: '', city: props.city || '', active: true, notes: '' });
const other = useForm({ reason: '' });
</script>
<template>
    <p v-if="form.errors.name">{{ form.errors.name }}</p>
    <textarea v-bind="fieldErrorAttrs('notes')" />
    <ActionError :errors="other.errors" />
</template>`);
    assert.deepEqual(missing, [{ form: 'form', field: 'city' }]);
});

test('every validated form field shows its error', () => {
    const offenders = [];
    for (const file of vueFiles(root)) {
        const name = relative(root, file).split('\\').join('/');
        const skip = new Set([...(EXEMPT[name] || []), ...(PENDING[name] || [])]);
        for (const { form, field } of fieldsWithoutErrors(readFileSync(file, 'utf8'))) {
            if (!skip.has(`${form}.${field}`)) offenders.push(`${name}: ${form}.${field}`);
        }
    }
    assert.deepEqual(offenders, []);
});
