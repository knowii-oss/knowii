{{--
    The email about new reports for a person who may decide on them (App\Mail\NewReports, #1480): the reasons and the place of
    each one, and a button to its case. The words come from App\Support\NewReportMailWords. `new-reports-text` has the same
    content in the same order.
--}}
@extends('emails.layouts.notification')

@section('content')
@foreach ($reports as $report)
<div class="thread">
<p class="headline">{{ $report['headline'] }}</p>
<p class="place">{{ $report['place'] }}</p>
<p><a class="button" href="{!! e($report['url']) !!}">{{ $report['button'] }}</a></p>
</div>
@endforeach
@foreach ($more as $link)
<p><a href="{!! e($link['url']) !!}">{{ $link['label'] }}</a></p>
@endforeach
<p class="reason">{{ $reason }}</p>
@endsection
