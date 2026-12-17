@extends('suite.layouts.app')

@php
    use App\Modules\Suite\Models\SuiteMember;
    use App\Modules\Suite\Support\SuiteApps;

    $canAdminister = $member->atLeast(SuiteMember::ROLE_ADMIN);
@endphp

@section('title', 'Organization')

@section('chips')
    <span class="suite-chip">{{ $workspace->slug }}</span>
    <span class="suite-chip">{{ number_format($seats['used']) }} / {{ number_format($seats['allowed']) }} seats</span>
    @if (! $canAdminister)
        <span class="suite-chip">Read only</span>
    @endif
@endsection

@section('content')
    <form method="POST" action="{{ route('suite.organization.update') }}" class="panel"
          @if (! $canAdminister) onsubmit="return false" @endif>
        @csrf
        @method('PATCH')
        <div class="panel-head">
            <h2 class="panel-title">The business</h2>
            @if (! $canAdminister)
                <span class="panel-sub">Read only — an admin or the owner edits these.</span>
            @endif
        </div>
        <div class="panel-body form-grid">
            <div class="field">
                <label class="field-label" for="name">Name</label>
                <input class="input" id="name" name="name" value="{{ old('name', $workspace->name) }}"
                       maxlength="160" @disabled(! $canAdminister) required>
            </div>
            <div class="field">
                <label class="field-label" for="category">What it does</label>
                <select class="select" id="category" name="category" @disabled(! $canAdminister)>
                    @foreach ($categories as $option)
                        <option value="{{ $option }}" @selected($workspace->category === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label class="field-label" for="currency">Money kept in</label>
                <select class="select" id="currency" name="currency" @disabled(! $canAdminister)>
                    @foreach ($currencies as $code => $label)
                        <option value="{{ $code }}" @selected($workspace->currencyCode() === $code)>{{ $label }}</option>
                    @endforeach
                </select>
                <span class="field-help">Every amount in this workspace carries this label; nothing is converted.</span>
            </div>
            <div class="field">
                <label class="field-label" for="fiscal_month_start">Financial year starts in</label>
                <select class="select" id="fiscal_month_start" name="fiscal_month_start" @disabled(! $canAdminister)>
                    @foreach (range(1, 12) as $month)
                        <option value="{{ $month }}" @selected($workspace->fiscalYearStartMonth() === $month)>
                            {{ \Illuminate\Support\Carbon::create(null, $month)->format('F') }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label class="field-label" for="timezone">Timezone</label>
                <input class="input" id="timezone" name="timezone" value="{{ old('timezone', $workspace->timezone) }}"
                       maxlength="64" @disabled(! $canAdminister)>
            </div>
            <div class="field">
                <label class="field-label" for="tax_registration_number">Tax registration</label>
                <input class="input" id="tax_registration_number" name="tax_registration_number"
                       value="{{ old('tax_registration_number', $workspace->tax_registration_number) }}"
                       maxlength="60" @disabled(! $canAdminister)>
            </div>
            <div class="field">
                <label class="field-label" for="phone">Phone</label>
                <input class="input" id="phone" name="phone" value="{{ old('phone', $workspace->phone) }}"
                       maxlength="40" @disabled(! $canAdminister)>
            </div>
            <div class="field">
                <label class="field-label" for="email">Email</label>
                <input class="input" id="email" type="email" name="email" value="{{ old('email', $workspace->email) }}"
                       maxlength="160" @disabled(! $canAdminister)>
            </div>
            <div class="field field-wide">
                <label class="field-label" for="address">Address</label>
                <input class="input" id="address" name="address" value="{{ old('address', $workspace->address) }}"
                       maxlength="300" @disabled(! $canAdminister)>
            </div>
            <div class="field field-wide">
                <label class="field-label" for="website">Website</label>
                <input class="input" id="website" name="website" value="{{ old('website', $workspace->website) }}"
                       maxlength="255" @disabled(! $canAdminister)>
            </div>
        </div>
        @if ($canAdminister)
            <div class="panel-foot form-actions">
                <button class="btn btn-primary" type="submit">Save</button>
            </div>
        @endif
    </form>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Which apps are open</h2>
            <span class="panel-sub">Closing one takes its data away from every seat at once.</span>
        </div>
        <div class="panel-body panel-body-flush">
            <table class="table">
                <thead>
                <tr>
                    <th scope="col">App</th>
                    <th scope="col">Your role</th>
                    <th scope="col">Open</th>
                    <th scope="col"></th>
                </tr>
                </thead>
                <tbody>
                @foreach ($apps as $row)
                    <tr>
                        <td>
                            <div class="suite-app-cell">
                                <span class="suite-mark">
                                    @php($glyph = SuiteApps::mark($row['key']))
                                    @if ($glyph['icon'])
                                        @include('suite.partials.icon', ['name' => $glyph['icon'], 'size' => 16])
                                    @else
                                        {{ $glyph['initials'] }}
                                    @endif
                                </span>
                                <span>
                                    @if ($row['open'])
                                        <a class="cell-main" href="{{ route('suite.app', ['app' => $row['key']]) }}">{{ $row['name'] }}</a>
                                    @else
                                        <div class="cell-main">{{ $row['name'] }}</div>
                                    @endif
                                    <div class="cell-sub">{{ $row['blurb'] }}</div>
                                </span>
                            </div>
                        </td>
                        <td><span class="badge tiny is-gray">{{ ucfirst((string) $row['role']) }}</span></td>
                        <td>
                            @if (! $row['in_plan'])
                                <span class="badge is-amber">Not in this plan</span>
                            @elseif ($row['enabled'])
                                <span class="badge is-green">Open</span>
                            @else
                                <span class="badge is-gray">Closed</span>
                            @endif
                        </td>
                        <td>
                            <div class="cell-actions">
                                @if ($canAdminister)
                                    <form method="POST" action="{{ route('suite.app.toggle', ['app' => $row['key']]) }}" class="inline-form">
                                        @csrf
                                        <input type="hidden" name="open" value="{{ $row['enabled'] ? '0' : '1' }}">
                                        <button class="btn btn-sm {{ $row['enabled'] ? 'btn-danger' : 'btn-primary' }}" type="submit">
                                            {{ $row['enabled'] ? 'Close' : 'Open' }}
                                        </button>
                                    </form>
                                @endif
                                @if ($row['open'] && $row['can_manage'])
                                    <a class="btn btn-ghost btn-sm" href="{{ route('suite.settings', ['app' => $row['key']]) }}">Settings</a>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endsection
