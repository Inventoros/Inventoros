// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { canWithdrawRequest, followHandOff, followRun, requestWasCutOff, runFinished, runInterrupted, GIVE_UP_MS, PICKUP_MS, POLL_INTERVAL_MS } from '../../resources/js/lib/updateStatusPoller.js';

const SERVER_TIME = '2026-12-30T10:00:00+00:00';
const aborted = () => Object.assign(new Error('timeout of 600000ms exceeded'), { code: 'ECONNABORTED' });
const httpError = (status, data = {}) => Object.assign(new Error(`HTTP ${status}`), { response: { status, data } });
const never = () => new Promise(() => {});

// A clock moved on by the injected sleep, and a status endpoint answering
// from a list (the last answer repeats).
function harness({ send, statuses }) {
    let clock = 0;
    const calls = { status: 0, bypass: 0, sleeps: [], progress: [] };

    const run = followRun({
        send,
        getStatus: async () => {
            const next = statuses[Math.min(calls.status++, statuses.length - 1)];
            if (next instanceof Error) throw next;
            return { data: next };
        },
        openBypass: async () => {
            calls.bypass++;
        },
        sleep: async (ms) => {
            calls.sleeps.push(ms);
            clock += ms;
        },
        now: () => clock,
        serverTime: SERVER_TIME,
        onProgress: (lines) => calls.progress.push(lines.map((line) => line.message)),
    });

    return { run, calls };
}

const running = (lines = []) => ({ running: true, record: { phase: 'install' }, progress: lines.map((message) => ({ at: null, message })), last_result: null });
const finished = (result) => ({ running: false, record: null, progress: [], last_result: result });
const result = (startedAt, extra = {}) => ({ operation: 'update', success: true, message: 'Update completed successfully', started_at: startedAt, ...extra });

test('a POST cut off with ECONNABORTED keeps polling and shows the result from the status', async () => {
    const { run, calls } = harness({
        send: async () => {
            throw aborted();
        },
        statuses: [running(['Creating backup...']), running(['Creating backup...', 'Running database migrations...']), finished(result('2026-12-30T10:00:01+00:00', { to_version: '3.3.0' }))],
    });

    const outcome = await run;

    assert.equal(outcome.outcome, 'status');
    assert.equal(outcome.result.success, true);
    assert.equal(outcome.result.to_version, '3.3.0');
    assert.equal(calls.status, 3);
    assert.deepEqual(calls.progress[1], ['Creating backup...', 'Running database migrations...']);
    assert.ok(calls.sleeps.every((ms) => ms === POLL_INTERVAL_MS));
});

test('no response, 502 and 504 are cut-off requests; a 500 or 422 is a real answer', () => {
    assert.equal(requestWasCutOff(aborted()), true);
    assert.equal(requestWasCutOff(new Error('Network Error')), true);
    for (const status of [502, 503, 504]) {
        assert.equal(requestWasCutOff(httpError(status)), true);
    }
    assert.equal(requestWasCutOff(httpError(500)), false);
    assert.equal(requestWasCutOff(httpError(422)), false);
});

test('a 503 from maintenance mode opens the bypass link exactly once, then polling goes on', async () => {
    const { run, calls } = harness({
        send: never,
        statuses: [httpError(503), httpError(503), httpError(503), running(), finished(result('2026-12-30T10:00:05+00:00'))],
    });

    const outcome = await run;

    assert.equal(outcome.outcome, 'status');
    assert.equal(calls.bypass, 1);
});

test('the result of an earlier run is ignored until this run has its own', async () => {
    const { run, calls } = harness({
        send: never,
        statuses: [
            finished(result('2026-12-30T09:00:00+00:00', { success: false })),
            running(),
            finished(result('2026-12-30T10:00:00+00:00')),
        ],
    });

    const outcome = await run;

    assert.equal(calls.status, 3);
    assert.equal(outcome.result.success, true);
});

test('the POST answer wins when it arrives', async () => {
    const { run, calls } = harness({
        send: async () => ({ data: { success: false, message: 'Update failed: bad package', error: 'bad package' } }),
        statuses: [running()],
    });

    const outcome = await run;

    assert.equal(outcome.outcome, 'response');
    assert.equal(outcome.result.message, 'Update failed: bad package');
    assert.equal(calls.status, 0);
});

