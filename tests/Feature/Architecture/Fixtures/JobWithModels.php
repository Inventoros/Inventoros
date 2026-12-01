<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture\Fixtures;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Queue\SerializesModels;

/**
 * A plugin's job, written with the 2.x names.
 */
final class JobWithModels
{
    use SerializesModels;

    public function __construct(public User $user, public Customer $customer) {}
}
