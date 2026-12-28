// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRunGuard, createScannerLifecycle, fallbackStopSteps, isInterruptedPlay, playbackStarted } from '../../resources/js/lib/scanning/lifecycle.js';

test('an open and a close run the camera once and stop it once', () => {
    const camera = createScannerLifecycle();

    assert.equal(camera.begin(), true);
    assert.equal(camera.startSucceeded(), 'keep');
    assert.equal(camera.state, 'running');
    assert.equal(camera.requestStop(), 'stop');
    assert.equal(camera.stopFinished(), false);
    assert.equal(camera.state, 'idle');
});

test('a close while the camera is starting stops it once the start resolves', () => {
    const camera = createScannerLifecycle();

    camera.begin();
    // Nothing to stop yet: the start has not given us a camera.
    assert.equal(camera.requestStop(), 'later');
    // The start resolves: the caller stops the stream instead of keeping it.
    assert.equal(camera.startSucceeded(), 'stop');
    assert.equal(camera.state, 'stopping');
    assert.equal(camera.stopFinished(), false);
    assert.equal(camera.state, 'idle');
});

test('a start that fails after a close is not reported as an error', () => {
    const camera = createScannerLifecycle();

    camera.begin();
    camera.requestStop();
    assert.equal(camera.startFailed(), true);
    assert.equal(camera.state, 'idle');
});

test('a start that fails on its own is reported', () => {
    const camera = createScannerLifecycle();

    camera.begin();
    assert.equal(camera.startFailed(), false);
    assert.equal(camera.state, 'idle');
    assert.equal(camera.begin(), true);
});

test('closing and opening again while starting keeps the camera that is starting', () => {
    const camera = createScannerLifecycle();

    camera.begin();
    camera.requestStop();
    // A second start is not begun: the one in flight is kept instead.
    assert.equal(camera.begin(), false);
    assert.equal(camera.startSucceeded(), 'keep');
    assert.equal(camera.state, 'running');
});

test('a second open while starting or running does not start another camera', () => {
    const camera = createScannerLifecycle();

    camera.begin();
    assert.equal(camera.begin(), false);
    camera.startSucceeded();
    assert.equal(camera.begin(), false);
});

test('a close with nothing running does nothing', () => {
    const camera = createScannerLifecycle();

    assert.equal(camera.requestStop(), 'none');
    camera.begin();
    camera.startSucceeded();
    camera.requestStop();
    assert.equal(camera.requestStop(), 'none');
});

test('an open while stopping starts again once the stop finishes', () => {
    const camera = createScannerLifecycle();

    camera.begin();
    camera.startSucceeded();
    camera.requestStop();
    assert.equal(camera.begin(), false);
    assert.equal(camera.stopFinished(), true);
    assert.equal(camera.state, 'idle');
    assert.equal(camera.begin(), true);
});

test('a close after that open cancels the restart', () => {
    const camera = createScannerLifecycle();

    camera.begin();
    camera.startSucceeded();
    camera.requestStop();
    camera.begin();
    assert.equal(camera.requestStop(), 'none');
    assert.equal(camera.stopFinished(), false);
});

test('scans are reported only while the camera is running', () => {
    const camera = createScannerLifecycle();
    assert.equal(camera.reportsScans, false);

    camera.begin();
    assert.equal(camera.reportsScans, false);
    camera.startSucceeded();
    assert.equal(camera.reportsScans, true);

    // A frame read before the close that finishes after it is dropped.
    camera.requestStop();
    assert.equal(camera.reportsScans, false);
    camera.stopFinished();
    assert.equal(camera.reportsScans, false);
});

test('a scanner closed while starting never reports a scan', () => {
    const camera = createScannerLifecycle();

    camera.begin();
    camera.requestStop();
    camera.startSucceeded();
    assert.equal(camera.reportsScans, false);
});

test('a frame loop from before a stop does not carry on', () => {
    const runs = createRunGuard();

    const first = runs.begin();
    assert.equal(runs.isCurrent(first), true);
    runs.end();
    assert.equal(runs.isCurrent(first), false);
});

test('closing and reopening leaves only the new frame loop running', () => {
    const runs = createRunGuard();

    const first = runs.begin();
    runs.end();
    const second = runs.begin();

    assert.notEqual(first, second);
    assert.equal(runs.isCurrent(first), false);
    assert.equal(runs.isCurrent(second), true);
});

test('a play() cut short by a pause, a new source or removal is an interruption', () => {
    const abort = new Error('The play() request was interrupted by a call to pause(). https://goo.gl/LdLk22');
    abort.name = 'AbortError';
    assert.equal(isInterruptedPlay(abort), true);
    assert.equal(isInterruptedPlay({ name: 'AbortError', message: 'The play() request was interrupted by a new load request.' }), true);
    // Firefox words it differently.
    assert.equal(isInterruptedPlay({ name: 'AbortError', message: 'The fetching process for the media resource was aborted by the user agent at the user\'s request.' }), true);
});

