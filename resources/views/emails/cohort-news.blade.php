{{--
    A line about a cohort (App\Mail\CohortNews, #2064). The first line comes from App\Support\CohortMessages.
    `cohort-news-text` has the same content in the same order.
--}}
@extends('emails.layouts.notification')

@section('content')
<div class="thread">
<p class="headline">{{ $title }}.</p>
<p>{{ $what }}</p>
</div>
<p><a class="button" href="{!! e($url) !!}">{{ $button }}</a></p>
<p class="reason">{{ $reason }}</p>
@endsection
