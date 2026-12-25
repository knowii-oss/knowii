{{-- Plain text: no HTML escape. The same content and the same order as `needs-you`, each address after its label --}}
@foreach ($threads as $thread)
@if ($thread['title'] !== null)
{!! $thread['title'] !!}
@endif
{!! $thread['place'] !!}

@foreach ($thread['items'] as $item)
{!! $item['headline'] !!}:

@if ($item['quote'] !== null)
{!! $item['quoteLabel'] !!} "{!! $item['quote'] !!}"

@endif
"{!! implode("\n\n", $item['text']) !!}"

{!! $item['button'] !!}: {!! $item['url'] !!}

@endforeach
{!! $answer !!}
@foreach ($thread['reasons'] as $reason)
{!! $reason !!}
@endforeach

@endforeach
@if ($more !== null)
{!! $more !!}: {!! $moreUrl !!}

@endif
@include('emails.partials.notification-footer', ['plain' => true])
