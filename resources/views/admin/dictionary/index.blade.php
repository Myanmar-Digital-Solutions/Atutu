@extends('admin.layouts.app')

@section('title', 'Myanmar Dictionary')
@section('heading', 'Myanmar Dictionary')
@section('subheading', 'English–Myanmar entries, favourites and quiz source data')

@section('content')
    @include('admin.dictionary.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Entries</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">{{ number_format($stats['added_today']) }} added today</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Word of the day candidates</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Favourites</span>
            <span class="stat-value">{{ number_format($stats['favorites']) }}</span>
            <span class="stat-hint">Saved words across members</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Categories</span>
            <span class="stat-value">{{ number_format($stats['categories']) }}</span>
            <span class="stat-hint">Quiz filters</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Curated</span>
            <span class="stat-value">{{ number_format($stats['curated']) }}</span>
            <span class="stat-hint">Hand-written entries</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Illustrated</span>
            <span class="stat-value">{{ number_format($stats['images']) }}</span>
            <span class="stat-hint">Words with images</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Entries by source</h2>
            <a class="btn btn-sm" href="{{ route('admin.dictionary.entries') }}">Manage entries</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Source</th>
                        <th class="num">Entries</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($sourceCounts as $source => $total)
                        <tr>
                            <td class="cell-main">{{ match ($source) { 'engmyan' => 'EngMyanDictionary', 'ornagai' => 'Ornagai', 'atutu' => 'Atutu curated', default => ucfirst((string) $source) } }}</td>
                            <td class="num">{{ number_format($total) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="2" class="empty">No entries yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">New entries per day</h2>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.dictionary.entries') }}">Manage entries</a>
                <a class="btn btn-sm" href="{{ route('admin.dictionary.favorites') }}">Favourites</a>
            </div>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'New entries'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Entries by category</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th class="num">Entries</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($categoryItems as $item)
                            <tr>
                                <td class="cell-main">{{ $item['label'] }}</td>
                                <td class="num">{{ number_format($item['total']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Most saved words</h2>
                <a class="btn btn-sm" href="{{ route('admin.dictionary.favorites') }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Word</th>
                            <th>Category</th>
                            <th class="num">Saves</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($topFavorites as $entry)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $entry->word }}</div>
                                    <div class="cell-sub">{{ $entry->myanmar }}</div>
                                </td>
                                <td class="cell-sub">{{ \App\Modules\Dictionary\Models\DictionaryEntry::CATEGORIES[$entry->category] ?? ucfirst($entry->category) }}</td>
                                <td class="num">{{ number_format((int) $entry->favorites_count) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No favourites yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recently added</h2>
            <a class="btn btn-sm" href="{{ route('admin.dictionary.entries', ['sort' => 'newest']) }}">View all</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Word</th>
                        <th>Myanmar</th>
                        <th>Category</th>
                        <th>Featured</th>
                        <th>Added</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentEntries as $entry)
                        <tr>
                            <td class="cell-main">{{ $entry->word }}</td>
                            <td class="cell-main">{{ $entry->myanmar }}</td>
                            <td class="cell-sub">{{ \App\Modules\Dictionary\Models\DictionaryEntry::CATEGORIES[$entry->category] ?? ucfirst($entry->category) }}</td>
                            <td>
                                @if ($entry->is_featured)
                                    <span class="badge is-violet">Featured</span>
                                @else
                                    <span class="badge is-gray">Standard</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $entry->created_at?->format('M j, Y') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No entries yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
