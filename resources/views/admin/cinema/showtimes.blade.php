@extends('admin.layouts.app')

@section('title', 'Cinema showtimes')
@section('heading', 'Cinema showtimes')
@section('subheading', 'Screens, seat maps, scheduling and cancellations')

@section('content')
    @include('admin.cinema.partials.tabs')

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Schedule a showtime</h2>
            <span class="badge is-gray">Leave seat rows blank for general admission</span>
        </div>
        <form method="POST" action="{{ route('admin.cinema.showtimes.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="cinema_venue_id">Venue</label>
                    <select class="select" id="cinema_venue_id" name="cinema_venue_id" required>
                        @foreach ($venues as $venue)
                            <option value="{{ $venue->id }}" @selected((int) old('cinema_venue_id') === (int) $venue->id)>{{ $venue->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="cinema_movie_id">Movie</label>
                    <select class="select" id="cinema_movie_id" name="cinema_movie_id" required>
                        @foreach ($movies as $movie)
                            <option value="{{ $movie->id }}" @selected((int) old('cinema_movie_id') === (int) $movie->id)>{{ $movie->title }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="screen_name">Screen</label>
                    <input class="input" id="screen_name" type="text" name="screen_name" value="{{ old('screen_name', 'Screen 1') }}" maxlength="80" required>
                </div>
                <div class="field">
                    <label for="starts_at">Starts at</label>
                    <input class="input" id="starts_at" type="datetime-local" name="starts_at" value="{{ old('starts_at') }}" required>
                </div>
                <div class="field">
                    <label for="base_price">Base price</label>
                    <input class="input" id="base_price" type="number" min="0" name="base_price" value="{{ old('base_price', 5000) }}" required>
                </div>
                <div class="field">
                    <label for="total_seats">Total seats (general admission)</label>
                    <input class="input" id="total_seats" type="number" min="1" name="total_seats" value="{{ old('total_seats', 120) }}">
                </div>
                <div class="field">
                    <label for="seat_rows">Seat rows (numbered seats)</label>
                    <input class="input" id="seat_rows" type="number" min="1" max="52" name="seat_rows" value="{{ old('seat_rows') }}" placeholder="Leave blank for general admission">
                </div>
                <div class="field">
                    <label for="seats_per_row">Seats per row</label>
                    <input class="input" id="seats_per_row" type="number" min="1" max="60" name="seats_per_row" value="{{ old('seats_per_row') }}">
                </div>
                <div class="field">
                    <label for="aisle_after">Aisle after seat</label>
                    <input class="input" id="aisle_after" type="number" min="0" name="aisle_after" value="{{ old('aisle_after') }}">
                </div>
                <div class="field">
                    <label for="sales_start_at">Sales open</label>
                    <input class="input" id="sales_start_at" type="datetime-local" name="sales_start_at" value="{{ old('sales_start_at') }}">
                </div>
                <div class="field">
                    <label for="sales_end_at">Sales close</label>
                    <input class="input" id="sales_end_at" type="datetime-local" name="sales_end_at" value="{{ old('sales_end_at') }}">
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Schedule showtime</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Showtimes</h2>
            <span class="badge is-gray">{{ number_format($showtimes->total()) }} matching</span>
        </div>
        <form method="GET" action="{{ route('admin.cinema.showtimes') }}" class="filter-bar">
            <select class="select" name="venue_id">
                <option value="">All venues</option>
                @foreach ($venues as $venue)
                    <option value="{{ $venue->id }}" @selected((int) ($filters['venue_id'] ?? 0) === (int) $venue->id)>{{ $venue->name }}</option>
                @endforeach
            </select>
            <select class="select" name="movie_id">
                <option value="">All movies</option>
                @foreach ($movies as $movie)
                    <option value="{{ $movie->id }}" @selected((int) ($filters['movie_id'] ?? 0) === (int) $movie->id)>{{ $movie->title }}</option>
                @endforeach
            </select>
            <select class="select" name="showtime_status">
                <option value="">Any status</option>
                @foreach (\App\Modules\Cinema\Models\CinemaShowtime::STATUSES as $status)
                    <option value="{{ $status }}" @selected(($filters['showtime_status'] ?? '') === $status)>{{ ucfirst($status) }}</option>
                @endforeach
            </select>
            <button class="btn" type="submit">Filter</button>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Movie</th>
                        <th>Venue</th>
                        <th>Starts</th>
                        <th class="num">Seats sold</th>
                        <th class="num">Orders</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($showtimes as $showtime)
                        <tr>
                            <td>{{ $showtime->movie?->title }}</td>
                            <td>{{ $showtime->venue?->name }} &middot; {{ $showtime->screen_name }}</td>
                            <td>{{ $showtime->starts_at?->format('M j, Y H:i') }}</td>
                            <td class="num">{{ (int) $showtime->seats_sold }} / {{ (int) $showtime->total_seats }}</td>
                            <td class="num">{{ (int) $showtime->orders_count }}</td>
                            <td>
                                <span class="badge {{ $showtime->status === 'scheduled' ? 'is-green' : ($showtime->status === 'cancelled' ? 'is-red' : '') }}">{{ $showtime->status }}</span>
                            </td>
                            <td>
                                @if ($showtime->status !== \App\Modules\Cinema\Models\CinemaShowtime::STATUS_CANCELLED)
                                    <details class="cell-details">
                                        <summary>Manage</summary>
                                        <form method="POST" action="{{ route('admin.cinema.showtimes.reschedule', $showtime) }}" class="stack-form">
                                            @csrf
                                            <div class="field">
                                                <label>New start</label>
                                                <input class="input" type="datetime-local" name="starts_at" value="{{ $showtime->starts_at?->format('Y-m-d\TH:i') }}" required>
                                            </div>
                                            <div class="field">
                                                <label>Screen</label>
                                                <input class="input" type="text" name="screen_name" value="{{ $showtime->screen_name }}" maxlength="80">
                                            </div>
                                            <div class="field">
                                                <label>Base price</label>
                                                <input class="input" type="number" min="0" name="base_price" value="{{ (int) $showtime->base_price }}">
                                            </div>
                                            <button class="btn" type="submit">Reschedule</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.cinema.showtimes.cancel', $showtime) }}" class="stack-form" onsubmit="return confirm('Cancel this showtime and refund every paid order?');">
                                            @csrf
                                            <div class="field">
                                                <label>Cancel reason</label>
                                                <input class="input" type="text" name="reason" maxlength="300" placeholder="Screen maintenance">
                                            </div>
                                            <button class="btn btn-danger" type="submit">Cancel &amp; refund</button>
                                        </form>
                                    </details>
                                @else
                                    <span class="cell-sub">{{ $showtime->cancel_reason ?: 'Cancelled' }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No showtimes match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $showtimes])
    </section>
@endsection
