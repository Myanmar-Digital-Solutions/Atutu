@extends('admin.layouts.app')

@section('title', $workspace->name)
@section('heading', 'Workspace · '.$workspace->name)
@section('subheading', $workspace->slug.' · '.($workspace->category ? ucfirst($workspace->category) : 'No category').' · '.$workspace->currency)

@section('content')
    @php
        $roleBadges = [
            'owner' => 'is-violet',
            'admin' => 'is-blue',
            'manager' => 'is-green',
            'agent' => 'is-amber',
            'viewer' => 'is-gray',
        ];
        $statusBadges = [
            'active' => 'is-green',
            'invited' => 'is-blue',
            'suspended' => 'is-amber',
        ];
        $lockLabels = [
            'disabled' => ['is-gray', 'Switched off here'],
            'plan' => ['is-amber', 'Not in this plan'],
            'unsubscribed' => ['is-amber', 'Needs a paid plan'],
        ];
        $months = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        $suspended = $workspace->isSuspended();
    @endphp

    @if ($suspended)
        <div class="notice-box" style="border-color:#fde68a; background:#fffbeb; color:#92400e;">
            This workspace is suspended. Its seats stay in place and its data is untouched, but nobody holding one can open
            the suite until it is reactivated below.
        </div>
    @endif

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Seats used</span>
            <span class="stat-value">{{ number_format($seats['used']) }}</span>
            <span class="stat-hint">of {{ number_format($seats['allowed']) }} allowed</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Seats left</span>
            <span class="stat-value">{{ number_format($seats['remaining']) }}</span>
            <span class="stat-hint">{{ $seats['remaining'] > 0 ? 'Seat the next person from Who holds a seat' : 'Full — a bigger plan is granted in The licence' }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Plan</span>
            <span class="stat-value" style="font-size: 18px;">{{ $seats['plan'] ?? 'Free seats' }}</span>
            <span class="stat-hint">{{ $seats['plan'] === null ? 'No subscription behind this workspace' : 'Seat allowance comes from the subscription' }}</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Fiscal year</span>
            <span class="stat-value" style="font-size: 18px;">{{ $months[$workspace->fiscalYearStartMonth()] ?? '—' }}</span>
            <span class="stat-hint">{{ $workspace->timezone ?: 'Server timezone' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">The business behind it</h2>
            <span class="cell-sub">Private workspace detail; only what the owner chose to fill in is here</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <tbody>
                    <tr>
                        <th>Owner</th>
                        <td>
                            @if ($workspace->owner)
                                <a href="{{ route('admin.users.show', $workspace->owner) }}">{{ $workspace->owner->name }}</a>
                                <span class="cell-sub">{{ $workspace->owner->username ?? '' }}</span>
                                <a class="btn btn-sm btn-muted" href="{{ route('admin.suite.user', $workspace->owner) }}">Their seats</a>
                            @else
                                <span class="cell-sub">No owner on record</span>
                            @endif
                        </td>
                        <th>Status</th>
                        <td>
                            <span class="badge {{ $suspended ? 'is-amber' : 'is-green' }}">{{ ucfirst($workspace->status) }}</span>
                        </td>
                    </tr>
                    <tr>
                        <th>Directory listing</th>
                        <td>
                            @if ($workspace->directory)
                                <a href="{{ route('admin.miniapps.businesses.show', $workspace->directory) }}">{{ $workspace->directory->name }}</a>
                            @else
                                <span class="cell-sub">Not linked to a public listing</span>
                            @endif
                        </td>
                        <th>Opened</th>
                        <td><span class="cell-sub">{{ $workspace->created_at->toDayDateTimeString() }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="panel-body">
            <form method="POST" action="{{ route('admin.suite.status', $workspace) }}" class="form-grid"
                  @if (! $suspended) onsubmit='return confirm("Suspend this workspace? Nobody holding a seat will be able to open the suite until it is reactivated.");' @endif>
                @csrf
                <div class="field">
                    <label class="field-label" for="lock_reason">Why, for the record</label>
                    <input class="input" id="lock_reason" name="reason" maxlength="180"
                           placeholder="Unpaid, abuse report, the merchant asked for it">
                    <span class="field-help">
                        {{ $suspended
                            ? 'Reactivating clears the lock: the seats, the data and the plan are exactly as they were.'
                            : 'Suspension is the lock-out, not a label — both suite gates refuse a suspended tenant.' }}
                    </span>
                </div>
                <div class="form-actions">
                    <button class="btn {{ $suspended ? 'btn-success' : 'btn-danger' }}" type="submit"
                            name="status" value="{{ $suspended ? 'active' : 'suspended' }}">
                        {{ $suspended ? 'Reactivate the workspace' : 'Suspend the workspace' }}
                    </button>
                </div>
            </form>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Set the workspace up right</h2>
            <span class="cell-sub">The columns the workspace describes itself with, for the merchant who cannot reach the screen</span>
        </div>
        <form method="POST" action="{{ route('admin.suite.update', $workspace) }}">
            @csrf
            @method('PATCH')
            <div class="form-grid">
                <div class="field">
                    <label class="field-label" for="ws-name">Name</label>
                    <input class="input" id="ws-name" name="name" maxlength="160" required
                           value="{{ old('name', $workspace->name) }}">
                    <span class="field-help">The address is not rewritten: the slug keeps what it was given at opening.</span>
                    @error('name')<span class="field-error">{{ $message }}</span>@enderror
                </div>
                <div class="field">
                    <label class="field-label" for="ws-category">Category</label>
                    <select class="select" id="ws-category" name="category">
                        @foreach (\App\Modules\Suite\Models\SuiteWorkspace::CATEGORIES as $option)
                            <option value="{{ $option }}" @selected(old('category', $workspace->category) === $option)>
                                {{ ucfirst(str_replace('_', ' ', $option)) }}
                            </option>
                        @endforeach
                    </select>
                    <span class="field-help">It chose the starter apps once, at opening. Changing it here opens and closes nothing.</span>
                </div>
                <div class="field">
                    <label class="field-label" for="ws-currency">Currency</label>
                    <select class="select" id="ws-currency" name="currency">
                        @foreach (\App\Modules\Suite\Models\SuiteWorkspace::CURRENCIES as $code => $label)
                            <option value="{{ $code }}" @selected(old('currency', $workspace->currency ?: \App\Modules\Suite\Models\SuiteWorkspace::defaultCurrency()) === $code)>
                                {{ $code }} · {{ $label }}
                            </option>
                        @endforeach
                    </select>
                    <span class="field-help">Books converts nothing — the label every amount in the workspace carries.</span>
                </div>
                <div class="field">
                    <label class="field-label" for="ws-timezone">Timezone</label>
                    <input class="input" id="ws-timezone" name="timezone" maxlength="64"
                           value="{{ old('timezone', $workspace->timezone) }}" placeholder="Asia/Yangon">
                </div>
                <div class="field">
                    <label class="field-label" for="ws-fiscal">Fiscal year starts in</label>
                    <select class="select" id="ws-fiscal" name="fiscal_month_start">
                        @foreach ($months as $number => $month)
                            <option value="{{ $number }}" @selected(old('fiscal_month_start', $workspace->fiscalYearStartMonth()) == $number)>{{ $month }}</option>
                        @endforeach
                    </select>
                    <span class="field-help">Reports and Books periods are cut on this month.</span>
                </div>
                <div class="field">
                    <label class="field-label" for="ws-tax">Tax registration</label>
                    <input class="input" id="ws-tax" name="tax_registration_number" maxlength="60"
                           value="{{ old('tax_registration_number', $workspace->tax_registration_number) }}">
                </div>
                <div class="field">
                    <label class="field-label" for="ws-industry">Industry</label>
                    <input class="input" id="ws-industry" name="industry" maxlength="80" value="{{ old('industry', $workspace->industry) }}">
                </div>
                <div class="field">
                    <label class="field-label" for="ws-phone">Phone</label>
                    <input class="input" id="ws-phone" name="phone" maxlength="40" value="{{ old('phone', $workspace->phone) }}">
                </div>
                <div class="field">
                    <label class="field-label" for="ws-email">Email</label>
                    <input class="input" id="ws-email" name="email" type="email" maxlength="160" value="{{ old('email', $workspace->email) }}">
                </div>
                <div class="field">
                    <label class="field-label" for="ws-website">Website</label>
                    <input class="input" id="ws-website" name="website" maxlength="255" value="{{ old('website', $workspace->website) }}">
                </div>
                <div class="field full">
                    <label class="field-label" for="ws-address">Address</label>
                    <input class="input" id="ws-address" name="address" maxlength="300" value="{{ old('address', $workspace->address) }}">
                </div>
                <div class="field full">
                    <label class="field-label" for="ws-description">Description</label>
                    <textarea class="input" id="ws-description" name="description" rows="3" maxlength="1000">{{ old('description', $workspace->description) }}</textarea>
                    <span class="field-help">A blank box keeps what is stored: nothing here is emptied from the console.</span>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Save the details</button>
                </div>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">The licence</h2>
            <span class="cell-sub">
                @php $licensedOn = (bool) ($billing['licensed'] ?? false); @endphp
                @if ($licensedOn)
                    {{ $billing['plan']['name'] ?? 'A suite plan' }}
                    @if (! empty($billing['period_end']))
                        · until {{ \Illuminate\Support\Carbon::parse($billing['period_end'])->format('j M Y') }}
                    @endif
                    · {{ \App\Modules\Wallet\Support\Money::format((int) ($billing['price_paid'] ?? 0), (string) ($billing['currency'] ?? 'MMK')) }} paid
                @elseif ($billing['paywall'] ?? true)
                    Nothing is paying for this workspace, so its apps stay closed
                @else
                    The paywall is switched off on this Atutu
                @endif
            </span>
        </div>
        <div class="panel-body">
            @if ($licensedOn && ($billing['plan']['apps'] ?? []) !== [])
                <div class="panel-toolbar">
                    @foreach ($billing['plan']['apps'] as $appKey)
                        <span class="badge is-gray">{{ \App\Modules\Suite\Support\SuiteApps::name($appKey) }}</span>
                    @endforeach
                </div>
            @endif

            <form method="POST" action="{{ route('admin.suite.plan.grant', $workspace) }}" class="form-grid">
                @csrf
                <div class="field">
                    <label class="field-label" for="suite_plan_id">Put the workspace on</label>
                    <select class="select" id="suite_plan_id" name="suite_plan_id" required>
                        @foreach (($billing['plans'] ?? []) as $planOption)
                            <option value="{{ $planOption['id'] }}">
                                {{ $planOption['name'] }} ·
                                {{ \App\Modules\Wallet\Support\Money::format((int) $planOption['price'], (string) $planOption['currency']) }}
                                / {{ $planOption['billing_period'] }}
                            </option>
                        @endforeach
                    </select>
                    <span class="field-help">
                        A grant moves no wallet: the invoice is raised unpaid, which is what a pilot or an offline sale is worth.
                        It is also the way to widen the seat cap before seating anybody.
                    </span>
                </div>
                <div class="field">
                    <label class="field-label" for="note">Why</label>
                    <input class="input" id="note" name="note" maxlength="180"
                           placeholder="Pilot, waived fee, sale closed offline">
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit"
                            @disabled(($billing['plans'] ?? []) === [])>Grant the plan</button>
                    @if ($licensedOn)
                        <button class="btn btn-danger" type="submit" form="suite-plan-cancel">Take it off</button>
                    @endif
                </div>
            </form>

            @if ($licensedOn)
                <form id="suite-plan-cancel" method="POST" action="{{ route('admin.suite.plan.cancel', $workspace) }}"
                      onsubmit="return confirm('Take this plan off the workspace? Its apps close from now on.');">
                    @csrf
                    @method('DELETE')
                </form>
            @endif

            @if (($billing['invoices'] ?? []) !== [])
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                        <tr>
                            <th>Invoice</th>
                            <th>Issued</th>
                            <th>Through</th>
                            <th>Total</th>
                            <th>Status</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach ($billing['invoices'] as $invoice)
                            <tr>
                                <td>{{ $invoice['number'] }}</td>
                                <td>{{ $invoice['issue_date'] }}</td>
                                <td>{{ $invoice['period_end'] }}</td>
                                <td>{{ \App\Modules\Wallet\Support\Money::format((int) $invoice['total'], (string) $invoice['currency']) }}</td>
                                <td>
                                    <span class="badge {{ $invoice['status'] === 'paid' ? 'is-green' : 'is-amber' }}">
                                        {{ ucfirst((string) $invoice['status']) }}
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Who holds a seat</h2>
            <span class="cell-sub">A seat carries a workspace role and, where one was set, a per-app override beside it</span>
        </div>
        <div class="panel-body">
            <form method="POST" action="{{ route('admin.suite.seats.store') }}" class="form-grid">
                @csrf
                <input type="hidden" name="workspace_id" value="{{ $workspace->id }}">
                <div class="field">
                    <label class="field-label" for="seat-phone">Phone of the account</label>
                    <input class="input" id="seat-phone" name="phone" maxlength="40" placeholder="09 7xx xxxxx">
                    <span class="field-help">The number they sign in with, or the @username below — one of the two.</span>
                    @error('phone')<span class="field-error">{{ $message }}</span>@enderror
                </div>
                <div class="field">
                    <label class="field-label" for="seat-username">@username</label>
                    <input class="input" id="seat-username" name="username" maxlength="80" placeholder="thuzar">
                    @error('username')<span class="field-error">{{ $message }}</span>@enderror
                </div>
                <div class="field">
                    <label class="field-label" for="seat-role">Seat them as</label>
                    <select class="select" id="seat-role" name="role" required>
                        @foreach ($roles as $roleOption)
                            <option value="{{ $roleOption }}" @selected(old('role', 'agent') === $roleOption)>{{ ucfirst($roleOption) }}</option>
                        @endforeach
                    </select>
                    <span class="field-help">
                        Ownership is never granted from here — it moves by the owner's own transfer inside the suite.
                        A workspace whose seats are all used refuses the person until a plan covers more of them; the plan
                        is granted in The licence above.
                    </span>
                    @error('role')<span class="field-error">{{ $message }}</span>@enderror
                </div>
                <div class="field">
                    <label class="field-label" for="seat-job">Job title</label>
                    <input class="input" id="seat-job" name="job_title" maxlength="120" placeholder="Accountant">
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Seat this person</button>
                </div>
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Person</th>
                        <th>Role</th>
                        <th>Job title</th>
                        <th>Per-app roles</th>
                        <th>Status</th>
                        <th>Joined</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($members as $member)
                        <tr>
                            <td>
                                @if ($member->user)
                                    <a href="{{ route('admin.users.show', $member->user) }}"><strong>{{ $member->user->name }}</strong></a>
                                @else
                                    <span class="cell-sub">Account #{{ $member->user_id }}</span>
                                @endif
                            </td>
                            <td>
                                @if ($member->isOwner())
                                    <span class="badge is-violet">Owner</span>
                                @else
                                    <form method="POST" action="{{ route('admin.suite.members.update', $member) }}" class="inline-form">
                                        @csrf
                                        @method('PATCH')
                                        <select class="select" name="role" aria-label="Workspace role for {{ $member->user?->name ?: 'account '.$member->user_id }}">
                                            @foreach ($roles as $roleOption)
                                                <option value="{{ $roleOption }}" @selected($member->role === $roleOption)>{{ ucfirst($roleOption) }}</option>
                                            @endforeach
                                        </select>
                                        <button class="btn btn-sm btn-muted" type="submit">Set</button>
                                    </form>
                                @endif
                            </td>
                            <td>{{ $member->job_title ?: '—' }}</td>
                            <td>
                                @forelse ($member->app_roles ?? [] as $app => $role)
                                    <span class="badge {{ $roleBadges[$role] ?? 'is-gray' }}">{{ \App\Modules\Suite\Support\SuiteApps::name((string) $app) }}: {{ ucfirst($role) }}</span>
                                @empty
                                    <span class="cell-sub">Workspace role only</span>
                                @endforelse
                            </td>
                            <td><span class="badge {{ $statusBadges[$member->status] ?? 'is-gray' }}">{{ ucfirst($member->status) }}</span></td>
                            <td><span class="cell-sub">{{ $member->joined_at?->toDateString() ?? 'Not joined yet' }}</span></td>
                            <td>
                                <div class="row-actions">
                                    @if ($member->user)
                                        <a class="btn btn-sm btn-muted" href="{{ route('admin.suite.user', $member->user) }}">Their seats</a>
                                    @endif
                                    @unless ($member->isOwner())
                                        <form method="POST" action="{{ route('admin.suite.members.destroy', $member) }}"
                                              onsubmit="return confirm('Take this seat away? Their records stay, and they can be seated again.');">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-danger" type="submit">Unseat</button>
                                        </form>
                                    @endunless
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7"><span class="cell-sub">Nobody holds a seat in this workspace.</span></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">What each app is set up to do</h2>
            <span class="cell-sub">Settings are saved by the owning app and read back here; the switch is the platform's hand on the tenant's launcher</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>App</th>
                        <th>Switched on</th>
                        <th>The workspace can open it</th>
                        <th>Who may write</th>
                        <th>Who may configure</th>
                        <th class="num">Settings saved</th>
                        <th>Last touched</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($apps as $slug)
                        @php
                            $meta = \App\Modules\Suite\Support\SuiteApps::app($slug);
                            $row = $settings[$slug] ?? null;
                            $state = $availability[$slug] ?? ['open' => false, 'enabled' => false, 'locked_reason' => null];
                            $lock = $state['open'] ? null : ($lockLabels[$state['locked_reason']] ?? ['is-gray', 'Closed']);
                        @endphp
                        <tr>
                            <td><strong>{{ $meta['name'] }}</strong><span class="cell-sub">{{ $meta['module'] }} module</span></td>
                            <td>
                                <form method="POST" action="{{ route('admin.suite.apps.toggle', ['workspace' => $workspace, 'app' => $slug]) }}" class="ma-status">
                                    @csrf
                                    <label class="switch" title="{{ $state['enabled'] ? 'Close' : 'Open' }} {{ $meta['name'] }} for this workspace">
                                        <input type="hidden" name="open" value="0">
                                        <input type="checkbox" name="open" value="1" @checked($state['enabled'])
                                               onchange="this.form.submit()"
                                               aria-label="{{ $state['enabled'] ? 'Close' : 'Open' }} {{ $meta['name'] }} in {{ $workspace->name }}">
                                        <span class="switch-track" aria-hidden="true"></span>
                                    </label>
                                    <span class="ma-status-label">{{ $state['enabled'] ? 'On' : 'Off' }}</span>
                                    <noscript><button class="btn btn-sm btn-muted" type="submit">Save</button></noscript>
                                </form>
                            </td>
                            <td>
                                @if ($state['open'])
                                    <span class="badge is-green">Opens</span>
                                @else
                                    <span class="badge {{ $lock[0] }}">{{ $lock[1] }}</span>
                                @endif
                            </td>
                            <td><span class="badge {{ $roleBadges[$meta['write']] ?? 'is-gray' }}">{{ ucfirst($meta['write']) }} and above</span></td>
                            <td><span class="badge {{ $roleBadges[$meta['manage']] ?? 'is-gray' }}">{{ ucfirst($meta['manage']) }} and above</span></td>
                            <td class="num">{{ $row ? count($row->settings ?? []) : 0 }}</td>
                            <td><span class="cell-sub">{{ $row?->updated_at?->toDayDateTimeString() ?? 'Never configured' }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="panel-body">
            <p class="cell-sub" style="margin: 0;">
                Switching an app on is not the same as it opening: the licence decides that, and the badge in the next column
                says which of the two refused. Books writes its journal here and nothing else counts the same money: the wallet
                stays the authority for what a business actually holds. A number you do not see on this page was never posted —
                an empty report is shown as empty rather than as zero.
            </p>
        </div>
    </section>

    <div class="form-actions">
        <a class="btn" href="{{ route('admin.suite.index') }}">All workspaces</a>
    </div>
@endsection
