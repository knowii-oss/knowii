@component('mail::message')
{{ App\Support\MailText::plain(__('The email address of your account on Knowii changed to :address. Knowii sends its mail to that address from now on.', ['address' => $address])) }}

@if ($contact !== null)
{{ App\Support\MailText::plain(__('If you did not make this change, write to the operator of this site at :contact.', ['contact' => $contact])) }}
@else
{{ __('If you did not make this change, write to the operator of this site.') }}
@endif
@endcomponent
