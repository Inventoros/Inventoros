// Whether a blind receipt (no purchase order) still waits for the location to
// receive into before it takes an item. Variants too: they keep their stock
// per bin, and only one with no bin yet may come in without a location, which
// the station cannot tell, so it asks for products and variants alike.

export function awaitsReceiveLocation({ reference, location }) {
    return !reference && !location;
}
