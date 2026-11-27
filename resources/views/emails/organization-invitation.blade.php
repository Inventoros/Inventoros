@extends('emails.layout')

@section('content')
    <h2 style="margin: 0 0 20px; color: #111827; font-size: 22px;">
        {{ __('You are invited to join :organization.', ['organization' => $brandName]) }}
    </h2>
    <p style="color: #374151; line-height: 1.6;">
        {{ __('This link can be used once and expires on :date.', ['date' => $expiry]) }}
    </p>
    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin-top: 30px;">
        <tr>
            <td align="center">
                <a href="{{ $acceptUrl }}" style="display: inline-block; padding: 14px 32px; background-color: #667eea; color: #ffffff; border-radius: 6px; font-weight: 600; text-decoration: none;">
                    {{ __('Accept invitation') }}
                </a>
            </td>
        </tr>
    </table>
@endsection
