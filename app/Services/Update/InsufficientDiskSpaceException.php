<?php

declare(strict_types=1);

namespace App\Services\Update;

use RuntimeException;

/**
 * The update preflight found too little free disk space. Thrown before
 * maintenance mode, so nothing has been changed.
 */
class InsufficientDiskSpaceException extends RuntimeException
{
    public function __construct(public readonly int $neededBytes, public readonly int $freeBytes)
    {
        parent::__construct(__(
            'Not enough free disk space to update safely: about :needed is needed and :free is free. Nothing was changed. Free up space (old backups in storage/app/backups, for example) and try again.',
            ['needed' => self::formatBytes($neededBytes), 'free' => self::formatBytes($freeBytes)],
        ));
    }

    public static function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) max(0, $bytes);
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.').' '.$units[$unit];
    }
}