test('a POST that fails with a real error is reported, not followed', async () => {
    const { run } = harness({
        send: async () => {
            throw httpError(500, { message: 'Server Error' });
        },
        statuses: [running()],
    });

    await assert.rejects(run, (error) => error.response.status === 500);
});

test('without an outcome the page gives up after thirty minutes', async () => {
    const { run, calls } = harness({ send: never, statuses: [running()] });

    const outcome = await run;

    assert.equal(outcome.outcome, 'timeout');
    assert.equal(calls.sleeps.reduce((total, ms) => total + ms, 0), GIVE_UP_MS);
});

test('a run is finished only when nothing runs and its result is not older than the request', () => {
    assert.equal(runFinished(finished(result(SERVER_TIME)), SERVER_TIME), true);
    assert.equal(runFinished(finished(result('2026-12-30T09:59:59+00:00')), SERVER_TIME), false);
    assert.equal(runFinished({ ...finished(result(SERVER_TIME)), running: true }, SERVER_TIME), false);
    assert.equal(runFinished(finished(null), SERVER_TIME), false);
});

// An update handed to the scheduler: the status shows the request until the
// scheduler picks it up.
const requested = () => ({ running: false, record: { phase: 'requested', age_seconds: 1 }, progress: [], last_result: null });

function handOff({ statuses, withdrawAnswer }) {
    let clock = 0;
    const calls = { status: 0, withdraw: 0 };
    const run = followHandOff({
        getStatus: async () => ({ data: statuses[Math.min(calls.status++, statuses.length - 1)] }),
        openBypass: async () => {},
        sleep: async (ms) => {
            clock += ms;
        },
        now: () => clock,
        serverTime: SERVER_TIME,
        withdraw: async () => {
            calls.withdraw++;
            return withdrawAnswer;
        },
    });

    return { run, calls };
}

test('a request picked up by the scheduler is followed to its result', async () => {
    const { run, calls } = handOff({ statuses: [requested(), running(), finished(result('2026-12-30T10:01:00+00:00'))] });

    const outcome = await run;

    assert.equal(outcome.outcome, 'status');
    assert.equal(calls.withdraw, 0);
});

test('a request still waiting after three minutes is withdrawn so the page can run it itself', async () => {
    const { run, calls } = handOff({ statuses: [requested()], withdrawAnswer: { success: true, withdrawn: true } });

    const outcome = await run;

    assert.equal(outcome.outcome, 'withdrawn');
    assert.equal(calls.withdraw, 1);
    assert.equal(calls.status, PICKUP_MS / POLL_INTERVAL_MS);
});

test('a withdrawal refused because the scheduler started meanwhile keeps following', async () => {
    const statuses = [...Array(PICKUP_MS / POLL_INTERVAL_MS).fill(requested()), running(), finished(result('2026-12-30T10:04:00+00:00'))];
    const { run, calls } = handOff({ statuses, withdrawAnswer: { success: true, withdrawn: false } });

    const outcome = await run;

    assert.equal(calls.withdraw, 1);
    assert.equal(outcome.outcome, 'status');
    assert.equal(outcome.result.success, true);
});

test('a waiting request can be withdrawn by hand once the pickup window has passed', () => {
    assert.equal(canWithdrawRequest(null), false);
    assert.equal(canWithdrawRequest({ age_seconds: 179, pickup_seconds: 180 }), false);
    assert.equal(canWithdrawRequest({ age_seconds: 180, pickup_seconds: 180 }), true);
    // The page has been open a while since the age was read.
    assert.equal(canWithdrawRequest({ age_seconds: 170, pickup_seconds: 180 }, 10_000), true);
});

test('a request the scheduler could not start for want of its secret is run by the page instead', async () => {
    const failed = { ...result('2026-12-30T10:01:00+00:00'), success: false, error: 'request_secret_missing' };
    const { run, calls } = handOff({ statuses: [requested(), finished(failed)] });

    const outcome = await run;

    assert.equal(outcome.outcome, 'withdrawn');
    assert.equal(calls.withdraw, 0);
});

