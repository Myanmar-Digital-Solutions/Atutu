@extends('admin.layouts.app')

@section('title', 'Tours')
@section('heading', 'Tours & activities')
@section('subheading', 'Catalogue, departures and traveller payouts')

@section('content')
    @php
        $toursUrl = route('admin.tours.index');
        $label = fn (string $value) => ucwords(str_replace('_', ' ', $value));
        $money = fn ($amount, ?string $code) => \App\Modules\Wallet\Support\Money::format((int) $amount, $code ?: $currency);
        $stamp = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('M j, H:i') : '—';
        $local = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('Y-m-d\TH:i') : '';
        $rate = fn (int $sold, int $capacity) => $capacity > 0 ? min(100, (int) round($sold / $capacity * 100)) : 0;
        $seatTone = fn (int $pct) => $pct >= 90 ? 'is-red' : ($pct >= 60 ? 'is-amber' : 'is-green');
        $tourTone = fn (string $status) => match ($status) {
            \App\Modules\Tours\Models\Tour::STATUS_PUBLISHED => 'is-green',
            \App\Modules\Tours\Models\Tour::STATUS_DRAFT => 'is-amber',
            \App\Modules\Tours\Models\Tour::STATUS_SUSPENDED => 'is-red',
            default => 'is-gray',
        };
        $departureTone = fn (string $status) => match ($status) {
            \App\Modules\Tours\Models\TourDeparture::STATUS_SCHEDULED => 'is-blue',
            \App\Modules\Tours\Models\TourDeparture::STATUS_COMPLETED => 'is-green',
            default => 'is-red',
        };
        $bookingTone = fn (string $status) => match ($status) {
            \App\Modules\Tours\Models\TourBooking::STATUS_CONFIRMED => 'is-blue',
            \App\Modules\Tours\Models\TourBooking::STATUS_COMPLETED => 'is-green',
            \App\Modules\Tours\Models\TourBooking::STATUS_CANCELLED => 'is-red',
            default => 'is-gray',
        };
        $resetTo = fn (array $keys) => route('admin.tours.index', array_diff_key(request()->query(), array_flip($keys)));
        $isFiltering = fn (array $keys) => collect($keys)->contains(fn (string $key) => filled($filters[$key] ?? null));
    @endphp

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Tours</span>
            <span class="stat-value">{{ number_format($stats['tours']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published']) }} published · {{ number_format($stats['draft']) }} draft</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Upcoming departures</span>
            <span class="stat-value">{{ number_format($stats['upcoming']) }}</span>
            <span class="stat-hint">{{ number_format($stats['on_sale']) }} on sale now</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Seat occupancy</span>
            <span class="stat-value">{{ number_format($stats['occupancy']) }}%</span>
            <span class="stat-hint">{{ number_format($stats['seats_sold']) }} of {{ number_format($stats['seats_total']) }} seats held</span>
        </div>
        <div class="stat">
            <span class="stat-label">Bookings</span>
            <span class="stat-value">{{ number_format($stats['bookings']) }}</span>
            <span class="stat-hint">{{ number_format($stats['confirmed']) }} confirmed · {{ number_format($stats['today']) }} today</span>
        </div>
        <div class="stat">
            <span class="stat-label">Travellers</span>
            <span class="stat-value">{{ number_format($stats['travellers']) }}</span>
            <span class="stat-hint">{{ number_format($stats['cancelled']) }} cancelled</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} · {{ number_format($stats['refunded']) }} refunded</span>
        </div>
        <div class="stat {{ $stats['unsettled'] > 0 ? 'is-red' : '' }}">
            <span class="stat-label">Unsettled payouts</span>
            <span class="stat-value">{{ number_format($stats['unsettled']) }}</span>
            <span class="stat-hint">{{ $money($stats['unsettled_amount'], $currency) }} awaiting settlement</span>
        </div>
    </div>

    <section class="panel" id="tours">
        <div class="panel-head">
            <h2 class="panel-title">Tours</h2>
            <a class="btn btn-sm" href="{{ route('admin.tours.export', request()->query()) }}">Export CSV</a>
        </div>

        <details class="panel-form" {{ $errors->any() && old('title') ? 'open' : '' }}>
            <summary>Create a tour</summary>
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
                                <option value="{{ $category }}" @selected(old('category', 'day_trip') === $category)>{{ $label($category) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="city">City</label>
                        <input class="input" id="city" list="tour-cities" type="text" name="city" value="{{ old('city', 'Yangon') }}" maxlength="120" required>
                    </div>
                    <div class="field">
                        <label for="meeting_point">Meeting point</label>
                        <input class="input" id="meeting_point" type="text" name="meeting_point" value="{{ old('meeting_point') }}" maxlength="255">
                    </div>
                    <div class="field">
                        <label for="duration_minutes">Duration (minutes)</label>
                        <input class="input" id="duration_minutes" type="number" min="30" max="20160" name="duration_minutes" value="{{ old('duration_minutes', 480) }}" required>
                    </div>
                    <div class="field">
                        <label for="base_price">Base price per person</label>
                        <input class="input" id="base_price" type="number" min="0" name="base_price" value="{{ old('base_price', 0) }}" required>
                    </div>
                    <div class="field">
                        <label for="operator_name">Operator</label>
                        <input class="input" id="operator_name" type="text" name="operator_name" value="{{ old('operator_name') }}" maxlength="160" placeholder="Atutu Tours">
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
                        <label for="max_participants">Max per booking</label>
                        <input class="input" id="max_participants" type="number" min="1" name="max_participants" value="{{ old('max_participants', 10) }}">
                    </div>
                    <div class="field">
                        <label for="tour_status">Status</label>
                        <select class="select" id="tour_status" name="status">
                            @foreach ($statuses as $status)
                                <option value="{{ $status }}" @selected(old('status', 'draft') === $status)>{{ $label($status) }}</option>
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
                        <input class="input" id="summary" type="text" name="summary" value="{{ old('summary') }}" maxlength="500">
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
                    <div class="field">
                        <label for="images">Gallery URLs (one per line)</label>
                        <textarea class="input" id="images" name="images" rows="3" maxlength="5000">{{ old('images') }}</textarea>
                    </div>
                </div>
                <div class="panel-body">
                    <button class="btn btn-primary" type="submit">Create tour</button>
                </div>
            </form>
        </details>

        <form method="GET" action="{{ $toursUrl }}" class="filter-bar">
            <input class="input" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Search title, slug, city or operator">
            <select class="select" name="category" onchange="this.form.submit()">
                <option value="">Any category</option>
                @foreach ($categories as $category)
                    <option value="{{ $category }}" @selected($filters['category'] === $category)>{{ $label($category) }}</option>
                @endforeach
            </select>
            <select class="select" name="city" onchange="this.form.submit()">
                <option value="">Any city</option>
                @foreach ($cities as $city)
                    <option value="{{ $city }}" @selected($filters['city'] === $city)>{{ $city }}</option>
                @endforeach
            </select>
            <select class="select" name="tour_status" onchange="this.form.submit()">
                <option value="">Any status</option>
                @foreach ($statuses as $status)
                    <option value="{{ $status }}" @selected($filters['tour_status'] === $status)>{{ $label($status) }}</option>
                @endforeach
            </select>
            <label class="check">
                <input type="hidden" name="featured_only" value="">
                <input type="checkbox" name="featured_only" value="1" @checked($filters['featured_only'])>
                Featured only
            </label>
            <button class="btn" type="submit">Filter</button>
            @if ($isFiltering(['q', 'category', 'city', 'tour_status', 'featured_only']))
                <a class="btn btn-muted" href="{{ $resetTo(['q', 'category', 'city', 'tour_status', 'featured_only', 'tours_page']) }}">Reset</a>
            @endif
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tour</th>
                        <th>City · category</th>
                        <th>Next departure</th>
                        <th class="num">Seats</th>
                        <th class="num">Price</th>
                        <th class="num">Bookings</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($tours as $tour)
                        @php
                            $cover = $coverage->get($tour->id);
                            $perf = $performance->get($tour->id);
                            $pct = $rate((int) ($cover->sold_agg ?? 0), (int) ($cover->capacity_agg ?? 0));
                        @endphp
                        <tr>
                            <td>
                                <div class="user-cell">
                                    @if ($tour->cover_image_url)
                                        <img class="thumb" src="{{ $tour->cover_image_url }}" alt="" loading="lazy">
                                    @else
                                        <span class="thumb thumb-fallback" style="--hue: {{ ($tour->id * 47) % 360 }}" aria-hidden="true">{{ mb_strtoupper(mb_substr($tour->title, 0, 1)) }}</span>
                                    @endif
                                    <div>
                                        <div class="cell-main">{{ $tour->title }}</div>
                                        <div class="cell-sub">{{ $tour->operator_name }} · {{ $tour->slug }}</div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $tour->city }}</div>
                                <div class="cell-sub">
                                    {{ $label($tour->category) }} · {{ (int) $tour->duration_minutes }} min
                                    @if ($tour->is_featured)
                                        <span class="badge is-violet tiny">Featured</span>
                                    @endif
                                </div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $stamp($cover->next_starts_at ?? null) }}</div>
                                <div class="cell-sub">{{ number_format($tour->upcoming_departures_count) }} scheduled ahead</div>
                            </td>
                            <td class="num">
                                <div class="cell-main">{{ (int) ($cover->sold_agg ?? 0) }} / {{ (int) ($cover->capacity_agg ?? 0) }}</div>
                                <div class="meter {{ $seatTone($pct) }}"><span style="width: {{ max(2, $pct) }}%"></span></div>
                            </td>
                            <td class="num">
                                <div class="cell-main">{{ $money($tour->base_price, $tour->currency) }}</div>
                                <div class="cell-sub">{{ (int) $tour->min_participants }}–{{ (int) $tour->max_participants }} pax</div>
                            </td>
                            <td class="num">
                                <div class="cell-main">{{ number_format((int) ($perf->bookings_agg ?? 0)) }}</div>
                                <div class="cell-sub">{{ $money($perf->revenue_agg ?? 0, $tour->currency) }} paid</div>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.tours.status', $tour) }}">
                                    @csrf
                                    <select class="select" name="status" onchange="this.form.submit()">
                                        @foreach ($statuses as $status)
                                            <option value="{{ $status }}" @selected($tour->status === $status)>{{ $label($status) }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            </td>
                            <td>
                                <div class="cell-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.tours.index', ['departure_tour_id' => $tour->id, 'booking_tour_id' => $tour->id, 'departure_window' => 'all']) }}#departures">Schedule</a>
                                    <details class="cell-details">
                                        <summary>Edit</summary>
                                        <form method="POST" action="{{ route('admin.tours.update', $tour) }}" class="stack-form">
                                            @csrf
                                            @method('PUT')
                                            <div class="form-grid">
                                                <div class="field">
                                                    <label>Title</label>
                                                    <input class="input" type="text" name="title" value="{{ $tour->title }}" maxlength="160" required>
                                                </div>
                                                <div class="field">
                                                    <label>Slug</label>
                                                    <input class="input" type="text" name="slug" value="{{ $tour->slug }}" maxlength="160">
                                                </div>
                                                <div class="field">
                                                    <label>Category</label>
                                                    <select class="select" name="category">
                                                        @foreach ($categories as $category)
                                                            <option value="{{ $category }}" @selected($tour->category === $category)>{{ $label($category) }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="field">
                                                    <label>City</label>
                                                    <input class="input" type="text" name="city" value="{{ $tour->city }}" maxlength="120" required>
                                                </div>
                                                <div class="field">
                                                    <label>Meeting point</label>
                                                    <input class="input" type="text" name="meeting_point" value="{{ $tour->meeting_point }}" maxlength="255">
                                                </div>
                                                <div class="field">
                                                    <label>Duration (minutes)</label>
                                                    <input class="input" type="number" min="30" max="20160" name="duration_minutes" value="{{ (int) $tour->duration_minutes }}" required>
                                                </div>
                                                <div class="field">
                                                    <label>Base price</label>
                                                    <input class="input" type="number" min="0" name="base_price" value="{{ (int) $tour->base_price }}" required>
                                                </div>
                                                <div class="field">
                                                    <label>Operator</label>
                                                    <input class="input" type="text" name="operator_name" value="{{ $tour->operator_name }}" maxlength="160">
                                                </div>
                                                <div class="field">
                                                    <label>Provider member ID</label>
                                                    <input class="input" type="number" min="1" name="provider_user_id" value="{{ $tour->provider_user_id }}" placeholder="Platform-run when blank">
                                                </div>
                                                <div class="field">
                                                    <label>Current provider</label>
                                                    <div class="cell-sub">{{ $tour->provider?->name ?? 'Platform' }}</div>
                                                </div>
                                                <div class="field">
                                                    <label>Min participants</label>
                                                    <input class="input" type="number" min="1" name="min_participants" value="{{ (int) $tour->min_participants }}">
                                                </div>
                                                <div class="field">
                                                    <label>Max per booking</label>
                                                    <input class="input" type="number" min="1" name="max_participants" value="{{ (int) $tour->max_participants }}">
                                                </div>
                                                <div class="field">
                                                    <label>Status</label>
                                                    <select class="select" name="status">
                                                        @foreach ($statuses as $status)
                                                            <option value="{{ $status }}" @selected($tour->status === $status)>{{ $label($status) }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="field">
                                                    <label>Cover image URL</label>
                                                    <input class="input" type="url" name="cover_image_url" value="{{ $tour->cover_image_url }}" maxlength="500">
                                                </div>
                                                <div class="field full">
                                                    <label class="check">
                                                        <input type="hidden" name="is_featured" value="0">
                                                        <input type="checkbox" name="is_featured" value="1" @checked($tour->is_featured)>
                                                        Featured tour
                                                    </label>
                                                </div>
                                                <div class="field full">
                                                    <label>Summary</label>
                                                    <input class="input" type="text" name="summary" value="{{ $tour->summary }}" maxlength="500">
                                                </div>
                                                <div class="field full">
                                                    <label>Description</label>
                                                    <textarea class="input" name="description" rows="3" maxlength="8000">{{ $tour->description }}</textarea>
                                                </div>
                                                <div class="field">
                                                    <label>Includes (one per line)</label>
                                                    <textarea class="input" name="includes" rows="3">{{ implode("\n", $tour->includes ?? []) }}</textarea>
                                                </div>
                                                <div class="field">
                                                    <label>Excludes (one per line)</label>
                                                    <textarea class="input" name="excludes" rows="3">{{ implode("\n", $tour->excludes ?? []) }}</textarea>
                                                </div>
                                                <div class="field">
                                                    <label>Gallery URLs (one per line)</label>
                                                    <textarea class="input" name="images" rows="3">{{ implode("\n", $tour->images ?? []) }}</textarea>
                                                </div>
                                            </div>
                                            <button class="btn btn-primary" type="submit">Save tour</button>
                                        </form>
                                    </details>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty">No tours match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $tours])
        </div>
    </section>

    <section class="panel" id="departures">
        <div class="panel-head">
            <h2 class="panel-title">Departures</h2>
        </div>

        <details class="panel-form" {{ $errors->any() && old('capacity') ? 'open' : '' }}>
            <summary>Schedule a departure</summary>
            <form method="POST" action="{{ route('admin.tours.departures.store') }}">
                @csrf
                <div class="form-grid">
                    <div class="field">
                        <label for="tour_id">Tour</label>
                        <select class="select" id="tour_id" name="tour_id" required>
                            @foreach ($tourOptions as $option)
                                <option value="{{ $option->id }}" @selected((int) old('tour_id') === (int) $option->id)>{{ $option->title }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="starts_at">Starts at</label>
                        <input class="input" id="starts_at" type="datetime-local" name="starts_at" value="{{ old('starts_at') }}" required>
                    </div>
                    <div class="field">
                        <label for="ends_at">Ends at (optional)</label>
                        <input class="input" id="ends_at" type="datetime-local" name="ends_at" value="{{ old('ends_at') }}">
                    </div>
                    <div class="field">
                        <label for="capacity">Capacity</label>
                        <input class="input" id="capacity" type="number" min="1" max="500" name="capacity" value="{{ old('capacity', 12) }}" required>
                    </div>
                    <div class="field">
                        <label for="departure_price">Price override</label>
                        <input class="input" id="departure_price" type="number" min="0" name="price" value="{{ old('price') }}" placeholder="Tour base price">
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
                    <button class="btn btn-primary" type="submit">Schedule departure</button>
                </div>
            </form>
        </details>

        <form method="GET" action="{{ $toursUrl }}" class="filter-bar">
            <select class="select" name="departure_tour_id" onchange="this.form.submit()">
                <option value="">All tours</option>
                @foreach ($tourOptions as $option)
                    <option value="{{ $option->id }}" @selected($filters['departure_tour_id'] === (int) $option->id)>{{ $option->title }}</option>
                @endforeach
            </select>
            <select class="select" name="departure_window" onchange="this.form.submit()">
                <option value="upcoming" @selected($filters['departure_window'] === 'upcoming')>Upcoming first</option>
                <option value="past" @selected($filters['departure_window'] === 'past')>Past departures</option>
                <option value="all" @selected($filters['departure_window'] === 'all')>Everything</option>
            </select>
            <select class="select" name="departure_status" onchange="this.form.submit()">
                <option value="">Any status</option>
                @foreach (\App\Modules\Tours\Models\TourDeparture::STATUSES as $status)
                    <option value="{{ $status }}" @selected($filters['departure_status'] === $status)>{{ $label($status) }}</option>
                @endforeach
            </select>
            <button class="btn" type="submit">Filter</button>
            @if ($filters['departure_window'] !== 'upcoming' || $isFiltering(['departure_tour_id', 'departure_status']))
                <a class="btn btn-muted" href="{{ $resetTo(['departure_tour_id', 'departure_window', 'departure_status', 'departures_page']) }}#departures">Reset</a>
            @endif
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tour</th>
                        <th>Window</th>
                        <th class="num">Seats</th>
                        <th class="num">Price</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($departures as $departure)
                        @php
                            $pct = $rate((int) $departure->participants, (int) $departure->capacity);
                            $soldOut = (int) $departure->capacity - (int) $departure->participants <= 0;
                        @endphp
                        <tr>
                            <td>
                                <div class="cell-main">{{ $departure->tour?->title }}</div>
                                <div class="cell-sub">
                                    {{ $departure->tour?->city }}
                                    @if ($departure->ends_at)
                                        · ends {{ $departure->ends_at->format('M j H:i') }}
                                    @endif
                                </div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $departure->starts_at?->format('M j, Y H:i') }}</div>
                                <div class="cell-sub">
                                    @if ($departure->isOnSale())
                                        <span class="badge is-green tiny">On sale</span>
                                    @elseif ($departure->starts_at?->isPast())
                                        <span class="badge is-gray tiny">Departed</span>
                                    @elseif ($soldOut)
                                        <span class="badge is-red tiny">Sold out</span>
                                    @elseif ($departure->sales_start_at?->isFuture())
                                        <span class="badge is-amber tiny">Opens {{ $departure->sales_start_at->diffForHumans() }}</span>
                                    @else
                                        <span class="badge is-gray tiny">Closed</span>
                                    @endif
                                    @if ($departure->sales_end_at)
                                        <span class="cell-sub">sales close {{ $departure->sales_end_at->format('M j H:i') }}</span>
                                    @endif
                                </div>
                            </td>
                            <td class="num">
                                <div class="cell-main">{{ (int) $departure->participants }} / {{ (int) $departure->capacity }}</div>
                                <div class="meter {{ $seatTone($pct) }}"><span style="width: {{ max(2, $pct) }}%"></span></div>
                            </td>
                            <td class="num">
                                <div class="cell-main">{{ $money($departure->price ?? $departure->tour?->base_price, $departure->tour?->currency) }}</div>
                                @if ($departure->price !== null && (int) $departure->price !== (int) ($departure->tour?->base_price ?? 0))
                                    <div class="cell-sub">override</div>
                                @endif
                            </td>
                            <td>
                                @if ($departure->status === \App\Modules\Tours\Models\TourDeparture::STATUS_CANCELLED)
                                    <span class="badge is-red">Cancelled</span>
                                @else
                                    <form method="POST" action="{{ route('admin.tours.departures.status', $departure) }}">
                                        @csrf
                                        <select class="select" name="status" onchange="this.form.submit()">
                                            @foreach ($departureStatuses as $status)
                                                <option value="{{ $status }}" @selected($departure->status === $status)>{{ $label($status) }}</option>
                                            @endforeach
                                        </select>
                                    </form>
                                @endif
                            </td>
                            <td>
                                <div class="cell-actions">
                                    @if ($departure->status !== \App\Modules\Tours\Models\TourDeparture::STATUS_CANCELLED)
                                        <details class="cell-details">
                                            <summary>Manage</summary>
                                            <form method="POST" action="{{ route('admin.tours.departures.update', $departure) }}" class="stack-form">
                                                @csrf
                                                @method('PUT')
                                                <div class="form-grid">
                                                    <div class="field">
                                                        <label>Starts</label>
                                                        <input class="input" type="datetime-local" name="starts_at" value="{{ $local($departure->starts_at) }}" required>
                                                    </div>
                                                    <div class="field">
                                                        <label>Ends</label>
                                                        <input class="input" type="datetime-local" name="ends_at" value="{{ $local($departure->ends_at) }}">
                                                    </div>
                                                    <div class="field">
                                                        <label>Capacity</label>
                                                        <input class="input" type="number" min="{{ max(1, (int) $departure->participants) }}" max="500" name="capacity" value="{{ (int) $departure->capacity }}">
                                                    </div>
                                                    <div class="field">
                                                        <label>Price</label>
                                                        <input class="input" type="number" min="0" name="price" value="{{ (int) ($departure->price ?? $departure->tour?->base_price) }}">
                                                    </div>
                                                    <div class="field">
                                                        <label>Sales open</label>
                                                        <input class="input" type="datetime-local" name="sales_start_at" value="{{ $local($departure->sales_start_at) }}">
                                                    </div>
                                                    <div class="field">
                                                        <label>Sales close</label>
                                                        <input class="input" type="datetime-local" name="sales_end_at" value="{{ $local($departure->sales_end_at) }}">
                                                    </div>
                                                </div>
                                                <button class="btn btn-primary" type="submit">Save &amp; notify travellers</button>
                                            </form>
                                            <form method="POST" action="{{ route('admin.tours.departures.cancel', $departure) }}" class="stack-form" onsubmit="return confirm('Cancel this departure and refund every confirmed booking in full?');">
                                                @csrf
                                                <div class="field">
                                                    <label>Cancel reason</label>
                                                    <input class="input" type="text" name="reason" maxlength="300" placeholder="Weather advisory">
                                                </div>
                                                <button class="btn btn-danger" type="submit">Cancel &amp; refund {{ number_format((int) $departure->confirmed_bookings_count) }}</button>
                                            </form>
                                        </details>
                                    @else
                                        <span class="cell-sub">Closed</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty">No departures match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $departures])
        </div>
    </section>

    <section class="panel" id="bookings">
        <div class="panel-head">
            <h2 class="panel-title">Bookings</h2>
        </div>

        <form method="GET" action="{{ $toursUrl }}" class="filter-bar">
            <input class="input" type="search" name="reference" value="{{ $filters['reference'] }}" placeholder="Reference, e.g. TRB-2511" maxlength="40">
            <select class="select" name="booking_tour_id" onchange="this.form.submit()">
                <option value="">All tours</option>
                @foreach ($tourOptions as $option)
                    <option value="{{ $option->id }}" @selected($filters['booking_tour_id'] === (int) $option->id)>{{ $option->title }}</option>
                @endforeach
            </select>
            <select class="select" name="booking_status" onchange="this.form.submit()">
                <option value="">Any status</option>
                @foreach ($bookingStatuses as $status)
                    <option value="{{ $status }}" @selected($filters['booking_status'] === $status)>{{ $label($status) }}</option>
                @endforeach
            </select>
            <select class="select" name="payment_status" onchange="this.form.submit()">
                <option value="">Any payment</option>
                @foreach (['paid', 'refunded'] as $payment)
                    <option value="{{ $payment }}" @selected($filters['payment_status'] === $payment)>{{ ucfirst($payment) }}</option>
                @endforeach
            </select>
            @include('admin.partials.date-filter')
            <button class="btn" type="submit">Filter</button>
            @if ($isFiltering(['reference', 'booking_tour_id', 'booking_status', 'payment_status']) || request('from') || request('to'))
                <a class="btn btn-muted" href="{{ $resetTo(['reference', 'booking_tour_id', 'booking_status', 'payment_status', 'from', 'to', 'bookings_page']) }}#bookings">Reset</a>
            @endif
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Tour · departure</th>
                        <th>Guest</th>
                        <th class="num">Seats</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($bookings as $booking)
                        <tr>
                            <td>
                                <div class="cell-main mono">{{ $booking->reference }}</div>
                                <div class="cell-sub">{{ $booking->created_at?->format('M j, H:i') }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $booking->tour?->title }}</div>
                                <div class="cell-sub">{{ $booking->departure?->starts_at?->format('M j, Y H:i') }} · {{ $booking->tour?->city }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $booking->contact_name }}</div>
                                <div class="cell-sub">
                                    @if ($booking->guest)
                                        <a href="{{ route('admin.users.show', $booking->user_id) }}">{{ $booking->guest->displayName() }}</a>
                                    @else
                                        Deleted member
                                    @endif
                                    {{ $booking->contact_phone ? ' · '.$booking->contact_phone : '' }}
                                </div>
                                @if ($booking->notes)
                                    <div class="cell-sub">“{{ $booking->notes }}”</div>
                                @endif
                            </td>
                            <td class="num">
                                <div class="cell-main">{{ (int) $booking->participants }}</div>
                                @if ($booking->provider)
                                    <div class="cell-sub">{{ $booking->provider->name }}</div>
                                @endif
                            </td>
                            <td class="num">
                                <div class="cell-main">{{ $money($booking->total, $booking->currency) }}</div>
                                <div class="cell-sub">
                                    {{ $money($booking->subtotal, $booking->currency) }} net
                                    @if ((int) $booking->service_fee > 0)
                                        · {{ $money($booking->service_fee, $booking->currency) }} fee
                                    @endif
                                </div>
                            </td>
                            <td>
                                <span class="badge {{ $bookingTone($booking->status) }}">{{ $label($booking->status) }}</span>
                                <div class="cell-sub">
                                    <span class="badge {{ $booking->payment_status === \App\Modules\Tours\Models\TourBooking::PAYMENT_PAID ? 'is-green' : 'is-amber' }} tiny">
                                        {{ $label($booking->payment_status) }}
                                    </span>
                                </div>
                                @if ((int) $booking->refund_amount > 0)
                                    <div class="cell-sub">{{ $money($booking->refund_amount, $booking->currency) }} refunded</div>
                                @endif
                                @if ($booking->cancel_reason)
                                    <div class="cell-sub">{{ $booking->cancel_reason }}</div>
                                @endif
                                @if ($booking->status === \App\Modules\Tours\Models\TourBooking::STATUS_COMPLETED)
                                    <div class="cell-sub">{{ $booking->settled_at ? 'settled '.$booking->settled_at->format('M j, H:i') : 'awaiting settlement' }}</div>
                                @endif
                            </td>
                            <td>
                                <div class="cell-actions">
                                    @if ($booking->status === \App\Modules\Tours\Models\TourBooking::STATUS_CONFIRMED)
                                        <form method="POST" action="{{ route('admin.tours.bookings.complete', $booking) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-success" type="submit">Complete</button>
                                        </form>
                                        <details class="cell-details">
                                            <summary>Refund</summary>
                                            <form method="POST" action="{{ route('admin.tours.bookings.cancel', $booking) }}" class="stack-form">
                                                @csrf
                                                <div class="field">
                                                    <label>Reason</label>
                                                    <input class="input" type="text" name="reason" maxlength="300" placeholder="Traveller request">
                                                </div>
                                                <button class="btn btn-danger" type="submit">Cancel &amp; refund</button>
                                            </form>
                                        </details>
                                    @else
                                        <span class="cell-sub">
                                            {{ $booking->completed_at ? 'completed '.$booking->completed_at->format('M j, H:i') : ($booking->cancelled_at ? 'cancelled '.$booking->cancelled_at->format('M j, H:i') : '—') }}
                                        </span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No bookings match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $bookings])
        </div>
    </section>

    <datalist id="tour-cities">
        @foreach ($cities as $city)
            <option value="{{ $city }}"></option>
        @endforeach
    </datalist>
@endsection
