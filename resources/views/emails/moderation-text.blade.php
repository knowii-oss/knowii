{{-- Plain text: no HTML escape. The same content and the same order as `moderation`, the address after its label --}}
@foreach ($sentences as $sentence)
{!! $sentence !!}

@endforeach
{!! $button !!}: {!! $url !!}

{!! $reason !!}

{!! $copyright !!}
