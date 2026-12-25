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
@if ($item['text'] !== [])
"{!! implode("\n\n", $item['text']) !!}"

@endif
{!! $item['button'] !!}: {!! $item['url'] !!}

@endforeach
@if ($thread['answer'] !== null)
{!! $thread['answer'] !!}
@endif
@foreach ($thread['reasons'] as $reason)
{!! $reason !!}
@endforeach

@endforeach
@foreach ($more as $link)
{!! $link['label'] !!}: {!! $link['url'] !!}

@endforeach
@include('emails.partials.notification-footer', ['plain' => true])
