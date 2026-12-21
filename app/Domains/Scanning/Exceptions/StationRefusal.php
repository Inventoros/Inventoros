<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Exceptions;

/**
 * A scan the station refuses: nothing changed, and the operator hears why.
 * The message is already translated (lang/*.json).
 *
 * A refused pick completion also lists the scanned units to rescan, each as
 * ['code' => serial or batch number, 'label' => line label, 'reason' => why].
 */
final class StationRefusal extends \RuntimeException
{
    /** @var list<array{code: string, label: string|null, reason: string}> */
    public array $rescan = [];

    /**
     * @param  array<string, mixed>  $replace
     */
    public static function because(string $message, array $replace = []): self
    {
        return new self(__($message, $replace));
    }

    /**
     * @param  list<array{code: string, label: string|null, reason: string}>  $units
     */
    public static function rescan(array $units): self
    {
        $refusal = self::because('Some scanned units can no longer be picked. Undo and rescan: :units', [
            'units' => implode('; ', array_map(fn (array $u) => $u['code'].' ('.$u['reason'].')', $units)),
        ]);
        $refusal->rescan = $units;

        return $refusal;
    }
}
