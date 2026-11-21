@extends('admin.layouts.app')

@section('title', 'HireMe professions')
@section('heading', 'HireMe')
@section('subheading', 'Profession picker shared by the admin panel and the Atutu mobile app')

@section('content')
    @include('admin.hireme.partials.tabs')

    @if ($errors->any())
        <div class="panel">
            <div class="panel-body">
                <div class="error-box">{{ $errors->first() }}</div>
            </div>
        </div>
    @endif

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Visible professions</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">of {{ number_format($stats['total']) }} total</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Hidden</span>
            <span class="stat-value">{{ number_format($stats['hidden']) }}</span>
            <span class="stat-hint">Kept for existing profiles</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Licence required</span>
            <span class="stat-value">{{ number_format($stats['licensed']) }}</span>
            <span class="stat-hint">Professionals must enter a licence</span>
        </div>
        <div class="stat">
            <span class="stat-label">Professional profiles</span>
            <span class="stat-value">{{ number_format($stats['profiles']) }}</span>
            <span class="stat-hint">Across all professions</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Requests</span>
            <span class="stat-value">{{ number_format($stats['requests']) }}</span>
            <span class="stat-hint">Lifetime HireMe! requests</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Professions</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.index') }}">HireMe overview</a>
                <a class="btn btn-sm btn-primary" href="{{ route('admin.hireme.professions.create') }}">New profession</a>
            </div>
        </div>

        <form class="filters" method="GET" action="{{ route('admin.hireme.professions.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Code, English or Burmese name, group">
            <select class="select" name="status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                <option value="active" @selected($status === 'active')>Visible</option>
                <option value="hidden" @selected($status === 'hidden')>Hidden</option>
            </select>
            <button class="btn" type="submit">Filter</button>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Profession</th>
                        <th>Group</th>
                        <th>Icon</th>
                        <th>Licence</th>
                        <th class="num">Commission</th>
                        <th class="num">Profiles</th>
                        <th class="num">Requests</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($professions as $profession)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $profession->name_en }}</div>
                                <div class="cell-sub">{{ $profession->name_mm ?: 'No Burmese name' }}</div>
                                <div class="cell-sub mono">{{ $profession->code }}</div>
                            </td>
                            <td>
                                <span class="badge is-gray">
                                    {{ \App\Modules\HireMe\Models\HireProfession::GROUPS[$profession->group] ?? 'Ungrouped' }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ \App\Modules\HireMe\Models\HireProfession::ICONS[$profession->icon] ?? '—' }}</td>
                            <td>
                                <span class="badge {{ $profession->requires_license ? 'is-amber' : 'is-gray' }}">
                                    {{ $profession->requires_license ? 'Required' : 'Optional' }}
                                </span>
                            </td>
                            <td class="num">
                                @if ($profession->commission_bps === null)
                                    <span class="cell-sub">Global</span>
                                @else
                                    <strong>{{ rtrim(rtrim(number_format($profession->commission_bps / 100, 2), '0'), '.') }}%</strong>
                                @endif
                            </td>
                            <td class="num">{{ number_format($profession->profiles_count) }}</td>
                            <td class="num">{{ number_format($profession->service_requests_count) }}</td>
                            <td>
                                <span class="badge {{ $profession->is_active ? 'is-green' : 'is-gray' }}">
                                    {{ $profession->is_active ? 'Visible' : 'Hidden' }}
                                </span>
                            </td>
                            <td>
                                <div style="display:flex;flex-wrap:wrap;gap:6px;min-width:220px;">
                                    <a class="btn btn-sm" href="{{ route('admin.hireme.professions.edit', $profession) }}">Edit</a>
                                    <form method="POST" action="{{ route('admin.hireme.professions.toggle', $profession) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">
                                            {{ $profession->is_active ? 'Hide' : 'Show' }}
                                        </button>
                                    </form>
                                    @if ($profession->profiles_count === 0 && $profession->service_requests_count === 0)
                                        <form method="POST" action="{{ route('admin.hireme.professions.destroy', $profession) }}" onsubmit="return confirm('Delete this profession?')">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-muted" type="submit">Delete</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No professions match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $professions])
        </div>
    </section>
@endsection
