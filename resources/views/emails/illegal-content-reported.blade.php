@component('mail::message')
{{ App\Support\MailText::plain(__('A member of :community reported :kind as against the law.', ['community' => $community, 'kind' => $aKind])) }}

{{ __('Their words:') }}

{{ App\Support\MailText::plain($words) }}

@if ($url !== null)
@component('mail::button', ['url' => App\Support\MailText::address($url)])
{{ __('Open the page of the :kind', ['kind' => $kind]) }}
@endcomponent
@elseif ($gone)
{{ __('The :kind is no longer there. Its copy is in the case.', ['kind' => $kind]) }}
@else
{{ __('Only the participants of the conversation can open a direct message. Its copy is in the case.') }}
@endif

{{ __('Item: :kind :item. Case: :case', ['kind' => $kind, 'item' => $item, 'case' => $case]) }}

{{ __('The team of the community sees the report in its queue too. This mail does not name the member who reported.') }}
@endcomponent
