<?php

declare(strict_types=1);

namespace App\Domains\Catalog\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductCategory;
use App\Domains\Catalog\Models\ProductVariant;
use Illuminate\Support\Str;

/**
 * Service for generating product SKUs based on configurable patterns.
 *
 * Supports various pattern variables including category codes,
 * product names, dates, random strings, and sequential numbers.
 */
final class SKUGeneratorService
{
    public const CATEGORY_CODE_LENGTH = 3;
    public const CATEGORY_ID_PAD_LENGTH = 2;
    public const RANDOM_LENGTH = 6;
    public const SEQUENTIAL_PAD_LENGTH = 6;
    public const SEQUENTIAL_DATA_LENGTH = 12;
    /**
     * Generate SKU based on pattern.
     *
     * Available patterns:
     * - {category} - Category code (first 3 letters uppercase)
     * - {category_id} - Category ID padded to 2 digits
     * - {name} - Product name (first 3 letters uppercase)
     * - {random} - Random alphanumeric (6 chars)
     * - {number} - Sequential number (6 digits)
     * - {date} - Current date (YYMMDD)
     * - {year} - Current year (YYYY)
     * - {month} - Current month (MM)
     * - {timestamp} - Unix timestamp
     *
     * @param string $pattern The SKU pattern with placeholders
     * @param int $organizationId The organization ID for uniqueness checks
     * @param string|null $productName Optional product name for {name} placeholder
     * @param int|null $categoryId Optional category ID for {category} placeholder
     * @return string The generated SKU
     */
    public function generate(
        string $pattern,
        int $organizationId,
        ?string $productName = null,
        ?int $categoryId = null
    ): string {
        $sku = $pattern;

        // Replace category placeholder
        if (str_contains($sku, '{category}')) {
            if ($categoryId) {
                $category = ProductCategory::where('organization_id', $organizationId)->find($categoryId);
                $categoryCode = $category ? mb_strtoupper(mb_substr($category->name, 0, 3)) : 'UNC';
            } else {
                $categoryCode = 'UNC';
            }
            $sku = str_replace('{category}', $categoryCode, $sku);
        }

        // Replace category ID placeholder
        if (str_contains($sku, '{category_id}')) {
            $catId = $categoryId ? str_pad((string) $categoryId, 2, '0', STR_PAD_LEFT) : '00';
            $sku = str_replace('{category_id}', $catId, $sku);
        }

        // Replace product name placeholder
        if (str_contains($sku, '{name}')) {
            $nameCode = $productName 
                ? mb_strtoupper(mb_substr((string) preg_replace('/\P{L}+/u', '', $productName), 0, 3))
                : 'PRD';
            $sku = str_replace('{name}', $nameCode, $sku);
        }

        // Replace random placeholder
        if (str_contains($sku, '{random}')) {
            $random = strtoupper(Str::random(6));
            $sku = str_replace('{random}', $random, $sku);
        }

        // Replace sequential number placeholder
        if (str_contains($sku, '{number}')) {
            $lastProduct = Product::where('organization_id', $organizationId)
                ->orderBy('id', 'desc')
                ->first();
            $nextNumber = $lastProduct ? ($lastProduct->id + 1) : 1;
            $number = str_pad((string) $nextNumber, 6, '0', STR_PAD_LEFT);
            $sku = str_replace('{number}', $number, $sku);
        }

        // Replace date placeholders
        if (str_contains($sku, '{date}')) {
            $date = date('ymd');
            $sku = str_replace('{date}', $date, $sku);
        }

        if (str_contains($sku, '{year}')) {
            $year = date('Y');
            $sku = str_replace('{year}', $year, $sku);
        }

        if (str_contains($sku, '{month}')) {
            $month = date('m');
            $sku = str_replace('{month}', $month, $sku);
        }

        // Replace timestamp placeholder
        if (str_contains($sku, '{timestamp}')) {
            $timestamp = time();
            $sku = str_replace('{timestamp}', (string)$timestamp, $sku);
        }

        return $sku;
    }

    /**
     * Check if SKU is unique within organization. A deleted product keeps
     * its SKU: the (organization, sku) unique index still counts it.
     *
     * @param string $sku The SKU to check
     * @param int $organizationId The organization ID to check within
     * @param int|null $excludeProductId Optional product ID to exclude from check
     * @return bool True if SKU is unique
     */
    public function isUnique(string $sku, int $organizationId, ?int $excludeProductId = null): bool
    {
        $query = Product::withTrashed()
            ->where('organization_id', $organizationId)
            ->where('sku', $sku);

        if ($excludeProductId) {
            $query->where('id', '!=', $excludeProductId);
        }

        return !$query->exists();
    }

