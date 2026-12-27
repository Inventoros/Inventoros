// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import {
    REASONS,
    SIMPLE,
    WORKFLOWS,
    duplicateFilter,
    isCommand,
    newClientId,
    parseCommand,
    parseQuantity,
} from '../../resources/js/lib/scanning/commands.js';

const php = readFileSync(join(import.meta.dirname, '..', '..', 'app', 'Domains', 'Scanning', 'Support', 'Commands.php'), 'utf8');
const phpList = (name) => {
    const match = php.match(new RegExp(`const ${name} = \\[([^\\]]*)\\]`));
    assert.ok(match, `Commands.php has no ${name}`);
    return [...match[1].matchAll(/'([^']+)'/g)].map((m) => m[1]);
};

test('the browser and the server parse the same command grammar', () => {
    assert.deepEqual(REASONS, phpList('REASONS'));
    assert.deepEqual(WORKFLOWS, phpList('WORKFLOWS'));
    assert.deepEqual(SIMPLE, phpList('SIMPLE'));
    assert.match(php, /resources\/js\/lib\/scanning\/commands\.js/);
});

test('commands are recognised whatever their case and spacing', () => {
    assert.equal(isCommand(' cmd:confirm '), true);
    assert.equal(isCommand('0123456789012'), false);
    assert.deepEqual(parseCommand('CMD:CONFIRM'), { name: 'confirm', value: null });
    assert.deepEqual(parseCommand(' cmd:undo'), { name: 'undo', value: null });
    assert.deepEqual(parseCommand('CMD:HOME'), { name: 'home', value: null });
    assert.deepEqual(parseCommand('cmd:abandon'), { name: 'abandon', value: null });
});

test('quantity, reason and mode commands carry their value', () => {
    assert.deepEqual(parseCommand('CMD:QTY:12'), { name: 'qty', value: 12 });
    assert.deepEqual(parseCommand('CMD:REASON:DAMAGE'), { name: 'reason', value: 'damage' });
    assert.deepEqual(parseCommand('CMD:MODE:PICK'), { name: 'mode', value: 'pick' });
});

test('malformed commands are refused', () => {
    assert.equal(parseCommand('CMD:QTY:0'), null);
    assert.equal(parseCommand('CMD:QTY:10000'), null);
    assert.equal(parseCommand('CMD:REASON:THEFT'), null);
    assert.equal(parseCommand('CMD:MODE:SHIP'), null);
    assert.equal(parseCommand('CMD:'), null);
    assert.equal(parseCommand('BOLT-1'), null);
});

test('typed quantities need their prefix; plain numbers stay codes', () => {
    assert.deepEqual(parseQuantity('x12'), { quantity: 12, sign: null });
    assert.deepEqual(parseQuantity('X3'), { quantity: 3, sign: null });
    assert.deepEqual(parseQuantity('*12'), { quantity: 12, sign: null });
    assert.deepEqual(parseQuantity('+5'), { quantity: 5, sign: 1 });
    assert.deepEqual(parseQuantity('-3'), { quantity: 3, sign: -1 });
    assert.equal(parseQuantity('12'), null);
    assert.equal(parseQuantity('x0'), null);
    assert.equal(parseQuantity('x123456'), null);
    assert.equal(parseQuantity('x1.5'), null);
});

test('each scan gets a new client id the server accepts', () => {
    const ids = new Set(Array.from({ length: 50 }, () => newClientId()));
    assert.equal(ids.size, 50);
    for (const id of ids) {
        assert.match(id, /^[A-Za-z0-9_-]{1,64}$/);
    }
});

test('a scanner bounce is dropped, a deliberate rescan is not', () => {
    const isRepeat = duplicateFilter(300);
    assert.equal(isRepeat('BOLT-1', 1000), false);
    assert.equal(isRepeat('BOLT-1', 1100), true);
    assert.equal(isRepeat('BOLT-1', 1250), true);
    // The window runs from the first read, so a rescan a moment later counts.
    assert.equal(isRepeat('BOLT-1', 1320), false);
    assert.equal(isRepeat('NUT-1', 1330), false);
    assert.equal(isRepeat('BOLT-1', 1340), false);
    // An empty Enter (confirm) is never a repeat.
    assert.equal(isRepeat('', 2000), false);
    assert.equal(isRepeat('', 2001), false);
});
