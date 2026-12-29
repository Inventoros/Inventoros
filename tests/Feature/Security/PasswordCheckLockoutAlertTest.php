<?php

namespace Tests\Feature\Security;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Services\PasswordReconfirmation;
use App\Domains\Organizations\Services\UserActivityAlertService;
use App\Mail\UserActivityAlertEmail;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Notifications\PasswordCheckLockedNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Someone holding a signed-in session and guessing its password at the
 * step-up checks is a strong sign the session is not its owner's. When the
 * budget first runs out, the lockout is recorded once, the account owner is
 * told and opted-in administrators are alerted, once per window, and the
 * session is left alone.
 */
class PasswordCheckLockoutAlertTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $watcher;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $organization = Organization::create(['name' => 'Org', 'email' => 'org@example.com']);
        $this->user = User::create([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => Hash::make('password'),
            'organization_id' => $organization->id,
            'role' => 'member',
        ]);
        $this->user->forceFill(['email_verified_at' => now()])->save();

        $this->watcher = User::create([
            'name' => 'Watcher',
            'email' => 'watcher@example.com',
            'password' => Hash::make('password'),
            'organization_id' => $organization->id,
            'role' => 'admin',
            'notification_preferences' => [UserActivityAlertService::PREFERENCE_KEY => true],
        ]);

        Notification::fake();
        Mail::fake();
    }

    private function guess(int $times, string $password = 'wrong-guess'): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->actingAs($this->user)
                ->from('/settings/account')
                ->post(route('password.confirm', ['note' => 'query-secret']), ['password' => $password.'-'.$i])
                ->assertSessionHasErrors('password');
        }
    }

    private function lockouts(): int
    {
        return ActivityLog::where('action', SecurityEvent::PASSWORD_CHECK_LOCKED->value)->count();
    }

    private function adminAlerts(): int
    {
        return Mail::queued(UserActivityAlertEmail::class, fn (UserActivityAlertEmail $mail) => $mail->hasTo('watcher@example.com')
            && $mail->data['type'] === UserActivityAlertService::TYPE_REPEATED_FAILED_LOGINS
            && ($mail->data['while_signed_in'] ?? false) === true
            && $mail->data['subject_email'] === 'owner@example.com')->count();
    }

    public function test_running_out_the_budget_records_one_lockout_and_alerts_the_owner_and_admins_once(): void
    {
        $this->guess(PasswordReconfirmation::MAX_FAILURES);

        $this->assertSame(0, $this->lockouts());
        Notification::assertNothingSent();
        Mail::assertNothingQueued();

        $this->guess(1);

        $row = ActivityLog::where('action', SecurityEvent::PASSWORD_CHECK_LOCKED->value)->sole();
        $this->assertSame('security', $row->category);
        $this->assertSame($this->user->id, $row->subject_id);
        $this->assertSame($this->user->organization_id, $row->organization_id);
        $this->assertSame('/confirm-password', $row->properties['path'] ?? null);
        $this->assertSame('POST', $row->properties['method'] ?? null);
        $this->assertNotEmpty($row->ip_address);
        $this->assertStringNotContainsString('wrong-guess', json_encode($row->toArray()));
        $this->assertStringNotContainsString('query-secret', json_encode($row->toArray()));

        Notification::assertSentToTimes($this->user, PasswordCheckLockedNotice::class, 1);
        $this->assertSame(1, $this->adminAlerts());

        // The session is not ended.
        $this->assertAuthenticatedAs($this->user);
        $this->actingAs($this->user)->get(route('dashboard'))->assertOk();

        // Further guesses in the same window add nothing.
        $this->guess(PasswordReconfirmation::MAX_FAILURES);

        $this->assertSame(1, $this->lockouts());
        Notification::assertSentToTimes($this->user, PasswordCheckLockedNotice::class, 1);
        $this->assertSame(1, $this->adminAlerts());
    }

    public function test_a_later_window_alerts_again(): void
    {
        $this->guess(PasswordReconfirmation::MAX_FAILURES + 1);

        $this->travel(UserActivityAlertService::FAILED_LOGIN_WINDOW_MINUTES * 60 + 1)->seconds();

        $this->guess(PasswordReconfirmation::MAX_FAILURES + 1);

        $this->assertSame(2, $this->lockouts());
        Notification::assertSentToTimes($this->user, PasswordCheckLockedNotice::class, 2);
        $this->assertSame(2, $this->adminAlerts());
    }

    public function test_the_owner_is_told_even_with_email_notifications_turned_off(): void
    {
        $this->user->forceFill(['notification_preferences' => ['email_notifications' => false]])->save();

        $this->guess(PasswordReconfirmation::MAX_FAILURES + 1);

        Notification::assertSentToTimes($this->user, PasswordCheckLockedNotice::class, 1);
    }

    public function test_an_owner_who_receives_admin_alerts_gets_only_the_owner_notice(): void
    {
        $this->user->forceFill([
            'role' => 'admin',
            'notification_preferences' => [UserActivityAlertService::PREFERENCE_KEY => true],
        ])->save();

        $this->guess(PasswordReconfirmation::MAX_FAILURES + 1);

        Notification::assertSentToTimes($this->user, PasswordCheckLockedNotice::class, 1);
        Mail::assertNotQueued(UserActivityAlertEmail::class, fn (UserActivityAlertEmail $mail) => $mail->hasTo('owner@example.com'));
        $this->assertSame(1, $this->adminAlerts());
    }

    public function test_the_owner_notice_names_no_guess_and_no_path(): void
    {
        $this->guess(PasswordReconfirmation::MAX_FAILURES + 1);

        Notification::assertSentTo($this->user, PasswordCheckLockedNotice::class, function (PasswordCheckLockedNotice $notice) {
            $mail = $notice->toMail($this->user);
            $text = $mail->subject.' '.implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines);

            $this->assertStringContainsString('owner@example.com', $text);
            $this->assertStringNotContainsString('wrong-guess', $text);
            $this->assertStringNotContainsString('query-secret', $text);
            $this->assertStringNotContainsString('/confirm-password', $text);

            return true;
        });

        $alert = Mail::queued(UserActivityAlertEmail::class, fn ($mail) => $mail->hasTo('watcher@example.com'))->first();
        $html = $alert->render();
        $this->assertStringContainsString('while signed in', $html);
        $this->assertStringNotContainsString('wrong-guess', $html);
        $this->assertStringNotContainsString('query-secret', $html);
    }
}
