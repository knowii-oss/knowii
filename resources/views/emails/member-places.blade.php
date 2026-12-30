{{--
    A community is nearly full or full (App\Mail\MemberPlaces, #1910). The words come from App\Support\MemberAlertMessages.
    `member-places-text` has the same content in the same order.
--}}
@extends('emails.layouts.notification')

@section('content')
<div class="thread">
<p class="headline">{{ $title }}.</p>
<p>{{ $whatChanges }}</p>
</div>
<p><a class="button" href="{!! e($url) !!}">{{ $button }}</a></p>
<p class="reason">{{ $reason }}</p>
@endsection
