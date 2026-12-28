<?php

declare(strict_types=1);

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the previous address of an account that its sign-in email was
 * changed. Sent to the old address on demand, so someone who took over the
 * account and moved it to their own mailbox cannot keep the owner from
 * hearing about it. The new address is not included.
 *
 * Sent through the system mailer and only once the change is committed.
 */
final class EmailChangedNotice extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $previousEmail  The address the account used before the change.
     * @param  string|null  $changedBy  Name of whoever changed it, when not the account holder.
     */
    public function __construct(
        public readonly string $previousEmail,
        public readonly CarbonInterface $changedAt,
        public readonly ?string $changedBy = null,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(AnonymousNotifiable $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(AnonymousNotifiable $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('Your sign-in email was changed'))
            ->greeting(__('Hello,'))
            ->line(__('The sign-in email for your account :email was changed on :date. Mail for this account now goes to the new address.', [
                'email' => $this->previousEmail,
                'date' => $this->changedAt->format('Y-m-d H:i T'),
            ]));

        if ($this->changedBy !== null) {
            $mail->line(__('It was changed by :name.', ['name' => $this->changedBy]));
        }

        return $mail->line(__('If you did not make this change, contact your administrator straight away.'));
    }
}
