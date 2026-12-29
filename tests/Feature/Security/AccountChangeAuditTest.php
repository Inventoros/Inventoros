<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Enums\SecurityEvent;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Notifications\EmailChangedNotice;
use App\Notifications\PasswordChangedNotice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * A changed password or sign-in email is recorded in the security log with
 * who changed it, and the account is told by mail: a password change goes to
 * the account, an email change to the address it had before.
 */
class AccountChangeAuditTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'a-new-password-for-tests';

    private Organization $organization;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        SystemSetting::set('installed', true, 'boolean');
        Notification::fake();

        $this->organization = Organization::create(['name' => 'Org', 'email' => 'org@example.com']);
        $this->admin = $this->staff('admin@example.com', 'admin');
        $this->member = $this->staff('member@example.com', 'member');
    }

    private function staff(string $email, string $role): User
    {
        return User::create([
            'name' => ucfirst(strtok($email, '@')),
            'email' => $email,
            'password' => Hash::make('password'),
            'organization_id' => $this->organization->id,
            'role' => $role,
        ]);
    }

    /**
     * @return Collection<int, ActivityLog>
     */
    private function logs(SecurityEvent $event)
    {
        return ActivityLog::where('category', SecurityEvent::CATEGORY)->where('action', $event->value)->get();
    }

    private function assertPasswordChangeRecorded(User $actor, User $subject): void
    {
        $logs = $this->logs(SecurityEvent::PASSWORD_CHANGED);
        $this->assertCount(1, $logs);
        $this->assertSame('user.password_changed', $logs[0]->action);
        $this->assertSame($actor->id, $logs[0]->user_id);
        $this->assertSame($subject->id, $logs[0]->subject_id);
        $this->assertSame($this->organization->id, $logs[0]->organization_id);

        $stored = json_encode($logs[0]->getAttributes());
        $this->assertStringNotContainsString(self::NEW_PASSWORD, $stored);
        $this->assertStringNotContainsString((string) $subject->fresh()->password, $stored);
        $this->assertStringNotContainsStringIgnoringCase('password_hash', $stored);

        Notification::assertSentTo($subject, PasswordChangedNotice::class);
        Notification::assertSentToTimes($subject, PasswordChangedNotice::class, 1);
    }

    private function assertNoPasswordChangeRecorded(): void
    {
        $this->assertCount(0, $this->logs(SecurityEvent::PASSWORD_CHANGED));
        Notification::assertNotSentTo([$this->admin, $this->member], PasswordChangedNotice::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function userForm(array $overrides = []): array
    {
        return array_merge([
            'name' => $this->member->name,
            'email' => $this->member->email,
            'role' => 'member',
        ], $overrides);
    }

    public function test_an_administrator_setting_another_users_password_is_recorded_with_the_administrator_as_actor(): void
    {
        $this->actingAs($this->admin)
            ->put(route('users.update', $this->member), $this->userForm([
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]))->assertSessionHasNoErrors();

        $this->assertPasswordChangeRecorded($this->admin, $this->member);
    }

    public function test_an_administrator_setting_another_users_password_over_the_api_is_recorded(): void
    {
        $token = $this->admin->createToken('admin')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/users/'.$this->member->id, $this->userForm([
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]))->assertOk();

        $this->assertPasswordChangeRecorded($this->admin, $this->member);
    }

    public function test_a_user_changing_their_own_password_is_recorded(): void
    {
        $this->actingAs($this->member)
            ->put(route('password.update'), [
                'current_password' => 'password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])->assertSessionHasNoErrors();

        $this->assertPasswordChangeRecorded($this->member, $this->member);
    }

    public function test_a_password_change_in_account_settings_is_recorded(): void
    {
        $this->actingAs($this->member)
            ->patch(route('settings.account.update.password'), [
                'current_password' => 'password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])->assertSessionHasNoErrors();

        $this->assertPasswordChangeRecorded($this->member, $this->member);
    }

    public function test_editing_a_user_without_a_new_password_records_no_password_change(): void
    {
        $this->actingAs($this->admin)
            ->put(route('users.update', $this->member), $this->userForm(['name' => 'Renamed']))
            ->assertSessionHasNoErrors();

        $this->assertNoPasswordChangeRecorded();
        $this->assertCount(0, $this->logs(SecurityEvent::EMAIL_CHANGED));
        Notification::assertNothingSent();
    }

    public function test_a_password_reset_is_recorded_as_a_reset_only(): void
    {
        $this->post('/reset-password', [
            'token' => Password::broker()->createToken($this->member),
            'email' => $this->member->email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->member->fresh()->password));
        $this->assertCount(1, $this->logs(SecurityEvent::PASSWORD_RESET));
        $this->assertNoPasswordChangeRecorded();
    }

    public function test_rehashing_the_password_at_sign_in_is_not_a_password_change(): void
    {
        // A hash made with more rounds than configured is rehashed when the
        // user signs in; the password itself stays the same.
        DB::table('users')->where('id', $this->member->id)
            ->update(['password' => password_hash('password', PASSWORD_BCRYPT, ['cost' => 5])]);
        $before = $this->member->fresh()->password;

        $this->post('/login', ['email' => $this->member->email, 'password' => 'password']);

        $this->assertAuthenticatedAs($this->member);
        $this->assertNotSame($before, $this->member->fresh()->password);
        $this->assertNoPasswordChangeRecorded();
    }

    public function test_a_user_changing_their_sign_in_email_is_recorded_and_the_old_address_is_told(): void
    {
        $this->actingAs($this->member)
            ->patch(route('settings.account.update.profile'), [
                'name' => $this->member->name,
                'email' => 'member.new@example.com',
                'current_password' => 'password',
            ])->assertSessionHasNoErrors();

        $logs = $this->logs(SecurityEvent::EMAIL_CHANGED);
        $this->assertCount(1, $logs);
        $this->assertSame('user.email_changed', $logs[0]->action);
        $this->assertSame($this->member->id, $logs[0]->user_id);
        $this->assertSame($this->member->id, $logs[0]->subject_id);
        $this->assertEqualsCanonicalizing(
            ['old_email' => 'member@example.com', 'new_email' => 'member.new@example.com'],
            Arr::except($logs[0]->properties, ['actor_id', 'actor_email', 'actor_name']),
        );

        $this->assertEmailNoticeSentOnlyTo('member@example.com');
    }

    public function test_an_email_change_on_the_profile_page_is_recorded(): void
    {
        $this->actingAs($this->member)
            ->patch(route('profile.update'), [
                'name' => $this->member->name,
                'email' => 'member.new@example.com',
                'current_password' => 'password',
            ])->assertSessionHasNoErrors();

        $this->assertCount(1, $this->logs(SecurityEvent::EMAIL_CHANGED));
        $this->assertEmailNoticeSentOnlyTo('member@example.com');
    }

    public function test_an_administrator_changing_a_users_email_is_recorded_with_the_administrator_as_actor(): void
    {
        $this->actingAs($this->admin)
            ->put(route('users.update', $this->member), $this->userForm(['email' => 'member.new@example.com']))
            ->assertSessionHasNoErrors();

        $logs = $this->logs(SecurityEvent::EMAIL_CHANGED);
        $this->assertCount(1, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertSame($this->member->id, $logs[0]->subject_id);
        $this->assertEmailNoticeSentOnlyTo('member@example.com');
        $this->assertNoPasswordChangeRecorded();
    }

    public function test_an_administrator_changing_a_users_email_over_the_api_is_recorded(): void
    {
        $token = $this->admin->createToken('admin')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/v1/users/'.$this->member->id, $this->userForm(['email' => 'member.new@example.com']))
            ->assertOk();

        $logs = $this->logs(SecurityEvent::EMAIL_CHANGED);
        $this->assertCount(1, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertEmailNoticeSentOnlyTo('member@example.com');
    }

    public function test_the_notices_are_queued_and_never_carry_the_password(): void
    {
        $this->assertInstanceOf(ShouldQueue::class, new PasswordChangedNotice($this->admin->name, now()));
        $this->assertInstanceOf(ShouldQueue::class, new EmailChangedNotice('member@example.com', now()));

        $this->actingAs($this->admin)
            ->put(route('users.update', $this->member), $this->userForm([
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]))->assertSessionHasNoErrors();

        Notification::assertSentTo($this->member, PasswordChangedNotice::class, function (PasswordChangedNotice $notice) {
            $mail = $notice->toMail($this->member);
            $text = implode("\n", [$mail->subject, $mail->greeting, ...$mail->introLines, ...$mail->outroLines]);

            $this->assertStringNotContainsString(self::NEW_PASSWORD, $text);
            $this->assertStringNotContainsString((string) $this->member->fresh()->password, $text);
            $this->assertStringContainsString($this->admin->name, $text);

            return true;
        });
    }

    public function test_the_notice_is_written_in_the_account_language(): void
    {
        $this->member->forceFill(['notification_preferences' => ['preferences' => ['language' => 'de']]])->saveQuietly();

        $this->actingAs($this->member)
            ->put(route('password.update'), [
                'current_password' => 'password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])->assertSessionHasNoErrors();

        Notification::assertSentTo($this->member, PasswordChangedNotice::class, function (PasswordChangedNotice $notice) {
            $this->assertSame('de', $notice->locale);

            $this->app->setLocale('de');
            $this->assertSame('Ihr Passwort wurde geändert', $notice->toMail($this->member)->subject);
            $this->app->setLocale('en');

            return true;
        });
    }

    public function test_the_notices_are_delivered_by_mail_in_the_account_language(): void
    {
        Notification::swap(new ChannelManager($this->app));
        $this->member->forceFill(['notification_preferences' => ['preferences' => ['language' => 'de']]])->saveQuietly();

        $this->actingAs($this->admin)
            ->put(route('users.update', $this->member), $this->userForm([
                'email' => 'member.new@example.com',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]))->assertSessionHasNoErrors();

        $sent = collect($this->app['mailer']->getSymfonyTransport()->messages())
            ->map(fn ($message) => $message->getOriginalMessage())
            ->map(fn ($email) => ['to' => $email->getTo()[0]->getAddress(), 'subject' => $email->getSubject(), 'email' => $email]);

        // The new address hears about the password; the old address hears
        // about both, so the owner learns of a takeover done in one save.
        $this->assertEqualsCanonicalizing([
            ['member.new@example.com', 'Ihr Passwort wurde geändert'],
            ['member@example.com', 'Ihr Passwort wurde geändert'],
            ['member@example.com', 'Ihre Anmelde-E-Mail-Adresse wurde geändert'],
        ], $sent->map(fn ($mail) => [$mail['to'], $mail['subject']])->values()->all());

        foreach ($sent as $mail) {
            $body = (string) $mail['email']->getHtmlBody().$mail['email']->getTextBody();
            $this->assertStringNotContainsString(self::NEW_PASSWORD, $body);

            if ($mail['to'] === 'member@example.com') {
                $this->assertStringNotContainsString('member.new@example.com', $body);
            }
        }
    }

    public function test_a_password_and_email_changed_together_tell_the_old_address_about_both(): void
    {
        $this->actingAs($this->admin)
            ->put(route('users.update', $this->member), $this->userForm([
                'email' => 'member.new@example.com',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]))->assertSessionHasNoErrors();

        Notification::assertSentTo($this->member, PasswordChangedNotice::class);
        Notification::assertSentOnDemand(PasswordChangedNotice::class, function (PasswordChangedNotice $notice, array $channels, AnonymousNotifiable $notifiable) {
            $mail = $notice->toMail($notifiable);
            $text = implode("\n", [$mail->subject, $mail->greeting, ...$mail->introLines, ...$mail->outroLines]);

            $this->assertStringContainsString('member@example.com', $text);
            $this->assertStringNotContainsString('member.new@example.com', $text);
            $this->assertStringContainsString($this->admin->name, $text);

            return $notifiable->routes === ['mail' => 'member@example.com'];
        });
        Notification::assertSentOnDemandTimes(PasswordChangedNotice::class, 1);
        $this->assertEmailNoticeSentOnlyTo('member@example.com');
    }

    public function test_the_copy_to_the_old_address_does_not_suggest_a_reset_that_cannot_reach_it(): void
    {
        $this->actingAs($this->admin)
            ->put(route('users.update', $this->member), $this->userForm([
                'email' => 'member.new@example.com',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]))->assertSessionHasNoErrors();

        $render = fn (MailMessage $mail): string => implode("\n", [$mail->subject, $mail->greeting, ...$mail->introLines, ...$mail->outroLines]);

        // The account's own address can still reset its password.
        Notification::assertSentTo($this->member, PasswordChangedNotice::class, function (PasswordChangedNotice $notice) use ($render) {
            $this->assertStringContainsString('Forgot your password?', $render($notice->toMail($this->member->fresh())));

            return true;
        });

        // A reset for the previous address matches no account, so that copy
        // only tells the reader to contact their administrator.
        Notification::assertSentOnDemand(PasswordChangedNotice::class, function (PasswordChangedNotice $notice, array $channels, AnonymousNotifiable $notifiable) use ($render) {
            $text = $render($notice->toMail($notifiable));

            $this->assertStringNotContainsString('Forgot your password?', $text);
            $this->assertStringContainsString('tell your administrator', $text);

            return true;
        });
    }

    public function test_a_password_change_alone_is_not_also_sent_on_demand(): void
    {
        $this->actingAs($this->member)
            ->put(route('password.update'), [
                'current_password' => 'password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])->assertSessionHasNoErrors();

        Notification::assertSentOnDemandTimes(PasswordChangedNotice::class, 0);
    }

    public function test_a_notice_that_cannot_be_sent_is_logged_and_the_change_still_saves(): void
    {
        $this->breakMailDelivery();

        $this->actingAs($this->member)
            ->put(route('password.update'), [
                'current_password' => 'password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])->assertSessionHasNoErrors()->assertRedirect();

        $this->actingAs($this->member)
            ->patch(route('settings.account.update.profile'), [
                'name' => $this->member->name,
                'email' => 'member.new@example.com',
                'current_password' => self::NEW_PASSWORD,
            ])->assertSessionHasNoErrors()->assertRedirect();

        $fresh = $this->member->fresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password));
        $this->assertSame('member.new@example.com', $fresh->email);
        $this->assertCount(1, $this->logs(SecurityEvent::PASSWORD_CHANGED));
        $this->assertCount(1, $this->logs(SecurityEvent::EMAIL_CHANGED));

        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context) => $message === 'Account change notice could not be sent'
                && $context['user_id'] === $this->member->id
                && ! str_contains(json_encode($context), self::NEW_PASSWORD),
        )->twice();
    }

    public function test_a_notice_that_cannot_be_sent_after_an_administrator_change_is_logged(): void
    {
        // The administrator path saves inside a transaction, so the notice
        // is sent when it commits.
        $this->breakMailDelivery();

        $this->actingAs($this->admin)
            ->put(route('users.update', $this->member), $this->userForm([
                'email' => 'member.new@example.com',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]))->assertSessionHasNoErrors()->assertRedirect(route('users.index'));

        $fresh = $this->member->fresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password));
        $this->assertSame('member.new@example.com', $fresh->email);
        $this->assertCount(1, $this->logs(SecurityEvent::PASSWORD_CHANGED));
        $this->assertCount(1, $this->logs(SecurityEvent::EMAIL_CHANGED));

        // The email notice, the password notice and its copy to the old address.
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message) => $message === 'Account change notice could not be sent',
        )->times(3);
    }

    public function test_the_email_notice_names_the_old_address_but_not_the_new_one(): void
    {
        $this->actingAs($this->admin)
            ->put(route('users.update', $this->member), $this->userForm(['email' => 'member.new@example.com']))
            ->assertSessionHasNoErrors();

        Notification::assertSentOnDemand(EmailChangedNotice::class, function (EmailChangedNotice $notice, array $channels, AnonymousNotifiable $notifiable) {
            $mail = $notice->toMail($notifiable);
            $text = implode("\n", [$mail->subject, $mail->greeting, ...$mail->introLines, ...$mail->outroLines]);

            $this->assertStringContainsString('member@example.com', $text);
            $this->assertStringNotContainsString('member.new@example.com', $text);
            $this->assertStringContainsString($this->admin->name, $text);

            return true;
        });
    }

    /**
     * Real notifications on the synchronous queue, through a mail transport
     * that always fails, as with QUEUE_CONNECTION=sync and broken SMTP.
     */
    private function breakMailDelivery(): void
    {
        Notification::swap(new ChannelManager($this->app));
        Mail::extend('broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('mail server unreachable');
            }

            public function __toString(): string
            {
                return 'broken://';
            }
        });
        config(['mail.mailers.broken' => ['transport' => 'broken'], 'mail.default' => 'broken', 'queue.default' => 'sync']);
        $this->app->forgetInstance('mail.manager');
        $this->app->forgetInstance('mailer');
        Log::spy();
    }

    private function assertEmailNoticeSentOnlyTo(string $oldAddress): void
    {
        Notification::assertSentOnDemand(EmailChangedNotice::class, function ($notice, array $channels, AnonymousNotifiable $notifiable) use ($oldAddress) {
            return $notifiable->routes === ['mail' => $oldAddress];
        });
        Notification::assertSentOnDemandTimes(EmailChangedNotice::class, 1);
        Notification::assertNotSentTo([$this->admin, $this->member], EmailChangedNotice::class);
    }
}
