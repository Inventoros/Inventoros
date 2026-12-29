// The reason a request was refused with 422, as the server worded it, or
// null for any other failure (network, 403, 500), which callers show with
// their own generic text. The first field error is preferred, because
// Laravel's top-level message adds "(and N more errors)" to it.
export function validationMessage(error) {
    const response = error?.response;
    if (response?.status !== 422) return null;

    const errors = response.data?.errors;
    if (errors && typeof errors === 'object') {
        for (const value of Object.values(errors)) {
            const first = Array.isArray(value) ? value[0] : value;
            if (typeof first === 'string' && first.trim() !== '') return first;
        }
    }

    const message = response.data?.message;

    return typeof message === 'string' && message.trim() !== '' ? message : null;
}
