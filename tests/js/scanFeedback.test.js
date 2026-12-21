// Runs with Node's built-in test runner: `npm run test:js`.
import { afterEach, test } from 'node:test';
import assert from 'node:assert/strict';
import { SOUND_STORAGE_KEY, TONES, VIBRATION, setSoundEnabled, signal, soundEnabled } from '../../resources/js/lib/scanning/feedback.js';

const restore = [];
const stub = (name, value) => {
    const had = Object.getOwnPropertyDescriptor(globalThis, name);
    Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
    restore.push(() => (had ? Object.defineProperty(globalThis, name, had) : delete globalThis[name]));
};
afterEach(() => {
    while (restore.length) restore.pop()();
});

test('sound is on until the operator turns it off, and the choice is kept', () => {
    const store = new Map();
    stub('localStorage', { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v) });

    assert.equal(soundEnabled(), true);
    setSoundEnabled(false);
    assert.equal(store.get(SOUND_STORAGE_KEY), 'off');
    assert.equal(soundEnabled(), false);
    setSoundEnabled(true);
    assert.equal(soundEnabled(), true);
});

test('blocked storage leaves sound on and the toggle harmless', () => {
    stub('localStorage', {
        getItem: () => { throw new Error('denied'); },
        setItem: () => { throw new Error('denied'); },
    });

    assert.equal(soundEnabled(), true);
    assert.doesNotThrow(() => setSoundEnabled(false));
});

test('every outcome has a tone and a vibration pattern', () => {
    for (const kind of ['success', 'recorded', 'held', 'info', 'error']) {
        assert.ok(TONES[kind]?.length, kind);
        assert.ok(VIBRATION[kind], kind);
    }
});

test('a muted signal still vibrates, and no audio support is not an error', () => {
    const buzzes = [];
    stub('navigator', { vibrate: (pattern) => buzzes.push(pattern) });

    signal('error', { sound: false });
    signal('success');

    assert.deepEqual(buzzes, [VIBRATION.error, VIBRATION.success]);
});
