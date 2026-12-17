@extends('admin.layouts.app')

@section('title', 'Cinema venues')
@section('heading', 'Cinema venues')
@section('subheading', 'Cinema chains, their screens and the member running each one')

@section('content')
    @include('admin.cinema.partials.tabs')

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
            <h2 class="panel-title">Venues</h2>
            <span class="badge is-gray">{{ number_format($venues->total()) }} total</span>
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
        @include('admin.partials.pagination', ['paginator' => $venues])
    </section>
@endsection
