
--
@if(! empty($transactional))
{!! __('This email was sent by :organization.', ['organization' => $brandName ?? config('app.name', 'Inventoros')]) !!}
@if(! empty($brandEmail))
{!! __('Questions? Reply to this email or contact :email.', ['email' => $brandEmail]) !!}
@endif

@else
You're receiving this because you have email notifications enabled.
@if(Route::has('settings.index'))
Manage email preferences: {!! route('settings.index') !!}
@endif
@endif
(c) {!! date('Y') !!} {!! $brandName ?? config('app.name', 'Inventoros') !!}
