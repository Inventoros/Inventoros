<?php

/*
|--------------------------------------------------------------------------
| Laravel Excel
|--------------------------------------------------------------------------
|
| Only the `cache` block is set here. The package merges its own config at the
| top level, so this file replaces `cache` and every other setting keeps the
| package default.
|
*/

return [

    'cache' => [

        /*
         * "batch" keeps cells in memory up to the limit below, then moves them
         * to the illuminate store, so a large workbook does not exhaust PHP's
         * memory. "memory" keeps everything in memory.
         */
        'driver' => env('EXCEL_CACHE_DRIVER', 'batch'),

        /* Number of cells held in memory before they are moved to the store. */
        'batch' => [
            'memory_limit' => env('EXCEL_CACHE_BATCH_MEMORY', 60000),
        ],

        /*
         * A file store of its own (config/cache.php), so cell data never fills
         * the database cache table. `exports:prune` sweeps leftover files.
         */
        'illuminate' => [
            'store' => env('EXCEL_CACHE_STORAGE', 'excel'),
        ],

        'default_ttl' => 10800,

    ],

];
