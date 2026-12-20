<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Exceptions;

/**
 * A scan the station refuses: nothing changed, and the operator hears why.
 * The message is already translated (lang/*.json).
 */
final class StationRefusal extends \RuntimeException
{
    /**
     * @param  array<string, mixed>  $replace
     */
    public static function because(string $message, array $replace = []): self
    {
        return new self(__($message, $replace));
    }
}