test('a play() refused for another reason is not', () => {
    const denied = new Error('play() failed because the user did not interact with the document first.');
    denied.name = 'NotAllowedError';
    assert.equal(isInterruptedPlay(denied), false);
    assert.equal(isInterruptedPlay({ name: 'NotSupportedError', message: 'The element has no supported sources.' }), false);
    assert.equal(isInterruptedPlay('The play() request was interrupted'), false);
    assert.equal(isInterruptedPlay(null), false);
    assert.equal(isInterruptedPlay(undefined), false);
});

test('the play() interruption is only looked for where play() is called', () => {
    const source = readFileSync(new URL('../../resources/js/Components/BarcodeScanner.vue', import.meta.url), 'utf8');

    // No page-wide filter that could hide other aborted work.
    assert.doesNotMatch(source, /unhandledrejection/);
    const calls = source.match(/isInterruptedPlay\(([^)]*)\)/g) ?? [];
    assert.equal(calls.length, 1);
    assert.match(source, /await video\.play\(\);\s*\} catch \(err\) \{\s*playInterrupted = isInterruptedPlay\(err\);/);
});

test('a fallback scanner whose video has not started playing is let start before it stops', () => {
    // html5-qrcode states: 1 not started, 2 scanning, 3 paused.
    assert.deepEqual(fallbackStopSteps(2, false), { waitForPlayback: true, stop: true });
    assert.deepEqual(fallbackStopSteps(2, true), { waitForPlayback: false, stop: true });
    assert.deepEqual(fallbackStopSteps(3, true), { waitForPlayback: false, stop: true });
});

/** A video stand-in that records its listeners and can fire an event. */
function fakeVideo() {
    const listeners = new Map();

    return {
        listeners,
        addEventListener(name, listener) {
            listeners.set(name, [...(listeners.get(name) ?? []), listener]);
        },
        removeEventListener(name, listener) {
            const left = (listeners.get(name) ?? []).filter((l) => l !== listener);
            if (left.length) listeners.set(name, left);
            else listeners.delete(name);
        },
        fire(name) {
            [...(listeners.get(name) ?? [])].forEach((listener) => listener());
        },
    };
}

/** 'settled' when the promise resolves before the next turn of the event loop. */
const settledNow = (promise) => Promise.race([
    promise.then(() => 'settled'),
    new Promise((resolve) => setImmediate(() => resolve('pending'))),
]);

test('the wait for the fallback video ends when the video is removed before it plays', async () => {
    // A closing modal removes the video, which fires only pause and rejects
    // play(); playing, error, abort and emptied never come.
    const video = fakeVideo();
    const wait = playbackStarted(video, 1000);

    video.fire('pause');

    assert.equal(await settledNow(wait), 'settled');
    assert.equal(video.listeners.size, 0);
});

test('the wait for the fallback video ends when it plays, fails or is emptied', async () => {
    for (const name of ['playing', 'error', 'abort', 'emptied']) {
        const video = fakeVideo();
        const wait = playbackStarted(video, 1000);

        video.fire(name);

        assert.equal(await settledNow(wait), 'settled', name);
        assert.equal(video.listeners.size, 0, name);
    }
});

test('the wait for the fallback video gives up after its time limit', async () => {
    const video = fakeVideo();

    await playbackStarted(video, 5);

    assert.equal(video.listeners.size, 0);
});

test('there is nothing to wait for without a video', async () => {
    assert.equal(await settledNow(playbackStarted(null, 1000)), 'settled');
});

test('a fallback scanner that never started is only cleared', () => {
    assert.deepEqual(fallbackStopSteps(1, false), { waitForPlayback: false, stop: false });
    assert.deepEqual(fallbackStopSteps(0, false), { waitForPlayback: false, stop: false });
});

test('the scanner component starts and stops the camera through the lifecycle', () => {
    const source = readFileSync(new URL('../../resources/js/Components/BarcodeScanner.vue', import.meta.url), 'utf8');

    assert.match(source, /createScannerLifecycle\(\)/);
    assert.match(source, /\.startSucceeded\(\)/);
    assert.match(source, /\.requestStop\(\)/);
    assert.match(source, /fallbackStopSteps\(/);
    // The wait before stopping the fallback is the tested one, not a copy.
    assert.match(source, /await playbackStarted\(/);
    assert.doesNotMatch(source, /const playbackStarted\s*=/);
    // Frames are tied to their run, and decoded codes to the running state.
    assert.match(source, /detectRuns\.isCurrent\(run\)/);
    assert.match(source, /lifecycle\.reportsScans/);
});
