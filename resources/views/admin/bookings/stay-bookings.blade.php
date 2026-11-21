@extends('admin.layouts.app')

@section('title', 'Stay bookings')
@section('heading', 'Stays')
@section('subheading', 'Every property reservation and its payment state')

@section('content')
    @include('admin.bookings.partials.tabs')

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.stays.bookings.index') }}">
                <input class="input" type="search" name="q" value="{{ request('q') }}" placeholder="Reference or guest name">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="">All statuses</option>
                    @foreach (\App\Modules\Bookings\Models\BookingStay::STATUSES as $status)
                        <option value="{{ $status }}" @selected(request('status') === $status)>{{ str_replace('_', ' ', ucfirst($status)) }}</option>
                    @endforeach
                </select>
                <select class="select" name="property_id" onchange="this.form.submit()">
                    <option value="">All properties</option>
                    @foreach ($properties as $property)
                        <option value="{{ $property->id }}" @selected((int) request('property_id') === (int) $property->id)>{{ $property->name }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected(request('sort', 'newest') === 'newest')>Newest</option>
                    <option value="check_in" @selected(request('sort') === 'check_in')>Check-in date</option>
                    <option value="total" @selected(request('sort') === 'total')>Highest value</option>
                </select>
                <input class="input" type="date" name="from" value="{{ request('from') }}">
                <input class="input" type="date" name="to" value="{{ request('to') }}">
                <button class="btn" type="submit">Filter</button>
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Guest</th>
                        <th>Property</th>
                        <th>Stay</th>
                        <th class="num">Nights</th>
                        <th class="num">Total</th>
                        <th>Payment</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($stays as $stay)
                        <tr>
                            <td>
                                <a class="link" href="{{ route('admin.stays.bookings.show', $stay) }}">{{ $stay->reference }}</a>
                                <span class="cell-sub">{{ $stay->created_at?->format('M j, Y H:i') }}</span>
                            </td>
                            <td>
                                {{ $stay->guest_name }}
                                <span class="cell-sub">{{ $stay->guest_phone ?? $stay->guest?->email }}</span>
                            </td>
                            <td>
                                {{ $stay->property?->name ?? '—' }}
                                <span class="cell-sub">{{ $stay->roomType?->name }}</span>
                            </td>
                            <td>{{ $stay->check_in?->format('M j') }} → {{ $stay->check_out?->format('M j, Y') }}</td>
                            <td class="num">{{ (int) $stay->nights }} × {{ (int) $stay->rooms }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $stay->total, $stay->currency) }}</td>
                            <td><span class="badge {{ $stay->payment_status === 'refunded' ? 'is-amber' : 'is-green' }}">{{ $stay->payment_status }}</span></td>
                            <td>
                                <span class="badge {{ $stay->status === 'cancelled' ? 'is-red' : ($stay->status === 'completed' ? 'is-gray' : 'is-green') }}">
                                    {{ str_replace('_', ' ', $stay->status) }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty">No stays match the filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
