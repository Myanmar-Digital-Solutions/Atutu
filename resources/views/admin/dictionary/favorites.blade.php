@extends('admin.layouts.app')

@section('title', 'Dictionary favourites')
@section('heading', 'Myanmar Dictionary')
@section('subheading', 'Saved words and the members who study them')

@section('content')
    @include('admin.dictionary.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Saves</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All member favourites</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Saved words</span>
            <span class="stat-value">{{ number_format($stats['saved_words']) }}</span>
            <span class="stat-hint">Distinct entries</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Members</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">with saved words</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Most saved</span>
            <span class="stat-value">{{ number_format($stats['most_saved']) }}</span>
            <span class="stat-hint">saves on one word</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.dictionary.favorites') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Word, Myanmar or pronunciation">
                <button class="btn" type="submit">Search</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.dictionary.favorites') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Word</th>
                        <th>Myanmar</th>
                        <th>Category</th>
                        <th class="num">Saves</th>
                        <th>Featured</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($entries as $entry)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $entry->word }}</div>
                                <div class="cell-sub">{{ $entry->pronunciation ?: '—' }}</div>
                            </td>
                            <td class="cell-main">{{ $entry->myanmar }}</td>
                            <td class="cell-sub">{{ \App\Modules\Dictionary\Models\DictionaryEntry::CATEGORIES[$entry->category] ?? ucfirst($entry->category) }}</td>
                            <td class="num">{{ number_format((int) $entry->favorites_count) }}</td>
                            <td>
                                @if ($entry->is_featured)
                                    <span class="badge is-violet">Featured</span>
                                @else
                                    <span class="badge is-gray">Standard</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No favourite words yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $entries])
        </div>
    </section>
@endsection
