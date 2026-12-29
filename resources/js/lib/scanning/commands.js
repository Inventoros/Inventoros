// Command barcodes and keyboard shorthands for the scan station, parsed in the
// browser so they act instantly. Mirrors app/Domains/Scanning/Support/Commands.php
// (tests/js/scanCommands.test.js keeps the two lists in step).

export const REASONS = ['manual', 'recount', 'damage', 'loss', 'return', 'correction'];
export const WORKFLOWS = ['receive', 'identify', 'locate', 'move', 'adjust', 'pick', 'verify', 'count'];
export const SIMPLE = ['CONFIRM', 'CANCEL', 'UNDO', 'DONE', 'ABANDON', 'ADD', 'REMOVE', 'RECOUNT', 'UNREADABLE', 'HOME'];
const MAX_QUANTITY = 99999;

export function isCommand(code) {
    return String(code ?? '').trim().toUpperCase().startsWith('CMD:');
}

/**
 * @returns {{name: string, value: (string|number|null)}|null}
 */
export function parseCommand(code) {
    const text = String(code ?? '').trim().toUpperCase();
    if (!text.startsWith('CMD:')) {
        return null;
    }
    const body = text.slice(4);

    if (SIMPLE.includes(body)) {
        return { name: body.toLowerCase(), value: null };
    }

    let match = body.match(/^QTY:(\d{1,4})$/);
    if (match && Number(match[1]) > 0) {
        return { name: 'qty', value: Number(match[1]) };
    }

    match = body.match(/^REASON:([A-Z_]+)$/);
    if (match && REASONS.includes(match[1].toLowerCase())) {
        return { name: 'reason', value: match[1].toLowerCase() };
    }

    match = body.match(/^MODE:([A-Z]+)$/);
    if (match && WORKFLOWS.includes(match[1].toLowerCase())) {
        return { name: 'mode', value: match[1].toLowerCase() };
    }

    return null;
}

/**
 * Typed quantity shorthand: "x12" or "*12" sets 12, "+5" adds stock, "-3"
 * removes stock (adjust). Plain numbers are codes (EAN, UPC and numeric SKUs
 * are numbers), so a quantity always needs its prefix.
 *
 * @returns {{quantity: number, sign: (1|-1|null)}|null}
 */
export function parseQuantity(text) {
    const match = String(text ?? '').trim().match(/^([xX*+-])(\d{1,5})$/);
    if (!match) {
        return null;
    }
    const quantity = Number(match[2]);
    if (quantity < 1 || quantity > MAX_QUANTITY) {
        return null;
    }

    return { quantity, sign: match[1] === '-' ? -1 : match[1] === '+' ? 1 : null };
}

/**
 * A fresh id for one scan. The server applies each id once, so a retry after
 * a network error can never apply the same scan twice. Letters and digits
 * only, at most 64 characters (the server's rule).
 */
export function newClientId() {
    const crypto = globalThis.crypto;
    if (crypto && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID().replace(/-/g, '');
    }

    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 12)}`;
}

/**
 * A scanner that bounces sends the same code twice within milliseconds.
 * The returned function answers whether a code repeats the one before it
 * within `windowMs`; a repeat is dropped and not remembered, so the window
 * runs from the first read.
 *
 * @returns {(code: string, now?: number) => boolean}
 */
export function duplicateFilter(windowMs = 300) {
    let lastCode = '';
    let lastAt = -Infinity;

    return (code, now = Date.now()) => {
        if (code !== '' && code === lastCode && now - lastAt < windowMs) {
            return true;
        }
        lastCode = code;
        lastAt = now;

        return false;
    };
}
