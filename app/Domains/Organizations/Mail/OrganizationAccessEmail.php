<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Mail;

use App\Domains\Organizations\Mail\Concerns\AppliesOrganizationMailConfig;
use App\Domains\Organizations\Mail\Concerns\UsesOrganizationBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class OrganizationAccessEmail extends Mailable
{
    use AppliesOrganizationMailConfig, Queueable, SerializesModels, UsesOrganizationBranding;

    /** @param array{organization_id: int, kind: 'added'|'withdrawn'} $data */
    public function __construct(public array $data, public string $accessMessage) {}

    public function build(): self
    {
        $this->applyOrganizationMailConfig();
        $branding = $this->organizationBranding();
        if ($branding['brandEmail']) {
            $this->replyTo($branding['brandEmail'], $branding['brandName']);
        }

        return $this->subject($this->accessMessage)
            ->view('emails.organization-access')
            ->text('emails.text.organization-access')
            ->with($branding + ['emailType' => 'organization_access', 'transactional' => true]);
    }
}
