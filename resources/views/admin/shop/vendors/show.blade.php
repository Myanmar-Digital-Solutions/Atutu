@extends('admin.layouts.app')

@section('title', $vendor->name)
@section('heading', 'Shop')
@section('subheading', $vendor->name.' · Vendor profile, commission and sales')

@section('content')
    @include('admin.shop.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Orders</span>
            <span class="stat-value">{{ number_format($stats['orders']) }}</span>
            <span class="stat-hint">Orders containing this shop's items</span>
        </div>
        <div class="stat">
            <span class="stat-label">Items sold</span>
            <span class="stat-value">{{ number_format($stats['sold']) }}</span>
            <span class="stat-hint">Units across all orders</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Gross sales</span>
            <span class="stat-value">{{ number_format($stats['gross']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.shop.currency', 'MMK')) }} item value</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Commission earned</span>
            <span class="stat-value">{{ number_format($stats['commission']) }}</span>
            <span class="stat-hint">{{ $vendor->effectiveCommissionRate() }}% platform share{{ $vendor->hasCommissionOverride() ? ' (custom)' : '' }}</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Shop profile</h2>
                <span style="display: flex; gap: 6px;">
                    @if ($vendor->is_verified)
                        <span class="badge is-violet">Verified</span>
                    @endif
                    <span class="badge {{ $vendor->status === \App\Modules\Shop\Models\Vendor::STATUS_ACTIVE ? 'is-green' : 'is-amber' }}">
                        {{ ucfirst($vendor->status) }}
                    </span>
                </span>
            </div>
            <div class="panel-body">
                <div class="detail-grid" style="padding: 0;">
                    <div>
                        <div class="detail-label">Owner</div>
                        <div class="detail-value">
                            @if ($vendor->user)
                                <a href="{{ route('admin.users.show', $vendor->user_id) }}">{{ $vendor->user->displayName() }}</a>
                            @else
                                Deleted member
                            @endif
                        </div>
                    </div>
                    <div>
                        <div class="detail-label">Contact phone</div>
                        <div class="detail-value mono">{{ $vendor->phone ?: $vendor->user?->phone ?: '—' }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Viber</div>
                        <div class="detail-value mono">{{ $vendor->viber ?: '—' }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Social links</div>
                        <div class="detail-value">
                            @php
                                $socials = collect([
                                    'Facebook' => $vendor->facebook,
                                    'Telegram' => $vendor->telegram,
                                    'Instagram' => $vendor->instagram,
                                    'TikTok' => $vendor->tiktok,
                                    'Website' => $vendor->website,
                                ])->filter();
                            @endphp
                            @forelse ($socials as $label => $link)
                                <div>
                                    <span class="cell-sub">{{ $label }}:</span>
                                    @if (str_starts_with($link, 'http'))
                                        <a href="{{ $link }}" target="_blank" rel="noopener noreferrer">{{ \Illuminate\Support\Str::limit($link, 42) }}</a>
                                    @else
                                        <span class="mono">{{ $link }}</span>
                                    @endif
                                </div>
                            @empty
                                —
                            @endforelse
                        </div>
                    </div>
                    <div>
                        <div class="detail-label">Shop address</div>
                        <div class="detail-value">
                            {{ collect([$vendor->address, $vendor->city])->filter()->implode(', ') ?: '—' }}
                        </div>
                    </div>
                    <div>
                        <div class="detail-label">NRC</div>
                        <div class="detail-value">
                            <span class="mono">{{ $vendor->nrc_number ?: '—' }}</span>
                            @if ($vendor->hasNrcImage())
                                <div class="cell-sub">
                                    @if ($nrcUrl)
                                        <a href="{{ $nrcUrl }}" target="_blank" rel="noopener noreferrer">View photo</a>
                                    @else
                                        Photo stored
                                    @endif
                                </div>
                            @else
                                <div class="cell-sub">No photo uploaded</div>
                            @endif
                        </div>
                    </div>
                    <div>
                        <div class="detail-label">Payout account</div>
                        <div class="detail-value">
                            @if ($vendor->payout_method)
                                {{ match ($vendor->payout_method) {
                                    'wallet' => 'Atutu Wallet',
                                    'kbzpay' => 'KBZPay',
                                    'wavepay' => 'WavePay',
                                    'bank' => 'Bank transfer',
                                    default => ucfirst($vendor->payout_method),
                                } }}
                                @if ($vendor->payout_account_number)
                                    · <span class="mono">{{ $vendor->payout_account_number }}</span>
                                @endif
                                @if ($vendor->payout_account_name)
                                    <div class="cell-sub">{{ $vendor->payout_account_name }}</div>
                                @endif
                            @else
                                Atutu wallet
                            @endif
                        </div>
                    </div>
                    <div>
                        <div class="detail-label">Wallet balance</div>
                        <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format((int) ($vendor->user?->wallet?->balance ?? 0), config('atutu.wallet.currency', 'ATT')) }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Vendor earnings</div>
                        <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($stats['earnings'], config('atutu.shop.currency', 'MMK')) }}</div>
                    </div>
                </div>

                @if ($vendor->description)
                    <p style="margin-top: 16px;">{{ $vendor->description }}</p>
                @endif

                <div class="profile-actions" style="margin-top: 18px;">
                    <a class="btn btn-primary" href="{{ route('admin.vendors.edit', $vendor) }}">Edit shop</a>
                    <form method="POST" action="{{ route('admin.vendors.status', $vendor) }}">
                        @csrf
                        <input type="hidden" name="status" value="{{ $vendor->status === \App\Modules\Shop\Models\Vendor::STATUS_ACTIVE ? \App\Modules\Shop\Models\Vendor::STATUS_SUSPENDED : \App\Modules\Shop\Models\Vendor::STATUS_ACTIVE }}">
                        <button class="btn {{ $vendor->status === \App\Modules\Shop\Models\Vendor::STATUS_ACTIVE ? 'btn-danger' : 'btn-primary' }}" type="submit">
                            {{ $vendor->status === \App\Modules\Shop\Models\Vendor::STATUS_ACTIVE ? 'Suspend shop' : 'Activate shop' }}
                        </button>
                    </form>
                    <form method="POST" action="{{ route('admin.vendors.verification', $vendor) }}">
                        @csrf
                        <button class="btn {{ $vendor->is_verified ? 'btn-muted' : 'btn-success' }}" type="submit">
                            {{ $vendor->is_verified ? 'Remove verification' : 'Verify shop' }}
                        </button>
                    </form>
                    <a class="btn" href="{{ route('admin.users.show', $vendor->user_id) }}">View owner</a>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Seller application</h2>
                <span class="badge {{ $vendor->status === \App\Modules\Shop\Models\Vendor::STATUS_ACTIVE ? 'is-green' : 'is-amber' }}">
                    {{ ucfirst($vendor->status) }}
                </span>
            </div>
            <div class="panel-body">
                <div class="detail-grid" style="padding: 0;">
                    <div>
                        <div class="detail-label">Registration fee</div>
                        <div class="detail-value">
                            {{ \App\Modules\Wallet\Support\Money::format((int) $vendor->registration_fee, config('atutu.wallet.currency', 'ATT')) }}
                            @if ($vendor->hasPaidRegistrationFee())
                                <span class="badge is-green tiny">Paid</span>
                            @else
                                <span class="badge is-red tiny">Unpaid</span>
                            @endif
                        </div>
                        @if ($vendor->registration_paid_at)
                            <div class="cell-sub">Paid {{ $vendor->registration_paid_at->format('M j, Y H:i') }}</div>
                        @endif
                    </div>
                    <div>
                        <div class="detail-label">Submitted</div>
                        <div class="detail-value">{{ $vendor->application_submitted_at?->format('M j, Y H:i') ?? '—' }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Approved</div>
                        <div class="detail-value">{{ $vendor->approved_at?->format('M j, Y H:i') ?? '—' }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Rejected</div>
                        <div class="detail-value">{{ $vendor->rejected_at?->format('M j, Y H:i') ?? '—' }}</div>
                    </div>
                </div>

                @if ($vendor->isRejected() && $vendor->application_note)
                    <p class="help" style="color: #b42318; margin-top: 12px;">
                        <strong>Rejection note:</strong> {{ $vendor->application_note }}
                    </p>
                @endif

                @error('status')
                    <p class="help" style="color: #b42318;">{{ $message }}</p>
                @enderror

                <div class="profile-actions" style="margin-top: 16px;">
                    @unless ($vendor->isActive())
                        <form method="POST" action="{{ route('admin.vendors.approve', $vendor) }}">
                            @csrf
                            <button class="btn btn-success" type="submit" onclick="return confirm('Approve this seller and publish their shop?');">Approve application</button>
                        </form>
                    @endunless
                    @unless ($vendor->isRejected())
                        <form method="POST" action="{{ route('admin.vendors.reject', $vendor) }}" style="display: flex; gap: 8px; align-items: flex-start; flex-wrap: wrap;">
                            @csrf
                            <input class="input" type="text" name="application_note" maxlength="500" placeholder="Reason shared with the seller" required>
                            <button class="btn btn-danger" type="submit" onclick="return confirm('Reject this application? The seller can fix details and resubmit.');">Reject</button>
                        </form>
                    @endunless
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Platform fee</h2>
            </div>
            <div class="panel-body">
                <form method="POST" action="{{ route('admin.vendors.commission', $vendor) }}">
                    @csrf
                    <div class="field">
                        <label for="commission-rate">Platform fee (%)</label>
                        <input class="input" id="commission-rate" type="number" name="commission_rate" min="0" max="100"
                               value="{{ $vendor->commission_rate }}" placeholder="{{ \App\Modules\Shop\Models\Vendor::platformFeePercent() }}">
                        <p class="help">
                            The platform keeps this share of each sale. Leave blank to use the platform default
                            ({{ \App\Modules\Shop\Models\Vendor::platformFeePercent() }}%).
                            Applied to new order lines only; existing orders keep their snapshot.
                        </p>
                    </div>
                    <div class="form-actions">
                        <button class="btn btn-primary" type="submit">Save commission</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Linked businesses</h2>
                <span class="badge is-gray">{{ $vendor->businesses->count() }}</span>
            </div>
            <div class="panel-body">
                @if ($vendor->businesses->isNotEmpty())
                    <div style="margin-bottom: 16px;">
                        @foreach ($vendor->businesses as $business)
                            <div class="list-row" style="align-items: center;">
                                <div class="list-main">
                                    <div class="cell-main"><strong>{{ $business->name }}</strong></div>
                                    <div class="cell-sub mono">{{ $business->slug }}</div>
                                </div>
                                <form method="POST" action="{{ route('admin.vendors.business.unlink', [$vendor, $business]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-danger" type="submit">Unlink</button>
                                </form>
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="help">This shop is not linked to any business yet.</p>
                @endif

                <form method="POST" action="{{ route('admin.vendors.business.link', $vendor) }}" data-business-link-form>
                    @csrf
                    <div class="field">
                        <label for="business-search">Add businesses</label>
                        <input class="input" id="business-search" type="search" autocomplete="off"
                               placeholder="Search businesses by name or slug…"
                               data-business-search
                               data-url="{{ route('admin.vendors.business.search', $vendor) }}">
                        <div class="live-results" data-business-results>
                            <div class="live-empty">Type a name or slug to search businesses.</div>
                        </div>
                        <div class="live-selected" data-business-selected></div>
                        <p class="help">A shop can be linked to several businesses; a business can host several shops.</p>
                    </div>
                    <div class="form-actions">
                        <button class="btn btn-primary" type="submit" data-business-submit disabled>Link selected</button>
                        <span class="cell-sub" data-business-count style="margin: 0;"></span>
                    </div>
                </form>

                @error('business_ids')
                    <p class="help" style="color: #b42318;">{{ $message }}</p>
                @enderror
                @error('business_ids.*')
                    <p class="help" style="color: #b42318;">{{ $message }}</p>
                @enderror
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Products</h2>
            <span class="badge is-gray">{{ number_format($products->total()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Category</th>
                        <th class="num">Price</th>
                        <th class="num">Stock</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($products as $product)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.shop.products.edit', $product) }}">{{ $product->name }}</a></div>
                                <div class="cell-sub mono">{{ $product->sku ?: $product->slug }}</div>
                            </td>
                            <td class="cell-sub">{{ $product->category?->name ?? 'Uncategorised' }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($product->price, $product->currency) }}</td>
                            <td class="num">{{ number_format($product->stock_quantity) }}</td>
                            <td>
                                @if (! $product->is_active)
                                    <span class="badge is-gray">Hidden</span>
                                @elseif ($product->inStock())
                                    <span class="badge is-green">Live</span>
                                @else
                                    <span class="badge is-amber">Out of stock</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">This shop has not listed any products yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $products])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Payout status</h2>
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.shop.currency', 'MMK')) }}</span>
            </div>
            @include('admin.partials.bar-list', ['items' => [
                ['label' => 'Pending', 'value' => $payouts['pending'], 'tone' => 'is-amber'],
                ['label' => 'Credited', 'value' => $payouts['credited'], 'tone' => 'is-green'],
                ['label' => 'Reversed', 'value' => $payouts['reversed'], 'tone' => ''],
            ]])
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top products by gross</h2>
                <span class="badge is-gray">Top 8</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th class="num">Units</th>
                            <th class="num">Gross</th>
                            <th class="num">Earnings</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($topProducts as $line)
                            <tr>
                                <td class="cell-main">
                                    @if ($line->product_id)
                                        <a href="{{ route('admin.shop.products.show', $line->product_id) }}">{{ $line->name }}</a>
                                    @else
                                        {{ $line->name }}
                                    @endif
                                </td>
                                <td class="num">{{ number_format($line->units) }}</td>
                                <td class="num">{{ number_format($line->gross) }}</td>
                                <td class="num">{{ number_format($line->earnings) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="empty">No sales yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent reviews</h2>
            <span class="badge is-gray">{{ number_format($reviews->count()) }}</span>
        </div>
        <div class="panel-body flush">
            @forelse ($reviews as $review)
                <div class="list-row">
                    <div class="list-main">
                        <div class="cell-main">
                            <a href="{{ route('admin.shop.products.show', $review->product_id) }}">{{ $review->product?->name }}</a>
                            <span class="badge is-amber tiny">{{ $review->rating }}★</span>
                        </div>
                        <div class="cell-sub">{{ $review->user?->displayName() ?? 'Deleted member' }} · {{ \Illuminate\Support\Str::limit($review->comment, 120) }}</div>
                    </div>
                    <span class="cell-sub" style="margin: 0;">{{ $review->created_at?->format('M j, Y') }}</span>
                </div>
            @empty
                <div class="empty">No product reviews yet.</div>
            @endforelse
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent orders</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Customer</th>
                        <th class="num">Shop total</th>
                        <th class="num">Earnings</th>
                        <th>Status</th>
                        <th>Placed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        <tr>
                            <td class="cell-main"><a href="{{ route('admin.shop.orders.show', $order) }}">{{ $order->number }}</a></td>
                            <td class="cell-sub">{{ $order->user?->displayName() ?? 'Deleted member' }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($order->items->sum('line_total'), $order->currency) }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($order->items->sum('vendor_amount'), $order->currency) }}</td>
                            <td><span class="badge is-gray">{{ ucfirst($order->status) }}</span></td>
                            <td class="cell-sub">{{ $order->placed_at?->format('M j, Y H:i') ?? $order->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No orders include this shop's products yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <script>
        (function () {
            var form = document.querySelector('[data-business-link-form]');
            if (!form) {
                return;
            }

            var input = form.querySelector('[data-business-search]');
            var results = form.querySelector('[data-business-results]');
            var selectedWrap = form.querySelector('[data-business-selected]');
            var submitBtn = form.querySelector('[data-business-submit]');
            var countEl = form.querySelector('[data-business-count]');
            var selected = {};
            var items = [];
            var timer = null;
            var controller = null;

            function hint(text) {
                results.innerHTML = '';
                var el = document.createElement('div');
                el.className = 'live-empty';
                el.textContent = text;
                results.appendChild(el);
            }

            function renderSelected() {
                selectedWrap.innerHTML = '';

                Object.keys(selected).forEach(function (id) {
                    var chip = document.createElement('span');
                    chip.className = 'live-chip';

                    var label = document.createElement('span');
                    label.textContent = selected[id].name;

                    var remove = document.createElement('button');
                    remove.type = 'button';
                    remove.textContent = '×';
                    remove.setAttribute('aria-label', 'Remove ' + selected[id].name);
                    remove.addEventListener('click', function () {
                        delete selected[id];
                        renderSelected();
                        renderResults(items);
                    });

                    chip.appendChild(label);
                    chip.appendChild(remove);
                    selectedWrap.appendChild(chip);

                    var hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'business_ids[]';
                    hidden.value = id;
                    selectedWrap.appendChild(hidden);
                });

                var count = Object.keys(selected).length;
                submitBtn.disabled = count === 0;
                countEl.textContent = count > 0 ? count + ' selected' : '';
            }

            function renderResults(next) {
                items = next || [];
                results.innerHTML = '';

                if (!items.length) {
                    hint(input.value.trim() === ''
                        ? 'Type a name or slug to search businesses.'
                        : 'No matching businesses found.');
                    return;
                }

                items.forEach(function (item) {
                    var row = document.createElement('label');
                    row.className = 'live-result';

                    var box = document.createElement('input');
                    box.type = 'checkbox';
                    box.value = item.id;
                    box.checked = !!selected[item.id];
                    box.addEventListener('change', function () {
                        if (box.checked) {
                            selected[item.id] = { name: item.name };
                        } else {
                            delete selected[item.id];
                        }
                        renderSelected();
                    });

                    var main = document.createElement('span');
                    main.className = 'live-result-main';

                    var name = document.createElement('span');
                    name.className = 'live-result-name';
                    name.textContent = item.name;

                    var meta = document.createElement('span');
                    meta.className = 'live-result-meta';
                    meta.textContent = item.slug + (item.vendors_count > 0
                        ? ' · ' + item.vendors_count + (item.vendors_count === 1 ? ' shop' : ' shops') + ' linked'
                        : '');

                    main.appendChild(name);
                    main.appendChild(meta);
                    row.appendChild(box);
                    row.appendChild(main);
                    results.appendChild(row);
                });
            }

            function search() {
                var q = input.value.trim();
                if (q === '') {
                    return;
                }

                if (controller) {
                    controller.abort();
                }
                controller = new AbortController();
                hint('Searching…');

                fetch(input.dataset.url + '?q=' + encodeURIComponent(q), {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                })
                    .then(function (response) {
                        if (!response.ok) {
                            throw new Error('Search failed');
                        }
                        return response.json();
                    })
                    .then(function (data) {
                        renderResults(data.results || []);
                    })
                    .catch(function (error) {
                        if (error.name !== 'AbortError') {
                            hint('Could not search businesses. Try again.');
                        }
                    });
            }

            input.addEventListener('input', function () {
                clearTimeout(timer);
                if (input.value.trim() === '') {
                    if (controller) {
                        controller.abort();
                    }
                    renderResults([]);
                    return;
                }
                timer = setTimeout(search, 250);
            });

            input.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    clearTimeout(timer);
                    search();
                }
            });

            renderSelected();
        })();
    </script>
@endsection
