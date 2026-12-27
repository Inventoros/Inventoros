<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Services\ScanLookupService;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Organizations\Models\User;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Sales\Models\Order;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Models\StockAudit;
use App\Domains\Stock\Services\WarehouseAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/**
 * Turns a scanned code into a model: product (with optional variant, batch or
 * serial), location, or a document.
 *
 * Products, variants and locations are resolved by Catalog's ScanLookupService,
 * unchanged, so a code that matches there means the same thing on every
 * surface. Batch numbers, serial numbers and document numbers are tried only
 * after it found nothing (or documents first, when the caller expects one).
 * The `scan_lookup.parse` filter gets the last word for codes nothing else
 * matched, so a plugin can decode formats such as GS1 element strings.
 *
 * Every query is scoped to the given organization. Returns models; presenting
 * them is the caller's job.
 *
 * Callers choose which document types may match. The scan station passes the
 * types the user may see, and the user, so orders, shipments and audits in
 * warehouses the user can't access are skipped; REST and MCP pass none.
 */
final class ScanResolver
{
    public const DOCUMENTS = ['purchase_order', 'order', 'shipment', 'stock_audit'];

    /** Prefix printed on shipment barcodes: SHP:<id>. */
    public const SHIPMENT_PREFIX = 'SHP:';

    private const MAX_CODE_LENGTH = 2048;

    public function __construct(
        private readonly ScanLookupService $scans,
        private readonly WarehouseAccessService $warehouseAccess,
    ) {}

    /**
     * @param  array<int, int>|null  $productIds  restricts batch matches to these products
     * @param  array<int, string>|null  $documentTypes  document types that may match; null tries every type, [] none
     * @param  User|null  $user  when given, orders, shipments and audits in warehouses this user can't access are skipped
     * @return array<string, mixed>|null
     */
    public function resolve(int $organizationId, string $code, ?string $expect = null, ?array $productIds = null, ?array $documentTypes = null, ?User $user = null): ?array
    {
        $code = trim($code);
        if ($code === '' || mb_strlen($code) > self::MAX_CODE_LENGTH) {
            return null;
        }

        $documentTypes = array_values(array_intersect(self::DOCUMENTS, $documentTypes ?? self::DOCUMENTS));

        // A forbidden expected type is never tried here, so it can't hide a
        // product with the same code.
        if ($expect !== null && in_array($expect, $documentTypes, true)) {
            $document = $this->findDocument($organizationId, $code, $expect, $user);
            if ($document !== null) {
                return $document;
            }
        }

        $match = $this->scans->resolve($organizationId, $code);
        if ($match !== null) {
            return $this->fromCatalog($match);
        }

        $batch = $this->findBatch($organizationId, $code, $productIds);
        if ($batch !== null && ($product = $this->product($organizationId, $batch->product_id)) !== null) {
            return $this->productResult($product, null, $batch);
        }

        $serial = ProductSerial::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('serial_number', $code)
            ->first();
        if ($serial !== null && ($product = $this->product($organizationId, $serial->product_id)) !== null) {
            return $this->productResult($product, null, null, $serial);
        }

        foreach ($documentTypes as $type) {
            if ($type === $expect) {
                continue;
            }
            $document = $this->findDocument($organizationId, $code, $type, $user);
            if ($document !== null) {
                return $document;
            }
        }

        return $this->fromParsed($organizationId, $code);
    }

