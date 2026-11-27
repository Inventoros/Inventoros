{!! __('You are invited to join :organization.', ['organization' => $brandName]) !!}

{!! __('This link can be used once and expires on :date.', ['date' => $expiry]) !!}

{!! $acceptUrl !!}
@include('emails.text.partials.footer')
