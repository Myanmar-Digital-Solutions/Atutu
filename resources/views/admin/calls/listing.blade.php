@extends('admin.layouts.app')

@section('title', $config['title'])
@section('heading', 'Calls')
@section('subheading', $config['heading'].' · '.$config['subheading'])

@section('content')
    @include('admin.calls.partials.tabs')

    <div class="stat-grid">
        @foreach ($statCards as $card)
            <div class="stat {{ $card['tone'] }}">
                <span class="stat-label">{{ $card['label'] }}</span>
                <span class="stat-value">{{ $card['display'] ?? number_format($card['value']) }}</span>
                <span class="stat-hint">{{ $card['hint'] }}</span>
            </div>
        @endforeach
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.calls.'.$segment) }}">
                @if (in_array('search', $config['filters'], true))
                    <input class="input" type="search" name="q" value="{{ $filters['search'] }}" placeholder="Search caller or callee">
                @endif

                @if (in_array('status', $config['filters'], true))
                    <select class="select" name="status" onchange="this.form.submit()">
                        <option value="all" @selected($filters['status'] === 'all')>All statuses</option>
                        <option value="ringing" @selected($filters['status'] === 'ringing')>Ringing</option>
                        <option value="active" @selected($filters['status'] === 'active')>Active</option>
                        <option value="ended" @selected($filters['status'] === 'ended')>Ended</option>
                    </select>
                @endif

                @if (in_array('media', $config['filters'], true))
                    <select class="select" name="media" onchange="this.form.submit()">
                        <option value="all" @selected($filters['media'] === 'all')>Any media</option>
                        <option value="audio" @selected($filters['media'] === 'audio')>Audio</option>
                        <option value="video" @selected($filters['media'] === 'video')>Video</option>
                    </select>
                @endif

                @if (in_array('type', $config['filters'], true))
                    <select class="select" name="type" onchange="this.form.submit()">
                        <option value="all" @selected($filters['type'] === 'all')>Any type</option>
                        <option value="direct" @selected($filters['type'] === 'direct')>Direct</option>
                        <option value="group" @selected($filters['type'] === 'group')>Group</option>
                    </select>
                @endif

                @if (in_array('reason', $config['filters'], true))
                    <select class="select" name="reason" onchange="this.form.submit()">
                        <option value="all" @selected($filters['reason'] === 'all')>Any end reason</option>
                        @foreach (['ended', 'cancelled', 'rejected', 'no_answer', 'timeout', 'declined'] as $option)
                            <option value="{{ $option }}" @selected($filters['reason'] === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                        @endforeach
                    </select>
                @endif

                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($filters['sort'] === 'newest')>Newest first</option>
                    <option value="oldest" @selected($filters['sort'] === 'oldest')>Oldest first</option>
                </select>

                @if (in_array('dates', $config['filters'], true))
                    @include('admin.partials.date-filter')
                @endif

                <button class="btn" type="submit">Filter</button>
                @if (request()->except('page') !== [])
                    <a class="btn btn-muted" href="{{ route('admin.calls.'.$segment) }}">Reset</a>
                @endif
            </form>

            <div style="display:flex;gap:8px;align-items:center;">
                @if ($config['auto_refresh'])
                    <span class="badge is-gray">Auto-refresh {{ $config['auto_refresh'] }}s</span>
                @endif
                <span class="badge is-gray">{{ number_format($calls->total()) }} calls</span>
                <a class="btn btn-sm" href="{{ route('admin.calls.export', $exportQuery) }}">Export CSV</a>
            </div>
        </div>

        @include('admin.calls.partials.table', ['calls' => $calls, 'empty' => $config['empty']])

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $calls])
        </div>
    </section>

    @if ($config['auto_refresh'])
        <script>
            window.setTimeout(function () {
                if (!document.hidden) {
                    window.location.reload();
                }
            }, {{ (int) $config['auto_refresh'] * 1000 }});
        </script>
    @endif
@endsection
