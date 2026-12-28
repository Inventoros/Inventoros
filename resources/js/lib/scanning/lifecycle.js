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
 * Whether a rejection is a video's play() being cut short because the
 * camera was stopped while it was starting. Harmless: the video was being
 * stopped anyway.
 *
 * @param {unknown} reason the rejection reason
 */
export function isInterruptedPlay(reason) {
    if (typeof reason === 'string') {
        return /play\(\) request was interrupted/i.test(reason);
    }
    if (!reason || reason.name !== 'AbortError') {
        return false;
    }

    return /play\(\)|media resource|operation was aborted/i.test(String(reason.message ?? ''));
}
