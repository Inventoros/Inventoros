<?php

declare(strict_types=1);

namespace App\Compatibility;

use Illuminate\Events\Dispatcher;

/**
 * Accepts 2.x class names when listening: both a class ("App\Models\...") and
 * a model event ("eloquent.created: App\Models\Order\Order").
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

    private static function currentName(string $event): string
    {
        if (str_starts_with($event, 'eloquent.') && str_contains($event, ': ')) {
            [$name, $class] = explode(': ', $event, 2);

            return $name.': '.ClassNames::current($class);
        }

        return ClassNames::current($event);
    }
}
