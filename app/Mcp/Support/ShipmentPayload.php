<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Domains\Fulfillment\Models\Shipment;

/**
 * A shipment as MCP tools return it: Shipment::toPublicArray() with the
 * text that customers and carriers write labelled as untrusted (the ship-to
 * address, the carrier's tracking status text, line names), so an agent
 * holding shipping, invoicing or payment tools cannot be steered by it.
 */
final class ShipmentPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function from(Shipment $shipment): array
    {
        $row = $shipment->toPublicArray();

        $row['to_address'] = UntrustedText::wrapAll($row['to_address'] ?? null);
        $row['tracking_status_detail'] = UntrustedText::wrap($row['tracking_status_detail'] ?? null);

        if (is_array($row['warehouse'] ?? null)) {
            $row['warehouse']['name'] = UntrustedText::wrap($row['warehouse']['name'] ?? null);
        }

        $row['items'] = array_map(
            fn (array $item) => UntrustedText::wrapKeys($item, ['product_name', 'variant_title']),
            $row['items'] ?? [],
        );

        return $row;
    }
}
