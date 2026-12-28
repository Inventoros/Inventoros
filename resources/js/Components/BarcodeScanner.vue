<script setup>
import { ref, onMounted, onUnmounted, watch } from 'vue';
import {
    fallbackRegion,
    focusConstraints,
    nativeDetectorFormats,
    videoConstraints,
} from '@/lib/scanning/camera';
import { createRunGuard, createScannerLifecycle, fallbackStopSteps, isInterruptedPlay } from '@/lib/scanning/lifecycle';

// Where the browser has its own BarcodeDetector that reads every symbology
// the app prints, it reads the full camera frame. Elsewhere html5-qrcode
// decodes most of the view. html5-qrcode is ~200 KB minified and only runs
// when the user opens the scanner, so its import is deferred to
// startFallback(): it stays out of the bundle of every page that mounts
// this component, and out of the download entirely with the detector.

const props = defineProps({
    enabled: {
        type: Boolean,
        default: false,
    },
    width: {
        type: Number,
        default: 300,
    },
    height: {
        type: Number,
        default: 200,
    },
});

const emit = defineEmits(['scan', 'error', 'started', 'stopped']);

const scannerElementId = 'barcode-scanner-' + Math.random().toString(36).substring(7);
const html5QrCode = ref(null);
const isScanning = ref(false);
// 'native' (BarcodeDetector) or 'fallback' (html5-qrcode) while running.
const mode = ref(null);
const videoElement = ref(null);
const lastScanTime = ref(0);
const debounceMs = 1500; // Prevent duplicate scans
const detectIntervalMs = 100;

let stream = null;
let detector = null;
let detectTimer = null;
// Set when this start's video.play() was cut short by a close or unmount.
let playInterrupted = false;
const playbackWaitMs = 3000;
const lifecycle = createScannerLifecycle();
const detectRuns = createRunGuard();

const onDecoded = (decodedText) => {
    // Nothing is reported once the scanner is closing or closed.
    if (!lifecycle.reportsScans) return;

    const now = Date.now();
    if (now - lastScanTime.value > debounceMs) {
        lastScanTime.value = now;
        emit('scan', decodedText);
    }
};

// Continuous autofocus keeps a label sharp as the phone moves closer.
// Cameras without it keep their own focus.
const applyFocus = async (capabilities, apply) => {
    const constraints = focusConstraints(capabilities);
    if (!constraints) return;

    try {
        await apply(constraints);
    } catch {
        // The camera turned the request down; scanning works without it.
    }
};

const detectFrame = async (run) => {
    if (!detectRuns.isCurrent(run)) return;

    const video = videoElement.value;
    let code = null;
    if (detector && video && video.readyState >= 2) {
        try {
            const codes = await detector.detect(video);
            code = codes.find((c) => c.rawValue) ?? null;
        } catch {
            // A frame that cannot be read yet; try the next one.
        }
    }
    // The camera stopped (and maybe started again) while this frame was read.
    if (!detectRuns.isCurrent(run)) return;

    if (code) onDecoded(code.rawValue);
    detectTimer = setTimeout(() => detectFrame(run), detectIntervalMs);
};

const startNative = async (formats) => {
    detector = new window.BarcodeDetector({ formats });
    stream = await navigator.mediaDevices.getUserMedia({ video: videoConstraints(true), audio: false });
    mode.value = 'native';

    const video = videoElement.value;
    video.srcObject = stream;
    try {
        await video.play();
    } catch (err) {
        playInterrupted = isInterruptedPlay(err);
        throw err;
    }

    const track = stream.getVideoTracks()[0];
    if (track?.getCapabilities) {
        await applyFocus(track.getCapabilities(), (constraints) => track.applyConstraints(constraints));
    }
    detectFrame(detectRuns.begin());
};

const stopNative = () => {
    detectRuns.end();
    clearTimeout(detectTimer);
    detectTimer = null;
    stream?.getTracks().forEach((track) => track.stop());
    stream = null;
    detector = null;
    if (videoElement.value) videoElement.value.srcObject = null;
};

