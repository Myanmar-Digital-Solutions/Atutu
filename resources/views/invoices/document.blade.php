<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $document->number }} · {{ $document->serviceLabel }}</title>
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
        .status { display: inline-block; margin-top: 8px; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; background: #e5e7eb; }
        .status-paid { background: #dcfce7; color: #166534; }
        .status-refunded, .status-cancelled, .status-void, .status-failed, .status-expired { background: #fee2e2; color: #991b1b; }
        .status-pending, .status-processing, .status-partially_paid { background: #fef3c7; color: #92400e; }
        .meta { margin-top: 28px; display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; }
        .meta h2 { margin: 0 0 4px; font-size: 11px; text-transform: uppercase; letter-spacing: .08em; color: #6b7280; }
        .meta p { margin: 0; font-size: 14px; }
        h1 { margin: 28px 0 4px; font-size: 20px; }
        .description { margin: 0 0 20px; color: #4b5563; font-size: 14px; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th { text-align: left; padding: 10px 8px; border-bottom: 2px solid #e5e7eb; font-size: 11px; text-transform: uppercase; letter-spacing: .08em; color: #6b7280; }
        th.amount, td.amount { text-align: right; white-space: nowrap; }
        td { padding: 10px 8px; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
        td .muted { display: block; color: #6b7280; font-size: 12px; }
        .totals { margin-top: 16px; margin-left: auto; width: 100%; max-width: 280px; font-size: 14px; }
        .totals div { display: flex; justify-content: space-between; padding: 4px 8px; }
        .totals .grand { margin-top: 6px; padding-top: 10px; border-top: 2px solid #e5e7eb; font-weight: 700; font-size: 16px; }
        .foot { margin-top: 32px; color: #6b7280; font-size: 12px; }
        .actions { max-width: 720px; margin: 0 auto; display: flex; gap: 12px; justify-content: flex-end; }
        .btn { display: inline-block; padding: 10px 18px; border-radius: 10px; background: #111827; color: #fff; text-decoration: none; font-size: 14px; font-weight: 600; border: 0; cursor: pointer; }
        .btn.secondary { background: #fff; color: #111827; border: 1px solid #d1d5db; }
        @media print {
            body { background: #fff; padding: 0; }
            .sheet { box-shadow: none; border-radius: 0; padding: 24px; }
            .actions { display: none; }
        }
    </style>
</head>
<body>
<main class="sheet">
    <div class="top">
        <div class="brand">
            {{ config('app.name') }}
            <small>{{ $document->serviceLabel }}</small>
        </div>
        <div class="number">
            <span>{{ $document->status === 'paid' ? 'Receipt' : 'Invoice' }}</span>
            {{ $document->number }}
            <div><span class="status status-{{ $document->status }}">{{ $document->statusLabel() }}</span></div>
        </div>
    </div>

    <div class="meta">
        <div>
            <h2>Billed to</h2>
            <p>
                {{ $document->billedTo['name'] ?? '—' }}
                @if (! empty($document->billedTo['email']))
                    <br>{{ $document->billedTo['email'] }}
                @endif
            </p>
        </div>
        @if (! empty($document->counterparty['name']))
            <div>
                <h2>Provider</h2>
                <p>{{ $document->counterparty['name'] }}</p>
            </div>
        @endif
        <div>
            <h2>Issued</h2>
            <p>{{ $document->issuedAt !== null ? \Carbon\CarbonImmutable::parse($document->issuedAt)->format('Y-m-d H:i') : '—' }}</p>
        </div>
        @if ($document->paidAt !== null)
            <div>
                <h2>Paid</h2>
                <p>{{ \Carbon\CarbonImmutable::parse($document->paidAt)->format('Y-m-d H:i') }}</p>
            </div>
        @endif
    </div>

    <h1>{{ $document->title }}</h1>
    @if ($document->description)
        <p class="description">{{ $document->description }}</p>
    @endif

    <table>
        <thead>
        <tr>
            <th>Item</th>
            <th class="amount">Qty</th>
            <th class="amount">Amount</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($document->items as $item)
            <tr>
                <td>
                    {{ $item['label'] }}
                    @if (! empty($item['description']))
                        <span class="muted">{{ $item['description'] }}</span>
                    @endif
                </td>
                <td class="amount">{{ $item['quantity'] ?? 1 }}</td>
                <td class="amount">{{ $document->formatMoney((int) $item['amount']) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <div class="totals">
        <div><span>Subtotal</span><span>{{ $document->formatMoney($document->subtotal) }}</span></div>
        @if ($document->discount > 0)
            <div><span>Discount</span><span>-{{ $document->formatMoney($document->discount) }}</span></div>
        @endif
        @if ($document->fee > 0)
            <div><span>Fees</span><span>{{ $document->formatMoney($document->fee) }}</span></div>
        @endif
        <div class="grand"><span>Total</span><span>{{ $document->formattedTotal() }}</span></div>
    </div>

    <p class="foot">
        Generated by {{ config('app.name') }} on {{ now()->format('Y-m-d H:i') }}.
        Keep this page for your records.
    </p>
</main>

<div class="actions">
    <button class="btn secondary" type="button" onclick="window.print()">Print</button>
    <a class="btn" href="{{ url('/api/v1/invoices/'.$document->service.'/'.$document->id.'/pdf?download=1') }}">Download PDF</a>
</div>
</body>
</html>
