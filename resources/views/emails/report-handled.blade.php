@component('mail::message')
{{ App\Support\MailText::plain($reported) }}

{{ App\Support\MailText::plain($result) }}

{{ App\Support\MailText::plain($resultText) }}

@component('mail::button', ['url' => App\Support\MailText::address($url)])
{{ __('See your report') }}
@endcomponent

{{ __('You got this email because you sent a report. You cannot turn off this email: it tells you your rights.') }}
@endcomponent
