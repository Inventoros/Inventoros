<?php

declare(strict_types=1);

namespace App\Services\Update;

/**
 * Free space on the disk holding a path, as the updater's preflight sees it.
 */
class DiskSpace
{
    /**
     * Bytes free on the disk that holds $path (or its nearest existing
     * parent), or null when it cannot be measured (disk_free_space()
     * disabled, or nothing on the path exists).
     */
    public function free(string $path): ?int
    {
        if (! function_exists('disk_free_space')) {
            return null;
        }

        while (! file_exists($path)) {
            $parent = dirname($path);
            if ($parent === $path) {
                return null;
            }
            $path = $parent;
        }

        $free = @disk_free_space($path);

        return $free === false ? null : (int) $free;
    }
}
