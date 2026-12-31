<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

/**
 * The Users screens refuse to delete or demote an organization's last
 * administrator. An administrator added from another organization is an
 * administrator there too, as the member screens and leaving an
 * organization already count them.
 */
final class LastAdministratorCountTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
    }

    public function test_an_added_administrator_can_delete_the_only_home_administrator(): void
    {
        $client = $this->organization('Client');
        $operator = $this->organization('Operator');
        $owner = $this->homeUser($client, 'admin', 'Owner');
        $consultant = $this->homeUser($operator, 'admin', 'Consultant');
        $this->addMember($client, $consultant, 'admin');

        $this->actingAs($consultant)->post(route('organizations.switch'), ['organization_id' => $client->id]);
        $this->delete(route('users.destroy', $owner))->assertSessionHasNoErrors()->assertRedirect(route('users.index'));

        $this->assertNull(User::find($owner->id));
    }

    public function test_an_added_administrator_can_demote_the_only_home_administrator(): void
    {
        $client = $this->organization('Client');
        $operator = $this->organization('Operator');
        $owner = $this->homeUser($client, 'admin', 'Owner');
        $consultant = $this->homeUser($operator, 'admin', 'Consultant');
        $this->addMember($client, $consultant, 'admin');

        $this->actingAs($consultant)->post(route('organizations.switch'), ['organization_id' => $client->id]);
        $this->put(route('users.update', $owner), [
            'name' => $owner->name,
            'email' => $owner->email,
            'role' => 'member',
        ])->assertSessionHasNoErrors();

        $this->assertSame('member', $owner->fresh()->role);
    }

    public function test_a_member_added_from_elsewhere_does_not_count_as_an_administrator(): void
    {
        $client = $this->organization('Client');
        $owner = $this->homeUser($client, 'admin', 'Owner');
        $operator = $this->organization('Operator');
        $guest = $this->homeUser($operator, 'admin', 'Guest');
        // A plain member here, whatever they are at home.
        $this->addMember($client, $guest, 'member');

        $this->actingAs($owner)->put(route('users.update', $owner), [
            'name' => $owner->name,
            'email' => $owner->email,
            'role' => 'member',
        ])->assertSessionHasErrors('role');

        $this->assertSame('admin', $owner->fresh()->role);
    }

    public function test_refusing_to_demote_the_last_administrator_is_explained_in_their_language(): void
    {
        $client = $this->organization('Client');
        $owner = $this->homeUser($client, 'admin', 'Owner');
        $owner->forceFill(['notification_preferences' => ['preferences' => ['language' => 'fr']]])->save();

        $this->actingAs($owner)->put(route('users.update', $owner), [
            'name' => $owner->name,
            'email' => $owner->email,
            'role' => 'member',
        ])->assertSessionHasErrors(['role' => 'Impossible de retirer le rôle d’administrateur au dernier administrateur.']);
    }
}
