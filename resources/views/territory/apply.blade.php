@extends('territory.layouts.app')

@section('title', 'Ask for a territory')
@section('heading', 'Represent Atutu in your township')
@section('subheading', 'တိုင်းဒေသကြီး / ပြည်နယ် → ခရိုင် → မြို့နယ် — one exclusive representative per territory, confirmed by Atutu')

@section('content')
    @if ($mine->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Your requests and appointments</h2>
                <span class="badge is-gray">{{ number_format($mine->count()) }}</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr><th>Territory</th><th>Held as</th><th>Status</th><th>Decided</th><th>Reason</th></tr>
                    </thead>
                    <tbody>
                    @foreach ($mine as $entry)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $entry->territory?->name ?? 'Removed territory' }}</div>
                                <div class="cell-sub">{{ $entry->territory?->name_local }}</div>
                            </td>
                            <td><span class="badge {{ $entry->isExclusive() ? 'is-green' : 'is-gray' }}">{{ $entry->kind }}</span></td>
                            <td>
                                <span class="badge {{ match ($entry->status) {
                                    \App\Modules\Territory\Models\TerritoryAgent::STATUS_ACTIVE => 'is-green',
                                    \App\Modules\Territory\Models\TerritoryAgent::STATUS_PENDING => 'is-blue',
                                    \App\Modules\Territory\Models\TerritoryAgent::STATUS_REJECTED => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ \App\Modules\Territory\Models\TerritoryAgent::STATUS_LABELS[$entry->status] ?? $entry->status }}</span>
                            </td>
                            <td class="cell-sub">{{ $entry->decided_at?->format('M j, Y') ?? '—' }}</td>
                            <td class="cell-sub">{{ $entry->review_note ?: '—' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if ($mine->where('status', \App\Modules\Territory\Models\TerritoryAgent::STATUS_ACTIVE)->isNotEmpty())
                <div class="panel-foot">
                    <a class="btn" href="{{ route('agent.home') }}">Open your console</a>
                </div>
            @endif
        </section>
    @endif

    <section class="panel" id="apply-form">
        <div class="panel-head">
            <h2 class="panel-title">Ask for ground</h2>
            <span class="badge is-gray">{{ number_format(count($open)) }} territories open</span>
        </div>
        <form method="POST" action="{{ route('agent.apply.store') }}">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field full">
                        <label>Which territory</label>
                        <select class="input" name="territory_id" required>
                            <option value="">Choose a township, district, region or state…</option>
                            @foreach ($open as $option)
                                <option value="{{ $option->id }}" @selected((int) old('territory_id', $selected) === (int) $option->id)>
                                    {{ $option->name }}@if ($option->name_local) — {{ $option->name_local }}@endif
                                    ({{ $option->levelLabel() }}@if ($option->parent) · {{ $option->parent->name }}@endif)
                                </option>
                            @endforeach
                        </select>
                        @error('territory_id')<div class="cell-sub">{{ $message }}</div>@enderror
                        <div class="cell-sub">
                            Townships already promised to another exclusive representative are not listed. An associate
                            request is allowed beside an exclusive holder — say why in the note.
                        </div>
                    </div>
                    <div class="field">
                        <label>How you want to hold it</label>
                        <select class="input" name="kind">
                            <option value="exclusive" @selected(old('kind', 'exclusive') === 'exclusive')>Exclusive (အပိုင်စား)</option>
                            <option value="associate" @selected(old('kind') === 'associate')>Associate (shared)</option>
                        </select>
                    </div>
                    <div class="field full">
                        <label>Why you, and what you already do there</label>
                        <textarea class="input" name="note" rows="4" maxlength="280" required
                                  placeholder="Shops you already work with, how long you have been there, how you will verify listings…">{{ old('note') }}</textarea>
                        @error('note')<div class="cell-sub">{{ $message }}</div>@enderror
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">Send to Atutu for review</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Search the ladder</h2>
        </div>
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('agent.apply') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Township in English or မြန်မာ">
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('agent.apply') }}">Reset</a>
                @endif
            </form>
        </div>
    </section>
@endsection
