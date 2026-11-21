@extends('admin.layouts.app')

@section('title', 'Invoice INV-'.$ride->code)
@section('heading', 'Taxi')
@section('subheading', 'Invoice INV-'.$ride->code.' · Completed '.$ride->completed_at?->format('M j, Y H:i'))

@section('content')
    @include('admin.taxi.partials.tabs')

    <div class="panel-head no-print" style="margin-bottom:14px;">
        <a class="btn btn-sm" href="{{ route('admin.taxi.invoices.index') }}">Back to invoices</a>
        <div style="display:flex;gap:8px;">
            <a class="btn btn-sm" href="{{ route('admin.taxi.rides.show', $ride) }}">Ride detail</a>
            <button class="btn btn-sm btn-primary" type="button" onclick="window.print()">Print</button>
        </div>
    </div>

    <section class="panel invoice-sheet">
        <div class="panel-head" style="align-items:flex-start;">
            <div>
                <h2 class="panel-title">{{ config('app.name') }} · Taxi invoice</h2>
                <p class="cell-sub" style="margin:6px 0 0;">INV-{{ $ride->code }} · {{ $ride->completed_at?->format('M j, Y H:i') }}</p>
            </div>
            <span class="badge is-green">Paid</span>
        </div>

        <div class="panel-body">
            <div class="invoice-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin-bottom:22px;">
                <div>
                    <div class="cell-sub">Billed to</div>
                    <div class="cell-main">{{ $ride->rider?->displayName() ?? 'Deleted rider' }}</div>
                    <div class="cell-sub mono">{{ $ride->rider?->phone }}</div>
                    @if ($ride->rider?->email)
                        <div class="cell-sub">{{ $ride->rider->email }}</div>
                    @endif
                </div>
                <div>
                    <div class="cell-sub">Driver</div>
                    @if ($ride->driver)
                        <div class="cell-main">{{ $ride->driver->user?->displayName() ?? 'Deleted driver' }}</div>
                        <div class="cell-sub">{{ $ride->driver->vehicle_make }} {{ $ride->driver->vehicle_model }} · {{ $ride->driver->plate_number }}</div>
                        <div class="cell-sub">{{ $ride->driver->vehicleType?->name }}</div>
                    @else
                        <div class="cell-sub">No driver assigned</div>
                    @endif
                </div>
                <div>
                    <div class="cell-sub">Trip</div>
                    <div class="cell-main">{{ $ride->vehicleType?->name ?? 'Taxi' }}</div>
                    <div class="cell-sub">{{ number_format((float) $ride->distance_km, 1) }} km · {{ $ride->duration_minutes }} min</div>
                    <div class="cell-sub">{{ ucfirst(str_replace('_', ' ', $ride->fareMode())) }} fare · {{ ucfirst($ride->payment_method) }}</div>
                </div>
                <div>
                    <div class="cell-sub">Route</div>
                    <div class="cell-main">{{ $ride->pickup_address }}</div>
                    <div class="cell-sub">→ {{ $ride->dropoff_address }}</div>
                    @if ($ride->fixedRoute)
                        <div class="cell-sub">Fixed route: {{ $ride->fixedRoute->name }}</div>
                    @endif
                </div>
            </div>

            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Line item</th>
                            <th class="num">Amount ({{ \App\Modules\Wallet\Support\Money::label($ride->currency) }})</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ([
                            'Base fare' => (int) $ride->base_fare,
                            'Distance fare' => (int) $ride->distance_fare,
                            'Time fare' => (int) $ride->time_fare,
                            'Waiting fare' => (int) $ride->waiting_fare,
                            'Night surcharge' => (int) $ride->night_surcharge,
                            'Peak surcharge' => (int) $ride->peak_surcharge,
                            'Weather surcharge' => (int) $ride->weather_surcharge,
                            'Luggage fee' => (int) $ride->luggage_fee,
                            'Toll fee' => (int) $ride->toll_fee,
                            'Parking fee' => (int) $ride->parking_fee,
                            'Tip' => (int) $ride->tip_amount,
                        ] as $label => $amount)
                            @continue($amount === 0)
                            <tr>
                                <td>{{ $label }}</td>
                                <td class="num">{{ number_format($amount) }}</td>
                            </tr>
                        @endforeach
                        <tr>
                            <th>Total charged</th>
                            <th class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $ride->final_fare, $ride->currency) }}</th>
                        </tr>
                        <tr>
                            <td class="cell-sub">Platform commission</td>
                            <td class="num cell-sub">{{ number_format($ride->platform_fee) }}</td>
                        </tr>
                        <tr>
                            <td class="cell-sub">Driver earnings</td>
                            <td class="num cell-sub">{{ number_format($ride->driver_earnings) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p class="cell-sub" style="margin-top:18px;">
                Generated {{ now()->format('M j, Y H:i') }} · Ride {{ $ride->code }} · {{ config('app.name') }}
            </p>
        </div>
    </section>
@endsection
