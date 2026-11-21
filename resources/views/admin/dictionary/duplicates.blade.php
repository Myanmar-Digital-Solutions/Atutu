@extends('admin.layouts.app')

@section('title', 'Dictionary duplicates')
@section('heading', 'Myanmar Dictionary')
@section('subheading', 'Entries that share the same word and Myanmar translation')

@section('content')
    @include('admin.dictionary.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Duplicate groups</span>
            <span class="stat-value">{{ number_format($stats['groups']) }}</span>
            <span class="stat-hint">same word + Myanmar</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Entries involved</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">across all groups</span>
        </div>
    </div>

    @forelse ($groups as $group)
        <section class="panel">
            <div class="panel-head">
                <div class="panel-heading">
                    <h2 class="panel-title">{{ $group->entries->first()->word }} · {{ $group->myanmar }}</h2>
                    <span class="badge is-amber">{{ number_format((int) $group->total) }} copies</span>
                </div>
                <span class="cell-sub">Keep one entry and delete the rest. Word matching ignores letter case.</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Word</th>
                            <th>Definition</th>
                            <th>Category</th>
                            <th>Featured</th>
                            <th>Added</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($group->entries as $entry)
                            <tr>
                                <td class="cell-main">{{ $entry->word }}</td>
                                <td class="cell-sub">{{ \Illuminate\Support\Str::limit($entry->definition, 80) }}</td>
                                <td class="cell-sub">{{ \App\Modules\Dictionary\Models\DictionaryEntry::CATEGORIES[$entry->category] ?? ucfirst($entry->category) }}</td>
                                <td>
                                    @if ($entry->is_featured)
                                        <span class="badge is-violet">Featured</span>
                                    @else
                                        <span class="badge is-gray">Standard</span>
                                    @endif
                                </td>
                                <td class="cell-sub">{{ $entry->created_at?->format('M j, Y') }}</td>
                                <td>
                                    <div class="row-actions">
                                        <a class="btn btn-sm btn-muted" href="{{ route('admin.dictionary.entries', ['edit' => $entry->id]) }}#entry-form">Edit</a>
                                        <form method="POST" action="{{ route('admin.dictionary.entries.destroy', $entry) }}" onsubmit="return confirm('Delete this dictionary entry?');">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @empty
        <section class="panel">
            <div class="panel-body">
                <p class="empty">No duplicate entries found. Every word + Myanmar pair is unique.</p>
            </div>
        </section>
    @endforelse
@endsection