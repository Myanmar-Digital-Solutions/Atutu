@extends('admin.layouts.app')

@section('title', 'Room inventory')
@section('heading', 'Stays')
@section('subheading', $roomType->property?->name.' · '.$roomType->name)

@section('content')
    @include('admin.bookings.partials.tabs')

    <div class="panel-head" style="margin-bottom:12px;">
        <a class="btn btn-sm btn-muted" href="{{ route('admin.stays.properties.show', $roomType->booking_property_id) }}">Back to property</a>
        <form class="filters" method="GET" action="{{ route('admin.stays.room-types.inventory', $roomType) }}">
            <input class="input" type="date" name="from" value="{{ $from }}">
            <input class="input" type="date" name="to" value="{{ $to }}">
            <button class="btn" type="submit">Load window</button>
        </form>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Availability</h2>
                <span class="badge is-gray">{{ count($days) }} days</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th class="num">Total</th>
                            <th class="num">Booked</th>
                            <th class="num">Remaining</th>
                            <th class="num">Price</th>
                            <th>State</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($days as $day)
                            <tr>
                                <td>{{ \Illuminate\Support\Carbon::parse($day['date'])->format('D, M j') }}</td>
                                <td class="num">{{ $day['total_units'] }}</td>
                                <td class="num">{{ $day['booked_units'] }}</td>
                                <td class="num">{{ max(0, $day['total_units'] - $day['booked_units']) }}</td>
                                <td class="num">{{ $day['price'] !== null ? number_format($day['price']) : 'base' }}</td>
                                <td>
                                    @if ($day['is_closed'])
                                        <span class="badge is-red">closed</span>
                                    @elseif ($day['booked_units'] >= $day['total_units'])
                                        <span class="badge is-amber">sold out</span>
                                    @else
                                        <span class="badge is-green">open</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Update a date range</h2>
            </div>
            <form method="POST" action="{{ route('admin.stays.room-types.inventory.update', $roomType) }}">
                @csrf
                <div class="form-grid">
                    <div class="field">
                        <label for="start_date">Start date</label>
                        <input class="input" id="start_date" type="date" name="start_date" value="{{ old('start_date', $from) }}" required>
                    </div>
                    <div class="field">
                        <label for="end_date">End date</label>
                        <input class="input" id="end_date" type="date" name="end_date" value="{{ old('end_date', $to) }}" required>
                    </div>
                    <div class="field">
                        <label for="total_units">Total units</label>
                        <input class="input" id="total_units" type="number" min="0" max="1000" name="total_units" value="{{ old('total_units', (int) $roomType->total_units) }}" required>
                    </div>
                    <div class="field">
                        <label for="price">Nightly price override</label>
                        <input class="input" id="price" type="number" min="0" name="price" value="{{ old('price') }}" placeholder="Blank uses base price">
                    </div>
                    <div class="field full">
                        <label class="check">
                            <input type="hidden" name="is_closed" value="0">
                            <input type="checkbox" name="is_closed" value="1" @checked(old('is_closed'))>
                            Close sales for these dates
                        </label>
                    </div>
                </div>
                <div class="panel-body">
                    <button class="btn btn-primary" type="submit">Apply to range</button>
                </div>
            </form>
        </section>
    </div>
@endsection
