@extends('admin.layouts.app')

@section('title', 'Report #'.$report->id)
@section('heading', 'Reports')
@section('subheading', 'Report #'.$report->id.' · '.ucfirst($report->category).' · submitted '.$report->created_at?->format('M j, Y H:i'))

@section('content')
    @include('admin.reports.partials.tabs', ['activeStatus' => $report->status])

    <div class="stat-grid">
        <div class="stat {{ $report->status === 'resolved' ? 'is-green' : ($report->status === 'dismissed' ? 'is-violet' : ($report->status === 'reviewing' ? 'is-blue' : 'is-amber')) }}">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ ucfirst($report->status) }}</span>
            <span class="stat-hint">{{ $report->reviewed_at ? 'Reviewed '.$report->reviewed_at->format('M j, Y') : 'Awaiting decision' }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Category</span>
            <span class="stat-value">{{ ucfirst(str_replace('_', ' ', $report->category)) }}</span>
            <span class="stat-hint">{{ class_basename($report->reportable_type) }} #{{ $report->reportable_id }}</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Related reports</span>
            <span class="stat-value">{{ number_format($relatedReports->count()) }}</span>
            <span class="stat-hint">Same target</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Reporter history</span>
            <span class="stat-value">{{ number_format($reporterHistory->count()) }}</span>
            <span class="stat-hint">{{ $reporterHistory->isEmpty() ? 'First report' : 'Previous reports' }}</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Report</h2>
                <span class="badge {{ $report->status === 'resolved' ? 'is-green' : ($report->status === 'dismissed' ? 'is-violet' : ($report->status === 'reviewing' ? 'is-blue' : 'is-amber')) }}">
                    {{ ucfirst($report->status) }}
                </span>
            </div>
            <div class="detail-grid">
                <div>
                    <div class="detail-label">Category</div>
                    <div class="detail-value">{{ ucfirst($report->category) }}</div>
                </div>
                <div>
                    <div class="detail-label">Reporter</div>
                    <div class="detail-value">
                        @if ($report->reporter)
                            <a href="{{ route('admin.users.show', $report->reporter_id) }}">{{ $report->reporter->displayName() }}</a>
                        @else
                            Deleted member
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Target</div>
                    <div class="detail-value">{{ class_basename($report->reportable_type) }} #{{ $report->reportable_id }}</div>
                </div>
                <div>
                    <div class="detail-label">Reviewed by</div>
                    <div class="detail-value">{{ $report->reviewer?->displayName() ?? 'Not reviewed' }}</div>
                </div>
                <div>
                    <div class="detail-label">Reviewed at</div>
                    <div class="detail-value">{{ $report->reviewed_at?->format('M j, Y H:i') ?? '—' }}</div>
                </div>
            </div>
            <div style="padding: 0 22px 20px;">
                <div class="detail-label">Description</div>
                <div class="cell-sub" style="margin-top: 4px; white-space: pre-wrap;">{{ $report->description ?: 'No description provided.' }}</div>
            </div>
            @if ($report->resolution_note)
                <div style="padding: 0 22px 20px;">
                    <div class="detail-label">Resolution note</div>
                    <div class="cell-sub" style="margin-top: 4px; white-space: pre-wrap;">{{ $report->resolution_note }}</div>
                </div>
            @endif
            <div class="form-actions">
                <a class="btn" href="{{ route('admin.reports.index') }}">Back to reports</a>
                @if ($report->status === 'open')
                    <form method="POST" action="{{ route('admin.reports.reviewing', $report) }}">
                        @csrf
                        <button class="btn btn-primary" type="submit">Start review</button>
                    </form>
                @endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Reported content</h2>
            </div>
            <div class="panel-body">
                @php($target = $report->reportable)
                @if ($target instanceof \App\Modules\Users\Models\User)
                    <div class="profile-id">
                        <x-admin-avatar :user="$target" size="lg" />
                        <div>
                            <div class="profile-name">{{ $target->displayName() }}</div>
                            <div class="profile-sub mono">{{ $target->phone }}</div>
                        </div>
                    </div>
                    <div class="form-actions" style="padding: 16px 0 0;">
                        <a class="btn" href="{{ route('admin.users.show', $target) }}">Open user profile</a>
                    </div>
                @elseif ($target instanceof \App\Modules\Moments\Models\Moment)
                    @if ($target->media_path)
                        <img class="thumb-lg" src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($target->media_path) }}" alt="">
                    @endif
                    <p style="white-space: pre-wrap;">{{ $target->body ?: 'No caption.' }}</p>
                    <div class="form-actions" style="padding: 0;">
                        <a class="btn" href="{{ route('admin.moments.show', $target->id) }}">Review moment</a>
                    </div>
                @elseif ($target instanceof \App\Modules\Chat\Models\Message)
                    <div class="cell-main">{{ $target->sender?->displayName() ?? 'Unknown sender' }} · {{ $target->created_at?->format('M j, Y H:i') }}</div>
                    <div class="notice" style="margin-top: 10px; white-space: pre-wrap;">{{ $target->body ?: '[attachment]' }}</div>
                    <div class="form-actions" style="padding: 16px 0 0;">
                        <a class="btn" href="{{ route('admin.conversations.show', $target->conversation_id) }}">Open conversation</a>
                    </div>
                @elseif ($target instanceof \App\Modules\Chat\Models\Conversation)
                    <div class="cell-main">Conversation #{{ $target->id }}</div>
                    <div class="form-actions" style="padding: 16px 0 0;">
                        <a class="btn" href="{{ route('admin.conversations.show', $target) }}">Open conversation</a>
                    </div>
                @else
                    <div class="empty">The reported content no longer exists.</div>
                @endif
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Other reports on this target</h2>
                <span class="badge is-gray">{{ number_format($relatedReports->count()) }}</span>
            </div>
            <div class="panel-body flush">
                @forelse ($relatedReports as $related)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">
                                <a href="{{ route('admin.reports.show', $related) }}">#{{ $related->id }}</a>
                                · {{ ucfirst(str_replace('_', ' ', $related->category)) }}
                                <span class="badge {{ $related->status === 'resolved' ? 'is-green' : ($related->status === 'dismissed' ? 'is-violet' : 'is-amber') }} tiny">{{ $related->status }}</span>
                            </div>
                            <div class="cell-sub">{{ $related->reporter?->displayName() ?? 'Deleted member' }} · {{ $related->created_at?->format('M j, Y') }}</div>
                        </div>
                        <a class="btn btn-sm" href="{{ route('admin.reports.show', $related) }}">Open</a>
                    </div>
                @empty
                    <div class="empty">No duplicate reports for this target.</div>
                @endforelse
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Reporter history</h2>
                <span class="badge is-gray">{{ number_format($reporterHistory->count()) }}</span>
            </div>
            <div class="panel-body flush">
                @forelse ($reporterHistory as $previous)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">
                                <a href="{{ route('admin.reports.show', $previous) }}">#{{ $previous->id }}</a>
                                · {{ ucfirst(str_replace('_', ' ', $previous->category)) }}
                                <span class="badge is-gray tiny">{{ class_basename($previous->reportable_type) }}</span>
                            </div>
                            <div class="cell-sub">{{ $previous->created_at?->format('M j, Y') }} · {{ $previous->status }}</div>
                        </div>
                        <a class="btn btn-sm" href="{{ route('admin.reports.show', $previous) }}">Open</a>
                    </div>
                @empty
                    <div class="empty">This is the reporter's first report.</div>
                @endforelse
            </div>
        </section>
    </div>

    @if ($report->isOpen())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Decision</h2>
            </div>
            <form method="POST" action="{{ route('admin.reports.resolve', $report) }}" onsubmit="return confirm('Submit this moderation decision?');">
                @csrf
                @if ($errors->any())
                    <div class="panel-body"><div class="error-box">{{ $errors->first() }}</div></div>
                @endif
                <div class="form-grid">
                    <div class="field">
                        <label for="status">Outcome</label>
                        <select class="select" id="status" name="status" style="width: 100%; min-height: 42px;" required>
                            <option value="resolved">Resolved — action taken</option>
                            <option value="dismissed">Dismissed — no violation</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="action">Additional action</label>
                        <select class="select" id="action" name="action" style="width: 100%; min-height: 42px;">
                            <option value="none">No automatic action</option>
                            @if ($report->reportable instanceof \App\Modules\Moments\Models\Moment)
                                <option value="delete_moment">Delete the moment</option>
                            @endif
                            @if ($report->reportable instanceof \App\Modules\Users\Models\User
                                || $report->reportable instanceof \App\Modules\Moments\Models\Moment
                                || $report->reportable instanceof \App\Modules\Chat\Models\Message)
                                <option value="ban_user">Ban the reported user</option>
                            @endif
                        </select>
                    </div>
                    <div class="field full">
                        <label for="resolution_note">Note to the reporter</label>
                        <textarea class="input" id="resolution_note" name="resolution_note" rows="3" maxlength="1000" placeholder="Explain the decision (optional)"></textarea>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Submit decision</button>
                </div>
            </form>
        </section>
    @endif
@endsection
