@extends('admin.layouts.app')

@section('title', 'Territory applications')
@section('heading', 'Territory')
@section('subheading', 'People who have asked to represent a township')

@section('content')
    @include('admin.territory.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Under review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Waiting on a decision</span>
        </div>
        <div class="stat">
            <span class="stat-label">Rejected</span>
            <span class="stat-value">{{ number_format($stats['rejected']) }}</span>
            <span class="stat-hint">Reason recorded for the applicant</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Appointed</span>
            <span class="stat-value">{{ number_format($stats['approved']) }}</span>
            <span class="stat-hint"><a href="{{ route('admin.territory.agents') }}">The roster</a></span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Unclaimed ground</span>
            <span class="stat-value">{{ number_format($stats['open_territories']) }}</span>
            <span class="stat-hint">Offered on the apply screen</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Decisions</h2>
                <span class="badge is-gray">{{ number_format($rows->count()) }}</span>
            </div>
            <span class="badge is-gray">Approving an application is the same appointment as naming someone from the roster</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Applicant</th>
                    <th>Territory</th>
                    <th>Hold asked for</th>
                    <th>Application</th>
                    <th>Status</th>
                    <th>Decision</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td>
                            <div class="tree-text">
                                <div class="cell-main">{{ $row->user?->displayName() ?? 'Deleted user' }}</div>
                                <div class="cell-sub mono">{{ $row->user?->phone ?? '—' }}</div>
                                @if ($row->user?->created_at)
                                    <div class="cell-sub">Member since {{ $row->user->created_at->format('Y-m-d') }}</div>
                                @endif
                            </div>
                        </td>
                        <td>
                            <div class="tree-text">
                                <div class="cell-main">{{ $row->territory?->name ?? '—' }}</div>
                                <div class="cell-sub">{{ $row->territory?->fullName() }}</div>
                            </div>
                        </td>
                        <td>
                            <span class="badge {{ $row->isExclusive() ? 'is-blue' : 'is-gray' }}">{{ ucfirst($row->kind) }}</span>
                            @if ($row->isExclusive())
                                <div class="cell-sub">Blocks a rival on this ground</div>
                            @endif
                        </td>
                        <td>
                            <div class="tree-text">
                                <div class="cell-sub">{{ $row->application_note ?: '—' }}</div>
                                @if ($row->requested_at)
                                    <div class="cell-sub mono">Asked {{ $row->requested_at->format('Y-m-d H:i') }}</div>
                                @endif
                            </div>
                        </td>
                        <td>
                            <span class="badge {{ $row->status === \App\Modules\Territory\Models\TerritoryAgent::STATUS_PENDING ? 'is-violet' : 'is-gray' }}">
                                {{ \App\Modules\Territory\Models\TerritoryAgent::STATUS_LABELS[$row->status] ?? $row->status }}
                            </span>
                            @if ($row->review_note)
                                <div class="cell-sub">{{ $row->review_note }}</div>
                            @endif
                            @if ($row->decided_at)
                                <div class="cell-sub mono">{{ $row->decider?->displayName() }} · {{ $row->decided_at->format('Y-m-d') }}</div>
                            @endif
                        </td>
                        <td>
                            <div class="row-actions">
                                @if ($row->status === \App\Modules\Territory\Models\TerritoryAgent::STATUS_PENDING)
                                    <form method="POST" action="{{ route('admin.territory.applications.approve', $row) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input class="input" type="date" name="expires_at" title="Leave empty for an open-ended appointment">
                                        <input class="input" name="note" maxlength="280" placeholder="Note for the applicant">
                                        <button class="btn btn-sm" type="submit">Approve</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.territory.applications.reject', $row) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input class="input" name="note" maxlength="280" placeholder="Why this was rejected" required>
                                        <button class="btn btn-sm btn-danger" type="submit">Reject</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('admin.territory.applications.approve', $row) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input class="input" name="note" maxlength="280" placeholder="Reconsidered because">
                                        <button class="btn btn-sm btn-muted" type="submit">Approve anyway</button>
                                    </form>
                                @endif
                            </div>
                            @error('note')<div class="cell-sub">{{ $message }}</div>@enderror
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">Nothing is waiting for a decision.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
