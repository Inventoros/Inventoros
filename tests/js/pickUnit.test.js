// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { pickUnit } from '../../resources/js/lib/scanning/pickUnit.js';

const serial = { id: 3, serial_number: 'CAM-1' };
const batch = { id: 4, batch_number: 'B1' };

test('a serial line takes the serial and waits for one when none was scanned', () => {
    assert.deepEqual(pickUnit({ serial, batch }, 'serial'), { serial, batch: null, awaitUnit: null });
    assert.deepEqual(pickUnit({ batch }, 'serial'), { serial: null, batch: null, awaitUnit: 'serial' });
});

test('a batch line takes the lot and waits for one when none was scanned', () => {
    assert.deepEqual(pickUnit({ serial, batch }, 'batch'), { serial: null, batch, awaitUnit: null });
    assert.deepEqual(pickUnit({ serial }, 'batch'), { serial: null, batch: null, awaitUnit: 'batch' });
});

test('with no known tracking the scanned serial or lot is passed on for the server to use', () => {
    assert.deepEqual(pickUnit({ serial }, null), { serial, batch: null, awaitUnit: null });
    assert.deepEqual(pickUnit({ batch }, null), { serial: null, batch, awaitUnit: null });
    assert.deepEqual(pickUnit({}, null), { serial: null, batch: null, awaitUnit: null });
});
