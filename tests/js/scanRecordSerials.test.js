// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { completePayload, offersRecordSerials, recordedSerialText, resolveSerialError, resolveSerialPayload } from '../../resources/js/lib/scanning/recordSerials.js';

const open = (record) => ({ workflow: 'verify', status: 'open', reference: { type: 'order', id: 1 }, record_serials: record });

test('Record scanned serials is offered only for free serials the user may record', () => {
    assert.equal(offersRecordSerials(open({ free: 1, allowed: true })), true);
    assert.equal(offersRecordSerials(open({ free: 0, allowed: true })), false);
    assert.equal(offersRecordSerials(open({ free: 2, allowed: false })), false);
    assert.equal(offersRecordSerials(open(undefined)), false);
    assert.equal(offersRecordSerials({ ...open({ free: 1, allowed: true }), status: 'completed' }), false);
    assert.equal(offersRecordSerials({ ...open({ free: 1, allowed: true }), workflow: 'pick' }), false);
    assert.equal(offersRecordSerials(null), false);
});

test('plain Done sends nothing, so Verify stays read-only', () => {
    assert.deepEqual(completePayload(false), {});
    assert.deepEqual(completePayload(undefined), {});
    assert.deepEqual(completePayload(true), { record_serials: true });
});

test('a recorded serial names the one it replaced, when there was one', () => {
    const t = (key, values) => `${key}:${JSON.stringify(values)}`;
    assert.equal(recordedSerialText(t, { serial: 'CAM-2', replaced: 'CAM-1' }), 'scanStation.station.recordedSerial:{"serial":"CAM-2","replaced":"CAM-1"}');
    assert.equal(recordedSerialText(t, { serial: 'CAM-2', replaced: null }), 'scanStation.station.recordedSerialAssigned:{"serial":"CAM-2"}');
});

test('Record serial sends the trimmed serial number with the form\'s client id, or nothing', () => {
    assert.deepEqual(resolveSerialPayload('  CAM-1 ', 'r-1'), { serial: 'CAM-1', client_id: 'r-1' });
    assert.equal(resolveSerialPayload('   ', 'r-1'), null);
    assert.equal(resolveSerialPayload(null, 'r-1'), null);
});

test('a refused Record serial shows the refused scan\'s message, else the server\'s', () => {
    assert.equal(resolveSerialError({ data: { scan: { message: 'Refused.' }, message: 'Other' } }), 'Refused.');
    assert.equal(resolveSerialError({ data: { message: 'Forbidden.' } }), 'Forbidden.');
    assert.equal(resolveSerialError(undefined), null);
});
