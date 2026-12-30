<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Scan station history
    |--------------------------------------------------------------------------
    |
    | `php artisan scan:prune-history` (run nightly by the scheduler) deletes
    | scans and finished or cancelled scan sessions older than this many
    | days. Open sessions, and picks whose shipment may still be verified,
    | are kept whatever their age.
    |
    */

    'history_days' => max(1, (int) env('SCAN_HISTORY_DAYS', 180)),

];
