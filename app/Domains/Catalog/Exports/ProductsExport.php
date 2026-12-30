<?php

declare(strict_types=1);

namespace App\Domains\Catalog\Exports;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Support\ProductCurrencyColumns;
use App\Domains\Catalog\Support\ProductSpreadsheetText;
use App\Domains\Catalog\Support\ProductSpreadsheetValueBinder;
use App\Domains\Currency\Support\Money;
use App\Domains\Purchasing\Models\ProductSupplier;
use App\Domains\Purchasing\Services\ReorderService;
use App\Domains\Stock\Enums\TrackingType;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export class for generating product data Excel files.
 *
 * Handles exporting product data with optional filtering by category, location, status, and stock level.
 */
final class ProductsExport extends ProductSpreadsheetValueBinder implements FromQuery, WithCustomValueBinder, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles
{
    /**
     * The organization ID to filter products by.
     *
     * @var int
     */
    protected $organizationId;

    /**
     * Filters to apply to the export query.
     *
     * @var array
     */
    protected $filters;

    /**
     * Additional currencies exported as one price column each, resolved once.
     *
     * @var array<int, string>|null
     */
    private ?array $currencies = null;

    /**
     * Create a new export instance.
     *
     * @param  int  $organizationId  The organization to export products from
     * @param  array  $filters  Optional filters (category_id, location_id, status, low_stock)
     */
    public function __construct($organizationId, array $filters = [])
    {
        $this->organizationId = $organizationId;
        $this->filters = $filters;
    }

    /**
     * Query for products to export
     */
    public function query(): Builder
    {
        $query = Product::query()
            ->with(array_merge(['category', 'location'], ReorderService::primarySupplierEagerLoad()))
            ->forOrganization($this->organizationId);

        // Apply filters
        if (! empty($this->filters['category_id'])) {
            $query->where('category_id', $this->filters['category_id']);
        }

        if (! empty($this->filters['location_id'])) {
            $query->where('location_id', $this->filters['location_id']);
        }

        if (! empty($this->filters['status'])) {
            // Convert status to is_active boolean
            $isActive = $this->filters['status'] === 'active';
            $query->where('is_active', $isActive);
        }

        if (! empty($this->filters['low_stock'])) {
            // The same rule as the product list's filter: low in total or
            // in any warehouse with its own minimum.
            $query->lowStock();
        }

        // The writer continues each page after the last row it read, so the
        // order ends in the id and uses columns that do not change once a row
        // exists: then rows added or deleted during an export cannot make it
        // skip or repeat another.
        return $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');
    }

    /**
     * Define the column headings
     */
    public function headings(): array
    {
        return [
            'ID',
            'Name',
            'SKU',
            'Barcode',
            'Description',
            'Category',
            'Location',
            'Price',
            'Currency',
            'Purchase Price',
            'Stock',
            'Min Stock',
            'Status',
            'Notes',
            'Created At',
            'Supplier Code',
            'Supplier Name',
            'Supplier SKU',
            'Supplier Cost',
            ...array_map(fn (string $code) => "Price {$code}", $this->currencies()),
            // Added after the existing columns so files mapped by position
            // keep working. Price stays net; "Price Incl. Tax" is Price plus
            // Tax Rate, for stores that list gross prices, and is not read
            // back by the import.
            'Tax Rate',
            'Price Incl. Tax',
            // The currency Supplier Cost is in (the link's own, #429).
            'Supplier Cost Currency',
            // none, batch or serial; and for a serial product whether Verify
            // asks for the serial (required, also what unset means) or also
            // accepts the plain barcode (optional).
            'Tracking Type',
            'Verify Serial Scan',
            ProductSpreadsheetText::HEADING,
        ];
    }

    /**
     * The additional currencies this organization prices products in. Each
     * becomes a "Price XXX" column, which the importer reads back as price_xxx.
     *
     * @return array<int, string>
     */
    private function currencies(): array
    {
        return $this->currencies ??= ProductCurrencyColumns::currenciesFor((int) $this->organizationId);
    }

    /**
     * Map each product to the export format
     */
    public function map($product): array
    {
        // Only the primary supplier link is eager-loaded (see query()).
        $primary = $product->suppliers->first();
        $prices = array_change_key_case((array) ($product->price_in_currencies ?? []), CASE_UPPER);

        return ProductSpreadsheetText::encodeRow([
            $product->id,
            $product->name,
            $product->sku,
            $product->barcode,
            $product->description,
            $product->category ? $product->category->name : '',
            $product->location ? $product->location->name : '',
            $product->price,
            $product->currency,
            $product->purchase_price,
            $product->stock,
            $product->min_stock,
            $product->is_active ? 'active' : 'inactive',
            $product->notes,
            $product->created_at->format('Y-m-d H:i:s'),
            $primary?->code ?? '',
            $primary?->name ?? '',
            $primary?->pivot?->supplier_sku ?? '',
            $primary?->pivot?->cost_price ?? '',
            ...array_map(
                fn (string $code) => $prices[$code] ?? '',
                $this->currencies(),
            ),
            $product->tax_rate ?? '',
            $product->tax_rate === null ? '' : Money::add($product->price, Money::percentOf($product->price, $product->tax_rate)),
            $primary !== null ? ProductSupplier::costCurrencyOf($primary) : '',
            $product->tracking_type?->value ?? TrackingType::NONE->value,
            $product->verify_serial_scan
                ?? ($product->tracking_type === TrackingType::SERIAL ? Product::VERIFY_SERIAL_REQUIRED : ''),
            ProductSpreadsheetText::ENCODING,
        ], $this->headings());
    }

    /**
     * Style the worksheet
     */
    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
