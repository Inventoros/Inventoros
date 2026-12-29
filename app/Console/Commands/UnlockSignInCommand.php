<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Services\AccountLoginLimiter;
use Illuminate\Console\Command;

/**
 * Clear the failed sign-in limit for one email (20 wrong passwords in an
 * hour, from any address), for an operator helping a locked-out user back
 * in. The per-address limit is not touched.
 *
 * Without options it clears the staff account. With --portal and
 * --organization it clears that organization's customer portal account for
 * the email instead; the two limits are separate and never clear each other.
 */
class UnlockSignInCommand extends Command
{
    protected $signature = 'inventoros:unlock-sign-in
        {email : The sign-in email}
        {--portal : Clear the customer portal account instead of the staff account}
        {--organization= : With --portal, the organization id or slug whose portal the account belongs to}';

    protected $description = 'Clear the failed sign-in limit for an email';

    public function handle(AccountLoginLimiter $limiter): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $reference = trim((string) $this->option('organization'));

        if (! $this->option('portal')) {
            if ($reference !== '') {
                $this->error('--organization is only used with --portal.');

                return self::FAILURE;
            }

            $limiter->clear($email);
            $this->info('Sign-in limit cleared for '.$email.'.');

            return self::SUCCESS;
        }

        if ($reference === '') {
            $this->error('--portal needs --organization=<id or slug>.');

            return self::FAILURE;
        }

        $organization = $this->organization($reference);
        if ($organization === null) {
            return self::FAILURE;
        }

        AccountLoginLimiter::forPortal((int) $organization->id)->clear($email);
        $this->info('Customer portal sign-in limit cleared for '.$email.' at '.$organization->name.'.');

        return self::SUCCESS;
    }

    /**
     * The organization $reference names: by id when it is all digits and
     * such an id exists, otherwise by slug. An all-digit slug can be another
     * organization's id, so a reference that matches one organization's id
     * and a different organization's slug is refused rather than guessed.
     */
    private function organization(string $reference): ?Organization
    {
        $byId = ctype_digit($reference) ? Organization::query()->find((int) $reference) : null;
        $bySlug = Organization::query()->where('slug', $reference)->first();

        if ($byId !== null && $bySlug !== null && ! $byId->is($bySlug)) {
            $this->error('The organization "'.$reference.'" is ambiguous: it is the id of '.$byId->name.' and the slug of '.$bySlug->name.' (id '.$bySlug->id.'). Pass '.$byId->slug.' for '.$byId->name.', or '.$bySlug->id.' for '.$bySlug->name.'.');

            return null;
        }

        $organization = $byId ?? $bySlug;
        if ($organization === null) {
            $this->error('No organization with id or slug "'.$reference.'".');
        }

        return $organization;
    }
}
