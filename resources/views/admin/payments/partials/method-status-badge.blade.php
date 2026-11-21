@php
    $tone = match ($status) {
        \App\Modules\Payments\Models\PaymentMethod::STATUS_ACTIVE => 'is-green',
        \App\Modules\Payments\Models\PaymentMethod::STATUS_PENDING_REVIEW => 'is-amber',
        \App\Modules\Payments\Models\PaymentMethod::STATUS_REJECTED => 'is-red',
        default => 'is-gray',
    };
@endphp
<span class="badge {{ $tone }}">{{ ucfirst(str_replace('_', ' ', $status)) }}</span>
