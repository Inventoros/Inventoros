// Runs with Node's built-in test runner: `npm run test:js`.
//
// A button that posts to a route behind `permission:` middleware must be
// hidden from users who lack that permission; otherwise they press it and
// land on a 403 page. lib/routePermissions.js covers the pages (GET routes);
// this covers the actions (POST, PUT, PATCH, DELETE).
//
// For every click handler that calls router.post/put/patch/delete on such a
// route, the button's own v-if (or an ancestor's) must name one of the
// route's permissions, directly or through a computed it uses, or test a
// server-computed `can...` flag (canManage, portal.canManageContacts). An
// action on a page whose own route already needs the permission (the
// resource's show and index pages) needs no gate.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { parse } from 'vue/compiler-sfc';
import { ROUTE_PERMISSIONS } from '../../resources/js/lib/routePermissions.js';

const base = join(import.meta.dirname, '..', '..');
const root = join(base, 'resources', 'js');

// Non-GET route name -> the permissions any of which it accepts.
function actionPermissions() {
    const map = {};
    const dir = join(base, 'routes', 'web');
    for (const file of readdirSync(dir)) {
        for (const line of readFileSync(join(dir, file), 'utf8').split('\n')) {
            const route = line.match(/Route::(?:post|put|patch|delete)\(.*->name\('([^']+)'\)/);
            const permission = line.match(/permission:([a-z_|,]+)/);
            if (route && permission) map[route[1]] = permission[1].split(',')[0].split('|');
        }
    }
    return map;
}

// Whether the resource's own pages already need one of the permissions,
// e.g. work-orders.start (manage_stock) from the work order page.
function pageAlreadyRequires(route, needed) {
    const prefix = route.split('.').slice(0, -1).join('.');
    const pages = [`${prefix}.show`, `${prefix}.index`].filter((name) => ROUTE_PERMISSIONS[name]);
    return pages.length > 0 && pages.every((name) => ROUTE_PERMISSIONS[name].some((spec) => {
        const [list, guard] = spec.split(',');
        return guard !== 'all' && list.split('|').every((permission) => needed.includes(permission));
    }));
}

function vueFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return vueFiles(path);
        return name.endsWith('.vue') ? [path] : [];
    });
}

function ungatedActions(source, permissions) {
    const { descriptor } = parse(source);
    if (!descriptor.template) return [];
    const script = `${descriptor.script?.content || ''}\n${descriptor.scriptSetup?.content || ''}`;

    // handler name -> routes it sends to
    const sends = {};
    for (const match of script.matchAll(/const (\w+) = (?:async )?\([^)]*\) => (\{[\s\S]*?\n\};|[^\n]*)/g)) {
        const routes = [...match[2].matchAll(/router\.(?:post|put|patch|delete)\(\s*route\('([^']+)'/g)].map((m) => m[1]);
        if (routes.length) sends[match[1]] = routes;
    }
    // computed name -> its body, so `v-if="canCancel"` counts as a gate
    const computeds = Object.fromEntries([...script.matchAll(/const (\w+) = computed\(([^\n]*(?:\n(?!const )[^\n]*)*)/g)].map((m) => [m[1], m[2]]));
    const expand = (condition) => condition.replace(/\b\w+\b/g, (word) => (computeds[word] ? `(${computeds[word]})` : word));

    const offenders = [];
    const walk = (nodes, conditions) => {
        for (const node of nodes || []) {
            if (node.type === 9) {
                for (const branch of node.branches) walk(branch.children, [...conditions, branch.condition?.content || '']);
                continue;
            }
            if (node.type !== 1) continue;
            const own = node.props
                .filter((p) => p.type === 7 && ['if', 'else-if', 'show'].includes(p.name))
                .map((p) => p.exp?.content || '');
            const all = [...conditions, ...own];
            const click = node.props.find((p) => p.type === 7 && p.name === 'on' && p.arg?.content === 'click')?.exp?.content || '';
            const handler = click.match(/^(\w+)/)?.[1];
            for (const route of sends[handler] || []) {
                const needed = permissions[route];
                if (!needed || pageAlreadyRequires(route, needed)) continue;
                const gate = expand(all.join(' && '));
                if (needed.some((name) => gate.includes(`'${name}'`)) || /\bcan[A-Z]\w*/.test(gate)) continue;
                offenders.push({ line: node.loc.start.line, handler, route });
            }
            walk(node.children, all);
        }
    };
    walk(descriptor.template.ast.children, []);
    return offenders;
}

test('the route table yields the action permissions', () => {
    const permissions = actionPermissions();
    assert.deepEqual(permissions['products.duplicate'], ['create_products']);
    assert.deepEqual(permissions['customers.destroy'], ['delete_customers']);
    assert.equal(pageAlreadyRequires('work-orders.start', ['manage_stock']), true);
    assert.equal(pageAlreadyRequires('customers.destroy', ['delete_customers']), false);
});

test('the check flags an ungated action and accepts a gated one', () => {
    const permissions = { 'things.destroy': ['delete_things'] };
    const page = (gate) => `<script setup>
const canDelete = computed(() => hasPermission('delete_things'));
const destroy = () => {
    router.delete(route('things.destroy', 1));
};
</script>
<template><div><button ${gate} @click="destroy">x</button></div></template>`;
    assert.equal(ungatedActions(page(''), permissions).length, 1);
    assert.equal(ungatedActions(page(`v-if="hasPermission('delete_things')"`), permissions).length, 0);
    assert.equal(ungatedActions(page('v-if="canDelete"'), permissions).length, 0);
});

test('actions behind a permission are hidden from users without it', () => {
    const permissions = actionPermissions();
    const offenders = [];
    for (const file of vueFiles(root)) {
        const name = relative(root, file).split('\\').join('/');
        for (const { line, handler, route } of ungatedActions(readFileSync(file, 'utf8'), permissions)) {
            offenders.push(`${name}:${line} ${handler} -> ${route}`);
        }
    }
    assert.deepEqual(offenders, []);
});