    /**
     * @param  array<string, mixed>  $match
     * @return array<string, mixed>
     */
    private function fromCatalog(array $match): array
    {
        if ($match['type'] === 'location') {
            return ['type' => 'location', 'location' => $match['location']];
        }

        return $this->productResult($match['product'], $match['variant']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fromParsed(int $organizationId, string $code): ?array
    {
        $parsed = apply_filters('scan_lookup.parse', null, $code, $organizationId);
        if (! is_array($parsed) || ! is_string($parsed['gtin'] ?? null) || $parsed['gtin'] === '') {
            return null;
        }

        $match = $this->scans->resolve($organizationId, $parsed['gtin']);
        if ($match === null || $match['type'] !== 'product') {
            return null;
        }

        $product = $match['product'];
        $batch = null;
        $serial = null;

        if (is_string($parsed['lot'] ?? null) && $parsed['lot'] !== '') {
            $batch = ProductBatch::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('product_id', $product->id)
                ->where('batch_number', $parsed['lot'])
                ->orderBy('id')
                ->first();
        }

        if (is_string($parsed['serial'] ?? null) && $parsed['serial'] !== '') {
            $serial = ProductSerial::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('product_id', $product->id)
                ->where('serial_number', $parsed['serial'])
                ->first();
        }

        return $this->productResult($product, $match['variant'], $batch, $serial, $parsed);
    }

    /**
     * Exactly one product among the matching batches is a match; several
     * products sharing the number is ambiguous, unless $productIds narrows it.
     *
     * @param  array<int, int>|null  $productIds
     */
    private function findBatch(int $organizationId, string $code, ?array $productIds): ?ProductBatch
    {
        $query = ProductBatch::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('batch_number', $code);

        if ($productIds !== null) {
            $query->whereIn('product_id', $productIds);
        }

        $batches = $query->orderBy('id')->get();
        if ($batches->pluck('product_id')->unique()->count() !== 1) {
            return null;
        }

        return $batches->first();
    }

    /**
     * @param  array<string, mixed>|null  $parsed
     * @return array<string, mixed>
     */
    private function productResult(Product $product, ?ProductVariant $variant, ?ProductBatch $batch = null, ?ProductSerial $serial = null, ?array $parsed = null): array
    {
        return [
            'type' => 'product',
            'product' => $product,
            'variant' => $variant,
            'batch' => $batch,
            'serial' => $serial,
            'parsed' => $parsed,
        ];
    }

    private function product(int $organizationId, ?int $id): ?Product
    {
        return $id === null ? null : Product::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereNull('deleted_at')
            ->find($id);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findDocument(int $organizationId, string $code, string $type, ?User $user): ?array
    {
        $model = match ($type) {
            'purchase_order' => PurchaseOrder::withoutGlobalScopes()->where('organization_id', $organizationId)
                ->whereNull('deleted_at')->where('po_number', $code)->first(),
            'order' => Order::withoutGlobalScopes()->where('organization_id', $organizationId)
                ->whereNull('deleted_at')->where('order_number', $code)->first(),
            'stock_audit' => StockAudit::withoutGlobalScopes()->where('organization_id', $organizationId)
                ->whereNull('deleted_at')->where('audit_number', $code)->first(),
            'shipment' => $this->findShipment($organizationId, $code),
            default => null,
        };

        if (! $model instanceof Model || ($user !== null && ! $this->canAccessDocument($user, $model))) {
            return null;
        }

        return ['type' => 'document', 'document_type' => $type, 'document' => $model];
    }

    /**
     * The warehouse rule the station applies when it opens a session on the
     * document: an order or shipment must be in a warehouse the user can
     * access (one with no warehouse only for users not restricted to
     * warehouses), and an audit must pass core's audit rule.
     */
    private function canAccessDocument(User $user, Model $model): bool
    {
        return match (true) {
            $model instanceof Order, $model instanceof Shipment => $this->warehouseAccess->canAccessWarehouse(
                $user,
                $model->warehouse_id === null ? null : (int) $model->warehouse_id,
            ),
            $model instanceof StockAudit => $this->canAccessStockAudit($user, $model),
            default => true,
        };
    }

    /**
     * Core's rule for an audit (a whole-warehouse audit needs that warehouse,
     * any other its location), which only exists as an authorize call.
     */
    private function canAccessStockAudit(User $user, StockAudit $audit): bool
    {
        try {
            $this->warehouseAccess->authorizeStockAudit($user, $audit);
        } catch (AuthorizationException) {
            return false;
        }

        return true;
    }

    private function findShipment(int $organizationId, string $code): ?Shipment
    {
        $query = Shipment::withoutGlobalScopes()->where('organization_id', $organizationId);

        if (str_starts_with(strtoupper($code), self::SHIPMENT_PREFIX)) {
            $id = substr($code, strlen(self::SHIPMENT_PREFIX));

            return ctype_digit($id) ? $query->find((int) $id) : null;
        }

        return $query->where('tracking_number', $code)->orderByDesc('id')->first();
    }
}
