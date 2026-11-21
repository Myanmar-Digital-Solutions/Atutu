@extends('admin.layouts.app')

@section('title', 'Moment media')
@section('heading', 'Moments')
@section('subheading', 'Friends-only posts, audiences and moderation')

@section('content')
    @include('admin.moments.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Total files</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Attachments across moments</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Images</span>
            <span class="stat-value">{{ number_format($stats['images']) }}</span>
            <span class="stat-hint">Photos in posts</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Videos</span>
            <span class="stat-value">{{ number_format($stats['videos']) }}</span>
            <span class="stat-hint">Clips in posts</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Storage</span>
            <span class="stat-value">{{ number_format($stats['storage'] / 1048576, 1) }}</span>
            <span class="stat-hint">Megabytes stored</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.moments.media') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search caption, author or moment ID">
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all" @selected($type === 'all')>All types</option>
                    @foreach ($types as $option)
                        <option value="{{ $option }}" @selected($type === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $type !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.moments.media') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($media->total()) }} files</span>
        </div>

        <div class="panel-body">
            @if ($media->isEmpty())
                <div class="empty">No media matches this filter.</div>
            @else
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:14px;">
                    @foreach ($media as $attachment)
                        @php($url = app(\App\Modules\Moments\Support\MomentMedia::class)->url($attachment->path))
                        <div style="border:1px solid var(--line);border-radius:14px;overflow:hidden;background:#fff;">
                            <div style="aspect-ratio:4/3;background:#f1f5f9;display:flex;align-items:center;justify-content:center;overflow:hidden;">
                                @if ($attachment->type === 'image' && $url !== null)
                                    <img src="{{ $url }}" alt="" style="width:100%;height:100%;object-fit:cover;">
                                @elseif ($attachment->type === 'video' && $url !== null)
                                    <video src="{{ $url }}" controls preload="metadata" style="width:100%;height:100%;object-fit:cover;"></video>
                                @else
                                    <span class="badge is-gray">{{ ucfirst($attachment->type) }}</span>
                                @endif
                            </div>
                            <div style="padding:10px 12px;">
                                <div class="cell-main">
                                    <a href="{{ route('admin.moments.show', $attachment->moment_id) }}">Moment #{{ $attachment->moment_id }}</a>
                                    <span class="badge is-gray tiny">{{ ucfirst($attachment->type) }}</span>
                                    @if ($attachment->moment?->trashed())
                                        <span class="badge is-red tiny">Removed</span>
                                    @endif
                                </div>
                                <div class="cell-sub">
                                    {{ $attachment->moment?->author?->displayName() ?? 'Deleted member' }}
                                    · {{ $attachment->created_at?->format('M j, Y') }}
                                </div>
                                <div class="cell-sub">
                                    @if ($attachment->width !== null && $attachment->height !== null)
                                        {{ number_format($attachment->width) }}×{{ number_format($attachment->height) }} ·
                                    @endif
                                    @if ($attachment->size !== null)
                                        {{ number_format($attachment->size / 1024, 0) }} KB
                                    @endif
                                </div>
                                <div class="cell-sub">
                                    <a href="{{ route('admin.moments.show', $attachment->moment_id) }}">Open post</a>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $media])
        </div>
    </section>
@endsection
