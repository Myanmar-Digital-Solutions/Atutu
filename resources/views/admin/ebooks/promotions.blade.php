@extends('admin.layouts.app')

@section('title', 'Friday shelf')
@section('heading', 'Friday shelf &amp; offers')
@section('subheading', 'Which titles are free on which weekday, and which are on a dated discount')

@section('content')
    @if (session('error'))
        <div class="flash is-error" role="alert">{{ session('error') }}</div>
    @endif

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Offers live right now</span>
            <span class="stat-value">{{ number_format($live) }}</span>
            <span class="stat-hint">{{ $settings['enabled'] ? ucfirst(\App\Modules\EBooks\Models\EBookPromotion::freeDayLabel()) .'s are free to claim' : 'Free-day switch is off in config' }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Free-day weekday</span>
            <span class="stat-value">{{ ucfirst(\App\Modules\EBooks\Models\EBookPromotion::freeDayLabel()) }}</span>
            <span class="stat-hint">ATUTU_EBOOKS_FREE_DAY_WEEKDAY={{ $settings['weekday'] }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Titles offered with</span>
            <span class="stat-value">{{ number_format($promotions->total()) }}</span>
            <span class="stat-hint">Offer rows in the schedule</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">New offer</h2>
            <span class="badge is-gray">An overlay — the listing price is never rewritten</span>
        </div>
        <form method="POST" action="{{ route('admin.ebooks.promotions.store') }}">
            @csrf
            <div class="panel-body">
                @include('admin.ebooks.partials.promotion-fields', ['promotion' => null, 'books' => $books, 'settings' => $settings])
            </div>
            <div class="panel-foot">
                <button class="btn btn-primary" type="submit">Save offer</button>
                <a class="btn btn-muted" href="{{ route('admin.ebooks.index') }}">Back to the desk</a>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.ebooks.promotions') }}">
                <select class="select" name="kind" onchange="this.form.submit()">
                    <option value="all" @selected($kind === 'all')>Every offer</option>
                    <option value="free_day" @selected($kind === 'free_day')>Free-day shelf</option>
                    <option value="price" @selected($kind === 'price')>Dated discounts</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($kind !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.ebooks.promotions') }}">Reset</a>
                @endif
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Title</th>
                        <th>Offer</th>
                        <th>Shape</th>
                        <th class="num">Offer price</th>
                        <th>Window</th>
                        <th>State</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($promotions as $promotion)
                        @php($labels = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'])
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.shop.products.show', $promotion->product_id) }}">{{ $promotion->product?->name ?: 'Title #'.$promotion->product_id }}</a>
                                </div>
                                <div class="cell-sub">{{ $promotion->product?->author_name ?: '—' }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $promotion->title ?: ($promotion->kind === 'free_day' ? 'Free day' : 'Discount') }}</div>
                                <div class="cell-sub">{{ $promotion->title_my ?: '' }}</div>
                            </td>
                            <td>
                                @if ($promotion->kind === \App\Modules\EBooks\Models\EBookPromotion::KIND_FREE_DAY)
                                    <span class="badge is-violet">{{ $promotion->weekday === null ? 'Every day' : $labels[(int) $promotion->weekday] }}</span>
                                @else
                                    <span class="badge is-blue">Price offer</span>
                                @endif
                            </td>
                            <td class="num">
                                @if ($promotion->kind === \App\Modules\EBooks\Models\EBookPromotion::KIND_PRICE)
                                    {{ number_format((int) $promotion->price) }} {{ $settings['currency'] }}
                                    <div class="cell-sub">listed {{ number_format((int) ($promotion->product?->price ?? 0)) }}</div>
                                @else
                                    0
                                    <div class="cell-sub">claim, not buy</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $promotion->starts_at?->format('Y-m-d') ?: '—' }} → {{ $promotion->ends_at?->format('Y-m-d H:i') ?: '—' }}
                            </td>
                            <td>
                                @if ($promotion->is_active)
                                    <span class="badge is-green">{{ $promotion->isOn() ? 'Live today' : 'Switched on' }}</span>
                                @else
                                    <span class="badge is-gray">Off</span>
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    <details class="cell-details">
                                        <summary>Edit</summary>
                                        <form method="POST" action="{{ route('admin.ebooks.promotions.update', $promotion) }}" class="stack-form">
                                            @csrf
                                            @method('PUT')
                                            @include('admin.ebooks.partials.promotion-fields', ['promotion' => $promotion, 'books' => $books, 'settings' => $settings])
                                            <div class="panel-foot">
                                                <button class="btn btn-sm btn-primary" type="submit">Save offer</button>
                                            </div>
                                        </form>
                                    </details>
                                    <form method="POST" action="{{ route('admin.ebooks.promotions.toggle', $promotion) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $promotion->is_active ? 'Switch off' : 'Switch on' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.ebooks.promotions.destroy', $promotion) }}" onsubmit="return confirm('Remove this offer? The title goes back to its listed price.')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Remove</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">Nothing is scheduled. Add a free day or a dated discount above.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $promotions])
    </section>
@endsection
