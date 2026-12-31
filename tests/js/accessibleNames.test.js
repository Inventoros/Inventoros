// Runs with Node's built-in test runner: `npm run test:js`.
//
// A button that shows only an icon (a close "X", a trash can) is announced
// as just "button" by a screen reader unless it has an aria-label (or a
// title, or visually hidden text). Every <button>/<Button> needs one of:
// text content, aria-label / aria-labelledby / title, v-html / v-text, or an
// id that a <label for> in the same component points at.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { parse } from 'vue/compiler-sfc';

const root = join(import.meta.dirname, '..', '..', 'resources', 'js');

const ELEMENT = 1;
const TEXT = 2;
const INTERPOLATION = 5;
const IF = 9;
const FOR = 11;
const NAME_ATTRIBUTES = /^(aria-label|aria-labelledby|title)$/;

function vueFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return vueFiles(path);
        return name.endsWith('.vue') ? [path] : [];
    });
}

const hasNameAttribute = (node) => node.props.some((p) =>
    (p.type === 6 && NAME_ATTRIBUTES.test(p.name))
    || (p.type === 7 && p.name === 'bind' && (!p.arg || NAME_ATTRIBUTES.test(p.arg.content)))
    || (p.type === 7 && (p.name === 'html' || p.name === 'text')));

// Text a screen reader would read inside the element. Components (icons)
// add none, except <slot> content that the caller fills.
function hasText(children) {
    return (children || []).some((child) => {
        if (child.type === TEXT) return child.content.trim() !== '';
        if (child.type === INTERPOLATION) return true;
        if (child.type === IF) return child.branches.some((branch) => hasText(branch.children));
        if (child.type === FOR) return hasText(child.children);
        if (child.type !== ELEMENT) return false;
        if (child.tag === 'slot' || child.tag === 'template') return child.tag === 'slot' || hasText(child.children);
        if (child.tag === 'svg' || /^[A-Z]/.test(child.tag)) return false;
        if (child.props.some((p) => p.type === 6 && p.name === 'aria-hidden' && p.value?.content === 'true')) return false;
        return hasNameAttribute(child) || hasText(child.children);
    });
}

// The id expressions that a <label for> in the component points at.
function labelledIds(nodes, ids = new Set()) {
    for (const node of nodes || []) {
        if (node.type === IF) { node.branches.forEach((branch) => labelledIds(branch.children, ids)); continue; }
        if (node.type !== ELEMENT && node.type !== FOR) continue;
        if (node.type === ELEMENT && node.tag === 'label') {
            for (const p of node.props) {
                if (p.type === 6 && p.name === 'for') ids.add(p.value?.content);
                if (p.type === 7 && p.name === 'bind' && p.arg?.content === 'for') ids.add(`:${p.exp?.content}`);
            }
        }
        labelledIds(node.children, ids);
    }
    return ids;
}

const idOf = (node) => {
    for (const p of node.props) {
        if (p.type === 6 && p.name === 'id') return p.value?.content;
        if (p.type === 7 && p.name === 'bind' && p.arg?.content === 'id') return `:${p.exp?.content}`;
    }
    return null;
};

function unnamedButtons(source) {
    const template = parse(source).descriptor.template;
    if (!template) return [];
    const labelled = labelledIds(template.ast.children);
    const lines = [];
    const walk = (nodes) => {
        for (const node of nodes || []) {
            if (node.type === IF) { node.branches.forEach((branch) => walk(branch.children)); continue; }
            if (node.type === FOR) { walk(node.children); continue; }
            if (node.type !== ELEMENT) continue;
            if ((node.tag === 'button' || node.tag === 'Button') && !hasNameAttribute(node) && !hasText(node.children) && !labelled.has(idOf(node))) {
                lines.push(node.loc.start.line);
            }
            walk(node.children);
        }
    };
    walk(template.ast.children);
    return lines;
}

test('the check tells icon-only buttons from named ones', () => {
    assert.deepEqual(unnamedButtons(`<template><div>
<button @click="close"><X :size="18" /></button>
<button :aria-label="t('common.close')" @click="close"><X /></button>
<Button variant="ghost"><Trash2 /><span class="sr-only">{{ t('common.delete') }}</span></Button>
<button><svg><path d="M0 0" /></svg></button>
<Button>{{ t('common.save') }}</Button>
</div></template>`), [2, 5]);
});

test('every button has an accessible name', () => {
    const offenders = [];
    for (const file of vueFiles(root)) {
        for (const line of unnamedButtons(readFileSync(file, 'utf8'))) {
            offenders.push(`${relative(root, file).split('\\').join('/')}:${line}`);
        }
    }
    assert.deepEqual(offenders, []);
});
