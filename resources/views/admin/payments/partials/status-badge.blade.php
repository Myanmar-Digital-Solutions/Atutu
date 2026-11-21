@php
    $tone = match ($status) {
        \App\Modules\Payments\Models\Payment::STATUS_SUCCEEDED => 'is-green',
        \App\Modules\Payments\Models\Payment::STATUS_FAILED => 'is-red',
        \App\Modules\Payments\Models\Payment::STATUS_REFUNDED => 'is-violet',
        default => 'is-amber',
    };
@endphp
<span class="badge {{ $tone }}">{{ ucfirst($status) }}</span>
