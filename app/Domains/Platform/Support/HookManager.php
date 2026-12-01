<?php

declare(strict_types=1);

namespace App\Domains\Platform\Support;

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
                    call_user_func_array($callback, $args);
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
                if ($registeredCallback === $callback) {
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
                    $value = call_user_func_array($callback, array_merge([$value], $args));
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
                if ($registeredCallback === $callback) {
                    unset($this->filters[$tag][$priority][$index]);
                }
            }
        }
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
