{{--
    The page of a notification email (#1393, design 5.6): one column of text, no picture, the colors of the light and of the
    dark mode of the mail program (contrast 4.5:1 at least in both), 16 px, links of 24 px at least. A view that extends it
    gives `title` (the subject) and the section `content`; the values of NotificationMail::footerData() are the footer. The
    emails about a decision on a report have the same page (`moderation`), with a section `footer` of their own.

    WARNING: every value of a person goes through "{{ }}" in a paragraph of its own. A mail never holds the HTML of a member.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="ltr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="supported-color-schemes" content="light dark">
<title>{{ $title }}</title>
<style>
:root { color-scheme: light dark; supported-color-schemes: light dark; }
body { margin: 0; padding: 0; background-color: #ffffff; color: #1f2937; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size: 16px; line-height: 1.5; }
.page { width: 100%; max-width: 600px; margin: 0 auto; }
.cell { padding: 24px 16px; text-align: start; }
p { margin: 0 0 16px; overflow-wrap: anywhere; }
a { color: #1d4ed8; }
.app { font-weight: 700; }
.thread { padding: 0 0 8px; margin: 0 0 24px; border-bottom: 1px solid #6b7280; }
.thread-title { margin: 0; font-size: 20px; font-weight: 700; line-height: 1.3; }
.place, .reason, .footer { color: #4b5563; font-size: 14px; }
.headline { margin: 0 0 16px; font-size: 16px; font-weight: 700; overflow-wrap: anywhere; }
.quote { padding-inline-start: 12px; border-inline-start: 3px solid #6b7280; color: #4b5563; }
.text { white-space: pre-wrap; }
.button { display: inline-block; padding: 10px 16px; border-radius: 6px; background-color: #1d4ed8; color: #ffffff; font-weight: 700; text-decoration: none; }
.footer ul { margin: 0 0 16px; padding: 0; list-style: none; }
.footer li a { display: inline-block; min-height: 24px; padding: 4px 0; }
@media (prefers-color-scheme: dark) {
body { background-color: #111827; color: #f3f4f6; }
a { color: #93c5fd; }
.place, .reason, .footer, .quote { color: #d1d5db; }
.button { background-color: #93c5fd; color: #111827; }
}
</style>
</head>
<body>
<table class="page" role="presentation" cellpadding="0" cellspacing="0" border="0" align="center">
<tr>
<td class="cell">
<p class="app"><a href="{!! e(config('app.url')) !!}">{{ config('app.name') }}</a></p>
@yield('content')
<div class="footer">
@hasSection('footer')
@yield('footer')
@else
@include('emails.partials.notification-footer')
@endif
</div>
</td>
</tr>
</table>
</body>
</html>
