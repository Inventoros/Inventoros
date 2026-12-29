{!! $brandName !!}

@if(($kind ?? 'requested') === 'requested')
Approval needed: {!! $item['title'] ?? 'request' !!}

{!! $actor !!} asked for approval of {!! $item['title'] ?? 'a request' !!}.
@else
@php($decision = $kind.(! empty($completed) ? ' and completed' : ''))
{!! ucfirst($item['title'] ?? 'request') !!} {!! $decision !!}

{!! $actor !!} {!! $decision !!} your {!! $item['title'] ?? 'request' !!}.
@endif

{!! $item['reference'] ?? '' !!}
{!! $item['summary'] ?? '' !!}
@if(! empty($notes))

Notes: {!! $notes !!}
@endif

{!! ($kind ?? 'requested') === 'requested' ? 'Review request' : 'View details' !!}: {!! $notification_url ?? '' !!}
@include('emails.text.partials.footer')
