@extends('admin.layouts.app')

@section('title', 'Harvest sources')
@section('heading', 'Harvest sources')
@section('subheading', 'Which places the platform reads from, how often, and what it may change')

@section('content')
    @include('admin.harvest.partials.tabs')

    <div class="panel">
        <div class="panel-head">
            <h2 class="panel-title">How to read this page</h2>
            <span class="cell-sub">
                A source only ever describes a fetch: which shape to read, which hosts may be talked to, and what to do when something
                it already supplied moves. Nothing a source offers is public until an approval here
                <a href="{{ route('admin.harvest.index') }}">in the queue</a>.
            </span>
            <a class="btn btn-sm btn-primary" href="{{ route('admin.harvest.sources.create') }}">Add a source</a>
        </div>
        <div class="panel-body">
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Source</th>
                            <th>Fills</th>
                            <th>Shape</th>
                            <th>Every</th>
                            <th>When it changes something published</th>
                            <th>State</th>
                            <th>Last run</th>
                            <th class="num">Waiting</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($sources as $source)
                            <tr>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.harvest.sources.show', $source) }}"><strong>{{ $source->name }}</strong></a></div>
                                    <div class="cell-sub mono">{{ $source->slug }}</div>
                                </td>
                                <td>
                                    <a href="{{ route('admin.harvest.index', ['target' => $source->target]) }}">{{ $source->targetLabel() }}</a>
                                    @if (! \App\Modules\Harvest\Support\HarvestTargets::isEnabled((string) $source->target))
                                        <div class="badge is-red">target module off</div>
                                    @endif
                                </td>
                                <td><span class="badge is-gray">{{ $source->kindLabel() }}</span></td>
                                <td class="cell-sub">{{ ucfirst((string) $source->schedule) }}</td>
                                <td class="cell-sub">{{ $source->onChangeLabel() }}</td>
                                <td>
                                    <span class="badge {{ $source->enabled ? 'is-green' : 'is-gray' }}">{{ $source->enabled ? 'Enabled' : 'Paused' }}</span>
                                    @if (! $source->review_required)
                                        <div class="cell-sub">no review needed</div>
                                    @endif
                                </td>
                                <td>
                                    @if ($source->last_run_at !== null)
                                        <span class="badge {{ $source->last_status === 'ok' ? 'is-green' : ($source->last_status === 'partial' ? 'is-amber' : 'is-red') }}">
                                            {{ $source->last_status ?: 'unknown' }}
                                        </span>
                                        <div class="cell-sub">{{ $source->last_run_at->format('M j, H:i') }}</div>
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
                                </td>
                                <td>
                                    <a class="btn btn-sm" href="{{ route('admin.harvest.sources.show', $source) }}">Open</a>
                                    <a class="btn btn-sm" href="{{ route('admin.harvest.sources.edit', $source) }}">Edit</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="empty">
                                    No sources yet. Add one — a feed of a shape Atutu already reads is configuration, not a deploy.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
