@extends('admin.layouts.app')

@section('title', 'Public services')
@section('heading', 'Public services')
@section('subheading', 'Government services, required documents and office directory')

@section('content')
    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Services</span>
            <span class="stat-value">{{ number_format($stats['services']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible to members</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Highlighted on the home screen</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Offices</span>
            <span class="stat-value">{{ number_format($stats['offices']) }}</span>
            <span class="stat-hint">Across {{ number_format($cities->count()) }} {{ \Illuminate\Support\Str::plural('city', $cities->count()) }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Free services</span>
            <span class="stat-value">{{ number_format($stats['free']) }}</span>
            <span class="stat-hint">No fee listed</span>
        </div>
    </div>

    <section class="panel" id="service-form">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">{{ $editingService ? 'Edit service' : 'Add a service' }}</h2>
                @if ($editingService)
                    <span class="badge {{ $editingService->is_active ? 'is-green' : 'is-gray' }}">{{ $editingService->is_active ? 'Active' : 'Hidden' }}</span>
                @endif
            </div>
            @if ($editingService)
                <a class="btn btn-sm btn-muted" href="{{ route('admin.public-services.index', request()->only('q', 'category', 'state', 'city')) }}#service-form">New service</a>
            @else
                <span class="badge is-gray">Slug auto-generated</span>
            @endif
        </div>
        <form method="POST" action="{{ $editingService ? route('admin.public-services.services.update', $editingService) : route('admin.public-services.services.store') }}">
            @csrf
            @if ($editingService)
                @method('PATCH')
            @endif
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Name</label>
                        <input class="input" name="name" value="{{ old('name', $editingService?->name) }}" maxlength="160" required>
                    </div>
                    <div class="field">
                        <label>Name (Myanmar)</label>
                        <input class="input" name="name_myanmar" value="{{ old('name_myanmar', $editingService?->name_myanmar) }}" maxlength="255">
                    </div>
                    <div class="field">
                        <label>Slug</label>
                        <input class="input" name="slug" value="{{ old('slug', $editingService?->slug) }}" maxlength="100" placeholder="auto">
                    </div>
                    <div class="field">
                        <label>Category</label>
                        <select class="select" name="category" required>
                            @foreach (\App\Modules\PublicServices\Models\PublicService::CATEGORIES as $key => $label)
                                <option value="{{ $key }}" @selected(old('category', $editingService?->category ?? 'other') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Summary</label>
                        <textarea class="input" name="summary" rows="2" maxlength="1000" required>{{ old('summary', $editingService?->summary) }}</textarea>
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Description</label>
                        <textarea class="input" name="description" rows="4" maxlength="5000">{{ old('description', $editingService?->description) }}</textarea>
                    </div>
                    <div class="field">
                        <label>Fee ({{ \App\Modules\Wallet\Support\Money::priceLabel() }})</label>
                        <input class="input" type="number" name="fee" min="0" max="100000000" value="{{ old('fee', $editingService?->fee) }}" placeholder="0">
                    </div>
                    <div class="field">
                        <label>Fee note</label>
                        <input class="input" name="fee_note" value="{{ old('fee_note', $editingService?->fee_note) }}" maxlength="120" placeholder="Free of charge">
                    </div>
                    <div class="field">
                        <label>Processing time</label>
                        <input class="input" name="processing_time" value="{{ old('processing_time', $editingService?->processing_time) }}" maxlength="120" placeholder="3–5 working days">
                    </div>
                    <div class="field">
                        <label>Office</label>
                        <select class="select" name="office_id">
                            <option value="">No office assigned</option>
                            @foreach ($offices as $office)
                                <option value="{{ $office->id }}" @selected((string) old('office_id', $editingService?->office_id) === (string) $office->id)>{{ $office->name }} — {{ $office->city }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Phone</label>
                        <input class="input" name="phone" value="{{ old('phone', $editingService?->phone) }}" maxlength="60">
                    </div>
                    <div class="field">
                        <label>Website</label>
                        <input class="input" name="website" value="{{ old('website', $editingService?->website) }}" maxlength="255" placeholder="https://…">
                    </div>
                    <div class="field">
                        <label>Featured</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_featured" value="0">
                            <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $editingService?->is_featured ?? false))>
                            Highlight on the Public services home
                        </label>
                    </div>
                    <div class="field">
                        <label>Visibility</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editingService?->is_active ?? true))>
                            Active
                        </label>
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Required documents</label>
                        <textarea class="input" name="required_documents" rows="4" maxlength="5000" placeholder="One document per line">{{ old('required_documents', implode("\n", $editingService?->required_documents ?? [])) }}</textarea>
                        <p class="cell-sub">One document per line. Shown as a checklist in the member app.</p>
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Steps</label>
                        <textarea class="input" name="steps" rows="4" maxlength="10000" placeholder="Step title | Extra detail">{{ old('steps', collect($editingService?->steps ?? [])->map(fn ($step) => trim(($step['title'] ?? '').' | '.($step['detail'] ?? ''), ' |'))->implode("\n")) }}</textarea>
                        <p class="cell-sub">One step per line, formatted as <span class="mono">Title | Detail</span>. The detail part is optional.</p>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">{{ $editingService ? 'Save service' : 'Create service' }}</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Services</h2>
                <span class="badge is-gray">{{ number_format($services->total()) }}</span>
            </div>
            <div class="row-actions">
                <a class="btn btn-sm btn-muted" href="{{ route('admin.public-services.export') }}">Export CSV</a>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.public-services.index') }}" style="padding:0 18px 14px;">
            <input class="input" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Name, summary or document">
            <select class="select" name="category" onchange="this.form.submit()">
                <option value="">All categories</option>
                @foreach ($categories as $category)
                    <option value="{{ $category['key'] }}" @selected($filters['category'] === $category['key'])>{{ $category['label'] }} ({{ $category['count'] }})</option>
                @endforeach
            </select>
            <select class="select" name="state" onchange="this.form.submit()">
                <option value="all" @selected($filters['state'] === 'all')>Any visibility</option>
                <option value="active" @selected($filters['state'] === 'active')>Active</option>
                <option value="hidden" @selected($filters['state'] === 'hidden')>Hidden</option>
            </select>
            <select class="select" name="city" onchange="this.form.submit()">
                <option value="">All cities</option>
                @foreach ($cities as $city)
                    <option value="{{ $city }}" @selected($filters['city'] === $city)>{{ $city }}</option>
                @endforeach
            </select>
            <button class="btn" type="submit">Filter</button>
            @if ($filters['q'] !== '' || $filters['category'] !== '' || $filters['state'] !== 'all' || $filters['city'] !== '')
                <a class="btn btn-muted" href="{{ route('admin.public-services.index') }}">Reset</a>
            @endif
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Service</th>
                        <th>Category</th>
                        <th>Office</th>
                        <th class="num">Fee</th>
                        <th>Processing</th>
                        <th>Visibility</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($services as $service)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $service->name }}</div>
                                <div class="cell-sub mono">{{ $service->slug }}</div>
                            </td>
                            <td class="cell-sub">{{ $service->categoryLabel() }}</td>
                            <td>
                                @if ($service->office)
                                    <div class="cell-main">{{ $service->office->name }}</div>
                                    <div class="cell-sub">{{ $service->office->city }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td class="num">{{ $service->fee ? number_format($service->fee).' K' : ($service->fee_note ?: 'Free') }}</td>
                            <td class="cell-sub">{{ $service->processing_time ?: '—' }}</td>
                            <td>
                                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                    <form method="POST" action="{{ route('admin.public-services.services.toggle', $service) }}">
                                        @csrf
                                        <button class="badge badge-button {{ $service->is_active ? 'is-green' : 'is-gray' }}" type="submit" title="{{ $service->is_active ? 'Hide from members' : 'Publish to members' }}">
                                            {{ $service->is_active ? 'Active' : 'Hidden' }}
                                        </button>
                                    </form>
                                    @if ($service->is_featured)
                                        <span class="badge is-violet">Featured</span>
                                    @endif
                                </div>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.public-services.index', array_merge(request()->only('q', 'category', 'state', 'city'), ['edit_service' => $service->id])) }}#service-form">Edit</a>
                                    <form method="POST" action="{{ route('admin.public-services.services.destroy', $service) }}" onsubmit="return confirm('Delete this service?');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No services match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $services])
        </div>
    </section>

    <section class="panel" id="office-form">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">{{ $editingOffice ? 'Edit office' : 'Add an office' }}</h2>
                @if ($editingOffice)
                    <span class="badge is-gray">{{ $editingOffice->city }}</span>
                @endif
            </div>
            @if ($editingOffice)
                <a class="btn btn-sm btn-muted" href="{{ route('admin.public-services.index') }}#office-form">New office</a>
            @endif
        </div>
        <form method="POST" action="{{ $editingOffice ? route('admin.public-services.offices.update', $editingOffice) : route('admin.public-services.offices.store') }}">
            @csrf
            @if ($editingOffice)
                @method('PATCH')
            @endif
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Name</label>
                        <input class="input" name="name" value="{{ old('name', $editingOffice?->name) }}" maxlength="160" required>
                    </div>
                    <div class="field">
                        <label>Name (Myanmar)</label>
                        <input class="input" name="name_myanmar" value="{{ old('name_myanmar', $editingOffice?->name_myanmar) }}" maxlength="255">
                    </div>
                    <div class="field">
                        <label>Slug</label>
                        <input class="input" name="slug" value="{{ old('slug', $editingOffice?->slug) }}" maxlength="80" placeholder="auto">
                    </div>
                    <div class="field">
                        <label>City</label>
                        <input class="input" name="city" value="{{ old('city', $editingOffice?->city ?? 'Yangon') }}" maxlength="60" required>
                    </div>
                    <div class="field">
                        <label>Township</label>
                        <input class="input" name="township" value="{{ old('township', $editingOffice?->township) }}" maxlength="80">
                    </div>
                    <div class="field">
                        <label>Phone</label>
                        <input class="input" name="phone" value="{{ old('phone', $editingOffice?->phone) }}" maxlength="60">
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Address</label>
                        <input class="input" name="address" value="{{ old('address', $editingOffice?->address) }}" maxlength="255" required>
                    </div>
                    <div class="field">
                        <label>Opening hours</label>
                        <input class="input" name="opening_hours" value="{{ old('opening_hours', $editingOffice?->opening_hours) }}" maxlength="120" placeholder="Mon–Fri, 9:00–16:30">
                    </div>
                    <div class="field">
                        <label>Latitude</label>
                        <input class="input" name="latitude" value="{{ old('latitude', $editingOffice?->latitude) }}" placeholder="16.8409">
                    </div>
                    <div class="field">
                        <label>Longitude</label>
                        <input class="input" name="longitude" value="{{ old('longitude', $editingOffice?->longitude) }}" placeholder="96.1735">
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">{{ $editingOffice ? 'Save office' : 'Create office' }}</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Offices</h2>
                <span class="badge is-gray">{{ number_format($offices->count()) }}</span>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Office</th>
                        <th>City</th>
                        <th>Address</th>
                        <th>Hours</th>
                        <th>Coordinates</th>
                        <th class="num">Services</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($offices as $office)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $office->name }}</div>
                                <div class="cell-sub mono">{{ $office->slug }}</div>
                            </td>
                            <td class="cell-sub">{{ $office->township ? $office->township.', ' : '' }}{{ $office->city }}</td>
                            <td class="cell-sub">{{ $office->address }}</td>
                            <td class="cell-sub">{{ $office->opening_hours ?: '—' }}</td>
                            <td class="cell-sub mono">
                                @if ($office->latitude !== null && $office->longitude !== null)
                                    {{ $office->latitude }}, {{ $office->longitude }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="num">{{ number_format($office->services_count) }}</td>
                            <td>
                                <div class="row-actions">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.public-services.index', ['edit_office' => $office->id]) }}#office-form">Edit</a>
                                    @if ($office->services_count > 0)
                                        <button class="btn btn-sm btn-muted" type="button" disabled title="Reassign or delete this office's services first.">Delete</button>
                                    @else
                                        <form method="POST" action="{{ route('admin.public-services.offices.destroy', $office) }}" onsubmit="return confirm('Delete this office?');">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No offices yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
