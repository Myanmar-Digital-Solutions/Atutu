<x-mail::message>
# Mail is working

This is a test message from {{ config('app.name') }}.

- Transport: {{ config('mail.default') }}
- From: {{ config('mail.from.address') }}
- Sent: {{ now()->toDayDateTimeString() }}

If you can read this, outgoing email is configured correctly.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
