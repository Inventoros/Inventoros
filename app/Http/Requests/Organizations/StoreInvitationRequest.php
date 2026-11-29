<?php

declare(strict_types=1);

namespace App\Http\Requests\Organizations;

final class StoreInvitationRequest extends MemberAccessRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
        ] + parent::rules();
    }
}
