@extends('admin.layouts.app')

@section('title', 'Business Suite')
@section('heading', 'Business Suite')
@section('subheading', 'Workspaces, the seats filling them and what Books, CRM, People, Desk, Support and Gold POS are configured to do')

@section('content')
    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Workspaces</span>
            <span class="stat-value">{{ number_format($stats['workspaces']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active']) }} active</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Seats</span>
            <span class="stat-value">{{ number_format($stats['seats']) }}</span>
            <span class="stat-hint">{{ number_format($stats['people']) }} people, some holding more than one seat</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">On a plan</span>
            <span class="stat-value">{{ number_format($stats['paid']) }}</span>
            <span class="stat-hint">The rest run on the free seat allowance</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">App settings</span>
            <span class="stat-value">{{ number_format($stats['settings']) }}</span>
            <span class="stat-hint">Saved by the apps themselves, not here</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Filters</h2>
            <span class="cell-sub">{{ number_format($workspaces->total()) }} workspaces</span>
        </div>
        <form method="GET" action="{{ route('admin.suite.index') }}" class="filters panel-body">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search workspace or owner" maxlength="80">
            <select class="select" name="category">
                <option value="all">Any category</option>
                @foreach (\App\Modules\Suite\Models\SuiteWorkspace::CATEGORIES as $option)
                    <option value="{{ $option }}" @selected($category === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                @endforeach
            </select>
            <button class="btn btn-primary" type="submit">Apply</button>
            <a class="btn" href="{{ route('admin.suite.index') }}">Reset</a>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Workspaces</h2>
            <span class="cell-sub">One merchant account each; the seats, plans, switches and status are changed on the workspace page</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Workspace</th>
                        <th>Owner</th>
                        <th>Currency</th>
                        <th class="num">Seats</th>
                        <th>Plan</th>
                        <th>Status</th>
                        <th>Opened</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($workspaces as $workspace)
                        @php $seat = $seats[$workspace->id] ?? null; @endphp
                        <tr>
                            <td>
                                <a href="{{ route('admin.suite.show', $workspace) }}"><strong>{{ $workspace->name }}</strong></a>
                                <span class="cell-sub">{{ $workspace->slug }}{{ $workspace->category ? ' · '.ucfirst($workspace->category) : '' }}</span>
                            </td>
                            <td>
                                @if ($workspace->owner)
                                    <a href="{{ route('admin.users.show', $workspace->owner) }}">{{ $workspace->owner->name }}</a>
                                @else
                                    <span class="cell-sub">No owner on record</span>
                                @endif
                            </td>
                            <td>{{ \App\Modules\Wallet\Support\Money::label($workspace->currency ?: config('atutu.suite.currency', 'MMK')) }}</td>
                            <td class="num">
                                {{ $seat['used'] ?? $workspace->members_count }} / {{ $seat['allowed'] ?? '—' }}
                            </td>
                            <td>
                                @if (($seat['plan'] ?? null) === null)
                                    <span class="badge is-gray">Free seats</span>
                                @else
                                    <span class="badge is-violet">{{ $seat['plan'] }}</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $workspace->status === 'active' ? 'is-green' : 'is-amber' }}">{{ ucfirst($workspace->status) }}</span>
                            </td>
                            <td><span class="cell-sub">{{ $workspace->created_at->toDateString() }}</span></td>
                            <td><a class="btn btn-sm" href="{{ route('admin.suite.show', $workspace) }}">Open</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8"><span class="cell-sub">No business has opened a workspace yet. The suite stays empty until somebody sets one up from the app.</span></td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-body">{{ $workspaces->links() }}</div>
    </section>

    <section class="panel">
        <div class="panel-body">
            <p class="cell-sub" style="margin: 0;">
                A workspace only ever shows its own numbers, and only to the people holding a seat in it. The console changes
                a seat, a role, an app switch or a licence through the same services the suite uses on its own tenants, so the
                seat cap and the role ladder bind an operator exactly as they bind a merchant, and every write is audited
                against the operator who made it. Ownership is the one thing that never moves from here: the owner hands it
                over inside the suite. A suspended workspace is a real lock-out — both suite gates refuse it until it is
                reactivated. To follow one person instead of one workspace, open their account and use Business Suite there.
            </p>
        </div>
    </section>
@endsection
