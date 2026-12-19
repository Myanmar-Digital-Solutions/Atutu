@extends('admin.layouts.app')

@section('title', 'Book files')
@section('heading', 'Files behind the titles')
@section('subheading', 'The EPUB, the PDF, the sample and every narration part a title ships')

@section('content')
    @if (session('error'))
        <div class="flash is-error" role="alert">{{ session('error') }}</div>
    @endif

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Titles with files</span>
            <span class="stat-value">{{ number_format($totals['titles']) }}</span>
            <span class="stat-hint">{{ number_format($totals['mb']) }} MB on the private disk</span>
        </div>
        @foreach ($kinds as $option)
            <div class="stat is-{{ $option === 'audio' ? 'violet' : ($option === 'sample' ? 'gray' : 'blue') }}">
                <span class="stat-label">{{ ucfirst($option) }} files</span>
                <span class="stat-value">{{ number_format((int) ($counts[$option] ?? 0)) }}</span>
                <span class="stat-hint">
                    {{ match ($option) {
                        'pdf' => 'Read inside Atutu.',
                        'epub' => 'Opens in a reader app.',
                        'audio' => 'Counts against the offline audio quota.',
                        default => 'Shown before anyone pays.',
                    } }}
                </span>
            </div>
        @endforeach
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Attach a file</h2>
            <span class="badge is-gray">Bytes stay private; readers get a signed link that expires</span>
        </div>
        <form method="POST" action="{{ route('admin.ebooks.files.store') }}" enctype="multipart/form-data">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="file-book">Title</label>
                        <select class="select" id="file-book" name="product_id" required>
                            @foreach ($books as $book)
                                <option value="{{ $book->id }}" @selected((int) old('product_id', $product) === (int) $book->id)>{{ \Illuminate\Support\Str::limit($book->name, 70) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="file-kind">Kind</label>
                        <select class="select" id="file-kind" name="kind" required>
                            @foreach ($kinds as $option)
                                <option value="{{ $option }}" @selected(old('kind', 'pdf') === $option)>{{ ucfirst($option) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="file-input">File</label>
                        <input class="input" id="file-input" type="file" name="file" required>
                        <div class="field-help">Documents up to 256 MB, narration up to 1 GB.</div>
                    </div>
                    <div class="field">
                        <label for="file-label">Label</label>
                        <input class="input" id="file-label" name="label" maxlength="160"
                               value="{{ old('label') }}" placeholder="Part 3 — the river crossing">
                    </div>
                    <div class="field">
                        <label for="file-language">Language</label>
                        <input class="input" id="file-language" name="language" maxlength="8" value="{{ old('language', 'my') }}">
                    </div>
                    <div class="field">
                        <label for="file-pages">Pages</label>
                        <input class="input" id="file-pages" name="pages" type="number" min="0" max="100000" value="{{ old('pages') }}">
                    </div>
                    <div class="field">
                        <label for="file-duration">Duration (seconds)</label>
                        <input class="input" id="file-duration" name="duration_seconds" type="number" min="0" max="864000" value="{{ old('duration_seconds') }}">
                        <div class="field-help">Audio only. The listen-progress screen needs it to place the playhead.</div>
                    </div>
                    <div class="field">
                        <label for="file-position">Order shown</label>
                        <input class="input" id="file-position" name="position" type="number" min="0" max="10000" value="{{ old('position', 0) }}">
                    </div>
                    <div class="field">
                        <label>Default</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_primary" value="0">
                            <input type="checkbox" name="is_primary" value="1" @checked(old('is_primary', false))>
                            Open this one first
                        </label>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn btn-primary" type="submit">Attach file</button>
                <a class="btn btn-muted" href="{{ route('admin.ebooks.index') }}">Back to the desk</a>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.ebooks.files') }}">
                <select class="select" name="kind" onchange="this.form.submit()">
                    <option value="all" @selected($kind === 'all')>Every kind</option>
                    @foreach ($kinds as $option)
                        <option value="{{ $option }}" @selected($kind === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="product" onchange="this.form.submit()">
                    <option value="0">Every title</option>
                    @foreach ($books as $book)
                        <option value="{{ $book->id }}" @selected($product === (int) $book->id)>{{ \Illuminate\Support\Str::limit($book->name, 50) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($kind !== 'all' || $product > 0)
                    <a class="btn btn-muted" href="{{ route('admin.ebooks.files') }}">Reset</a>
                @endif
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Title</th>
                        <th>Kind</th>
                        <th>Label</th>
                        <th class="num">Size</th>
                        <th class="num">Pages</th>
                        <th class="num">Duration</th>
                        <th>Position</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $file)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.shop.products.show', $file->product_id) }}">{{ $file->product?->name ?: 'Title #'.$file->product_id }}</a>
                                    @if ($file->is_primary)
                                        <span class="badge is-green tiny">Primary</span>
                                    @endif
                                </div>
                                <div class="cell-sub">{{ $file->file_name ?: $file->path }}</div>
                            </td>
                            <td><span class="badge is-gray">{{ $file->kind }}</span></td>
                            <td class="cell-sub">{{ $file->label ?: '—' }} @if ($file->language)<span class="badge is-blue tiny">{{ $file->language }}</span>@endif</td>
                            <td class="num">{{ number_format((int) ($file->size_kb ?? 0)) }} KB</td>
                            <td class="num">{{ $file->pages ? number_format($file->pages) : '—' }}</td>
                            <td class="num">
                                @if ($file->duration_seconds)
                                    {{ floor($file->duration_seconds / 60) }}:{{ str_pad((string) ($file->duration_seconds % 60), 2, '0', STR_PAD_LEFT) }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">{{ (int) $file->position }}</td>
                            <td>
                                <div class="profile-actions">
                                    @unless ($file->is_primary)
                                        <form method="POST" action="{{ route('admin.ebooks.files.primary', $file) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-muted" type="submit">Make primary</button>
                                        </form>
                                    @endunless
                                    <form method="POST" action="{{ route('admin.ebooks.files.destroy', $file) }}" onsubmit="return confirm('Delete this file and its bytes from the disk?')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No files match. Titles sold before this vertical existed fall back to their single Shop file.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $rows])
    </section>

    <script>
        (() => {
            const kinds = {
                pdf: '.pdf,application/pdf',
                epub: '.epub,application/epub+zip',
                audio: '.mp3,.m4a,.aac,.wav,.ogg,.opus,audio/*',
                sample: '.pdf,application/pdf',
            };
            const kind = document.getElementById('file-kind');
            const file = document.getElementById('file-input');
            if (!kind || !file) return;
            const apply = () => { file.accept = kinds[kind.value] || ''; };
            apply();
            kind.addEventListener('change', () => { file.value = ''; apply(); });
        })();
    </script>
@endsection
