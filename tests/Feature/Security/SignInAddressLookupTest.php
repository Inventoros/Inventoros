<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Auth\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The account behind a typed sign-in address. SQLite's LOWER() folds only
 * ASCII letters, so an address stored with accented capitals never matched
 * the Unicode-lowercased address, even when typed exactly as stored. The
 * known-browser check and the lockout log then missed the account.
 */
final class SignInAddressLookupTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $organization = Organization::create(['name' => 'Org', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->user = User::factory()->forOrganization($organization->id)->create(['email' => 'JÖRG@example.com']);
    }

    public function test_an_address_with_accented_capitals_is_found_when_typed_as_stored(): void
    {
        $this->assertTrue($this->user->is(User::findForSignIn('JÖRG@example.com')));
    }

    public function test_an_address_with_accented_capitals_still_ignores_ascii_capitals_elsewhere(): void
    {
        $plain = User::factory()->forOrganization($this->user->organization_id)->create(['email' => 'sam@example.com']);

        $this->assertTrue($plain->is(User::findForSignIn('SAM@Example.com')));
    }
}
