@extends('suite.layouts.app')

@php
    /*
     * A report is a head, a window, and one card per group of figures. The cards are
     * drawn from the same table partial a list uses, so a report column and a list
     * column look the same and add up the same way.
     */
    $blocks = $blocks ?? [];
    $filters = $filters ?? [];
@endphp

@section('title', $pageTitle)

@section('chips')
    @foreach ($chips ?? [] as $chip)
        <span class="suite-chip {{ $chip['tone'] ?? '' }}">{{ $chip['label'] }}</span>
    @endforeach
@endsection

@section('lede')
    @if (! empty($lede))
        <p class="suite-lede">{{ $lede }}</p>
    @endif
@endsection

@section('content')
    @include('suite.partials.kpis', ['kpis' => $kpis ?? []])

    @if ($filters !== [] || ! empty($period))
        @include('suite.partials.filters', [
            'filters' => $filters,
            'search' => null,
            'period' => $period ?? null,
        ])
    @endif

    @if (! empty($note))
        <div class="suite-note {{ $note['tone'] ?? '' }}">{{ $note['text'] }}</div>
    @endif

    @foreach ($blocks as $block)
        <section class="su-card">
            <div class="su-card-head">
                <h2 class="su-card-title">
                    @if (! empty($block['icon']))
                        @include('suite.partials.icon', ['name' => $block['icon'], 'size' => 15])
                    @endif
                    {{ $block['title'] }}
                </h2>
                @if (! empty($block['sub']))
                    <span class="su-card-sub">{{ $block['sub'] }}</span>
                @endif
            </div>

            @php $padded = empty($block['lines']) && ! empty($block['facts']); @endphp

            <div class="su-card-body{{ $padded ? '' : ' flush' }}">
                @if (! empty($block['lines']))
                    <dl class="su-lines">
                        @foreach ($block['lines'] as $line)
                            <div>
                                <dt>{{ $line['label'] }}</dt>
                                <dd class="{{ ($line['strong'] ?? false) ? 'su-strong' : '' }} su-money">{{ $line['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @elseif ($padded)
                    @include('suite.partials.facts', ['facts' => $block['facts']])
                @else
                    @include('suite.partials.table', [
                        'columns' => $block['columns'] ?? [],
                        'rows' => $block['rows'] ?? [],
                        'totals' => $block['totals'] ?? null,
                        'empty' => $block['blank'] ?? 'Nothing to report for this window.',
                    ])
                @endif
            </div>
        </section>
    @endforeach

    @if (! empty($pager))
        @include('suite.partials.pager', ['pager' => $pager, 'summary' => $summary ?? null])
    @endif
@endsection
