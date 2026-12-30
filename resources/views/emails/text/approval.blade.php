{!! $brandName !!}

@php($review = ($item['kind'] ?? 'approval') === 'review')
@php($reversal = $item['reversal_transfer'] ?? null)
@if(($kind ?? 'requested') === 'requested' && $review)
Review needed: {!! $item['title'] ?? 'request' !!}

{!! $actor !!} booked {!! $item['title'] ?? 'a request' !!} at the scan station. Review it.
@elseif(($kind ?? 'requested') === 'requested')
Approval needed: {!! $item['title'] ?? 'request' !!}

{!! $actor !!} asked for approval of {!! $item['title'] ?? 'a request' !!}.
@elseif($review && $kind === 'rejected' && $reversal)
{!! ucfirst($item['title'] ?? 'request') !!} rejected and reversed

{!! $actor !!} rejected your {!! $item['title'] ?? 'request' !!} and reversed it by transfer {!! $reversal !!}.
@else
@php($decision = $review && $kind === 'approved' ? 'acknowledged' : $kind.(! empty($completed) ? ' and completed' : ''))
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
