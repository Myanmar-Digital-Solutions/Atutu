@extends('admin.layouts.app')

@section('title', 'Shorts creators')
@section('heading', 'Shorts creators')
@section('subheading', 'Who is posting, how far their clips travelled and how much of their work has been held back')

@section('content')
    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Leaderboard</h2>
            <span class="cell-sub">Ranked by total views · the hundred busiest accounts</span>
            <a class="btn btn-sm" href="{{ route('admin.shorts.index') }}">All clips</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Creator</th>
                        <th class="num">Clips</th>
                        <th class="num">Views</th>
                        <th class="num">Likes</th>
                        <th class="num">Comments</th>
                        <th class="num">Followers</th>
                        <th class="num">Earned</th>
                        <th class="num">Hidden</th>
                        <th>Account</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        @php $creator = $row['user']; @endphp
                        <tr>
                            <td>
                                @if ($creator)
                                    <a href="{{ route('admin.users.show', $creator) }}"><strong>{{ $creator->name }}</strong></a>
                                    <span class="cell-sub">@{{ $creator->username }}</span>
                                @else
                                    <strong>Removed account</strong>
                                    <span class="cell-sub">#{{ $row['user_id'] ?? '—' }}</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($row['clips']) }}</td>
                            <td class="num">{{ number_format($row['views']) }}</td>
                            <td class="num">{{ number_format($row['likes']) }}</td>
                            <td class="num">{{ number_format($row['comments']) }}</td>
                            <td class="num">{{ number_format($row['followers']) }}</td>
                            <td class="num">
                                <strong>{{ number_format($row['earned'] + $row['bonus_paid']) }}</strong>
                                <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($row['currency']) }}</span>
                                @if ($row['tips'] > 0)
                                    <div class="cell-sub">{{ number_format($row['tips']) }} tip{{ $row['tips'] === 1 ? '' : 's' }}</div>
                                @endif
                                @if ($row['bonus_owed'] > 0)
                                    <div class="cell-sub">{{ number_format($row['bonus_owed']) }} bonus owed</div>
                                @endif
                            </td>
                            <td class="num">
                                @if ($row['hidden'] > 0)
                                    <span class="badge is-amber">{{ number_format($row['hidden']) }}</span>
                                @else
                                    0
                                @endif
                            </td>
                            <td>
                                @if ($creator)
                                    <a class="btn btn-sm" href="{{ route('admin.shorts.index', ['q' => $creator->name]) }}">Their clips</a>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">Nobody has posted a clip yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
