<?php

declare(strict_types=1);

namespace App\Domains\Platform\Services\Plugins;

use App\Support\AppVersion;
use Illuminate\Support\Facades\DB;

/**
 * The highest version of each plugin ever installed on this installation.
 *
 * A plugin signature covers only the ZIP's bytes, so an older build the same
 * key once signed would verify just as well as the current one. The mark is
 * raised whenever a plugin is installed, updated or deleted and is never
 * lowered, so it survives deleting the plugin: a signed upload older than it
 * is refused unless the operator allows downgrades.
 */
final class PluginVersionMarks
{
    private const TABLE = 'plugin_version_marks';

    /**
     * The highest version recorded for the plugin, or null when none is.
     */
    public function highest(string $slug): ?string
    {
        $version = DB::table(self::TABLE)->where('slug', $slug)->value('highest_version');

        return is_string($version) ? $version : null;
    }

    /**
     * Record $version for the plugin when it is higher than the mark. A
     * version that is not a version number (or too long to store) is ignored.
     */
    public function raise(string $slug, string $version): void
    {
        $normalised = AppVersion::normalise($version);
        if ($normalised === null || strlen($normalised) > 100) {
            return;
        }

        $current = $this->highest($slug);

        if ($current === null) {
            DB::table(self::TABLE)->insert([
                'slug' => $slug,
                'highest_version' => $normalised,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        $currentNormalised = AppVersion::normalise($current);
        if ($currentNormalised !== null && version_compare($normalised, $currentNormalised, '<=')) {
            return;
        }

        DB::table(self::TABLE)->where('slug', $slug)->update([
            'highest_version' => $normalised,
            'updated_at' => now(),
        ]);
    }
}
