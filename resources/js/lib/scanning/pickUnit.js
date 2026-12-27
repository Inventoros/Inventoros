// Pure helper for a product scan in pick: which scanned serial or lot goes
// with the line, and whether the station has to wait for one.

/**
 * `tracking` is what the session line records: 'serial', 'batch' or null. Null
 * also covers a product with no session line (one freed after the session
 * opened, or edited since), whose tracking the station does not know: whatever
 * was scanned is sent, and the server ignores it on untracked lines.
 *
 * `awaitUnit` is the kind of unit still to be scanned, or null.
 */
export function pickUnit(found, tracking) {
    const serial = found.serial ?? null;
    const batch = found.batch ?? null;

    if (tracking === 'serial') return { serial, batch: null, awaitUnit: serial ? null : 'serial' };
    if (tracking === 'batch') return { serial: null, batch, awaitUnit: batch ? null : 'batch' };

    return { serial, batch, awaitUnit: null };
}
