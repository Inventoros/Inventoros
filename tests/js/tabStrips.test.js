// Runs with Node's built-in test runner: `npm run test:js`.
//
// Buttons that switch which panel of a page shows are tabs: a screen reader
// must hear "tab, 1 of 2, selected", and arrow keys move between them. Plain
// buttons (even with aria-pressed) read as toggles. Pages use
// Components/ui/SectionTabs.vue, or role="tab" with aria-selected.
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

// Buttons whose click sets a `tab` or `...Tab` variable, without role="tab".
function tabButtonsWithoutTabRole(source) {
    const template = parse(source).descriptor.template;
    if (!template) return [];
    const lines = [];
    const walk = (nodes) => {
        for (const node of nodes || []) {
            if (node.type === 9) { node.branches.forEach((branch) => walk(branch.children)); continue; }
            if (node.type === 11) { walk(node.children); continue; }
            if (node.type !== 1) continue;
            if (node.tag === 'button' || node.tag === 'Button') {
                const click = node.props.find((p) => p.type === 7 && p.name === 'on' && p.arg?.content === 'click')?.exp?.content || '';
                const isTab = node.props.some((p) => p.type === 6 && p.name === 'role' && p.value?.content === 'tab');
                if (/^\s*(?:\w*Tab|tab)\s*=[^=]/.test(click) && !isTab) lines.push(node.loc.start.line);
            }
            walk(node.children);
        }
    };
    walk(template.ast.children);
    return lines;
}

test('the check flags a tab strip made of plain buttons', () => {
    assert.deepEqual(tabButtonsWithoutTabRole(`<template><nav>
<button :aria-pressed="activeTab === 'a'" @click="activeTab = 'a'">A</button>
<button role="tab" :aria-selected="activeTab === 'b'" @click="activeTab = 'b'">B</button>
<button @click="tableRows = []">C</button>
</nav></template>`), [2]);
});

test('buttons that switch page panels are tabs', () => {
    const offenders = [];
    for (const file of vueFiles(root)) {
        for (const line of tabButtonsWithoutTabRole(readFileSync(file, 'utf8'))) {
            offenders.push(`${relative(root, file).split('\\').join('/')}:${line}`);
        }
    }
    assert.deepEqual(offenders, []);
});
