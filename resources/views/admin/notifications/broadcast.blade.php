@extends('admin.layouts.app')

@section('title', 'Broadcast notifications')
@section('heading', 'Notifications')
@section('subheading', 'Send an announcement to every active member or a single recipient')

@section('content')
    @include('admin.notifications.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Deliveries</span>
            <span class="stat-value">{{ number_format($stats['deliveries']) }}</span>
            <span class="stat-hint">Notifications sent from this workspace</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Recipients reached</span>
            <span class="stat-value">{{ number_format($stats['recipients']) }}</span>
            <span class="stat-hint">Distinct members</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Last broadcast</span>
            <span class="stat-value" style="font-size: 18px;">
                {{ $stats['last'] ? \Illuminate\Support\Carbon::parse($stats['last'])->format('M j, H:i') : '—' }}
            </span>
            <span class="stat-hint">
                {{ $stats['last'] ? \Illuminate\Support\Carbon::parse($stats['last'])->diffForHumans() : 'Nothing sent yet' }}
            </span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Send a broadcast</h2>
            </div>
            <form method="POST" action="{{ route('admin.notifications.broadcast') }}" onsubmit="return confirm('Send this notification?');">
                @csrf
                @if ($errors->any())
                    <div class="panel-body"><div class="error-box">{{ $errors->first() }}</div></div>
                @endif
                <div class="form-grid">
                    <div class="field">
                        <label for="audience">Audience</label>
                        <select class="select" id="audience" name="audience" style="width: 100%; min-height: 42px;" required>
                            <option value="all" @selected(old('audience', 'all') === 'all')>All active members</option>
                            <option value="user" @selected(old('audience') === 'user')>A single user</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="user_id">Member ID (for a single member)</label>
                        <input class="input" id="user_id" type="number" name="user_id" min="1" value="{{ old('user_id') }}">
                    </div>
                    <div class="field">
                        <label for="type">Type</label>
                        <input class="input" id="type" type="text" name="type" value="{{ old('type', 'admin.announcement') }}" maxlength="60" list="notification-types" required>
                        <datalist id="notification-types">
                            @foreach ($types as $option)
                                <option value="{{ $option }}"></option>
                            @endforeach
                        </datalist>
                    </div>
                    <div class="field">
                        <label for="title">Title</label>
                        <input class="input" id="title" type="text" name="title" value="{{ old('title') }}" maxlength="160" required>
                    </div>
                    <div class="field full">
                        <label for="body">Body</label>
                        <textarea class="input" id="body" name="body" maxlength="500" rows="3">{{ old('body') }}</textarea>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Send notification</button>
                </div>
            </form>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">How broadcasts work</h2>
            </div>
            <div class="panel-body">
                <div class="notice">Each broadcast is written to every recipient's in-app feed and forwarded to the push channel. Banned users and the sending admin are skipped.</div>
                <div class="detail-grid" style="padding: 16px 0 0;">
                    <div>
                        <div class="detail-label">Audiences</div>
                        <div class="detail-value">All active members or one user</div>
                    </div>
                    <div>
                        <div class="detail-label">Delivery</div>
                        <div class="detail-value">In-app feed plus push</div>
                    </div>
                    <div>
                        <div class="detail-label">Type format</div>
                        <div class="detail-value">Lowercase letters, numbers, dots, dashes</div>
                    </div>
                    <div>
                        <div class="detail-label">Body limit</div>
                        <div class="detail-value">500 characters</div>
                    </div>
                </div>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent admin broadcasts</h2>
            <a class="btn btn-sm" href="{{ route('admin.notifications.feed') }}">Open feed</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Type</th>
                        <th>Message</th>
                        <th class="num">Recipients</th>
                        <th>Sent</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentBroadcasts as $broadcast)
                        <tr>
                            <td class="mono">{{ $broadcast->type }}</td>
                            <td>
                                <div class="cell-main">{{ $broadcast->title }}</div>
                                @if ($broadcast->body)
                                    <div class="cell-sub">{{ \Illuminate\Support\Str::limit($broadcast->body, 90) }}</div>
                                @endif
                            </td>
                            <td class="num">{{ number_format((int) $broadcast->recipients) }}</td>
                            <td>
                                @if ($broadcast->sent_at)
                                    {{ \Illuminate\Support\Carbon::parse($broadcast->sent_at)->format('M j, Y H:i') }}
                                    <div class="cell-sub">{{ \Illuminate\Support\Carbon::parse($broadcast->sent_at)->diffForHumans() }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No admin broadcasts have been sent yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $recentBroadcasts])
        </div>
    </section>
@endsection
