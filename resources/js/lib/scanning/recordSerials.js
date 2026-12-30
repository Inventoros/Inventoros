// "Record scanned serials" at Verify. A serial scanned at Verify that core did
// not assign to the order, but that is free, can be recorded on its order line
// when the session is finished. Plain Done never asks for it, so Verify changes
// nothing unless the user picks this. The server says how many free serials the
// session holds and whether this user may record them (session.record_serials),
// and checks everything again.

/** Whether to offer "Record scanned serials" next to Done. */
export function offersRecordSerials(session) {
    if (!session || session.workflow !== 'verify' || session.status !== 'open') {
        return false;
    }

    const record = session.record_serials;

    return Boolean(record && record.allowed && record.free > 0);
}

/** The body of the complete request: empty for plain Done. */
export function completePayload(recordSerials) {
    return recordSerials ? { record_serials: true } : {};
}

/** One line of the summary's recorded serials. */
export function recordedSerialText(t, row) {
    return row.replaced
        ? t('scanStation.station.recordedSerial', { serial: row.serial, replaced: row.replaced })
        : t('scanStation.station.recordedSerialAssigned', { serial: row.serial });
}

/**
 * The body that records the serial of a unit verified without it (the scan
 * history's "Record serial"), or null when nothing was entered. The client id
 * stays the same for the open form, so a double submit is applied once.
 */
export function resolveSerialPayload(text, clientId) {
    const serial = String(text ?? '').trim();

    return serial === '' ? null : { serial, client_id: clientId };
}

/** The message of a refused or failed "Record serial" request, if the server sent one. */
export function resolveSerialError(response) {
    return response?.data?.scan?.message || response?.data?.message || null;
}
