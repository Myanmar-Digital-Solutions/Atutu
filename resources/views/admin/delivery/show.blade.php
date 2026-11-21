@extends('admin.layouts.app')

@section('title', 'Delivery '.$delivery->code)
@section('heading', 'Delivery')
@section('subheading', 'Parcel courier operations board')

@section('content')
    @php
        $toneFor = fn (string $status): string => match ($status) {
            \App\Modules\Delivery\Models\Delivery::STATUS_DELIVERED,
            \App\Modules\Delivery\Models\Delivery::EVENT_STOP_DEPARTED => 'is-green',
            \App\Modules\Delivery\Models\Delivery::STATUS_CANCELLED,
            \App\Modules\Delivery\Models\Delivery::STATUS_FAILED,
            \App\Modules\Delivery\Models\Delivery::RECEIPT_DISPUTED => 'is-red',
            \App\Modules\Delivery\Models\Delivery::STATUS_ASSIGNED,
            \App\Modules\Delivery\Models\Delivery::STATUS_OUT_FOR_DELIVERY,
            \App\Modules\Delivery\Models\Delivery::EVENT_GEOFENCE => 'is-blue',
            \App\Modules\Delivery\Models\Delivery::STATUS_PICKED_UP,
            \App\Modules\Delivery\Models\Delivery::STATUS_IN_TRANSIT => 'is-violet',
            default => 'is-amber',
        };
        $tone = $toneFor($delivery->status);
        $payment = collect(config('delivery.payment_methods', []))->firstWhere('key', $delivery->payment_method);
        $receiptTone = $delivery->receipt_status === \App\Modules\Delivery\Models\Delivery::RECEIPT_DISPUTED
            ? 'is-red'
            : ($delivery->receipt_status === \App\Modules\Delivery\Models\Delivery::RECEIPT_CONFIRMED ? 'is-green' : 'is-amber');
    @endphp

    <div class="stat-grid">
        <div class="stat {{ $tone }}">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ $delivery->statusLabel() }}</span>
            <span class="stat-hint">{{ $delivery->delayed_at ? 'Delayed · ETA pushed' : ($delivery->estimated_delivery_at?->format('M j, H:i') ?? 'No ETA') }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Fee</span>
            <span class="stat-value">{{ number_format($delivery->fee) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($delivery->currency) }} · {{ number_format($delivery->distance_km, 1) }} km</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Rating</span>
            <span class="stat-value">{{ $delivery->rating ? $delivery->rating.'/5' : '—' }}</span>
            <span class="stat-hint">{{ $delivery->rated_at?->format('M j, Y') ?? 'Not rated yet' }}</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Proof photos</span>
            <span class="stat-value">{{ number_format($delivery->proofs->count()) }}</span>
            <span class="stat-hint">{{ $delivery->recipient_name ? 'Received by '.$delivery->recipient_name : 'Awaiting delivery' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div class="profile-name">
                    {{ $delivery->code }}
                    <span class="badge {{ $tone }}">{{ $delivery->statusLabel() }}</span>
                    @if ($delivery->delayed_at)
                        <span class="badge is-amber">Delayed</span>
                    @endif
                </div>
                <div class="profile-sub">{{ $delivery->service_label }} · {{ $delivery->courierPartner?->name ?? $delivery->courier_name }}</div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.delivery.index') }}">Back to board</a>
                <a class="btn" href="{{ route('admin.delivery.couriers.index', ['q' => $delivery->courier_name]) }}">Courier profile</a>
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Shipper</div>
                <div class="detail-value">
                    @if ($delivery->user)
                        <a href="{{ route('admin.users.show', $delivery->user_id) }}">{{ $delivery->user->displayName() }}</a>
                        <div class="cell-sub mono">{{ $delivery->user->phone }}</div>
                    @else
                        —
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Driver</div>
                <div class="detail-value">
                    {{ $delivery->driver_name ?: 'Unassigned' }}
                    @if ($delivery->driver_phone)
                        <div class="cell-sub mono">{{ $delivery->driver_phone }}</div>
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Pickup</div>
                <div class="detail-value">{{ $delivery->pickup_name }}<div class="cell-sub">{{ $delivery->pickup_phone }} · {{ $delivery->pickup_address }}</div></div>
            </div>
            <div>
                <div class="detail-label">Dropoff</div>
                <div class="detail-value">{{ $delivery->dropoff_name }}<div class="cell-sub">{{ $delivery->dropoff_phone }} · {{ $delivery->dropoff_address }}</div></div>
            </div>
            <div>
                <div class="detail-label">Parcel</div>
                <div class="detail-value">
                    {{ $delivery->parcel_type }} · {{ $delivery->size }}
                    <div class="cell-sub">{{ $delivery->weight_kg }} kg · declared {{ \App\Modules\Wallet\Support\Money::format($delivery->declared_value, $delivery->currency) }}</div>
                </div>
            </div>
            <div>
                <div class="detail-label">Payment</div>
                <div class="detail-value">
                    {{ $payment['label'] ?? ($delivery->payment_method ?: '—') }}
                    @if ($delivery->cod_amount)
                        <div class="cell-sub">
                            COD {{ \App\Modules\Wallet\Support\Money::format($delivery->cod_amount, $delivery->currency) }}
                            {{ $delivery->cod_collected_at ? '· collected '.$delivery->cod_collected_at->format('M j, H:i') : '· not collected' }}
                        </div>
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Goods receipt</div>
                <div class="detail-value">
                    <span class="badge {{ $receiptTone }}">{{ $delivery->receiptStatusLabel() }}</span>
                    @if ($delivery->receipt_condition)
                        <div class="cell-sub">{{ \App\Modules\Delivery\Models\Delivery::RECEIPT_CONDITIONS[$delivery->receipt_condition] ?? $delivery->receipt_condition }}</div>
                    @endif
                    @if ($delivery->received_by)
                        <div class="cell-sub">Received by {{ $delivery->received_by }}{{ $delivery->received_at ? ' · '.$delivery->received_at->format('M j, H:i') : '' }}</div>
                    @endif
                    @if ($delivery->receipt_note)
                        <div class="cell-sub">{{ $delivery->receipt_note }}</div>
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Pickup slot</div>
                <div class="detail-value">
                    @if ($delivery->warehouseSlot)
                        {{ $delivery->warehouseSlot->starts_at?->format('M j, H:i') }}–{{ $delivery->warehouseSlot->ends_at?->format('H:i') }}
                        <div class="cell-sub">{{ $delivery->warehouseSlot->booked }}/{{ $delivery->warehouseSlot->capacity }} booked</div>
                    @else
                        —
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Recipient</div>
                <div class="detail-value">{{ $delivery->recipient_name ?: '—' }}<div class="cell-sub">{{ $delivery->pod_notes ?: 'No POD notes' }}</div></div>
            </div>
            <div>
                <div class="detail-label">Failure</div>
                <div class="detail-value">{{ $delivery->failure_reason ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Created</div>
                <div class="detail-value">{{ $delivery->created_at?->format('M j, Y H:i') }}</div>
            </div>
            <div>
                <div class="detail-label">Accepted</div>
                <div class="detail-value">{{ $delivery->accepted_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Picked up</div>
                <div class="detail-value">{{ $delivery->picked_up_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Delivered</div>
                <div class="detail-value">{{ $delivery->delivered_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Last driver ping</div>
                <div class="detail-value">
                    {{ $delivery->location_updated_at?->format('M j, H:i') ?? '—' }}
                    @if ($delivery->current_lat !== null && $delivery->current_lng !== null)
                        <div class="cell-sub mono">{{ $delivery->current_lat }}, {{ $delivery->current_lng }}</div>
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Tracking points</div>
                <div class="detail-value">{{ number_format($delivery->trackPoints->count()) }}</div>
            </div>
        </div>
    </section>

    @if ($delivery->stops->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Route stops</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Stop</th>
                            <th>Address</th>
                            <th>Status</th>
                            <th>Arrived</th>
                            <th>Departed</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($delivery->stops as $stop)
                            <tr>
                                <td>{{ $stop->position }}</td>
                                <td>
                                    {{ $stop->name ?: '—' }}
                                    @if ($stop->phone)
                                        <div class="cell-sub mono">{{ $stop->phone }}</div>
                                    @endif
                                </td>
                                <td>
                                    {{ $stop->address }}
                                    @if ($stop->notes)
                                        <div class="cell-sub">{{ $stop->notes }}</div>
                                    @endif
                                </td>
                                <td>
                                    <span class="badge {{ $stop->status === 'departed' ? 'is-green' : ($stop->status === 'arrived' ? 'is-amber' : '') }}">
                                        {{ $stop->statusLabel() }}
                                    </span>
                                </td>
                                <td class="cell-sub">{{ $stop->arrived_at?->format('M j, H:i') ?? '—' }}</td>
                                <td class="cell-sub">{{ $stop->departed_at?->format('M j, H:i') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($delivery->proofs->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Proof of delivery</h2>
            </div>
            <div class="panel-body" style="display:flex;flex-wrap:wrap;gap:12px;">
                @foreach ($proofs as $proof)
                    <figure style="margin:0;max-width:220px;">
                        @if ($proof['url'])
                            <a href="{{ $proof['url'] }}" target="_blank" rel="noopener">
                                <img src="{{ $proof['url'] }}" alt="Delivery proof {{ $proof['id'] }}" loading="lazy"@if ($proof['width'] && $proof['height']) width="{{ $proof['width'] }}" height="{{ $proof['height'] }}"@endif style="width:100%;height:auto;border-radius:10px;border:1px solid rgba(0,0,0,.08);">
                            </a>
                        @else
                            <div class="cell-sub">File missing</div>
                        @endif
                        <figcaption class="cell-sub">{{ ucfirst($proof['kind']) }} · {{ number_format($proof['size'] / 1024, 0) }} KB</figcaption>
                    </figure>
                @endforeach
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Timeline</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Event</th>
                        <th>Note</th>
                        <th>Actor</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($delivery->events as $event)
                        <tr>
                            <td class="cell-sub">{{ $event->occurred_at?->format('M j, Y H:i') }}</td>
                            <td>
                                <span class="badge {{ $toneFor($event->status) }}">{{ $event->statusLabel() }}</span>
                                @if ($event->label !== $event->statusLabel())
                                    <div class="cell-sub">{{ $event->label }}</div>
                                @endif
                            </td>
                            <td>{{ $event->note ?: '—' }}</td>
                            <td class="cell-sub">{{ $event->user?->displayName() ?? 'System' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No events recorded yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
