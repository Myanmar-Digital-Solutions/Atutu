@extends('territory.layouts.app')

@section('title', 'My book')
@section('heading', 'My book of merchants')
@section('subheading', 'What you are answerable for on '.$seat->territory?->fullName().' — yours to write, the listing stays the shop’s')

@section('content')
    <section class="panel" id="book-form">
        <div class="panel-head">
            <h2 class="panel-title">{{ $editing ? 'Edit this entry' : 'File a merchant' }}</h2>
            @if ($editing)
                <a class="btn btn-sm btn-muted" href="{{ route('agent.book') }}">New entry</a>
            @else
                <span class="badge is-gray">{{ count($suggested) }} on your ground not yet filed</span>
            @endif
        </div>

        <form method="POST" action="{{ $editing ? route('agent.book.update', $editing) : route('agent.book.store') }}">
            @csrf
            @if ($editing)
                @method('PATCH')
            @endif
            <div class="panel-body">
                <div class="form-grid">
                    @if ($editing)
                        <div class="field full">
                            <label>Merchant</label>
                            <div class="cell-main">{{ $editing->business?->name ?? 'Removed listing' }}</div>
                            <div class="cell-sub">{{ $editing->role }} · filed {{ $editing->since_at?->format('M j, Y') }}</div>
                        </div>
                    @else
                        <div class="field full">
                            <label>Merchant</label>
                            <select class="input" name="business_id" required>
                                <option value="">Choose a merchant…</option>
                                @foreach ($suggested as $option)
                                    <option value="{{ $option->id }}" @selected((int) old('business_id', $adding) === (int) $option->id)>
                                        {{ $option->name }}@if ($option->area) — {{ $option->area->name }}@endif
                                    </option>
                                @endforeach
                            </select>
                            @error('business_id')<div class="cell-sub">{{ $message }}</div>@enderror
                        </div>
                        <div class="field">
                            <label>Your role with them</label>
                            <select class="input" name="role" required>
                                @foreach (\App\Modules\Territory\Models\TerritoryBusinessLink::ROLE_LABELS as $value => $label)
                                    <option value="{{ $value }}" @selected(old('role', 'managed') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    <div class="field">
                        <label>Contact name</label>
                        <input class="input" name="contact_name" value="{{ old('contact_name', $editing?->contact_name) }}" maxlength="120">
                    </div>
                    <div class="field">
                        <label>Contact phone</label>
                        <input class="input" name="contact_phone" value="{{ old('contact_phone', $editing?->contact_phone) }}" maxlength="40" placeholder="09…">
                    </div>
                    <div class="field full">
                        <label>Note</label>
                        <textarea class="input" name="note" rows="3" maxlength="500">{{ old('note', $editing?->note) }}</textarea>
                    </div>
                    @if ($editing)
                        <div class="field">
                            <label>Status</label>
                            <select class="input" name="status">
                                @foreach (\App\Modules\Territory\Models\TerritoryBusinessLink::STATUSES as $value)
                                    <option value="{{ $value }}" @selected(old('status', $editing->status) === $value)>{{ ucfirst($value) }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">{{ $editing ? 'Save entry' : 'Add to my book' }}</button>
                @if ($editing)
                    <a class="btn btn-muted" href="{{ route('agent.book') }}">Cancel</a>
                @endif
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Filed by you</h2>
                <span class="badge is-gray">{{ number_format($links->total()) }}</span>
            </div>
            <form class="filters" method="GET" action="{{ route('agent.book') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Merchant name or phone">
                <select class="input" name="role">
                    <option value="">Any role</option>
                    @foreach (\App\Modules\Territory\Models\TerritoryBusinessLink::ROLE_LABELS as $value => $label)
                        <option value="{{ $value }}" @selected($role === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $role !== '')
                    <a class="btn btn-muted" href="{{ route('agent.book') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Merchant</th>
                    <th>Filed under</th>
                    <th>Role</th>
                    <th>Your contact</th>
                    <th>Note</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($links as $entry)
                    <tr>
                        <td>
                            <div class="tree-cell">
                                @if ($entry->business?->logo_url)
                                    <img class="thumb thumb-sm" src="{{ $entry->business->logo_url }}" alt="">
                                @else
                                    <span class="category-avatar">{{ mb_strtoupper(mb_substr((string) ($entry->business?->name ?? '?'), 0, 1)) }}</span>
                                @endif
                                <div class="tree-text">
                                    <div class="cell-main">{{ $entry->business?->name ?? 'Removed listing' }}</div>
                                    <div class="cell-sub mono">{{ $entry->business?->phone }}</div>
                                </div>
                            </div>
                        </td>
                        <td class="cell-sub">{{ $entry->territory?->name_local ?: $entry->territory?->name }}</td>
                        <td><span class="badge is-gray">{{ $entry->role }}</span></td>
                        <td>
                            <div class="cell-main">{{ $entry->contact_name ?: '—' }}</div>
                            <div class="cell-sub mono">{{ $entry->contact_phone }}</div>
                        </td>
                        <td class="cell-sub">{{ $entry->note ?: '—' }}</td>
                        <td>
                            <div class="row-actions">
                                <a class="btn btn-sm btn-muted" href="{{ route('agent.book', ['edit' => $entry->id]) }}#book-form">Edit</a>
                                <form method="POST" action="{{ route('agent.book.archive', $entry) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-muted" type="submit">Archive</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">No merchants filed yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $links])
    </section>
@endsection
