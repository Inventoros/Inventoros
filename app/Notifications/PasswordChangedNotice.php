<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domains\Organizations\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the account holder their password was changed, by them or by an
 * administrator, so a change they did not make does not go unnoticed.
 *
 * Carries no password and no hash. Sent through the system mailer, like the
 * password reset mail, and only once the change is committed. When the
 * sign-in email changed in the same save, a copy also goes on demand to the
 * previous address, naming that address as the account.
 */
final class PasswordChangedNotice extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string|null  $changedBy  Name of whoever set the password, when not the account holder.
     * @param  string|null  $accountName  Account holder's name, for a copy sent on demand.
     * @param  string|null  $accountEmail  Address the copy names as the account (the previous one).
     */
    public function __construct(
        public readonly ?string $changedBy,
        public readonly CarbonInterface $changedAt,
        public readonly ?string $accountName = null,
        public readonly ?string $accountEmail = null,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(User|AnonymousNotifiable $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User|AnonymousNotifiable $notifiable): MailMessage
    {
        $name = $notifiable instanceof User ? $notifiable->name : (string) $this->accountName;
        $email = $notifiable instanceof User ? $notifiable->email : (string) $this->accountEmail;

        $mail = (new MailMessage)
            ->subject(__('Your password was changed'))
            ->greeting(__('Hello :name,', ['name' => $name]))
            ->line(__('The password for your account :email was changed on :date.', [
                'email' => $email,
                'date' => $this->changedAt->format('Y-m-d H:i T'),
            ]));

        if ($this->changedBy !== null) {
            $mail->line(__('It was changed by :name.', ['name' => $this->changedBy]));
        }

        // The on-demand copy goes to the previous sign-in address, which no
        // longer matches the account, so a password reset cannot reach it.
        if (! $notifiable instanceof User) {
            return $mail->line(__('If you did not make this change, tell your administrator straight away. This address is no longer the account\'s sign-in email, so a password reset cannot be sent to it.'));
        }

        return $mail->line(__('If you did not make this change, use "Forgot your password?" on the sign-in page to choose a new password, and tell your administrator.'));
    }
}
