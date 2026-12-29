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

/** WCAG relative luminance of an `H S% L%` token. */
function luminance(token) {
    const [h, s, l] = token.split(/\s+/).map(parseFloat);
    const channel = (n) => {
        const k = (n + h / 30) % 12;
        const value = l / 100 - (s / 100) * Math.min(l / 100, 1 - l / 100) * Math.max(-1, Math.min(k - 3, 9 - k, 1));

        return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    };

    return 0.2126 * channel(0) + 0.7152 * channel(8) + 0.0722 * channel(4);
}

function contrast(a, b) {
    const [high, low] = [luminance(a), luminance(b)].sort((x, y) => y - x);

    return (high + 0.05) / (low + 0.05);
}

test('a ticked text-brand checkbox keeps 3:1 against its white tick in both themes', async () => {
    const source = readFileSync(resolve(cssDir, 'app.css'), 'utf8');
    const compiler = await compile(source, { base: cssDir, onDependency: () => {} });
    const css = unlayered(compiler.build(['text-brand'])).replace(/\/\*[\s\S]*?\*\//g, '');
    const tokens = readFileSync(resolve(cssDir, 'design-tokens.css'), 'utf8');
    const dark = tokens.slice(tokens.indexOf('.dark {'));
    const light = tokens.slice(0, tokens.indexOf('.dark {'));
    const token = (block, name) => new RegExp(`${name}:\\s*([\\d.]+ [\\d.]+% [\\d.]+%)`).exec(block)[1];

    for (const state of ['checked', 'indeterminate']) {
        for (const [theme, block] of [['light', light], ['dark', dark]]) {
            // Unless a rule says otherwise the fill is currentColor, which
            // text-brand sets to --accent.
            let name = '--accent';

            for (const [, selectors, body] of css.matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
                const applies = selectors.split(',').some((selector) => selector.includes(`:${state}`)
                    && selector.includes('.text-brand')
                    && (theme === 'dark' || !selector.includes('.dark')));
                const fill = applies && /background-color:\s*hsl\(var\((--[\w-]+)\)\)/.exec(body);

                if (fill) {
                    name = fill[1];
                }
            }

            const ratio = contrast(token(block, name), '0 0% 100%');
            assert.ok(ratio >= 3, `${theme} ${state}: ${name} gives ${ratio.toFixed(2)}:1`);
        }
    }
});
