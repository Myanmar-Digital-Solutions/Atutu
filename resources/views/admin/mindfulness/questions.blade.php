@extends('admin.layouts.app')

@section('title', 'Monk Q&A')
@section('heading', 'Dhamma Q&A')
@section('subheading', 'Answer member questions and publish them to Popular Q&A')

@section('content')
    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format($counts['pending']) }}</span>
            <span class="stat-hint">Waiting for an answer</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Answered</span>
            <span class="stat-value">{{ number_format($counts['answered']) }}</span>
            <span class="stat-hint">Visible to the member</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Published</span>
            <span class="stat-value">{{ number_format($counts['public']) }}</span>
            <span class="stat-hint">Shown in Popular Q&A</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Rejected</span>
            <span class="stat-value">{{ number_format($counts['rejected']) }}</span>
            <span class="stat-hint">Spam or off-topic</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="filters">
                <a class="btn {{ $state === 'pending' ? 'btn-primary' : '' }}" href="{{ route('admin.mindfulness.questions', ['state' => 'pending']) }}">Pending</a>
                <a class="btn {{ $state === 'answered' ? 'btn-primary' : '' }}" href="{{ route('admin.mindfulness.questions', ['state' => 'answered']) }}">Answered</a>
                <a class="btn {{ $state === 'public' ? 'btn-primary' : '' }}" href="{{ route('admin.mindfulness.questions', ['state' => 'public']) }}">Published</a>
                <a class="btn {{ $state === 'rejected' ? 'btn-primary' : '' }}" href="{{ route('admin.mindfulness.questions', ['state' => 'rejected']) }}">Rejected</a>
                <a class="btn {{ $state === 'all' ? 'btn-primary' : '' }}" href="{{ route('admin.mindfulness.questions', ['state' => 'all']) }}">All</a>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Question</th>
                        <th>Member</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($questions as $question)
                        <tr>
                            <td>
                                <div class="cell-main">{{ Str::limit($question->question, 120) }}</div>
                                @if ($question->answer)
                                    <div class="cell-sub">{{ Str::limit($question->answer, 160) }}</div>
                                @endif
                                <div class="cell-sub">
                                    {{ $question->category }} · {{ $question->created_at?->format('Y-m-d H:i') }}
                                    @if ($question->answered_at)
                                        · answered {{ $question->answered_at->format('Y-m-d H:i') }}
                                    @endif
                                </div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $question->user?->name ?: 'Member #'.$question->user_id }}</div>
                                <div class="cell-sub">{{ $question->user?->username ? '@'.$question->user->username : '—' }}</div>
                            </td>
                            <td>
                                <span class="badge {{ ['pending' => 'is-amber', 'answered' => 'is-green', 'rejected' => 'is-gray'][$question->status] ?? 'is-gray' }}">
                                    {{ ucfirst($question->status) }}
                                </span>
                                @if ($question->is_public)
                                    <div class="cell-sub">Public</div>
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    @if ($question->status !== MonkQuestion::STATUS_REJECTED)
                                        <details>
                                            <summary class="btn btn-sm">Answer</summary>
                                            <form method="POST" action="{{ route('admin.mindfulness.questions.answer', $question) }}" style="margin-top: 0.5rem;">
                                                @csrf
                                                <textarea class="input" name="answer" rows="6" required placeholder="Dhamma answer (Pali + Myanmar translation encouraged)">{{ $question->answer }}</textarea>
                                                <button class="btn btn-sm btn-primary" type="submit">Save answer</button>
                                            </form>
                                        </details>
                                        @if ($question->status === MonkQuestion::STATUS_ANSWERED)
                                            <form method="POST" action="{{ route('admin.mindfulness.questions.toggle', $question) }}">
                                                @csrf
                                                <button class="btn btn-sm {{ $question->is_public ? 'btn-muted' : 'btn-primary' }}" type="submit">
                                                    {{ $question->is_public ? 'Unpublish' : 'Publish' }}
                                                </button>
                                            </form>
                                        @endif
                                        <form method="POST" action="{{ route('admin.mindfulness.questions.reject', $question) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-danger" type="submit">{{ $question->status === MonkQuestion::STATUS_REJECTED ? 'Restore' : 'Reject' }}</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No questions in this state.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $questions])
    </section>
@endsection
