<?php

declare(strict_types=1);

namespace App\Mail;

use App\Domains\Organizations\Models\OrganizationInvitation;
use App\Mail\Concerns\RetriesQueuedDelivery;
use App\Mail\Concerns\UsesOrganizationBranding;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class OrganizationInvitationEmail extends Mailable implements ShouldBeEncrypted
{
    use Queueable, RetriesQueuedDelivery, SerializesModels, UsesOrganizationBranding;

    public array $data;

    public CarbonInterface $expiresAt;

    public function __construct(OrganizationInvitation $invitation, public string $acceptUrl)
    {
        $this->data = ['organization_id' => $invitation->organization_id];
        $this->expiresAt = $invitation->expires_at;
    }

    public function build(): self
    {
        // The system mailer delivers token-bearing invitations. Only branding and reply-to belong to the tenant.
        $branding = $this->organizationBranding();
        if ($branding['brandEmail']) {
            $this->replyTo($branding['brandEmail'], $branding['brandName']);
        }

        return $this->subject(__('You are invited to join :organization.', ['organization' => $branding['brandName']]))
            ->view('emails.organization-invitation')
            ->text('emails.text.organization-invitation')
            ->with($branding + [
                'emailType' => 'organization_invitation',
                'transactional' => true,
                'expiry' => $this->expiresAt->copy()->utc()->locale(app()->getLocale())->isoFormat('LLL').' UTC',
            ]);
    }
}
