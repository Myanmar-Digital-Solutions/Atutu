@extends('admin.layouts.app')

@php
    $money = fn (?int $value): string => \App\Modules\Wallet\Support\Money::format((int) $value, $currency);
@endphp

@section('title', 'Storage packs')
@section('heading', 'Cloud storage')
@section('subheading', 'Named bundles of gigabytes — optional, because the product sells by the gigabyte without them')

@section('content')
    @include('admin.cloud.partials.tabs')

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Why a pack exists</h2>
            <a class="btn btn-sm" href="{{ route('admin.cloud.plans.create') }}">New pack</a>
        </div>
        <div class="panel-body">
            <p class="help">
                A member can always buy {{ $money($rate) }} per GB per month straight from the storage screen, and that
                needs no pack at all. A pack is only worth naming when it costs less than the same space bought by the
                gigabyte — for example 5 GB for under {{ $money(5 * $rate) }} — because that difference is the whole
                reason to choose it.
            </p>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Packs</h2>
            <span class="help">Paused packs disappear from the buy screen; purchases already made keep running.</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Pack</th>
                        <th class="num">Size</th>
                        <th class="num">Monthly</th>
                        <th class="num">Per GB</th>
                        <th class="num">vs linear</th>
                        <th class="num">Yearly</th>
                        <th>Status</th>
                        <th class="num">Purchases</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($plans as $plan)
                        @php
                            $linear = (int) $plan->gigabytes * $rate;
                            $delta = $linear - (int) $plan->price_monthly;
                        @endphp
                        <tr>
                            <td>
                                <div class="cell-main">{{ $plan->name }}</div>
                                <div class="cell-sub mono">{{ $plan->slug }}</div>
                                @if ($plan->description)
                                    <div class="cell-sub">{{ $plan->description }}</div>
                                @endif
                            </td>
                            <td class="num">{{ (int) $plan->gigabytes }} GB</td>
                            <td class="num">{{ $money((int) $plan->price_monthly) }}</td>
                            <td class="num">{{ $money((int) round((int) $plan->price_monthly / max(1, (int) $plan->gigabytes))) }}</td>
                            <td class="num">
                                @if ($delta > 0)
                                    <span class="badge is-green tiny">−{{ $money($delta) }}</span>
                                @elseif ($delta === 0)
                                    <span class="badge is-gray tiny">same</span>
                                @else
                                    <span class="badge is-red tiny">+{{ $money(-$delta) }}</span>
                                @endif
                            </td>
                            <td class="num">
                                {{ $plan->price_yearly !== null && (int) $plan->price_yearly > 0 ? $money((int) $plan->price_yearly) : '—' }}
                            </td>
                            <td>
                                <span class="badge {{ $plan->is_active ? 'is-green' : 'is-gray' }}">{{ $plan->is_active ? 'On sale' : 'Paused' }}</span>
                                @if (! $plan->is_public)
                                    <span class="badge is-blue tiny">Private</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($plan->subscriptions_count) }}</td>
                            <td>
                                <details class="quick-actions">
                                    <summary class="btn btn-sm">Manage</summary>
                                    <div class="quick-actions-body">
                                        <a class="btn btn-sm btn-muted" href="{{ route('admin.cloud.plans.edit', $plan) }}">Edit</a>
                                        <form method="POST" action="{{ route('admin.cloud.plans.toggle', $plan) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">{{ $plan->is_active ? 'Pause' : 'Resume' }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.cloud.plans.destroy', $plan) }}" onsubmit="return confirm('Remove &quot;{{ $plan->name }}&quot;? Purchases already made are untouched.');">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-danger" type="submit">Remove</button>
                                        </form>
                                    </div>
                                </details>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No packs yet — members buy by the gigabyte at {{ $money($rate) }}.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
