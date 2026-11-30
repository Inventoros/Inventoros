<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Shipping\TrackingUrls;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TrackingUrlsTest extends TestCase
{
    #[TestWith(['https://tools.usps.com/go/TrackConfirmAction?tLabels=1', true])]
    #[TestWith(['https://www.usps.com/manage/track.htm', true])]
    #[TestWith(['https://m.usps.com/m/TrackConfirmAction', true])]
    #[TestWith(['https://usps.com/', true])]
    #[TestWith(['https://wwwapps.ups.com/track', true])]
    #[TestWith(['https://notusps.com/', false])]
    #[TestWith(['https://usps.com.evil.test/', false])]
    #[TestWith(['http://www.usps.com/', false])]
    public function test_links_on_a_known_carriers_site(string $url, bool $known): void
    {
        $this->assertSame($known, TrackingUrls::isKnownCarrierUrl($url));
    }
}
