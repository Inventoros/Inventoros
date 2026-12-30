<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Organizations\Models\User;
use App\Domains\Scanning\Services\ScanResolver;
use App\Domains\Scanning\Services\StationService;
use App\Domains\Scanning\Support\StationPermissions;
use App\Domains\Stock\Services\WarehouseAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * The station has one warehouse rule for the document a session works on.
 * The resolver hides a document the user may not work on (an unknown code),
 * and opening a session on it is refused: the two must always agree.
 */
final class StationWarehouseRuleParityTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: bool}>
     */
    public static function documents(): array
    {
        $cases = [];
        // [document, allowed when unrestricted, allowed when restricted to Main]
        foreach ([
            'order in Main' => ['order_main', true, true],
            'order in Annex' => ['order_annex', true, false],
            'order with no warehouse' => ['order_none', true, false],
            'shipment in Main' => ['shipment_main', true, true],
            'shipment in Annex' => ['shipment_annex', true, false],
            'shipment with no warehouse' => ['shipment_none', true, false],
            'audit of Main' => ['audit_main', true, true],
            'audit of a bin in Main' => ['audit_bin_main', true, true],
            'audit of a bin in Annex' => ['audit_bin_annex', true, false],
        ] as $name => [$document, $unrestricted, $restricted]) {
            $cases["{$name}, unrestricted"] = [$document, false, $unrestricted];
            $cases["{$name}, restricted to Main"] = [$document, true, $restricted];
        }

        return $cases;
    }

    #[DataProvider('documents')]
    public function test_the_resolver_hides_exactly_the_documents_a_session_cannot_open_on(string $document, bool $restricted, bool $allowed): void
    {
        [$model, $type, $workflow, $code] = $this->document($document);
        $user = $this->stationUser($restricted);

        $resolved = app(ScanResolver::class)->resolve($this->organization->id, $code, $type, null, [$type], $user);

        try {
            app(StationService::class)->open($user, $workflow, $type, $model->getKey());
            $opened = true;
        } catch (AuthorizationException) {
            $opened = false;
        }

        $this->assertSame($opened, $resolved !== null, 'The resolver and the station disagree.');
        $this->assertSame($allowed, $opened);

        // The rule itself, as the warehouse access service states it.
        $access = app(WarehouseAccessService::class);
        $this->assertSame($allowed, $access->canAccessDocument($user, $model));
        if ($allowed) {
            $access->authorizeDocument($user, $model);
        } else {
            $this->assertThrows(fn () => $access->authorizeDocument($user, $model), AuthorizationException::class);
        }
    }

    public function test_a_missing_document_is_one_with_no_warehouse(): void
    {
        $access = app(WarehouseAccessService::class);

        $this->assertTrue($access->canAccessDocument($this->stationUser(false), null));
        $this->assertFalse($access->canAccessDocument($this->stationUser(true), null));
    }

    public function test_the_audit_rule_has_a_non_throwing_form(): void
    {
        $access = app(WarehouseAccessService::class);
        $user = $this->stationUser(true);

        $this->assertTrue($access->canAccessStockAudit($user, $this->auditInProgress([$this->bolt->id], $this->binA)));
        $this->assertFalse($access->canAccessStockAudit($user, $this->auditInProgress([$this->bolt->id], $this->annexBin)));
    }

    private function stationUser(bool $restricted): User
    {
        $user = $this->worker(array_values(array_unique([
            'view_products', ...StationPermissions::WORKFLOWS['pick'], ...StationPermissions::WORKFLOWS['verify'], ...StationPermissions::WORKFLOWS['count'], 'view_shipments',
        ])));

        return $restricted ? $this->restrictTo($user, $this->main) : $user;
    }

    /**
     * @return array{0: Model, 1: string, 2: string, 3: string} the model, its document type, a workflow that opens on it, and its code
     */
    private function document(string $name): array
    {
        $warehouses = ['main' => $this->main->id, 'annex' => $this->annex->id, 'none' => null];

        if (str_starts_with($name, 'order_')) {
            $order = $this->order([[$this->bolt, 1]]);
            $order->forceFill(['warehouse_id' => $warehouses[substr($name, 6)]])->save();

            return [$order, 'order', 'pick', $order->order_number];
        }

        if (str_starts_with($name, 'shipment_')) {
            $order = $this->order([[$this->bolt, 1]]);
            $shipment = Shipment::create([
                'organization_id' => $this->organization->id, 'order_id' => $order->id, 'carrier' => 'manual',
                'status' => 'pending', 'warehouse_id' => $warehouses[substr($name, 9)],
            ]);

            return [$shipment, 'shipment', 'verify', ScanResolver::SHIPMENT_PREFIX.$shipment->id];
        }

        $audit = match ($name) {
            'audit_main' => $this->auditInProgress([$this->bolt->id], null, $this->main),
            'audit_bin_main' => $this->auditInProgress([$this->bolt->id], $this->binA),
            'audit_bin_annex' => $this->auditInProgress([$this->bolt->id], $this->annexBin),
        };

        return [$audit, 'stock_audit', 'count', $audit->audit_number];
    }
}
