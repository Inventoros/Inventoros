// The validation messages for a field and everything under it: an array or
// object field fails as `filters.2.value` or `sort.field`, never as
// `filters`, so a page that only reads errors.filters shows nothing.

/**
 * @param {Record<string, string|string[]>|null|undefined} errors
 * @param {string} field
 * @returns {string[]} distinct messages, in the order the server sent them
 */
export function fieldErrors(errors, field) {
    const messages = Object.entries(errors || {})
        .filter(([key]) => key === field || key.startsWith(`${field}.`))
        .flatMap(([, message]) => (Array.isArray(message) ? message : [message]))
        .filter(Boolean);

    return [...new Set(messages)];
}
