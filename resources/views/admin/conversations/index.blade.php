@extends('admin.layouts.app')

@section('title', 'Conversations')
@section('heading', 'Conversations')
@section('subheading', 'Messenger-style view of every thread in the app')

@section('content')
    @include('admin.conversations.partials.tabs')

    @php
        $tgPalette = ['#e17076', '#7bc862', '#e5ca77', '#65aadd', '#a695e7', '#ee7aae', '#6ec9cb', '#faa774'];

        $tgColor = function ($seed) use ($tgPalette) {
            return $tgPalette[abs((int) $seed) % count($tgPalette)];
        };

        $tgListTime = function ($ts) {
            if ($ts === null) {
                return '';
            }

            if ($ts->isToday()) {
                return $ts->format('g:i A');
            }

            if ($ts->gt(now()->startOfWeek())) {
                return $ts->format('D');
            }

            if ($ts->isCurrentYear()) {
                return $ts->format('M j');
            }

            return $ts->format('j/n/y');
        };

        $tgPreview = function ($conversation) {
            $message = $conversation->lastMessage;

            if ($message === null) {
                return 'No messages yet';
            }

            $body = trim((string) $message->body);

            if ($message->attachment_path !== null && $body === '') {
                $mime = (string) $message->attachment_mime;
                $body = match (true) {
                    str_starts_with($mime, 'image/') => 'Photo',
                    str_starts_with($mime, 'video/') => 'Video',
                    str_starts_with($mime, 'audio/') => 'Voice message',
                    default => 'File',
                };
            }

            return \Illuminate\Support\Str::limit($body, 80);
        };

        $tgItemTitle = function ($conversation) {
            if ($conversation->title) {
                return $conversation->title;
            }

            return $conversation->participants->map->displayName()->implode(', ')
                ?: 'Conversation #'.$conversation->id;
        };
    @endphp

    <div class="tg-messenger">
        <aside class="tg-listpane">
            <div class="tg-search">
                <form method="GET" action="{{ route('admin.conversations.index') }}">
                    @if ($type !== 'all')
                        <input type="hidden" name="type" value="{{ $type }}">
                    @endif
                    @if ($filter !== 'all')
                        <input type="hidden" name="filter" value="{{ $filter }}">
                    @endif
                    @if ($sort !== 'newest')
                        <input type="hidden" name="sort" value="{{ $sort }}">
                    @endif
                    <input type="search" name="q" value="{{ $search }}" placeholder="Search participant name, phone or username">
                    <button class="btn btn-sm" type="submit">Search</button>
                </form>
            </div>

            <form class="tg-filters" method="GET" action="{{ route('admin.conversations.index') }}">
                @if ($search !== '')
                    <input type="hidden" name="q" value="{{ $search }}">
                @endif
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all" @selected($type === 'all')>All types</option>
                    <option value="direct" @selected($type === 'direct')>Direct</option>
                    <option value="group" @selected($type === 'group')>Group</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Recent activity</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="messages" @selected($sort === 'messages')>Most messages</option>
                    <option value="participants" @selected($sort === 'participants')>Most participants</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn btn-sm" type="submit">Apply</button>
                @if ($search !== '' || $type !== 'all' || $filter !== 'all' || request('from') || request('to'))
                    <a class="btn btn-sm btn-muted" href="{{ route('admin.conversations.index') }}">Reset</a>
                @endif
            </form>

            <div class="tg-list">
                @forelse ($conversations as $conversation)
                    @php
                        $title = $tgItemTitle($conversation);
                        $color = $tgColor($conversation->id);
                        $lastMessage = $conversation->lastMessage;
                        $isActiveToday = $conversation->last_message_at !== null && $conversation->last_message_at->isToday();
                    @endphp
                    <a class="tg-item" href="{{ route('admin.conversations.show', $conversation) }}">
                        <span class="tg-avatar" style="background-color: {{ $color }}; background-image: linear-gradient(150deg, {{ $color }}, color-mix(in srgb, {{ $color }} 68%, #173042));" aria-hidden="true">
                            {{ mb_strtoupper(mb_substr(ltrim($title), 0, 1)) }}
                        </span>
                        <span class="tg-item-main">
                            <span class="tg-item-top">
                                <span class="tg-item-title">{{ $title }}</span>
                                <span class="tg-item-time">{{ $tgListTime($conversation->last_message_at ?? $conversation->created_at) }}</span>
                            </span>
                            <span class="tg-item-preview">
                                @if ($conversation->isGroup() && $lastMessage?->sender)
                                    <span class="tg-item-sender">{{ $lastMessage->sender->displayName() }}:</span>
                                @endif
                                <span class="tg-preview-text">{{ $tgPreview($conversation) }}</span>
                            </span>
                        </span>
                        <span class="tg-item-meta">
                            @if ($conversation->pinned_message_id)
                                <svg class="tg-pin" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M14.6 2.3a1 1 0 0 0-1.4 0l-1.1 1.1 8.5 8.5 1.1-1.1a1 1 0 0 0 0-1.4l-7.1-7.1ZM10.9 5.1l-6.7 1.4a1 1 0 0 0-.5 1.7l4.6 4.6-4.4 8.9a.5.5 0 0 0 .7.7l8.9-4.4 4.6 4.6a1 1 0 0 0 1.7-.5l1.4-6.7-10.3-10.3Z" opacity=".9"/></svg>
                            @endif
                            @if ($conversation->messages_count > 0)
                                <span class="tg-badge {{ $isActiveToday ? '' : 'tg-badge-gray' }}">{{ number_format($conversation->messages_count) }}</span>
                            @endif
                        </span>
                    </a>
                @empty
                    <div class="tg-empty is-plain">No conversations match this search.</div>
                @endforelse
            </div>

            <div class="tg-chat-foot">
                @include('admin.partials.pagination', ['paginator' => $conversations])
            </div>
        </aside>

        <section class="tg-overview">
            <div class="stat-grid">
                <div class="stat">
                    <span class="stat-label">Total threads</span>
                    <span class="stat-value">{{ number_format($stats['total']) }}</span>
                    <span class="stat-hint">Direct and group chats</span>
                </div>
                <div class="stat is-blue">
                    <span class="stat-label">Direct chats</span>
                    <span class="stat-value">{{ number_format($stats['direct']) }}</span>
                    <span class="stat-hint">One-to-one conversations</span>
                </div>
                <div class="stat is-violet">
                    <span class="stat-label">Group chats</span>
                    <span class="stat-value">{{ number_format($stats['group']) }}</span>
                    <span class="stat-hint">Multi-participant threads</span>
                </div>
                <div class="stat is-green">
                    <span class="stat-label">Active today</span>
                    <span class="stat-value">{{ number_format($stats['active_today']) }}</span>
                    <span class="stat-hint">Threads with a message today</span>
                </div>
                <div class="stat is-amber">
                    <span class="stat-label">Messages 24h</span>
                    <span class="stat-value">{{ number_format($stats['messages_24h']) }}</span>
                    <span class="stat-hint">Sent in the last day</span>
                </div>
                <div class="stat is-red">
                    <span class="stat-label">Live calls</span>
                    <span class="stat-value">{{ number_format($stats['live_calls']) }}</span>
                    <span class="stat-hint">Ringing or active now</span>
                </div>
            </div>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Chat activity</h2>
                    <a class="btn btn-sm" href="{{ route('admin.conversations.export', request()->query()) }}">Export CSV</a>
                </div>
                <div class="panel-body">
                    <div class="chart-pair">
                        <div>
                            <h3 class="chart-caption">Messages per day</h3>
                            @include('admin.partials.chart', ['series' => $messageSeries, 'label' => 'Messages'])
                        </div>
                        <div>
                            <h3 class="chart-caption">New threads per day</h3>
                            @include('admin.partials.chart', ['series' => $threadSeries, 'label' => 'Threads'])
                        </div>
                    </div>
                </div>
            </section>
        </section>
    </div>
@endsection
