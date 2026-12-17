@extends('suite.layouts.app')

@php
    use App\Modules\Suite\Support\SuiteApps;

    $query = trim((string) request('q'));
    $bill = $summary['billing'] ?? [];
    $paywalled = ($bill['paywall'] ?? false) && ! ($bill['licensed'] ?? false);

    $matches = function (array $tile) use ($query): bool {
        return $query === '' || stripos($tile['name'].' '.$tile['blurb'], $query) !== false;
    };

    $visible = collect($groups)
        ->map(fn (array $shelf): array => array_merge($shelf, ['apps' => array_values(array_filter($shelf['apps'], $matches))]))
        ->filter(fn (array $shelf): bool => $shelf['apps'] !== []);
@endphp

@section('title', 'Dashboard')

@section('content')
    <section class="stat-grid">
        @foreach ($kpis as $kpi)
            <a class="stat" href="{{ $kpi['route'] }}">
                <span class="stat-label">{{ $kpi['label'] }}</span>
                <span class="stat-value">{{ $kpi['value'] }}</span>
                <span class="stat-hint">
                    @include('suite.partials.icon', ['name' => $kpi['icon'], 'size' => 12])
                    {{ $kpi['hint'] }}
                </span>
                @if ($kpi['percent'] !== null)
                    <span class="stat-progress" role="presentation"><i style="width: {{ $kpi['percent'] }}%"></i></span>
                @endif
            </a>
        @endforeach
    </section>

    {{-- The bill stays visible while the apps are shut: it is the thing that opens them. --}}
    @if ($paywalled)
        <div class="panel">
            <div class="panel-head">
                <h2 class="panel-title">The suite needs a paid plan</h2>
                <a class="panel-link" href="{{ route('suite.plans') }}">Plans and billing</a>
            </div>
            <div class="panel-body">
                <p class="cell-sub">
                    {{ $summary['workspace']['name'] ?? 'This workspace' }} is not paying for the
                    suite, so every app on the shelf below is closed. A plan says which apps it sells; subscribing debits
                    one period from your wallet and opens them with the records already written inside.
                </p>
            </div>
        </div>
    @endif

    @if ($recent !== [])
        <section class="suite-shelf">
            <div class="suite-shelf-head">
                <h2>Your apps</h2>
                <span>{{ count($recent) }} starred · star any tile to keep it here</span>
            </div>
            <div class="suite-strip">
                @foreach ($recent as $tile)
                    @include('suite.partials.tile', ['tile' => $tile])
                @endforeach
            </div>
        </section>
    @endif

    @forelse ($visible as $shelf)
        <section class="suite-shelf">
            <div class="suite-shelf-head">
                <h2>{{ $shelf['name'] }}</h2>
                <span>{{ count($shelf['apps']) }} of {{ $shelf['total'] }} apps live</span>
            </div>
            <div class="suite-grid">
                @foreach ($shelf['apps'] as $tile)
                    @include('suite.partials.tile', ['tile' => $tile])
                @endforeach
            </div>
        </section>
    @empty
        <div class="empty">
            Nothing on the shelf matches “{{ $query }}”. The suite runs
            {{ count(SuiteApps::CATALOG) }} apps, so try a shorter word.
        </div>
    @endforelse
@endsection
