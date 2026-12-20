<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Support;

use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductSerial;

/**
 * The batch and serial shapes the barcode lookup surfaces (REST, browser, MCP)
 * return, kept in one place so they cannot drift apart.
 */
final class ScanSummaries
{
    /**
     * @return array{id: int, batch_number: string, quantity: int, expiry_date: string|null}|null
     */
    public static function batch(?ProductBatch $batch): ?array
    {
        if ($batch === null) {
            return null;
        }

        return [
            'id' => $batch->id,
            'batch_number' => $batch->batch_number,
            'quantity' => $batch->quantity,
            'expiry_date' => $batch->expiry_date?->toDateString(),
        ];
    }

    /**
     * @return array{id: int, serial_number: string, status: string}|null
     */
    public static function serial(?ProductSerial $serial): ?array
    {
        if ($serial === null) {
            return null;
        }

        return [
            'id' => $serial->id,
            'serial_number' => $serial->serial_number,
            'status' => $serial->status,
        ];
    }
}
