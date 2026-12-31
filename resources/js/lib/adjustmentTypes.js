// Every type the server books a stock adjustment with: the ones staff pick
// on the web form, the ones the API, GraphQL and MCP accept, and the ones
// orders, purchase order receipts, transfers and work orders write. Each has
// a label under stockAdjustments.types in every locale, so the ledger never
// shows a raw code such as "order_fulfillment".
// tests/js/adjustmentTypes.test.js checks this list against the server.

export const ADJUSTMENT_TYPES = [
    'manual', 'order', 'return', 'damage', 'loss', 'recount', 'correction', 'opening_stock',
    'count', 'transfer', 'increase', 'decrease', 'received', 'purchase',
    'order_fulfillment', 'order_cancellation',
    'assembly_consumption', 'assembly_production', 'assembly_reversal',
    'transfer_shipped', 'transfer_received', 'inter_company_out', 'inter_company_in',
];

/**
 * The translated label of an adjustment type. A type added by a plugin
 * (no translation) shows as it is stored.
 *
 * @param {string|null|undefined} type
 * @param {(key: string) => string} t
 * @param {(key: string) => boolean} te
 */
export function adjustmentTypeLabel(type, t, te) {
    if (!type) return '-';
    const key = `stockAdjustments.types.${type}`;

    return te(key) ? t(key) : type;
}
