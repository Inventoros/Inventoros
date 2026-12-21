<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A serial (quantity 1) or a batch (the units taken from it) scanned on a
 * session line. Nothing in core changes when it is recorded: a pick
 * session's units are written to the order line when the pick is handed off.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $scan_session_line_id
 * @property int|null $product_serial_id
 * @property int|null $product_batch_id
 * @property int $quantity
 */
final class ScanSessionUnit extends Model
{
    protected $table = 'scan_session_units';

    protected $fillable = [
        'organization_id', 'scan_session_line_id', 'product_serial_id', 'product_batch_id', 'quantity',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'scan_session_line_id' => 'integer',
            'product_serial_id' => 'integer',
            'product_batch_id' => 'integer',
            'quantity' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ScanSessionLine, $this>
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(ScanSessionLine::class, 'scan_session_line_id');
    }
}
