<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\User;

use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Rules\UniqueUserEmail;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Validates updating a user via the REST API. Same fields as the web form
 * (password optional); custom roles must be the caller's organization's own
 * or system roles. The escalation guards live in UserManagementService.
 */
final class UpdateUserRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var User $user */
        $user = $this->route('user');
        $organizationId = $this->user()->organization_id;
        // The user's own address, whatever its capitals, is not checked
        // again: one saved before addresses were compared case-insensitively
        // may share its letters with another account's.
        $keepsEmail = is_string($this->input('email'))
            && mb_strtolower(trim($this->input('email'))) === mb_strtolower((string) $user->email);

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', ...($keepsEmail ? [] : [new UniqueUserEmail($user->id)])],
            'password' => ['nullable', 'confirmed', Password::defaults()],
            'role' => ['required', 'in:admin,manager,member'],
            'role_ids' => ['nullable', 'array', 'max:100'],
            'role_ids.*' => ['integer', Rule::exists('roles', 'id')->where(
                fn (Builder $q) => $q->where('organization_id', $organizationId)->orWhereNull('organization_id')
            )],
        ];
    }
}
