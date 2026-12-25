@component('mail::message')
@if ($setUp)
{{ __('Someone who is signed in to your account on Knowii entered :count wrong codes while they set up two-factor authentication. To protect your account, the set-up is closed until :until.', ['count' => $count, 'until' => $closedUntil]) }}

{{ __('If it was you, try again after that time, with the code that your authenticator app shows then.') }}

{{ __('If it was not you, someone else uses your account: change your password now.') }}

{{ __('A change of your password opens the set-up again at once, and signs out the other browsers.') }}
@else
{{ __('The right password of your account on Knowii (or a sign-in link sent to this address) was used, then wrong codes of two-factor authentication were entered :count times. To protect your account, the second step of the sign-in is closed until :until.', ['count' => $count, 'until' => $closedUntil]) }}

{{ __('If it was you, sign in again after that time, with the code of your authenticator app or a recovery code.') }}

{{ __('If it was not you, someone knows your password: change it now.') }}

{{ __('A change of your password opens the second step of the sign-in again at once.') }}
@endif

@component('mail::button', ['url' => App\Support\MailText::address($resetUrl)])
{{ __('Change your password') }}
@endcomponent
@endcomponent
