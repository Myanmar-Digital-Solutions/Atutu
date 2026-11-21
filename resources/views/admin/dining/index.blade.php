@extends('admin.layouts.app')

@section('title', 'Dining')
@section('heading', 'Dining & table reservations')
@section('subheading', 'Restaurants, tables and reservation deposits')

@section('content')
    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Restaurants</span>
            <span class="stat-value">{{ number_format($stats['venues']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published']) }} published</span>
        </div>
        <div class="stat">
            <span class="stat-label">Tables</span>
            <span class="stat-value">{{ number_format($stats['tables']) }}</span>
            <span class="stat-hint">Active tables</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Reservations</span>
            <span class="stat-value">{{ number_format($stats['reservations']) }}</span>
            <span class="stat-hint">{{ number_format($stats['upcoming']) }} upcoming</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Deposits</span>
            <span class="stat-value">{{ number_format($stats['deposits']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.dining.currency', 'MMK')) }} collected</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Add a restaurant</h2>
            <span class="badge is-gray">Tables use "Name:Capacity" per line</span>
        </div>
        <form method="POST" action="{{ route('admin.dining.venues.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="name">Name</label>
                    <input class="input" id="name" type="text" name="name" value="{{ old('name') }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="slug">Slug</label>
                    <input class="input" id="slug" type="text" name="slug" value="{{ old('slug') }}" maxlength="140" placeholder="Auto from name">
                </div>
                <div class="field">
                    <label for="cuisine">Cuisine</label>
                    <input class="input" id="cuisine" type="text" name="cuisine" value="{{ old('cuisine') }}" maxlength="80" required>
                </div>
                <div class="field">
                    <label for="price_level">Price level</label>
                    <select class="select" id="price_level" name="price_level">
                        @foreach ([1, 2, 3, 4] as $level)
                            <option value="{{ $level }}" @selected((int) old('price_level', 2) === $level)>{{ str_repeat('$', $level) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="city">City</label>
                    <input class="input" id="city" type="text" name="city" value="{{ old('city', 'Yangon') }}" maxlength="120" required>
                </div>
                <div class="field">
                    <label for="area">Area</label>
                    <input class="input" id="area" type="text" name="area" value="{{ old('area') }}" maxlength="120">
                </div>
                <div class="field full">
                    <label for="address">Address</label>
                    <input class="input" id="address" type="text" name="address" value="{{ old('address') }}" maxlength="255" required>
                </div>
                <div class="field">
                    <label for="phone">Phone</label>
                    <input class="input" id="phone" type="text" name="phone" value="{{ old('phone') }}" maxlength="30">
                </div>
                <div class="field">
                    <label for="deposit_amount">Deposit per reservation</label>
                    <input class="input" id="deposit_amount" type="number" min="0" name="deposit_amount" value="{{ old('deposit_amount', 0) }}">
                </div>
                <div class="field">
                    <label for="provider_user_id">Provider member ID</label>
                    <input class="input" id="provider_user_id" type="number" min="1" name="provider_user_id" value="{{ old('provider_user_id') }}" placeholder="Platform-run when blank">
                </div>
                <div class="field">
                    <label for="status">Status</label>
                    <select class="select" id="status" name="status">
                        @foreach ($statuses as $status)
                            <option value="{{ $status }}" @selected(old('status', 'draft') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="cover_image_url">Cover image URL</label>
                    <input class="input" id="cover_image_url" type="url" name="cover_image_url" value="{{ old('cover_image_url') }}" maxlength="500">
                </div>
                <div class="field">
                    <label class="check">
                        <input type="hidden" name="is_featured" value="0">
                        <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured'))>
                        Featured restaurant
                    </label>
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="5000">{{ old('description') }}</textarea>
                </div>
                <div class="field">
                    <label for="amenities">Amenities (one per line)</label>
                    <textarea class="input" id="amenities" name="amenities" rows="3" maxlength="2000">{{ old('amenities') }}</textarea>
                </div>
                <div class="field">
                    <label for="tables">Tables (Name:Capacity per line)</label>
                    <textarea class="input" id="tables" name="tables" rows="3" placeholder="Window 1:2&#10;Family:6">{{ old('tables') }}</textarea>
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Create restaurant</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Restaurants</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Restaurant</th>
                        <th>City</th>
                        <th>Cuisine</th>
                        <th class="num">Tables</th>
                        <th class="num">Reservations</th>
                        <th>Status</th>
                        <th>Add table</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($venues as $venue)
                        <tr>
                            <td>
                                <strong>{{ $venue->name }}</strong>
                                <span class="cell-sub">{{ $venue->slug }}</span>
                            </td>
                            <td>{{ $venue->city }}</td>
                            <td>{{ $venue->cuisine }}</td>
                            <td class="num">{{ (int) $venue->tables_count }}</td>
                            <td class="num">{{ (int) $venue->reservations_count }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.dining.venues.status', $venue) }}">
                                    @csrf
                                    <select class="select" name="status" onchange="this.form.submit()">
                                        @foreach ($statuses as $status)
                                            <option value="{{ $status }}" @selected($venue->status === $status)>{{ ucfirst($status) }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.dining.venues.tables.store', $venue) }}" class="filters">
                                    @csrf
                                    <input class="input" type="text" name="name" placeholder="Table name" maxlength="80" required>
                                    <input class="input" type="number" name="capacity" min="1" max="50" value="2" style="max-width: 5rem;" required>
                                    <button class="btn" type="submit">Add</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No restaurants yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent reservations</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Restaurant</th>
                        <th>Guest</th>
                        <th>Date & time</th>
                        <th class="num">Party</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reservations as $reservation)
                        <tr>
                            <td>{{ $reservation->reference }}</td>
                            <td>{{ $reservation->venue?->name }}</td>
                            <td>
                                {{ $reservation->guest_name }}
                                <span class="cell-sub">{{ $reservation->guest_phone }}</span>
                            </td>
                            <td>{{ $reservation->reservation_date?->format('M j, Y') }} {{ $reservation->reservation_time }}</td>
                            <td class="num">{{ (int) $reservation->party_size }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $reservation->total, $reservation->currency) }}</td>
                            <td>
                                <span class="badge {{ in_array($reservation->status, ['cancelled', 'no_show'], true) ? 'is-red' : ($reservation->status === 'completed' ? 'is-green' : 'is-gray') }}">
                                    {{ $reservation->status }}
                                </span>
                            </td>
                            <td>
                                <div class="filters">
                                    @if ($reservation->status === 'confirmed')
                                        <form method="POST" action="{{ route('admin.dining.reservations.seat', $reservation) }}">
                                            @csrf
                                            <button class="btn" type="submit">Seat</button>
                                        </form>
                                    @endif
                                    @if (in_array($reservation->status, ['confirmed', 'seated'], true))
                                        <form method="POST" action="{{ route('admin.dining.reservations.complete', $reservation) }}">
                                            @csrf
                                            <button class="btn" type="submit">Complete</button>
                                        </form>
                                    @endif
                                    @if (in_array($reservation->status, ['confirmed', 'seated'], true))
                                        <form method="POST" action="{{ route('admin.dining.reservations.cancel', $reservation) }}">
                                            @csrf
                                            <button class="btn" type="submit">Refund</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty">No reservations yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
