// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { nextTick, ref } from 'vue';
import { watchModalOpen } from '../../resources/js/lib/scanning/modalOpen.js';

const calls = (isOpen) => {
    const seen = [];
    watchModalOpen(isOpen, { onOpen: () => seen.push('open'), onClose: () => seen.push('close') });
    return seen;
};

test('a modal that is created already open starts straight away', () => {
    assert.deepEqual(calls(() => true), ['open']);
});

test('a modal created closed starts when it is opened and stops when it closes', async () => {
    const show = ref(false);
    const seen = calls(() => show.value);

    show.value = true;
    await nextTick();
    show.value = false;
    await nextTick();

    assert.deepEqual(seen, ['close', 'open', 'close']);
});

test('the scanner modal decides when to start through that watcher', () => {
    const source = readFileSync(new URL('../../resources/js/Components/BarcodeScannerModal.vue', import.meta.url), 'utf8');

    assert.match(source, /watchModalOpen\(\(\) => props\.show/);
});
