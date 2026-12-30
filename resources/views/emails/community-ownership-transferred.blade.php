@component('mail::message')
{{ App\Support\MailText::plain(__('You said yes to :name: you are the owner of the :community community on Knowii now.', ['name' => $formerOwnerName, 'community' => $communityName])) }}

{{ App\Support\MailText::plain($isFormerOwnerAdmin
    ? __('As the owner, you can change the details of the community, choose its admins, give the community to another member and delete it. :name is now an admin.', ['name' => $formerOwnerName])
    : __('As the owner, you can change the details of the community, choose its admins, give the community to another member and delete it. :name is now a member, because the team has no free place.', ['name' => $formerOwnerName])) }}

@component('mail::button', ['url' => App\Support\MailText::address($settingsUrl)])
{{ __('Open the settings of the community') }}
@endcomponent

{{ __('If you do not want to own this community any more, ask another member in the settings. The person must say yes.') }}
@endcomponent
