{{-- Plain text: no HTML escape. The same content and the same order as `access-ends-soon`, each address after its label --}}
@foreach ($groups as $group)
{!! $group['headline'] !!}
{!! $group['details'] !!}

@endforeach
@foreach ($communities as $community)
{!! $community['ask'] !!}
{!! $community['button'] !!}: {!! $community['url'] !!}

@endforeach
{!! $reason !!}

@include('emails.partials.notification-footer', ['plain' => true])
