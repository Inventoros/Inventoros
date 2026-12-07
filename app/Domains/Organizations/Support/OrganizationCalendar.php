<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Support;

use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Exception;

final class OrganizationCalendar
{
    /** The organization's time zone; UTC when it has none or an invalid one. */
    public static function timezone(?Organization $organization): DateTimeZone
    {
        try {
            return new DateTimeZone($organization?->timezone ?: 'UTC');
        } catch (Exception) {
            return new DateTimeZone('UTC');
        }
    }

    public static function today(?Organization $organization): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone($organization))->startOfDay();
    }

    /**
     * The moment a day (YYYY-MM-DD) starts in the organization's time zone,
     * in UTC, for comparing a timestamp such as created_at with that day.
     * Null when $date is not a valid YYYY-MM-DD date.
     */
    public static function startOfDay(?Organization $organization, mixed $date): ?CarbonImmutable
    {
        return self::day($organization, $date)?->utc();
    }

    /** The last moment of a day in the organization's time zone, in UTC. */
    public static function endOfDay(?Organization $organization, mixed $date): ?CarbonImmutable
    {
        return self::day($organization, $date)?->endOfDay()->utc();
    }

    private static function day(?Organization $organization, mixed $date): ?CarbonImmutable
    {
        if (! is_string($date) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $match) !== 1
            || ! checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $match[0], self::timezone($organization)) ?: null;
    }
}
