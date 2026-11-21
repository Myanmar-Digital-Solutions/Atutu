@extends('admin.layouts.app')

@section('title', 'Donation campaigns')
@section('heading', 'Donations')
@section('subheading', 'Catalogue, publishing and lifecycle controls')

@section('content')
    @php($currency = config('atutu.donations.currency', 'MMK'))

    @include('admin.donations.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Raised</span>
            <span class="stat-value">{{ number_format($stats['raised']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} across all campaigns</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Campaigns</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Created on the platform</span>
        </div>
        <div class="stat">
            <span class="stat-label">Accepting donations</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible and open</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Paused</span>
            <span class="stat-value">{{ number_format($stats['paused']) }}</span>
            <span class="stat-hint">Temporarily stopped</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Goals reached</span>
            <span class="stat-value">{{ number_format($stats['goal_reached']) }}</span>
            <span class="stat-hint">Campaigns at 100%</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Highlighted to donors</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Create a campaign</h2>
            <span class="badge is-gray">Published immediately when active</span>
        </div>
        <form method="POST" action="{{ route('admin.donations.store') }}">
            @csrf

            @if ($errors->any())
                <div class="panel-body">
                    <div class="error-box">{{ $errors->first() }}</div>
                </div>
            @endif

            <div class="form-grid">
                <div class="field">
                    <label for="title">Title</label>
                    <input class="input" id="title" type="text" name="title" value="{{ old('title') }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="slug">Slug</label>
                    <input class="input" id="slug" type="text" name="slug" value="{{ old('slug') }}" maxlength="180" placeholder="Auto from title">
                </div>
                <div class="field">
                    <label for="organization">Organization</label>
                    <input class="input" id="organization" type="text" name="organization" value="{{ old('organization') }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="category">Category</label>
                    <select class="select" id="category" name="category">
                        @foreach (\App\Modules\Donations\Models\DonationCampaign::CATEGORIES as $category)
                            <option value="{{ $category }}" @selected(old('category') === $category)>
                                {{ \Illuminate\Support\Str::headline($category) }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="goal_amount">Goal amount</label>
                    <input class="input" id="goal_amount" type="number" min="0" name="goal_amount" value="{{ old('goal_amount', 0) }}">
                </div>
                <div class="field">
                    <label for="currency">Currency</label>
                    <input class="input" id="currency" type="text" name="currency" value="{{ old('currency', $currency) }}" maxlength="3">
                </div>
                <div class="field">
                    <label for="ends_at">Ends at</label>
                    <input class="input" id="ends_at" type="datetime-local" name="ends_at" value="{{ old('ends_at') }}">
                    <div class="cell-sub">Leave blank to keep it open indefinitely.</div>
                </div>
                <div class="field">
                    <label for="image_url">Image URL</label>
                    <input class="input" id="image_url" type="url" name="image_url" value="{{ old('image_url') }}" maxlength="500">
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="5000">{{ old('description') }}</textarea>
                </div>
            </div>

            <div class="form-actions">
                <input type="hidden" name="is_active" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', true))>
                    Accepting donations
                </label>
                <input type="hidden" name="is_featured" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_featured" value="1" @checked((bool) old('is_featured'))>
                    Featured
                </label>
                <button class="btn btn-primary" type="submit">Create campaign</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.donations.campaigns') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search campaign or organization">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All campaigns</option>
                    <option value="active" @selected($state === 'active')>Active</option>
                    <option value="paused" @selected($state === 'paused')>Paused</option>
                    <option value="closed" @selected($state === 'closed')>Closed</option>
                    <option value="ended" @selected($state === 'ended')>Ended</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="ending" @selected($sort === 'ending')>Ending soon</option>
                    <option value="raised" @selected($sort === 'raised')>Most raised</option>
                    <option value="progress" @selected($sort === 'progress')>Closest to goal</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'all' || $sort !== 'newest')
                    <a class="btn btn-muted" href="{{ route('admin.donations.campaigns') }}">Reset</a>
                @endif
            </form>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm btn-muted" href="{{ route('admin.donations.campaigns.export', request()->query()) }}">Campaigns CSV</a>
                <a class="btn btn-sm" href="{{ route('admin.donations.export', request()->query()) }}">Donations CSV</a>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Campaign</th>
                        <th>Organization</th>
                        <th class="num">Raised</th>
                        <th class="num">Goal</th>
                        <th class="num">Progress</th>
                        <th class="num">Donations</th>
                        <th>State</th>
                        <th>Ends</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($campaigns as $campaign)
                        @php($raised = (int) $campaign->donations_sum_amount)
                        @php($goal = (int) $campaign->goal_amount)
                        @php($percent = $goal > 0 ? min(100, (int) round($raised / $goal * 100)) : 0)
                        @php($badge = match ($campaign->state()) {
                            'active' => 'is-green',
                            'paused' => 'is-violet',
                            'ended' => 'is-amber',
                            default => 'is-gray',
                        })
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.donations.show', $campaign) }}">{{ $campaign->title }}</a>
                                </div>
                                <div class="cell-sub mono">{{ $campaign->slug }}</div>
                            </td>
                            <td>
                                <div>{{ $campaign->organization }}</div>
                                <div class="cell-sub">{{ \Illuminate\Support\Str::headline($campaign->category) }}</div>
                            </td>
                            <td class="num">
                                <strong>{{ number_format($raised) }}</strong>
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($campaign->currency) }}</div>
                            </td>
                            <td class="num">{{ $goal > 0 ? number_format($goal) : '—' }}</td>
                            <td class="num">
                                {{ $goal > 0 ? $percent.'%' : '—' }}
                                <div class="cell-sub">
                                    {{ $campaign->goal_reached_at ? 'Goal reached' : ($goal > 0 ? number_format(max(0, $goal - $raised)).' left' : 'No goal') }}
                                </div>
                            </td>
                            <td class="num">
                                {{ number_format((int) $campaign->donations_count) }}
                                <div class="cell-sub">{{ number_format((int) $campaign->updates_count) }} updates</div>
                            </td>
                            <td>
                                <span class="badge {{ $badge }}">{{ ucfirst($campaign->state()) }}</span>
                                @if ($campaign->is_featured)
                                    <div class="cell-sub">Featured</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $campaign->ends_at?->format('M j, Y') ?? 'Open-ended' }}</td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('admin.donations.show', $campaign) }}">Manage</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No campaigns match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $campaigns])
        </div>
    </section>
@endsection
