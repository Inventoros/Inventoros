// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { BACKOFF_MS, createSender } from '../../resources/js/lib/scanning/sender.js';

const networkError = () => Object.assign(new Error('Network Error'), { response: undefined });
const httpError = (status, data = {}) => Object.assign(new Error(`HTTP ${status}`), { response: { status, data } });

function harness({ results, refreshes = [] }) {
    const calls = { ids: [], sleeps: [], refresh: 0 };
    let i = 0;
    let r = 0;
    const sender = createSender({
        post: async (id) => {
            calls.ids.push(id);
            const next = results[i++];
            if (next instanceof Error) throw next;
            return next;
        },
        refresh: async () => {
            calls.refresh++;
            const next = refreshes[r++];
            if (next instanceof Error) throw next;
        },
        sleep: async (ms) => calls.sleeps.push(ms),
        newId: (() => {
            let n = 0;
            return () => `id-${++n}`;
        })(),
    });
    return { sender, calls };
}

test('retries wait with a growing backoff instead of resending instantly', async () => {
    const { sender, calls } = harness({ results: [networkError(), networkError(), { ok: 1 }] });
    const data = await sender.send('scan-a');
    assert.deepEqual(data, { ok: 1 });
    assert.deepEqual(calls.sleeps, BACKOFF_MS.slice(0, 2));
    assert.ok(BACKOFF_MS.every((ms, n) => ms > 0 && (n === 0 || ms > BACKOFF_MS[n - 1])));
});

test('every retry of one scan carries the same client id', async () => {
    const { sender, calls } = harness({ results: [networkError(), networkError(), { ok: 1 }] });
    await sender.send('scan-a');
    assert.deepEqual(calls.ids, ['id-1', 'id-1', 'id-1']);
});

test('a resend of the same pending scan after a total network failure reuses the id', async () => {
    const failures = BACKOFF_MS.length + 1;
    const { sender, calls } = harness({
        results: [...Array.from({ length: failures }, networkError), { ok: 1 }],
    });
    await assert.rejects(() => sender.send('scan-a'));
    await sender.send('scan-a');
    assert.equal(new Set(calls.ids).size, 1);
    assert.equal(calls.ids.length, failures + 1);
});

test('a new scan gets a new id once the previous one succeeded', async () => {
    const { sender, calls } = harness({ results: [{ ok: 1 }, { ok: 2 }] });
    await sender.send('scan-a');
    await sender.send('scan-a');
    assert.deepEqual(calls.ids, ['id-1', 'id-2']);
});

test('a 422 that carries a scan completes the request and frees the id', async () => {
    const { sender, calls } = harness({ results: [httpError(422, { scan: { outcome: 'refused' } }), { ok: 1 }] });
    const data = await sender.send('scan-a');
    assert.equal(data.scan.outcome, 'refused');
    await sender.send('scan-a');
    assert.deepEqual(calls.ids, ['id-1', 'id-2']);
});

test('other http errors keep the id so a resend of the same scan stays safe', async () => {
    const { sender, calls } = harness({ results: [httpError(500), { ok: 1 }] });
    await assert.rejects(() => sender.send('scan-a'));
    await sender.send('scan-a');
    assert.deepEqual(calls.ids, ['id-1', 'id-1']);
    assert.deepEqual(calls.sleeps, []);
});

test('a changed pending scan does not reuse the old id', async () => {
    const { sender, calls } = harness({ results: [httpError(500), { ok: 1 }] });
    await assert.rejects(() => sender.send('scan-a'));
    await sender.send('scan-b');
    assert.deepEqual(calls.ids, ['id-1', 'id-2']);
});

test('after a network failure the session is refetched before the failure is reported', async () => {
    const failures = BACKOFF_MS.length + 1;
    const { sender, calls } = harness({ results: Array.from({ length: failures }, networkError) });
    await assert.rejects(() => sender.send('scan-a'));
    assert.equal(calls.refresh, 1);
    assert.equal(calls.ids.length, failures);
});

test('a resend is blocked until the session refetch succeeds', async () => {
    const failures = BACKOFF_MS.length + 1;
    const { sender, calls } = harness({
        results: [...Array.from({ length: failures }, networkError), { ok: 1 }],
        refreshes: [networkError(), networkError(), undefined],
    });
    await assert.rejects(() => sender.send('scan-a'));
    const sent = calls.ids.length;
    await assert.rejects(() => sender.send('scan-a'));
    assert.equal(calls.ids.length, sent, 'nothing was posted while the refetch kept failing');
    await sender.send('scan-a');
    assert.equal(calls.ids.length, sent + 1);
    assert.equal(new Set(calls.ids).size, 1);
});
