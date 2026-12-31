// Runs with Node's built-in test runner: `npm run test:js`.
//
// A shared component is rendered on pages with different permissions, so a
// link it shows to a permission-gated page (lib/routePermissions.js) must be
// gated itself: by canVisit('route.name'), a permission check, or a
// server-computed `can...` flag. Otherwise a user who may create products
// but not suppliers is offered "Create a supplier" and gets a 403 page.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { parse } from 'vue/compiler-sfc';
import { ROUTE_PERMISSIONS } from '../../resources/js/lib/routePermissions.js';

const components = join(import.meta.dirname, '..', '..', 'resources', 'js', 'Components');

// file -> routes whose link is only reachable by users who hold the permission.
const RENDERED_ONLY_WITH_PERMISSION = {
    // Opened from ShipmentsPanel, which the order page renders only with view_shipments.
    'Shipping/ShipOrderModal.vue': ['shipments.label'],
};

function vueFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return vueFiles(path);
        return name.endsWith('.vue') ? [path] : [];
    });
}

function ungatedLinks(source) {
    const { descriptor } = parse(source);
    if (!descriptor.template) return [];
    const found = [];
    const walk = (nodes, conditions) => {
        for (const node of nodes || []) {
            if (node.type === 9) {
                // A v-if chain: every branch sees the conditions of the chain.
                const chain = node.branches.map((branch) => branch.condition?.content || '');
                for (const branch of node.branches) walk(branch.children, [...conditions, ...chain]);
                continue;
            }
            if (node.type !== 1) continue;
            const own = node.props.filter((p) => p.type === 7 && ['if', 'else-if', 'show'].includes(p.name)).map((p) => p.exp?.content || '');
            const all = [...conditions, ...own];
            const href = node.props.find((p) => p.type === 7 && p.name === 'bind' && p.arg?.content === 'href')?.exp?.content || '';
            for (const [, name] of href.matchAll(/route\('([a-z.-]+)'/g)) {
                const specs = ROUTE_PERMISSIONS[name];
                if (!specs) continue;
                const gate = all.join(' && ');
                const permissions = specs.flatMap((spec) => spec.split(',')[0].split('|'));
                if (gate.includes(`canVisit('${name}')`) || permissions.some((p) => gate.includes(`'${p}'`)) || /\bcan[A-Z]\w*|\.can_\w+/.test(gate)) continue;
                found.push({ line: node.loc.start.line, route: name });
            }
            walk(node.children, all);
        }
    };
    walk(descriptor.template.ast.children, []);
    return found;
}

test('the check accepts a gated link and flags a bare one', () => {
    assert.deepEqual(ungatedLinks(`<template><Link :href="route('suppliers.create')">New</Link></template>`), [{ line: 1, route: 'suppliers.create' }]);
    assert.deepEqual(ungatedLinks(`<template><Link v-if="canVisit('suppliers.create')" :href="route('suppliers.create')">New</Link></template>`), []);
    assert.deepEqual(ungatedLinks(`<template><Link :href="route('dashboard')">Home</Link></template>`), []);
});

test('links in shared components to gated pages are gated', () => {
    const offenders = [];
    for (const file of vueFiles(components)) {
        const name = relative(components, file).split('\\').join('/');
        const allowed = new Set(RENDERED_ONLY_WITH_PERMISSION[name] || []);
        for (const { line, route } of ungatedLinks(readFileSync(file, 'utf8'))) {
            if (!allowed.has(route)) offenders.push(`${name}:${line} ${route}`);
        }
    }
    assert.deepEqual(offenders, []);
});
