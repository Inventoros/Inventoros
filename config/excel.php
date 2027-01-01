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
         * For XLS and user imports, report exports and the activity log
         * export. Product, order and user exports are written a row at a time
         * (StreamingXlsxWriter), and CSV and XLSX product and order imports
         * are read a row at a time (SpreadsheetRowReader); they do not need it.
         *
         * "memory" (the package default) keeps every cell in memory. A host
         * may opt in to "batch", which moves cells to the illuminate store
         * once more than the limit below are held. That saves memory but
         * writes one file per cell above the limit: a large spreadsheet can
         * write hundreds of thousands of files (watch inode quotas) and run
         * past the queued job's timeout.
         */
        'driver' => env('EXCEL_CACHE_DRIVER', 'memory'),

        /* With "batch": cells held in memory before they are moved to the store. */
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
