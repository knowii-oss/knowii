{{--
    The footer of a notification email (#1478, ADR 0054, design 5.6 point 7): the stop link of the group of the mail (the
    same address as its List-Unsubscribe header; a mail with several groups has one link for each, #1393; a mail without a group
    has a note in place of the link, #1480), the settings, then the operator and its postal address. The words are the
    ones that the owner approved. `plain` gives the plain-text part, in the same order, each address on its own line after
    its label. NotificationMail::footerData() gives the values; the reason line ("You got this because ...") is next to the
    items that it explains (#1393). In a Markdown mail, "{{ }}" escapes no quote: an address in an attribute is written "{!! e(...) !!}" (ADR 0069).
--}}
@if ($plain ?? false)
{{-- Plain text: no HTML escape --}}
@foreach ($stopLinks as $link)
{!! $link['label'] !!}: {!! $link['url'] !!}
@endforeach
@if (($stopNote ?? null) !== null)
{!! $stopNote !!}
@endif
Settings: {!! $settingsUrl !!}
{!! $operatorLine !!}
@else
@if (($stopNote ?? null) !== null)
<p>{{ $stopNote }}</p>
@endif
<ul>
@foreach ($stopLinks as $link)
    <li><a href="{!! e($link['url']) !!}">{{ $link['label'] }}</a></li>
@endforeach
    <li><a href="{!! e($settingsUrl) !!}">Settings</a></li>
</ul>
<p>{{ $operatorLine }}</p>
@endif
