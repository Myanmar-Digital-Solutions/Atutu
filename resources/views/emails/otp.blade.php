<x-mail::message>
# Your verification code

Use this code to sign in to {{ config('app.name') }}:

<x-mail::panel>
**{{ $code }}**
</x-mail::panel>

It expires in {{ $minutes }} minutes. If you did not request it, you can ignore this email.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
