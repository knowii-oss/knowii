@component('mail::message')
{{ __('You asked to confirm a change in your account on Knowii. Open this link in the browser where you are signed in.') }}

@component('mail::button', ['url' => App\Support\MailText::address($url)])
{{ __('Confirm it is you') }}
@endcomponent

{{ __('The link works once, for :minutes minutes.', ['minutes' => $minutes]) }}

{{ __('If you did not ask for it, do not open the link: somebody may be signed in to your account. Write to the people who run this site.') }}
@endcomponent
