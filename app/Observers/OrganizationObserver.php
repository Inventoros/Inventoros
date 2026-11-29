<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\SecurityEvent;
use App\Models\Auth\Organization;
use App\Models\User;
use App\Services\SecurityEventLogger;
use Illuminate\Support\Facades\DB;

final class OrganizationObserver
{
    public function __construct(private readonly SecurityEventLogger $security) {}

    public function updated(Organization $organization): void
    {
        if ($organization->wasChanged('is_active')) {
            $this->statusChanged($organization, $organization->is_active);
        }
    }

    public function deleted(Organization $organization): void
    {
        $this->statusChanged($organization, false);
    }

    private function statusChanged(Organization $organization, bool $active): void
    {
        $actor = auth()->user();
        $actor = $actor instanceof User ? $actor : null;
        $this->security->record(SecurityEvent::ORGANIZATION_STATUS_CHANGED, $organization, $actor, [
            'active' => $active,
        ], organizationId: $organization->id);

        // Another update to the same instance can precede the outer commit.
        $snapshot = clone $organization;
        DB::afterCommit(fn () => do_action('organization_status_changed', $snapshot, $active, $actor));
    }
}
