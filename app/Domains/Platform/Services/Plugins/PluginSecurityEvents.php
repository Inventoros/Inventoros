<?php

declare(strict_types=1);

namespace App\Domains\Platform\Services\Plugins;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Domains\Platform\Models\Plugin;
use App\Domains\Platform\Support\PluginAdministration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Records who uploaded, installed, updated, activated, deactivated or
 * deleted a plugin, as security events by the signed-in user.
 *
 * Plugins belong to the whole installation, so the event is written to the
 * acting user's organization (the plugin administrator organization, which
 * every plugin change requires). Each entry carries the plugin's slug,
 * version, source (upload, marketplace or local) and signature status
 * (verified, not_required or unknown).
 */
final class PluginSecurityEvents
{
    public const SOURCE_UPLOAD = 'upload';

    public const SOURCE_MARKETPLACE = 'marketplace';

    /** Uploaded earlier or copied into /plugins by hand. */
    public const SOURCE_LOCAL = 'local';

    public const SIGNATURE_VERIFIED = 'verified';

    public const SIGNATURE_NOT_REQUIRED = 'not_required';

    /** Not recorded for a plugin that was uploaded earlier or copied in by hand. */
    public const SIGNATURE_UNKNOWN = 'unknown';

    public function __construct(private readonly SecurityEventLogger $logger) {}

    /**
     * What is known about an installed plugin right now. Take it before
     * deleting a plugin, while its record and files still exist.
     *
     * @return array{plugin: Plugin|null, properties: array{slug: string, version: string|null, source: string, signature: string}}
     */
    public function describe(string $slug): array
    {
        $plugin = Plugin::where('slug', $slug)->first();
        $fromMarketplace = $plugin?->source === Plugin::SOURCE_MARKETPLACE;

        return [
            'plugin' => $plugin,
            'properties' => [
                'slug' => $slug,
                'version' => $this->installedVersion($slug),
                'source' => $fromMarketplace ? self::SOURCE_MARKETPLACE : self::SOURCE_LOCAL,
                'signature' => $fromMarketplace ? self::SIGNATURE_VERIFIED : self::SIGNATURE_UNKNOWN,
            ],
        ];
    }

    /**
     * @param  array{plugin: Plugin|null, properties: array<string, mixed>}  $described  From describe().
     * @param  array<string, mixed>  $properties  Merged over the described properties.
     */
    public function record(SecurityEvent $event, array $described, array $properties = []): void
    {
        $actor = Auth::user();
        $actor = $actor instanceof User ? $actor : null;

        // The plugins table row when there is one; a plugin copied in by
        // hand has none until it is first activated.
        $subject = $described['plugin'] ?? $actor;
        $properties = array_merge($described['properties'], $properties);

        if ($subject === null) {
            Log::info('Plugin change without a signed-in user', ['event' => $event->value] + $properties);

            return;
        }

        $this->logger->record(
            $event,
            $subject,
            $actor,
            $properties,
            organizationId: $actor?->organization_id ?? PluginAdministration::organizationId(),
        );
    }

    private function installedVersion(string $slug): ?string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\z/', $slug) !== 1 || str_contains($slug, '..')) {
            return null;
        }

        $manifest = base_path('plugins/'.$slug.'/plugin.json');
        if (! is_file($manifest)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($manifest), true);

        return is_array($data) && is_string($data['version'] ?? null) ? $data['version'] : null;
    }
}
