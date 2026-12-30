{{-- Plain text: no HTML escape. The same content and the same order as `member-places`, the address after its label --}}
{!! $title !!}.
{!! $whatChanges !!}

{!! $button !!}: {!! $url !!}

{!! $reason !!}

@include('emails.partials.notification-footer', ['plain' => true])
