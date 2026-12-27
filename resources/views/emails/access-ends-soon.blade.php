{{--
    The email before the end of an access (App\Mail\AccessEndsSoon, #1452): each group with its end, then whom to ask and the
    page of the own access, for each community. The words come from App\Support\AccessEndMailWords. `access-ends-soon-text` has the
    same content in the same order.
--}}
@extends('emails.layouts.notification')

@section('content')
@foreach ($groups as $group)
<div class="thread">
<p class="headline">{{ $group['headline'] }}</p>
<p>{{ $group['details'] }}</p>
</div>
@endforeach
@foreach ($communities as $community)
<p>{{ $community['ask'] }}</p>
<p><a class="button" href="{!! e($community['url']) !!}">{{ $community['button'] }}</a></p>
@endforeach
<p class="reason">{{ $reason }}</p>
@endsection
