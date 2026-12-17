@extends('admin.layouts.app')

@section('title', $source->name)
@section('heading', $source->name)
@section('subheading', $source->targetLabel().' · read as '.$source->kindLabel().' · '.$source->onChangeLabel())

@section('content')
    @include('admin.harvest.partials.tabs')

    <div class="pill-row" style="margin-bottom:16px;">
        <span class="badge {{ $source->enabled ? 'is-green' : 'is-gray' }}">{{ $source->enabled ? 'Enabled' : 'Paused' }}</span>
        <span class="badge is-blue">runs {{ ucfirst((string) $source->schedule) }}</span>
        <span class="badge is-violet">{{ $source->rowsPerRun() }} rows per run</span>
        <span class="badge {{ $source->review_required ? 'is-amber' : 'is-red' }}">
            {{ $source->review_required ? 'admin approval needed' : 'writes without review' }}
        </span>
        <a class="btn btn-sm" href="{{ route('admin.harvest.sources.edit', $source) }}">Edit</a>
        <a class="btn btn-sm" href="{{ route('admin.harvest.index', ['target' => $source->target]) }}">Queue for this catalogue</a>
    </div>

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Waiting</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">This source's proposals to decide</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Approved</span>
            <span class="stat-value">{{ number_format($stats['approved']) }}</span>
            <span class="stat-hint">Rows it got written</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Rejected</span>
            <span class="stat-value">{{ number_format($stats['rejected']) }}</span>
            <span class="stat-hint">What you said no to</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Unchanged or failed</span>
            <span class="stat-value">{{ number_format($stats['skipped']) }}</span>
            <span class="stat-hint">Nothing new, or nothing writable</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Offered in total</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Every row this source has ever proposed</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">What it reads</h2>
                <span class="cell-sub">The whole fetch description — an operator can answer "where did this come from" from this panel</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr>
                            <td style="width:150px;"><span class="mono cell-sub">url</span></td>
                            <td>
                                @if ($source->url !== null && $source->url !== '')
                                    <a class="mono" href="{{ $source->url }}" target="_blank" rel="noopener noreferrer">{{ Str::limit($source->url, 80) }}</a>
                                @else
                                    <span class="cell-sub">the shape's default host</span>
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td><span class="mono cell-sub">hosts</span></td>
                            <td class="mono cell-sub">{{ implode(', ', $source->allowedHosts()) ?: '—' }}</td>
                        </tr>
                        <tr>
                            <td><span class="mono cell-sub">params</span></td>
                            <td class="mono cell-sub">{{ $source->params === null ? '—' : json_encode($source->params, JSON_UNESCAPED_SLASHES) }}</td>
                        </tr>
                        <tr>
                            <td><span class="mono cell-sub">last run</span></td>
                            <td>
                                @if ($source->last_run_at !== null)
                                    <span class="badge {{ $source->last_status === 'ok' ? 'is-green' : ($source->last_status === 'partial' ? 'is-amber' : 'is-red') }}">
                                        {{ $source->last_status ?: 'unknown' }}
                                    </span>
                                    <span class="cell-sub">{{ $source->last_run_at->format('M j, Y H:i') }}</span>
                                    <div class="cell-sub mono">{{ json_encode($source->last_counts ?? [], JSON_UNESCAPED_SLASHES) }}</div>
                                @else
                                    <span class="cell-sub">never run</span>
                                @endif
                            </td>
                        </tr>
                        @if ($source->last_error !== null && $source->last_error !== '')
                            <tr>
                                <td><span class="mono cell-sub">last error</span></td>
                                <td><span class="badge is-red">failed</span> <span class="cell-sub">{{ $source->last_error }}</span></td>
                            </tr>
                        @endif
                        @if ($source->notes !== null && $source->notes !== '')
                            <tr>
                                <td><span class="mono cell-sub">notes</span></td>
                                <td>{{ $source->notes }}</td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>

            @if ($source->query !== null && $source->query !== '')
                <details class="panel-body">
                    <summary class="cell-sub" style="cursor:pointer;">The query or file path it sends</summary>
                    <pre class="mono" style="overflow-x:auto; white-space:pre-wrap; margin:8px 0 0;">{{ $source->query }}</pre>
                </details>
            @endif
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Run it</h2>
                <span class="cell-sub">Fetching is safe: an offer becomes a proposal here, never a published row</span>
            </div>
            <div class="panel-body">
                <form method="POST" action="{{ route('admin.harvest.sources.run', $source) }}" style="margin-bottom:10px;">
                    @csrf
                    <button class="btn btn-primary" type="submit">Run now</button>
                    <span class="cell-sub">Reads up to {{ $source->rowsPerRun() }} rows and queues what is new.</span>
                </form>

                <form method="POST" action="{{ route('admin.harvest.sources.toggle', $source) }}" style="margin-bottom:10px;">
                    @csrf
                    <button class="btn" type="submit">{{ $source->enabled ? 'Pause this source' : 'Enable this source' }}</button>
                </form>

                <form method="POST" action="{{ route('admin.harvest.sources.destroy', $source) }}">
                    @csrf
                    @method('DELETE')
                    <button class="btn" type="submit"
                            onclick="return confirm('Remove {{ $source->name }}? Proposal history goes with it; published rows stay. Any waiting proposal must be rejected first.');">
                        Remove the source
                    </button>
                    <span class="cell-sub">Refuses while {{ number_format($stats['pending']) }} proposal(s) are still waiting.</span>
                </form>

                <p class="cell-sub" style="margin-top:12px;">
                    On the command line, <span class="mono">php artisan harvest:run --due</span> does the same for every source that is
                    due, and <span class="mono">--dry-run</span> reports what it would queue without queueing it.
                </p>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Latest proposals</h2>
            <span class="cell-sub">Newest thirty of {{ number_format($stats['total']) }} — open one to read what it would write</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Proposal</th>
                        <th>Offered</th>
                        <th>Confidence</th>
                        <th>Status</th>
                        <th>Note</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($source->items as $item)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $item->title ?: 'Untitled' }}</div>
                                <div class="cell-sub mono">{{ $item->external_id }}</div>
                            </td>
                            <td class="cell-sub">{{ $item->created_at?->format('M j, H:i') }}</td>
                            <td><span class="badge is-{{ $item->confidenceTone() }}">{{ (int) $item->confidence }}%</span></td>
                            <td>
                                <span class="badge {{ $item->status === 'approved' ? 'is-green' : ($item->status === 'failed' ? 'is-red' : ($item->status === 'pending' ? 'is-amber' : 'is-gray')) }}">
                                    {{ $item->statusLabel() }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ Str::limit($item->message ?: $item->rejection_reason, 90) }}</td>
                            <td><a class="btn btn-sm" href="{{ route('admin.harvest.show', $item) }}">Read</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty">This source has not offered anything yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
