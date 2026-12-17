@extends('admin.layouts.app')

@section('title', 'Harvest proposal #'.$item->id)
@section('heading', $item->title ?: 'Untitled proposal')
@section('subheading', $item->targetLabel().' · '.$item->actionLabel().' · offered by '.($item->source?->name ?? 'a deleted source'))

@section('content')
    @php
        $target = \App\Modules\Harvest\Support\HarvestTargets::get((string) $item->target);
        $adminRoute = $target['admin_route'] ?? null;
    @endphp

    @include('admin.harvest.partials.tabs')

    <div class="pill-row" style="margin-bottom:16px;">
        <span class="badge is-gray">{{ $item->targetLabel() }}</span>
        <span class="badge {{ $item->action === \App\Modules\Harvest\Models\HarvestItem::ACTION_UPDATE ? 'is-violet' : 'is-blue' }}">
            {{ $item->actionLabel() }}
            @if ($item->action === \App\Modules\Harvest\Models\HarvestItem::ACTION_UPDATE)
                #{{ $item->existing_id }}
            @endif
        </span>
        <span class="badge is-{{ $item->confidenceTone() }}">confidence {{ (int) $item->confidence }}%</span>
        @if ($item->isWeak())
            <span class="badge is-red">below this target's bar</span>
        @endif
        <span class="badge {{ $item->status === 'pending' ? 'is-amber' : ($item->status === 'approved' ? 'is-green' : 'is-gray') }}">
            {{ $item->statusLabel() }}
        </span>
        @if ($item->reviewed_at !== null)
            <span class="cell-sub">decided {{ $item->reviewed_at->format('M j, Y H:i') }} by {{ $item->reviewer?->name ?? 'the scheduler' }}</span>
        @endif
        <a class="btn btn-sm" href="{{ route('admin.harvest.index', ['target' => $item->target]) }}">Back to the queue</a>
    </div>

    @if ($item->isWeak())
        <div class="panel">
            <div class="panel-body">
                <strong>This proposal is thin.</strong>
                <span class="cell-sub">
                    The source named {{ (int) $item->confidence }}% of what a {{ $item->targetLabel() }} row usually needs.
                    Read every field below before approving — a wrong phone number or kickoff time is a member's bad day.
                </span>
            </div>
        </div>
    @endif

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">What an approval writes</h2>
                <span class="cell-sub">Exactly these columns, nothing else — ratings, earnings and featured flags stay with the module</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        @forelse ($item->fieldList() as $field => $value)
                            <tr>
                                <td style="width:220px;"><span class="mono cell-sub">{{ $field }}</span></td>
                                <td>{{ $value }}</td>
                            </tr>
                        @empty
                            <tr><td class="empty">This proposal carries no fields.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <div>
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Decision</h2>
                    <span class="cell-sub">
                        {{ $item->status === \App\Modules\Harvest\Models\HarvestItem::STATUS_PENDING
                            ? 'An approval creates or updates the row here and now; a rejection leaves the catalogue untouched.'
                            : 'Already decided. Re-review is done in the module the row belongs to.' }}
                    </span>
                </div>
                <div class="panel-body">
                    @if ($item->message !== '')
                        <p class="cell-sub">{{ $item->message }}</p>
                    @endif

                    @if ($item->status === \App\Modules\Harvest\Models\HarvestItem::STATUS_PENDING)
                        <form method="POST" action="{{ route('admin.harvest.approve', $item) }}" style="margin-bottom:12px;">
                            @csrf
                            <button class="btn btn-primary" type="submit"
                                    onclick="return confirm('Approve this and write it into {{ $item->targetLabel() }}? A member can see it straight away.');">
                                {{ $item->action === \App\Modules\Harvest\Models\HarvestItem::ACTION_UPDATE ? 'Approve the change' : 'Approve and publish' }}
                            </button>
                            @if ($adminRoute !== null && Route::has($adminRoute))
                                <a class="btn" href="{{ route($adminRoute) }}">See the {{ $item->targetLabel() }} list</a>
                            @endif
                        </form>

                        <details>
                            <summary class="cell-sub">Reject this proposal</summary>
                            <form method="POST" action="{{ route('admin.harvest.reject', $item) }}" style="margin-top:10px;">
                                @csrf
                                <div class="field">
                                    <label for="reason">Why it is not usable</label>
                                    <input @class(['input', 'is-invalid' => $errors->has('reason')])
                                           id="reason" type="text" name="reason" maxlength="255" required
                                           value="{{ old('reason') }}"
                                           placeholder="Wrong town, closed business, feed is stale">
                                    @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                                </div>
                                <button class="btn" type="submit">Reject</button>
                            </form>
                        </details>
                    @elseif ($item->status === \App\Modules\Harvest\Models\HarvestItem::STATUS_REJECTED)
                        <p class="cell-sub">Rejected: {{ $item->rejection_reason ?: 'no reason given' }}</p>
                    @endif

                    @if ($item->status === \App\Modules\Harvest\Models\HarvestItem::STATUS_APPROVED && $subject !== null)
                        <p class="cell-sub">
                            Written as <span class="mono">{{ class_basename($subject) }}</span>
                            #{{ $subject->getKey() }}.
                            @if ($adminRoute !== null && Route::has($adminRoute))
                                <a href="{{ route($adminRoute) }}">Open the list</a>
                            @endif
                        </p>
                    @endif
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Where it came from</h2>
                    <span class="cell-sub">Licensing travels with the row so a member can be told who made it</span>
                </div>
                <div class="table-wrap">
                    <table class="table">
                        <tbody>
                            @foreach ($item->provenance() as $label => $value)
                                <tr>
                                    <td style="width:130px;"><span class="mono cell-sub">{{ $label }}</span></td>
                                    <td>
                                        @if ($label === 'url')
                                            <a href="{{ $value }}" target="_blank" rel="noopener noreferrer" class="mono">{{ Str::limit($value, 70) }}</a>
                                        @else
                                            {{ $value }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            <tr>
                                <td><span class="mono cell-sub">external id</span></td>
                                <td class="mono">{{ $item->external_id }}</td>
                            </tr>
                            <tr>
                                <td><span class="mono cell-sub">source kind</span></td>
                                <td>{{ $item->source?->kindLabel() ?? '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">The same thing, earlier</h2>
            <span class="cell-sub">Every proposal this source already offered for {{ $item->external_id }} — superseded ones are why a re-run is safe</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Proposal</th>
                        <th>Offered</th>
                        <th>Status</th>
                        <th>Note</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($history as $earlier)
                        <tr>
                            <td><a href="{{ route('admin.harvest.show', $earlier) }}">#{{ $earlier->id }}</a> <span class="cell-sub">{{ $earlier->title }}</span></td>
                            <td class="cell-sub">{{ $earlier->created_at?->format('M j, Y H:i') }}</td>
                            <td><span class="badge is-gray">{{ $earlier->statusLabel() }}</span></td>
                            <td class="cell-sub">{{ Str::limit($earlier->message ?: $earlier->rejection_reason, 120) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="empty">First time this source has offered it.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <details class="panel">
        <summary class="panel-head" style="cursor:pointer;">
            <h2 class="panel-title">Raw slice from the source</h2>
        </summary>
        <div class="panel-body">
            <pre class="mono" style="overflow-x:auto; white-space:pre-wrap; margin:0;">{{ $item->rawJson() }}</pre>
        </div>
    </details>
@endsection
