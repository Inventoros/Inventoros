<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domains\Organizations\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the account holder their password was changed, by them or by an
 * administrator, so a change they did not make does not go unnoticed.
 *
 * Carries no password and no hash. Sent through the system mailer, like the
 * password reset mail, and only once the change is committed.
 */
final class PasswordChangedNotice extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string|null  $changedBy  Name of whoever set the password, when not the account holder.
     */
    public function __construct(
        public readonly ?string $changedBy,
        public readonly CarbonInterface $changedAt,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('Your password was changed'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('The password for your account :email was changed on :date.', [
                'email' => $notifiable->email,
                'date' => $this->changedAt->format('Y-m-d H:i T'),
            ]));

        if ($this->changedBy !== null) {
            $mail->line(__('It was changed by :name.', ['name' => $this->changedBy]));
        }

        return $mail->line(__('If you did not make this change, use "Forgot your password?" on the sign-in page to choose a new password, and tell your administrator.'));
    }
}