test('503s that go on after the bypass link was opened (a proxy 503 used it up early) open it again', async () => {
    const { run, calls } = harness({
        send: never,
        statuses: [...Array(5).fill(httpError(503)), finished(result('2026-12-30T10:00:30+00:00'))],
    });

    await run;

    // The first 503, then again after 3 more in a row.
    assert.equal(calls.bypass, 2);
});

test('progress lines of an earlier run are not shown', async () => {
    const lines = (...entries) => entries.map(([at, message]) => ({ at, message }));
    const { run, calls } = harness({
        send: never,
        statuses: [
            { running: false, record: null, progress: lines(['2026-12-30T09:00:00+00:00', 'Update completed successfully!']), last_result: null },
            { running: true, record: { phase: 'backup' }, progress: lines(['2026-12-30T10:00:01+00:00', 'Starting update process...']), last_result: null },
            finished(result('2026-12-30T10:00:01+00:00')),
        ],
    });

    await run;

    assert.deepEqual(calls.progress[0], []);
    assert.deepEqual(calls.progress[1], ['Starting update process...']);
});

// The record of a run started at `startedAt` whose process is gone: the
// server found the run lock free (status.interrupted).
const dead = (startedAt = '2026-12-30T10:00:02+00:00') => ({ running: false, interrupted: true, record: { phase: 'install', started_at: startedAt }, progress: [], last_result: null });

test('a run whose process died is reported after two polls, not after thirty minutes', async () => {
    const { run, calls } = harness({ send: never, statuses: [running(), dead(), dead()] });

    const outcome = await run;

    assert.equal(outcome.outcome, 'interrupted');
    assert.equal(outcome.result.record.phase, 'install');
    assert.equal(calls.status, 3);
});

test('one poll that finds the run lock free is not enough', async () => {
    // Between taking the lock and writing the record, or finishing and
    // recording the result, a single poll can see a free lock.
    const { run } = harness({ send: never, statuses: [dead(), running(), dead(), finished(result('2026-12-30T10:00:09+00:00'))] });

    const outcome = await run;

    assert.equal(outcome.outcome, 'status');
});

test('the dead record of an earlier run does not end this one', async () => {
    const { run } = harness({ send: never, statuses: [dead('2026-12-30T09:00:00+00:00'), dead('2026-12-30T09:00:00+00:00'), running(), finished(result('2026-12-30T10:00:09+00:00'))] });

    const outcome = await run;

    assert.equal(outcome.outcome, 'status');
});

test('a run handed to the scheduler that died is reported too', async () => {
    const { run, calls } = handOff({ statuses: [requested(), running(), dead('2026-12-30T10:01:00+00:00'), dead('2026-12-30T10:01:00+00:00')] });

    const outcome = await run;

    assert.equal(outcome.outcome, 'interrupted');
    assert.equal(calls.withdraw, 0);
});

test('only a server that says the run lock is free can mark a run interrupted', () => {
    // A server without the field, or where locking does not work, never does.
    assert.equal(runInterrupted({ running: false, record: { started_at: '2026-12-30T10:00:02+00:00' } }, SERVER_TIME), false);
    assert.equal(runInterrupted({ running: false, interrupted: false, record: { started_at: '2026-12-30T10:00:02+00:00' } }, SERVER_TIME), false);
    assert.equal(runInterrupted(dead(), SERVER_TIME), true);
    assert.equal(runInterrupted({ ...dead(), running: true }, SERVER_TIME), false);
    assert.equal(runInterrupted({ ...dead(), record: {} }, SERVER_TIME), false);
});

test('the Updates page reports a stopped run and reloads its record so Recover shows', () => {
    const page = readFileSync(join(import.meta.dirname, '..', '..', 'resources', 'js', 'Pages', 'Admin', 'Update', 'Index.vue'), 'utf8');
    assert.match(page, /if \(outcome === 'interrupted'\) \{\s*router\.reload\(\{ only: \['interruptedUpdate'\] \}\);\s*return \{ success: false, message: t\('admin\.update\.runStopped'\) \};/);
});
