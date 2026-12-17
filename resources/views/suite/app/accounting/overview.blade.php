@extends('suite.layouts.app')

@php
    /*
     * The Books front page: the four figures a merchant opens the app for, the cash
     * line for the year, what is owed in each direction, and the two lists that need
     * acting on today. Every number here comes from the same reads the rest of the
     * app uses, so the front page cannot disagree with the page it links to.
     */
    $cashMax = max(1, ...array_map(
        static fn (array $row): int => max((int) $row['in'], (int) $row['out']),
        $cash['series'] ?: [['in' => 1, 'out' => 0]],
    ));
@endphp

@section('title', 'Dashboard')

@section('chips')
    <span class="suite-chip">{{ $dashboard['as_of'] ? date('j M Y', strtotime($dashboard['as_of'])) : '' }}</span>
    <span class="suite-chip">{{ $currency }}</span>
@endsection

@section('lede')
    <p class="suite-lede">
        What the books hold as at today, and the trading the ledger can already prove.
        The window is the last twelve months for cash and this month for trading.
    </p>
@endsection

@section('content')
    @include('suite.partials.kpis', ['kpis' => $kpis])

    @if (! empty($note))
        <div class="suite-note {{ $note['tone'] ?? '' }}">{{ $note['text'] }}</div>
    @endif

    <section class="su-card">
        <div class="su-card-head">
            <h2 class="su-card-title">
                @include('suite.partials.icon', ['name' => 'chart-line', 'size' => 15])
                Cash held, month by month
            </h2>
            <span class="su-card-sub">
                {{ $money($cash['opening']) }} opening · {{ $money($cash['closing']) }} now
            </span>
        </div>
        <div class="su-card-body">
            <div class="su-chart" role="img" aria-label="Money in and money out each month, with the balance held">
                @foreach ($cash['series'] as $row)
                    <div class="su-chart-col">
                        <span class="su-chart-bars">
                            <i class="su-chart-in" style="height: {{ round($row['in'] / $cashMax * 100) }}%"
                               title="{{ $row['label'] }} in {{ $money($row['in']) }}"></i>
                            <i class="su-chart-out" style="height: {{ round($row['out'] / $cashMax * 100) }}%"
                               title="{{ $row['label'] }} out {{ $money($row['out']) }}"></i>
                        </span>
                        <span class="su-chart-key">{{ $row['label'] }}</span>
                        <span class="su-chart-value">{{ $row['cash_label'] }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    <div class="su-split">
        <div>
            <section class="su-card">
                <div class="su-card-head">
                    <h2 class="su-card-title">
                        @include('suite.partials.icon', ['name' => 'trending', 'size' => 15])
                        Trading, month by month
                    </h2>
                    <a class="su-card-sub" href="{{ $links['profit-and-loss'] }}">Profit &amp; Loss</a>
                </div>
                <div class="su-card-body flush">
                    @include('suite.partials.table', [
                        'columns' => [
                            ['label' => 'Month'],
                            ['label' => 'Income', 'class' => 'num'],
                            ['label' => 'Expenses', 'class' => 'num'],
                            ['label' => 'Net', 'class' => 'num'],
                        ],
                        'rows' => $trend,
                        'empty' => 'No trading posted yet.',
                    ])
                </div>
            </section>

            <section class="su-card">
                <div class="su-card-head">
                    <h2 class="su-card-title">
                        @include('suite.partials.icon', ['name' => 'sell', 'size' => 15])
                        Invoices still open
                    </h2>
                    <a class="su-card-sub" href="{{ $links['invoices'] }}">All invoices</a>
                </div>
                <div class="su-card-body flush">
                    @include('suite.partials.table', [
                        'columns' => $open_docs['columns'],
                        'rows' => $open_docs['rows'],
                        'empty' => 'Nothing is owed to you this month.',
                    ])
                </div>
            </section>

            @if ($low_stock['rows'] !== [])
                <section class="su-card">
                    <div class="su-card-head">
                        <h2 class="su-card-title">
                            @include('suite.partials.icon', ['name' => 'database', 'size' => 15])
                            Stock to reorder
                        </h2>
                        <a class="su-card-sub" href="{{ $links['stock'] }}">Stock</a>
                    </div>
                    <div class="su-card-body flush">
                        @include('suite.partials.table', [
                            'columns' => $low_stock['columns'],
                            'rows' => $low_stock['rows'],
                            'empty' => 'Nothing is under its reorder point.',
                        ])
                    </div>
                </section>
            @endif
        </div>

        <div>
            <section class="su-card">
                <div class="su-card-head">
                    <h2 class="su-card-title">Owed both ways</h2>
                </div>
                <div class="su-card-body flush">
                    <dl class="su-lines">
                        @foreach ($side_figures as $line)
                            <div>
                                <dt>{{ $line['label'] }}</dt>
                                <dd class="su-money {{ ($line['strong'] ?? false) ? 'su-strong' : '' }}">{{ $line['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            </section>

            <section class="su-card">
                <div class="su-card-head">
                    <h2 class="su-card-title">Where to go next</h2>
                </div>
                <div class="su-card-body">
                    <div class="su-links">
                        @foreach ($links['next'] as $link)
                            <a href="{{ $link['url'] }}">
                                @include('suite.partials.icon', ['name' => $link['icon'], 'size' => 13])
                                {{ $link['label'] }}
                            </a>
                        @endforeach
                    </div>
                </div>
            </section>
        </div>
    </div>
@endsection
