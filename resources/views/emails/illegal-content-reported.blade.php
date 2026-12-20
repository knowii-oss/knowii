@component('mail::message')
{{ App\Support\MailText::plain(__('A member of :community reported a :kind as against the law.', ['community' => $community, 'kind' => $kind])) }}

{{ __('Their words:') }}

{{ App\Support\MailText::plain($words) }}

@component('mail::button', ['url' => App\Support\MailText::address($url)])
{{ __('Open the page of the :kind', ['kind' => $kind]) }}
@endcomponent

{{ __('Item: :kind :item. Case: :case', ['kind' => $kind, 'item' => $item, 'case' => $case]) }}

{{ __('The team of the community sees the report in its queue too. This mail does not name the member who reported.') }}
@endcomponent
