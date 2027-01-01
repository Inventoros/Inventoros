<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Domains\Sales\Models\CustomerContact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A plain throttle:N,M keys a guest on the domain and IP, and a signed-in
 * request on the bare user id, whichever guard it came from. So customers
 * signing in to the portal from an office used up that office's staff
 * password resets, and a portal contact shared counters with the staff
 * user of the same id. Each limited route keeps a counter of its own.
 */
final class GuestThrottleCountersTest extends TestCase
{
    use BuildsPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        Mail::fake();
    }

    private function assertNotLimited(TestResponse $response): void
    {
        $this->assertNotSame(429, $response->getStatusCode(), 'The route answered 429 Too Many Requests.');
    }

    public function test_portal_sign_ins_from_an_office_do_not_use_up_its_staff_password_resets(): void
    {
        $org = $this->makeOrganization('Acme Wholesale');

        for ($i = 0; $i < 5; $i++) {
            $this->post($this->portalUrl($org, 'login'), ['email' => 'buyer@example.test', 'password' => 'wrong']);
        }

        $this->assertNotLimited($this->post('/forgot-password', ['email' => 'staff@example.test']));
        $this->assertNotLimited($this->post($this->portalUrl($org, 'forgot-password'), ['email' => 'buyer@example.test']));
    }

    public function test_a_portal_contact_does_not_share_counters_with_the_staff_user_of_the_same_id(): void
    {
        $org = $this->makeOrganization('Acme Wholesale');
        $contact = $this->makeContact($this->makeCustomer($org, 'Buyer A'), 'a@buyer.test');

        // Give both accounts one id that neither table has used yet. Changing
        // a saved user's id instead trips the membership foreign key on
        // MySQL, MariaDB and PostgreSQL.
        $id = max((int) User::query()->max('id'), (int) CustomerContact::query()->max('id')) + 1;
        CustomerContact::query()->whereKey($contact->id)->update(['id' => $id]);
        $contact = CustomerContact::query()->findOrFail($id);
        $staff = User::factory()->unverified()->create(['id' => $id, 'organization_id' => $org->id]);

        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($contact, 'customer')->post($this->portalUrl($org, 'orders/999999/return'));
        }

        $this->assertNotLimited($this->actingAs($staff->refresh())->post(route('verification.send')));
    }
}
