{{-- Plain text: no HTML escape. The same content and the same order as `new-reports`, each address after its label --}}
@foreach ($reports as $report)
{!! $report['headline'] !!}
{!! $report['place'] !!}
{!! $button !!}: {!! $report['url'] !!}

@endforeach
@foreach ($more as $link)
{!! $link['label'] !!}: {!! $link['url'] !!}

@endforeach
{!! $reason !!}

@include('emails.partials.notification-footer', ['plain' => true])
