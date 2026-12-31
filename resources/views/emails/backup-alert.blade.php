@component('mail::message')
# {{ __('The backups of :site need a look', ['site' => $site]) }}

{{ $problem }}

{{ __('Until this is repaired, you may not get everything back after a problem of the server.') }}

{{ __('This email comes each morning until then. The guide is SELF_HOSTING.md, "Backup".') }}
@endcomponent
