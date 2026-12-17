@extends('admin.layouts.app')

@section('title', 'Approvals')
@section('heading', 'Approvals')
@section('subheading', 'Review top-up receipts, bank accounts and payout requests')

@section('content')
    @include('admin.approvals.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Top-ups waiting</span>
            <span class="stat-value">{{ number_format($counts['topups']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['topup_amount'], config('atutu.payments.currency', 'ATT')) }} to credit</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Payment methods waiting</span>
            <span class="stat-value">{{ number_format($counts['methods']) }}</span>
            <span class="stat-hint">Bank or mobile wallet proof</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Withdrawals waiting</span>
            <span class="stat-value">{{ number_format($counts['withdrawals']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['withdrawal_amount'], config('atutu.wallet.currency', 'ATT')) }} to pay out</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Reviewed today</span>
            <span class="stat-value">{{ number_format($stats['reviewed_today']) }}</span>
            <span class="stat-hint">Top-ups processed since midnight</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Reseller cuts held</span>
            <span class="stat-value">{{ number_format($counts['commissions'] ?? 0) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['commission_amount'] ?? 0, config('atutu.wallet.currency', 'ATT')) }} waiting on a decision</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Programmes to review</span>
            <span class="stat-value">{{ number_format($counts['programs'] ?? 0) }}</span>
            <span class="stat-hint">Shops asking to pay resellers</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Gigs to review</span>
            <span class="stat-value">{{ number_format($counts['gigs'] ?? 0) }}</span>
            <span class="stat-hint">Day work held back from the board</span>
        </div>
        <div class="stat is-teal">
            <span class="stat-label">Gig holds unsettled</span>
            <span class="stat-value">{{ number_format($counts['gig_holds'] ?? 0) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['gig_held_amount'] ?? 0, config('atutu.wallet.currency', 'ATT')) }} still in escrow</span>
        </div>
    </div>

    @if ($tab === 'overview')
        <div class="grid-2">
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Oldest top-ups waiting</h2>
                    <a class="btn btn-sm" href="{{ route('admin.approvals.index', ['tab' => 'topups']) }}">Open queue</a>
                </div>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Top-up</th>
                                <th>Customer</th>
                                <th class="num">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($queues['topups'] as $payment)
                                <tr>
                                    <td>
                                        <div class="cell-main">#{{ $payment->id }}</div>
                                        <div class="cell-sub">{{ $payment->created_at?->format('M j, Y H:i') }}</div>
                                    </td>
                                    <td>
                                        <div class="cell-main"><a href="{{ route('admin.users.show', $payment->user_id) }}">{{ $payment->user?->displayName() ?? 'Deleted member' }}</a></div>
                                        <div class="cell-sub mono">{{ $payment->user?->phone }}</div>
                                    </td>
                                    <td class="num">{{ \App\Modules\Wallet\Support\Money::format($payment->amount, $payment->currency) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="empty">No top-ups are waiting for approval.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Oldest withdrawals waiting</h2>
                    <a class="btn btn-sm" href="{{ route('admin.approvals.index', ['tab' => 'withdrawals']) }}">Open queue</a>
                </div>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Withdrawal</th>
                                <th>Customer</th>
                                <th class="num">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($queues['withdrawals'] as $withdrawal)
                                <tr>
                                    <td>
                                        <div class="cell-main mono">{{ $withdrawal->number }}</div>
                                        <div class="cell-sub">{{ $withdrawal->created_at?->format('M j, Y H:i') }}</div>
                                    </td>
                                    <td>
                                        <div class="cell-main"><a href="{{ route('admin.users.show', $withdrawal->user_id) }}">{{ $withdrawal->user?->displayName() ?? 'Deleted member' }}</a></div>
                                        <div class="cell-sub mono">{{ $withdrawal->user?->phone }}</div>
                                    </td>
                                    <td class="num">{{ \App\Modules\Wallet\Support\Money::format($withdrawal->amount, config('atutu.wallet.currency', 'ATT')) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="empty">No withdrawals are waiting for approval.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Payment methods waiting</h2>
                <a class="btn btn-sm" href="{{ route('admin.approvals.index', ['tab' => 'methods']) }}">Open queue</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Account</th>
                            <th>Customer</th>
                            <th>Holder</th>
                            <th>Requested</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($queues['methods'] as $method)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $method->label() }}</div>
                                    <div class="cell-sub">{{ ucfirst(str_replace('_', ' ', $method->type)) }}</div>
                                </td>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $method->user_id) }}">{{ $method->user?->displayName() ?? 'Deleted member' }}</a></div>
                                    <div class="cell-sub mono">{{ $method->user?->phone }}</div>
                                </td>
                                <td class="cell-sub">{{ $method->holder_name ?: '—' }}</td>
                                <td class="cell-sub">{{ $method->created_at?->format('M j, Y H:i') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="empty">No payment methods are waiting for review.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Reseller cuts waiting</h2>
                <a class="btn btn-sm" href="{{ route('admin.approvals.index', ['tab' => 'commissions']) }}">Open queue</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th>From</th>
                            <th class="num">Commission</th>
                            <th>Waiting since</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($queues['commissions'] as $earning)
                            <tr>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $earning->user_id) }}">{{ $earning->reseller?->displayName() ?? 'Deleted member' }}</a></div>
                                    <div class="cell-sub mono">{{ $earning->reseller?->phone }}</div>
                                </td>
                                <td>
                                    <div class="cell-main">{{ $earning->program?->product?->name ?? 'Sale' }}</div>
                                    <div class="cell-sub mono">{{ $earning->order?->number }}</div>
                                </td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($earning->amount, $earning->currency) }}</td>
                                <td class="cell-sub">{{ $earning->created_at?->format('M j, Y H:i') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="empty">No commissions are being held past the monthly cap.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Day work waiting for the board</h2>
                <a class="btn btn-sm" href="{{ route('admin.approvals.index', ['tab' => 'gigs']) }}">Open queue</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Job</th>
                            <th>Posted by</th>
                            <th class="num">Held</th>
                            <th>Wanted</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($queues['gigs'] ?? [] as $gig)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $gig->title }}</div>
                                    <div class="cell-sub">{{ $gig->area ?: 'Area not given' }} · {{ $gig->slots }} place{{ $gig->slots === 1 ? '' : 's' }}</div>
                                </td>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $gig->poster_user_id) }}">{{ $gig->poster?->displayName() ?? 'Deleted member' }}</a></div>
                                    <div class="cell-sub mono">{{ $gig->poster?->phone }}</div>
                                </td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($gig->escrow_amount, $gig->wage_currency) }}</td>
                                <td class="cell-sub">{{ $gig->duty_on?->format('M j, Y') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="empty">No gigs are waiting to go on the board.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @else
    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">
                @switch($tab)
                    @case('methods')
                        Payment methods waiting for review
                        @break
                    @case('withdrawals')
                        Withdrawals waiting for payout
                        @break
                    @case('programs')
                        Reseller programmes waiting for review
                        @break
                    @case('commissions')
                        Commissions held past a member's monthly cap
                        @break
                    @case('gigs')
                        Day work waiting for the board
                        @break
                    @case('gig_holds')
                        Gigs whose wage bill is still held
                        @break
                    @default
                        Top-ups waiting for approval
                @endswitch
            </h2>
            <form class="filters" method="GET" action="{{ route('admin.approvals.index') }}">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search customer">
                <button class="btn" type="submit">Search</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.approvals.index', ['tab' => $tab]) }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            @if ($tab === 'topups')
                <table class="table">
                    <thead>
                        <tr>
                            <th>Top-up</th>
                            <th>Customer</th>
                            <th>Paid from</th>
                            <th class="num">Amount</th>
                            <th>Receipt</th>
                            <th>Requested</th>
                            <th>Decision</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $payment)
                            <tr>
                                <td>
                                    <div class="cell-main">#{{ $payment->id }}</div>
                                    <div class="cell-sub">{{ $payment->description }}</div>
                                </td>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $payment->user_id) }}">{{ $payment->user?->displayName() ?? 'Deleted member' }}</a></div>
                                    <div class="cell-sub mono">{{ $payment->user?->phone }}</div>
                                </td>
                                <td class="cell-sub">{{ $payment->paymentMethod?->label() ?? '—' }}</td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($payment->amount, $payment->currency) }}</td>
                                <td>
                                    @if ($payment->receipt_path)
                                        <a href="{{ route('admin.approvals.topups.receipt', $payment) }}" target="_blank" rel="noopener">
                                            <img src="{{ route('admin.approvals.topups.receipt', $payment) }}" alt="Top-up receipt" style="height: 48px; width: 48px; object-fit: cover; border-radius: 8px; border: 1px solid var(--line);">
                                        </a>
                                    @else
                                        <span class="cell-sub">No receipt</span>
                                    @endif
                                </td>
                                <td class="cell-sub">{{ $payment->created_at?->format('M j, Y H:i') }}</td>
                                <td>
                                    <div class="profile-actions">
                                        <form method="POST" action="{{ route('admin.approvals.topups.approve', $payment) }}" onsubmit="return confirm('Credit this top-up to the customer wallet?');">
                                            @csrf
                                            <button class="btn btn-success btn-sm" type="submit">Approve</button>
                                        </form>
                                    </div>
                                    <details style="margin-top: 6px;">
                                        <summary class="cell-sub" style="cursor: pointer;">Reject…</summary>
                                        <form method="POST" action="{{ route('admin.approvals.topups.reject', $payment) }}" style="display: flex; gap: 6px; margin-top: 6px;">
                                            @csrf
                                            <input class="input" type="text" name="reason" maxlength="255" required placeholder="Reason">
                                            <button class="btn btn-danger btn-sm" type="submit">Reject</button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="empty">No top-ups are waiting for approval.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @elseif ($tab === 'methods')
                <table class="table">
                    <thead>
                        <tr>
                            <th>Account</th>
                            <th>Customer</th>
                            <th>Holder</th>
                            <th>Proof</th>
                            <th>Requested</th>
                            <th>Decision</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $method)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $method->label() }}</div>
                                    <div class="cell-sub">{{ ucfirst(str_replace('_', ' ', $method->type)) }}@if ($method->last4) · •••• {{ $method->last4 }}@endif</div>
                                </td>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $method->user_id) }}">{{ $method->user?->displayName() ?? 'Deleted member' }}</a></div>
                                    <div class="cell-sub mono">{{ $method->user?->phone }}</div>
                                </td>
                                <td class="cell-sub">{{ $method->holder_name ?: '—' }}</td>
                                <td>
                                    @if ($method->receipt_path)
                                        <a href="{{ route('admin.approvals.methods.receipt', $method) }}" target="_blank" rel="noopener">
                                            <img src="{{ route('admin.approvals.methods.receipt', $method) }}" alt="Payment method proof" style="height: 48px; width: 48px; object-fit: cover; border-radius: 8px; border: 1px solid var(--line);">
                                        </a>
                                    @else
                                        <span class="cell-sub">No proof</span>
                                    @endif
                                </td>
                                <td class="cell-sub">{{ $method->created_at?->format('M j, Y H:i') }}</td>
                                <td>
                                    <form method="POST" action="{{ route('admin.approvals.methods.approve', $method) }}" onsubmit="return confirm('Approve this payment method?');">
                                        @csrf
                                        <button class="btn btn-success btn-sm" type="submit">Approve</button>
                                    </form>
                                    <details style="margin-top: 6px;">
                                        <summary class="cell-sub" style="cursor: pointer;">Reject…</summary>
                                        <form method="POST" action="{{ route('admin.approvals.methods.reject', $method) }}" style="display: flex; gap: 6px; margin-top: 6px;">
                                            @csrf
                                            <input class="input" type="text" name="reason" maxlength="255" required placeholder="Reason">
                                            <button class="btn btn-danger btn-sm" type="submit">Reject</button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="empty">No payment methods are waiting for review.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @elseif ($tab === 'programs')
                <table class="table">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Shop</th>
                            <th class="num">Reseller cut</th>
                            <th>Submitted by</th>
                            <th>Waiting since</th>
                            <th>Decision</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $program)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $program->product?->name ?? 'Product removed' }}</div>
                                    <div class="cell-sub">{{ $program->pitch ?: 'No pitch given' }}</div>
                                </td>
                                <td>
                                    <div class="cell-main">{{ $program->vendor?->name ?? '—' }}</div>
                                    <div class="cell-sub mono">{{ number_format($program->links_count ?? 0) }} selling now</div>
                                </td>
                                <td class="num">{{ \App\Modules\Shop\Services\ResellerService::percent((int) $program->commission_bps) }}</td>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $program->created_by) }}">{{ $program->creator?->displayName() ?? 'Deleted member' }}</a></div>
                                </td>
                                <td class="cell-sub">{{ $program->created_at?->format('M j, Y H:i') }}</td>
                                <td>
                                    <form method="POST" action="{{ route('admin.approvals.reseller.programs.approve', $program) }}" onsubmit="return confirm('Open this product to resellers?');">
                                        @csrf
                                        <button class="btn btn-success btn-sm" type="submit">Approve</button>
                                    </form>
                                    <details style="margin-top: 6px;">
                                        <summary class="cell-sub" style="cursor: pointer;">Send back…</summary>
                                        <form method="POST" action="{{ route('admin.approvals.reseller.programs.reject', $program) }}" style="display: flex; gap: 6px; margin-top: 6px;">
                                            @csrf
                                            <input class="input" type="text" name="reason" maxlength="255" required placeholder="Why not">
                                            <button class="btn btn-danger btn-sm" type="submit">Reject</button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="empty">No reseller programmes are waiting for review.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @elseif ($tab === 'commissions')
                <table class="table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th>Earned from</th>
                            <th class="num">Commission</th>
                            <th>Why it is held</th>
                            <th>Waiting since</th>
                            <th>Decision</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $earning)
                            <tr>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $earning->user_id) }}">{{ $earning->reseller?->displayName() ?? 'Deleted member' }}</a></div>
                                    <div class="cell-sub mono">{{ $earning->reseller?->phone }}</div>
                                </td>
                                <td>
                                    <div class="cell-main">{{ $earning->program?->product?->name ?? 'Sale' }}</div>
                                    <div class="cell-sub mono">{{ $earning->order?->number }}</div>
                                </td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($earning->amount, $earning->currency) }}</td>
                                <td class="cell-sub">{{ $earning->hold_note ?: 'Past the monthly reseller cap' }}</td>
                                <td class="cell-sub">{{ $earning->created_at?->format('M j, Y H:i') }}</td>
                                <td>
                                    <form method="POST" action="{{ route('admin.approvals.reseller.commissions.release', $earning) }}" onsubmit="return confirm('Pay this commission to the member?');">
                                        @csrf
                                        <button class="btn btn-success btn-sm" type="submit">Release</button>
                                    </form>
                                    <details style="margin-top: 6px;">
                                        <summary class="cell-sub" style="cursor: pointer;">Decline…</summary>
                                        <form method="POST" action="{{ route('admin.approvals.reseller.commissions.void', $earning) }}" style="display: flex; gap: 6px; margin-top: 6px;">
                                            @csrf
                                            <input class="input" type="text" name="reason" maxlength="255" required placeholder="Reason">
                                            <button class="btn btn-danger btn-sm" type="submit">Decline</button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="empty">No commissions are being held.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @elseif ($tab === 'gigs')
                <table class="table">
                    <thead>
                        <tr>
                            <th>Job</th>
                            <th>Posted by</th>
                            <th class="num">Wage × places</th>
                            <th class="num">Held</th>
                            <th>Wanted</th>
                            <th>Decision</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $gig)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $gig->title }}</div>
                                    <div class="cell-sub">{{ $gig->description ?: 'No details given' }}</div>
                                </td>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $gig->poster_user_id) }}">{{ $gig->poster?->displayName() ?? 'Deleted member' }}</a></div>
                                    <div class="cell-sub mono">{{ $gig->poster?->phone }}</div>
                                </td>
                                <td class="num">
                                    <div class="cell-main">{{ \App\Modules\Wallet\Support\Money::format($gig->wage_amount, $gig->wage_currency) }}</div>
                                    <div class="cell-sub mono">× {{ $gig->slots }}</div>
                                </td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($gig->escrow_amount, $gig->wage_currency) }}</td>
                                <td>
                                    <div class="cell-main">{{ $gig->duty_on?->format('M j, Y') }}</div>
                                    <div class="cell-sub">{{ $gig->area ?: 'Area not given' }}{{ $gig->starts_at ? ' · '.$gig->starts_at : '' }}</div>
                                </td>
                                <td>
                                    <form method="POST" action="{{ route('admin.approvals.gigs.approve', $gig) }}" onsubmit="return confirm('Put this job on the board?');">
                                        @csrf
                                        <button class="btn btn-success btn-sm" type="submit">Approve</button>
                                    </form>
                                    <details style="margin-top: 6px;">
                                        <summary class="cell-sub" style="cursor: pointer;">Send back…</summary>
                                        <form method="POST" action="{{ route('admin.approvals.gigs.reject', $gig) }}" style="display: flex; gap: 6px; margin-top: 6px;">
                                            @csrf
                                            <input class="input" type="text" name="reason" maxlength="255" required placeholder="Why not">
                                            <button class="btn btn-danger btn-sm" type="submit">Reject</button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="empty">No gigs are waiting for review.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @elseif ($tab === 'gig_holds')
                <table class="table">
                    <thead>
                        <tr>
                            <th>Job</th>
                            <th>Posted by</th>
                            <th class="num">Still held</th>
                            <th class="num">Paid</th>
                            <th>Wanted</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $gig)
                            @php $held = max(0, (int) $gig->escrow_amount - (int) $gig->released_amount - (int) $gig->refunded_amount); @endphp
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $gig->title }}</div>
                                    <div class="cell-sub">{{ $gig->filled_slots }}/{{ $gig->slots }} filled · {{ $gig->waiting_count ?? 0 }} unpaid</div>
                                </td>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $gig->poster_user_id) }}">{{ $gig->poster?->displayName() ?? 'Deleted member' }}</a></div>
                                </td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($held, $gig->wage_currency) }}</td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($gig->released_amount, $gig->wage_currency) }}</td>
                                <td>
                                    <div class="cell-main">{{ $gig->duty_on?->format('M j, Y') }}</div>
                                    <div class="cell-sub">{{ $gig->area ?: 'Area not given' }}</div>
                                </td>
                                <td>
                                    <form method="POST" action="{{ route('admin.approvals.gigs.settle', $gig) }}" style="display: flex; gap: 6px;">
                                        @csrf
                                        <input class="input" type="text" name="reason" maxlength="255" required placeholder="Why it is being settled">
                                        <button class="btn btn-warning btn-sm" type="submit">Settle hold</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="empty">Every gig hold has been paid out or returned.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @else
                <table class="table">
                    <thead>
                        <tr>
                            <th>Withdrawal</th>
                            <th>Customer</th>
                            <th>Pay to</th>
                            <th class="num">Amount</th>
                            <th>Requested</th>
                            <th>Decision</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $withdrawal)
                            <tr>
                                <td>
                                    <div class="cell-main mono">{{ $withdrawal->number }}</div>
                                    <div class="cell-sub">Wallet debit already applied</div>
                                </td>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $withdrawal->user_id) }}">{{ $withdrawal->user?->displayName() ?? 'Deleted member' }}</a></div>
                                    <div class="cell-sub mono">{{ $withdrawal->user?->phone }}</div>
                                </td>
                                <td class="cell-sub">{{ $withdrawal->paymentMethod?->label() ?? '—' }}</td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($withdrawal->amount, config('atutu.wallet.currency', 'ATT')) }}</td>
                                <td class="cell-sub">{{ $withdrawal->created_at?->format('M j, Y H:i') }}</td>
                                <td>
                                    <form method="POST" action="{{ route('admin.approvals.withdrawals.approve', $withdrawal) }}" onsubmit="return confirm('Mark this withdrawal as paid?');">
                                        @csrf
                                        <button class="btn btn-success btn-sm" type="submit">Mark paid</button>
                                    </form>
                                    <details style="margin-top: 6px;">
                                        <summary class="cell-sub" style="cursor: pointer;">Reject…</summary>
                                        <form method="POST" action="{{ route('admin.approvals.withdrawals.reject', $withdrawal) }}" style="display: flex; gap: 6px; margin-top: 6px;">
                                            @csrf
                                            <input class="input" type="text" name="reason" maxlength="255" required placeholder="Reason">
                                            <button class="btn btn-danger btn-sm" type="submit">Reject &amp; refund</button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="empty">No withdrawals are waiting for approval.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @endif
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $items])
        </div>
    </section>
    @endif
@endsection
