<x-mail::message>
# Reset your password

Hi {{ $name }},

We received a request to reset the password for your {{ $portal }} account at {{ config('app.name') }}.

<x-mail::button :url="$url">
Reset password
</x-mail::button>

This link expires in {{ $minutes }} minutes and can only be used once. If you did not request a reset, no action is needed — your current password stays active.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
