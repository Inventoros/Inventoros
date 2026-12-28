/**
 * When the camera scanner (Components/BarcodeScanner.vue) may start and must
 * stop its camera.
 *
 * Opening the camera takes a moment (permission, device start-up). A close
 * in that time has nothing to stop yet, so it is remembered and the camera
 * is stopped as soon as the start resolves; without that the camera stays
 * on behind a closed scanner.
 *
 * States: idle, starting, running, stopping.
 */
export function createScannerLifecycle() {
    let state = 'idle';
    let stopAfterStart = false;
    let restartAfterStop = false;

    return {
        get state() {
            return state;
        },

        /**
         * Whether a decoded code may be reported. Only while running: never
         * after a close, even when a frame read before it finishes later.
         */
        get reportsScans() {
            return state === 'running';
        },

        /**
         * An open. True when the caller should start the camera now; false
         * when one is already starting or running (or stopping, in which
         * case it starts again once stopFinished() says so).
         */
        begin() {
            if (state === 'idle') {
                state = 'starting';
                stopAfterStart = false;

                return true;
            }
            if (state === 'starting') {
                // Reopened before the start resolved: keep that camera.
                stopAfterStart = false;
            } else if (state === 'stopping') {
                restartAfterStop = true;
            }

            return false;
        },

        /**
         * A close. 'stop' when the caller should stop the camera now,
         * 'later' when it is still starting (startSucceeded() then asks for
         * the stop), 'none' when there is nothing to stop.
         */
        requestStop() {
            if (state === 'running') {
                state = 'stopping';
                restartAfterStop = false;

                return 'stop';
            }
            if (state === 'starting') {
                stopAfterStart = true;

                return 'later';
            }
            if (state === 'stopping') {
                restartAfterStop = false;
            }

            return 'none';
        },

        /**
         * The camera started. 'keep' to carry on scanning, 'stop' when the
         * scanner was closed meanwhile and the caller must stop it now.
         */
        startSucceeded() {
            if (stopAfterStart) {
                stopAfterStart = false;
                state = 'stopping';
                restartAfterStop = false;

                return 'stop';
            }
            state = 'running';

            return 'keep';
        },

        /**
         * The camera failed to start. True when the scanner was closed
         * meanwhile, so the failure is expected and not worth reporting.
         */
        startFailed() {
            const closed = stopAfterStart;
            stopAfterStart = false;
            state = 'idle';

            return closed;
        },

        /**
         * The camera stopped. True when the scanner was opened again
         * meanwhile and the caller should start it again.
         */
        stopFinished() {
            const restart = restartAfterStop;
            restartAfterStop = false;
            state = 'idle';

            return restart;
        },
    };
}

/**
 * Tells the frames of one camera run from those of an earlier one. A frame
 * loop keeps the id begin() gave it and stops as soon as isCurrent() says
 * no: after the camera stops, a frame still being read neither reports nor
 * schedules another, and a quick close and reopen never leaves two loops.
 */
export function createRunGuard() {
    let current = 0;

    return {
        begin() {
            current += 1;

            return current;
        },

        isCurrent(run) {
            return run === current;
        },

        end() {
            current += 1;
        },
    };
}

/**
 * Whether the rejection of a video's play() means it was cut short: the
 * video was paused, emptied or removed before it started playing. Pass only
 * what that play() promise rejected with; an AbortError from anywhere else
 * (an aborted fetch, a camera that fails to start) means something else.
 *
 * @param {unknown} reason what video.play() rejected with
 */
export function isInterruptedPlay(reason) {
    return typeof reason === 'object' && reason !== null && reason.name === 'AbortError';
}

/**
 * How to stop html5-qrcode. Its start() resolves before its video's play()
 * settles, and it never awaits that play(); stopping in between rejects it
 * with an AbortError nobody handles. So a scanner whose video has not
 * started playing yet is left to start first.
 *
 * @param {number} state html5-qrcode's getState(): 1 not started, 2 scanning, 3 paused
 * @param {boolean} playing whether its video has started playing (its isScanning)
 * @returns {{ waitForPlayback: boolean, stop: boolean }}
 */
export function fallbackStopSteps(state, playing) {
    const running = state === 2 || state === 3;

    return { waitForPlayback: running && !playing, stop: running };
}

// Events after which a video's play() has settled. A video removed before
// it starts playing (the scanner closing during its leave transition)
// fires only pause, so pause ends the wait too.
const PLAYBACK_SETTLED_EVENTS = ['playing', 'pause', 'error', 'abort', 'emptied'];

/**
 * Resolves once the video plays, is paused or removed, fails to play, or
 * $ms pass, whichever is first. Used to let html5-qrcode's play() settle
 * before stopping it.
 *
 * @param {EventTarget|null|undefined} video the scanner's video element
 * @param {number} ms the longest wait
 * @returns {Promise<void>}
 */
export function playbackStarted(video, ms) {
    return new Promise((resolve) => {
        if (!video) {
            resolve();

            return;
        }
        const done = () => {
            clearTimeout(timer);
            PLAYBACK_SETTLED_EVENTS.forEach((name) => video.removeEventListener(name, done));
            resolve();
        };
        const timer = setTimeout(done, ms);
        PLAYBACK_SETTLED_EVENTS.forEach((name) => video.addEventListener(name, done));
    });
}
