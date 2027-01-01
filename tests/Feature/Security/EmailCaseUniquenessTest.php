<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Auth\Organization;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An email address belongs to one account whatever its capitals. SQLite and
 * PostgreSQL compare text case-sensitively, so a plain unique rule let a
 * second account take "pat@example.com" next to "Pat@Example.com".
 */
final class EmailCaseUniquenessTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        $this->organization = Organization::create(['name' => 'Org', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->admin = User::factory()->admin()->forOrganization($this->organization->id)->create();
        User::factory()->forOrganization($this->organization->id)->create(['email' => 'Pat@Example.com']);
    }

    public function test_an_administrator_cannot_create_a_user_whose_email_differs_only_in_case(): void
    {
        $users = User::count();

        $this->actingAs($this->admin)->post(route('users.store'), [
            'name' => 'Second Pat',
            'email' => 'pat@example.com',
            'password' => 'Str0ng!Passw0rd-x',
            'password_confirmation' => 'Str0ng!Passw0rd-x',
            'role' => 'member',
        ])->assertSessionHasErrors('email');

        // Counted, not looked up by address: MySQL would match Pat's own row.
        $this->assertSame($users, User::count());
    }

    public function test_an_administrator_cannot_give_a_user_an_email_that_differs_only_in_case(): void
    {
        $other = User::factory()->forOrganization($this->organization->id)->create();

        $this->actingAs($this->admin)->put(route('users.update', $other), [
            'name' => $other->name,
            'email' => 'PAT@example.com',
            'role' => 'member',
        ])->assertSessionHasErrors('email');

        $this->assertNotSame('PAT@example.com', $other->fresh()->email);
    }

    public function test_the_profile_page_refuses_an_email_that_differs_only_in_case(): void
    {
        $user = User::factory()->forOrganization($this->organization->id)->create();

        $this->actingAs($user)->patch('/profile', [
            'name' => $user->name,
            'email' => 'pat@example.com',
            'current_password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertNotSame('pat@example.com', $user->fresh()->email);
    }

    public function test_account_settings_refuse_an_email_that_differs_only_in_case(): void
    {
        $user = User::factory()->forOrganization($this->organization->id)->create();

        $this->actingAs($user)->patch(route('settings.account.update.profile'), [
            'name' => $user->name,
            'email' => 'pat@example.com',
            'current_password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertNotSame('pat@example.com', $user->fresh()->email);
    }

    public function test_registration_refuses_an_email_that_differs_only_in_case(): void
    {
        config(['auth.registration_enabled' => true]);
        $users = User::count();

        $this->post('/register', [
            'name' => 'Second Pat',
            'email' => 'pat@example.com',
            'password' => 'Str0ng!Passw0rd-x',
            'password_confirmation' => 'Str0ng!Passw0rd-x',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertSame($users, User::count());
    }

    public function test_an_unchanged_address_with_capitals_still_saves(): void
    {
        $pat = User::where('email', 'Pat@Example.com')->sole();

        $this->actingAs($this->admin)->put(route('users.update', $pat), [
            'name' => 'Pat Renamed',
            'email' => 'Pat@Example.com',
            'role' => 'member',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Pat Renamed', $pat->fresh()->name);
    }

    public function test_an_existing_account_sharing_an_address_in_other_capitals_can_still_be_edited(): void
    {
        $twin = $this->legacyCaseTwin();

        $this->actingAs($this->admin)->put(route('users.update', $twin), [
            'name' => 'Twin Renamed',
            'email' => 'pat@example.com',
            'role' => 'member',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Twin Renamed', $twin->fresh()->name);
    }

    public function test_an_existing_account_sharing_an_address_in_other_capitals_can_rename_itself(): void
    {
        $twin = $this->legacyCaseTwin();

        $this->actingAs($twin)->patch(route('settings.account.update.profile'), [
            'name' => 'Twin Renamed',
            'email' => 'pat@example.com',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Twin Renamed', $twin->fresh()->name);
    }

    /**
     * A second account whose address differs from Pat's only in case, as the
     * old case-sensitive rule allowed on SQLite and PostgreSQL. MySQL and
     * MariaDB collations never let such a pair exist.
     */
    private function legacyCaseTwin(): User
    {
        if (in_array(User::query()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('The case-insensitive collation never allowed two such accounts.');
        }

        return User::factory()->forOrganization($this->organization->id)->create(['email' => 'pat@example.com']);
    }

    public function test_an_administrator_created_address_is_stored_lowercase_so_its_owner_can_sign_in(): void
    {
        $this->actingAs($this->admin)->post(route('users.store'), [
            'name' => 'Sam',
            'email' => ' Sam.New@Example.COM ',
            'password' => 'Str0ng!Passw0rd-x',
            'password_confirmation' => 'Str0ng!Passw0rd-x',
            'role' => 'member',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, User::where('email', 'sam.new@example.com')->count());

        auth()->logout();
        $this->post('/login', ['email' => 'sam.new@example.com', 'password' => 'Str0ng!Passw0rd-x']);
        $this->assertAuthenticatedAs(User::where('email', 'sam.new@example.com')->sole());
    }

    public function test_an_administrator_changed_address_is_stored_lowercase(): void
    {
        $other = User::factory()->forOrganization($this->organization->id)->create();

        $this->actingAs($this->admin)->put(route('users.update', $other), [
            'name' => $other->name,
            'email' => 'Changed.Address@Example.com',
            'role' => 'member',
        ])->assertSessionHasNoErrors();

        $this->assertSame('changed.address@example.com', $other->fresh()->email);
    }
}
