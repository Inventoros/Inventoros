// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { parseCommand } from '../../resources/js/lib/scanning/commands.js';
import { SERIAL_REQUIRED, offersUnreadable, unreadableRequest, unreadableRetry } from '../../resources/js/lib/scanning/unreadable.js';

const url = '/scan/sessions/7/scans';
const payload = { code: 'CAM', product_id: 3, variant_id: null, serial_id: null, batch_id: null, quantity: 1 };
const refused = { outcome: 'refused', refusal_code: SERIAL_REQUIRED, message: 'Scan the serial number of CAM.' };

test('CMD:UNREADABLE parses whatever its case', () => {
    assert.deepEqual(parseCommand('CMD:UNREADABLE'), { name: 'unreadable', value: null });
    assert.deepEqual(parseCommand(' cmd:unreadable '), { name: 'unreadable', value: null });
    assert.equal(parseCommand('CMD:UNREADABLE:1'), null);
});

test('only a serial_required refusal leaves a scan to resend', () => {
    assert.deepEqual(unreadableRetry(refused, url, payload), { url, payload });
    assert.equal(unreadableRetry({ ...refused, refusal_code: undefined }, url, payload), null);
    assert.equal(unreadableRetry({ outcome: 'refused', refusal_code: 'other' }, url, payload), null);
    assert.equal(unreadableRetry({ outcome: 'recorded' }, url, payload), null);
    assert.equal(unreadableRetry(null, url, payload), null);
    assert.equal(unreadableRetry(undefined, url, payload), null);
});

test('a refused scan of more than one unit is not offered (one unit per override)', () => {
    assert.equal(unreadableRetry(refused, url, { ...payload, quantity: 2 }), null);
    assert.deepEqual(unreadableRetry(refused, url, { ...payload, quantity: undefined }), { url, payload: { ...payload, quantity: undefined } });
});

test('Unreadable is offered only after that refusal, to a user who may use it', () => {
    const retry = unreadableRetry(refused, url, payload);
    assert.equal(offersUnreadable(retry, true), true);
    assert.equal(offersUnreadable(retry, false), false);
    assert.equal(offersUnreadable(null, true), false);
    assert.equal(offersUnreadable(unreadableRetry({ outcome: 'refused' }, url, payload), true), false);
});

test('the resend is the refused scan with the flag, under a different key', () => {
    const retry = unreadableRetry(refused, url, payload);
    const request = unreadableRequest(retry);
    assert.equal(request.url, url);
    assert.deepEqual(request.payload, { ...payload, serial_unreadable: true });
    // The sender keys a scan by its url and payload: a different key gets a
    // new client id, so the server does not answer with the cached refusal.
    assert.notEqual(JSON.stringify([request.url, request.payload]), JSON.stringify([url, payload]));
    // The refused payload itself is left as it was.
    assert.equal('serial_unreadable' in payload, false);
});
