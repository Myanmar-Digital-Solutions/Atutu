@php
    $status = $settlement?->status;

    $tone = match ($status) {
        \App\Modules\Payments\Models\PaymentSettlement::STATUS_SETTLED => 'is-green',
        \App\Modules\Payments\Models\PaymentSettlement::STATUS_REFUNDED => 'is-violet',
        \App\Modules\Payments\Models\PaymentSettlement::STATUS_FAILED => 'is-red',
        \App\Modules\Payments\Models\PaymentSettlement::STATUS_PENDING => 'is-amber',
        default => 'is-gray',
    };
@endphp
<span class="badge {{ $tone }}">{{ $status ? ucfirst($status) : 'No record' }}</span>
