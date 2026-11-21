@extends('admin.layouts.app')

@section('title', 'Dictionary quiz')
@section('heading', 'Myanmar Dictionary')
@section('subheading', 'Quiz activity, accuracy and top learners')

@section('content')
    @include('admin.dictionary.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Quiz plays</span>
            <span class="stat-value">{{ number_format($stats['plays']) }}</span>
            <span class="stat-hint">{{ number_format($stats['today']) }} today</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Members</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">who played the quiz</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Accuracy</span>
            <span class="stat-value">{{ number_format($stats['accuracy']) }}%</span>
            <span class="stat-hint">correct answers overall</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Perfect rounds</span>
            <span class="stat-value">{{ number_format($stats['perfect']) }}</span>
            <span class="stat-hint">every answer correct</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Quiz plays per day</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Quiz plays'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top learners</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th class="num">Plays</th>
                            <th class="num">Correct</th>
                            <th class="num">Accuracy</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($leaderboard as $row)
                            <tr>
                                <td class="cell-main">{{ $row->user?->displayName() ?? 'Deleted member' }}</td>
                                <td class="num">{{ number_format((int) $row->plays) }}</td>
                                <td class="num">{{ number_format((int) $row->correct) }} / {{ number_format((int) $row->questions) }}</td>
                                <td class="num">{{ (int) $row->questions > 0 ? number_format(round(((int) $row->correct / (int) $row->questions) * 100)).'%' : '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No quiz results yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent results</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th>Score</th>
                            <th>Category</th>
                            <th>Played</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recent as $result)
                            <tr>
                                <td class="cell-main">{{ $result->user?->displayName() ?? 'Deleted member' }}</td>
                                <td>
                                    <span class="badge {{ $result->score === $result->total ? 'is-green' : 'is-gray' }}">{{ $result->score }} / {{ $result->total }}</span>
                                </td>
                                <td class="cell-sub">{{ $result->category ? (\App\Modules\Dictionary\Models\DictionaryEntry::CATEGORIES[$result->category] ?? ucfirst($result->category)) : 'All words' }}</td>
                                <td class="cell-sub">{{ $result->created_at?->format('M j, Y g:i A') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No quiz results yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection