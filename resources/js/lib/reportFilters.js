// The filter rows the report builder sends, for saving and for the preview.
//
// Rows without a column or an operator are dropped. A value is always sent
// as text: the server validates filters.*.value as a string, and a filter on
// a number or money column renders an <input type="number">, which v-model
// turns into a JS number (Vue casts number inputs), so "price > 10" was
// refused with a validation error and the report never saved.

/**
 * @param {Array<{ field?: string, operator?: string, value?: unknown }>|null|undefined} filters
 * @returns {Array<{ field: string, operator: string, value: string|null }>}
 */
export function reportFilterPayload(filters) {
    return (filters || [])
        .filter((filter) => filter && filter.field && filter.operator)
        .map((filter) => ({
            field: filter.field,
            operator: filter.operator,
            value: filter.value === null || filter.value === undefined ? null : String(filter.value),
        }));
}
