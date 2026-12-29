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
 * Tells the account holder that someone signed in as them typed the wrong
 * password too many times when asked to confirm it, so those checks are
 * paused. That usually means another person is using their session.
 *
 * Carries no password, no guess and no page address. Sent through the system
 * mailer, like the password-changed notice, whatever the holder's email
 * preferences, and at most once per window.
 */
final class PasswordCheckLockedNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $failures,
        public readonly int $windowMinutes,
        public readonly CarbonInterface $lockedAt,
        public readonly ?string $ipAddress = null,
    ) {}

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
            ->subject(__('Wrong passwords were entered in your signed-in session'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('Someone signed in to your account :email entered the wrong password :count times in :minutes minutes when asked to confirm it, on :date. Confirming the password is paused for :minutes minutes.', [
                'email' => $notifiable->email,
                'count' => $this->failures,
                'minutes' => $this->windowMinutes,
                'date' => $this->lockedAt->format('Y-m-d H:i T'),
            ]));

        if ($this->ipAddress !== null && $this->ipAddress !== '') {
            $mail->line(__('The requests came from IP address :ip.', ['ip' => $this->ipAddress]));
        }

        return $mail->line(__('If this was not you, someone else may be using your session. Use "Forgot your password?" on the sign-in page to choose a new password, which signs out your other browser sessions, and tell your administrator. If it was you, you can try again once the pause ends.'));
    }
}
