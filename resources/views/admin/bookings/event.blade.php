@extends('admin.layouts.app')

@section('title', $event->title)
@section('heading', 'Events')
@section('subheading', $event->venue_name.' · '.$event->city)

@section('content')
    @include('admin.bookings.partials.tabs')

    <div class="panel-head" style="margin-bottom:12px;">
        <a class="btn btn-sm btn-muted" href="{{ route('admin.events.index') }}">Back to events</a>
        <div style="display:flex;gap:8px;">
            @foreach (['published' => 'Publish', 'draft' => 'Unpublish', 'cancelled' => 'Cancel event'] as $status => $label)
                @if ($event->status !== $status)
                    <form method="POST" action="{{ route('admin.events.status', $event) }}">
                        @csrf
                        <input type="hidden" name="status" value="{{ $status }}">
                        <button class="btn btn-sm {{ $status === 'published' ? 'btn-primary' : 'btn-muted' }}" type="submit">{{ $label }}</button>
                    </form>
                @endif
            @endforeach
            @if ($event->hasEnded())
                <form method="POST" action="{{ route('admin.events.settle', $event) }}" onsubmit="return confirm('Settle all paid orders for this event?');">
                    @csrf
                    <button class="btn btn-sm btn-primary" type="submit">Settle orders</button>
                </form>
            @endif
        </div>
    </div>

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($event->currency) }} from paid orders</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Orders</span>
            <span class="stat-value">{{ number_format($stats['orders']) }}</span>
            <span class="stat-hint">Paid orders</span>
        </div>
        <div class="stat">
            <span class="stat-label">Tickets sold</span>
            <span class="stat-value">{{ number_format($stats['tickets_sold']) }}</span>
            <span class="stat-hint">Valid or used</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Checked in</span>
            <span class="stat-value">{{ number_format($stats['checked_in']) }}</span>
            <span class="stat-hint">{{ $stats['tickets_sold'] > 0 ? round($stats['checked_in'] / $stats['tickets_sold'] * 100) : 0 }}% of sold</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Scan tickets</h2></div>
            <form method="POST" action="{{ route('admin.events.check-in', $event) }}">
                @csrf
                <div class="form-grid">
                    <div class="field full">
                        <label for="code">Ticket code</label>
                        <input class="input" id="code" type="text" name="code" value="{{ old('code') }}" maxlength="40" placeholder="TK…" required>
                    </div>
                </div>
                <div class="panel-body">
                    <button class="btn btn-primary" type="submit">Check in ticket</button>
                </div>
            </form>
        </section>

        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Sales window</h2></div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr><th>Starts</th><td>{{ $event->starts_at?->format('D, M j Y H:i') }}</td></tr>
                        <tr><th>Ends</th><td>{{ $event->ends_at?->format('D, M j Y H:i') ?? '—' }}</td></tr>
                        <tr><th>Sales open</th><td>{{ $event->sales_start_at?->format('M j Y H:i') ?? 'Immediately' }}</td></tr>
                        <tr><th>Sales close</th><td>{{ $event->sales_end_at?->format('M j Y H:i') ?? 'At start' }}</td></tr>
                        <tr><th>Status</th><td>{{ $event->status }}{{ $event->settled_at ? ' · settled' : '' }}</td></tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Event details</h2>
        </div>
        <form method="POST" action="{{ route('admin.events.update', $event) }}">
            @csrf
            @method('PUT')
            <div class="form-grid">
                <div class="field">
                    <label for="title">Title</label>
                    <input class="input" id="title" type="text" name="title" value="{{ old('title', $event->title) }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="slug">Slug</label>
                    <input class="input" id="slug" type="text" name="slug" value="{{ old('slug', $event->slug) }}" maxlength="160">
                </div>
                <div class="field">
                    <label for="category">Category</label>
                    <select class="select" id="category" name="category">
                        @foreach ($categories as $category)
                            <option value="{{ $category }}" @selected(old('category', $event->category) === $category)>{{ ucfirst($category) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="status">Status</label>
                    <select class="select" id="status" name="status">
                        @foreach (\App\Modules\Bookings\Models\BookingEvent::STATUSES as $status)
                            <option value="{{ $status }}" @selected(old('status', $event->status) === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="venue_name">Venue</label>
                    <input class="input" id="venue_name" type="text" name="venue_name" value="{{ old('venue_name', $event->venue_name) }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="city">City</label>
                    <input class="input" id="city" type="text" name="city" value="{{ old('city', $event->city) }}" maxlength="120" required>
                </div>
                <div class="field full">
                    <label for="address">Address</label>
                    <input class="input" id="address" type="text" name="address" value="{{ old('address', $event->address) }}" maxlength="255">
                </div>
                <div class="field">
                    <label for="organizer_name">Organizer</label>
                    <input class="input" id="organizer_name" type="text" name="organizer_name" value="{{ old('organizer_name', $event->organizer_name) }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="organizer_user_id">Organizer member ID</label>
                    <input class="input" id="organizer_user_id" type="number" min="1" name="organizer_user_id" value="{{ old('organizer_user_id', $event->organizer_user_id) }}" placeholder="Platform-run when blank">
                </div>
                <div class="field">
                    <label for="timezone">Timezone</label>
                    <input class="input" id="timezone" type="text" name="timezone" value="{{ old('timezone', $event->timezone) }}" maxlength="64" required>
                </div>
                <div class="field">
                    <label for="starts_at">Starts at</label>
                    <input class="input" id="starts_at" type="datetime-local" name="starts_at" value="{{ old('starts_at', $event->starts_at?->format('Y-m-d\TH:i')) }}" required>
                </div>
                <div class="field">
                    <label for="ends_at">Ends at</label>
                    <input class="input" id="ends_at" type="datetime-local" name="ends_at" value="{{ old('ends_at', $event->ends_at?->format('Y-m-d\TH:i')) }}">
                </div>
                <div class="field">
                    <label for="doors_open_at">Doors open</label>
                    <input class="input" id="doors_open_at" type="datetime-local" name="doors_open_at" value="{{ old('doors_open_at', $event->doors_open_at?->format('Y-m-d\TH:i')) }}">
                </div>
                <div class="field">
                    <label for="sales_start_at">Sales start</label>
                    <input class="input" id="sales_start_at" type="datetime-local" name="sales_start_at" value="{{ old('sales_start_at', $event->sales_start_at?->format('Y-m-d\TH:i')) }}">
                </div>
                <div class="field">
                    <label for="sales_end_at">Sales end</label>
                    <input class="input" id="sales_end_at" type="datetime-local" name="sales_end_at" value="{{ old('sales_end_at', $event->sales_end_at?->format('Y-m-d\TH:i')) }}">
                </div>
                <div class="field">
                    <label for="currency">Currency</label>
                    <input class="input" id="currency" type="text" name="currency" value="{{ old('currency', $event->currency) }}" maxlength="3" required>
                </div>
                <div class="field">
                    <label for="age_limit">Age limit</label>
                    <input class="input" id="age_limit" type="number" min="0" max="21" name="age_limit" value="{{ old('age_limit', $event->age_limit) }}">
                </div>
                <div class="field">
                    <label for="cover_image_url">Cover image URL</label>
                    <input class="input" id="cover_image_url" type="url" name="cover_image_url" value="{{ old('cover_image_url', $event->cover_image_url) }}" maxlength="500">
                </div>
                <div class="field">
                    <label class="check">
                        <input type="hidden" name="is_featured" value="0">
                        <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $event->is_featured))>
                        Featured event
                    </label>
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="4" maxlength="8000">{{ old('description', $event->description) }}</textarea>
                </div>
                <div class="field full">
                    <label for="terms">Terms</label>
                    <textarea class="input" id="terms" name="terms" rows="2" maxlength="5000">{{ old('terms', $event->terms) }}</textarea>
                </div>
                <div class="field full">
                    <label for="images">Image URLs (one per line)</label>
                    <textarea class="input" id="images" name="images" rows="2" maxlength="5000">{{ old('images', implode("\n", $event->images ?? [])) }}</textarea>
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Save event</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Ticket types</h2>
            <span class="badge is-gray">{{ $event->ticketTypes->count() }} configured</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Type</th>
                        <th class="num">Price</th>
                        <th class="num">Total</th>
                        <th class="num">Sold</th>
                        <th class="num">Remaining</th>
                        <th class="num">Min / max</th>
                        <th>Active</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($event->ticketTypes as $ticketType)
                        <tr>
                            <td>
                                {{ $ticketType->name }}
                                <span class="cell-sub">{{ $ticketType->section ?? 'General' }} · #{{ $ticketType->id }}</span>
                            </td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $ticketType->price, $event->currency) }}</td>
                            <td class="num">{{ number_format((int) $ticketType->quantity_total) }}</td>
                            <td class="num">{{ number_format((int) $ticketType->quantity_sold) }}</td>
                            <td class="num">{{ number_format($ticketType->remaining()) }}</td>
                            <td class="num">{{ (int) $ticketType->min_per_order }} / {{ (int) $ticketType->max_per_order }}</td>
                            <td><span class="badge {{ $ticketType->is_active ? 'is-green' : 'is-gray' }}">{{ $ticketType->is_active ? 'active' : 'inactive' }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No ticket types yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-body">
            <h3 class="panel-title" style="margin-bottom:12px;">Add a ticket type</h3>
            <form method="POST" action="{{ route('admin.events.ticket-types.store', $event) }}">
                @csrf
                <div class="form-grid">
                    <div class="field">
                        <label for="tt_name">Name</label>
                        <input class="input" id="tt_name" type="text" name="name" value="{{ old('name') }}" maxlength="120" required>
                    </div>
                    <div class="field">
                        <label for="tt_price">Price</label>
                        <input class="input" id="tt_price" type="number" min="0" name="price" value="{{ old('price') }}" required>
                    </div>
                    <div class="field">
                        <label for="tt_quantity_total">Quantity</label>
                        <input class="input" id="tt_quantity_total" type="number" min="1" name="quantity_total" value="{{ old('quantity_total') }}" required>
                    </div>
                    <div class="field">
                        <label for="tt_min_per_order">Min per order</label>
                        <input class="input" id="tt_min_per_order" type="number" min="1" max="50" name="min_per_order" value="{{ old('min_per_order', 1) }}" required>
                    </div>
                    <div class="field">
                        <label for="tt_max_per_order">Max per order</label>
                        <input class="input" id="tt_max_per_order" type="number" min="1" max="50" name="max_per_order" value="{{ old('max_per_order', 10) }}" required>
                    </div>
                    <div class="field">
                        <label for="tt_section">Section / seat area</label>
                        <input class="input" id="tt_section" type="text" name="section" value="{{ old('section') }}" maxlength="80">
                    </div>
                    <div class="field">
                        <label for="tt_sales_start_at">Sales start</label>
                        <input class="input" id="tt_sales_start_at" type="datetime-local" name="sales_start_at" value="{{ old('sales_start_at') }}">
                    </div>
                    <div class="field">
                        <label for="tt_sales_end_at">Sales end</label>
                        <input class="input" id="tt_sales_end_at" type="datetime-local" name="sales_end_at" value="{{ old('sales_end_at') }}">
                    </div>
                    <div class="field">
                        <label class="check">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', true))>
                            Active
                        </label>
                    </div>
                    <div class="field full">
                        <label for="tt_description">Description</label>
                        <textarea class="input" id="tt_description" name="description" rows="2" maxlength="2000">{{ old('description') }}</textarea>
                    </div>
                </div>
                <button class="btn btn-primary" type="submit">Add ticket type</button>
            </form>
        </div>

        @if ($event->ticketTypes->isNotEmpty())
            <div class="panel-body">
                <h3 class="panel-title" style="margin-bottom:12px;">Edit a ticket type</h3>
                @foreach ($event->ticketTypes as $ticketType)
                    <details style="margin-bottom:10px;">
                        <summary style="cursor:pointer;">{{ $ticketType->name }} · {{ \App\Modules\Wallet\Support\Money::format((int) $ticketType->price, $event->currency) }}</summary>
                        <form method="POST" action="{{ route('admin.events.ticket-types.update', [$event, $ticketType]) }}" style="margin-top:10px;">
                            @csrf
                            @method('PUT')
                            <div class="form-grid">
                                <div class="field">
                                    <label>Name</label>
                                    <input class="input" type="text" name="name" value="{{ $ticketType->name }}" maxlength="120" required>
                                </div>
                                <div class="field">
                                    <label>Price</label>
                                    <input class="input" type="number" min="0" name="price" value="{{ (int) $ticketType->price }}" required>
                                </div>
                                <div class="field">
                                    <label>Quantity</label>
                                    <input class="input" type="number" min="1" name="quantity_total" value="{{ (int) $ticketType->quantity_total }}" required>
                                </div>
                                <div class="field">
                                    <label>Min per order</label>
                                    <input class="input" type="number" min="1" max="50" name="min_per_order" value="{{ (int) $ticketType->min_per_order }}" required>
                                </div>
                                <div class="field">
                                    <label>Max per order</label>
                                    <input class="input" type="number" min="1" max="50" name="max_per_order" value="{{ (int) $ticketType->max_per_order }}" required>
                                </div>
                                <div class="field">
                                    <label>Section</label>
                                    <input class="input" type="text" name="section" value="{{ $ticketType->section }}" maxlength="80">
                                </div>
                                <div class="field">
                                    <label>Sales start</label>
                                    <input class="input" type="datetime-local" name="sales_start_at" value="{{ $ticketType->sales_start_at?->format('Y-m-d\TH:i') }}">
                                </div>
                                <div class="field">
                                    <label>Sales end</label>
                                    <input class="input" type="datetime-local" name="sales_end_at" value="{{ $ticketType->sales_end_at?->format('Y-m-d\TH:i') }}">
                                </div>
                                <div class="field">
                                    <label class="check">
                                        <input type="hidden" name="is_active" value="0">
                                        <input type="checkbox" name="is_active" value="1" @checked($ticketType->is_active)>
                                        Active
                                    </label>
                                </div>
                                <div class="field full">
                                    <label>Description</label>
                                    <textarea class="input" name="description" rows="2" maxlength="2000">{{ $ticketType->description }}</textarea>
                                </div>
                            </div>
                            <button class="btn btn-primary" type="submit">Save ticket type</button>
                        </form>
                        <form method="POST" action="{{ route('admin.events.ticket-types.destroy', [$event, $ticketType]) }}" onsubmit="return confirm('Remove this ticket type?');" style="margin-top:8px;">
                            @csrf
                            @method('DELETE')
                            <button class="btn btn-sm btn-muted" type="submit">Delete ticket type</button>
                        </form>
                    </details>
                @endforeach
            </div>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent orders</h2>
            <a class="btn btn-sm" href="{{ route('admin.events.orders.index', ['event_id' => $event->id]) }}">View all</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Buyer</th>
                        <th class="num">Tickets</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                        <th>Placed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($event->orders as $order)
                        <tr>
                            <td><a class="link" href="{{ route('admin.events.orders.show', $order) }}">{{ $order->reference }}</a></td>
                            <td>{{ $order->user?->displayName() ?? '—' }}</td>
                            <td class="num">{{ $order->tickets->count() }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $order->total, $order->currency) }}</td>
                            <td><span class="badge {{ $order->status === 'paid' ? 'is-green' : 'is-amber' }}">{{ $order->status }}</span></td>
                            <td>{{ $order->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty">No orders yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
