// Runs with Node's built-in test runner: `npm run test:js`.
//
// Every form control needs a label a screen reader can announce: a <label>
// around it or pointing at its id, or an aria-label / aria-labelledby. A
// placeholder is not a label: it disappears once the field has a value and
// is not reliably announced.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { parse } from 'vue/compiler-sfc';

const root = join(import.meta.dirname, '..', '..', 'resources', 'js');


// file -> why its controls are labelled from outside the component.
const LABELLED_BY_CALLER = {
    // Renders <input id="barcode">; the product forms put <label for="barcode"> next to it.
    'Components/Products/BarcodeField.vue': 'label for="barcode" on the product forms',
};

const ELEMENT = 1;
const IF = 9;
const FOR = 11;

function vueFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return vueFiles(path);
        return name.endsWith('.vue') ? [path] : [];
    });
}

const attr = (node, name) => {
    for (const p of node.props) {
        if (p.type === 6 && p.name === name) return p.value?.content ?? '';
        if (p.type === 7 && p.name === 'bind' && p.arg?.content === name) return `:${p.exp?.content}`;
    }
    return null;
};

function unlabelledControls(source) {
    const template = parse(source).descriptor.template;
    if (!template) return [];
    const labelFor = new Set();
    const controls = [];
    const walk = (nodes, insideLabel) => {
        for (const node of nodes || []) {
            if (node.type === IF) { node.branches.forEach((branch) => walk(branch.children, insideLabel)); continue; }
            if (node.type === FOR) { walk(node.children, insideLabel); continue; }
            if (node.type !== ELEMENT) continue;
            if (node.tag === 'label' && attr(node, 'for') !== null) labelFor.add(attr(node, 'for'));
            if (['input', 'select', 'textarea'].includes(node.tag)) {
                const type = attr(node, 'type');
                const hidden = ['hidden', 'submit', 'button', 'reset'].includes(type) || /\bhidden\b/.test(attr(node, 'class') || '');
                if (!hidden && !insideLabel) controls.push(node);
            }
            walk(node.children, insideLabel || node.tag === 'label');
        }
    };
    walk(template.ast.children, false);

    // A component whose root element is the control gets its label from the
    // caller (attributes fall through to the root).
    const roots = template.ast.children.filter((node) => node.type === ELEMENT);
    const fallsThrough = (node) => roots.length === 1 && roots[0] === node;

    return controls
        .filter((node) => !(attr(node, 'aria-label') ?? attr(node, 'aria-labelledby')))
        .filter((node) => !node.props.some((p) => p.type === 7 && p.name === 'bind' && !p.arg))
        .filter((node) => !labelFor.has(attr(node, 'id')))
        .filter((node) => !fallsThrough(node))
        .map((node) => node.loc.start.line);
}

test('the check tells labelled controls from bare ones', () => {
    assert.deepEqual(unlabelledControls(`<template><div>
<label for="a">A</label><input id="a" />
<label>B <input /></label>
<input :aria-label="t('common.search')" />
<input type="hidden" name="x" />
<input placeholder="Search" />
<textarea v-model="notes"></textarea>
</div></template>`), [6, 7]);
    assert.deepEqual(unlabelledControls(`<template><select v-model="model"><option>1</option></select></template>`), []);
});

test('every form control has a label', () => {
    const offenders = [];
    for (const file of vueFiles(root)) {
        const name = relative(root, file).split('\\').join('/');
        if (LABELLED_BY_CALLER[name]) continue;
        for (const line of unlabelledControls(readFileSync(file, 'utf8'))) offenders.push(`${name}:${line}`);
    }
    assert.deepEqual(offenders, []);
});
