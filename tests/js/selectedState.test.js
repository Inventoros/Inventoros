// Runs with Node's built-in test runner: `npm run test:js`.
//
// A button that shows it is the selected one only by colour (a brand border
// or background picked by a `selected ? ... : ...` class) tells a screen
// reader nothing: every option reads the same. Such buttons need
// aria-pressed (or aria-selected / aria-checked / aria-current with a role).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { parse } from 'vue/compiler-sfc';

const root = join(import.meta.dirname, '..', '..', 'resources', 'js');

// file -> why its highlighted buttons carry no pressed state.
const EXEMPT = {
    // The highlight marks the keyboard/mouse position in the results list, not a choice.
    'Components/Layout/GlobalSearch.vue': 'result highlight',
};

const STATE_ATTRIBUTES = /^(aria-pressed|aria-checked|aria-selected|aria-current|role)$/;

function vueFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return vueFiles(path);
        return name.endsWith('.vue') ? [path] : [];
    });
}

function colourOnlySelection(source) {
    const template = parse(source).descriptor.template;
    if (!template) return [];
    const lines = [];
    const walk = (nodes) => {
        for (const node of nodes || []) {
            if (node.type === 9) { node.branches.forEach((branch) => walk(branch.children)); continue; }
            if (node.type === 11) { walk(node.children); continue; }
            if (node.type !== 1) continue;
            if (node.tag === 'button' || node.tag === 'Button') {
                const bound = node.props
                    .filter((p) => p.type === 7 && p.name === 'bind' && ['class', 'variant'].includes(p.arg?.content))
                    .map((p) => p.exp?.content || '')
                    .join(' ');
                const selects = /(includes\(|===)[^?]*\?\s*['"][^'"]*\b(bg-brand|border-brand|text-brand)/.test(bound);
                const states = node.props.some((p) => (p.type === 6 && STATE_ATTRIBUTES.test(p.name))
                    || (p.type === 7 && p.name === 'bind' && STATE_ATTRIBUTES.test(p.arg?.content || '')));
                if (selects && !states) lines.push(node.loc.start.line);
            }
            walk(node.children);
        }
    };
    walk(template.ast.children);
    return lines;
}

test('the check tells a stated selection from a colour-only one', () => {
    assert.deepEqual(colourOnlySelection(`<template><div>
<button :class="[mode === 'a' ? 'bg-brand-solid' : 'bg-gray-100']">A</button>
<button :aria-pressed="mode === 'b'" :class="[mode === 'b' ? 'bg-brand-solid' : 'bg-gray-100']">B</button>
<button :class="busy ? 'opacity-50' : ''">C</button>
</div></template>`), [2]);
});

test('selected buttons say so, not only by colour', () => {
    const offenders = [];
    for (const file of vueFiles(root)) {
        const name = relative(root, file).split('\\').join('/');
        if (EXEMPT[name]) continue;
        for (const line of colourOnlySelection(readFileSync(file, 'utf8'))) offenders.push(`${name}:${line}`);
    }
    assert.deepEqual(offenders, []);
});
