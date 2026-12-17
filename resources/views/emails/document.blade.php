<x-mail::message>
# {{ $document->kindLabel() }} {{ $document->number }}

{{ $greeting !== '' ? $greeting : 'Hello,' }}

{!! nl2br(e($body)) !!}

<x-mail::panel>
**{{ $document->number }}** — {{ $document->statusLabel() }}

Issue date: {{ \Carbon\Carbon::instance($document->issue_date)->format('Y-m-d') }}
@if ($document->due_date !== null)
Due date: {{ \Carbon\Carbon::instance($document->due_date)->format('Y-m-d') }}
@endif
Total: {{ \App\Modules\Wallet\Support\Money::price((int) $document->grand_total) }}
@if ((int) $document->balance > 0)
Balance due: {{ \App\Modules\Wallet\Support\Money::price((int) $document->balance) }}
@endif
</x-mail::panel>

@if ($terms !== '')
**Terms**

{!! nl2br(e($terms)) !!}
@endif

The PDF copy of this document is attached.

Thanks,<br>
{{ $footer !== '' ? $footer : config('app.name') }}
</x-mail::message>
