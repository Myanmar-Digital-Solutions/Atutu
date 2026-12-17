@extends('admin.layouts.app')

@section('title', 'Score claims')
@section('heading', 'Score claims')
@section('subheading', 'Every number a member typed about somebody else\'s game, and the one desk where it becomes a result and spends ATT')

@section('content')
    @php
        $statusBadges = [
            'pending' => 'is-amber',
            'verified' => 'is-green',
            'rejected' => 'is-gray',
        ];
        $statusLabels = [
            'pending' => 'Waiting to be read',
            'verified' => 'Counted',
            'rejected' => 'Refused',
        ];
    @endphp

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Waiting</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Oldest first — a member is sitting on this number</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Counted</span>
            <span class="stat-value">{{ number_format($stats['verified']) }}</span>
            <span class="stat-hint">On a leaderboard because somebody read it</span>
        </div>
        <div class="stat">
            <span class="stat-label">Refused</span>
            <span class="stat-value">{{ number_format($stats['rejected']) }}</span>
            <span class="stat-hint">Each refusal should carry a reason the member can read</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Players claiming</span>
            <span class="stat-value">{{ number_format($stats['players']) }}</span>
            <span class="stat-hint">Distinct members on the ledger</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Points spent</span>
            <span class="stat-value">{{ number_format($stats['paid']) }}</span>
            <span class="stat-hint">Default {{ number_format($reward) }} per verified claim</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">The queue</h2>
            <span class="cell-sub">Atutu cannot see inside the maker's game. A claim pays ATT only when a named person has read its evidence — that decision happens here and nowhere else.</span>
        </div>
        <div class="panel-body">
            <div class="inline-form" style="gap:10px;">
                @foreach ($statuses as $option)
                    <a class="btn btn-sm @if ($status === $option) btn-primary @endif" href="{{ route('admin.games.scores', ['status' => $option]) }}">{{ $statusLabels[$option] ?? ucfirst($option) }}</a>
                @endforeach
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Game</th>
                        <th>Claimed</th>
                        <th>Evidence they gave</th>
                        <th>Play on the ledger</th>
                        <th>Filed</th>
                        <th>Decision</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($scores as $score)
                        @php
                            $waited = $score->session && $score->created_at && $score->session->created_at
                                ? max(0, $score->created_at->diffInSeconds($score->session->created_at, false))
                                : null;
                            $needed = (int) ($score->game?->min_play_seconds ?? 0);
                        @endphp
                        <tr>
                            <td>
                                <strong>{{ $score->user?->displayName() ?? 'Former member' }}</strong>
                                <span class="cell-sub">{{ $score->user?->username ? '@'.$score->user->username : '' }}</span>
                            </td>
                            <td>
                                @if ($score->game)
                                    <a href="{{ route('admin.games.show', $score->game) }}">{{ $score->game->name }}</a>
                                @else
                                    <span class="cell-sub">game removed</span>
                                @endif
                                <span class="cell-sub">{{ $score->metric }}</span>
                            </td>
                            <td>
                                <span class="mono">{{ $score->line() }}</span>
                                @if ($score->display)
                                    <span class="cell-sub">as written: {{ $score->valueText() }}</span>
                                @endif
                            </td>
                            <td>
                                @if ($score->evidence_url)
                                    <a class="mono cell-sub" href="{{ $score->evidence_url }}" target="_blank" rel="noopener noreferrer">Open the link they pasted</a>
                                @else
                                    <span class="cell-sub">No link given</span>
                                @endif
                                <span class="cell-sub">{{ $score->note ?: 'No note' }}</span>
                            </td>
                            <td>
                                @if ($score->session)
                                    <span class="cell-sub">Opened {{ $score->session->created_at?->format('M j, H:i') }}</span>
                                    <span class="badge {{ $waited !== null && $waited >= $needed ? 'is-green' : 'is-amber' }}">
                                        {{ $waited !== null && $waited >= $needed ? 'Played' : 'Only '.number_format((int) floor(((int) $waited) / 60)).' min' }}
                                    </span>
                                    @if ($needed > 0)
                                        <span class="cell-sub">{{ $needed >= 60 ? intdiv($needed, 60).' min needed' : $needed.'s needed' }}</span>
                                    @endif
                                @else
                                    <span class="badge is-amber">No opening recorded</span>
                                @endif
                            </td>
                            <td>{{ $score->created_at?->format('M j, H:i') ?? '—' }}</td>
                            <td>
                                @if ($score->isOpen())
                                    <form method="POST" action="{{ route('admin.games.scores.review', $score) }}">
                                        @csrf
                                        <div class="field" style="margin-bottom:6px;">
                                            <input class="input" id="note-{{ $score->id }}" type="text" name="note" maxlength="200" aria-label="What you checked on this claim" placeholder="What you checked — the member reads this">
                                        </div>
                                        <div style="display:flex;gap:8px;align-items:end;">
                                            <div class="field" style="margin-bottom:0;">
                                                <input class="input" id="points-{{ $score->id }}" type="number" name="points" min="0" max="1000000" value="{{ $reward }}" aria-label="Points to pay" style="width:88px;">
                                            </div>
                                            <button class="btn btn-sm btn-primary" type="submit" name="decision" value="approve">Count it</button>
                                            <button class="btn btn-sm btn-danger" type="submit" name="decision" value="reject">Refuse</button>
                                        </div>
                                    </form>
                                @else
                                    <span class="badge {{ $statusBadges[$score->status] ?? 'is-gray' }}">{{ $statusLabels[$score->status] ?? ucfirst($score->status) }}</span>
                                    <span class="cell-sub">{{ $score->reviewed_at?->format('M j, H:i') ?? '' }} {{ $score->reviewer ? 'by '.$score->reviewer->displayName() : '' }}</span>
                                    @if ($score->review_note)
                                        <span class="cell-sub">{{ $score->review_note }}</span>
                                    @endif
                                    <span class="cell-sub">{{ number_format((int) $score->reward_points) }} points</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">Nothing in this queue. Claims arrive here the moment a member finishes typing a number.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-body">{{ $scores->links() }}</div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">How to read a claim</h2>
            <span class="cell-sub">The note you write is the reason the member sees — it is also how the desk stays consistent between shifts</span>
        </div>
        <div class="panel-body">
            <ul class="cell-sub" style="margin:0;padding-left:18px;line-height:1.7;">
                <li>Count it when the evidence opens and shows the number, or when the game is one whose board you can see for yourself.</li>
                <li>An opening on the ledger is proof of play, not of the score. No opening means the claim was typed without ever walking through the door — refuse it and say so.</li>
                <li>Points are the payout, not the score. A number can be real and still deserve less than the default; the reason belongs in the note.</li>
                <li>Refusing needs no note from the form, but a refusal that explains itself is the one that stops the same claim arriving again tomorrow.</li>
            </ul>
        </div>
    </section>
@endsection
