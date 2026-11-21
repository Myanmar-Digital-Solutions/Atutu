@extends('admin.layouts.app')

@section('title', 'Tours')
@section('heading', 'Tours & activities')
@section('subheading', 'Departures, travellers and payouts')

@section('content')
    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Tours</span>
            <span class="stat-value">{{ number_format($stats['tours']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published']) }} published</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Upcoming departures</span>
            <span class="stat-value">{{ number_format($stats['upcoming']) }}</span>
            <span class="stat-hint">On sale</span>
        </div>
        <div class="stat">
            <span class="stat-label">Bookings</span>
            <span class="stat-value">{{ number_format($stats['bookings']) }}</span>
            <span class="stat-hint">{{ number_format($stats['travellers']) }} travellers</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.tours.currency', 'MMK')) }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Create a tour</h2>
        </div>
        <form method="POST" action="{{ route('admin.tours.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="title">Title</label>
                    <input class="input" id="title" type="text" name="title" value="{{ old('title') }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="slug">Slug</label>
                    <input class="input" id="slug" type="text" name="slug" value="{{ old('slug') }}" maxlength="160" placeholder="Auto from title">
                </div>
                <div class="field">
                    <label for="category">Category</label>
                    <select class="select" id="category" name="category">
                        @foreach ($categories as $category)
                            <option value="{{ $category }}" @selected(old('category', 'day_trip') === $category)>{{ ucwords(str_replace('_', ' ', $category)) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="city">City</label>
                    <input class="input" id="city" type="text" name="city" value="{{ old('city', 'Yangon') }}" maxlength="120" required>
                </div>
                <div class="field">
                    <label for="meeting_point">Meeting point</label>
                    <input class="input" id="meeting_point" type="text" name="meeting_point" value="{{ old('meeting_point') }}" maxlength="255">
                </div>
                <div class="field">
                    <label for="duration_minutes">Duration (minutes)</label>
                    <input class="input" id="duration_minutes" type="number" min="30" name="duration_minutes" value="{{ old('duration_minutes', 480) }}" required>
                </div>
                <div class="field">
                    <label for="base_price">Base price per person</label>
                    <input class="input" id="base_price" type="number" min="0" name="base_price" value="{{ old('base_price', 0) }}" required>
                </div>
                <div class="field">
                    <label for="operator_name">Operator</label>
                    <input class="input" id="operator_name" type="text" name="operator_name" value="{{ old('operator_name') }}" maxlength="160">
                </div>
                <div class="field">
                    <label for="provider_user_id">Provider member ID</label>
                    <input class="input" id="provider_user_id" type="number" min="1" name="provider_user_id" value="{{ old('provider_user_id') }}" placeholder="Platform-run when blank">
                </div>
                <div class="field">
                    <label for="min_participants">Min participants</label>
                    <input class="input" id="min_participants" type="number" min="1" name="min_participants" value="{{ old('min_participants', 1) }}">
                </div>
                <div class="field">
                    <label for="max_participants">Max participants</label>
                    <input class="input" id="max_participants" type="number" min="1" name="max_participants" value="{{ old('max_participants', 10) }}">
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
                        Featured tour
                    </label>
                </div>
                <div class="field full">
                    <label for="summary">Summary</label>
                    <input class="input" id="summary" type="text" name="summary" value="{{ old('summary') }}" maxlength="300">
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="8000">{{ old('description') }}</textarea>
                </div>
                <div class="field">
                    <label for="includes">Includes (one per line)</label>
                    <textarea class="input" id="includes" name="includes" rows="3" maxlength="3000">{{ old('includes') }}</textarea>
                </div>
                <div class="field">
                    <label for="excludes">Excludes (one per line)</label>
                    <textarea class="input" id="excludes" name="excludes" rows="3" maxlength="3000">{{ old('excludes') }}</textarea>
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Create tour</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Schedule a departure</h2>
        </div>
        <form method="POST" action="{{ route('admin.tours.departures.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="tour_id">Tour</label>
                    <select class="select" id="tour_id" name="tour_id" required>
                        @foreach ($tours as $tour)
                            <option value="{{ $tour->id }}" @selected((int) old('tour_id') === (int) $tour->id)>{{ $tour->title }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="starts_at">Starts at</label>
                    <input class="input" id="starts_at" type="datetime-local" name="starts_at" value="{{ old('starts_at') }}" required>
                </div>
                <div class="field">
                    <label for="capacity">Capacity</label>
                    <input class="input" id="capacity" type="number" min="1" name="capacity" value="{{ old('capacity', 12) }}" required>
                </div>
                <div class="field">
                    <label for="price">Price override</label>
                    <input class="input" id="price" type="number" min="0" name="price" value="{{ old('price') }}" placeholder="Tour base price">
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Schedule departure</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Tours</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tour</th>
                        <th>City</th>
                        <th>Category</th>
                        <th class="num">Upcoming departures</th>
                        <th class="num">Price</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($tours as $tour)
                        <tr>
                            <td>
                                <strong>{{ $tour->title }}</strong>
                                <span class="cell-sub">{{ $tour->slug }}</span>
                            </td>
                            <td>{{ $tour->city }}</td>
                            <td>{{ ucwords(str_replace('_', ' ', $tour->category)) }}</td>
                            <td class="num">{{ (int) $tour->upcoming_departures_count }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $tour->base_price, $tour->currency) }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.tours.status', $tour) }}">
                                    @csrf
                                    <select class="select" name="status" onchange="this.form.submit()">
                                        @foreach ($statuses as $status)
                                            <option value="{{ $status }}" @selected($tour->status === $status)>{{ ucfirst($status) }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty">No tours yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Departures</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tour</th>
                        <th>Starts</th>
                        <th class="num">Travellers</th>
                        <th class="num">Price</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($departures as $departure)
                        <tr>
                            <td>{{ $departure->tour?->title }}</td>
                            <td>{{ $departure->starts_at?->format('M j, Y H:i') }}</td>
                            <td class="num">{{ (int) $departure->participants }} / {{ (int) $departure->capacity }}</td>
                            <td class="num">{{ number_format((int) $departure->price) }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.tours.departures.status', $departure) }}">
                                    @csrf
                                    <select class="select" name="status" onchange="this.form.submit()">
                                        @foreach (\App\Modules\Tours\Models\TourDeparture::STATUSES as $status)
                                            <option value="{{ $status }}" @selected($departure->status === $status)>{{ ucfirst($status) }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty">No departures yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent bookings</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Tour</th>
                        <th>Guest</th>
                        <th class="num">Travellers</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($bookings as $booking)
                        <tr>
                            <td>{{ $booking->reference }}</td>
                            <td>
                                {{ $booking->tour?->title }}
                                <span class="cell-sub">{{ $booking->departure?->starts_at?->format('M j, Y H:i') }}</span>
                            </td>
                            <td>{{ $booking->contact_name }}</td>
                            <td class="num">{{ (int) $booking->participants }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $booking->total, $booking->currency) }}</td>
                            <td>
                                <span class="badge {{ $booking->status === 'cancelled' ? 'is-red' : ($booking->status === 'completed' ? 'is-green' : 'is-gray') }}">
                                    {{ $booking->status }}
                                </span>
                            </td>
                            <td>
                                <div class="filters">
                                    @if ($booking->status === \App\Modules\Tours\Models\TourBooking::STATUS_CONFIRMED)
                                        <form method="POST" action="{{ route('admin.tours.bookings.complete', $booking) }}">
                                            @csrf
                                            <button class="btn" type="submit">Complete</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.tours.bookings.cancel', $booking) }}">
                                            @csrf
                                            <button class="btn" type="submit">Refund</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No bookings yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
