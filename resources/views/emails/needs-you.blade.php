{{--
    The email about what needs the member (App\Mail\NeedsYou, #1393, design 5.6): the threads, each one with its items. The
    words come from App\Support\NotificationMailWords. `needs-you-text` has the same content in the same order.
--}}
@extends('emails.layouts.notification')

@section('content')
@foreach ($threads as $thread)
<div class="thread">
@if ($thread['title'] !== null)
<p class="thread-title" dir="auto">{{ $thread['title'] }}</p>
@endif
<p class="place">{{ $thread['place'] }}</p>
@foreach ($thread['items'] as $item)
<p class="headline">{{ $item['headline'] }}</p>
@if ($item['quote'] !== null)
<p class="quote">{{ $item['quoteLabel'] }} <bdi>{{ $item['quote'] }}</bdi></p>
@endif
@foreach ($item['text'] as $paragraph)
<p class="text" dir="auto">{!! str_replace("\n", '<br>', e($paragraph)) !!}</p>
@endforeach
<p><a class="button" href="{!! e($item['url']) !!}">{{ $item['button'] }}</a></p>
@endforeach
@if ($thread['answer'] !== null)
<p>{{ $thread['answer'] }}</p>
@endif
@foreach ($thread['reasons'] as $reason)
<p class="reason">{{ $reason }}</p>
@endforeach
</div>
@endforeach
@foreach ($more as $link)
<p><a href="{!! e($link['url']) !!}">{{ $link['label'] }}</a></p>
@endforeach
@endsection
