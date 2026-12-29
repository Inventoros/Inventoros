@extends('emails.layout')

@section('content')
    @php
        $alertType = $type ?? null;
        $isWarning = $alertType === \App\Domains\Organizations\Services\UserActivityAlertService::TYPE_REPEATED_FAILED_LOGINS;
        $whileSignedIn = $isWarning && ! empty($while_signed_in);
        $heading = $whileSignedIn ? 'Repeated wrong passwords while signed in' : match ($alertType) {
            \App\Domains\Organizations\Services\UserActivityAlertService::TYPE_USER_CREATED => 'A new user was added',
            \App\Domains\Organizations\Services\UserActivityAlertService::TYPE_PROMOTED_TO_ADMIN => 'A user was promoted to admin',
            \App\Domains\Organizations\Services\UserActivityAlertService::TYPE_REPEATED_FAILED_LOGINS => 'Repeated failed sign-ins',
            \App\Domains\Organizations\Services\UserActivityAlertService::TYPE_USERS_IMPORTED => 'Users were imported',
            default => 'Account activity',
        };
    @endphp

    <h2 style="margin: 0 0 20px 0; color: #111827; font-size: 22px; font-weight: 600;">
        {{ $heading }}
    </h2>

    <p style="margin: 0 0 20px 0; color: #374151; font-size: 16px; line-height: 1.6;">
        Hi {{ $recipient_name ?? 'there' }},
        @if($alertType === \App\Domains\Organizations\Services\UserActivityAlertService::TYPE_USER_CREATED)
            {{ $actor_name ?? 'An administrator' }} added a new user to your organization.
        @elseif($alertType === \App\Domains\Organizations\Services\UserActivityAlertService::TYPE_PROMOTED_TO_ADMIN)
            {{ $actor_name ?? 'An administrator' }} gave a user full admin access to your organization.
        @elseif($alertType === \App\Domains\Organizations\Services\UserActivityAlertService::TYPE_USERS_IMPORTED)
            {{ $actor_name ?? 'An administrator' }} imported {{ $imported_count ?? 0 }} {{ ($imported_count ?? 0) === 1 ? 'user' : 'users' }} into your organization from a file.
            @if(($admin_count ?? 0) > 0)
                {{ $admin_count }} of them {{ $admin_count === 1 ? 'has' : 'have' }} full admin access.
            @endif
        @elseif($whileSignedIn)
            someone signed in as this account entered the wrong password {{ $failed_count ?? 0 }} times in {{ $window_minutes ?? 15 }} minutes when asked to confirm it.
            Confirming the password is paused for {{ $window_minutes ?? 15 }} minutes and the account owner has been told; the session was not ended.
            If this was not the account owner, someone else may be using the session: review the account and consider resetting its password, which signs out its other sessions.
        @elseif($isWarning)
            there were {{ $failed_count ?? 0 }} failed sign-in attempts for one account in the last {{ $window_minutes ?? 15 }} minutes.
            If this was not the account owner, review the account and consider resetting its password.
        @endif
    </p>

    @if($alertType === \App\Domains\Organizations\Services\UserActivityAlertService::TYPE_USERS_IMPORTED)
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #eff6ff; border-left: 4px solid #3b82f6; border-radius: 6px; margin: 20px 0;">
        <tr>
            <td style="padding: 20px;">
                @foreach(($imported_users ?? []) as $imported)
                    <span style="color: #111827; font-size: 14px; display: block; margin-bottom: 4px;">
                        <strong>{{ $imported['name'] }}</strong> &lt;{{ $imported['email'] }}&gt;
                        <span style="color: #6b7280; font-size: 13px;">({{ ucfirst($imported['role']) }})</span>
                    </span>
                @endforeach
                @if(($unlisted_count ?? 0) > 0)
                    <span style="color: #6b7280; font-size: 13px; display: block; margin-top: 6px;">and {{ $unlisted_count }} more</span>
                @endif
                @if(!empty($ip_address))
                    <span style="color: #6b7280; font-size: 13px; display: block; margin-top: 6px;">IP address: {{ $ip_address }}</span>
                @endif
            </td>
        </tr>
    </table>
    @else
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: {{ $isWarning ? '#fef3c7' : '#eff6ff' }}; border-left: 4px solid {{ $isWarning ? '#f59e0b' : '#3b82f6' }}; border-radius: 6px; margin: 20px 0;">
        <tr>
            <td style="padding: 20px;">
                <strong style="color: #111827; font-size: 16px; display: block; margin-bottom: 6px;">{{ $subject_name ?? 'Unknown user' }}</strong>
                <span style="color: #374151; font-size: 14px; display: block;">{{ $subject_email ?? '' }}</span>
                @if(!empty($subject_role))
                    <span style="color: #6b7280; font-size: 13px; display: block; margin-top: 6px;">Role: {{ ucfirst($subject_role) }}</span>
                @endif
                @if(!empty($ip_address))
                    <span style="color: #6b7280; font-size: 13px; display: block; margin-top: 6px;">IP address: {{ $ip_address }}</span>
                @endif
            </td>
        </tr>
    </table>
    @endif

    @if(!empty($url))
        <p style="margin: 20px 0;">
            <a href="{{ $url }}" style="display: inline-block; padding: 10px 18px; background-color: #3b82f6; color: #ffffff; text-decoration: none; border-radius: 6px; font-size: 14px; font-weight: 600;">Review security activity</a>
        </p>
    @endif

    <p style="margin: 30px 0 0 0; color: #6b7280; font-size: 13px; line-height: 1.5; padding-top: 20px; border-top: 1px solid #e5e7eb;">
        You receive these alerts because user activity alerts are turned on in your notification preferences.
    </p>
@endsection
