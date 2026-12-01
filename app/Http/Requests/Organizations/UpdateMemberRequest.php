<?php

declare(strict_types=1);

namespace App\Http\Requests\Organizations;

use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use Illuminate\Validation\Rule;

final class UpdateMemberRequest extends MemberAccessRequest
{
    public User $member;

    protected function prepareForValidation(): void
    {
        $this->member = app(OrganizationMembershipService::class)->members((int) $this->user()->organization_id)
            ->findOrFail($this->route('member') ?? $this->route('user'));
    }

    public function rules(): array
    {
        return [
            'role' => ['nullable', Rule::in(OrganizationMembershipService::ROLES)],
            'role_ids' => ['present', 'array', 'list'],
        ] + parent::rules();
    }
}
