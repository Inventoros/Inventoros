// Audible and haptic feedback for the scan station. Sounds are synthesised
// with the Web Audio API (no audio files to ship), so they play instantly and
// work offline. The operator can mute them; the choice is kept per device.

export const SOUND_STORAGE_KEY = 'inventoros.scanStation.sound';

export const TONES = {
    success: [[880, 0.07]],
    recorded: [[660, 0.06]],
    held: [[520, 0.09], [700, 0.09]],
    info: [[740, 0.05]],
    error: [[220, 0.14], [0, 0.05], [220, 0.18]],
};

export const VIBRATION = {
    success: 40,
    recorded: 30,
    held: [40, 60, 40],
    info: 20,
    error: [120, 80, 120],
};

let context = null;

export function soundEnabled() {
    try {
        return globalThis.localStorage?.getItem(SOUND_STORAGE_KEY) !== 'off';
    } catch {
        return true;
    }
}

export function setSoundEnabled(on) {
    try {
        globalThis.localStorage?.setItem(SOUND_STORAGE_KEY, on ? 'on' : 'off');
    } catch {
        // Private mode: the toggle still works for this page.
    }
}

function audio() {
    const AudioContext = globalThis.AudioContext || globalThis.webkitAudioContext;
    if (!AudioContext) {
        return null;
    }
    if (context === null) {
        context = new AudioContext();
    }
    if (context.state === 'suspended') {
        context.resume().catch(() => {});
    }

    return context;
}

/**
 * Buzz and beep for one outcome: success, recorded, held, info or error.
 */
export function signal(kind, { sound = true } = {}) {
    const navigator = globalThis.navigator;
    if (navigator && typeof navigator.vibrate === 'function') {
        try {
            navigator.vibrate(VIBRATION[kind] ?? 30);
        } catch {
            // Vibration is a nicety.
        }
    }

    if (!sound) {
        return;
    }

    const ctx = audio();
    if (!ctx) {
        return;
    }

    let at = ctx.currentTime;
    for (const [frequency, duration] of TONES[kind] ?? TONES.info) {
        if (frequency > 0) {
            const oscillator = ctx.createOscillator();
            const gain = ctx.createGain();
            oscillator.type = kind === 'error' ? 'square' : 'sine';
            oscillator.frequency.value = frequency;
            gain.gain.setValueAtTime(0.18, at);
            gain.gain.exponentialRampToValueAtTime(0.001, at + duration);
            oscillator.connect(gain).connect(ctx.destination);
            oscillator.start(at);
            oscillator.stop(at + duration);
        }
        at += duration;
    }
}
