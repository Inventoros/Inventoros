<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Orders, customers and purchase orders refuse a currency outside the
 * configured list (plus the organization's, and the supplier's for a PO).
 * The reference lists the configured codes so integrators can see them;
 * this keeps that list in step with config/currencies.php.
 */
class OpenApiCurrencyListTest extends TestCase
{
    public function test_the_documented_currency_lists_match_the_configuration(): void
    {
        $schemas = Yaml::parseFile(base_path('docs/api/openapi.yaml'))['components']['schemas'];
        $configured = array_keys((array) config('currencies.supported'));

        foreach (['OrderInput', 'CustomerInput', 'PurchaseOrderInput'] as $schema) {
            $this->assertSame(
                $configured,
                $schemas[$schema]['properties']['currency']['x-accepted-currencies'] ?? null,
                "{$schema}.currency must list config/currencies.php",
            );
        }
    }
}
