@extends('territory.layouts.app')

@section('title', 'My territory')
@section('heading', 'Everything on my ground')
@section('subheading', 'Listings inside '.$territory?->fullName().' — you read these, the shop owns them')

@section('content')
    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Merchants</h2>
                <span class="badge is-gray">{{ number_format($businesses->total()) }}</span>
            </div>
            <form class="filters" method="GET" action="{{ route('agent.territory') }}">
                @if (request('agent'))
                    <input type="hidden" name="agent" value="{{ request('agent') }}">
                @endif
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Name, address or phone">
                <button class="btn" type="submit">Search</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('agent.territory') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Merchant</th>
                    <th>Area</th>
                    <th class="num">Rating</th>
                    <th>Phone</th>
                    <th>Your book</th>
                    <th>If it is wrong</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($businesses as $business)
                    <tr>
                        <td>
                            <div class="tree-cell">
                                @if ($business->logo_url)
                                    <img class="thumb thumb-sm" src="{{ $business->logo_url }}" alt="">
                                @else
                                    <span class="category-avatar">{{ mb_strtoupper(mb_substr($business->name, 0, 1)) }}</span>
                                @endif
                                <div class="tree-text">
                                    <div class="cell-main">{{ $business->name }}</div>
                                    <div class="cell-sub">{{ $business->category }} @if ($business->address) · {{ $business->address }} @endif</div>
                                </div>
                            </div>
                        </td>
                        <td class="cell-sub">
                            {{ $business->area?->name ?? 'No area' }}
                            @if ($business->area?->geoDivision)
                                <div class="cell-sub">{{ $business->area->geoDivision->name_local ?: $business->area->geoDivision->name }}</div>
                            @endif
                        </td>
                        <td class="num">{{ number_format((float) $business->rating, 1) }}</td>
                        <td class="cell-sub mono">{{ $business->phone ?: '—' }}</td>
                        <td>
                            @if (isset($filed[(int) $business->id]))
                                <span class="badge is-green">In your book</span>
                            @else
                                <a class="btn btn-sm btn-muted" href="{{ route('agent.book', ['add' => $business->id]) }}">Add</a>
                            @endif
                        </td>
                        <td>
                            {{-- The listing belongs to the shop, so there is no form here —
                                 only the ask that carries what the agent believes is wrong. --}}
                            <a class="btn btn-sm btn-muted" href="{{ route('agent.requests', ['business' => $business->id]) }}">Tell Atutu</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="empty">
                            {{ $search !== '' ? 'No listing in your territory matches that search.' : 'Nothing is filed in this territory yet. Merchants appear here as they join Atutu.' }}
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $businesses])
    </section>
@endsection
