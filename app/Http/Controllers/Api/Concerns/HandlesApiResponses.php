<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Concerns;

use App\Domains\Approvals\Exceptions\ApprovalException;
use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Support\PageSize;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Shared REST conventions: capped pagination, tenant ownership checks that
 * answer 404 (never leaking another organization's ids), and the 422 error
 * envelope for domain state violations.
 */
trait HandlesApiResponses
{
    /**
     * The requested page size: 15 when missing, empty, non-numeric or below
     * 1, and capped at 100.
     */
    protected function perPage(Request $request): int
    {
        return PageSize::resolve($request->input('per_page'));
    }

    /**
     * A text filter from the query string, or null when it is missing,
     * empty or not a single value. An array (?search[]=a) is ignored like a
     * missing filter rather than reaching a string-typed query and failing
     * with a 500. Numbers count: JSON clients send numeric searches.
     */
    protected function filter(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $value = (string) $value;

        return $value === '' ? null : $value;
    }

    /**
     * A filter that may name several values: ?status=pending, or
     * ?status[]=pending&status[]=shipped as array-encoding clients send it.
     * Empty and non-scalar entries are dropped; null when none is left, so
     * the filter is skipped only when nothing usable was sent.
     *
     * @return list<string>|null
     */
    protected function filterValues(Request $request, string $key): ?array
    {
        $value = $request->input($key);
        $values = is_array($value) ? array_values($value) : [$value];

        $values = array_values(array_unique(array_filter(
            array_map(fn ($item) => is_string($item) || is_int($item) || is_float($item) ? (string) $item : '', $values),
            fn (string $item) => $item !== '',
        )));

        return $values === [] ? null : $values;
    }

    /**
     * Abort with the standard 404 envelope when the model belongs to another
     * organization. Used for tenant models without the global organization
     * scope, where route-model binding alone would resolve a foreign row.
     * The label names the record ("Invoice"): the message is its translated
     * ":label not found". Use ensureOwnedOr404() to give the whole message.
     */
    protected function ensureOwned(Request $request, Model $model, string $label): void
    {
        $this->ensureOwnedOr404($request, $model, __(':label not found', ['label' => __($label)]));
    }

    /**
     * As ensureOwned(), answering with the given (translated) message.
     */
    protected function ensureOwnedOr404(Request $request, Model $model, string $message): void
    {
        if ((int) $model->getAttribute('organization_id') !== (int) $request->user()->organization_id) {
            throw new HttpResponseException(response()->json([
                'message' => $message,
                'error' => 'not_found',
            ], 404));
        }
    }

    /**
     * Map a domain-service refusal to the 422 error envelope.
     */
    protected function stateError(BusinessRuleException $e, string $fallbackCode = 'invalid_state'): JsonResponse
    {
        return response()->json([
            'message' => $e->getMessage(),
            'error' => match (true) {
                $e instanceof InvalidStateException => $e->errorCode,
                $e instanceof ApprovalException => $e->reason,
                default => $fallbackCode,
            },
        ], 422);
    }
}
