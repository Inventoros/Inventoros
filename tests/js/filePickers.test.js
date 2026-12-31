// Runs with Node's built-in test runner: `npm run test:js`.
//
// A hidden <input type="file"> cannot take focus, so whatever opens it must:
// a <button>, or an element with role="button", tabindex="0" and a key
// handler. A <label for> pointing at the hidden input, or a clickable <div>,
// works with a mouse only, and keyboard users cannot choose a file at all.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { parse } from 'vue/compiler-sfc';

const root = join(import.meta.dirname, '..', '..', 'resources', 'js');

function vueFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return vueFiles(path);
        return name.endsWith('.vue') ? [path] : [];
    });
}

const ELEMENT = 1;
const staticAttr = (node, name) => node.props.find((p) => p.type === 6 && p.name === name)?.value?.content;
const handler = (node, event) => node.props.find((p) => p.type === 7 && p.name === 'on' && p.arg?.content === event);

function elements(nodes, out = []) {
    for (const node of nodes || []) {
        if (node.type !== ELEMENT) continue;
        out.push(node);
        elements(node.children, out);
    }
    return out;
}

/** Hidden file inputs that no keyboard-reachable control opens. */
function unreachableFilePickers(source) {
    const template = parse(source).descriptor.template;
    if (!template) return [];
    const all = elements(template.ast.children);
    const pickers = all.filter((el) => el.tag === 'input' && staticAttr(el, 'type') === 'file' && /\bhidden\b/.test(staticAttr(el, 'class') || ''));

    return pickers.filter((input) => {
        const ref = staticAttr(input, 'ref');
        const opens = (el) => {
            const click = handler(el, 'click')?.exp?.content || '';
            return ref && new RegExp(`\\b${ref}(\\.value)?\\??\\.click\\(`).test(click);
        };
        const reachable = (el) => ['button', 'Button'].includes(el.tag)
            || (staticAttr(el, 'role') === 'button' && staticAttr(el, 'tabindex') === '0' && handler(el, 'keydown'));
        return !all.some((el) => opens(el) && reachable(el));
    }).map((input) => input.loc.start.line);
}

test('the check catches a label or a clickable div that opens a hidden picker', () => {
    assert.deepEqual(unreachableFilePickers(`<template><div><label for="f">Choose</label><input id="f" ref="file" type="file" class="hidden" /></div></template>`), [1]);
    assert.deepEqual(unreachableFilePickers(`<template><div @click="$refs.file.click()"><input ref="file" type="file" class="hidden" /></div></template>`), [1]);
    assert.deepEqual(unreachableFilePickers(`<template><div><input ref="file" type="file" class="hidden" /><button type="button" @click="file?.click()">Choose</button></div></template>`), []);
    assert.deepEqual(unreachableFilePickers(`<template><div role="button" tabindex="0" @click="file.click()" @keydown.enter="file.click()"><input ref="file" type="file" class="hidden" /></div></template>`), []);
});

test('every hidden file picker can be opened from the keyboard', () => {
    const offenders = [];
    for (const file of vueFiles(root)) {
        for (const line of unreachableFilePickers(readFileSync(file, 'utf8'))) {
            offenders.push(`${relative(root, file)}:${line}`);
        }
    }
    assert.deepEqual(offenders, []);
});
