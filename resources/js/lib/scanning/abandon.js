// Pure helpers for Esc / CMD:CANCEL and the two-step Abandon of a document
// session (pick, verify, count). Esc only ever drops the pending scan;
// discarding a session takes Abandon twice in a row.

const SESSION_WORKFLOWS = ['pick', 'verify', 'count'];

/** An open pick, verify or count session on a document: the sessions Abandon applies to. */
export function isAbandonable(session, workflow) {
    return Boolean(session && session.status === 'open' && session.reference && SESSION_WORKFLOWS.includes(workflow));
}

/**
 * What Esc / CMD:CANCEL does: 'drop' the pending scan, 'nothing' (say how to
 * abandon, no request) in an open document session, otherwise 'home'.
 */
export function cancelAction({ hadPending, abandonable }) {
    if (hadPending) return 'drop';

    return abandonable ? 'nothing' : 'home';
}

/**
 * The arm / disarm step. `armed` is the session id Abandon was armed for (or
 * null), `sessionId` the open session, `input` one of 'abandon', 'cancel'
 * (Esc, CMD:CANCEL) or 'other' (any scan, command or Enter).
 *
 * Returns the new armed id and what to do: 'arm' (first Abandon), 'discard'
 * (second Abandon, post the cancel), 'kept' (Esc while armed) or null.
 */
export function abandonStep(armed, sessionId, input) {
    const isArmed = armed !== null && armed !== undefined && armed === sessionId;

    if (input === 'abandon') {
        return isArmed ? { armed: null, action: 'discard' } : { armed: sessionId, action: 'arm' };
    }

    return { armed: null, action: isArmed && input === 'cancel' ? 'kept' : null };
}

/** Units recorded on the session lines, as the station holds them. */
export function unitsOnLines(lines) {
    return (lines ?? []).reduce((sum, line) => sum + (Number(line.quantity) || 0), 0);
}
