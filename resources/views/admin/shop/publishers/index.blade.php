@extends('admin.layouts.app')

@section('title', 'Publishers')
@section('heading', 'Shop')
@section('subheading', 'Publisher directory for eBook royalty credits')

@section('content')
    @include('admin.shop.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Publishers</span>
            <span class="stat-value">{{ number_format($totals['all']) }}</span>
            <span class="stat-hint">In the directory</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($totals['active']) }}</span>
            <span class="stat-hint">Selectable by sellers</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Suspended</span>
            <span class="stat-value">{{ number_format($totals['suspended']) }}</span>
            <span class="stat-hint">Hidden from sellers</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Linked eBooks</span>
            <span class="stat-value">{{ number_format($totals['ebooks']) }}</span>
            <span class="stat-hint">With a publisher set</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.shop.publishers.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search name or slug">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Shop\Models\Publisher::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
            </form>
            <a class="btn btn-primary btn-sm" href="{{ route('admin.shop.publishers.create') }}">New publisher</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Publisher</th>
                        <th>Owner</th>
                        <th>eBooks</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($publishers as $publisher)
                        <tr>
                            <td>
                                <strong>{{ $publisher->name }}</strong>
                                <div class="muted small">{{ $publisher->slug }}</div>
                            </td>
                            <td>
                                @if ($publisher->owner)
                                    {{ $publisher->owner->name }}
                                    <div class="muted small">{{ $publisher->owner->phone }}</div>
                                @else
                                    <span class="muted small">No owner linked</span>
                                @endif
                            </td>
                            <td>{{ number_format((int) $publisher->products_count) }}</td>
                            <td>
                                <span class="badge tiny {{ $publisher->isActive() ? 'is-green' : 'is-red' }}">
                                    {{ ucfirst($publisher->status) }}
                                </span>
                            </td>
                            <td class="row-actions">
                                <a class="btn btn-sm" href="{{ route('admin.shop.publishers.edit', $publisher) }}">Edit</a>
                                <form method="POST" action="{{ route('admin.shop.publishers.toggle', $publisher) }}">
                                    @csrf
                                    <button class="btn btn-sm btn-muted" type="submit">
                                        {{ $publisher->isActive() ? 'Suspend' : 'Activate' }}
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="muted">No publishers yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($publishers->count())
            <div class="panel-body">
                @include('admin.partials.pagination', ['paginator' => $publishers])
            </div>
        @endif
    </section>
@endsection
