<?php

declare(strict_types=1);

namespace App\Compatibility;

use Illuminate\Events\Dispatcher;
use Illuminate\Support\Str;

/**
 * Accepts 2.x class names wherever an event is named: a class
 * ("App\Models\...") or a model event ("eloquent.created: App\Models\Order\Order").
 *
 * Exact names are translated to the current ones. A wildcard is kept as
 * written and matched against both the current and the 2.x name of each
 * event, because one 2.x namespace (App\Models\Inventory\*) now spans
 * several domains and has no single current equivalent.
 */
class EventDispatcher extends Dispatcher
{
    public function listen($events, $listener = null)
    {
        if (is_string($events)) {
            $events = self::currentName($events);
        } elseif (is_array($events)) {
            $events = array_map(fn ($event) => is_string($event) ? self::currentName($event) : $event, $events);
        }

        parent::listen($events, $listener);
    }

    public function hasListeners($eventName)
    {
        return parent::hasListeners(self::currentName($eventName));
    }

    public function hasWildcardListeners($eventName)
    {
        $previous = self::previousName($eventName);

        return parent::hasWildcardListeners($eventName)
            || ($previous !== $eventName && parent::hasWildcardListeners($previous));
    }

    public function dispatch($event, $payload = [], $halt = false)
    {
        return parent::dispatch(is_string($event) ? self::currentName($event) : $event, $payload, $halt);
    }

    public function forget($event)
    {
        parent::forget(self::currentName($event));
    }

    protected function getWildcardListeners($eventName)
    {
        $previous = self::previousName($eventName);

        if ($previous === $eventName) {
            return parent::getWildcardListeners($eventName);
        }

        $wildcards = [];

        foreach ($this->wildcards as $key => $listeners) {
            if (Str::is($key, $eventName) || Str::is($key, $previous)) {
                foreach ($listeners as $listener) {
                    $wildcards[] = $this->makeListener($listener, true);
                }
            }
        }

        return $this->wildcardsCache[$eventName] = $wildcards;
    }

    private static function currentName(string $event): string
    {
        return self::translate($event, ClassNames::current(...));
    }

    private static function previousName(string $event): string
    {
        return self::translate($event, ClassNames::previous(...));
    }

    /**
     * @param  callable(string): string  $name
     */
    private static function translate(string $event, callable $name): string
    {
        if (str_contains($event, '*')) {
            return $event;
        }

        if (str_starts_with($event, 'eloquent.') && str_contains($event, ': ')) {
            [$action, $class] = explode(': ', $event, 2);

            return $action.': '.$name($class);
        }

        return $name($event);
    }
}
