<?php

declare(strict_types=1);

namespace App\Compatibility;

use Illuminate\Auth\Access\Gate as BaseGate;

/**
 * Looks a policy up under either name of a model: $user->can('create',
 * \App\Models\Order\Order::class) passes a plain string, and a plugin may
 * register its policy for one.
 */
class Gate extends BaseGate
{
    public function policy($class, $policy)
    {
        return parent::policy(is_string($class) ? ClassNames::current($class) : $class, $policy);
    }

    public function getPolicyFor($class)
    {
        return parent::getPolicyFor(is_string($class) ? ClassNames::current($class) : $class);
    }
}
