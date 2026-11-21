@extends('admin.layouts.app')

@section('title', $campaign->title)
@section('heading', 'Donations')
@section('subheading', $campaign->title.' · '.$campaign->organization.' · '.\Illuminate\Support\Str::headline($campaign->category).' · '.ucfirst($campaign->state()))

@section('content')
    @include('admin.donations.partials.tabs')

    @php($state = $campaign->state())

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Raised</span>
            <span class="stat-value">{{ number_format($stats['raised']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($campaign->currency) }} from completed donations</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Goal progress</span>
            <span class="stat-value">{{ $stats['goal'] > 0 ? $stats['percent'].'%' : '—' }}</span>
            <span class="stat-hint">
                {{ $stats['goal'] > 0 ? \App\Modules\Wallet\Support\Money::format($stats['remaining'], $campaign->currency).' remaining' : 'No goal set' }}
            </span>
        </div>
        <div class="stat">
            <span class="stat-label">Donations</span>
            <span class="stat-value">{{ number_format($stats['donations']) }}</span>
            <span class="stat-hint">{{ number_format($stats['donors']) }} unique donors</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Average gift</span>
            <span class="stat-value">{{ number_format($stats['average']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($campaign->currency) }} per donation</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Refunded</span>
            <span class="stat-value">{{ number_format($stats['refunded']) }}</span>
            <span class="stat-hint">Returned to donor wallets</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Recurring plans</span>
            <span class="stat-value">{{ number_format($stats['recurring_active']) }}</span>
            <span class="stat-hint">{{ number_format($stats['recurring_paused']) }} paused</span>
        </div>
        <div class="stat">
            <span class="stat-label">Updates</span>
            <span class="stat-value">{{ number_format($stats['updates']) }}</span>
            <span class="stat-hint">Published to donors</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Campaign controls</h2>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <a class="btn btn-sm btn-muted" href="{{ route('admin.donations.campaigns') }}">Back to campaigns</a>
                @if ($state === 'paused')
                    <form method="POST" action="{{ route('admin.donations.status', $campaign) }}">
                        @csrf
                        <input type="hidden" name="action" value="resume">
                        <button class="btn btn-sm btn-primary" type="submit">Resume</button>
                    </form>
                @elseif ($state === 'active')
                    <form method="POST" action="{{ route('admin.donations.status', $campaign) }}">
                        @csrf
                        <input type="hidden" name="action" value="pause">
                        <button class="btn btn-sm btn-muted" type="submit">Pause</button>
                    </form>
                @endif
                @if ($state === 'closed')
                    <form method="POST" action="{{ route('admin.donations.status', $campaign) }}">
                        @csrf
                        <input type="hidden" name="action" value="reopen">
                        <button class="btn btn-sm btn-primary" type="submit">Reopen</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.donations.status', $campaign) }}">
                        @csrf
                        <input type="hidden" name="action" value="close">
                        <button class="btn btn-sm btn-muted" type="submit">Close campaign</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('admin.donations.status', $campaign) }}">
                    @csrf
                    <input type="hidden" name="action" value="{{ $campaign->is_featured ? 'unfeature' : 'feature' }}">
                    <button class="btn btn-sm btn-muted" type="submit">
                        {{ $campaign->is_featured ? 'Unfeature' : 'Feature' }}
                    </button>
                </form>
            </div>
        </div>
        <div class="panel-body">
            <p class="cell-sub" style="margin:0;">
                Closing a campaign stops new donations and pauses every active recurring plan attached to it.
                Reopening does not resume those plans automatically.
            </p>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Campaign details</h2>
            <span class="badge {{ match ($state) {
                'active' => 'is-green',
                'paused' => 'is-violet',
                'ended' => 'is-amber',
                default => 'is-gray',
            } }}">{{ ucfirst($state) }}</span>
        </div>
        <form method="POST" action="{{ route('admin.donations.update', $campaign) }}">
            @csrf
            @method('PUT')

            @if ($errors->any())
                <div class="panel-body">
                    <div class="error-box">{{ $errors->first() }}</div>
                </div>
            @endif

            <div class="form-grid">
                <div class="field">
                    <label for="title">Title</label>
                    <input class="input" id="title" type="text" name="title" value="{{ old('title', $campaign->title) }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="slug">Slug</label>
                    <input class="input" id="slug" type="text" name="slug" value="{{ old('slug', $campaign->slug) }}" maxlength="180">
                </div>
                <div class="field">
                    <label for="organization">Organization</label>
                    <input class="input" id="organization" type="text" name="organization" value="{{ old('organization', $campaign->organization) }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="category">Category</label>
                    <select class="select" id="category" name="category">
                        @foreach (\App\Modules\Donations\Models\DonationCampaign::CATEGORIES as $category)
                            <option value="{{ $category }}" @selected(old('category', $campaign->category) === $category)>
                                {{ \Illuminate\Support\Str::headline($category) }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="goal_amount">Goal amount</label>
                    <input class="input" id="goal_amount" type="number" min="0" name="goal_amount" value="{{ old('goal_amount', $campaign->goal_amount) }}">
                </div>
                <div class="field">
                    <label for="currency">Currency</label>
                    <input class="input" id="currency" type="text" name="currency" value="{{ old('currency', $campaign->currency) }}" maxlength="3">
                </div>
                <div class="field">
                    <label for="ends_at">Ends at</label>
                    <input class="input" id="ends_at" type="datetime-local" name="ends_at" value="{{ old('ends_at', $campaign->ends_at?->format('Y-m-d\TH:i')) }}">
                    <div class="cell-sub">Leave blank to keep it open indefinitely.</div>
                </div>
                <div class="field">
                    <label for="position">Sort position</label>
                    <input class="input" id="position" type="number" min="0" name="position" value="{{ old('position', $campaign->position) }}">
                </div>
                <div class="field full">
                    <label for="image_url">Image URL</label>
                    <input class="input" id="image_url" type="url" name="image_url" value="{{ old('image_url', $campaign->image_url) }}" maxlength="500">
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="4" maxlength="5000">{{ old('description', $campaign->description) }}</textarea>
                </div>
            </div>

            <div class="form-actions">
                <input type="hidden" name="is_active" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $campaign->is_active))>
                    Visible and accepting donations
                </label>
                <input type="hidden" name="is_featured" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_featured" value="1" @checked((bool) old('is_featured', $campaign->is_featured))>
                    Featured
                </label>
                <button class="btn btn-primary" type="submit">Save changes</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Donations</h2>
            <form class="filters" method="GET" action="{{ route('admin.donations.show', $campaign) }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Receipt, donor name or phone">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Donations\Models\Donation::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
            </form>
            <a class="btn btn-sm" href="{{ route('admin.donations.export', ['campaign_id' => $campaign->id] + request()->query()) }}">Export CSV</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Receipt</th>
                        <th>Donor</th>
                        <th class="num">Amount</th>
                        <th>Message</th>
                        <th>Status</th>
                        <th>Received</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($donations as $donation)
                        <tr>
                            <td>
                                <div class="mono">{{ $donation->reference ?? '#'.$donation->id }}</div>
                                @if ($donation->recurring_plan_id)
                                    <div class="cell-sub">Recurring #{{ $donation->recurring_plan_id }}</div>
                                @endif
                            </td>
                            <td>
                                <div class="cell-main">{{ $donation->anonymous ? 'Anonymous' : ($donation->user?->displayName() ?? 'Deleted member') }}</div>
                                <div class="cell-sub mono">{{ $donation->user?->phone }}</div>
                            </td>
                            <td class="num">
                                {{ number_format((int) $donation->amount) }}
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($donation->currency) }}</div>
                            </td>
                            <td class="cell-sub">{{ $donation->message ? \Illuminate\Support\Str::limit($donation->message, 60) : '—' }}</td>
                            <td>
                                <span class="badge {{ $donation->isRefunded() ? 'is-red' : 'is-green' }}">
                                    {{ ucfirst($donation->status) }}
                                </span>
                                @if ($donation->isRefunded())
                                    <div class="cell-sub">{{ $donation->refunded_at?->format('M j, Y') }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $donation->created_at?->format('M j, Y H:i') }}</td>
                            <td>
                                @if (! $donation->isRefunded())
                                    <form method="POST" action="{{ route('admin.donations.refund', $donation) }}" style="display:flex;gap:6px;">
                                        @csrf
                                        <input class="input" type="text" name="reason" placeholder="Reason" maxlength="255" style="width:130px;">
                                        <button class="btn btn-sm btn-muted" type="submit">Refund</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No donations match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $donations])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Campaign updates</h2>
                <span class="badge is-gray">{{ number_format($updates->count()) }}</span>
            </div>

            <form method="POST" action="{{ route('admin.donations.updates.store', $campaign) }}">
                @csrf
                <div class="panel-body">
                    <div class="field">
                        <label for="update_title">Title</label>
                        <input class="input" id="update_title" type="text" name="title" value="{{ old('title') }}" maxlength="160" required>
                    </div>
                    <div class="field">
                        <label for="update_body">Message</label>
                        <textarea class="input" id="update_body" name="body" rows="3" maxlength="5000">{{ old('body') }}</textarea>
                    </div>
                    <div class="field">
                        <label for="update_image">Image URL</label>
                        <input class="input" id="update_image" type="url" name="image_url" value="{{ old('image_url') }}" maxlength="500">
                    </div>
                    <button class="btn btn-primary" type="submit">Publish update</button>
                </div>
            </form>

            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Update</th>
                            <th>Published</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($updates as $update)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $update->title }}</div>
                                    @if ($update->body)
                                        <div class="cell-sub">{{ \Illuminate\Support\Str::limit($update->body, 120) }}</div>
                                    @endif
                                    <div class="cell-sub">by {{ $update->author?->displayName() ?? 'Admin' }}</div>
                                </td>
                                <td class="cell-sub">{{ $update->published_at?->format('M j, Y H:i') ?? 'Draft' }}</td>
                                <td>
                                    <form method="POST" action="{{ route('admin.donations.updates.destroy', $update) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-muted" type="submit">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No updates published yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recurring donations</h2>
                <span class="badge is-gray">{{ number_format($plans->count()) }}</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Donor</th>
                            <th class="num">Amount</th>
                            <th>Schedule</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($plans as $plan)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $plan->user?->displayName() ?? 'Deleted member' }}</div>
                                    <div class="cell-sub mono">{{ $plan->user?->phone }}</div>
                                </td>
                                <td class="num">{{ number_format((int) $plan->amount) }} <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($plan->currency) }}</span></td>
                                <td class="cell-sub">
                                    {{ ucfirst($plan->frequency) }}
                                    <div>{{ $plan->status === 'active' ? 'Next '.$plan->next_run_at?->format('M j, Y') : ($plan->last_run_at?->format('Last M j, Y') ?? 'Never run') }}</div>
                                </td>
                                <td>
                                    <span class="badge {{ $plan->status === 'active' ? 'is-green' : ($plan->status === 'paused' ? 'is-amber' : 'is-gray') }}">
                                        {{ ucfirst($plan->status) }}
                                    </span>
                                    @if ($plan->failures > 0)
                                        <div class="cell-sub">{{ $plan->failures }} failures</div>
                                    @endif
                                </td>
                                <td>
                                    @if ($plan->status !== 'cancelled')
                                        <div style="display:flex;gap:6px;">
                                            <form method="POST" action="{{ route('admin.donations.recurring.status', $plan) }}">
                                                @csrf
                                                <input type="hidden" name="action" value="{{ $plan->status === 'active' ? 'pause' : 'resume' }}">
                                                <button class="btn btn-sm btn-muted" type="submit">
                                                    {{ $plan->status === 'active' ? 'Pause' : 'Resume' }}
                                                </button>
                                            </form>
                                            <form method="POST" action="{{ route('admin.donations.recurring.status', $plan) }}">
                                                @csrf
                                                <input type="hidden" name="action" value="cancel">
                                                <button class="btn btn-sm btn-muted" type="submit">Cancel</button>
                                            </form>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="empty">No recurring donations for this campaign.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
