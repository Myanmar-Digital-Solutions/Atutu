@extends('admin.layouts.app')

@section('title', 'Content harvest')
@section('heading', 'Content harvest')
@section('subheading', 'What the internet offered, and what is waiting for an approval')

@section('content')
    @php
        $statusLabels = [
            \App\Modules\Harvest\Models\HarvestItem::STATUS_PENDING => 'Waiting for review',
            \App\Modules\Harvest\Models\HarvestItem::STATUS_APPROVED => 'Approved',
            \App\Modules\Harvest\Models\HarvestItem::STATUS_REJECTED => 'Rejected',
            \App\Modules\Harvest\Models\HarvestItem::STATUS_SKIPPED => 'Skipped',
            \App\Modules\Harvest\Models\HarvestItem::STATUS_FAILED => 'Failed to write',
        ];
        $statusBadges = [
            \App\Modules\Harvest\Models\HarvestItem::STATUS_PENDING => 'is-amber',
            \App\Modules\Harvest\Models\HarvestItem::STATUS_APPROVED => 'is-green',
            \App\Modules\Harvest\Models\HarvestItem::STATUS_REJECTED => 'is-gray',
            \App\Modules\Harvest\Models\HarvestItem::STATUS_SKIPPED => 'is-blue',
            \App\Modules\Harvest\Models\HarvestItem::STATUS_FAILED => 'is-red',
        ];
        $isQueue = $status === \App\Modules\Harvest\Models\HarvestItem::STATUS_PENDING;
    @endphp

    @include('admin.harvest.partials.tabs')
    @include('admin.harvest.partials.target-tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Waiting</span>
            <span class="stat-value">{{ number_format($counts['pending']) }}</span>
            <span class="stat-hint">Nothing is public until an approval</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Weak proposals</span>
            <span class="stat-value">{{ number_format($counts['weak']) }}</span>
            <span class="stat-hint">Below the confidence this target needs</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Approved</span>
            <span class="stat-value">{{ number_format($counts['approved']) }}</span>
            <span class="stat-hint">Written into the catalogue by hand here</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Rejected</span>
            <span class="stat-value">{{ number_format($counts['rejected']) }}</span>
            <span class="stat-hint">Refusals the source can offer again</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Unchanged</span>
            <span class="stat-value">{{ number_format($counts['skipped']) }}</span>
            <span class="stat-hint">Re-runs that found nothing new</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format($counts['failed']) }}</span>
            <span class="stat-hint">Could not be written — read the message</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Filters</h2>
            <span class="cell-sub">{{ number_format($items->total()) }} proposal(s) in this view</span>
            <a class="btn btn-sm" href="{{ route('admin.harvest.sources') }}">Manage sources</a>
        </div>
        <form method="GET" action="{{ route('admin.harvest.index') }}" class="filters panel-body">
            @if ($target !== '')
                <input type="hidden" name="target" value="{{ $target }}">
            @endif
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search a title or summary" maxlength="80">
            <select class="select" name="status">
                @foreach ($statuses as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ $statusLabels[$option] ?? ucfirst($option) }}</option>
                @endforeach
            </select>
            <button class="btn btn-primary" type="submit">Apply</button>
            <a class="btn" href="{{ route('admin.harvest.index') }}">Reset</a>
        </form>
    </section>

    <form method="POST" action="{{ route('admin.harvest.bulk') }}">
        @csrf

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">
                    {{ $target === '' ? 'Everything' : \App\Modules\Harvest\Support\HarvestTargets::label($target) }}
                    · {{ $statusLabels[$status] ?? $status }}
                </h2>
                <span class="cell-sub">
                    {{ $isQueue
                        ? 'Tick what is right, then approve in one go. An approval writes the catalogue row — nothing is public before it.'
                        : 'Decided proposals stay here so a later re-run can be compared with what you already said.' }}
                </span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            @if ($isQueue)
                                <th style="width:34px;">
                                    <input type="checkbox" aria-label="Select all on this page"
                                           onclick="document.querySelectorAll('[data-harvest-pick]').forEach(function (box) { box.checked = this.checked; }.bind(this));">
                                </th>
                            @endif
                            <th>Proposal</th>
                            <th>Source</th>
                            <th>What it says</th>
                            <th>Confidence</th>
                            <th>Provenance</th>
                            <th>Decided</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $item)
                            <tr>
                                @if ($isQueue)
                                    <td>
                                        <input type="checkbox" name="ids[]" value="{{ $item->id }}" aria-label="Select {{ $item->title }}">
                                    </td>
                                @endif
                                <td>
                                    <div class="cell-main">
                                        <a href="{{ route('admin.harvest.show', $item) }}">
                                            <strong>{{ $item->title ?: 'Untitled proposal' }}</strong>
                                        </a>
                                    </div>
                                    <div class="cell-sub">
                                        {{ $item->targetLabel() }} · {{ $item->actionLabel() }}
                                        @if ($item->summary !== '')
                                            · {{ $item->summary }}
                                        @endif
                                    </div>
                                </td>
                                <td>
                                    <div class="cell-main">{{ $item->source?->name ?? 'Deleted source' }}</div>
                                    <div class="cell-sub mono">{{ $item->external_id }}</div>
                                </td>
                                <td>
                                    @foreach ($item->preview() as $field => $value)
                                        <div class="cell-sub"><span class="mono">{{ $field }}</span> {{ $value }}</div>
                                    @endforeach
                                </td>
                                <td>
                                    <span class="badge is-{{ $item->confidenceTone() }}">{{ (int) $item->confidence }}%</span>
                                    @if ($item->isWeak())
                                        <span class="cell-sub">weak</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($item->source_url !== '')
                                        <a class="cell-sub" href="{{ $item->source_url }}" target="_blank" rel="noopener noreferrer">Open the source</a>
                                    @else
                                        <span class="cell-sub">no address recorded</span>
                                    @endif
                                    @if ($item->license !== '')
                                        <div class="cell-sub">{{ $item->license }}{{ $item->attribution !== '' ? ' · '.$item->attribution : '' }}</div>
                                    @endif
                                </td>
                                <td>
                                    <span class="badge {{ $statusBadges[$item->status] ?? 'is-gray' }}">{{ $item->statusLabel() }}</span>
                                    @if ($item->message !== '')
                                        <div class="cell-sub">{{ Str::limit($item->message, 90) }}</div>
                                    @endif
                                    @if ($item->reviewed_at !== null)
                                        <div class="cell-sub">{{ $item->reviewed_at->format('M j, H:i') }} · {{ $item->reviewer?->name ?? 'automatic' }}</div>
                                    @endif
                                </td>
                                <td><a class="btn btn-sm" href="{{ route('admin.harvest.show', $item) }}">Read</a></td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $isQueue ? 8 : 7 }}" class="empty">
                                    {{ $isQueue
                                        ? 'Nothing is waiting. Run a source, or enable the scheduler, and proposals appear here.'
                                        : 'No proposals match this view.' }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($items->count() > 0)
                <div class="panel-body">
                    @if ($isQueue)
                        <div class="pill-row">
                            <input class="input" type="text" name="reason" maxlength="255" placeholder="Why the ticked ones are wrong (only used by Reject)">
                            <button class="btn btn-primary" type="submit" name="action" value="approve"
                                    onclick="return confirm('Approve the ticked proposals and write them into the catalogue?');">
                                Approve ticked
                            </button>
                            <button class="btn" type="submit" name="action" value="reject"
                                    onclick="return confirm('Reject the ticked proposals? Give a reason first.');">
                                Reject ticked
                            </button>
                        </div>
                        @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                        @error('ids')<p class="field-error">{{ $message }}</p>@enderror
                    @endif
                    @include('admin.partials.pagination', ['paginator' => $items])
                </div>
            @endif
        </section>
    </form>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Feed sources</h2>
            <span class="cell-sub">Each one says what may be fetched, how often, and what happens when it changes its mind</span>
            <a class="btn btn-sm btn-primary" href="{{ route('admin.harvest.sources.create') }}">Add a source</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Source</th>
                        <th>Fills</th>
                        <th>Shape</th>
                        <th>Last run</th>
                        <th class="num">Waiting</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($sources as $source)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.harvest.sources.show', $source) }}">{{ $source->name }}</a></div>
                                <div class="cell-sub mono">{{ $source->slug }}</div>
                            </td>
                            <td>{{ \App\Modules\Harvest\Support\HarvestTargets::label((string) $source->target) }}</td>
                            <td><span class="badge is-gray">{{ $source->kindLabel() }}</span></td>
                            <td>
                                @if ($source->last_run_at !== null)
                                    <span class="cell-sub">{{ $source->last_run_at->format('M j, H:i') }}</span>
                                    <div class="badge {{ $source->last_status === 'ok' ? 'is-green' : ($source->last_status === 'partial' ? 'is-amber' : 'is-red') }}">
                                        {{ $source->last_status ?: 'unknown' }}
                                    </div>
                                @else
                                    <span class="badge is-gray">never run</span>
                                @endif
                            </td>
                            <td class="num">
                                @if ((int) $source->pending_count > 0)
                                    <span class="badge is-amber">{{ number_format((int) $source->pending_count) }}</span>
                                @else
                                    <span class="cell-sub">0</span>
                                @endif
                                <a class="btn btn-sm" href="{{ route('admin.harvest.sources.show', $source) }}">Open</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">
                                No sources yet. Add one and Atutu can start reading the internet for itself.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
