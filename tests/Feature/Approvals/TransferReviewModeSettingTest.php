<?php

declare(strict_types=1);

namespace Tests\Feature\Approvals;

use App\Domains\Approvals\Support\ApprovalSettings;
use App\Domains\Stock\Models\StockTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The stock transfer approval mode: "before" (the default) holds a transfer
 * until it is approved; "review_after" lets a scan station move post at
 * once and raises it for review instead.
 */
class TransferReviewModeSettingTest extends TestCase
{
    use ApprovalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApprovalWorld();
    }

    public function test_the_mode_defaults_to_before_and_falls_back_to_it(): void
    {
        $this->assertSame(ApprovalSettings::TRANSFERS_BEFORE, (new ApprovalSettings)->stockTransfersMode);
        $this->assertSame('before', ApprovalSettings::fromArray([])->stockTransfersMode);
        $this->assertSame('before', ApprovalSettings::fromArray(['stock_transfers_mode' => 'later'])->stockTransfersMode);
        $this->assertSame('before', ApprovalSettings::fromArray(['stock_transfers_mode' => null])->stockTransfersMode);
        $this->assertSame('before', ApprovalSettings::fromArray(['stock_transfers_mode' => ['review_after']])->stockTransfersMode);
        $this->assertSame('review_after', ApprovalSettings::fromArray(['stock_transfers_mode' => 'review_after'])->stockTransfersMode);
        $this->assertSame('before', ApprovalSettings::forOrganization($this->org->id)->stockTransfersMode);
    }

    public function test_the_mode_round_trips_and_only_reviews_when_transfers_need_approval(): void
    {
        $settings = ApprovalSettings::fromArray(['stock_transfers_enabled' => true, 'stock_transfers_mode' => 'review_after']);
        $this->assertSame('review_after', $settings->toArray()['stock_transfers_mode']);
        $this->assertSame('review_after', ApprovalSettings::fromArray($settings->toArray())->stockTransfersMode);
        $this->assertTrue($settings->reviewsStationTransfers());

        $this->assertFalse(ApprovalSettings::fromArray(['stock_transfers_enabled' => false, 'stock_transfers_mode' => 'review_after'])->reviewsStationTransfers());
        $this->assertFalse(ApprovalSettings::fromArray(['stock_transfers_enabled' => true])->reviewsStationTransfers());
        $this->assertSame('before', (new ApprovalSettings)->toArray()['stock_transfers_mode']);
    }

    public function test_an_organization_manager_can_save_the_mode(): void
    {
        $this->actingAs($this->admin)
            ->patch(route('settings.organization.update.approvals'), [
                'stock_transfers_enabled' => true,
                'stock_transfers_mode' => 'review_after',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $settings = ApprovalSettings::forOrganization($this->org->id);
        $this->assertTrue($settings->stockTransfersEnabled);
        $this->assertSame('review_after', $settings->stockTransfersMode);

        // Saving another section keeps it.
        $this->actingAs($this->admin)
            ->patch(route('settings.organization.update.approvals'), ['orders_enabled' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame('review_after', ApprovalSettings::forOrganization($this->org->id)->stockTransfersMode);

        $this->actingAs($this->admin)
            ->get(route('settings.organization.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('approvalSettings.stock_transfers_mode', 'review_after'));
    }

    public function test_an_unknown_mode_is_refused(): void
    {
        $this->actingAs($this->admin)
            ->patch(route('settings.organization.update.approvals'), ['stock_transfers_mode' => 'whenever'])
            ->assertSessionHasErrors('stock_transfers_mode');

        $this->assertSame('before', ApprovalSettings::forOrganization($this->org->id)->stockTransfersMode);
    }

    public function test_transfers_record_the_approval_kind_and_the_reversing_transfer(): void
    {
        $this->assertTrue(Schema::hasColumns('stock_transfers', ['approval_kind', 'reversal_transfer_id']));

        $original = $this->transfer(['approval_status' => StockTransfer::APPROVAL_PENDING, 'approval_kind' => StockTransfer::KIND_REVIEW, 'status' => 'completed']);
        $reversal = $this->transfer(['status' => 'completed']);
        $original->forceFill(['reversal_transfer_id' => $reversal->id])->save();

        $this->assertTrue($original->fresh()->isReview());
        $this->assertSame($reversal->id, $original->fresh()->reversalTransfer->id);

        // A review is not a hold: the transfer has already moved.
        $this->assertFalse($original->fresh()->awaitsApproval());
        $original->forceFill(['approval_status' => StockTransfer::APPROVAL_REJECTED])->save();
        $this->assertFalse($original->fresh()->awaitsApproval());

        // A plain held transfer still waits.
        $held = $this->transfer(['approval_status' => StockTransfer::APPROVAL_PENDING]);
        $this->assertNull($held->fresh()->approval_kind);
        $this->assertFalse($held->fresh()->isReview());
        $this->assertTrue($held->fresh()->awaitsApproval());

        // Deleting the reversing transfer leaves the original in place.
        $reversal->delete();
        $this->assertNull($original->fresh()->reversal_transfer_id);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function transfer(array $attributes): StockTransfer
    {
        return StockTransfer::forceCreate($attributes + [
            'organization_id' => $this->org->id,
            'transfer_number' => 'TR-'.bin2hex(random_bytes(3)),
            'from_location_id' => $this->locationA->id,
            'to_location_id' => $this->locationB->id,
            'status' => 'pending',
            'transferred_by' => $this->requester->id,
        ]);
    }
}
