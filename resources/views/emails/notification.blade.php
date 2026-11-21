<x-mail::message>
# {{ $notification->title }}

@if ($notification->body)
{{ $notification->body }}
@endif

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>