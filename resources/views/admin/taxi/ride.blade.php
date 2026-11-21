@extends('admin.layouts.app')

@section('title', 'Ride '.$ride->code)
@section('heading', 'Taxi')
@section('subheading', 'Ride '.$ride->code.' · '.ucfirst(str_replace('_', ' ', $ride->status)).' · '.$ride->created_at?->format('M j, Y H:i'))

@section('content')
    @include('admin.taxi.partials.tabs')

    @php
        $rideTone = match ($ride->status) {
            \App\Modules\Taxi\Models\TaxiRide::STATUS_COMPLETED => 'is-green',
            \App\Modules\Taxi\Models\TaxiRide::STATUS_CANCELLED => 'is-red',
            \App\Modules\Taxi\Models\TaxiRide::STATUS_IN_PROGRESS,
            \App\Modules\Taxi\Models\TaxiRide::STATUS_ARRIVED,
            \App\Modules\Taxi\Models\TaxiRide::STATUS_ASSIGNED => 'is-blue',
            \App\Modules\Taxi\Models\TaxiRide::STATUS_SEARCHING,
            \App\Modules\Taxi\Models\TaxiRide::STATUS_SCHEDULED => 'is-amber',
            default => 'is-gray',
        };
    @endphp

    <div class="stat-grid">
        <div class="stat {{ $rideTone }}">
            <div class="stat-label">Status</div>
            <div class="stat-value">{{ ucfirst(str_replace('_', ' ', $ride->status)) }}</div>
            <div class="stat-hint">{{ $ride->isScheduled() ? 'Scheduled' : 'On demand' }} · {{ ucfirst($ride->fareMode()) }}</div>
        </div>
        <div class="stat is-green">
            <div class="stat-label">Final fare</div>
            <div class="stat-value">{{ $ride->final_fare !== null ? number_format($ride->final_fare) : '—' }}</div>
            <div class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($ride->currency) }} · est. {{ number_format($ride->estimated_fare) }}</div>
        </div>
        <div class="stat is-blue">
            <div class="stat-label">Distance</div>
            <div class="stat-value">{{ number_format((float) $ride->distance_km, 1) }} km</div>
            <div class="stat-hint">{{ $ride->duration_minutes }} min · {{ $ride->tracked_points }} track points</div>
        </div>
        <div class="stat is-violet">
            <div class="stat-label">Driver earnings</div>
            <div class="stat-value">{{ number_format($ride->driver_earnings) }}</div>
            <div class="stat-hint">Platform fee {{ number_format($ride->platform_fee) }}</div>
        </div>
        <div class="stat is-amber">
            <div class="stat-label">Ratings</div>
            <div class="stat-value">{{ $ride->rider_rating !== null ? $ride->rider_rating.' / 5' : '—' }}</div>
            <div class="stat-hint">Driver rated {{ $ride->driver_rating !== null ? $ride->driver_rating.' / 5' : '—' }}</div>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Trip</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.taxi.rides.index') }}">Back to rides</a>
                @if ($ride->driver)
                    <a class="btn btn-sm" href="{{ route('admin.users.show', $ride->driver->user_id) }}">Driver account</a>
                @endif
                <a class="btn btn-sm" href="{{ route('admin.users.show', $ride->rider_id) }}">Rider account</a>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <tbody>
                    <tr>
                        <th>Rider</th>
                        <td>
                            <div class="cell-main">{{ $ride->rider?->displayName() ?? 'Deleted rider' }}</div>
                            <div class="cell-sub mono">{{ $ride->rider?->phone }}</div>
                        </td>
                        <th>Driver</th>
                        <td>
                            @if ($ride->driver)
                                <div class="cell-main">{{ $ride->driver->user?->displayName() ?? 'Deleted driver' }}</div>
                                <div class="cell-sub">{{ $ride->driver->vehicle_make }} {{ $ride->driver->vehicle_model }} · {{ $ride->driver->plate_number }}</div>
                            @else
                                <span class="cell-sub">No driver assigned</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Pickup</th>
                        <td>{{ $ride->pickup_address }}</td>
                        <th>Dropoff</th>
                        <td>{{ $ride->dropoff_address }}</td>
                    </tr>
                    <tr>
                        <th>Vehicle type</th>
                        <td>{{ $ride->vehicleType?->name ?? '—' }}</td>
                        <th>Payment</th>
                        <td>
                            {{ ucfirst(str_replace('_', ' ', (string) $ride->payment_method)) }}
                            @if ($ride->payment_reference)
                                <div class="cell-sub mono">Ref {{ $ride->payment_reference }}</div>
                            @endif
                            @if ($ride->payment_confirmed_at)
                                <div class="cell-sub">Confirmed {{ $ride->payment_confirmed_at->format('M j, H:i') }}</div>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Fare mode</th>
                        <td>
                            <span class="badge is-gray">{{ ucfirst($ride->fareMode()) }}</span>
                            @if ($ride->fixedRoute)
                                <div class="cell-sub">{{ $ride->fixedRoute->name }}</div>
                            @endif
                        </td>
                        <th>{{ $ride->isScheduled() ? 'Scheduled' : 'Fare range' }}</th>
                        <td>
                            @if ($ride->isScheduled() && $ride->scheduled_at)
                                {{ $ride->scheduled_at->format('M j, Y H:i') }}
                                @if ($ride->scheduled_dispatch_at)
                                    <div class="cell-sub">Dispatch at {{ $ride->scheduled_dispatch_at->format('M j, H:i') }}</div>
                                @endif
                            @elseif ($ride->fare_min !== null || $ride->fare_max !== null)
                                {{ number_format((int) $ride->fare_min) }} – {{ number_format((int) $ride->fare_max) }}
                            @else
                                <span class="cell-sub">—</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Quoted distance</th>
                        <td>{{ number_format((float) $ride->distance_km, 1) }} km · {{ $ride->duration_minutes }} min</td>
                        <th>Surge</th>
                        <td>{{ number_format((float) $ride->surge_multiplier, 2) }}×</td>
                    </tr>
                    <tr>
                        <th>GPS meter</th>
                        <td>
                            @if ($ride->actual_distance_km !== null)
                                {{ number_format((float) $ride->actual_distance_km, 2) }} km
                                · {{ $ride->actual_duration_minutes !== null ? $ride->actual_duration_minutes.' min' : '—' }}
                            @else
                                <span class="cell-sub">No GPS track recorded</span>
                            @endif
                        </td>
                        <th>Fare basis</th>
                        <td>
                            <span class="badge {{ $ride->fare_basis === 'metered' ? 'is-green' : 'is-gray' }}">
                                {{ ucfirst($ride->fare_basis ?? 'estimate') }}
                            </span>
                            <div class="cell-sub">{{ $ride->tracked_points }} track points</div>
                        </td>
                    </tr>
                    @if ($ride->cancelled_at)
                        <tr>
                            <th>Cancelled</th>
                            <td>
                                {{ $ride->cancelled_at->format('M j, Y H:i') }}
                                <div class="cell-sub">By {{ $ride->cancelled_by }} · {{ $ride->cancellation_reason }}</div>
                            </td>
                            <th>Cancellation fee</th>
                            <td>{{ number_format($ride->cancellation_fee) }}</td>
                        </tr>
                    @endif
                    @if ($ride->notes)
                        <tr>
                            <th>Rider notes</th>
                            <td colspan="3">{{ $ride->notes }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Fare breakdown</h2>
            <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label($ride->currency) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <tbody>
                    <tr>
                        <th>Base fare</th>
                        <td class="num">{{ number_format($ride->base_fare) }}</td>
                        <th>Distance fare</th>
                        <td class="num">{{ number_format($ride->distance_fare) }}</td>
                    </tr>
                    <tr>
                        <th>Time fare</th>
                        <td class="num">{{ number_format($ride->time_fare) }}</td>
                        <th>Waiting fare</th>
                        <td class="num">{{ number_format($ride->waiting_fare) }}</td>
                    </tr>
                    <tr>
                        <th>Night surcharge</th>
                        <td class="num">{{ number_format($ride->night_surcharge) }}</td>
                        <th>Peak surcharge</th>
                        <td class="num">{{ number_format($ride->peak_surcharge) }}</td>
                    </tr>
                    <tr>
                        <th>Weather surcharge</th>
                        <td class="num">{{ number_format($ride->weather_surcharge) }}</td>
                        <th>Luggage fee</th>
                        <td class="num">{{ number_format($ride->luggage_fee) }}</td>
                    </tr>
                    <tr>
                        <th>Surcharge total</th>
                        <td class="num">{{ number_format($ride->surcharge_total) }}</td>
                        <td></td>
                        <td></td>
                    </tr>
                    <tr>
                        <th>Toll fee</th>
                        <td class="num">{{ number_format($ride->toll_fee) }}</td>
                        <th>Parking fee</th>
                        <td class="num">{{ number_format($ride->parking_fee) }}</td>
                    </tr>
                    <tr>
                        <th>Estimated total</th>
                        <td class="num">{{ number_format($ride->estimated_fare) }}</td>
                        <th>Offered / agreed</th>
                        <td class="num">
                            {{ $ride->offered_fare !== null ? number_format($ride->offered_fare) : '—' }}
                            @if ($ride->agreed_fare !== null)
                                <div class="cell-sub">Agreed {{ number_format($ride->agreed_fare) }}</div>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Final fare</th>
                        <td class="num"><strong>{{ $ride->final_fare !== null ? number_format($ride->final_fare) : '—' }}</strong></td>
                        <th>Tip</th>
                        <td class="num">{{ number_format($ride->tip_amount) }}</td>
                    </tr>
                    <tr>
                        <th>Platform fee</th>
                        <td class="num">{{ number_format($ride->platform_fee) }}</td>
                        <th>Driver earnings</th>
                        <td class="num">{{ number_format($ride->driver_earnings) }}</td>
                    </tr>
                    <tr>
                        <th>Rider rating</th>
                        <td class="num">{{ $ride->rider_rating !== null ? $ride->rider_rating.' / 5' : '—' }}</td>
                        <th>Driver rating</th>
                        <td class="num">{{ $ride->driver_rating !== null ? $ride->driver_rating.' / 5' : '—' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    @if ($ride->stops->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Stops</h2>
                <span class="badge is-gray">{{ $ride->stops->count() }} extra stops</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Address</th>
                            <th>Status</th>
                            <th>Arrived</th>
                            <th>Completed</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ride->stops as $stop)
                            <tr>
                                <td>{{ $stop->sequence }}</td>
                                <td>{{ $stop->address }}</td>
                                <td><span class="badge is-gray">{{ str_replace('_', ' ', $stop->status) }}</span></td>
                                <td class="cell-sub">{{ $stop->arrived_at?->format('M j, H:i') ?? '—' }}</td>
                                <td class="cell-sub">{{ $stop->completed_at?->format('M j, H:i') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($ride->counters->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Counter-offers</h2>
                <span class="badge is-gray">{{ $ride->counters->count() }} offers</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Driver</th>
                            <th class="num">Amount</th>
                            <th>Status</th>
                            <th>Expires</th>
                            <th>Responded</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ride->counters as $counter)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $counter->driver?->user?->displayName() ?? 'Deleted driver' }}</div>
                                    <div class="cell-sub mono">{{ $counter->driver?->plate_number }}</div>
                                </td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($counter->amount, $counter->currency) }}</td>
                                <td><span class="badge {{ $counter->status === 'accepted' ? 'is-green' : 'is-gray' }}">{{ $counter->status }}</span></td>
                                <td class="cell-sub">{{ $counter->expires_at?->format('M j, H:i') }}</td>
                                <td class="cell-sub">{{ $counter->responded_at?->format('M j, H:i') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Timeline</h2>
            <span class="badge is-gray">{{ $ride->events->count() }} events</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Type</th>
                        <th>Message</th>
                        <th>Actor</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($ride->events as $event)
                        <tr>
                            <td class="cell-sub">{{ $event->created_at?->format('M j, H:i:s') }}</td>
                            <td><span class="badge is-gray">{{ str_replace('_', ' ', $event->type) }}</span></td>
                            <td>{{ $event->message }}</td>
                            <td class="cell-sub">{{ $event->actor?->displayName() ?? 'System' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No events recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
