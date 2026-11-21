@extends('admin.layouts.app')

@section('title', 'Events')
@section('heading', 'Events')
@section('subheading', 'Ticketed events, ticket types and capacity')

@section('content')
    @include('admin.bookings.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Events</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All events</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">On sale</span>
            <span class="stat-value">{{ number_format($stats['published']) }}</span>
            <span class="stat-hint">Published events</span>
        </div>
        <div class="stat">
            <span class="stat-label">Drafts</span>
            <span class="stat-value">{{ number_format($stats['draft']) }}</span>
            <span class="stat-hint">Not visible to buyers</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Ended</span>
            <span class="stat-value">{{ number_format($stats['ended']) }}</span>
            <span class="stat-hint">Ready for settlement</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Create an event</h2>
            <span class="badge is-gray">Add ticket types before publishing</span>
        </div>
        <form method="POST" action="{{ route('admin.events.store') }}">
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
                            <option value="{{ $category }}" @selected(old('category', 'music') === $category)>{{ ucfirst($category) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="status">Status</label>
                    <select class="select" id="status" name="status">
                        <option value="draft" @selected(old('status', 'draft') === 'draft')>Draft</option>
                        <option value="published" @selected(old('status') === 'published')>Published</option>
                        <option value="cancelled" @selected(old('status') === 'cancelled')>Cancelled</option>
                    </select>
                </div>
                <div class="field">
                    <label for="venue_name">Venue</label>
                    <input class="input" id="venue_name" type="text" name="venue_name" value="{{ old('venue_name') }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="city">City</label>
                    <input class="input" id="city" type="text" name="city" value="{{ old('city') }}" maxlength="120" required>
                </div>
                <div class="field full">
                    <label for="address">Address</label>
                    <input class="input" id="address" type="text" name="address" value="{{ old('address') }}" maxlength="255">
                </div>
                <div class="field">
                    <label for="organizer_name">Organizer name</label>
                    <input class="input" id="organizer_name" type="text" name="organizer_name" value="{{ old('organizer_name', 'Atutu Events') }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="organizer_user_id">Organizer member ID</label>
                    <input class="input" id="organizer_user_id" type="number" min="1" name="organizer_user_id" value="{{ old('organizer_user_id') }}" placeholder="Platform-run when blank">
                </div>
                <div class="field">
                    <label for="timezone">Timezone</label>
                    <input class="input" id="timezone" type="text" name="timezone" value="{{ old('timezone', 'Asia/Yangon') }}" maxlength="64" required>
                </div>
                <div class="field">
                    <label for="starts_at">Starts at</label>
                    <input class="input" id="starts_at" type="datetime-local" name="starts_at" value="{{ old('starts_at') }}" required>
                </div>
                <div class="field">
                    <label for="ends_at">Ends at</label>
                    <input class="input" id="ends_at" type="datetime-local" name="ends_at" value="{{ old('ends_at') }}">
                </div>
                <div class="field">
                    <label for="doors_open_at">Doors open</label>
                    <input class="input" id="doors_open_at" type="datetime-local" name="doors_open_at" value="{{ old('doors_open_at') }}">
                </div>
                <div class="field">
                    <label for="sales_start_at">Sales start</label>
                    <input class="input" id="sales_start_at" type="datetime-local" name="sales_start_at" value="{{ old('sales_start_at') }}">
                </div>
                <div class="field">
                    <label for="sales_end_at">Sales end</label>
                    <input class="input" id="sales_end_at" type="datetime-local" name="sales_end_at" value="{{ old('sales_end_at') }}">
                </div>
                <div class="field">
                    <label for="currency">Currency</label>
                    <input class="input" id="currency" type="text" name="currency" value="{{ old('currency', config('atutu.tickets.currency', 'MMK')) }}" maxlength="3" required>
                </div>
                <div class="field">
                    <label for="age_limit">Age limit</label>
                    <input class="input" id="age_limit" type="number" min="0" max="21" name="age_limit" value="{{ old('age_limit', 0) }}">
                </div>
                <div class="field">
                    <label for="cover_image_url">Cover image URL</label>
                    <input class="input" id="cover_image_url" type="url" name="cover_image_url" value="{{ old('cover_image_url') }}" maxlength="500">
                </div>
                <div class="field">
                    <label class="check">
                        <input type="hidden" name="is_featured" value="0">
                        <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured'))>
                        Featured event
                    </label>
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="8000">{{ old('description') }}</textarea>
                </div>
                <div class="field full">
                    <label for="terms">Terms</label>
                    <textarea class="input" id="terms" name="terms" rows="2" maxlength="5000">{{ old('terms') }}</textarea>
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Create event</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.events.index') }}">
                <input class="input" type="search" name="q" value="{{ request('q') }}" placeholder="Search event, venue or city">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="">All statuses</option>
                    @foreach (\App\Modules\Bookings\Models\BookingEvent::STATUSES as $state)
                        <option value="{{ $state }}" @selected(request('state') === $state)>{{ ucfirst($state) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected(request('sort', 'newest') === 'newest')>Newest</option>
                    <option value="soonest" @selected(request('sort') === 'soonest')>Soonest</option>
                </select>
                <button class="btn" type="submit">Filter</button>
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Venue</th>
                        <th>Starts</th>
                        <th class="num">Ticket types</th>
                        <th class="num">Orders</th>
                        <th class="num">Tickets</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($events as $event)
                        <tr>
                            <td>
                                <a class="link" href="{{ route('admin.events.show', $event) }}">{{ $event->title }}</a>
                                <span class="cell-sub">{{ $event->slug }}</span>
                            </td>
                            <td>{{ $event->venue_name }}, {{ $event->city }}</td>
                            <td>{{ $event->starts_at?->format('M j, Y H:i') }}</td>
                            <td class="num">{{ (int) $event->ticket_types_count }}</td>
                            <td class="num">{{ (int) $event->orders_count }}</td>
                            <td class="num">{{ (int) $event->tickets_count }}</td>
                            <td>
                                <span class="badge {{ $event->status === 'published' ? 'is-green' : ($event->status === 'cancelled' ? 'is-red' : 'is-gray') }}">
                                    {{ $event->status }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No events match the filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
