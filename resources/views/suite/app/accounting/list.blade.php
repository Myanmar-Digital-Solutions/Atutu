@extends('suite.layouts.app')

@php
    /*
     * Every Books list is drawn from here: the head says what the page is for, the
     * strip says what the rows add up to, the tabs and filters say which rows are
     * being read, and the table is the work itself. Nothing on the page is typed in
     * by hand except the words that name a column.
     */
    $columns = $columns ?? [];
    $rows = $rows ?? [];
    $filters = $filters ?? [];
    $kpis = $kpis ?? [];
@endphp

@section('title', $pageTitle)

@section('chips')
    @foreach ($chips ?? [] as $chip)
        <span class="suite-chip {{ $chip['tone'] ?? '' }}">{{ $chip['label'] }}</span>
    @endforeach
@endsection

@section('tools')
    @if (! empty($search))
        <form method="GET" class="suite-search" role="search">
            @include('suite.partials.icon', ['name' => 'search', 'class' => 'suite-search-ico'])
            <input type="search" name="q" value="{{ $query }}" placeholder="{{ $search }}"
                   maxlength="80" aria-label="{{ $search }}">
            @foreach (request()->only(['status', 'kind', 'from', 'to', 'per_page']) as $key => $value)
                @if ($value !== null && $value !== '')
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endif
            @endforeach
        </form>
    @endif
@endsection

@section('lede')
    @if (! empty($lede))
        <p class="suite-lede">{{ $lede }}</p>
    @endif
@endsection

@section('tabs')
    @include('suite.partials.tabs', ['tabs' => $tabs ?? []])
@endsection

@section('content')
    @include('suite.partials.kpis', ['kpis' => $kpis])

    @if ($filters !== [] || ! empty($period))
        @include('suite.partials.filters', [
            'filters' => $filters,
            'search' => null,
            'period' => $period ?? null,
        ])
    @endif

    <section class="su-card">
        <div class="su-card-body flush">
            @include('suite.partials.table', [
                'columns' => $columns,
                'rows' => $rows,
                'totals' => $totals ?? null,
                'empty' => $blank ?? 'Nothing here yet.',
            ])
        </div>
    </section>

    @if (! empty($pager))
        @include('suite.partials.pager', ['pager' => $pager, 'summary' => $summary ?? null])
    @endif
@endsection
