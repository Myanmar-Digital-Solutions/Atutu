@extends('merchant.layouts.app')

@section('title', 'Edit offer')
@section('heading', 'Edit offer')
@section('subheading', $offer->title)

@section('content')
    @php
        $statusTone = match ($offer->status) {
            'published' => 'is-green',
            'pending' => 'is-amber',
            'scheduled' => 'is-blue',
            'suspended', 'expired', 'archived' => 'is-red',
            default => 'is-gray',
        };
    @endphp

    <div class="flash" role="status" style="display:flex;align-items:center;justify-content:space-between;gap:12px;">
        <span>
            Status:
            <span class="badge {{ $statusTone }}">{{ ucfirst($offer->status) }}</span>
            @if ($offer->review_note)
                <span class="cell-sub">{{ $offer->review_note }}</span>
            @endif
        </span>
        @if ($offer->status === \App\Modules\Mingalarpar\Models\MarketOffer::STATUS_ARCHIVED)
            <span class="cell-sub">Archived offers cannot be edited.</span>
        @endif
    </div>

    @include('merchant.offers.partials.form', [
        'offer' => $offer,
        'action' => route('merchant.offers.update', $offer),
        'formMethod' => 'PUT',
        'submitLabel' => 'Save changes',
        'coverPreviewUrl' => $coverPreviewUrl,
    ])
@endsection
