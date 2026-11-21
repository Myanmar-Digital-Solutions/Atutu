@extends('admin.layouts.app')

@section('title', 'PointBid leaderboard')
@section('heading', 'PointBid')
@section('subheading', 'Win/loss streaks from predictions and auctions')

@section('content')
    @include('admin.pointbid.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Players</span>
            <span class="stat-value">{{ number_format($stats['players']) }}</span>
            <span class="stat-hint">With at least one result</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Total points</span>
            <span class="stat-value">{{ number_format($stats['points']) }}</span>
            <span class="stat-hint">Awarded across all plays</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Wins</span>
            <span class="stat-value">{{ number_format($stats['wins']) }}</span>
            <span class="stat-hint">{{ number_format($stats['auction_wins']) }} from auctions</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Losses</span>
            <span class="stat-value">{{ number_format($stats['losses']) }}</span>
            <span class="stat-hint">Consolation points</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Best streak</span>
            <span class="stat-value">{{ number_format($stats['best_streak']) }}</span>
            <span class="stat-hint">Consecutive wins</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.pointbid.leaderboard') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search player name, phone or username">
                <button class="btn" type="submit">Search</button>
                @if ($search !== '')
                    <a class="btn btn-sm" href="{{ route('admin.pointbid.leaderboard') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Player</th>
                        <th class="num">Score</th>
                        <th class="num">W / L</th>
                        <th class="num">Predictions</th>
                        <th class="num">Auctions</th>
                        <th class="num">Streak</th>
                        <th>Last played</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($players as $stat)
                        <tr>
                            <td class="num">{{ ($players->currentPage() - 1) * $players->perPage() + $loop->iteration }}</td>
                            <td>
                                @if ($stat->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $stat->user_id) }}">{{ $stat->user->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $stat->user->phone }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format((int) $stat->score) }}</td>
                            <td class="num">{{ number_format((int) $stat->wins) }} / {{ number_format((int) $stat->losses) }}</td>
                            <td class="num">{{ number_format((int) $stat->prediction_wins) }}W · {{ number_format((int) $stat->prediction_losses) }}L</td>
                            <td class="num">{{ number_format((int) $stat->auction_wins) }}W · {{ number_format((int) $stat->auction_losses) }}L</td>
                            <td class="num">
                                {{ number_format((int) $stat->current_streak) }}
                                <div class="cell-sub">best {{ number_format((int) $stat->best_streak) }}</div>
                            </td>
                            <td class="cell-sub">{{ $stat->last_played_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No players match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $players])
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Latest results</h2>
            <span class="badge is-gray">{{ number_format($recentEvents->count()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Player</th>
                        <th>Game</th>
                        <th>Outcome</th>
                        <th class="num">Points</th>
                        <th class="num">Streak</th>
                        <th>Subject</th>
                        <th>When</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentEvents as $event)
                        <tr>
                            <td class="cell-sub">
                                @if ($event->user)
                                    <a href="{{ route('admin.users.show', $event->user_id) }}">{{ $event->user->displayName() }}</a>
                                @else
                                    Deleted member
                                @endif
                            </td>
                            <td class="cell-sub">{{ ucfirst($event->game_type) }}</td>
                            <td>
                                <span class="badge {{ $event->outcome === \App\Modules\PointBid\Models\PointBidGamificationEvent::OUTCOME_WIN ? 'is-green' : ($event->outcome === \App\Modules\PointBid\Models\PointBidGamificationEvent::OUTCOME_LOSS ? 'is-gray' : 'is-amber') }}">{{ ucfirst($event->outcome) }}</span>
                            </td>
                            <td class="num">+{{ number_format((int) $event->points) }}</td>
                            <td class="num">{{ number_format((int) $event->streak) }}</td>
                            <td class="cell-sub mono">{{ class_basename($event->subject_type) }} #{{ $event->subject_id }}</td>
                            <td class="cell-sub">{{ $event->created_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No results recorded yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
