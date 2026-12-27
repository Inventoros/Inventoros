// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { toneFor, undoTarget } from '../../resources/js/lib/scanning/history.js';

const scan = (id, extra = {}) => ({ id, action: 'adjust', outcome: 'applied', undoable: true, undone: false, undo_pending: false, ...extra });

test('a newest held adjustment is the target and is refused, not skipped', () => {
    const held = scan(3, { outcome: 'held', undoable: false });
    const result = undoTarget([held, scan(2)]);
    assert.equal(result.scan.id, 3);
    assert.equal(result.refusal, 'held');
});

test('a newest scan with an undo pending is refused as pending', () => {
    const result = undoTarget([scan(3, { undoable: false, undo_pending: true }), scan(2)]);
    assert.equal(result.scan.id, 3);
    assert.equal(result.refusal, 'pending');
});

test('an undone newest scan is skipped for the older applied one', () => {
    const result = undoTarget([scan(3, { undone: true, undoable: false }), scan(2)]);
    assert.equal(result.scan.id, 2);
    assert.equal(result.refusal, null);
});

test('only lookups and refusals leave nothing to undo', () => {
    const result = undoTarget([scan(3, { outcome: 'refused', undoable: false }), scan(2, { action: 'lookup', outcome: 'lookup', undoable: false })]);
    assert.deepEqual(result, { scan: null, refusal: 'nothing' });
    assert.deepEqual(undoTarget([]), { scan: null, refusal: 'nothing' });
});

test('an undo scan on top is skipped', () => {
    const result = undoTarget([scan(4, { action: 'undo', undoable: false }), scan(3)]);
    assert.equal(result.scan.id, 3);
    assert.equal(result.refusal, null);
});

test('an applied scan that is not undoable is refused as not undoable', () => {
    const result = undoTarget([scan(3, { undoable: false }), scan(2)]);
    assert.equal(result.scan.id, 3);
    assert.equal(result.refusal, 'not_undoable');
});

test('tones follow the outcome, so a retried refusal is an error', () => {
    assert.equal(toneFor('refused'), 'error');
    assert.equal(toneFor('applied'), 'success');
    assert.equal(toneFor('held'), 'held');
    assert.equal(toneFor('recorded'), 'recorded');
    assert.equal(toneFor('lookup'), 'info');
});
