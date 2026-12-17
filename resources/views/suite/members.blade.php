@extends('suite.layouts.app')

@php
    use App\Modules\Suite\Models\SuiteMember;
    use App\Modules\Suite\Support\SuiteApps;

    $canManage = $member->atLeast(SuiteMember::ROLE_ADMIN);
@endphp

@section('title', 'Members')

@section('chips')
    <span class="suite-chip">{{ number_format($seats['used']) }} of {{ number_format($seats['allowed']) }} seats used</span>
    <span class="suite-chip">{{ $seats['plan'] ? $seats['plan'].' plan' : 'Free allowance' }}</span>
@endsection

@section('actions')
    @if ($canManage)
        <a class="btn btn-primary btn-sm" href="#invite">
            @include('suite.partials.icon', ['name' => 'plus', 'size' => 14]) Give a seat
        </a>
    @endif
@endsection

@section('content')
    @if ($canManage)
        <form method="POST" action="{{ route('suite.members.invite') }}" class="panel" id="invite">
            @csrf
            <div class="panel-head">
                <h2 class="panel-title">Give somebody a seat</h2>
                <span class="cell-sub">They must already hold an Atutu account.</span>
            </div>
            <div class="panel-body form-grid">
                <div class="field">
                    <label class="field-label" for="phone">Phone</label>
                    <input class="input" id="phone" name="phone" value="{{ old('phone') }}" maxlength="40">
                </div>
                <div class="field">
                    <label class="field-label" for="username">or @username</label>
                    <input class="input" id="username" name="username" value="{{ old('username') }}" maxlength="80">
                </div>
                <div class="field">
                    <label class="field-label" for="role">Role</label>
                    <select class="select" id="role" name="role" required>
                        @foreach ($roles as $option)
                            <option value="{{ $option }}" @selected(old('role') === 'viewer')>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                    <span class="field-help">A viewer reads; an agent edits; a manager edits and runs the app's settings.</span>
                </div>
                <div class="field">
                    <label class="field-label" for="job_title">Job title</label>
                    <input class="input" id="job_title" name="job_title" value="{{ old('job_title') }}" maxlength="120">
                </div>
            </div>
            <div class="panel-foot form-actions">
                <button class="btn btn-primary" type="submit" {{ $seats['remaining'] <= 0 ? 'disabled' : '' }}>
                    {{ $seats['remaining'] <= 0 ? 'No seats left on this plan' : 'Invite' }}
                </button>
            </div>
        </form>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Who is in</h2>
            <span class="panel-sub">{{ $members->count() }} seat{{ $members->count() === 1 ? '' : 's' }}</span>
        </div>
        <div class="panel-body panel-body-flush">
            <table class="table">
                <thead>
                <tr>
                    <th scope="col">Person</th>
                    <th scope="col">Role</th>
                    <th scope="col">Per-app roles</th>
                    <th scope="col"></th>
                </tr>
                </thead>
                <tbody>
                @foreach ($members as $seat)
                    <tr>
                        <td>
                            <div class="suite-app-cell">
                                <span class="suite-mark">
                                    {{ Str::upper(Str::substr($seat->user?->name ?: $seat->user?->phone ?: '?', 0, 1)) }}
                                </span>
                                <span>
                                    <div class="cell-main">
                                        {{ $seat->user?->name ?? 'An account' }}
                                        @if ($seat->user_id === auth()->id())
                                            <span class="badge tiny is-blue">You</span>
                                        @endif
                                    </div>
                                    <div class="cell-sub">
                                {{ $seat->job_title ?: 'No job title' }}
                                · joined {{ $seat->joined_at?->format('d M Y') ?? '—' }}
                                @if ($seat->status !== SuiteMember::STATUS_ACTIVE)
                                    · {{ ucfirst($seat->status) }}
                                @endif
                                    </div>
                                </span>
                            </div>
                        </td>
                        <td>
                            @if ($seat->isOwner())
                                <span class="badge is-violet">Owner</span>
                            @else
                                <span class="badge is-gray">{{ ucfirst($seat->role) }}</span>
                            @endif
                        </td>
                        <td>
                            @if (empty($seat->app_roles))
                                <span class="muted">Same everywhere</span>
                            @else
                                @foreach ($seat->app_roles as $appKey => $appRole)
                                    <span class="badge tiny is-gray">{{ SuiteApps::name($appKey) }} · {{ ucfirst($appRole) }}</span>
                                @endforeach
                            @endif
                        </td>
                        <td>
                            @if ($canManage && ! $seat->isOwner())
                                <div class="cell-actions">
                                    <form method="POST" action="{{ route('suite.members.update', $seat) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="job_title" value="{{ $seat->job_title }}">
                                        <select class="select" name="role" onchange="this.form.submit()">
                                            @foreach ($roles as $option)
                                                <option value="{{ $option }}" @selected($seat->role === $option)>{{ ucfirst($option) }}</option>
                                            @endforeach
                                        </select>
                                    </form>
                                    <form method="POST" action="{{ route('suite.members.remove', $seat) }}"
                                          onsubmit="return confirm('Take away {{ $seat->user?->name }}’s seat?')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-danger btn-sm" type="submit">Remove</button>
                                    </form>
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @if ($canManage)
        @foreach ($members->reject->isOwner() as $seat)
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">{{ $seat->user?->name ?? 'An account' }}</h2>
                    <span class="cell-sub">Role inside one app, which raises or narrows this seat there alone.</span>
                </div>
                <form method="POST" action="{{ route('suite.members.apps', $seat) }}">
                    @csrf
                    @method('PATCH')
                    <div class="panel-body">
                        <table class="table">
                            <tbody>
                            @foreach (SuiteApps::slugs() as $appKey)
                                <tr>
                                    <td class="cell-main">{{ SuiteApps::name($appKey) }}</td>
                                    <td>
                                        <select class="select" name="app_roles[{{ $appKey }}]">
                                            <option value="">Inherits {{ ucfirst($seat->role) }}</option>
                                            @foreach ($roles as $option)
                                                <option value="{{ $option }}"
                                                    @selected(($seat->app_roles[$appKey] ?? null) === $option)>{{ ucfirst($option) }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="panel-foot form-actions">
                        <button class="btn btn-primary btn-sm" type="submit">Save app roles</button>
                    </div>
                </form>
            </section>
        @endforeach
    @endif
@endsection
