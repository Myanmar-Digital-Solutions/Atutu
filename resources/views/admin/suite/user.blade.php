@extends('admin.layouts.app')

@section('title', 'Business Suite · '.$person->name)
@section('heading', 'Business Suite · '.($person->name ?: 'Account #'.$person->id))
@section('subheading', ($person->username ? '@'.$person->username.' · ' : '').'The seats this person holds across every workspace')

@section('content')
    @php
        $roleBadges = [
            'owner' => 'is-violet',
            'admin' => 'is-blue',
            'manager' => 'is-green',
            'agent' => 'is-amber',
            'viewer' => 'is-gray',
        ];
        $statusBadges = [
            'active' => 'is-green',
            'invited' => 'is-blue',
            'suspended' => 'is-amber',
        ];
        $owned = $seats->where('role', 'owner')->count();
    @endphp

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Seats</span>
            <span class="stat-value">{{ number_format($seats->count()) }}</span>
            <span class="stat-hint">{{ number_format($seats->where('status', 'active')->count()) }} of them active</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Workspaces owned</span>
            <span class="stat-value">{{ number_format($owned) }}</span>
            <span class="stat-hint">Ownership moves by the owner's own hand, never from this page</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Can be seated in</span>
            <span class="stat-value">{{ number_format($waiting) }}</span>
            <span class="stat-hint">{{ $waiting > count($candidates) ? 'The picker shows the first '.count($candidates).' by name' : 'Workspaces they hold no seat in yet' }}</span>
        </div>
    </div>

    @if ($seats->isEmpty())
        <section class="panel">
            <div class="panel-body">
                <p class="cell-sub" style="margin: 0;">
                    This person holds no seat in any workspace. Seat them below — the cap of the workspace they land in is
                    enforced here exactly as it is for a merchant inviting a teammate.
                </p>
            </div>
        </section>
    @endif

    @foreach ($seats as $seat)
        @php
            $workspace = $seat->workspace;
            $counts = $seatsByWorkspace[(int) $seat->workspace_id] ?? null;
        @endphp
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">
                    @if ($workspace)
                        <a href="{{ route('admin.suite.show', $workspace) }}">{{ $workspace->name }}</a>
                    @else
                        Workspace #{{ $seat->workspace_id }}
                    @endif
                </h2>
                <span class="cell-sub">
                    {{ $workspace?->slug ?? 'no address' }}
                    · {{ $counts ? number_format($counts['used']).' of '.number_format($counts['allowed']).' seats' : 'seats unknown' }}
                    · {{ $counts['plan'] ?? 'Free seats' }}
                    · <span class="badge {{ $roleBadges[$seat->role] ?? 'is-gray' }}">{{ ucfirst($seat->role) }}</span>
                    <span class="badge {{ $statusBadges[$seat->status] ?? 'is-gray' }}">{{ ucfirst($seat->status) }}</span>
                </span>
            </div>

            @if ($workspace?->isSuspended())
                <div class="panel-body">
                    <div class="notice-box" style="border-color:#fde68a; background:#fffbeb; color:#92400e; margin: 0;">
                        This workspace is suspended, so the seat cannot open the suite. It is switched back from the
                        workspace page.
                    </div>
                </div>
            @endif

            <form method="POST" action="{{ route('admin.suite.members.apps', $seat) }}">
                @csrf
                @method('PATCH')
                <input type="hidden" name="from" value="user">
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>App</th>
                                <th>Role they act with</th>
                                <th>Override</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach (\App\Modules\Suite\Support\SuiteApps::ORDER as $slug)
                                @php
                                    $current = (string) ($seat->app_roles[$slug] ?? '');
                                    $effective = $current !== '' ? $current : $seat->role;
                                @endphp
                                <tr>
                                    <td><strong>{{ \App\Modules\Suite\Support\SuiteApps::name($slug) }}</strong></td>
                                    <td>
                                        <span class="badge {{ $roleBadges[$effective] ?? 'is-gray' }}">{{ ucfirst($effective) }}</span>
                                        @if ($current === '')
                                            <span class="cell-sub">from the seat</span>
                                        @else
                                            <span class="cell-sub">set for this app</span>
                                        @endif
                                    </td>
                                    <td>
                                        <select class="select" name="app_roles[{{ $slug }}]"
                                                aria-label="{{ \App\Modules\Suite\Support\SuiteApps::name($slug) }} role for {{ $person->name ?: 'account '.$person->id }}">
                                            <option value="">Same as the seat</option>
                                            @foreach ($roles as $roleOption)
                                                <option value="{{ $roleOption }}" @selected($current === $roleOption)>{{ ucfirst($roleOption) }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="panel-foot form-actions">
                    <button class="btn btn-primary" type="submit">Save the overrides</button>
                    <a class="btn btn-muted" href="{{ route('admin.suite.show', $workspace) }}">
                        Switches, plan and licence
                    </a>
                </div>
            </form>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">The seat itself</h2>
                <span class="cell-sub">{{ $workspace?->name ?? 'Workspace #'.$seat->workspace_id }} · joined {{ $seat->joined_at?->toDateString() ?? 'not joined yet' }}{{ $seat->job_title ? ' · '.$seat->job_title : '' }}</span>
            </div>
            <div class="panel-body">
                @if ($seat->isOwner())
                    <p class="cell-sub" style="margin: 0;">
                        This is the owner seat. It keeps the owner role until ownership is handed over inside the suite by the
                        owner, and it cannot be taken away from the console — the workspace would be left with nobody to answer
                        for its ledger.
                    </p>
                @else
                    <div class="form-grid" style="padding: 0;">
                        <form method="POST" action="{{ route('admin.suite.members.update', $seat) }}" class="field">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="from" value="user">
                            <label class="field-label" for="role-{{ $seat->id }}">Workspace role</label>
                            <select class="select" id="role-{{ $seat->id }}" name="role">
                                @foreach ($roles as $roleOption)
                                    <option value="{{ $roleOption }}" @selected($seat->role === $roleOption)>{{ ucfirst($roleOption) }}</option>
                                @endforeach
                            </select>
                            <span class="field-help">Raises or narrows every app at once; an override still wins inside its app.</span>
                            <div class="form-actions" style="padding: 0;">
                                <button class="btn btn-primary" type="submit">Set the role</button>
                            </div>
                        </form>
                        <form method="POST" action="{{ route('admin.suite.members.destroy', $seat) }}" class="field"
                              onsubmit='return confirm("Take this seat away? Their records in the workspace stay, and they can be seated again.");'>
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="from" value="user">
                            <span class="field-label">Remove the seat</span>
                            <span class="field-help">
                                They stop appearing in the workspace team. Anything already posted under their name is kept
                                with the name it was posted with.
                            </span>
                            <div class="form-actions" style="padding: 0;">
                                <button class="btn btn-danger" type="submit">Unseat here</button>
                            </div>
                        </form>
                    </div>
                @endif
            </div>
        </section>
    @endforeach

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Seat them somewhere</h2>
            <span class="cell-sub">Workspaces they hold no seat in, by name</span>
        </div>
        <form method="GET" action="{{ route('admin.suite.user', $person) }}" class="filters panel-body">
            <input class="input" type="search" name="find" value="{{ $find }}" placeholder="Search a workspace name" maxlength="80">
            <button class="btn btn-primary" type="submit">Look</button>
            <a class="btn" href="{{ route('admin.suite.user', $person) }}">Reset</a>
        </form>
        <form method="POST" action="{{ route('admin.suite.seats.store') }}" class="form-grid">
            @csrf
            <input type="hidden" name="user_id" value="{{ $person->id }}">
            <input type="hidden" name="from" value="user">
            <div class="field">
                <label class="field-label" for="seat-workspace">Workspace</label>
                <select class="select" id="seat-workspace" name="workspace_id" @disabled($candidates->isEmpty()) required>
                    @foreach ($candidates as $option)
                        <option value="{{ $option->id }}" @selected((int) old('workspace_id', 0) === (int) $option->id)>
                            {{ $option->name }}{{ $option->category ? ' · '.ucfirst($option->category) : '' }}{{ $option->isSuspended() ? ' · suspended' : '' }}
                        </option>
                    @endforeach
                </select>
                <span class="field-help">
                    @if ($find !== '')
                        Matching "{{ $find }}".
                    @endif
                    A workspace they already sit in is left out of the list.
                    @if ($waiting > count($candidates))
                        Only the first {{ count($candidates) }} are shown — search for the name to narrow it.
                    @endif
                </span>
                @error('workspace_id')<span class="field-error">{{ $message }}</span>@enderror
            </div>
            <div class="field">
                <label class="field-label" for="seat-role">As</label>
                <select class="select" id="seat-role" name="role" required>
                    @foreach ($roles as $roleOption)
                        <option value="{{ $roleOption }}" @selected(old('role', 'agent') === $roleOption)>{{ ucfirst($roleOption) }}</option>
                    @endforeach
                </select>
                <span class="field-help">A workspace whose seats are all used refuses this until a bigger plan is granted on its page.</span>
                @error('role')<span class="field-error">{{ $message }}</span>@enderror
            </div>
            <div class="field">
                <label class="field-label" for="seat-job">Job title</label>
                <input class="input" id="seat-job" name="job_title" maxlength="120" placeholder="Accountant">
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit" @disabled($candidates->isEmpty())>Seat them</button>
            </div>
        </form>
    </section>

    <div class="form-actions">
        <a class="btn" href="{{ route('admin.users.show', $person) }}">Their account</a>
        <a class="btn btn-muted" href="{{ route('admin.suite.index') }}">All workspaces</a>
    </div>
@endsection
