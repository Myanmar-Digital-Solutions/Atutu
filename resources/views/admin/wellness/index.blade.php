@extends('admin.layouts.app')

@section('title', 'Wellness')
@section('heading', 'Fitness & wellness')
@section('subheading', 'Venues, services and appointment slots')

@section('content')
    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Venues</span>
            <span class="stat-value">{{ number_format($stats['venues']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published']) }} published</span>
        </div>
        <div class="stat">
            <span class="stat-label">Active services</span>
            <span class="stat-value">{{ number_format($stats['services']) }}</span>
            <span class="stat-hint">Bookable treatments</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Appointments</span>
            <span class="stat-value">{{ number_format($stats['appointments']) }}</span>
            <span class="stat-hint">{{ number_format($stats['upcoming']) }} upcoming</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wellness.currency', 'MMK')) }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Add a wellness venue</h2>
        </div>
        <form method="POST" action="{{ route('admin.wellness.venues.store') }}">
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
                            <option value="{{ $type }}" @selected(old('type', 'gym') === $type)>{{ ucfirst($type) }}</option>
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
                <div class="field">
                    <label for="phone">Phone</label>
                    <input class="input" id="phone" type="text" name="phone" value="{{ old('phone') }}" maxlength="30">
                </div>
                <div class="field full">
                    <label for="address">Address</label>
                    <input class="input" id="address" type="text" name="address" value="{{ old('address') }}" maxlength="255" required>
                </div>
                <div class="field">
                    <label for="open_time">Opens</label>
                    <input class="input" id="open_time" type="time" name="open_time" value="{{ old('open_time', '08:00') }}" required>
                </div>
                <div class="field">
                    <label for="close_time">Closes</label>
                    <input class="input" id="close_time" type="time" name="close_time" value="{{ old('close_time', '20:00') }}" required>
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
                        Featured venue
                    </label>
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="5000">{{ old('description') }}</textarea>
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
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Venue</th>
                        <th>City</th>
                        <th>Type</th>
                        <th class="num">Services</th>
                        <th class="num">Appointments</th>
                        <th>Status</th>
                        <th>Add service</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($venues as $venue)
                        <tr>
                            <td>
                                <strong>{{ $venue->name }}</strong>
                                <span class="cell-sub">{{ $venue->open_time }} – {{ $venue->close_time }}</span>
                            </td>
                            <td>{{ $venue->city }}</td>
                            <td>{{ ucfirst($venue->type) }}</td>
                            <td class="num">{{ (int) $venue->services_count }}</td>
                            <td class="num">{{ (int) $venue->appointments_count }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.wellness.venues.status', $venue) }}">
                                    @csrf
                                    <select class="select" name="status" onchange="this.form.submit()">
                                        @foreach ($statuses as $status)
                                            <option value="{{ $status }}" @selected($venue->status === $status)>{{ ucfirst($status) }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.wellness.venues.services.store', $venue) }}" class="filters">
                                    @csrf
                                    <input class="input" type="text" name="name" placeholder="Service" maxlength="120" required>
                                    <input class="input" type="text" name="type" placeholder="Type" maxlength="60" value="session" required>
                                    <input class="input" type="number" name="duration_minutes" min="15" value="60" style="max-width: 5rem;" required>
                                    <input class="input" type="number" name="price" min="0" placeholder="Price" style="max-width: 7rem;" required>
                                    <button class="btn" type="submit">Add</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No venues yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent appointments</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Venue</th>
                        <th>Service</th>
                        <th>Guest</th>
                        <th>Date & time</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($appointments as $appointment)
                        <tr>
                            <td>{{ $appointment->reference }}</td>
                            <td>{{ $appointment->venue?->name }}</td>
                            <td>{{ $appointment->service?->name }}</td>
                            <td>{{ $appointment->guest_name }}</td>
                            <td>{{ $appointment->appointment_date?->format('M j, Y') }} {{ $appointment->start_time }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $appointment->total, $appointment->currency) }}</td>
                            <td>
                                <span class="badge {{ $appointment->status === 'cancelled' ? 'is-red' : ($appointment->status === 'completed' ? 'is-green' : 'is-gray') }}">
                                    {{ str_replace('_', ' ', $appointment->status) }}
                                </span>
                            </td>
                            <td>
                                <div class="filters">
                                    @if ($appointment->status === \App\Modules\Wellness\Models\WellnessAppointment::STATUS_CONFIRMED)
                                        <form method="POST" action="{{ route('admin.wellness.appointments.check-in', $appointment) }}">
                                            @csrf
                                            <button class="btn" type="submit">Check in</button>
                                        </form>
                                    @endif
                                    @if (in_array($appointment->status, ['confirmed', 'checked_in'], true))
                                        <form method="POST" action="{{ route('admin.wellness.appointments.complete', $appointment) }}">
                                            @csrf
                                            <button class="btn" type="submit">Complete</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.wellness.appointments.cancel', $appointment) }}">
                                            @csrf
                                            <button class="btn" type="submit">Refund</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty">No appointments yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
