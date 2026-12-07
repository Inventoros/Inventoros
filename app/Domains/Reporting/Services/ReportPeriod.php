<?php

declare(strict_types=1);

namespace App\Domains\Reporting\Services;

use App\Domains\Organizations\Support\OrganizationCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * An inclusive whole-day date range for a report, plus the equal-length
 * period immediately before it (for period-over-period comparison).
 *
 * $from and $to bound calendar days as stored (the order date, a day at UTC
 * midnight). startsAt() and endsAt() bound the same days in the
 * organization's time zone, for timestamps such as created_at.
 */
final class ReportPeriod
{
    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly string $timezone = 'UTC',
    ) {}

    /**
     * Read date_from / date_to (Y-m-d) from the request. Missing or malformed
     * values fall back to the last $defaultDays days ending today in the
     * user's organization, and a reversed range is swapped rather than
     * rejected.
     */
    public static function fromRequest(Request $request, int $defaultDays = 30): self
    {
        $organization = $request->user()?->organization;
        $today = CarbonImmutable::createFromFormat('!Y-m-d', OrganizationCalendar::today($organization)->toDateString());
        $to = self::parse($request->query('date_to')) ?? $today;
        $from = self::parse($request->query('date_from')) ?? $to->subDays($defaultDays);

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        return new self($from->startOfDay(), $to->endOfDay(), OrganizationCalendar::timezone($organization)->getName());
    }

    public static function fromDates(string $from, string $to, string $timezone = 'UTC'): self
    {
        return new self(
            CarbonImmutable::parse($from)->startOfDay(),
            CarbonImmutable::parse($to)->endOfDay(),
            $timezone,
        );
    }

    /** The moment the first day starts in the organization's time zone, in UTC. */
    public function startsAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->from->toDateString(), $this->timezone)->utc();
    }

    /** The last moment of the last day in the organization's time zone, in UTC. */
    public function endsAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->to->toDateString(), $this->timezone)->endOfDay()->utc();
    }

    /** Number of calendar days covered, inclusive of both ends. */
    public function days(): int
    {
        return (int) $this->from->startOfDay()->diffInDays($this->to->startOfDay()) + 1;
    }

    /** The equal-length period ending the day before this one starts. */
    public function previous(): self
    {
        $to = $this->from->subDay()->endOfDay();

        return new self($to->subDays($this->days() - 1)->startOfDay(), $to, $this->timezone);
    }

    /** @return array{date_from: string, date_to: string} */
    public function toFilters(): array
    {
        return [
            'date_from' => $this->from->format('Y-m-d'),
            'date_to' => $this->to->format('Y-m-d'),
        ];
    }

    public function label(): string
    {
        return $this->from->format('Y-m-d').' to '.$this->to->format('Y-m-d');
    }

    private static function parse(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
