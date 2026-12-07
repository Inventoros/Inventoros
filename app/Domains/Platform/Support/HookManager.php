<?php

declare(strict_types=1);

namespace App\Domains\Platform\Support;

use App\Compatibility\ClassNames;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Manager for WordPress-style action and filter hooks.
 *
 * Provides a plugin-friendly hook system that allows external code
 * to register callbacks for actions and filters throughout the application.
 */
final class HookManager
{
    public const DEFAULT_PRIORITY = 10;

    /**
     * Registered action hooks grouped by tag and priority.
     *
     * @var array<string, array<int, array<callable>>>
     */
    protected array $actions = [];

    /**
     * Registered filter hooks grouped by tag and priority.
     *
     * @var array<string, array<int, array<callable>>>
     */
    protected array $filters = [];

    /**
     * Add an action hook
     *
     * @param string $tag The name of the action
     * @param callable $callback The function to call
     * @param int $priority Priority (lower numbers run first)
     * @return void
     */
    public function addAction(string $tag, callable $callback, int $priority = 10): void
    {
        $this->actions[$tag][$priority][] = $callback;
    }

    /**
     * Execute all callbacks registered for an action
     *
     * @param string $tag The action name
     * @param mixed ...$args Arguments to pass to callbacks
     * @return void
     */
    public function doAction(string $tag, ...$args): void
    {
        if (!isset($this->actions[$tag])) {
            return;
        }

        // Sort by priority
        ksort($this->actions[$tag]);

        foreach ($this->actions[$tag] as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                // Isolate plugin callbacks: one throwing handler must not
                // crash the request. Log the failure and continue with the
                // remaining callbacks at this and subsequent priorities.
                try {
                    self::isolated(fn () => call_user_func_array($callback, $args));
                } catch (Throwable $e) {
                    Log::error('Plugin action hook threw an exception', [
                        'tag' => $tag,
                        'priority' => $priority,
                        'error' => $e->getMessage(),
                        'exception' => $e::class,
                    ]);
                }
            }
        }
    }

    /**
     * Check if an action has callbacks
     *
     * @param string $tag The action name
     * @return bool
     */
    public function hasAction(string $tag): bool
    {
        return isset($this->actions[$tag]) && !empty($this->actions[$tag]);
    }

    /**
     * Remove an action hook
     *
     * @param string $tag The action name
     * @param callable|null $callback The specific callback to remove (null removes all)
     * @return void
     */
    public function removeAction(string $tag, ?callable $callback = null): void
    {
        if ($callback === null) {
            unset($this->actions[$tag]);
            return;
        }

        if (!isset($this->actions[$tag])) {
            return;
        }

        foreach ($this->actions[$tag] as $priority => $callbacks) {
            foreach ($callbacks as $index => $registeredCallback) {
                if (self::sameCallback($registeredCallback, $callback)) {
                    unset($this->actions[$tag][$priority][$index]);
                }
            }
        }
    }

    /**
     * Add a filter hook
     *
     * @param string $tag The name of the filter
     * @param callable $callback The function to call
     * @param int $priority Priority (lower numbers run first)
     * @return void
     */
    public function addFilter(string $tag, callable $callback, int $priority = 10): void
    {
        $this->filters[$tag][$priority][] = $callback;
    }

    /**
     * Apply all callbacks registered for a filter
     *
     * @param string $tag The filter name
     * @param mixed $value The value to filter
     * @param mixed ...$args Additional arguments
     * @return mixed The filtered value
     */
    public function applyFilters(string $tag, mixed $value, ...$args): mixed
    {
        if (!isset($this->filters[$tag])) {
            return $value;
        }

        // Sort by priority
        ksort($this->filters[$tag]);

        foreach ($this->filters[$tag] as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                // If a filter callback throws, log it and pass the current
                // $value through unchanged to the next callback — never
                // crash the request just because one plugin's filter is
                // buggy.
                try {
                    $value = self::isolated(fn () => call_user_func_array($callback, array_merge([$value], $args)));
                } catch (Throwable $e) {
                    Log::error('Plugin filter hook threw an exception', [
                        'tag' => $tag,
                        'priority' => $priority,
                        'error' => $e->getMessage(),
                        'exception' => $e::class,
                    ]);
                }
            }
        }

        return $value;
    }

    /**
     * Check if a filter has callbacks
     *
     * @param string $tag The filter name
     * @return bool
     */
    public function hasFilter(string $tag): bool
    {
        return isset($this->filters[$tag]) && !empty($this->filters[$tag]);
    }

    /**
     * Remove a filter hook
     *
     * @param string $tag The filter name
     * @param callable|null $callback The specific callback to remove (null removes all)
     * @return void
     */
    public function removeFilter(string $tag, ?callable $callback = null): void
    {
        if ($callback === null) {
            unset($this->filters[$tag]);
            return;
        }

        if (!isset($this->filters[$tag])) {
            return;
        }

        foreach ($this->filters[$tag] as $priority => $callbacks) {
            foreach ($callbacks as $index => $registeredCallback) {
                if (self::sameCallback($registeredCallback, $callback)) {
                    unset($this->filters[$tag][$priority][$index]);
                }
            }
        }
    }

    /**
     * Run a plugin callback. Inside a transaction it gets a savepoint of its
     * own, so a callback that fails rolls back only its own writes: without
     * one, a failed statement on PostgreSQL aborts the whole transaction and
     * the core write around the hook fails too.
     */
    private static function isolated(callable $callback): mixed
    {
        $connection = DB::connection();

        return $connection->transactionLevel() > 0 ? $connection->transaction($callback) : $callback();
    }

    /**
     * Whether two callbacks are the same, treating a class and its 2.x name
     * as one: core registers its own hooks under the current class names,
     * and a 2.x plugin removes them by the old ones.
     */
    private static function sameCallback(mixed $registered, mixed $callback): bool
    {
        return $registered === $callback || self::normalizeCallback($registered) === self::normalizeCallback($callback);
    }

    private static function normalizeCallback(mixed $callback): mixed
    {
        if (is_array($callback) && count($callback) === 2 && is_string($callback[0] ?? null)) {
            return [ClassNames::current(ltrim($callback[0], '\\')), $callback[1]];
        }

        if (is_string($callback) && str_contains($callback, '::')) {
            [$class, $method] = explode('::', $callback, 2);

            return [ClassNames::current(ltrim($class, '\\')), $method];
        }

        return $callback;
    }

    /**
     * Get all registered actions
     *
     * @return array
     */
    public function getActions(): array
    {
        return $this->actions;
    }

    /**
     * Get all registered filters
     *
     * @return array
     */
    public function getFilters(): array
    {
        return $this->filters;
    }
}
