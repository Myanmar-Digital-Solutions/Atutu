<x-mail::message>
# Your {{ $document->serviceLabel }} receipt

@php($billedTo = $document->billedTo['name'] ?? null)

Hi {{ $billedTo ?: 'there' }},

Thanks for your payment. Your receipt for **{{ $document->formattedTotal() }}** is attached to this email as a PDF.

<x-mail::panel>
**{{ $document->number }}**

{{ $document->title }}

Status: {{ $document->statusLabel() }}
@if ($document->issuedAt !== null)
Issued: {{ \Carbon\CarbonImmutable::parse($document->issuedAt)->format('Y-m-d') }}
@endif
@if ($document->paidAt !== null)
Paid: {{ \Carbon\CarbonImmutable::parse($document->paidAt)->format('Y-m-d') }}
@endif
</x-mail::panel>

@foreach ($document->items as $item)
- {{ $item['label'] }}@if (($item['quantity'] ?? 1) > 1) × {{ $item['quantity'] }}@endif — {{ $document->formatMoney((int) $item['amount']) }}
@endforeach

You can also view this receipt any time from the Receipts section of the {{ config('app.name') }} app.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
