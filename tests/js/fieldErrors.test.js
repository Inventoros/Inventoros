// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fieldErrors } from '../../resources/js/lib/fieldErrors.js';

test('nested errors of a field are collected', () => {
    const errors = {
        name: 'The name field is required.',
        'filters.0.value': 'The filters.0.value field must be a string.',
        'filters.1.field': 'The filters.1.field field is required.',
        'sort.direction': 'The selected sort.direction is invalid.',
        filtersExtra: 'not a filters error',
    };
    assert.deepEqual(fieldErrors(errors, 'filters'), [
        'The filters.0.value field must be a string.',
        'The filters.1.field field is required.',
    ]);
    assert.deepEqual(fieldErrors(errors, 'sort'), ['The selected sort.direction is invalid.']);
    assert.deepEqual(fieldErrors(errors, 'chart_type'), []);
});

test('a message repeated for several rows is shown once', () => {
    assert.deepEqual(fieldErrors({ 'role_ids.0': 'Invalid role.', 'role_ids.1': 'Invalid role.', role_ids: ['Too many.'] }, 'role_ids'), ['Invalid role.', 'Too many.']);
    assert.deepEqual(fieldErrors(null, 'x'), []);
});
