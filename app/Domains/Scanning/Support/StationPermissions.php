<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Support;

use App\Domains\Organizations\Models\User;

/**
 * Which core permissions each scan station workflow needs.
 *
 * The station grants nothing of its own: a workflow needs the same
 * permissions that guard the same change everywhere else (receiving a
 * purchase order needs receive_purchase_orders, a move needs transfer_stock,
 * and so on).
 */
final class StationPermissions
{
    /**
     * Workflow => core permissions, all required.
     *
     * @var array<string, list<string>>
     */
    public const WORKFLOWS = [
        'identify' => ['view_products'],
        'locate' => ['view_products'],
        'receive' => ['receive_purchase_orders'],
        'move' => ['transfer_stock'],
        'adjust' => ['manage_stock'],
        'pick' => ['view_orders', 'create_shipments'],
        'verify' => ['view_orders'],
        'count' => ['manage_stock_audits'],
    ];

    /**
     * Whether the user may run a workflow against a kind of document.
     *
     * Receiving without a purchase order (blind receipt) needs manage_stock
     * instead of receive_purchase_orders. Verifying a shipment also needs
     * view_shipments.
     */
    public static function allows(User $user, string $workflow, ?string $documentType = null): bool
    {
        if (! isset(self::WORKFLOWS[$workflow])) {
            return false;
        }

        $required = self::WORKFLOWS[$workflow];

        if ($workflow === 'receive' && $documentType === null) {
            $required = ['manage_stock'];
        }

        if ($workflow === 'verify' && $documentType === 'shipment') {
            $required[] = 'view_shipments';
        }

        foreach ($required as $permission) {
            if (! $user->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every workflow the user may run, for the station's mode menu.
     *
     * @return list<string>
     */
    public static function workflowsFor(User $user): array
    {
        $allowed = [];

        foreach (array_keys(self::WORKFLOWS) as $workflow) {
            $ok = $workflow === 'receive'
                ? self::allows($user, 'receive', 'purchase_order') || self::allows($user, 'receive')
                : self::allows($user, $workflow);

            if ($ok) {
                $allowed[] = $workflow;
            }
        }

        return $allowed;
    }
}
