// The new stock transfer form's starting values: blank, or a suggested
// transfer (one product line) when the page was opened with one.
export function transferFormFromPrefill(prefill = null) {
    return {
        from_location_id: prefill?.from_location_id ?? '',
        to_location_id: prefill?.to_location_id ?? '',
        notes: '',
        items: [
            {
                product_id: prefill?.product_id ?? '',
                product_variant_id: prefill?.product_variant_id ?? '',
                quantity: prefill?.quantity ?? 1,
                notes: '',
            },
        ],
    };
}
