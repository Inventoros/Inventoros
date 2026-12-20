<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A running quantity inside a session: picked, verified or counted units of
 * one line of the session's core document.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $scan_session_id
 * @property string $line_key
 * @property int|null $source_id
 * @property int|null $product_id
 * @property int|null $product_variant_id
 * @property int|null $location_id
 * @property string|null $label
 * @property int $expected
 * @property int $quantity
 */
final class ScanSessionLine extends Model
{
    protected $table = 'scan_session_lines';

    protected $fillable = [
        'organization_id', 'scan_session_id', 'line_key', 'source_id', 'product_id', 'product_variant_id',
        'location_id', 'label', 'expected', 'quantity',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'scan_session_id' => 'integer',
            'source_id' => 'integer',
            'product_id' => 'integer',
            'product_variant_id' => 'integer',
            'location_id' => 'integer',
            'expected' => 'integer',
            'quantity' => 'integer',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toStation(): array
    {
        return [
            'id' => $this->id,
            'key' => $this->line_key,
            'source_id' => $this->source_id,
            'product_id' => $this->product_id,
            'variant_id' => $this->product_variant_id,
            'location_id' => $this->location_id,
            'label' => $this->label,
            'expected' => $this->expected,
            'quantity' => $this->quantity,
        ];
    }
}
