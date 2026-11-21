<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $invoice['document']['label'] }} {{ $invoice['code'] }} · {{ config('app.name') }}</title>
    <meta property="og:type" content="article">
    <meta property="og:title" content="{{ $invoice['document']['label'] }} {{ $invoice['code'] }} · {{ config('app.name') }} Taxi">
    <meta property="og:description" content="{{ $invoice['pickup']['address'] }} → {{ $invoice['dropoff']['address'] }} · {{ \App\Modules\Wallet\Support\Money::format((int) $invoice['totals']['total'], $invoice['currency']) }}">
    @php
        $status = $invoice['status'] === 'cancelled' ? 'Cancelled' : 'Paid';
        $trip = $invoice['trip'];
        $distance = (float) ($trip['actual_distance_km'] ?? $trip['distance_km'] ?? 0);
        $duration = (int) ($trip['actual_duration_minutes'] ?? $trip['duration_minutes'] ?? 0);
        $issued = $invoice['trip']['completed_at'] ?? $invoice['trip']['cancelled_at'] ?? $invoice['trip']['requested_at'];
        $earnings = $invoice['earnings'] ?? null;
        $payment = $invoice['payment_method'] === 'wallet' ? 'Atutu Wallet' : ucfirst((string) $invoice['payment_method']);
    @endphp
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 32px 16px;
            background: #f3f4f6;
            color: #111827;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            line-height: 1.5;
        }
        .sheet {
            max-width: 720px;
            margin: 0 auto 24px;
            background: #fff;
            border-radius: 14px;
            padding: 40px;
            box-shadow: 0 10px 30px rgba(17, 24, 39, .08);
        }
        .top { display: flex; justify-content: space-between; gap: 24px; flex-wrap: wrap; }
        .brand { font-size: 22px; font-weight: 700; letter-spacing: -.02em; }
        .brand small { display: block; font-size: 12px; font-weight: 500; color: #6b7280; letter-spacing: .08em; text-transform: uppercase; }
        .number { font-size: 15px; font-weight: 600; text-align: right; }
        .number span { display: block; color: #6b7280; font-size: 12px; font-weight: 500; text-transform: uppercase; letter-spacing: .08em; }
        .status { display: inline-block; margin-top: 8px; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; background: #dcfce7; color: #166534; }
        .status.cancelled { background: #fee2e2; color: #991b1b; }
        .meta { margin-top: 28px; display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; }
        .meta h2 { margin: 0 0 4px; font-size: 11px; text-transform: uppercase; letter-spacing: .08em; color: #6b7280; }
        .meta p { margin: 0; font-size: 14px; }
        h1 { margin: 28px 0 4px; font-size: 20px; }
        .description { margin: 0 0 20px; color: #4b5563; font-size: 14px; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th { text-align: left; padding: 10px 8px; border-bottom: 2px solid #e5e7eb; font-size: 11px; text-transform: uppercase; letter-spacing: .08em; color: #6b7280; }
        td.amount, th.amount { text-align: right; white-space: nowrap; }
        td { padding: 10px 8px; border-bottom: 1px solid #f3f4f6; }
        .totals { margin-top: 16px; margin-left: auto; width: 100%; max-width: 280px; font-size: 14px; }
        .totals div { display: flex; justify-content: space-between; padding: 4px 8px; }
        .totals .grand { margin-top: 6px; padding-top: 10px; border-top: 2px solid #e5e7eb; font-weight: 700; font-size: 16px; }
        .earnings { margin-top: 24px; border: 1px solid #e5e7eb; border-radius: 12px; padding: 16px; background: #f9fafb; }
        .earnings h3 { margin: 0 0 10px; font-size: 13px; text-transform: uppercase; letter-spacing: .08em; color: #6b7280; }
        .earnings div { display: flex; justify-content: space-between; padding: 3px 0; font-size: 14px; }
        .earnings .net { margin-top: 6px; padding-top: 8px; border-top: 1px solid #e5e7eb; font-weight: 700; }
        .foot { margin-top: 32px; color: #6b7280; font-size: 12px; }
        .actions { max-width: 720px; margin: 0 auto; display: flex; gap: 12px; justify-content: flex-end; }
        .btn { display: inline-block; padding: 10px 18px; border-radius: 10px; background: #111827; color: #fff; text-decoration: none; font-size: 14px; font-weight: 600; border: 0; cursor: pointer; }
        .btn.secondary { background: #fff; color: #111827; border: 1px solid #d1d5db; }
        @media print {
            body { background: #fff; padding: 0; }
            .sheet { box-shadow: none; border-radius: 0; padding: 24px; }
            .actions { display: none; }
        }
        @media (max-width: 540px) {
            body { padding: 16px 10px; }
            .sheet { padding: 22px; }
        }
    </style>
</head>
<body>
<main class="sheet">
    <div class="top">
        <div class="brand">
            {{ config('app.name') }}
            <small>Taxi · {{ $invoice['document']['label'] }}</small>
        </div>
        <div class="number">
            <span>{{ $invoice['document']['label'] }}</span>
            {{ $invoice['code'] }}
            <div><span class="status{{ $invoice['status'] === 'cancelled' ? ' cancelled' : '' }}">{{ $status }}</span></div>
        </div>
    </div>

    <div class="meta">
        <div>
            <h2>Passenger</h2>
            <p>{{ $invoice['rider']['name'] ?? 'Atutu passenger' }}</p>
        </div>
        <div>
            <h2>Driver</h2>
            @if ($invoice['driver'])
                <p>
                    {{ $invoice['driver']['name'] ?? 'Atutu driver' }}<br>
                    {{ $invoice['driver']['vehicle'] }}
                    @if ($invoice['driver']['plate_number'])
                        · {{ $invoice['driver']['plate_number'] }}
                    @endif
                </p>
            @else
                <p>No driver assigned</p>
            @endif
        </div>
        <div>
            <h2>Trip</h2>
            <p>
                {{ $invoice['vehicle_type']['name'] ?? 'Taxi' }}<br>
                {{ number_format($distance, 1) }} km · {{ $duration }} min
            </p>
        </div>
        <div>
            <h2>Payment</h2>
            <p>
                {{ $payment }}<br>
                {{ \Illuminate\Support\Carbon::parse($issued)->format('M j, Y H:i') }}
            </p>
        </div>
    </div>

    <h1>{{ $invoice['pickup']['address'] }} → {{ $invoice['dropoff']['address'] }}</h1>
    <p class="description">
        {{ $invoice['document']['label'] }} for ride {{ $invoice['code'] }}
        @if (! empty($invoice['payment_reference']))
            · Reference {{ $invoice['payment_reference'] }}
        @endif
    </p>

    @if (! empty($invoice['stops']))
        <p class="description">
            Stops: {{ collect($invoice['stops'])->pluck('address')->filter()->implode(' · ') }}
        </p>
    @endif

    <table>
        <thead>
            <tr>
                <th>Line item</th>
                <th class="amount">Amount ({{ \App\Modules\Wallet\Support\Money::label($invoice['currency']) }})</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($invoice['line_items'] as $item)
                <tr>
                    <td>{{ $item['label'] }}</td>
                    <td class="amount">{{ number_format((int) $item['amount']) }}</td>
                </tr>
            @endforeach
            @if ((int) $invoice['totals']['discount'] > 0)
                <tr>
                    <td>Discount{{ $invoice['totals']['promotion_code'] ? ' ('.$invoice['totals']['promotion_code'].')' : '' }}</td>
                    <td class="amount">-{{ number_format((int) $invoice['totals']['discount']) }}</td>
                </tr>
            @endif
            @if ((int) $invoice['totals']['tip'] > 0)
                <tr>
                    <td>Tip</td>
                    <td class="amount">{{ number_format((int) $invoice['totals']['tip']) }}</td>
                </tr>
            @endif
        </tbody>
    </table>

    <div class="totals">
        <div><span>Subtotal</span><span>{{ \App\Modules\Wallet\Support\Money::format((int) $invoice['totals']['subtotal'], $invoice['currency']) }}</span></div>
        @if ((int) $invoice['totals']['discount'] > 0)
            <div><span>Discount</span><span>-{{ \App\Modules\Wallet\Support\Money::format((int) $invoice['totals']['discount'], $invoice['currency']) }}</span></div>
        @endif
        <div class="grand"><span>Total</span><span>{{ \App\Modules\Wallet\Support\Money::format((int) $invoice['totals']['total'], $invoice['currency']) }}</span></div>
    </div>

    @if ($earnings !== null)
        <div class="earnings">
            <h3>Your earnings</h3>
            <div><span>Fare</span><span>{{ \App\Modules\Wallet\Support\Money::format((int) $earnings['fare'], $invoice['currency']) }}</span></div>
            @if ((int) $earnings['tip'] > 0)
                <div><span>Tip</span><span>{{ \App\Modules\Wallet\Support\Money::format((int) $earnings['tip'], $invoice['currency']) }}</span></div>
            @endif
            <div><span>Platform commission</span><span>-{{ \App\Modules\Wallet\Support\Money::format((int) $earnings['commission'], $invoice['currency']) }}</span></div>
            <div class="net"><span>Net earnings</span><span>{{ \App\Modules\Wallet\Support\Money::format((int) $earnings['net'], $invoice['currency']) }}</span></div>
        </div>
    @endif

    <p class="foot">
        Shared by the {{ $invoice['shared_by'] === 'driver' ? 'driver' : 'rider' }} on {{ \Illuminate\Support\Carbon::parse($invoice['issued_at'])->format('M j, Y H:i') }}.
        @if (! empty($invoice['expires_at']))
            This link expires {{ \Illuminate\Support\Carbon::parse($invoice['expires_at'])->format('M j, Y H:i') }}.
        @endif
        Generated by {{ config('app.name') }} · Ride {{ $invoice['code'] }}.
    </p>
</main>

<div class="actions">
    <button class="btn secondary" type="button" onclick="window.print()">Print</button>
    <a class="btn" href="{{ url('/api/taxi/invoices/'.$token.'/pdf?download=1') }}">Download PDF</a>
</div>
</body>
</html>
