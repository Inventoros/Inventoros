// Whether a blind receipt (no purchase order) still waits for the location to
// receive into before it takes an item. Products always need one, and so does
// a variant kept in bins (the lookup's `binned`: it has a bin, or its product
// has a location to start one at). A variant with neither is received without
// a location, as the server allows. Before an item is scanned it asks.

export function awaitsReceiveLocation({ reference, location, variant = null }) {
    if (reference || location) {
        return false;
    }

    return !(variant && variant.binned === false);
}
