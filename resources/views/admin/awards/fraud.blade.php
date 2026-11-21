@extends('admin.layouts.app')

@section('title', 'Vote audit · '.$edition->title)
@section('heading', 'Vote audit')
@section('subheading', $edition->title.' · who shares a network or a device, and what that group carried')

@section('content')
    @php $clip = fn (?string $value, int $max): string => $value === null || $value === '' ? '—' : \Illuminate\Support\Str::limit($value, $max, '…'); @endphp

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $edition->title }}
                        <span class="badge {{ $edition->status === 'voting' ? 'is-green' : 'is-gray' }}">{{ ucfirst($edition->status) }}</span>
                    </div>
                    <div class="profile-sub">
                        A ballot is one member, so a crowd of accounts behind one address is what a bought category looks like.
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.awards.editions.show', $edition) }}">Back to the ceremony</a>
                <a class="btn btn-sm" href="{{ route('admin.awards.index') }}">All ceremonies</a>
            </div>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Ballots</span>
            <span class="stat-value">{{ number_format($totals['votes']) }}</span>
            <span class="stat-hint">Free, boosted and jury rows on the ledger</span>
        </div>
        <div class="stat">
            <span class="stat-label">Members</span>
            <span class="stat-value">{{ number_format($totals['members']) }}</span>
            <span class="stat-hint">{{ $totals['members'] > 0 ? number_format($totals['votes'] / max(1, $totals['members']), 1) : '0' }} ballots each on average</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Paid votes</span>
            <span class="stat-value">{{ number_format($totals['paid']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} spent on boosts</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Address limit</span>
            <span class="stat-value">{{ $threshold }}</span>
            <span class="stat-hint">members per {{ $window }} minutes before the guard blocks a network</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">The last hour</h2>
            <span class="cell-sub">Grouped by salted address and device handle — the raw address is never stored, so this is as close as anyone gets to it</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Address</th>
                        <th>Device</th>
                        <th class="num">Ballots</th>
                        <th class="num">Members</th>
                        <th class="num">Votes carried</th>
                        <th class="num">Paid</th>
                        <th>Read</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($clusters['last_hour'] as $row)
                        <tr>
                            <td><span class="mono">{{ $clip($row->ip_hash, 16) }}</span></td>
                            <td>
                                @if ($row->device_label)
                                    <span class="cell-sub">{{ $clip($row->device_label, 40) }}</span>
                                @else
                                    <span class="cell-sub">no handle</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format((int) $row->ballots) }}</td>
                            <td class="num">{{ number_format((int) $row->members) }}</td>
                            <td class="num">{{ number_format((int) $row->votes) }}</td>
                            <td class="num">{{ number_format((int) $row->paid) }}</td>
                            <td>
                                @if ((int) $row->members >= $threshold)
                                    <span class="badge is-red">At the block limit</span>
                                    <span class="cell-sub">The guard stops further votes from this address, but these ballots already landed.</span>
                                @elseif ((int) $row->members > 1)
                                    <span class="badge is-amber">{{ (int) $row->members }} accounts</span>
                                @else
                                    <span class="badge is-gray">Single member</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">Nothing has been voted in the last hour.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Every address on this ceremony</h2>
            <span class="cell-sub">Whole ballot window, most crowded first</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Address</th>
                        <th class="num">Ballots</th>
                        <th class="num">Members</th>
                        <th class="num">Votes carried</th>
                        <th>Read</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($clusters['all_time'] as $row)
                        <tr>
                            <td><span class="mono">{{ \Illuminate\Support\Str::limit((string) $row->ip_hash, 24) }}</span></td>
                            <td class="num">{{ number_format((int) $row->ballots) }}</td>
                            <td class="num">{{ number_format((int) $row->members) }}</td>
                            <td class="num">{{ number_format((int) $row->votes) }}</td>
                            <td>
                                @if ((int) $row->members >= $threshold)
                                    <span class="badge is-red">Crowded</span>
                                @elseif ((int) $row->members >= max(2, (int) floor($threshold / 2)))
                                    <span class="badge is-amber">Worth a look</span>
                                @else
                                    <span class="badge is-gray">Normal</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No address evidence recorded yet — older builds did not salt the vote.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-body">
            <p class="cell-sub">
                A result is only worth anything if nobody can credibly claim it was bought. Sealing a category recomputes the
                standings from these ledger rows, so if you withdraw a farmed ballot before the seal it does not change the
                winner by accident — it changes it on purpose.
            </p>
        </div>
    </section>
@endsection