const startFallback = async () => {
    const { Html5Qrcode } = await import('html5-qrcode');
    // Every symbology html5-qrcode reads, as before: it is the only reader
    // on these browsers, so it must not skip carton codes such as ITF-14.
    html5QrCode.value = new Html5Qrcode(scannerElementId, { verbose: false });

    await html5QrCode.value.start(
        { facingMode: 'environment' },
        {
            fps: 10,
            qrbox: fallbackRegion,
            aspectRatio: props.width / props.height,
            videoConstraints: videoConstraints(false),
        },
        onDecoded,
        () => {
            // No code in this frame - ignore
        }
    );
    mode.value = 'fallback';

    const scanner = html5QrCode.value;
    try {
        await applyFocus(scanner.getRunningTrackCapabilities(), (constraints) => scanner.applyVideoConstraints(constraints));
    } catch {
        // No running track to ask; scanning works without it.
    }
};

// Resolves once $video plays, fails to, or $ms pass, whichever is first.
const playbackStarted = (video, ms) => new Promise((resolve) => {
    if (!video) {
        resolve();
        return;
    }
    const done = () => {
        clearTimeout(timer);
        ['playing', 'error', 'abort', 'emptied'].forEach((name) => video.removeEventListener(name, done));
        resolve();
    };
    const timer = setTimeout(done, ms);
    ['playing', 'error', 'abort', 'emptied'].forEach((name) => video.addEventListener(name, done));
});

// Stop whichever camera is open, including one whose start failed part way.
const closeCamera = async () => {
    stopNative();

    const scanner = html5QrCode.value;
    html5QrCode.value = null;
    mode.value = null;
    if (!scanner) return;

    const steps = fallbackStopSteps(scanner.getState(), scanner.isScanning === true);
    if (steps.waitForPlayback) {
        // Let its play() settle first, so stopping does not reject it.
        await playbackStarted(document.getElementById(scannerElementId)?.querySelector('video'), playbackWaitMs);
    }
    if (steps.stop) {
        await scanner.stop();
    }
    scanner.clear();
};

const finishStop = async () => {
    try {
        await closeCamera();
    } catch (err) {
        console.error('Error stopping scanner:', err);
    }
    if (isScanning.value) {
        isScanning.value = false;
        emit('stopped');
    }
    // Opened again while it was stopping.
    if (lifecycle.stopFinished() && props.enabled) {
        startScanner();
    }
};

const startScanner = async () => {
    if (!props.enabled || !lifecycle.begin()) return;

    playInterrupted = false;
    try {
        const formats = await nativeDetectorFormats(window);
        if (formats) {
            await startNative(formats);
        } else {
            await startFallback();
        }
    } catch (err) {
        try {
            await closeCamera();
        } catch {
            // Nothing more to release.
        }
        // A start cut short by a close, or whose video was stopped before
        // it played, is not an error worth showing.
        if (!lifecycle.startFailed() && !playInterrupted) {
            emit('error', err?.message || 'Failed to start scanner');
        }
        return;
    }

    // Closed while the camera was starting: there was nothing to stop
    // then, so stop it now rather than leave it running.
    if (lifecycle.startSucceeded() === 'stop') {
        await finishStop();
        return;
    }

    isScanning.value = true;
    emit('started');
};

const stopScanner = async () => {
    if (lifecycle.requestStop() !== 'stop') return;

    await finishStop();
};

watch(() => props.enabled, (newVal) => {
    if (newVal) {
        startScanner();
    } else {
        stopScanner();
    }
});

onMounted(() => {
    if (props.enabled) {
        startScanner();
    }
});

onUnmounted(() => {
    stopScanner();
});

defineExpose({
    start: startScanner,
    stop: stopScanner,
    isScanning,
});
</script>

<template>
    <div class="barcode-scanner">
        <!-- html5-qrcode fills this element itself, so Vue renders nothing in it. -->
        <div
            v-show="mode !== 'native'"
            :id="scannerElementId"
            :style="{ width: width + 'px', height: height + 'px' }"
            class="scanner-container"
        ></div>
        <video
            v-show="mode === 'native'"
            ref="videoElement"
            :style="{ width: width + 'px', height: height + 'px' }"
            class="scanner-container scanner-video"
            muted
            playsinline
        ></video>
    </div>
</template>

<style scoped>
.barcode-scanner {
    display: flex;
    justify-content: center;
    align-items: center;
}

.scanner-container {
    border-radius: 8px;
    overflow: hidden;
    background-color: #000;
}

:deep(#qr-shaded-region) {
    border-color: rgba(59, 130, 246, 0.5) !important;
}

:deep(video) {
    border-radius: 8px;
}

.scanner-video {
    object-fit: cover;
}
</style>
