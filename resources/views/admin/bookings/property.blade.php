@extends('admin.layouts.app')

@section('title', $property->name)
@section('heading', 'Stays')
@section('subheading', $property->city.' · '.str_replace('_', ' ', ucfirst($property->type)))

@section('content')
    @include('admin.bookings.partials.tabs')

    <div class="panel-head" style="margin-bottom:12px;">
        <a class="btn btn-sm btn-muted" href="{{ route('admin.stays.properties.index') }}">Back to properties</a>
        <div style="display:flex;gap:8px;">
            @foreach (['published' => 'Publish', 'suspended' => 'Suspend', 'archived' => 'Archive'] as $status => $label)
                @if ($property->status !== $status)
                    <form method="POST" action="{{ route('admin.stays.properties.status', $property) }}">
                        @csrf
                        <input type="hidden" name="status" value="{{ $status }}">
                        <button class="btn btn-sm {{ $status === 'published' ? 'btn-primary' : 'btn-muted' }}" type="submit">{{ $label }}</button>
                    </form>
                @endif
            @endforeach
            <a class="btn btn-sm" href="{{ route('admin.stays.bookings.index', ['property_id' => $property->id]) }}">Bookings</a>
        </div>
    </div>

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">From price</span>
            <span class="stat-value">{{ number_format((int) $property->min_price) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($property->currency) }} per night</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Rating</span>
            <span class="stat-value">{{ number_format((float) $property->rating_avg, 1) }}</span>
            <span class="stat-hint">{{ (int) $property->reviews_count }} reviews</span>
        </div>
        <div class="stat">
            <span class="stat-label">Stays</span>
            <span class="stat-value">{{ number_format((int) $property->stays_count) }}</span>
            <span class="stat-hint">Total bookings</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Status</span>
            <span class="stat-value" style="font-size:20px;">{{ str_replace('_', ' ', $property->status) }}</span>
            <span class="stat-hint">{{ $property->is_featured ? 'Featured' : 'Standard listing' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Property details</h2>
        </div>
        <form method="POST" action="{{ route('admin.stays.properties.update', $property) }}">
            @csrf
            @method('PUT')
            <div class="form-grid">
                <div class="field">
                    <label for="name">Name</label>
                    <input class="input" id="name" type="text" name="name" value="{{ old('name', $property->name) }}" maxlength="160" required>
                </div>
                <div class="field">
                    <label for="slug">Slug</label>
                    <input class="input" id="slug" type="text" name="slug" value="{{ old('slug', $property->slug) }}" maxlength="140">
                </div>
                <div class="field">
                    <label for="type">Type</label>
                    <select class="select" id="type" name="type">
                        @foreach ($types as $type)
                            <option value="{{ $type }}" @selected(old('type', $property->type) === $type)>{{ str_replace('_', ' ', ucfirst($type)) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="status">Status</label>
                    <select class="select" id="status" name="status">
                        @foreach (\App\Modules\Bookings\Models\BookingProperty::STATUSES as $status)
                            <option value="{{ $status }}" @selected(old('status', $property->status) === $status)>{{ str_replace('_', ' ', ucfirst($status)) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="city">City</label>
                    <input class="input" id="city" type="text" name="city" value="{{ old('city', $property->city) }}" maxlength="120" required>
                </div>
                <div class="field">
                    <label for="area">Area</label>
                    <input class="input" id="area" type="text" name="area" value="{{ old('area', $property->area) }}" maxlength="120">
                </div>
                <div class="field full">
                    <label for="address">Address</label>
                    <input class="input" id="address" type="text" name="address" value="{{ old('address', $property->address) }}" maxlength="255" required>
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="4" maxlength="5000">{{ old('description', $property->description) }}</textarea>
                </div>
                <div class="field">
                    <label for="check_in_time">Check-in time</label>
                    <input class="input" id="check_in_time" type="text" name="check_in_time" value="{{ old('check_in_time', $property->check_in_time) }}" maxlength="5" required>
                </div>
                <div class="field">
                    <label for="check_out_time">Check-out time</label>
                    <input class="input" id="check_out_time" type="text" name="check_out_time" value="{{ old('check_out_time', $property->check_out_time) }}" maxlength="5" required>
                </div>
                <div class="field">
                    <label for="cancellation_policy">Cancellation policy</label>
                    <select class="select" id="cancellation_policy" name="cancellation_policy">
                        @foreach ($policies as $policy)
                            <option value="{{ $policy }}" @selected(old('cancellation_policy', $property->cancellation_policy) === $policy)>{{ str_replace('_', ' ', ucfirst($policy)) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="cancellation_free_hours">Free cancellation hours</label>
                    <input class="input" id="cancellation_free_hours" type="number" min="0" max="8760" name="cancellation_free_hours" value="{{ old('cancellation_free_hours', $property->cancellation_free_hours) }}">
                </div>
                <div class="field">
                    <label for="cancellation_refund_bps">Refund basis points (10000 = 100%)</label>
                    <input class="input" id="cancellation_refund_bps" type="number" min="0" max="10000" name="cancellation_refund_bps" value="{{ old('cancellation_refund_bps', $property->cancellation_refund_bps) }}">
                </div>
                <div class="field">
                    <label for="provider_user_id">Provider member ID</label>
                    <input class="input" id="provider_user_id" type="number" min="1" name="provider_user_id" value="{{ old('provider_user_id', $property->provider_user_id) }}" placeholder="Platform-operated when blank">
                </div>
                <div class="field">
                    <label for="cover_image_url">Cover image URL</label>
                    <input class="input" id="cover_image_url" type="url" name="cover_image_url" value="{{ old('cover_image_url', $property->cover_image_url) }}" maxlength="500">
                </div>
                <div class="field">
                    <label for="latitude">Latitude</label>
                    <input class="input" id="latitude" type="number" step="0.0000001" name="latitude" value="{{ old('latitude', $property->latitude) }}">
                </div>
                <div class="field">
                    <label for="longitude">Longitude</label>
                    <input class="input" id="longitude" type="number" step="0.0000001" name="longitude" value="{{ old('longitude', $property->longitude) }}">
                </div>
                <div class="field full">
                    <label for="amenities">Amenities (comma or line separated)</label>
                    <input class="input" id="amenities" type="text" name="amenities" value="{{ old('amenities', implode(', ', $property->amenities ?? [])) }}" maxlength="2000">
                </div>
                <div class="field full">
                    <label for="images">Image URLs (one per line)</label>
                    <textarea class="input" id="images" name="images" rows="2" maxlength="5000">{{ old('images', implode("\n", $property->images ?? [])) }}</textarea>
                </div>
                <div class="field">
                    <label class="check">
                        <input type="hidden" name="is_featured" value="0">
                        <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $property->is_featured))>
                        Featured property
                    </label>
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Save changes</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Room types</h2>
            <span class="badge is-gray">{{ $property->roomTypes->count() }} configured</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Room type</th>
                        <th class="num">Guests</th>
                        <th class="num">Beds</th>
                        <th class="num">Base price</th>
                        <th class="num">Units</th>
                        <th>Active</th>
                        <th>Inventory</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($property->roomTypes as $roomType)
                        <tr>
                            <td>
                                <strong>{{ $roomType->name }}</strong>
                                <span class="cell-sub">#{{ $roomType->id }}</span>
                            </td>
                            <td class="num">{{ (int) $roomType->max_guests }}</td>
                            <td class="num">{{ (int) $roomType->beds }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $roomType->base_price, $property->currency) }}</td>
                            <td class="num">{{ (int) $roomType->total_units }}</td>
                            <td><span class="badge {{ $roomType->is_active ? 'is-green' : 'is-gray' }}">{{ $roomType->is_active ? 'active' : 'inactive' }}</span></td>
                            <td><a class="link" href="{{ route('admin.stays.room-types.inventory', $roomType) }}">Manage</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No room types yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-body">
            <h3 class="panel-title" style="margin-bottom:12px;">Add a room type</h3>
            <form method="POST" action="{{ route('admin.stays.properties.room-types.store', $property) }}">
                @csrf
                <div class="form-grid">
                    <div class="field">
                        <label for="rt_name">Name</label>
                        <input class="input" id="rt_name" type="text" name="name" value="{{ old('name') }}" maxlength="120" required>
                    </div>
                    <div class="field">
                        <label for="rt_base_price">Base price per night</label>
                        <input class="input" id="rt_base_price" type="number" min="0" name="base_price" value="{{ old('base_price') }}" required>
                    </div>
                    <div class="field">
                        <label for="rt_max_guests">Max guests</label>
                        <input class="input" id="rt_max_guests" type="number" min="1" max="50" name="max_guests" value="{{ old('max_guests', 2) }}" required>
                    </div>
                    <div class="field">
                        <label for="rt_beds">Beds</label>
                        <input class="input" id="rt_beds" type="number" min="1" max="20" name="beds" value="{{ old('beds', 1) }}" required>
                    </div>
                    <div class="field">
                        <label for="rt_total_units">Total units</label>
                        <input class="input" id="rt_total_units" type="number" min="1" max="1000" name="total_units" value="{{ old('total_units', 1) }}" required>
                    </div>
                    <div class="field">
                        <label for="rt_size_sqm">Size (m²)</label>
                        <input class="input" id="rt_size_sqm" type="number" min="1" name="size_sqm" value="{{ old('size_sqm') }}">
                    </div>
                    <div class="field">
                        <label for="rt_position">Position</label>
                        <input class="input" id="rt_position" type="number" min="0" name="position" value="{{ old('position', 0) }}">
                    </div>
                    <div class="field">
                        <label class="check">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', true))>
                            Active
                        </label>
                    </div>
                    <div class="field full">
                        <label for="rt_description">Description</label>
                        <textarea class="input" id="rt_description" name="description" rows="2" maxlength="3000">{{ old('description') }}</textarea>
                    </div>
                    <div class="field full">
                        <label for="rt_amenities">Amenities (comma or line separated)</label>
                        <input class="input" id="rt_amenities" type="text" name="amenities" value="{{ old('amenities') }}" maxlength="2000">
                    </div>
                </div>
                <button class="btn btn-primary" type="submit">Add room type</button>
            </form>
        </div>

        @if ($property->roomTypes->isNotEmpty())
            <div class="panel-body">
                <h3 class="panel-title" style="margin-bottom:12px;">Edit a room type</h3>
                @foreach ($property->roomTypes as $roomType)
                    <details style="margin-bottom:10px;">
                        <summary style="cursor:pointer;">{{ $roomType->name }} · {{ \App\Modules\Wallet\Support\Money::format((int) $roomType->base_price, $property->currency) }}</summary>
                        <form method="POST" action="{{ route('admin.stays.properties.room-types.update', [$property, $roomType]) }}" style="margin-top:10px;">
                            @csrf
                            @method('PUT')
                            <div class="form-grid">
                                <div class="field">
                                    <label>Name</label>
                                    <input class="input" type="text" name="name" value="{{ $roomType->name }}" maxlength="120" required>
                                </div>
                                <div class="field">
                                    <label>Base price</label>
                                    <input class="input" type="number" min="0" name="base_price" value="{{ (int) $roomType->base_price }}" required>
                                </div>
                                <div class="field">
                                    <label>Max guests</label>
                                    <input class="input" type="number" min="1" max="50" name="max_guests" value="{{ (int) $roomType->max_guests }}" required>
                                </div>
                                <div class="field">
                                    <label>Beds</label>
                                    <input class="input" type="number" min="1" max="20" name="beds" value="{{ (int) $roomType->beds }}" required>
                                </div>
                                <div class="field">
                                    <label>Total units</label>
                                    <input class="input" type="number" min="1" max="1000" name="total_units" value="{{ (int) $roomType->total_units }}" required>
                                </div>
                                <div class="field">
                                    <label>Size (m²)</label>
                                    <input class="input" type="number" min="1" name="size_sqm" value="{{ $roomType->size_sqm }}">
                                </div>
                                <div class="field">
                                    <label>Position</label>
                                    <input class="input" type="number" min="0" name="position" value="{{ (int) $roomType->position }}">
                                </div>
                                <div class="field">
                                    <label class="check">
                                        <input type="hidden" name="is_active" value="0">
                                        <input type="checkbox" name="is_active" value="1" @checked($roomType->is_active)>
                                        Active
                                    </label>
                                </div>
                                <div class="field full">
                                    <label>Amenities</label>
                                    <input class="input" type="text" name="amenities" value="{{ implode(', ', $roomType->amenities ?? []) }}" maxlength="2000">
                                </div>
                                <div class="field full">
                                    <label>Description</label>
                                    <textarea class="input" name="description" rows="2" maxlength="3000">{{ $roomType->description }}</textarea>
                                </div>
                            </div>
                            <div style="display:flex;gap:8px;">
                                <button class="btn btn-primary" type="submit">Save room type</button>
                            </div>
                        </form>
                        <form method="POST" action="{{ route('admin.stays.properties.room-types.destroy', [$property, $roomType]) }}" onsubmit="return confirm('Remove this room type?');" style="margin-top:8px;">
                            @csrf
                            @method('DELETE')
                            <button class="btn btn-sm btn-muted" type="submit">Delete room type</button>
                        </form>
                    </details>
                @endforeach
            </div>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Guest reviews</h2>
            <span class="badge is-gray">{{ (int) $property->reviews_count }} total</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Guest</th>
                        <th class="num">Rating</th>
                        <th>Comment</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($property->reviews as $review)
                        <tr>
                            <td>{{ $review->user?->displayName() ?? 'Guest' }}</td>
                            <td class="num">{{ (int) $review->rating }} / 5</td>
                            <td>{{ $review->comment ?? '—' }}</td>
                            <td>{{ $review->created_at?->format('M j, Y') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="empty">No reviews yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
