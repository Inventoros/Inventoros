// Runs with Node's built-in test runner: `npm run test:js`.
//
// Saving a role from the edit page replaces its permission sets with the
// `permission_set_ids` the form sends. The form sent none, and the server
// then read a missing list as an empty one, so saving any change to a role,
// even its description, took every permission set off it and its users lost
// those permissions. (The server now keeps the sets when the key is left
// out; RoleControllerTest covers that.)
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { parse } from 'vue/compiler-sfc';

const base = join(import.meta.dirname, '..', '..');
const read = (path) => readFileSync(join(base, path), 'utf8');

// Top-level keys of an Inertia useForm({...}) literal.
function formKeys(source) {
    const script = parse(source).descriptor.scriptSetup.content;
    const start = script.indexOf('useForm({');
    assert.ok(start > -1, 'the page has a useForm');
    let depth = 0;
    let body = '';
    for (const char of script.slice(start + 'useForm('.length)) {
        if (char === '{' || char === '[' || char === '(') depth++;
        if (char === '}' || char === ']' || char === ')') depth--;
        body += char;
        if (depth === 0) break;
    }
    const keys = [];
    let level = 0;
    for (const line of body.split('\n')) {
        const match = level === 1 && line.match(/^\s*(\w+):/);
        if (match) keys.push(match[1]);
        for (const char of line) {
            if ('{[('.includes(char)) level++;
            if ('}])'.includes(char)) level--;
        }
    }
    return keys;
}

test('the role edit form sends every field the update validates', () => {
    const rules = read('app/Http/Requests/Admin/Role/UpdateRoleRequest.php');
    const validated = [...rules.matchAll(/^\s*'(\w+)' =>/gm)].map((m) => m[1]);
    const sent = formKeys(read('resources/js/Pages/Admin/Roles/Edit.vue'));
    assert.deepEqual(validated.filter((key) => !sent.includes(key)), []);
});

test('the role edit form starts from the sets the role already has', () => {
    const page = read('resources/js/Pages/Admin/Roles/Edit.vue');
    assert.match(page, /selectedSetIds: \{ type: Array/);
    assert.match(page, /permission_set_ids: \[\.\.\.props\.selectedSetIds\]/);
    assert.match(read('app/Http/Controllers/Admin/RoleController.php'), /'selectedSetIds' => \$role->permissionSets->pluck\('id'\)/);
});

test('a switched-off set the role still has is listed as inactive, so it can be removed', () => {
    const page = read('resources/js/Pages/Admin/Roles/Edit.vue');
    assert.match(page, /<Badge v-if="set\.is_active === false" variant="warning" size="sm">\{\{ t\('common\.inactive'\) \}\}<\/Badge>/);
});
