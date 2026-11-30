<?php

declare(strict_types=1);

return [
    'creation' => env('INVENTOROS_ORGANIZATION_CREATION', 'installation'),
    'invitation_expires_days' => (int) (env('INVENTOROS_INVITATION_EXPIRES_DAYS') ?: 7),
];
