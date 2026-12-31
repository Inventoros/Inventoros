// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { isZipFile } from '../../resources/js/lib/pluginUpload.js';

test('a ZIP is recognised whatever the case of its extension', () => {
    assert.equal(isZipFile({ name: 'acme-plugin.zip' }), true);
    assert.equal(isZipFile({ name: 'ACME-PLUGIN.ZIP' }), true);
    assert.equal(isZipFile({ name: 'acme-plugin.tar.gz' }), false);
    assert.equal(isZipFile({ name: 'zip' }), false);
    assert.equal(isZipFile(undefined), false);
});
