@extends('admin.layouts.app')

@section('title', 'Stay properties')
@section('heading', 'Stays')
@section('subheading', 'Properties, room types and inventory')

@section('content')
    @include('admin.bookings.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Properties</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All partner and platform stays</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Published</span>
            <span class="stat-value">{{ number_format($stats['published']) }}</span>
            <span class="stat-hint">Accepting bookings</span>
        </div>
        <div class="stat">
            <span class="stat-label">Drafts</span>
            <span class="stat-value">{{ number_format($stats['draft']) }}</span>
            <span class="stat-hint">Not visible to guests</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Suspended</span>
            <span class="stat-value">{{ number_format($stats['suspended']) }}</span>
            <span class="stat-hint">Temporarily hidden</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Add a property</h2>
            <span class="badge is-gray">Publish once room types are configured</span>
        </div>
        <form method="POST" action="{{ route('admin.stays.properties.store') }}">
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
                    <label for="type">Type</label>
                    <select class="select" id="type" name="type">
                        @foreach ($types as $type)
                            <option value="{{ $type }}" @selected(old('type', 'hotel') === $type)>{{ str_replace('_', ' ', ucfirst($type)) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="city">City</label>
                    <input class="input" id="city" type="text" name="city" value="{{ old('city') }}" maxlength="120" required>
                </div>
                <div class="field">
                    <label for="area">Area</label>
                    <input class="input" id="area" type="text" name="area" value="{{ old('area') }}" maxlength="120">
                </div>
                <div class="field full">
                    <label for="address">Address</label>
                    <input class="input" id="address" type="text" name="address" value="{{ old('address') }}" maxlength="255" required>
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="5000">{{ old('description') }}</textarea>
                </div>
                <div class="field">
                    <label for="check_in_time">Check-in time</label>
                    <input class="input" id="check_in_time" type="text" name="check_in_time" value="{{ old('check_in_time', '14:00') }}" maxlength="5" required>
                </div>
                <div class="field">
                    <label for="check_out_time">Check-out time</label>
                    <input class="input" id="check_out_time" type="text" name="check_out_time" value="{{ old('check_out_time', '12:00') }}" maxlength="5" required>
                </div>
                <div class="field">
                    <label for="cancellation_policy">Cancellation policy</label>
                    <select class="select" id="cancellation_policy" name="cancellation_policy">
                        @foreach ($policies as $policy)
                            <option value="{{ $policy }}" @selected(old('cancellation_policy', 'flexible') === $policy)>{{ str_replace('_', ' ', ucfirst($policy)) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="status">Status</label>
                    <select class="select" id="status" name="status">
                        <option value="draft" @selected(old('status', 'draft') === 'draft')>Draft</option>
                        <option value="published" @selected(old('status') === 'published')>Published</option>
                        <option value="suspended" @selected(old('status') === 'suspended')>Suspended</option>
                    </select>
                </div>
                <div class="field">
                    <label for="provider_user_id">Provider member ID</label>
                    <input class="input" id="provider_user_id" type="number" min="1" name="provider_user_id" value="{{ old('provider_user_id') }}" placeholder="Platform-operated when blank">
                </div>
                <div class="field">
                    <label for="cover_image_url">Cover image URL</label>
                    <input class="input" id="cover_image_url" type="url" name="cover_image_url" value="{{ old('cover_image_url') }}" maxlength="500">
                </div>
                <div class="field full">
                    <label for="amenities">Amenities (comma or line separated)</label>
                    <input class="input" id="amenities" type="text" name="amenities" value="{{ old('amenities') }}" maxlength="2000" placeholder="wifi, parking, breakfast">
                </div>
                <div class="field full">
                    <label for="images">Image URLs (one per line)</label>
                    <textarea class="input" id="images" name="images" rows="2" maxlength="5000">{{ old('images') }}</textarea>
                </div>
                <div class="field">
                    <label class="check">
                        <input type="hidden" name="is_featured" value="0">
                        <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured'))>
                        Featured property
                    </label>
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Create property</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.stays.properties.index') }}">
                <input class="input" type="search" name="q" value="{{ request('q') }}" placeholder="Search property or city">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="">All statuses</option>
                    @foreach (\App\Modules\Bookings\Models\BookingProperty::STATUSES as $state)
                        <option value="{{ $state }}" @selected(request('state') === $state)>{{ str_replace('_', ' ', ucfirst($state)) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected(request('sort', 'newest') === 'newest')>Newest first</option>
                    <option value="name" @selected(request('sort') === 'name')>Name</option>
                    <option value="rating" @selected(request('sort') === 'rating')>Top rated</option>
                </select>
                <button class="btn" type="submit">Filter</button>
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Property</th>
                        <th>Type</th>
                        <th>City</th>
                        <th class="num">From</th>
                        <th class="num">Rating</th>
                        <th class="num">Room types</th>
                        <th class="num">Stays</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($properties as $property)
                        <tr>
                            <td>
                                <a class="link" href="{{ route('admin.stays.properties.show', $property) }}">{{ $property->name }}</a>
                                <span class="cell-sub">{{ $property->slug }}</span>
                            </td>
                            <td>{{ str_replace('_', ' ', ucfirst($property->type)) }}</td>
                            <td>{{ $property->city }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $property->min_price, $property->currency) }}</td>
                            <td class="num">{{ number_format((float) $property->rating_avg, 1) }} ({{ (int) $property->reviews_count }})</td>
                            <td class="num">{{ (int) $property->room_types_count }}</td>
                            <td class="num">{{ (int) $property->stays_count }}</td>
                            <td>
                                <span class="badge {{ $property->status === 'published' ? 'is-green' : ($property->status === 'suspended' ? 'is-red' : 'is-gray') }}">
                                    {{ $property->status }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty">No properties match the filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
