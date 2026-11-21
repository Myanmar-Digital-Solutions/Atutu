@extends('admin.layouts.app')

@section('title', 'Cinema')
@section('heading', 'Cinema & movie tickets')
@section('subheading', 'Venues, movies, seat maps, showtimes, check-in and sales')

@section('content')
    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Movies</span>
            <span class="stat-value">{{ number_format($stats['movies']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published']) }} published</span>
        </div>
        <div class="stat">
            <span class="stat-label">Venues</span>
            <span class="stat-value">{{ number_format($stats['venues']) }}</span>
            <span class="stat-hint">Cinemas</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Upcoming showtimes</span>
            <span class="stat-value">{{ number_format($stats['upcoming']) }}</span>
            <span class="stat-hint">{{ number_format($stats['cancelled']) }} cancelled</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Tickets sold</span>
            <span class="stat-value">{{ number_format($stats['tickets']) }}</span>
            <span class="stat-hint">{{ number_format($stats['today_tickets']) }} issued today</span>
        </div>
        <div class="stat">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.cinema.currency', 'MMK')) }} paid</span>
        </div>
        <div class="stat">
            <span class="stat-label">Open queues</span>
            <span class="stat-value">{{ number_format($stats['waitlist']) }}</span>
            <span class="stat-hint">{{ number_format($stats['watchlist']) }} watchlist · {{ number_format($stats['unsettled']) }} unsettled</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Add a cinema venue</h2>
        </div>
        <form method="POST" action="{{ route('admin.cinema.venues.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="venue_name">Name</label>
                    <input class="input" id="venue_name" type="text" name="name" value="{{ old('name') }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="venue_slug">Slug</label>
                    <input class="input" id="venue_slug" type="text" name="slug" value="{{ old('slug') }}" maxlength="140" placeholder="Auto from name">
                </div>
                <div class="field">
                    <label for="venue_city">City</label>
                    <input class="input" id="venue_city" type="text" name="city" value="{{ old('city', 'Yangon') }}" maxlength="120" required>
                </div>
                <div class="field">
                    <label for="screen_count">Screens</label>
                    <input class="input" id="screen_count" type="number" min="1" name="screen_count" value="{{ old('screen_count', 1) }}">
                </div>
                <div class="field full">
                    <label for="venue_address">Address</label>
                    <input class="input" id="venue_address" type="text" name="address" value="{{ old('address') }}" maxlength="255" required>
                </div>
                <div class="field">
                    <label for="venue_phone">Phone</label>
                    <input class="input" id="venue_phone" type="text" name="phone" value="{{ old('phone') }}" maxlength="30">
                </div>
                <div class="field">
                    <label for="venue_provider">Provider member ID</label>
                    <input class="input" id="venue_provider" type="number" min="1" name="provider_user_id" value="{{ old('provider_user_id') }}" placeholder="Platform-run when blank">
                </div>
                <div class="field">
                    <label for="venue_status">Status</label>
                    <select class="select" id="venue_status" name="status">
                        @foreach ($statuses as $status)
                            <option value="{{ $status }}" @selected(old('status', 'draft') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="venue_cover">Cover image URL</label>
                    <input class="input" id="venue_cover" type="url" name="cover_image_url" value="{{ old('cover_image_url') }}" maxlength="500">
                </div>
                <div class="field">
                    <label for="venue_latitude">Latitude</label>
                    <input class="input" id="venue_latitude" type="text" name="latitude" value="{{ old('latitude') }}" placeholder="16.8409">
                </div>
                <div class="field">
                    <label for="venue_longitude">Longitude</label>
                    <input class="input" id="venue_longitude" type="text" name="longitude" value="{{ old('longitude') }}" placeholder="96.1735">
                </div>
                <div class="field">
                    <label for="venue_amenities">Amenities (one per line)</label>
                    <textarea class="input" id="venue_amenities" name="amenities" rows="2" maxlength="2000">{{ old('amenities') }}</textarea>
                </div>
                <div class="field">
                    <label for="venue_description">Description</label>
                    <textarea class="input" id="venue_description" name="description" rows="2" maxlength="5000">{{ old('description') }}</textarea>
                </div>
                <div class="field">
                    <label class="check">
                        <input type="hidden" name="is_featured" value="0">
                        <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured'))>
                        Featured venue
                    </label>
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Create venue</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Add a movie</h2>
        </div>
        <form method="POST" action="{{ route('admin.cinema.movies.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="title">Title</label>
                    <input class="input" id="title" type="text" name="title" value="{{ old('title') }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="movie_slug">Slug</label>
                    <input class="input" id="movie_slug" type="text" name="slug" value="{{ old('slug') }}" maxlength="160" placeholder="Auto from title">
                </div>
                <div class="field">
                    <label for="duration_minutes">Duration (minutes)</label>
                    <input class="input" id="duration_minutes" type="number" min="1" max="600" name="duration_minutes" value="{{ old('duration_minutes', 120) }}" required>
                </div>
                <div class="field">
                    <label for="age_rating">Age rating</label>
                    <select class="select" id="age_rating" name="age_rating">
                        @foreach ($ageRatings as $rating)
                            <option value="{{ $rating }}" @selected(old('age_rating', 'G') === $rating)>{{ $rating }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="language">Language</label>
                    <input class="input" id="language" type="text" name="language" value="{{ old('language', 'English') }}" maxlength="60">
                </div>
                <div class="field">
                    <label for="release_date">Release date</label>
                    <input class="input" id="release_date" type="date" name="release_date" value="{{ old('release_date') }}">
                </div>
                <div class="field">
                    <label for="movie_status">Status</label>
                    <select class="select" id="movie_status" name="status">
                        @foreach (\App\Modules\Cinema\Models\CinemaMovie::STATUSES as $status)
                            <option value="{{ $status }}" @selected(old('status', 'draft') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="poster_url">Poster URL</label>
                    <input class="input" id="poster_url" type="url" name="poster_url" value="{{ old('poster_url') }}" maxlength="500">
                </div>
                <div class="field">
                    <label for="backdrop_url">Backdrop URL</label>
                    <input class="input" id="backdrop_url" type="url" name="backdrop_url" value="{{ old('backdrop_url') }}" maxlength="500">
                </div>
                <div class="field">
                    <label for="trailer_url">Trailer URL</label>
                    <input class="input" id="trailer_url" type="url" name="trailer_url" value="{{ old('trailer_url') }}" maxlength="500">
                </div>
                <div class="field">
                    <label for="genres">Genres (one per line)</label>
                    <textarea class="input" id="genres" name="genres" rows="2" maxlength="500">{{ old('genres') }}</textarea>
                </div>
                <div class="field">
                    <label class="check">
                        <input type="hidden" name="is_featured" value="0">
                        <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured'))>
                        Featured movie
                    </label>
                </div>
                <div class="field full">
                    <label for="synopsis">Synopsis</label>
                    <textarea class="input" id="synopsis" name="synopsis" rows="3" maxlength="5000">{{ old('synopsis') }}</textarea>
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Create movie</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Schedule a showtime</h2>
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
            <h2 class="panel-title">Venues</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Venue</th>
                        <th>City</th>
                        <th class="num">Screens</th>
                        <th class="num">Showtimes</th>
                        <th>Status</th>
                        <th>Actions</th>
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
                            <td class="num">{{ (int) $venue->screen_count }}</td>
                            <td class="num">{{ (int) $venue->showtimes_count }} <span class="cell-sub">({{ (int) $venue->upcoming_showtimes_count }} upcoming)</span></td>
                            <td>
                                <form method="POST" action="{{ route('admin.cinema.venues.status', $venue) }}">
                                    @csrf
                                    <select class="select" name="status" onchange="this.form.submit()">
                                        @foreach ($statuses as $status)
                                            <option value="{{ $status }}" @selected($venue->status === $status)>{{ ucfirst($status) }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            </td>
                            <td>
                                <details class="cell-details">
                                    <summary>Edit</summary>
                                    <form method="POST" action="{{ route('admin.cinema.venues.update', $venue) }}" class="stack-form">
                                        @csrf
                                        <div class="form-grid">
                                            <div class="field">
                                                <label>Name</label>
                                                <input class="input" type="text" name="name" value="{{ $venue->name }}" maxlength="160" required>
                                            </div>
                                            <div class="field">
                                                <label>Slug</label>
                                                <input class="input" type="text" name="slug" value="{{ $venue->slug }}" maxlength="140">
                                            </div>
                                            <div class="field">
                                                <label>City</label>
                                                <input class="input" type="text" name="city" value="{{ $venue->city }}" maxlength="120" required>
                                            </div>
                                            <div class="field">
                                                <label>Screens</label>
                                                <input class="input" type="number" min="1" name="screen_count" value="{{ $venue->screen_count }}">
                                            </div>
                                            <div class="field full">
                                                <label>Address</label>
                                                <input class="input" type="text" name="address" value="{{ $venue->address }}" maxlength="255" required>
                                            </div>
                                            <div class="field">
                                                <label>Phone</label>
                                                <input class="input" type="text" name="phone" value="{{ $venue->phone }}" maxlength="30">
                                            </div>
                                            <div class="field">
                                                <label>Provider member ID</label>
                                                <input class="input" type="number" min="1" name="provider_user_id" value="{{ $venue->provider_user_id }}">
                                            </div>
                                            <div class="field">
                                                <label>Latitude</label>
                                                <input class="input" type="text" name="latitude" value="{{ $venue->latitude }}">
                                            </div>
                                            <div class="field">
                                                <label>Longitude</label>
                                                <input class="input" type="text" name="longitude" value="{{ $venue->longitude }}">
                                            </div>
                                            <div class="field">
                                                <label>Cover image URL</label>
                                                <input class="input" type="url" name="cover_image_url" value="{{ $venue->cover_image_url }}" maxlength="500">
                                            </div>
                                            <div class="field">
                                                <label>Amenities (one per line)</label>
                                                <textarea class="input" name="amenities" rows="2">{{ implode("\n", $venue->amenities ?? []) }}</textarea>
                                            </div>
                                            <div class="field">
                                                <label>Status</label>
                                                <select class="select" name="status">
                                                    @foreach ($statuses as $status)
                                                        <option value="{{ $status }}" @selected($venue->status === $status)>{{ ucfirst($status) }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label class="check">
                                                    <input type="hidden" name="is_featured" value="0">
                                                    <input type="checkbox" name="is_featured" value="1" @checked($venue->is_featured)>
                                                    Featured
                                                </label>
                                            </div>
                                            <div class="field full">
                                                <label>Description</label>
                                                <textarea class="input" name="description" rows="2">{{ $venue->description }}</textarea>
                                            </div>
                                        </div>
                                        <button class="btn btn-primary" type="submit">Save venue</button>
                                    </form>
                                </details>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty">No venues yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Movies</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Movie</th>
                        <th>Rating</th>
                        <th class="num">Duration</th>
                        <th class="num">Upcoming showtimes</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($movies as $movie)
                        <tr>
                            <td>
                                <strong>{{ $movie->title }}</strong>
                                <span class="cell-sub">{{ $movie->slug }}</span>
                            </td>
                            <td>{{ $movie->age_rating }}</td>
                            <td class="num">{{ (int) $movie->duration_minutes }} min</td>
                            <td class="num">{{ (int) $movie->upcoming_showtimes_count }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.cinema.movies.status', $movie) }}">
                                    @csrf
                                    <select class="select" name="status" onchange="this.form.submit()">
                                        @foreach (\App\Modules\Cinema\Models\CinemaMovie::STATUSES as $status)
                                            <option value="{{ $status }}" @selected($movie->status === $status)>{{ ucfirst($status) }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            </td>
                            <td>
                                <details class="cell-details">
                                    <summary>Edit</summary>
                                    <form method="POST" action="{{ route('admin.cinema.movies.update', $movie) }}" class="stack-form">
                                        @csrf
                                        <div class="form-grid">
                                            <div class="field">
                                                <label>Title</label>
                                                <input class="input" type="text" name="title" value="{{ $movie->title }}" maxlength="160" required>
                                            </div>
                                            <div class="field">
                                                <label>Slug</label>
                                                <input class="input" type="text" name="slug" value="{{ $movie->slug }}" maxlength="160">
                                            </div>
                                            <div class="field">
                                                <label>Duration (minutes)</label>
                                                <input class="input" type="number" min="1" max="600" name="duration_minutes" value="{{ $movie->duration_minutes }}" required>
                                            </div>
                                            <div class="field">
                                                <label>Age rating</label>
                                                <select class="select" name="age_rating">
                                                    @foreach ($ageRatings as $rating)
                                                        <option value="{{ $rating }}" @selected($movie->age_rating === $rating)>{{ $rating }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Language</label>
                                                <input class="input" type="text" name="language" value="{{ $movie->language }}" maxlength="60">
                                            </div>
                                            <div class="field">
                                                <label>Release date</label>
                                                <input class="input" type="date" name="release_date" value="{{ optional($movie->release_date)->toDateString() }}">
                                            </div>
                                            <div class="field">
                                                <label>Poster URL</label>
                                                <input class="input" type="url" name="poster_url" value="{{ $movie->poster_url }}" maxlength="500">
                                            </div>
                                            <div class="field">
                                                <label>Genres (one per line)</label>
                                                <textarea class="input" name="genres" rows="2">{{ implode("\n", $movie->genres ?? []) }}</textarea>
                                            </div>
                                            <div class="field">
                                                <label>Status</label>
                                                <select class="select" name="status">
                                                    @foreach (\App\Modules\Cinema\Models\CinemaMovie::STATUSES as $status)
                                                        <option value="{{ $status }}" @selected($movie->status === $status)>{{ ucfirst($status) }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label class="check">
                                                    <input type="hidden" name="is_featured" value="0">
                                                    <input type="checkbox" name="is_featured" value="1" @checked($movie->is_featured)>
                                                    Featured
                                                </label>
                                            </div>
                                            <div class="field full">
                                                <label>Synopsis</label>
                                                <textarea class="input" name="synopsis" rows="2">{{ $movie->synopsis }}</textarea>
                                            </div>
                                        </div>
                                        <button class="btn btn-primary" type="submit">Save movie</button>
                                    </form>
                                </details>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty">No movies yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Showtimes</h2>
        </div>
        <form method="GET" action="{{ route('admin.cinema.index') }}" class="filter-bar">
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
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Check in a ticket</h2>
        </div>
        <form method="POST" action="{{ route('admin.cinema.check-in') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="checkin_showtime">Showtime</label>
                    <select class="select" id="checkin_showtime" name="cinema_showtime_id" required>
                        @foreach ($showtimes->where('status', \App\Modules\Cinema\Models\CinemaShowtime::STATUS_SCHEDULED) as $showtime)
                            <option value="{{ $showtime->id }}">{{ $showtime->starts_at?->format('M j H:i') }} · {{ $showtime->movie?->title }} · {{ $showtime->screen_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="checkin_code">Ticket code</label>
                    <input class="input" id="checkin_code" type="text" name="code" maxlength="40" placeholder="CT..." required>
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Check in ticket</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent orders</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Movie</th>
                        <th>Buyer</th>
                        <th>Seats</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        <tr>
                            <td>{{ $order->reference }}</td>
                            <td>{{ $order->showtime?->movie?->title }}</td>
                            <td>{{ $order->buyer?->name }}</td>
                            <td>{{ $order->tickets->pluck('seat')->filter()->implode(', ') ?: 'GA' }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $order->total, $order->currency) }}</td>
                            <td>
                                <span class="badge {{ $order->status === 'paid' ? 'is-green' : 'is-red' }}">{{ $order->status }}</span>
                            </td>
                            <td>
                                @if ($order->status === \App\Modules\Cinema\Models\CinemaOrder::STATUS_PAID)
                                    <form method="POST" action="{{ route('admin.cinema.orders.refund', $order) }}">
                                        @csrf
                                        <button class="btn" type="submit">Refund</button>
                                    </form>
                                @else
                                    <span class="cell-sub">Refunded</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No orders yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent tickets</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Movie</th>
                        <th>Venue</th>
                        <th>Seat</th>
                        <th>Status</th>
                        <th>Checked in</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($tickets as $ticket)
                        <tr>
                            <td>{{ $ticket->code }}</td>
                            <td>{{ $ticket->showtime?->movie?->title }}</td>
                            <td>{{ $ticket->showtime?->venue?->name }}</td>
                            <td>{{ $ticket->seat ?: 'GA' }}</td>
                            <td><span class="badge {{ $ticket->status === 'valid' ? 'is-green' : ($ticket->status === 'used' ? 'is-blue' : 'is-red') }}">{{ $ticket->status }}</span></td>
                            <td>{{ $ticket->checked_in_at?->format('M j H:i') ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty">No tickets yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Waitlist</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Movie</th>
                        <th>Starts</th>
                        <th class="num">Seats</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($waitlist as $entry)
                        <tr>
                            <td>{{ $entry->user?->name }}</td>
                            <td>{{ $entry->showtime?->movie?->title }}</td>
                            <td>{{ $entry->showtime?->starts_at?->format('M j, Y H:i') }}</td>
                            <td class="num">{{ (int) $entry->quantity }}</td>
                            <td>{{ $entry->status }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty">No open waitlist entries.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
