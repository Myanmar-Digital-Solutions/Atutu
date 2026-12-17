@extends('territory.layouts.app')

@section('title', 'My requests')
@section('heading', 'What I asked Atutu to change')
@section('subheading', 'A listing belongs to its shop, so an agent who spots a mistake files it here instead of editing it')

@php
    // A mini-app area has no contact details of its own, so the readout must not
    // claim it has blanks.
    $readout = $targetType === \App\Modules\Territory\Models\TerritoryChangeRequest::ENTITY_BUSINESS
        ? ['name' => 'Name', 'phone' => 'Phone', 'address' => 'Address', 'latitude' => 'Latitude', 'longitude' => 'Longitude']
        : ['name' => 'Name', 'latitude' => 'Latitude', 'longitude' => 'Longitude'];
@endphp

@section('content')
    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Open a request</h2>
                @if ($target)
                    <span class="badge is-blue">{{ $target->name }}</span>
                @else
                    <span class="badge is-gray">no record picked yet</span>
                @endif
            </div>
            <span class="cell-sub mono">{{ number_format($open) }} open</span>
        </div>

        @if ($target === null)
            <div class="panel-body">
                <p class="cell-sub">
                    Start from the record, not from here — that way the request carries what the record said at the
                    moment you were refused, and nobody has to describe it from memory.
                </p>
                <p class="cell-sub" style="margin-top:8px;">
                    <a href="{{ route('agent.territory') }}">My territory</a> lists what is filed in your ground, each row
                    with <em>Tell Atutu</em>. <a href="{{ route('agent.fence') }}">My fence</a> lists the ones the line
                    disagrees with. An area is yours too, if it sits under your territory:
                </p>
                <form class="filters" method="GET" action="{{ route('agent.requests') }}" style="margin-top:10px;">
                    <select class="input" name="area">
                        <option value="">Choose one of my areas</option>
                        @foreach ($areas as $area)
                            <option value="{{ $area->id }}">{{ $area->name }}</option>
                        @endforeach
                    </select>
                    <button class="btn" type="submit">Open</button>
                </form>
            </div>
        @else
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Record</label>
                        <div class="cell-main">{{ $target->name }}</div>
                        <div class="cell-sub">
                            @if ($targetType === \App\Modules\Territory\Models\TerritoryChangeRequest::ENTITY_BUSINESS)
                                {{ $target->area?->name ?? 'No area' }}
                                @if ($target->area?->geoDivision)
                                    · {{ $target->area->geoDivision->fullName() }}
                                @endif
                                @if ($target->trashed())
                                    <span class="badge is-gray">already removed</span>
                                @endif
                            @else
                                {{ $target->geoDivision?->fullName() ?? 'Not bridged to a territory yet' }}
                            @endif
                        </div>
                    </div>
                    <div class="field">
                        <label>What the record says now</label>
                        @foreach ($readout as $key => $label)
                            <div class="cell-sub">
                                <span class="mono">{{ $label }}</span> —
                                {{ filled($value = $target->getAttribute($key)) ? $value : 'blank' }}
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            <form method="POST" action="{{ route('agent.requests.store') }}">
                @csrf
                <input type="hidden" name="entity_type" value="{{ $targetType }}">
                <input type="hidden" name="entity_id" value="{{ $target->id }}">
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field">
                            <label>What you want done</label>
                            <select class="input" name="action" required>
                                @foreach (\App\Modules\Territory\Models\TerritoryChangeRequest::ACTION_LABELS as $value => $label)
                                    @if ($value !== \App\Modules\Territory\Models\TerritoryChangeRequest::ACTION_CREATE)
                                        <option value="{{ $value }}" @selected(old('action') === $value)>{{ $label }}</option>
                                    @endif
                                @endforeach
                            </select>
                            @error('action')<div class="cell-sub">{{ $message }}</div>@enderror
                        </div>
                        <div class="field">
                            <label>Why you could not do it</label>
                            <select class="input" name="reason_code" required>
                                @foreach ($reasons as $code => $reason)
                                    <option value="{{ $code }}" @selected(old('reason_code') === $code)>{{ $reason['label'] }}</option>
                                @endforeach
                            </select>
                            <div class="cell-sub">
                                Each one is a rule that really stops a representative — the queue is sorted by it, so
                                picking the honest one is what makes this findable.
                            </div>
                            @error('reason_code')<div class="cell-sub">{{ $message }}</div>@enderror
                        </div>
                        <div class="field" style="grid-column:1/-1;">
                            <label>Your reason</label>
                            <textarea class="input" name="note" rows="3" maxlength="500" required
                                      placeholder="What you saw, and what is right. An admin reads this before the record.">{{ old('note') }}</textarea>
                            @error('note')<div class="cell-sub">{{ $message }}</div>@enderror
                        </div>

                        @if ($targetType === \App\Modules\Territory\Models\TerritoryChangeRequest::ENTITY_BUSINESS)
                            <div class="field">
                                <label>Name, if wrong</label>
                                <input class="input" name="name" maxlength="180" value="{{ old('name') }}" placeholder="leave blank for no change">
                            </div>
                            <div class="field">
                                <label>Phone, if wrong</label>
                                <input class="input mono" name="phone" maxlength="40" value="{{ old('phone') }}" placeholder="leave blank for no change">
                            </div>
                            <div class="field" style="grid-column:1/-1;">
                                <label>Address, if wrong</label>
                                <input class="input" name="address" maxlength="500" value="{{ old('address') }}" placeholder="leave blank for no change">
                            </div>
                            <div class="field">
                                <label>Latitude, if wrong</label>
                                <input class="input" name="latitude" value="{{ old('latitude') }}" placeholder="16.8409">
                            </div>
                            <div class="field">
                                <label>Longitude, if wrong</label>
                                <input class="input" name="longitude" value="{{ old('longitude') }}" placeholder="96.1735">
                            </div>
                            <div class="field" style="grid-column:1/-1;">
                                <label>Move it into one of my areas</label>
                                <select class="input" name="area_id">
                                    <option value="">— not moving it —</option>
                                    @foreach ($areas as $area)
                                        <option value="{{ $area->id }}" @selected((int) old('area_id') === (int) $area->id)>
                                            {{ $area->name }}
                                        </option>
                                    @endforeach
                                </select>
                                <div class="cell-sub">Used when the ask is to bring a shop onto my ground.</div>
                            </div>
                        @else
                            <div class="field">
                                <label>Name, if wrong</label>
                                <input class="input" name="name" maxlength="180" value="{{ old('name') }}" placeholder="leave blank for no change">
                            </div>
                            <div class="field">
                                <label>Latitude, if wrong</label>
                                <input class="input" name="latitude" value="{{ old('latitude') }}" placeholder="16.8409">
                            </div>
                            <div class="field">
                                <label>Longitude, if wrong</label>
                                <input class="input" name="longitude" value="{{ old('longitude') }}" placeholder="96.1735">
                            </div>
                            <div class="field" style="grid-column:1/-1;">
                                <label>Bridge it to one of my territories</label>
                                <select class="input" name="geo_division_id">
                                    <option value="">— not moving it —</option>
                                    @foreach ($territories as $division)
                                        <option value="{{ $division->id }}" @selected((int) old('geo_division_id') === (int) $division->id)>
                                            {{ $division->name }}{{ $division->name_local ? ' — '.$division->name_local : '' }}
                                        </option>
                                    @endforeach
                                </select>
                                <div class="cell-sub">
                                    An area with no bridge is invisible to the territory ladder — this is how it gets onto it.
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
                <div class="panel-foot">
                    <button class="btn" type="submit">Send to Atutu</button>
                    <a class="btn btn-muted" href="{{ route('agent.requests') }}">Clear</a>
                    <span class="cell-sub">One open ask per record and action — wait for the answer before asking again.</span>
                </div>
            </form>
        @endif
    </section>

    @forelse ($rows as $request)
        @php
            $before = (array) ($request->condition_snapshot ?? []);
            $after = (array) ($request->proposed_payload ?? []);
            $asked = array_keys($after);
        @endphp
        <section class="panel">
            <div class="panel-head">
                <div class="panel-heading">
                    <h2 class="panel-title">{{ $request->subjectLabel() }}</h2>
                    <span class="badge is-gray">{{ $request->actionLabel() }}</span>
                    <span class="badge {{ $request->isPending() ? 'is-blue' : ($request->status === 'approved' ? 'is-green' : ($request->status === 'rejected' ? 'is-gray' : 'is-violet')) }}">
                        {{ $request->statusLabel() }}
                    </span>
                </div>
                <span class="cell-sub mono">#{{ $request->id }} · {{ $request->requested_at?->format('Y-m-d') }}</span>
            </div>

            <div class="panel-body">
                <div class="field">
                    <label>Why I could not do it myself</label>
                    <div class="cell-main">{{ $request->reasonLabel() }} — {{ $request->reasonLocal() }}</div>
                    <div class="cell-sub">{{ $request->reasonExplanation() }}</div>
                </div>

                <div class="form-grid" style="margin-top:12px;">
                    @if ($request->request_note)
                        <div class="field" style="grid-column:1/-1;">
                            <label>What I said</label>
                            <div class="cell-sub">{{ $request->request_note }}</div>
                        </div>
                    @endif
                    <div class="field" style="grid-column:1/-1;">
                        <label>What the record said when I asked</label>
                        <div class="cell-sub">{{ $request->condition_note ?: '—' }}</div>
                    </div>
                </div>

                @if ($asked !== [])
                    <div class="table-wrap" style="margin-top:12px;">
                        <table class="table">
                            <thead>
                            <tr>
                                <th>Field</th>
                                <th>Then</th>
                                <th>I asked for</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach ($asked as $field)
                                <tr>
                                    <td class="cell-sub mono">{{ $field }}</td>
                                    <td class="cell-sub">{{ $before[$field] ?? '—' }}</td>
                                    <td class="cell-sub"><span class="badge is-green">{{ $after[$field] }}</span></td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <div class="panel-foot">
                @if ($request->isPending())
                    <div class="cell-sub">
                        With Atutu since {{ $request->requested_at?->format('D, M j Y') ?? '—' }}. Nothing happens twice —
                        a second ask about the same record is refused until this one is answered.
                    </div>
                    <form method="POST" action="{{ route('agent.requests.withdraw', $request) }}">
                        @csrf
                        @method('PATCH')
                        <button class="btn btn-sm btn-muted" type="submit">Withdraw</button>
                    </form>
                @else
                    <div class="cell-sub">
                        {{ $request->decided_at?->format('D, M j Y') ?? '—' }}
                        @if ($request->decider)
                            · {{ $request->decider->displayName() }}
                        @endif
                        @if ($request->decision_note)
                            — {{ $request->decision_note }}
                        @endif
                        @if ($request->status === 'approved' && $request->applied_at === null)
                            <span class="badge is-violet">approved, waiting to be carried out</span>
                        @elseif ($request->applied_at)
                            · applied {{ $request->applied_at->format('D, M j Y') }}
                        @endif
                    </div>
                    @if ($request->status === 'needs_info')
                        <a class="btn btn-sm btn-muted" href="{{ route('agent.requests', $targetType === \App\Modules\Territory\Models\TerritoryChangeRequest::ENTITY_AREA ? ['area' => $request->entity_id] : ['business' => $request->entity_id]) }}">Ask again with the answer</a>
                    @endif
                @endif
            </div>
        </section>
    @empty
        <section class="panel">
            <div class="panel-body">
                <div class="empty">You have not asked for anything yet.</div>
            </div>
        </section>
    @endforelse
@endsection
