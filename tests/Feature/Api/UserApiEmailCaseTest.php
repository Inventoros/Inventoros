<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Auth\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Users created or changed over REST are stored lowercase, so an address
 * that differs from another account's only in case must be refused as taken,
 * not reach the unique index and fail with a server error.
 */
final class UserApiEmailCaseTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->org = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->org);
        User::factory()->forOrganization($this->org->id)->create(['email' => 'pat@acme.test']);
    }

    public function test_creating_a_user_whose_email_differs_only_in_case_is_refused(): void
    {
        Sanctum::actingAs($this->admin);
        $users = User::count();

        $this->postJson('/api/v1/users', [
            'name' => 'Second Pat',
            'email' => 'PAT@acme.test',
            'password' => 'Str0ng!Passw0rd#2026',
            'password_confirmation' => 'Str0ng!Passw0rd#2026',
            'role' => 'member',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertSame($users, User::count());
    }

    public function test_changing_a_user_to_an_email_that_differs_only_in_case_is_refused(): void
    {
        $other = User::factory()->forOrganization($this->org->id)->create(['email' => 'other@acme.test']);
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/v1/users/{$other->id}", [
            'name' => $other->name,
            'email' => 'Pat@Acme.test',
            'role' => 'member',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertSame('other@acme.test', $other->fresh()->email);
    }
}
