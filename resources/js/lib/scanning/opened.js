// What the station says after a scanned document opens (or reopens) its
// session.

/**
 * `hold` is the server's refusal for a pick reopened on an order held since it
 * started (backorder, street date, approval, status): the picker hears the
 * error tone and is told to abandon it, instead of being prompted to pick.
 *
 * Returns { kind, text } for say().
 */
export function openedFeedback({ label, prompt, hold, abandonHint }) {
    if (hold) {
        return { kind: 'error', text: `${hold} ${abandonHint}` };
    }

    return { kind: 'success', text: `${label}. ${prompt}` };
}
