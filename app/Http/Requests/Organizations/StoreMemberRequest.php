<?php

declare(strict_types=1);

namespace App\Http\Requests\Organizations;

final class StoreMemberRequest extends MemberAccessRequest
{
    public function rules(): array
    {
        return ['user_id' => ['required', 'integer']] + parent::rules();
    }
}
