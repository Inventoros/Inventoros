import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { compile } from '@tailwindcss/node';

const cssDir = resolve(dirname(fileURLToPath(import.meta.url)), '../../resources/css');

/** The built stylesheet with every `@layer` block taken out. */
function unlayered(css) {
    let out = '';

    for (let i = 0; i < css.length; i++) {
        const block = css.startsWith('@layer ', i) && /^@layer [\w., -]+\{/.exec(css.slice(i, i + 200));

        if (!block) {
            out += css[i];
            continue;
        }

        let depth = 1;
        for (i += block[0].length; depth > 0 && i < css.length; i++) {
            if (css[i] === '{') depth++;
            if (css[i] === '}') depth--;
        }
        i--;
    }

    return out;
}

test('ticked and indeterminate checkboxes keep their fill over background utilities', async () => {
    const source = readFileSync(resolve(cssDir, 'app.css'), 'utf8');
    const compiler = await compile(source, { base: cssDir, onDependency: () => {} });
    const css = unlayered(compiler.build(['bg-surface-canvas']));

    // A cascade layer loses to nothing outside it, so only unlayered rules count.
    for (const [state, image] of [['checked', '%3cpath d='], ['indeterminate', 'stroke-linecap']]) {
        const rule = new RegExp(`input\\[type=['"]checkbox['"]\\]:${state}\\b[^{}]*\\{([^}]*)\\}`, 'g');
        const bodies = [...css.matchAll(rule)].map((match) => match[1]).join('\n');

        assert.match(bodies, /background-color:\s*currentColor/i, `${state}: no unlayered fill`);
        assert.ok(bodies.includes(image), `${state}: no unlayered tick image`);
    }
});
