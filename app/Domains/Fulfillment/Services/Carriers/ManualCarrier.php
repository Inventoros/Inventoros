<?php

declare(strict_types=1);

namespace App\Domains\Fulfillment\Services\Carriers;

use App\Domains\Fulfillment\Exceptions\CarrierException;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Fulfillment\Services\PurchasedLabel;
use App\Domains\Fulfillment\Services\ShippingCarrier;
use App\Domains\Fulfillment\Services\ShippingRate;
use App\Domains\Fulfillment\Services\TrackingUpdate;

/**
 * Tracking entered by hand: the label was bought elsewhere (or the parcel was
 * hand-delivered). Always available, needs no configuration, quotes nothing and
 * tracks nothing; status changes come from the user.
 */
final class ManualCarrier implements ShippingCarrier
{
    public const KEY = 'manual';

    public function key(): string
    {
        return self::KEY;
    }

    public function sellsLabels(): bool
    {
        return false;
    }

    public function rates(Shipment $shipment): array
    {
        return [];
    }

    public function buyLabel(Shipment $shipment, ShippingRate $rate): PurchasedLabel
    {
        throw new CarrierException('Manual shipments do not buy labels. Enter the tracking number instead.');
    }

    public function track(Shipment $shipment): ?TrackingUpdate
    {
        return null;
    }

    public function void(Shipment $shipment): void
    {
        // Nothing was bought, so there is nothing to refund.
    }
}
