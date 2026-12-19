@extends('admin.layouts.app')

@section('title', 'Borrowing ledger')
@section('heading', 'Borrowing ledger')
@section('subheading', 'Every loan, what it was charged at, and when the cycle comes around again')

@section('content')
    @if (session('error'))
        <div class="flash is-error" role="alert">{{ session('error') }}</div>
    @endif

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Open now</span>
            <span class="stat-value">{{ number_format($counts['open']) }}</span>
            <span class="stat-hint">A member may hold {{ $cycle['max_active'] }} at once</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Due to be billed</span>
            <span class="stat-value">{{ number_format($counts['due']) }}</span>
            <span class="stat-hint">The scheduler runs this every minute</span>
        </div>
        <div class="stat">
            <span class="stat-label">Past their end date</span>
            <span class="stat-value">{{ number_format($counts['overdue']) }}</span>
            <span class="stat-hint">{{ $cycle['grace_days'] }} days of grace before they close</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Closed out</span>
            <span class="stat-value">{{ number_format($counts['expired']) }}</span>
            <span class="stat-hint">Expired loans, not cancelled by hand</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.ebooks.rentals') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search a title or a member">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="open" @selected($state === 'open')>Open loans</option>
                    <option value="due" @selected($state === 'due')>Waiting to be billed</option>
                    <option value="overdue" @selected($state === 'overdue')>Past their end date</option>
                    <option value="expired" @selected($state === 'expired')>Expired</option>
                    <option value="cancelled" @selected($state === 'cancelled')>Cancelled</option>
                    <option value="all" @selected($state === 'all')>Everything</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'open')
                    <a class="btn btn-muted" href="{{ route('admin.ebooks.rentals') }}">Reset</a>
                @endif
            </form>
            <form method="POST" action="{{ route('admin.ebooks.rentals.settle') }}" onsubmit="return confirm('Run the collection cycle now? Members are reminded and billed for the periods that came due.')">
                @csrf
                <button class="btn btn-primary" type="submit">Run the cycle</button>
            </form>
        </div>
        <div class="panel-body">
            <p class="cell-sub">
                Advertised at {{ number_format($cycle['daily_rate'], 1) }} a day, collected every {{ $cycle['period_days'] }} days,
                and a club window opens {{ $cycle['club_titles'] }} titles. Members are reminded
                {{ $cycle['remind_hours'] }} hours before a collection. Closing a loan here does not move money —
                a member cancelling from their own shelf is refunded the unused days.
            </p>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Title</th>
                        <th>Member</th>
                        <th>Plan</th>
                        <th class="num">Rate</th>
                        <th class="num">Days</th>
                        <th class="num">Billed</th>
                        <th class="num">Refunded</th>
                        <th>Window</th>
                        <th>State</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rentals as $rental)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.shop.products.show', $rental->product_id) }}">{{ $rental->product?->name ?: 'Title #'.$rental->product_id }}</a>
                                </div>
                                <div class="cell-sub">{{ $rental->product?->author_name ?: '—' }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $rental->user?->name ?: 'Member #'.$rental->user_id }}</div>
                                <div class="cell-sub">{{ $rental->user?->username ? '@'.$rental->user->username : ($rental->user?->phone ?: '—') }}</div>
                            </td>
                            <td><span class="badge is-gray">{{ $rental->plan?->name ?: 'Default rate' }}</span></td>
                            <td class="num">{{ number_format((float) $rental->daily_rate, 2) }}</td>
                            <td class="num">{{ number_format($rental->days_billed) }}</td>
                            <td class="num">{{ number_format($rental->amount_billed) }}</td>
                            <td class="num">{{ $rental->refund_amount ? number_format($rental->refund_amount) : '—' }}</td>
                            <td class="cell-sub">
                                {{ $rental->started_at?->format('Y-m-d') ?: '—' }} → {{ $rental->ends_at?->format('Y-m-d') ?: '—' }}
                                @if ($rental->status === \App\Modules\EBooks\Models\EBookRental::STATUS_ACTIVE && $rental->isOpen())
                                    <div>{{ $rental->daysLeft() }} day{{ $rental->daysLeft() === 1 ? '' : 's' }} left</div>
                                @endif
                            </td>
                            <td>
                                <span class="badge is-{{ $rental->status === 'active' ? 'green' : ($rental->status === 'expired' ? 'amber' : 'gray') }}">
                                    {{ ucfirst($rental->status) }}
                                </span>
                                @if ($rental->auto_renew)
                                    <div class="cell-sub">renews {{ $rental->next_bill_at?->format('M j') ?: '—' }}</div>
                                @endif
                                @if ($rental->cancel_reason)
                                    <div class="cell-sub">{{ $rental->cancel_reason }}</div>
                                @endif
                            </td>
                            <td>
                                @if ($rental->status === \App\Modules\EBooks\Models\EBookRental::STATUS_ACTIVE)
                                    <form method="POST" action="{{ route('admin.ebooks.rentals.close', $rental) }}"
                                          onsubmit="return confirm('Stop this loan now? No refund is moved from the desk.')">
                                        @csrf
                                        <input class="input" type="text" name="reason" maxlength="200" placeholder="Reason (optional)" style="min-width:140px;">
                                        <button class="btn btn-sm btn-danger" type="submit">Close</button>
                                    </form>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="empty">No loans match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $rentals])
    </section>
@endsection
