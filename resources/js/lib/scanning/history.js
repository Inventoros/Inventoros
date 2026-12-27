// Pure helpers for the station history (newest scan first, as the station holds it).

const CHANGING = ['applied', 'held', 'recorded'];

/**
 * The scan F8 / CMD:UNDO acts on: the newest scan that changed or recorded
 * something. Lookups, refusals and undo scans are skipped; an older undoable
 * scan is never reached past a newer one that cannot be undone.
 *
 * refusal is null when the scan can be undone, otherwise 'pending', 'held',
 * 'not_undoable', or 'nothing' when there is no such scan.
 */
export function undoTarget(history) {
    const scan = (history ?? []).find((s) => s.action !== 'undo' && CHANGING.includes(s.outcome) && !s.undone);
    if (!scan) {
        return { scan: null, refusal: 'nothing' };
    }
    if (scan.undoable) {
        return { scan, refusal: null };
    }
    if (scan.undo_pending) {
        return { scan, refusal: 'pending' };
    }
    if (scan.outcome === 'held') {
        return { scan, refusal: 'held' };
    }

    return { scan, refusal: 'not_undoable' };
}

/**
 * Tone for a returned scan. A duplicate (a retried request) uses the tone of
 * the original outcome, so a refusal stays an error.
 */
export function toneFor(outcome) {
    return { applied: 'success', recorded: 'recorded', held: 'held', refused: 'error' }[outcome] ?? 'info';
}
