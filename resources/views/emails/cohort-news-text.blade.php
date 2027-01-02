{{-- Plain text: no HTML escape. The same content and the same order as `cohort-news`, the address after its label --}}
{!! $title !!}.
{!! $what !!}

{!! $button !!}: {!! $url !!}

{!! $reason !!}

@include('emails.partials.notification-footer', ['plain' => true])
