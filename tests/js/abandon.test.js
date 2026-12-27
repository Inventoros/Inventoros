// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { abandonStep, cancelAction, isAbandonable, unitsOnLines } from '../../resources/js/lib/scanning/abandon.js';

const open = { status: 'open', reference: { label: 'SO-1' } };

test('only an open pick, verify or count session on a document can be abandoned', () => {
    assert.equal(isAbandonable(open, 'pick'), true);
    assert.equal(isAbandonable(open, 'verify'), true);
    assert.equal(isAbandonable(open, 'count'), true);
    assert.equal(isAbandonable(open, 'adjust'), false);
    assert.equal(isAbandonable({ status: 'open', reference: null }, 'pick'), false);
    assert.equal(isAbandonable({ ...open, status: 'completed' }, 'pick'), false);
    assert.equal(isAbandonable(null, 'pick'), false);
});

test('Esc with nothing pending in a document session says so and makes no request', () => {
    assert.equal(cancelAction({ hadPending: true, abandonable: true }), 'drop');
    assert.equal(cancelAction({ hadPending: false, abandonable: true }), 'nothing');
    assert.equal(cancelAction({ hadPending: false, abandonable: false }), 'home');
});

test('the first Abandon arms, the second discards', () => {
    const first = abandonStep(null, 7, 'abandon');
    assert.deepEqual(first, { armed: 7, action: 'arm' });
    assert.deepEqual(abandonStep(first.armed, 7, 'abandon'), { armed: null, action: 'discard' });
});

test('any other input disarms; Esc while armed says kept', () => {
    assert.deepEqual(abandonStep(7, 7, 'other'), { armed: null, action: null });
    assert.deepEqual(abandonStep(7, 7, 'cancel'), { armed: null, action: 'kept' });
    assert.deepEqual(abandonStep(null, 7, 'cancel'), { armed: null, action: null });
    // Abandon, then a scan, then Abandon: armed again, not discarded.
    const scanned = abandonStep(7, 7, 'other');
    assert.deepEqual(abandonStep(scanned.armed, 7, 'abandon'), { armed: 7, action: 'arm' });
});

test('arming is per session', () => {
    assert.deepEqual(abandonStep(7, 8, 'abandon'), { armed: 8, action: 'arm' });
    assert.deepEqual(abandonStep(7, 8, 'cancel'), { armed: null, action: null });
});

test('units are the sum of line quantities', () => {
    assert.equal(unitsOnLines([{ quantity: 3 }, { quantity: 5 }, { quantity: 0 }]), 8);
    assert.equal(unitsOnLines(undefined), 0);
});
