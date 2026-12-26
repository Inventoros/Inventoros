<?php

declare(strict_types=1);

namespace App\Domains\Platform\Services\Plugins;

use Illuminate\Support\Facades\File;

/**
 * Moves a plugin directory. A plain rename is tried first; when it fails
 * (for example across two filesystems, where rename() cannot move a
 * directory) the directory is copied and the source deleted.
 */
class PluginDirectoryMover
{
    public function move(string $from, string $to): bool
    {
        if ($this->rename($from, $to)) {
            return true;
        }

        if (! File::isDirectory($from) || File::exists($to)) {
            return false;
        }

        if (! File::copyDirectory($from, $to)) {
            File::deleteDirectory($to);

            return false;
        }

        if (! File::deleteDirectory($from)) {
            // The copy is complete; a source that cannot be removed would
            // leave two live copies, so undo the copy.
            File::deleteDirectory($to);

            return false;
        }

        return true;
    }

    /**
     * The same-filesystem fast path, separate so it can be forced to fail.
     */
    protected function rename(string $from, string $to): bool
    {
        return @rename($from, $to);
    }
}
