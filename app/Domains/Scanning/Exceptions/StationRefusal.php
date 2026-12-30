<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Exceptions;

/**
 * A scan the station refuses: nothing changed, and the operator hears why.
 * The message is already translated (lang/*.json).
 *
 * A refused pick completion also lists the scanned units to rescan, each as
 * ['code' => serial or batch number, 'label' => line label, 'reason' => why].
 *
 * Some refusals also carry a machine-readable refusal code (see the
 * constants), stored on the refused scan, so the station can offer what fits
 * that refusal.
 */
final class StationRefusal extends \RuntimeException
{
    /** Verify of a serial-tracked product scanned by its plain barcode. */
    public const SERIAL_REQUIRED = 'serial_required';

    /** @var list<array{code: string, label: string|null, reason: string}> */
    public array $rescan = [];

    public ?string $refusalCode = null;

    /**
     * @param  array<string, mixed>  $replace
     */
    public static function because(string $message, array $replace = []): self
    {
        return new self(__($message, $replace));
    }

    /**
     * A refusal with a machine-readable refusal code.
     *
     * @param  array<string, mixed>  $replace
     */
    public static function coded(string $refusalCode, string $message, array $replace = []): self
    {
        $refusal = self::because($message, $replace);
        $refusal->refusalCode = $refusalCode;

        return $refusal;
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

    /**
     * "Record scanned serials" at Verify refused: nothing was recorded, and
     * these serials are why.
     *
     * @param  list<array{code: string, label: string|null, reason: string}>  $units
     */
    public static function notRecorded(array $units): self
    {
        $refusal = self::because('No serial was recorded. These cannot be: :units', [
            'units' => implode('; ', array_map(fn (array $u) => $u['code'].' ('.$u['reason'].')', $units)),
        ]);
        $refusal->rescan = $units;

        return $refusal;
    }
}
