<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\User;
use App\Domains\Stock\Enums\TrackingType;
use App\Domains\Stock\Services\TrackedStockReconciliationService;
use Illuminate\Console\Command;

/**
 * Reports (and with --fix, corrects) drift between products.stock and the
 * batch/serial tracking records. Read-only by default: it never changes
 * stock unless --fix is passed, and even then only through the audited
 * recount adjustment path. --fix only raises stock; lowering it to the
 * record count also needs --allow-decrease, since units with no record
 * (opening stock, PO receipts) are real stock.
 */
class ReconcileTrackedStockCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'inventory:reconcile-tracked-stock
                            {--org= : Only reconcile a single organization}
                            {--user= : Attribute --fix adjustments to this user id (defaults to each org\'s first user)}
                            {--fix : Correct products.stock to match the tracked batch/serial records (raises stock only)}
                            {--allow-decrease : With --fix, also lower stock to the record count}';

    /**
     * @var string
     */
    protected $description = 'Report (and optionally correct) drift between products.stock and batch/serial tracking records';

    /**
     * @var string
     */
    protected $help = <<<'HELP'
        Lists batch- and serial-tracked products whose stock differs from their records
        (the sum of batch quantities, or the count of available serials).

        --fix corrects them through audited recount adjustments, but only where the
        records show more than the recorded stock. Units with no batch or serial record
        are normal (opening stock and purchase order receipts book them), so a product
        with more stock than records is left as it is and listed as "would lower stock";
        add --allow-decrease to lower it to the record count as well.
        HELP;

    public function handle(TrackedStockReconciliationService $service): int
    {
        $orgIds = $this->option('org') !== null
            ? [(int) $this->option('org')]
            : Product::query()
                ->whereIn('tracking_type', [TrackingType::BATCH->value, TrackingType::SERIAL->value])
                ->distinct()
                ->pluck('organization_id')
                ->all();

        $totalDrift = 0;
        $totalFixed = 0;
        $totalSkipped = 0;

        foreach ($orgIds as $orgId) {
            $rows = $service->discrepancies((int) $orgId);

            if ($rows->isEmpty()) {
                continue;
            }

            $totalDrift += $rows->count();

            $this->info("Organization {$orgId}: {$rows->count()} product(s) out of sync");
            $this->table(
                ['SKU', 'Product', 'Type', 'Recorded', 'Tracked', 'Diff'],
                $rows->map(fn (array $r): array => [
                    $r['product']->sku,
                    $r['product']->name,
                    $r['tracking_type'],
                    $r['recorded_stock'],
                    $r['tracked_total'],
                    sprintf('%+d', $r['difference']),
                ])->all()
            );

            if ($this->option('fix')) {
                $actor = $this->resolveActor((int) $orgId);

                if ($actor === null) {
                    $this->warn("  No user to attribute adjustments to for organization {$orgId} — skipping fix.");

                    continue;
                }

                $totalFixed += $service->reconcile(
                    (int) $orgId,
                    $actor,
                    allowDecrease: (bool) $this->option('allow-decrease'),
                    onSkippedDecrease: function (array $row) use (&$totalSkipped): void {
                        $totalSkipped++;
                        $this->line(sprintf(
                            '  %s (%s): would lower stock from %d to %d. Pass --allow-decrease to lower it.',
                            $row['product']->sku,
                            $row['product']->name,
                            $row['recorded_stock'],
                            $row['tracked_total'],
                        ));
                    },
                );
            }
        }

        if ($totalDrift === 0) {
            $this->info('All batch/serial-tracked products are in sync with their records.');

            return Command::SUCCESS;
        }

        if ($this->option('fix')) {
            $this->info("Corrected {$totalFixed} product(s) to match tracked records.");
            if ($totalSkipped > 0) {
                $this->warn("Left {$totalSkipped} product(s) with more stock than records unchanged. Re-run with --fix --allow-decrease to lower them.");
            }
        } else {
            $this->warn("{$totalDrift} product(s) drifted. Re-run with --fix to correct them via audited adjustments (add --allow-decrease to also lower stock).");
        }

        return Command::SUCCESS;
    }

    /**
     * Resolve the user that --fix adjustments are attributed to: the
     * explicit --user if given (validated against the org), otherwise the
     * organization's first user.
     */
    private function resolveActor(int $organizationId): ?User
    {
        if ($this->option('user') !== null) {
            return User::where('organization_id', $organizationId)
                ->whereKey((int) $this->option('user'))
                ->first();
        }

        return User::where('organization_id', $organizationId)
            ->orderBy('id')
            ->first();
    }
}
