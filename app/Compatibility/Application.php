<?php

declare(strict_types=1);

namespace App\Compatibility;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Foundation\Application as BaseApplication;

/**
 * The container, treating a class and its 2.x name as the same binding.
 *
 * The container keys everything by name, so without this a plugin that
 * resolves, binds, extends or mocks App\Services\OrderService would get (or
 * replace) something other than what the core uses.
 */
class Application extends BaseApplication
{
    public function getAlias($abstract)
    {
        return parent::getAlias(self::currentName($abstract));
    }

    public function bind($abstract, $concrete = null, $shared = false)
    {
        parent::bind(self::currentName($abstract), $concrete, $shared);
    }

    public function scoped($abstract, $concrete = null)
    {
        parent::scoped(self::currentName($abstract), $concrete);
    }

    public function instance($abstract, $instance)
    {
        return parent::instance(self::currentName($abstract), $instance);
    }

    public function bound($abstract)
    {
        return parent::bound(self::currentName($abstract));
    }

    public function resolved($abstract)
    {
        return parent::resolved(self::currentName($abstract));
    }

    public function isShared($abstract)
    {
        return parent::isShared(self::currentName($abstract));
    }

    public function forgetInstance($abstract)
    {
        parent::forgetInstance(self::currentName($abstract));
    }

    protected function registerBaseServiceProviders()
    {
        parent::registerBaseServiceProviders();

        // Same construction as Illuminate\Events\EventServiceProvider.
        $this->singleton('events', fn ($app) => (new EventDispatcher($app))
            ->setQueueResolver(fn () => $app->make(QueueFactory::class))
            ->setTransactionManagerResolver(fn () => $app->bound('db.transactions') ? $app->make('db.transactions') : null));
    }

    private static function currentName(mixed $abstract): mixed
    {
        return is_string($abstract) ? ClassNames::current($abstract) : $abstract;
    }
}
