@extends('admin.layouts.app')

@section('title', 'Borrowing plans')
@section('heading', 'Borrowing plans')
@section('subheading', 'What a loan costs per day, how long a cycle runs and how many titles it opens')

@section('content')
    @if (session('error'))
        <div class="flash is-error" role="alert">{{ session('error') }}</div>
    @endif

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Published rate</span>
            <span class="stat-value">{{ number_format($defaults['daily_rate'], 1) }}</span>
            <span class="stat-hint">{{ $defaults['currency'] }} per book per day (config)</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Collection period</span>
            <span class="stat-value">{{ $defaults['period_days'] }}d</span>
            <span class="stat-hint">Money is taken once every two weeks</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Club titles</span>
            <span class="stat-value">{{ $defaults['club_titles'] }}</span>
            <span class="stat-hint">Books one club window opens</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Plans on this desk</span>
            <span class="stat-value">{{ number_format($plans->count()) }}</span>
            <span class="stat-hint">A plan reprices every cycle built on it</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Plans members can pick</h2>
            <span class="badge is-gray">Left at zero, a cycle derives from the rate</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Plan</th>
                        <th>Shape</th>
                        <th class="num">Daily rate</th>
                        <th class="num">Days</th>
                        <th class="num">Titles</th>
                        <th class="num">Cycle costs</th>
                        <th class="num">Loans</th>
                        <th>State</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($plans as $plan)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $plan->name }}</div>
                                <div class="cell-sub">{{ $plan->name_my ?: $plan->slug }}</div>
                            </td>
                            <td><span class="badge is-{{ $plan->isClub() ? 'violet' : 'blue' }}">{{ $plan->isClub() ? 'Club window' : 'Per title' }}</span></td>
                            <td class="num">{{ number_format((float) $plan->daily_rate, 2) }}</td>
                            <td class="num">{{ $plan->periodDays() }}</td>
                            <td class="num">{{ $plan->titleLimit() }}</td>
                            <td class="num">
                                {{ number_format($plan->cyclePrice()) }} {{ $plan->currency }}
                                @if ((int) $plan->price > 0)
                                    <div class="cell-sub">override</div>
                                @else
                                    <div class="cell-sub">derived</div>
                                @endif
                            </td>
                            <td class="num">{{ number_format($plan->rentals_count) }}</td>
                            <td>
                                @if ($plan->is_active)
                                    <span class="badge is-green">On sale</span>
                                @else
                                    <span class="badge is-gray">Hidden</span>
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    <details class="cell-details">
                                        <summary>Edit</summary>
                                        <form method="POST" action="{{ route('admin.ebooks.plans.update', $plan) }}" class="stack-form">
                                            @csrf
                                            @method('PUT')
                                            @include('admin.ebooks.partials.plan-fields', ['plan' => $plan, 'defaults' => $defaults])
                                            <div class="panel-foot">
                                                <button class="btn btn-sm btn-primary" type="submit">Save changes</button>
                                            </div>
                                        </form>
                                    </details>
                                    <form method="POST" action="{{ route('admin.ebooks.plans.toggle', $plan) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $plan->is_active ? 'Hide' : 'Publish' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.ebooks.plans.destroy', $plan) }}" onsubmit="return confirm('Delete this borrowing plan? Loans already taken keep their recorded rate.')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No plans yet. The storefront falls back to the config rate until one exists.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Add a plan</h2>
            <span class="badge is-gray">The two shapes the published offer uses</span>
        </div>
        <form method="POST" action="{{ route('admin.ebooks.plans.store') }}">
            @csrf
            <div class="panel-body">
                @include('admin.ebooks.partials.plan-fields', ['plan' => null, 'defaults' => $defaults])
            </div>
            <div class="panel-foot">
                <button class="btn btn-primary" type="submit">Create plan</button>
                <a class="btn btn-muted" href="{{ route('admin.ebooks.index') }}">Back to the desk</a>
            </div>
        </form>
    </section>
@endsection
