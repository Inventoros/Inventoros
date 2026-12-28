<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Organizations\Services\AccountLoginLimiter;
use Illuminate\Console\Command;

/**
 * Clear the failed sign-in limit for one email (20 wrong passwords in an
 * hour, from any address), for an operator helping a locked-out user back
 * in. The per-address limit is not touched.
 */
class UnlockSignInCommand extends Command
{
    protected $signature = 'inventoros:unlock-sign-in {email : The sign-in email}';

    protected $description = 'Clear the failed sign-in limit for an email';

    public function handle(AccountLoginLimiter $limiter): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));

        $limiter->clear($email);
        $this->info('Sign-in limit cleared for '.$email.'.');

        return self::SUCCESS;
    }
}
