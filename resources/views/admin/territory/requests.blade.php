@extends('admin.layouts.app')

@section('title', 'Change requests')
@section('heading', 'What representatives asked for')
@section('subheading', 'Every action the platform refused, branched by the reason it refused it')

@section('content')
    @include('admin.territory.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Waiting</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">No decision yet</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">More information asked</span>
            <span class="stat-value">{{ number_format($stats['asking']) }}</span>
            <span class="stat-hint">Back with the representative</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Approved, not carried out</span>
            <span class="stat-value">{{ number_format($stats['to_carry']) }}</span>
            <span class="stat-hint">Removals wait for a second action</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Filed this week</span>
            <span class="stat-value">{{ number_format($stats['week']) }}</span>
            <span class="stat-hint">Since last week</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Queue</h2>
                <span class="badge is-gray">{{ number_format($rows->count()) }}</span>
            </div>
            <form class="filters" method="GET" action="{{ route('admin.territory.requests') }}">
                <select class="input" name="status">
                    <option value="">Any status</option>
                    @foreach (\App\Modules\Territory\Models\TerritoryChangeRequest::STATUS_LABELS as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <select class="input" name="reason">
                    <option value="">Any reason</option>
                    @foreach (\App\Modules\Territory\Models\TerritoryChangeRequest::REASONS as $code => $entry)
                        <option value="{{ $code }}" @selected($reason === $code)>
                            {{ $entry['label'] }}@if ($reasons[$code] ?? false) ({{ $reasons[$code] }})@endif
                        </option>
                    @endforeach
                </select>
                <select class="input" name="entity">
                    <option value="">Any record</option>
                    @foreach (\App\Modules\Territory\Models\TerritoryChangeRequest::ENTITIES as $value)
                        <option value="{{ $value }}" @selected($entity === $value)>{{ ucfirst(str_replace('_', ' ', $value)) }}</option>
                    @endforeach
                </select>
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Record name or person">
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== '' || $reason !== '' || $entity !== '')
                    <a class="btn btn-muted" href="{{ route('admin.territory.requests') }}">Reset</a>
                @endif
            </form>
        </div>
        <div class="panel-body">
            <p class="cell-sub">
                The reason is not a category the form invented — each one is the guard that actually stopped the
                write. Approving applies the change against the same rules the console uses; a removal is recorded
                here and carried out by a second click.
            </p>
        </div>
    </section>

    @forelse ($rows as $request)
        @php
            $before = (array) ($request->condition_snapshot ?? []);
            $after = (array) ($request->proposed_payload ?? []);
            $fields = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));
        @endphp
        <section class="panel">
            <div class="panel-head">
                <div class="panel-heading">
                    <h2 class="panel-title">{{ $request->subjectLabel() }}</h2>
                    <span class="badge is-gray">{{ $request->actionLabel() }}</span>
                    <span class="badge {{ $request->status === 'pending' ? 'is-blue' : ($request->status === 'approved' ? 'is-green' : ($request->status === 'rejected' ? 'is-gray' : 'is-violet')) }}">
                        {{ $request->statusLabel() }}
                    </span>
                    @if ($request->status === 'approved' && $request->applied_at === null)
                        <span class="badge is-violet">awaits carry-out</span>
                    @endif
                </div>
                <span class="cell-sub mono">#{{ $request->id }} · {{ $request->requested_at?->format('Y-m-d H:i') }}</span>
            </div>

            <div class="panel-body">
                <div class="field">
                    <label>Why they were stopped</label>
                    <div class="cell-main">{{ $request->reasonLabel() }} — {{ $request->reasonLocal() }}</div>
                    <div class="cell-sub">{{ $request->reasonExplanation() }}</div>
                </div>

                <div class="form-grid" style="margin-top:12px;">
                    <div class="field">
                        <label>Filed by</label>
                        <div class="cell-main">{{ $request->user?->displayName() ?? 'Deleted account' }}</div>
                        <div class="cell-sub">
                            {{ $request->territory?->fullName() ?? ($request->agent?->territory?->fullName() ?? 'no territory recorded') }}
                        </div>
                    </div>
                    <div class="field">
                        <label>Circumstances at the time</label>
                        <div class="cell-sub">{{ $request->condition_note ?: '—' }}</div>
                    </div>
                    @if ($request->request_note)
                        <div class="field" style="grid-column:1/-1;">
                            <label>Their reason</label>
                            <div class="cell-sub">{{ $request->request_note }}</div>
                        </div>
                    @endif
                </div>

                @if ($fields !== [])
                    <div class="table-wrap" style="margin-top:12px;">
                        <table class="table">
                            <thead>
                            <tr>
                                <th>Field</th>
                                <th>Now</th>
                                <th>Asked for</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach ($fields as $field)
                                <tr>
                                    <td class="cell-sub mono">{{ $field }}</td>
                                    <td class="cell-sub">{{ $before[$field] ?? '—' }}</td>
                                    <td class="cell-sub">
                                        @if (array_key_exists($field, $after))
                                            <span class="badge is-green">{{ $after[$field] }}</span>
                                        @else
                                            <span class="cell-sub">not changed</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

            </div>

            <div class="panel-foot">
                @if ($request->isPending())
                    <form method="POST" action="{{ route('admin.territory.requests.decide', $request) }}" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
                        @csrf
                        @method('PATCH')
                        <div class="field" style="flex:1 1 320px;margin:0;">
                            <label>Note to the representative</label>
                            <input class="input" name="note" maxlength="500" placeholder="Required to refuse; explain what would make this a yes.">
                        </div>
                        <button class="btn" type="submit" name="decision" value="approved">Approve</button>
                        <button class="btn btn-muted" type="submit" name="decision" value="needs_info">Ask for more</button>
                        <button class="btn btn-muted" type="submit" name="decision" value="rejected">Refuse</button>
                    </form>
                @elseif ($request->status === 'approved' && $request->applied_at === null)
                    <form method="POST" action="{{ route('admin.territory.requests.carry', $request) }}" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;"
                          onsubmit="return confirm('Carry this out now? The record change cannot be undone from this screen.');">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="confirm" value="yes">
                        <div class="field" style="flex:1 1 320px;margin:0;">
                            <label>Carry-out note</label>
                            <input class="input" name="note" maxlength="500" placeholder="Optional — what an admin did beside this decision.">
                        </div>
                        <button class="btn" type="submit">Carry out {{ strtolower($request->actionLabel()) }}</button>
                    </form>
                @else
                    <div class="cell-sub">
                        {{ $request->decided_at?->format('Y-m-d H:i') ?? '—' }} · {{ $request->decider?->displayName() ?? 'no name on file' }}
                        @if ($request->decision_note)
                            — {{ $request->decision_note }}
                        @endif
                        @if ($request->applied_at)
                            · applied {{ $request->applied_at->format('Y-m-d H:i') }}
                        @endif
                    </div>
                @endif
            </div>
        </section>
    @empty
        <section class="panel">
            <div class="panel-body">
                <div class="empty">Nothing is waiting under this filter.</div>
            </div>
        </section>
    @endforelse
@endsection
