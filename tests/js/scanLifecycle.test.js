// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createScannerLifecycle, isInterruptedPlay } from '../../resources/js/lib/scanning/lifecycle.js';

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

test('the play() interruption from stopping a starting video is recognised', () => {
    const abort = new Error('The play() request was interrupted by a call to pause(). https://goo.gl/LdLk22');
    abort.name = 'AbortError';
    assert.equal(isInterruptedPlay(abort), true);
    assert.equal(isInterruptedPlay({ name: 'AbortError', message: 'The play() request was interrupted by a new load request.' }), true);
    assert.equal(isInterruptedPlay({ name: 'AbortError', message: 'The fetching process for the media resource was aborted by the user agent at the user\'s request.' }), true);
    assert.equal(isInterruptedPlay('The play() request was interrupted because the media was removed from the document.'), true);
});

test('real camera failures are not mistaken for it', () => {
    const denied = new Error('Permission denied');
    denied.name = 'NotAllowedError';
    assert.equal(isInterruptedPlay(denied), false);
    assert.equal(isInterruptedPlay({ name: 'NotReadableError', message: 'Could not start video source' }), false);
    // Firefox reports a camera that fails to start as an AbortError too.
    assert.equal(isInterruptedPlay({ name: 'AbortError', message: 'Starting videoinput failed' }), false);
    assert.equal(isInterruptedPlay('Error getting userMedia, error = NotFoundError'), false);
    assert.equal(isInterruptedPlay(null), false);
    assert.equal(isInterruptedPlay(undefined), false);
});

test('the scanner component starts and stops the camera through the lifecycle', () => {
    const source = readFileSync(new URL('../../resources/js/Components/BarcodeScanner.vue', import.meta.url), 'utf8');

    assert.match(source, /createScannerLifecycle\(\)/);
    assert.match(source, /\.startSucceeded\(\)/);
    assert.match(source, /\.requestStop\(\)/);
    assert.match(source, /isInterruptedPlay\(/);
});
