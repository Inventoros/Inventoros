// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { openedFeedback } from '../../resources/js/lib/scanning/opened.js';

test('an opened document confirms with its label and the next prompt', () => {
    assert.deepEqual(openedFeedback({ label: 'ORD-1', prompt: 'Scan the location.', hold: null, abandonHint: 'Scan Abandon.' }), {
        kind: 'success',
        text: 'ORD-1. Scan the location.',
    });
});

test('a reopened pick on a held order says why, with the error tone, instead of the prompt', () => {
    assert.deepEqual(
        openedFeedback({
            label: 'ORD-1',
            prompt: 'Scan the location.',
            hold: 'ORD-1 has items on backorder and cannot ship until all stock arrives.',
            abandonHint: 'Scan Abandon to discard this pick and release its units.',
        }),
        {
            kind: 'error',
            text: 'ORD-1 has items on backorder and cannot ship until all stock arrives. Scan Abandon to discard this pick and release its units.',
        },
    );
});

test('an empty or missing hold counts as none', () => {
    for (const hold of [undefined, null, '']) {
        assert.equal(openedFeedback({ label: 'ORD-1', prompt: 'Next.', hold, abandonHint: 'x' }).kind, 'success');
    }
});
