@extends('admin.layouts.app')

@section('title', $series->product?->name ?: 'Serial run')
@section('heading', $series->product?->name ?: 'Run #'.$series->id)
@section('subheading', ucfirst($series->kind).' · '.$series->cadence.' · '.$series->slug)

@section('content')
    @if (session('error'))
        <div class="flash is-error" role="alert">{{ session('error') }}</div>
    @endif

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Chapters</span>
            <span class="stat-value">{{ number_format($episodes->total()) }}</span>
            <span class="stat-hint">Next number is {{ $nextNumber }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Free before payment</span>
            <span class="stat-value">{{ (int) $series->free_episodes }}</span>
            <span class="stat-hint">Readers open this many without buying</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Published</span>
            <span class="stat-value">{{ number_format($series->publishedEpisodes()->count()) }}</span>
            <span class="stat-hint">On the reading rail now</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Scheduled</span>
            <span class="stat-value">{{ number_format($series->episodes()->where('status', \App\Modules\EBooks\Models\EBookEpisode::STATUS_SCHEDULED)->count()) }}</span>
            <span class="stat-hint">Written tonight, live at dawn</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">New chapter</h2>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.ebooks.series') }}">All runs</a>
        </div>
        <form method="POST" action="{{ route('admin.ebooks.episodes.store', $series) }}" enctype="multipart/form-data">
            @csrf
            <div class="panel-body">
                @include('admin.ebooks.partials.episode-fields', ['episode' => null, 'nextNumber' => $nextNumber])
            </div>
            <div class="panel-foot">
                <button class="btn btn-primary" type="submit">Save chapter</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.ebooks.series.show', $series) }}">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>Every chapter</option>
                    @foreach ($statuses as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($status !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.ebooks.series.show', $series) }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ $series->product?->author_name ?: '—' }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Chapter</th>
                        <th>Ships</th>
                        <th class="num">Words</th>
                        <th class="num">Views</th>
                        <th>Priced</th>
                        <th>Live</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($episodes as $episode)
                        <tr>
                            <td class="num">{{ number_format($episode->number) }}</td>
                            <td>
                                <div class="cell-main">{{ $episode->title }}</div>
                                <div class="cell-sub">{{ $episode->title_my ?: ($episode->issue_label ?: '') }}</div>
                            </td>
                            <td>
                                @if ($episode->file_path)
                                    <span class="badge is-blue">File</span>
                                    <div class="cell-sub">{{ $episode->file_mime ?: 'pdf' }} · {{ number_format((int) ($episode->file_size_kb ?? 0) / 1024, 1) }} MB</div>
                                @elseif ($episode->hasBody())
                                    <span class="badge is-gray">{{ strtoupper($episode->format) }} text</span>
                                @else
                                    <span class="badge is-amber">Empty</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($episode->word_count) }}</td>
                            <td class="num">{{ number_format($episode->view_count) }}</td>
                            <td>
                                @if ($episode->is_free)
                                    <span class="badge is-green">Free</span>
                                @else
                                    <span class="badge is-gray">Paid</span>
                                @endif
                            </td>
                            <td class="cell-sub">
                                <span class="badge is-{{ $episode->status === 'published' ? 'green' : ($episode->status === 'scheduled' ? 'amber' : 'gray') }}">{{ ucfirst($episode->status) }}</span>
                                <div>{{ $episode->published_at?->format('Y-m-d H:i') ?: '—' }}</div>
                            </td>
                            <td>
                                <div class="profile-actions">
                                    <details class="cell-details">
                                        <summary>Edit</summary>
                                        <form method="POST" action="{{ route('admin.ebooks.episodes.update', $episode) }}" class="stack-form" enctype="multipart/form-data">
                                            @csrf
                                            @method('PUT')
                                            @include('admin.ebooks.partials.episode-fields', ['episode' => $episode, 'nextNumber' => $episode->number])
                                            <div class="panel-foot">
                                                <button class="btn btn-sm btn-primary" type="submit">Save chapter</button>
                                            </div>
                                        </form>
                                    </details>
                                    <form method="POST" action="{{ route('admin.ebooks.episodes.publish', $episode) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $episode->isPublished() ? 'Unpublish' : 'Publish now' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.ebooks.episodes.destroy', $episode) }}" onsubmit="return confirm('Delete chapter {{ $episode->number }} and its file?')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No chapters in this state. Write the first one above.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $episodes])
    </section>
@endsection
