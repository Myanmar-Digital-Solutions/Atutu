@extends('admin.layouts.app')

@section('title', 'Cinema tickets')
@section('heading', 'Cinema tickets')
@section('subheading', 'Front-desk check-in, issued tickets and seat waitlists')

@section('content')
    @include('admin.cinema.partials.tabs')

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
                        @foreach ($checkInShowtimes as $showtime)
                            <option value="{{ $showtime->id }}" @selected((int) old('cinema_showtime_id') === (int) $showtime->id)>
                                {{ $showtime->starts_at?->format('M j H:i') }} · {{ $showtime->movie?->title }} · {{ $showtime->screen_name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="checkin_code">Ticket code</label>
                    <input class="input" id="checkin_code" type="text" name="code" value="{{ old('code') }}" maxlength="40" placeholder="CT..." required>
                </div>
            </div>
            <div class="panel-body">
                <button class="btn btn-primary" type="submit">Check in ticket</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Tickets</h2>
            <span class="badge is-gray">{{ number_format($tickets->total()) }} total</span>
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
        @include('admin.partials.pagination', ['paginator' => $tickets])
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Waitlist</h2>
            <span class="badge is-gray">{{ number_format($waitlist->total()) }} waiting</span>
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
        @include('admin.partials.pagination', ['paginator' => $waitlist])
    </section>
@endsection
