<?php

declare(strict_types=1);

namespace App\Mail;

use App\Domains\Organizations\Services\UserActivityAlertService;
use App\Mail\Concerns\AppliesOrganizationMailConfig;
use App\Mail\Concerns\RetriesQueuedDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Alerts an organization admin about account activity: a new user, a user
 * promoted to admin, repeated failed sign-ins against one account (or, with
 * `while_signed_in`, repeated wrong passwords typed inside a session signed
 * in as that account), or a bulk user import (one summary for the whole
 * import).
 */
class UserActivityAlertEmail extends Mailable
{
    use AppliesOrganizationMailConfig, Queueable, RetriesQueuedDelivery, SerializesModels;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(public array $data) {}

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        $this->applyOrganizationMailConfig();

        return $this->subject($this->subjectLine())
            ->view('emails.user-activity-alert')
            ->with($this->data);
    }

    public function subjectLine(): string
    {
        $name = $this->data['subject_name'] ?? 'a user';

        return match ($this->data['type'] ?? null) {
            UserActivityAlertService::TYPE_USER_CREATED => "New user added: {$name}",
            UserActivityAlertService::TYPE_PROMOTED_TO_ADMIN => "User promoted to admin: {$name}",
            UserActivityAlertService::TYPE_REPEATED_FAILED_LOGINS => ($this->data['while_signed_in'] ?? false)
                ? "Repeated wrong passwords while signed in as {$name}"
                : "Repeated failed sign-ins for {$name}",
            UserActivityAlertService::TYPE_USERS_IMPORTED => "{$name} imported",
            default => 'Account activity alert',
        };
    }
}
