@extends('emails.layout')

@section('content')
    @php
        $kind = $kind ?? 'requested';
        $title = ucfirst($item['title'] ?? 'request');
        // A reviewed scan station move: booked at once, then acknowledged,
        // or rejected and moved back by a second transfer.
        $review = ($item['kind'] ?? 'approval') === 'review';
        $reversal = $item['reversal_transfer'] ?? null;
        $decision = match (true) {
            $review && $kind === 'approved' => 'acknowledged',
            $review && $kind === 'rejected' && $reversal => 'rejected and reversed',
            default => $kind.(! empty($completed) ? ' and completed' : ''),
        };
        $heading = match ($kind) {
            'approved', 'rejected' => $title.' '.$decision,
            default => ($review ? 'Review needed: ' : 'Approval needed: ').($item['title'] ?? 'request'),
        };
        $accent = match ($kind) {
            'approved' => '#10b981',
            'rejected' => '#ef4444',
            default => '#f59e0b',
        };
    @endphp

    <h2 style="margin: 0 0 20px 0; color: #111827; font-size: 22px; font-weight: 600;">
        {{ $heading }}
    </h2>

    <p style="margin: 0 0 20px 0; color: #374151; font-size: 16px; line-height: 1.6;">
        @if($kind === 'requested' && $review)
            {{ $actor }} booked {{ $item['title'] ?? 'a request' }} at the scan station. Review it.
        @elseif($kind === 'requested')
            {{ $actor }} asked for approval of {{ $item['title'] ?? 'a request' }}.
        @elseif($review && $kind === 'rejected' && $reversal)
            {{ $actor }} rejected your {{ $item['title'] ?? 'request' }} and reversed it by transfer {{ $reversal }}.
        @else
            {{ $actor }} {{ $decision }} your {{ $item['title'] ?? 'request' }}.
        @endif
    </p>

    <table width="100%" cellpadding="0" cellspacing="0" style="border-left: 4px solid {{ $accent }}; background-color: #f9fafb; border-radius: 6px; margin: 20px 0;">
        <tr>
            <td style="padding: 20px;">
                <strong style="color: #111827; font-size: 15px; display: block; margin-bottom: 6px;">{{ $item['reference'] ?? '' }}</strong>
                <span style="color: #374151; font-size: 14px;">{{ $item['summary'] ?? '' }}</span>
                @if(! empty($notes))
                    <p style="margin: 12px 0 0 0; color: #374151; font-size: 14px; line-height: 1.5;">
                        <strong>Notes:</strong> {{ $notes }}
                    </p>
                @endif
            </td>
        </tr>
    </table>

    <table width="100%" cellpadding="0" cellspacing="0" style="margin-top: 30px;">
        <tr>
            <td align="center">
                <a href="{{ $notification_url ?? '#' }}" style="display: inline-block; padding: 14px 32px; background-color: #667eea; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 16px;">
                    {{ $kind === 'requested' ? 'Review request' : 'View details' }}
                </a>
            </td>
        </tr>
    </table>
@endsection
