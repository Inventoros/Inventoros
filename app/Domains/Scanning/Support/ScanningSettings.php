<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Support;

use App\Domains\Organizations\Models\Organization;

/**
 * An organization's scan station settings, read from the `scanning` key of
 * organizations.settings.
 *
 * verify_serial_substitution: at Verify, a scanned serial that core did not
 * assign to the order but that is free may be recorded on its line when the
 * session is finished with "Record scanned serials". It is on for an
 * organization with no value stored (new organizations); the migration that
 * added it stored it off for every organization that existed then, so Verify
 * keeps changing nothing there until someone turns it on.
 */
final class ScanningSettings
{
    public const KEY = 'scanning';

    public function __construct(
        public readonly bool $verifySerialSubstitution = true,
    ) {}

    public static function forOrganization(Organization|int|null $organization): self
    {
        if ($organization === null) {
            return new self;
        }

        $model = $organization instanceof Organization
            ? $organization
            : Organization::query()->find($organization);

        return self::fromArray((array) (($model?->settings ?? [])[self::KEY] ?? []));
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            verifySerialSubstitution: (bool) ($raw['verify_serial_substitution'] ?? true),
        );
    }

    /**
     * @return array<string, bool>
     */
    public function toArray(): array
    {
        return [
            'verify_serial_substitution' => $this->verifySerialSubstitution,
        ];
    }
}
