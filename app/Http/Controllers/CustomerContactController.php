<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Services\AccountLoginLimiter;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Domains\Sales\Models\Customer;
use App\Domains\Sales\Models\CustomerContact;
use App\Domains\Sales\Services\PortalInvitationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Staff management of a customer's portal contacts: invite, resend the
 * invitation, clear the failed sign-in limit, and revoke access. Requires
 * edit_customers (route middleware).
 */
class CustomerContactController extends Controller
{
    public function __construct(
        private readonly PortalInvitationService $invitations,
        private readonly SecurityEventLogger $security,
    ) {}

    public function store(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorizeCustomer($request, $customer);

        if (! $customer->organization->portal_enabled) {
            return back()->with('error', __('Turn on the customer portal in organization settings before inviting contacts.'));
        }

        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('customer_contacts', 'email')->where('organization_id', $customer->organization_id),
            ],
        ], [
            'email.unique' => __('This email already has portal access for a customer in your organization.'),
        ]);

        $contact = $this->invitations->invite($customer, $validated['name'], $validated['email'], $request->user());

        return back()->with('success', __('Invitation sent to :email.', ['email' => $contact->email]));
    }

    public function resend(Request $request, Customer $customer, CustomerContact $contact): RedirectResponse
    {
        $this->authorizeContact($request, $customer, $contact);

        if (! $customer->organization->portal_enabled) {
            return back()->with('error', __('Turn on the customer portal in organization settings before inviting contacts.'));
        }

        if ($contact->status() === CustomerContact::STATUS_ACTIVE) {
            return back()->with('error', __(':email has already set a password. They can use Forgot password on the sign-in page.', ['email' => $contact->email]));
        }

        try {
            $this->invitations->send($contact, $request->user());
        } catch (ValidationException $e) {
            // An organization member's address (see PortalInvitationService).
            return back()->with('error', $e->validator->errors()->first('email'));
        }

        return back()->with('success', __('Invitation sent to :email.', ['email' => $contact->email]));
    }

    /**
     * Clear the contact's failed portal sign-in limit (20 wrong passwords in
     * an hour), for a contact someone else's guessing has kept out. On a
     * shared install the organization cannot run `inventoros:unlock-sign-in`,
     * and that command only covers staff accounts anyway.
     */
    public function unlock(Request $request, Customer $customer, CustomerContact $contact): RedirectResponse
    {
        $this->authorizeContact($request, $customer, $contact);

        $limiter = AccountLoginLimiter::forPortal((int) $contact->organization_id);

        // Only a limit that was in force is worth a row in the security log.
        if ($limiter->isSpent($contact->email)) {
            $this->security->record(
                SecurityEvent::PORTAL_SIGN_IN_UNLOCKED,
                $contact,
                $request->user(),
                ['customer_id' => $contact->customer_id, 'email' => $contact->email],
            );
        }

        $limiter->clear($contact->email);

        return back()->with('success', __('Sign-in limit cleared for :email.', ['email' => $contact->email]));
    }

    public function destroy(Request $request, Customer $customer, CustomerContact $contact): RedirectResponse
    {
        $this->authorizeContact($request, $customer, $contact);

        if ($contact->status() !== CustomerContact::STATUS_REVOKED) {
            $this->invitations->revoke($contact, $request->user());
        }

        return back()->with('success', __('Portal access revoked for :email.', ['email' => $contact->email]));
    }

    private function authorizeCustomer(Request $request, Customer $customer): void
    {
        // Route binding already applies the organization scope; this is the
        // explicit check the rest of the customer controller makes too.
        abort_unless((int) $customer->organization_id === (int) $request->user()->organization_id, 404);
    }

    private function authorizeContact(Request $request, Customer $customer, CustomerContact $contact): void
    {
        $this->authorizeCustomer($request, $customer);

        abort_unless(
            (int) $contact->customer_id === (int) $customer->id
                && (int) $contact->organization_id === (int) $customer->organization_id,
            404,
        );
    }
}
