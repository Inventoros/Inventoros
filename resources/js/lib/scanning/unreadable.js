// "Unreadable" at Verify: after the station refuses the plain barcode of a
// serial-tracked product (refusal code serial_required), a user with
// verify_without_serial can send that scan again with serial_unreadable, and
// the unit is verified without its serial.
//
// The server remembers a refused scan under its client id, so the resend must
// go out under a new one. The sender keys a scan by its url and payload, and
// the flag changes the payload, so the resend never reuses the refused id.

export const SERIAL_REQUIRED = 'serial_required';

/**
 * The refused scan to offer Unreadable for, as `{ url, payload }`, or null
 * when `scan` is anything but a serial_required refusal or the scan was for
 * more than one unit (the override covers one unit at a time).
 */
export function unreadableRetry(scan, url, payload) {
    if (!scan || scan.outcome !== 'refused' || scan.refusal_code !== SERIAL_REQUIRED) {
        return null;
    }
    if ((payload?.quantity ?? 1) !== 1) {
        return null;
    }

    return { url, payload };
}

/** Whether to show Unreadable: a refused scan to resend and a user who may. */
export function offersUnreadable(retry, allowed) {
    return Boolean(allowed && retry);
}

/** The request that resends the refused scan with the flag set. */
export function unreadableRequest(retry) {
    return { url: retry.url, payload: { ...retry.payload, serial_unreadable: true } };
}
