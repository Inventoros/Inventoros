<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\ActivityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Writes security events (sign-ins, 2FA, API tokens, permission denials,
 * role changes) to the activity log under the `security` category, and copies
 * each one to the application log, which a database restore does not replace.
 *
 * Each event names its actor (id, email, name) in its own properties, so it
 * stays attributed when the account is gone, and an event from the console
 * names the operating system user and host.
 *
 * Every entry is scoped to the organization of the account the event is
 * about. Events that cannot be tied to an organization (a failed sign-in for
 * an email that matches no account, or a user without an organization) go to
 * the application log only, so the activity log never holds rows that no
 * tenant can see and never leaks which emails exist to another tenant.
 *
 * Never pass secrets (passwords, codes, tokens) in $properties.
 */
final class SecurityEventLogger
{
    /** Seconds a repeated permission denial for the same user + route stays quiet. */
    public const DENIED_THROTTLE_SECONDS = 600;

    /** Seconds a repeated lockout for the same email + IP stays quiet. */
    public const LOCKOUT_THROTTLE_SECONDS = 300;

    /**
     * Record a security event about $subject.
     *
     * @param  Model  $subject  What the event is about: usually the account, a Role for role changes.
     * @param  User|null  $actor  Who performed it; null when unknown (failed sign-in).
     * @param  array<string, mixed>  $properties  Non-secret context.
     */
    public function record(
        SecurityEvent $event,
        Model $subject,
        ?User $actor = null,
        array $properties = [],
        ?string $description = null,
        ?int $organizationId = null,
    ): ?ActivityLog {
        $request = $this->currentRequest();
        $organizationId ??= $subject->organization_id;

        // Copied first, so it is kept when the database cannot take the row.
        $this->copyToApplicationLog($event, $properties, $subject, $actor, $organizationId ?: null, $description);

        if (! $organizationId) {
            return null;
        }

        try {
            // Inside the try: nothing about logging may break the action.
            $properties = $this->attribution($actor) + $properties;

            // In its own savepoint: PostgreSQL cancels the caller's whole transaction when an insert is refused.
            return DB::transaction(static fn (): ActivityLog => ActivityLog::create([
                'organization_id' => $organizationId,
                'user_id' => $actor?->getKey(),
                'category' => SecurityEvent::CATEGORY,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->getKey(),
                'action' => $event->value,
                'description' => $description ?? $event->label(),
                'properties' => $properties === [] ? null : $properties,
                'ip_address' => $request?->ip(),
                'user_agent' => $request ? substr((string) $request->userAgent(), 0, 1000) : null,
            ]));
        } catch (\Throwable $e) {
            // Logging must never break sign-in or the action being audited.
            Log::warning('Security event could not be written to the activity log', [
                'event' => $event->value,
                'subject' => $subject::class.'#'.$subject->getKey(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Write an event to the application log. record() does this itself; call
     * it directly only for an event that cannot be recorded in the activity
     * log. It is a warning so that the shipped production log level keeps it.
     *
     * @param  array<string, mixed>  $properties  Non-secret context.
     */
    public function copyToApplicationLog(
        SecurityEvent $event,
        array $properties = [],
        ?Model $subject = null,
        ?User $actor = null,
        ?int $organizationId = null,
        ?string $description = null,
    ): void {
        try {
            $request = $this->currentRequest();
            $attribution = $this->attribution($actor);
            $context = [
                'event' => $event->value,
                'description' => $description ?? $event->label(),
                'organization_id' => $organizationId,
                'subject' => $subject === null ? null : $subject::class.'#'.$subject->getKey(),
            ] + $attribution + [
                'ip' => $request?->ip(),
                'user_agent' => $request ? substr((string) $request->userAgent(), 0, 1000) : null,
                'properties' => $attribution + $properties,
            ];

            // The log formatter turns "\n" in a value back into a line
            // break, which would let a name forge a log line.
            array_walk_recursive($context, function (mixed &$value): void {
                if (is_string($value)) {
                    $value = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
                }
            });

            Log::warning('Security event', $context);
        } catch (\Throwable) {
            // Logging must never break the action being audited.
        }
    }

    /**
     * Record an event for an email that matches no account. These have no
     * tenant, so they go to the application log only.
     */
    public function recordUnknownAccount(SecurityEvent $event, ?string $email): void
    {
        $request = $this->currentRequest();

        Log::warning(match ($event) {
            SecurityEvent::LOGIN_FAILED => 'Failed sign-in for unknown email',
            SecurityEvent::LOCKOUT => 'Sign-in lockout for unknown email',
            SecurityEvent::PORTAL_LOCKOUT => 'Customer portal sign-in lockout for unknown email',
            default => 'Security event for unknown email',
        }, [
            'event' => $event->value,
            'email' => $email !== null ? mb_substr($email, 0, 255) : null,
            'ip' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 1000) : null,
        ]);
    }

    /**
     * Record a lockout, at most once per email + IP per throttle window.
     */
    public function recordLockout(?User $user, ?string $email): void
    {
        $request = $this->currentRequest();
        $key = 'security:lockout:'.sha1(mb_strtolower((string) $email).'|'.$request?->ip());

        if (! Cache::add($key, true, self::LOCKOUT_THROTTLE_SECONDS)) {
            return;
        }

        if ($user === null) {
            $this->recordUnknownAccount(SecurityEvent::LOCKOUT, $email);

            return;
        }

        $this->record(SecurityEvent::LOCKOUT, $user, null, ['email' => $email]);
    }

    /**
     * Record a 403 for the current request, once per request and at most once
     * per user + method + route per throttle window, so a page that polls a
     * forbidden endpoint does not flood the log.
     */
    public function recordPermissionDenied(Request $request, User $user): void
    {
        if ($request->attributes->get('security.denied_logged')) {
            return;
        }
        $request->attributes->set('security.denied_logged', true);

        $routeName = $request->route()?->getName();
        $target = $routeName ?? $request->path();
        $key = 'security:denied:'.$user->getKey().':'.sha1($request->method().' '.$target);

        if (! Cache::add($key, true, self::DENIED_THROTTLE_SECONDS)) {
            return;
        }

        $properties = [
            'method' => $request->method(),
            'path' => '/'.ltrim($request->path(), '/'),
            'route' => $routeName,
        ];

        $required = $request->attributes->get('security.required_permissions');
        if (is_array($required) && $required !== []) {
            $properties['required_permissions'] = array_values($required);
        }

        $this->record(SecurityEvent::PERMISSION_DENIED, $user, $user, $properties);
    }

    /**
     * Who did it, as stored in the event itself: the signed-in actor, and for
     * a console run the operating system user and host.
     *
     * @return array<string, int|string|null>
     */
    private function attribution(?User $actor): array
    {
        $who = $actor === null ? [] : [
            'actor_id' => $actor->getKey(),
            'actor_email' => $actor->email,
            'actor_name' => $actor->name,
        ];

        try {
            // A web request has a route; a command or a queued job has none.
            if (app()->runningInConsole() && $this->currentRequest()?->route() === null) {
                $who['os_user'] = self::osUser();
                $who['host'] = self::hostName();
            }
        } catch (\Throwable) {
            // Keep the actor; the console details are extra.
        }

        return $who;
    }

    /**
     * The account the process runs as, or "unknown". A host may disable any
     * of these functions, which makes calling it an Error. get_current_user()
     * is the owner of the script file, so it is only the last resort.
     */
    private static function osUser(): string
    {
        try {
            if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
                $account = posix_getpwuid(posix_geteuid());

                // A container may run under a uid with no passwd entry.
                return $account === false ? 'uid '.posix_geteuid() : $account['name'];
            }

            $name = getenv('USERNAME') ?: getenv('USER') ?: getenv('LOGNAME')
                ?: (function_exists('get_current_user') ? get_current_user() : '');

            return $name === '' ? 'unknown' : $name;
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    private static function hostName(): string
    {
        try {
            $name = function_exists('gethostname') ? gethostname() : false;

            return $name === false ? 'unknown' : $name;
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    private function currentRequest(): ?Request
    {
        return app()->bound('request') ? app('request') : null;
    }
}
