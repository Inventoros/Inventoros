// Reads the fields of every useForm({...}) in a component and tells which
// of them never show their validation error. Used by formErrors.test.js.

// The top-level `key: value` pairs of an object literal's body.
function topLevelEntries(body) {
    const entries = [];
    let depth = 0;
    let quote = null;
    let current = '';
    for (let i = 0; i < body.length; i++) {
        const ch = body[i];
        if (quote) {
            current += ch;
            if (ch === quote && body[i - 1] !== '\\') quote = null;
            continue;
        }
        if (ch === "'" || ch === '"' || ch === '`') { quote = ch; current += ch; continue; }
        if ('([{'.includes(ch)) depth++;
        else if (')]}'.includes(ch)) depth--;
        if (ch === ',' && depth === 0) { entries.push(current); current = ''; continue; }
        current += ch;
    }
    entries.push(current);
    return entries
        .map((entry) => entry.replace(/\/\/[^\n]*/g, '').trim())
        .map((entry) => entry.match(/^['"]?(\w+)['"]?\s*(?::\s*([\s\S]*))?$/))
        .filter(Boolean)
        .map(([, key, value]) => ({ key, value: (value ?? key).trim() }));
}

// A checkbox-style field: its starting value is a boolean, or it is bound to
// a checkbox.
const isCheckbox = (source, form, key) => new RegExp(
    `<(input|Checkbox)\\b[^>]*(type="checkbox"[^>]*v-model(:checked)?="${form}\\.${key}"|v-model(:checked)?="${form}\\.${key}"[^>]*type="checkbox")`,
).test(source) || new RegExp(`<Checkbox\\b[^>]*v-model:checked="${form}\\.${key}"`).test(source);
const isBoolean = (value) => /^(true|false)$|^!!|^Boolean\(|\?\?\s*(true|false)$|\|\|\s*(true|false)$|(===|!==)/.test(value);

/**
 * @param {string} source a .vue file
 * @returns {Array<{ form: string, field: string }>} fields whose error is never rendered
 */
export function fieldsWithoutErrors(source) {
    const missing = [];
    for (const match of source.matchAll(/(?:const|let)\s+(\w+)\s*=\s*useForm\(\s*(?:'[^']*'\s*,\s*)?\{/g)) {
        const form = match[1];
        const open = match.index + match[0].length - 1;
        let depth = 0;
        let close = open;
        for (; close < source.length; close++) {
            if (source[close] === '{') depth++;
            else if (source[close] === '}' && --depth === 0) break;
        }
        const rest = source.slice(0, open) + source.slice(close);
        // The whole error bag is shown (a list, ActionError, a summary).
        const bag = new RegExp(`(in|of)\\s+${form}\\.errors\\b|(values|keys|entries)\\(${form}\\.errors\\)|:errors="${form}\\.errors"`);
        if (bag.test(rest)) continue;
        for (const { key, value } of topLevelEntries(source.slice(open + 1, close))) {
            if (isBoolean(value) || isCheckbox(source, form, key)) continue;
            const shown = new RegExp(
                `${form}\\.errors(\\.${key}\\b|\\[['"\`]${key}['"\`.])|ErrorAttrs\\(['"]${key}['"]|errorFor\\(['"]${key}['"]|fieldErrors\\(${form}\\.errors,\\s*['"]${key}['"]`,
            );
            if (!shown.test(rest)) missing.push({ form, field: key });
        }
    }
    return missing;
}
