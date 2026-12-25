@component('mail::message')
{{ App\Support\MailText::plain($statement['decision']) }}

@if ($statement['about'] !== null)
{{ App\Support\MailText::plain($statement['about']) }}

@endif
@if ($statement['rule'] !== null)
{{ App\Support\MailText::plain($statement['rule']) }}

@endif
@if ($note !== null)
{{ App\Support\MailText::plain(__('Note of the team: :note', ['note' => $note])) }}

@endif
{{ App\Support\MailText::plain($statement['origin']) }}

{{ App\Support\MailText::plain($statement['effect']) }}

{{ App\Support\MailText::plain($statement['contest']) }}

@component('mail::button', ['url' => App\Support\MailText::address($url)])
{{ __('See the decision') }}
@endcomponent

{{ App\Support\MailText::plain(__('You got this email because the team of :community decided about your content or your membership. You cannot turn off this email: it tells you your rights.', ['community' => $community])) }}
@endcomponent
