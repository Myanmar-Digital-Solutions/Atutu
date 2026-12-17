@extends('admin.layouts.app')

@section('title', 'Dictionary entries')
@section('heading', 'Myanmar Dictionary')
@section('subheading', 'Create, import and curate English–Myanmar entries')

@section('content')
    @include('admin.dictionary.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Entries</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Word of the day pool</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Favourites</span>
            <span class="stat-value">{{ number_format($stats['favorites']) }}</span>
            <span class="stat-hint">Saved words</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Categories in use</span>
            <span class="stat-value">{{ number_format($stats['categories']) }}</span>
            <span class="stat-hint">of {{ number_format(count(\App\Modules\Dictionary\Models\DictionaryEntry::CATEGORIES)) }}</span>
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
            <div class="panel-heading">
                <h2 class="panel-title">Import &amp; export</h2>
                <span class="badge is-gray">CSV</span>
            </div>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.dictionary.entries.export', request()->only('q', 'category', 'featured', 'source', 'quality', 'sort')) }}">Export CSV</a>
        </div>
        <form method="POST" action="{{ route('admin.dictionary.entries.import') }}" enctype="multipart/form-data">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="dictionary-file">CSV file</label>
                        <input class="input" id="dictionary-file" type="file" name="file" accept=".csv,text/csv" required>
                        <p class="cell-sub">Up to 5,000 rows. Required columns: Word, Myanmar, Definition. Optional: Pronunciation, Part of speech, Example, Example Myanmar, Category, Synonyms, Featured. Rows are matched by word + Myanmar and updated.</p>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">Import entries</button>
            </div>
        </form>
    </section>

    <section class="panel" id="entry-form">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">{{ $editing ? 'Edit dictionary entry' : 'Add a dictionary entry' }}</h2>
                @if ($editing)
                    <span class="badge {{ $editing->is_curated ? 'is-violet' : 'is-gray' }}">{{ $editing->is_curated ? 'Curated' : ucfirst($editing->source ?? 'atutu') }}</span>
                    @if ($editing->source_ref)
                        <span class="cell-sub">{{ $editing->source_ref }}</span>
                    @endif
                @endif
            </div>
            @if ($editing)
                <a class="btn btn-sm btn-muted" href="{{ route('admin.dictionary.entries') }}">New entry</a>
            @endif
        </div>
        <form method="POST" action="{{ $editing ? route('admin.dictionary.entries.update', $editing) : route('admin.dictionary.entries.store') }}">
            @csrf
            @if ($editing)
                @method('PATCH')
            @endif
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Word</label>
                        <input class="input" name="word" value="{{ old('word', $editing?->word) }}" maxlength="120" required>
                    </div>
                    <div class="field">
                        <label>Myanmar</label>
                        <input class="input" name="myanmar" value="{{ old('myanmar', $editing?->myanmar) }}" maxlength="255" required>
                    </div>
                    <div class="field">
                        <label>Pronunciation</label>
                        <input class="input" name="pronunciation" value="{{ old('pronunciation', $editing?->pronunciation) }}" maxlength="160">
                    </div>
                    <div class="field">
                        <label>Part of speech</label>
                        <input class="input" name="part_of_speech" value="{{ old('part_of_speech', $editing?->part_of_speech) }}" maxlength="40" placeholder="noun, verb…">
                    </div>
                    <div class="field">
                        <label>Category</label>
                        <select class="select" name="category" required>
                            @foreach (\App\Modules\Dictionary\Models\DictionaryEntry::CATEGORIES as $key => $label)
                                <option value="{{ $key }}" @selected(old('category', $editing?->category ?? 'everyday') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Featured</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_featured" value="0">
                            <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $editing?->is_featured ?? false))>
                            Show in the word-of-the-day pool
                        </label>
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Definition</label>
                        <textarea class="input" name="definition" rows="5" maxlength="20000" required>{{ old('definition', $editing?->definition) }}</textarea>
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Rich definition HTML</label>
                        <textarea class="input" name="definition_html" rows="4" maxlength="20000" placeholder="&lt;p&gt;&lt;b&gt;word&lt;/b&gt; &lt;i&gt;noun&lt;/i&gt;&lt;/p&gt;&lt;p&gt;Meaning…&lt;/p&gt;">{{ old('definition_html', $editing?->definition_html) }}</textarea>
                        <p class="cell-sub">Optional. Allowed tags on the member app: b, strong, i, em, u, sup, sub, br, p, hr. Filled automatically by the importer.</p>
                    </div>
                    <div class="field">
                        <label>Example (English)</label>
                        <textarea class="input" name="example" rows="2" maxlength="1000">{{ old('example', $editing?->example) }}</textarea>
                    </div>
                    <div class="field">
                        <label>Example (Myanmar)</label>
                        <textarea class="input" name="example_myanmar" rows="2" maxlength="1000">{{ old('example_myanmar', $editing?->example_myanmar) }}</textarea>
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Synonyms</label>
                        <input class="input" name="synonyms" value="{{ old('synonyms', $editing ? implode(', ', $editing->synonyms ?? []) : '') }}" maxlength="1000" placeholder="Separate synonyms with commas">
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Search keywords</label>
                        <input class="input" name="keywords" value="{{ old('keywords', $editing ? implode(', ', $editing->keywords ?? []) : '') }}" maxlength="1000" placeholder="Extra English terms that should find this word">
                    </div>
                    <div class="field">
                        <label>Frequency</label>
                        <input class="input" type="number" name="frequency" min="0" max="1000000" value="{{ old('frequency', $editing?->frequency ?? 0) }}">
                        <p class="cell-sub">Importance rank (0 = unranked).</p>
                    </div>
                    @if ($editing?->image_path)
                        <div class="field" style="grid-column:1/-1;">
                            <label>Illustration</label>
                            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                                @if ($imageUrl)
                                    <img src="{{ $imageUrl }}" alt="Illustration for {{ $editing->word }}" style="max-height:96px;max-width:160px;border-radius:8px;">
                                @endif
                                <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                                    <input type="checkbox" name="remove_image" value="1">
                                    Remove this illustration
                                </label>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">{{ $editing ? 'Save entry' : 'Create entry' }}</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.dictionary.entries') }}">
                <input class="input" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Word, Myanmar or pronunciation">
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="all" @selected($filters['category'] === 'all')>All categories</option>
                    @foreach (\App\Modules\Dictionary\Models\DictionaryEntry::CATEGORIES as $key => $label)
                        <option value="{{ $key }}" @selected($filters['category'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <select class="select" name="featured" onchange="this.form.submit()">
                    <option value="all" @selected($filters['featured'] === 'all')>All entries</option>
                    <option value="featured" @selected($filters['featured'] === 'featured')>Featured</option>
                    <option value="standard" @selected($filters['featured'] === 'standard')>Standard</option>
                </select>
                <select class="select" name="source" onchange="this.form.submit()">
                    <option value="all" @selected($filters['source'] === 'all')>All sources</option>
                    <option value="curated" @selected($filters['source'] === 'curated')>Curated</option>
                    <option value="image" @selected($filters['source'] === 'image')>With illustration</option>
                    <option value="atutu" @selected($filters['source'] === 'atutu')>Atutu curated</option>
                    <option value="engmyan" @selected($filters['source'] === 'engmyan')>EngMyanDictionary</option>
                    <option value="ornagai" @selected($filters['source'] === 'ornagai')>Ornagai</option>
                    <option value="wiktionary" @selected($filters['source'] === 'wiktionary')>Wiktionary</option>
                    <option value="harvest" @selected($filters['source'] === 'harvest')>Harvested</option>
                </select>
                <select class="select" name="quality" onchange="this.form.submit()">
                    <option value="all" @selected($filters['quality'] === 'all')>Any quality</option>
                    <option value="missing_example" @selected($filters['quality'] === 'missing_example')>Missing example</option>
                    <option value="missing_pronunciation" @selected($filters['quality'] === 'missing_pronunciation')>Missing pronunciation</option>
                    <option value="missing_pos" @selected($filters['quality'] === 'missing_pos')>Missing part of speech</option>
                    <option value="missing_synonyms" @selected($filters['quality'] === 'missing_synonyms')>Missing synonyms</option>
                    <option value="missing_definition" @selected($filters['quality'] === 'missing_definition')>Missing definition</option>
                    <option value="missing_keywords" @selected($filters['quality'] === 'missing_keywords')>Missing keywords</option>
                    <option value="missing_image" @selected($filters['quality'] === 'missing_image')>Missing illustration</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($filters['sort'] === 'newest')>Newest first</option>
                    <option value="oldest" @selected($filters['sort'] === 'oldest')>Oldest first</option>
                    <option value="word" @selected($filters['sort'] === 'word')>Word A–Z</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($filters['q'] !== '' || $filters['category'] !== 'all' || $filters['featured'] !== 'all' || $filters['source'] !== 'all' || $filters['quality'] !== 'all' || $filters['sort'] !== 'newest')
                    <a class="btn btn-muted" href="{{ route('admin.dictionary.entries') }}">Reset</a>
                @endif
            </form>
        </div>

        <form method="POST" action="{{ route('admin.dictionary.entries.bulk') }}" id="dictionary-bulk">
            @csrf
            <div class="bulk-bar">
                <select class="select" name="action" required>
                    <option value="feature">Feature selected</option>
                    <option value="unfeature">Unfeature selected</option>
                    <option value="delete">Delete selected</option>
                </select>
                <button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Apply this action to the selected dictionary entries?');">Apply to selected</button>
                <span class="help">Select entries with the checkboxes below. Deleting also removes member favourites for those words.</span>
            </div>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th class="check-cell"><input type="checkbox" id="dictionary-check-all" form="dictionary-bulk" aria-label="Select all dictionary entries"></th>
                        <th>Word</th>
                        <th>Myanmar</th>
                        <th>Category</th>
                        <th>Source</th>
                        <th>Part of speech</th>
                        <th>Featured</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($entries as $entry)
                        <tr>
                            <td class="check-cell"><input type="checkbox" name="ids[]" form="dictionary-bulk" value="{{ $entry->id }}" aria-label="Select entry {{ $entry->id }}"></td>
                            <td>
                                <div class="cell-main">{{ $entry->word }}</div>
                                <div class="cell-sub">{{ $entry->pronunciation ?: '—' }}</div>
                            </td>
                            <td class="cell-main">{{ $entry->myanmar }}</td>
                            <td class="cell-sub">{{ \App\Modules\Dictionary\Models\DictionaryEntry::CATEGORIES[$entry->category] ?? ucfirst($entry->category) }}</td>
                            <td>
                                <span class="badge {{ $entry->is_curated ? 'is-violet' : 'is-gray' }}">{{ $entry->is_curated ? 'Curated' : ucfirst($entry->source ?? 'atutu') }}</span>
                                @if ($entry->image_path)
                                    <span class="badge is-blue" title="Illustrated">Image</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $entry->part_of_speech ?: '—' }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.dictionary.entries.toggle', $entry) }}">
                                    @csrf
                                    <button class="badge badge-button {{ $entry->is_featured ? 'is-violet' : 'is-gray' }}" type="submit" title="{{ $entry->is_featured ? 'Remove from word of the day' : 'Add to word of the day' }}">
                                        {{ $entry->is_featured ? 'Featured' : 'Standard' }}
                                    </button>
                                </form>
                            </td>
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
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No entries match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $entries])
        </div>
    </section>

    <script>
        (function () {
            var all = document.getElementById('dictionary-check-all');
            if (!all) { return; }
            all.addEventListener('change', function () {
                document.querySelectorAll('input[name="ids[]"][form="dictionary-bulk"]').forEach(function (box) {
                    box.checked = all.checked;
                });
            });
        })();
    </script>
@endsection
