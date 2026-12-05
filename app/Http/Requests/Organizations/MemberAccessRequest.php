<?php

declare(strict_types=1);

namespace App\Http\Requests\Organizations;

use App\Domains\Organizations\Services\OrganizationMembershipService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class MemberAccessRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'role' => ['required', Rule::in(OrganizationMembershipService::ROLES)],
            'role_ids' => ['sometimes', 'array', 'list'],
            'role_ids.*' => ['required', 'integer', 'distinct'],
            'warehouse_ids' => ['nullable', 'array', 'list'],
            'warehouse_ids.*' => ['required', 'integer', 'distinct'],
        ];
    }
}
