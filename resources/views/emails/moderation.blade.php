{{--
    An email about a decision on a report (App\Mail\ModerationMail, #1480): its sentences, one button, and why it came. The
    mail gives the words. It is account mail, so its footer has no stop link and no settings. `moderation-text` has the same
    content in the same order.
--}}
@extends('emails.layouts.notification')

@section('content')
@foreach ($sentences as $sentence)
<p>{{ $sentence }}</p>
@endforeach
<p><a class="button" href="{!! e($url) !!}">{{ $button }}</a></p>
@endsection

@section('footer')
<p>{{ $reason }}</p>
<p>{{ $copyright }}</p>
@endsection
