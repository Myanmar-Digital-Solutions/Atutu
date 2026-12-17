@extends('suite.layouts.app')

@section('title', 'Open a workspace')

@section('lede', 'A workspace is one company inside the suite: its own books, its own seats, its own ledger.')

@section('content')
    <form method="POST" action="{{ route('suite.store') }}" class="panel">
        @csrf
        <div class="panel-head">
            <h2 class="panel-title">The business</h2>
        </div>
        <div class="panel-body form-grid">
            <div class="field">
                <label class="field-label" for="name">Business name</label>
                <input class="input" id="name" name="name" value="{{ old('name') }}" required maxlength="160">
                <span class="field-help">Shown to everybody you invite.</span>
            </div>
            <div class="field">
                <label class="field-label" for="category">What it does</label>
                <select class="select" id="category" name="category">
                    @foreach ($categories as $option)
                        <option value="{{ $option }}" @selected(old('category') === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <span class="field-help">Only chooses which apps are switched on for the first morning.</span>
            </div>
            <div class="field">
                <label class="field-label" for="currency">Money kept in</label>
                <select class="select" id="currency" name="currency">
                    @foreach ($currencies as $code => $label)
                        <option value="{{ $code }}" @selected(old('currency') === $code)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label class="field-label" for="fiscal_month_start">Financial year starts in</label>
                <select class="select" id="fiscal_month_start" name="fiscal_month_start">
                    @foreach (range(1, 12) as $month)
                        <option value="{{ $month }}" @selected((int) old('fiscal_month_start', 4) === $month)>
                            {{ \Illuminate\Support\Carbon::create(null, $month)->format('F') }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label class="field-label" for="phone">Phone</label>
                <input class="input" id="phone" name="phone" value="{{ old('phone') }}" maxlength="40">
            </div>
            <div class="field">
                <label class="field-label" for="email">Email</label>
                <input class="input" id="email" type="email" name="email" value="{{ old('email') }}" maxlength="160">
            </div>
            <div class="field field-wide">
                <label class="field-label" for="address">Address</label>
                <input class="input" id="address" name="address" value="{{ old('address') }}" maxlength="300">
            </div>
            <div class="field field-wide">
                <label class="field-label" for="description">What it sells</label>
                <textarea class="input" id="description" name="description" rows="3" maxlength="1000">{{ old('description') }}</textarea>
            </div>
        </div>

        <div class="panel-head">
            <h2 class="panel-title">Apps opened for you</h2>
            <span class="panel-sub">Unpick any of them; an admin can switch more on later.</span>
        </div>
        <div class="panel-body check-grid">
            @foreach ($starters as $key => $app)
                <label class="check">
                    <input type="checkbox" name="apps[]" value="{{ $key }}"
                           @checked(in_array($key, old('apps', ['accounting', 'crm']), true))>
                    <span>{{ $app['name'] }}</span>
                </label>
            @endforeach
        </div>

        <div class="panel-foot form-actions">
            <a class="btn btn-ghost" href="{{ route('suite.home') }}">Cancel</a>
            <button class="btn btn-primary" type="submit">Open the workspace</button>
        </div>
    </form>
@endsection