    /**
     * Generate unique SKU (adds suffix if duplicate).
     *
     * If the generated SKU already exists, appends a numeric suffix.
     *
     * @param string $pattern The SKU pattern with placeholders
     * @param int $organizationId The organization ID for uniqueness checks
     * @param string|null $productName Optional product name for {name} placeholder
     * @param int|null $categoryId Optional category ID for {category} placeholder
     * @param int|null $excludeProductId Optional product ID to exclude from check
     * @return string A unique SKU
     */
    public function generateUnique(
        string $pattern,
        int $organizationId,
        ?string $productName = null,
        ?int $categoryId = null,
        ?int $excludeProductId = null
    ): string {
        $baseSku = $this->generate($pattern, $organizationId, $productName, $categoryId);

        if ($this->isUnique($baseSku, $organizationId, $excludeProductId)) {
            return $baseSku;
        }

        // If not unique, add suffix
        $suffix = 1;
        do {
            $sku = $baseSku . '-' . $suffix;
            $suffix++;
        } while (!$this->isUnique($sku, $organizationId, $excludeProductId));

        return $sku;
    }

    /**
     * A SKU for a variant saved without one: the parent SKU followed by the
     * variant's option values ("TEE" + Size: Extra Large -> "TEE-EXTRA-LARGE"),
     * with a numeric suffix when that is already used by a product or another
     * variant in the organization.
     *
     * @param  array<string, mixed>|null  $optionValues
     */
    public function variantSku(Product $product, ?array $optionValues, ?int $excludeVariantId = null): string
    {
        $parts = [self::skuSegment((string) ($product->sku ?? '')) ?: 'VAR'];
        foreach (array_values($optionValues ?? []) as $value) {
            $segment = self::skuSegment((string) $value);
            if ($segment !== '') {
                $parts[] = $segment;
            }
        }

        $base = mb_substr(implode('-', $parts), 0, 240);
        $sku = $base;
        $suffix = 1;
        while (! $this->isVariantSkuFree($sku, (int) $product->organization_id, $excludeVariantId)) {
            $sku = $base.'-'.$suffix++;
        }

        return $sku;
    }

    private function isVariantSkuFree(string $sku, int $organizationId, ?int $excludeVariantId): bool
    {
        if (! $this->isUnique($sku, $organizationId)) {
            return false;
        }

        return ! ProductVariant::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('sku', $sku)
            ->whereNull('deleted_at')
            ->when($excludeVariantId !== null, fn ($q) => $q->where('id', '!=', $excludeVariantId))
            ->exists();
    }

    /**
     * Upper-case letter/number run for a SKU: "Extra large!" -> "EXTRA-LARGE",
     * "Keményfedeles" -> "KEMÉNYFEDELES". Letters outside ASCII are kept so a
     * variant shares its parent's prefix ("KÖN-000001-...").
     */
    private static function skuSegment(string $value): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', mb_strtoupper($value)), '-');
    }

    /**
     * Get available pattern variables.
     *
     * @return array<int, array{key: string, description: string, example: string}> List of pattern variables
     */
    public static function getAvailablePatterns(): array
    {
        return [
            [
                'key' => '{category}',
                'description' => 'Category code (first 3 letters)',
                'example' => 'ELE (for Electronics)',
            ],
            [
                'key' => '{category_id}',
                'description' => 'Category ID (2 digits)',
                'example' => '01',
            ],
            [
                'key' => '{name}',
                'description' => 'Product name (first 3 letters)',
                'example' => 'LAP (for Laptop)',
            ],
            [
                'key' => '{random}',
                'description' => 'Random alphanumeric (6 chars)',
                'example' => 'A7K9M2',
            ],
            [
                'key' => '{number}',
                'description' => 'Sequential number (6 digits)',
                'example' => '000123',
            ],
            [
                'key' => '{date}',
                'description' => 'Current date (YYMMDD)',
                'example' => now()->format('ymd'),
            ],
            [
                'key' => '{year}',
                'description' => 'Current year (YYYY)',
                'example' => now()->format('Y'),
            ],
            [
                'key' => '{month}',
                'description' => 'Current month (MM)',
                'example' => now()->format('m'),
            ],
            [
                'key' => '{timestamp}',
                'description' => 'Unix timestamp',
                'example' => (string) now()->timestamp,
            ],
        ];
    }

    /**
     * Get preset patterns.
     *
     * @return array<int, array{name: string, pattern: string, example: string}> List of preset patterns
     */
    public static function getPresetPatterns(): array
    {
        return [
            [
                'name' => 'Sequential Only',
                'pattern' => '{number}',
                'example' => '000123',
            ],
            [
                'name' => 'Category + Number',
                'pattern' => '{category}-{number}',
                'example' => 'ELE-000123',
            ],
            [
                'name' => 'Category + Date + Random',
                'pattern' => '{category}-{date}-{random}',
                'example' => 'ELE-'.now()->format('ymd').'-A7K9M2',
            ],
            [
                'name' => 'Name + Number',
                'pattern' => '{name}-{number}',
                'example' => 'LAP-000123',
            ],
            [
                'name' => 'Year + Category + Number',
                'pattern' => '{year}-{category}-{number}',
                'example' => now()->format('Y').'-ELE-000123',
            ],
            [
                'name' => 'Category ID + Number',
                'pattern' => '{category_id}{number}',
                'example' => '01000123',
            ],
        ];
    }
}
