<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php
        $title = $restaurant->name.' · Menu & delivery';
        $money = fn (int $amount): string => \App\Modules\Wallet\Support\Money::price($amount, (string) $currency);
        $descriptor = collect([$restaurant->cuisineList() ? implode(', ', $restaurant->cuisineList()) : null, $business?->address])
            ->filter()->implode(' · ');
        $description = \Illuminate\Support\Str::limit(trim(($business?->description ?: $restaurant->description ?: 'Order food from '.$restaurant->name).' '.$descriptor), 155);
        $shareUrl = url()->current();
        $media = fn (?string $url): ?string => $url === null || $url === ''
            ? null
            : (preg_match('~^(?:https?:)?//~', $url) ? $url : rtrim((string) config('app.url'), '/').'/'.ltrim($url, '/'));
        $image = $media($business?->cover_url ?: $restaurant->logo_url);
        $logo = $media($restaurant->logo_url);
        $rating = (float) ($business?->rating ?? 0);
        $hours = $business?->todayHours();
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Restaurant',
            'name' => $restaurant->name,
            'description' => $description,
            'url' => $shareUrl,
            'telephone' => $restaurant->phone,
            'priceRange' => \App\Modules\Wallet\Support\Money::label((string) $currency),
            'servesCuisine' => $restaurant->cuisineList(),
            'address' => $business?->address ? ['@type' => 'PostalAddress', 'streetAddress' => $business->address] : null,
            'hasMenu' => ['@type' => 'Menu', 'hasMenuSection' => collect($categories)->map(fn ($category) => [
                '@type' => 'MenuSection',
                'name' => $category['name'],
                'hasMenuItem' => collect($category['items'])->map(fn ($item) => [
                    '@type' => 'MenuItem',
                    'name' => $item['name'],
                    'description' => $item['description'] ?: null,
                    'offers' => ['@type' => 'Offer', 'price' => (int) $item['effective_price'], 'priceCurrency' => $currency],
                ])->values()->all(),
            ])->values()->all()],
        ];
        if ($rating > 0) {
            $schema['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => $rating,
                'reviewCount' => max(1, $reviewCount),
            ];
        }
    @endphp
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <link rel="canonical" href="{{ $shareUrl }}">
    <meta property="og:type" content="restaurant">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $shareUrl }}">
    @if ($image)
        <meta property="og:image" content="{{ $image }}">
    @endif
    <meta name="twitter:card" content="{{ $image ? 'summary_large_image' : 'summary' }}">
    <meta name="theme-color" content="#3390ec">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700,800" rel="stylesheet">
    <script type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    <style>
        :root {
            --accent: #3390ec;
            --accent-soft: rgba(51, 144, 236, 0.1);
            --text: #13171c;
            --muted: #707579;
            --line: #e4e7eb;
            --card: #fff;
            --bg: #f5f7fa;
            --green: #31c48d;
            --amber: #c07a00;
            --radius: 18px;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font-family: 'Instrument Sans', ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        a { color: inherit; text-decoration: none; }
        img { display: block; max-width: 100%; }
        .wrap { max-width: 980px; margin: 0 auto; padding: 0 18px 96px; }
        .topbar {
            display: flex; align-items: center; justify-content: space-between; gap: 12px;
            padding: 16px 0;
        }
        .brand { display: inline-flex; align-items: center; gap: 10px; font-weight: 800; }
        .brand-mark {
            display: grid; place-items: center; width: 34px; height: 34px; border-radius: 11px;
            background: linear-gradient(135deg, #3390ec, #1f7ad1); color: #fff; font-weight: 800;
        }
        .brand small { display: block; font-size: 11px; font-weight: 600; color: var(--muted); }
        .top-actions { display: flex; gap: 8px; }
        .ghost-btn {
            display: inline-flex; align-items: center; gap: 6px; padding: 8px 12px; border-radius: 10px;
            border: 1px solid var(--line); background: #fff; font-size: 13px; font-weight: 700; cursor: pointer;
        }
        .hero {
            position: relative; overflow: hidden; border-radius: 24px; min-height: 190px;
            background: linear-gradient(135deg, #3390ec, #1f7ad1); color: #fff;
        }
        .hero img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .hero-shade { position: absolute; inset: 0; background: linear-gradient(180deg, rgba(10, 16, 24, 0.05), rgba(10, 16, 24, 0.62)); }
        .hero-body { position: relative; display: flex; align-items: flex-end; gap: 16px; padding: 22px; min-height: 190px; }
        .avatar {
            display: grid; place-items: center; width: 68px; height: 68px; flex: 0 0 auto;
            border-radius: 20px; background: rgba(255, 255, 255, 0.2); border: 2px solid rgba(255, 255, 255, 0.55);
            font-size: 24px; font-weight: 800; overflow: hidden;
        }
        .avatar img { width: 100%; height: 100%; object-fit: cover; }
        .hero h1 { margin: 0; font-size: 28px; line-height: 1.15; }
        .hero-meta { display: flex; flex-wrap: wrap; gap: 6px 12px; margin-top: 6px; font-size: 13px; color: rgba(255, 255, 255, 0.9); }
        .hero-meta .rating { color: #ffd76a; font-weight: 800; }
        .cuisines { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
        .cuisine-pill { padding: 3px 9px; border-radius: 99px; background: rgba(255, 255, 255, 0.18); font-size: 11.5px; font-weight: 700; }
        .facts {
            display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px;
            margin-top: 14px;
        }
        .fact { padding: 12px 14px; border-radius: 14px; background: var(--card); border: 1px solid var(--line); }
        .fact span { display: block; font-size: 11.5px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: 0.03em; }
        .fact strong { display: block; margin-top: 4px; font-size: 14px; }
        .vouchers { display: flex; gap: 8px; overflow-x: auto; padding: 14px 0 2px; }
        .voucher {
            display: inline-flex; align-items: center; gap: 8px; flex: 0 0 auto; padding: 8px 12px;
            border-radius: 12px; border: 1px dashed var(--accent); background: var(--accent-soft);
            color: var(--accent); font-size: 12.5px; font-weight: 800;
        }
        .voucher small { font-weight: 600; opacity: 0.75; }
        .layout { display: grid; gap: 18px; margin-top: 8px; }
        @media (min-width: 880px) { .layout { grid-template-columns: 220px minmax(0, 1fr); align-items: start; } }
        .section-nav { display: flex; gap: 8px; overflow-x: auto; padding: 10px 0; position: sticky; top: 0; z-index: 4; background: var(--bg); }
        @media (min-width: 880px) {
            .section-nav { flex-direction: column; overflow: visible; position: sticky; top: 18px; padding: 0; }
        }
        .section-nav a {
            flex: 0 0 auto; padding: 7px 12px; border-radius: 10px; border: 1px solid var(--line);
            background: #fff; font-size: 12.5px; font-weight: 700; color: var(--muted);
        }
        .section-nav a:hover { color: var(--accent); border-color: var(--accent); }
        .menu-section { margin-bottom: 20px; scroll-margin-top: 56px; }
        .menu-section h2 { margin: 0 0 4px; font-size: 19px; }
        .menu-section .section-desc { margin: 0 0 10px; color: var(--muted); font-size: 13px; }
        .dish {
            display: flex; gap: 14px; padding: 14px; border-radius: 16px; background: var(--card);
            border: 1px solid var(--line); margin-bottom: 10px;
        }
        .dish-thumb {
            display: grid; place-items: center; width: 72px; height: 72px; flex: 0 0 auto; border-radius: 14px;
            overflow: hidden; background: var(--accent-soft); color: var(--accent); font-size: 26px;
        }
        .dish-thumb img { width: 100%; height: 100%; object-fit: cover; }
        .dish-body { flex: 1; min-width: 0; }
        .dish-top { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; }
        .dish h3 { margin: 0; font-size: 15.5px; }
        .price { font-weight: 800; color: var(--accent); white-space: nowrap; }
        .dish p { margin: 4px 0 0; color: var(--muted); font-size: 13px; line-height: 1.45; }
        .dish-tags { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 8px; }
        .tag { padding: 2px 8px; border-radius: 99px; background: #f1f4f8; color: var(--muted); font-size: 10.5px; font-weight: 700; }
        .tag.best { background: rgba(245, 166, 35, 0.16); color: var(--amber); text-transform: uppercase; letter-spacing: 0.03em; }
        .option-summary { margin-top: 8px; display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted); }
        .option-summary strong { color: var(--text); font-size: 12px; }
        .review {
            padding: 14px; border-radius: 16px; background: var(--card); border: 1px solid var(--line); margin-bottom: 10px;
        }
        .review-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
        .review-head strong { font-size: 13.5px; }
        .stars { color: #f5a623; letter-spacing: 1px; font-size: 12px; }
        .review p { margin: 6px 0 0; font-size: 13px; line-height: 1.5; }
        .review time { display: block; margin-top: 6px; font-size: 11.5px; color: var(--muted); }
        .cta {
            position: fixed; left: 0; right: 0; bottom: 0; z-index: 10; padding: 12px 18px;
            background: rgba(255, 255, 255, 0.94); border-top: 1px solid var(--line);
            backdrop-filter: blur(10px);
        }
        .cta-inner { max-width: 980px; margin: 0 auto; display: flex; align-items: center; gap: 12px; }
        .cta-text { flex: 1; min-width: 0; font-size: 13px; }
        .cta-text strong { display: block; font-size: 14px; }
        .cta-btn {
            display: inline-flex; align-items: center; gap: 8px; padding: 12px 18px; border-radius: 14px;
            background: var(--accent); color: #fff; font-weight: 800; font-size: 14px;
            box-shadow: 0 8px 20px rgba(51, 144, 236, 0.28);
        }
        .empty { padding: 28px; text-align: center; color: var(--muted); background: #fff; border: 1px dashed var(--line); border-radius: 16px; }
        .muted { color: var(--muted); }
        .small { font-size: 12px; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
        .toast {
            position: fixed; left: 50%; bottom: 92px; transform: translateX(-50%); z-index: 30;
            padding: 9px 14px; border-radius: 99px; background: rgba(19, 23, 28, 0.9); color: #fff;
            font-size: 12.5px; font-weight: 600; opacity: 0; pointer-events: none; transition: opacity 0.2s;
        }
        .toast.show { opacity: 1; }
        .page-activity {
            position: fixed; top: 0; left: 0; right: 0; height: 3px; z-index: 40;
            overflow: hidden; background: var(--accent-soft);
            transition: opacity 0.3s ease;
        }
        .page-activity span {
            position: absolute; top: 0; bottom: 0; left: 0; width: 40%;
            background: linear-gradient(90deg, transparent, var(--accent), transparent);
            animation: page-activity-slide 1.1s ease-in-out infinite;
        }
        .page-activity.done { opacity: 0; pointer-events: none; }
        @keyframes page-activity-slide {
            from { transform: translateX(-120%); }
            to { transform: translateX(360%); }
        }
    </style>
</head>
<body>
<div class="page-activity" id="page-activity" aria-hidden="true"><span></span></div>
<div class="wrap">
    <header class="topbar">
        <a class="brand" href="{{ url('/') }}">
            <span class="brand-mark">A</span>
            <span>
                Atutu
                <small>Eat &amp; order</small>
            </span>
        </a>
        <div class="top-actions">
            <button class="ghost-btn" type="button" id="share-btn">Share</button>
            <a class="ghost-btn" href="{{ $appUrl }}">Open app</a>
        </div>
    </header>

    <section class="hero">
        @if ($image)
            <img src="{{ $image }}" alt="{{ $restaurant->name }}">
        @endif
        <div class="hero-shade"></div>
        <div class="hero-body">
            <div class="avatar">
                @if ($logo)
                    <img src="{{ $logo }}" alt="">
                @else
                    {{ mb_strtoupper(mb_substr($restaurant->name, 0, 1)) }}
                @endif
            </div>
            <div>
                <h1>{{ $restaurant->name }}</h1>
                <div class="hero-meta">
                    @if ($rating > 0)
                        <span class="rating">★ {{ number_format($rating, 1) }}</span>
                        <span>{{ $reviewCount }} review{{ $reviewCount === 1 ? '' : 's' }}</span>
                    @endif
                    <span>{{ $restaurant->estimatedDeliveryMinutes() }} min delivery</span>
                    <span>{{ $restaurant->effectiveShippingFee() > 0 ? $money($restaurant->effectiveShippingFee()).' delivery' : 'Free delivery' }}</span>
                    @if ($hours)
                        <span>{{ $hours }}</span>
                    @endif
                </div>
                @if ($restaurant->cuisineList())
                    <div class="cuisines">
                        @foreach ($restaurant->cuisineList() as $cuisine)
                            <span class="cuisine-pill">{{ $cuisine }}</span>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </section>

    <div class="facts">
        <div class="fact">
            <span>Delivery</span>
            <strong>{{ $restaurant->delivery_enabled !== false ? 'Available' : 'Pickup only' }}</strong>
        </div>
        <div class="fact">
            <span>Pickup</span>
            <strong>{{ $restaurant->pickup_enabled !== false ? 'Available' : 'Not offered' }}</strong>
        </div>
        <div class="fact">
            <span>Minimum order</span>
            <strong>{{ $restaurant->min_order_amount > 0 ? $money($restaurant->min_order_amount) : 'No minimum' }}</strong>
        </div>
        <div class="fact">
            <span>Free delivery over</span>
            <strong>{{ $restaurant->free_shipping_threshold ? $money($restaurant->free_shipping_threshold) : '—' }}</strong>
        </div>
        @if ($business?->address)
            <div class="fact" style="grid-column: span 2;">
                <span>Address</span>
                <strong>{{ $business->address }}</strong>
            </div>
        @endif
    </div>

    @if ($vouchers !== [])
        <div class="vouchers">
            @foreach ($vouchers as $voucher)
                <span class="voucher">
                    {{ $voucher['label'] }}
                    @if ($voucher['min_subtotal'] > 0)
                        <small>min {{ number_format($voucher['min_subtotal']) }}</small>
                    @endif
                    @if ($voucher['code'])
                        <small class="mono">{{ $voucher['code'] }}</small>
                    @endif
                </span>
            @endforeach
        </div>
    @endif

    @php
        $sections = collect($categories);
        if (count($uncategorized) > 0) {
            $sections->push(['id' => 'more', 'name' => 'More items', 'description' => null, 'items' => $uncategorized]);
        }
    @endphp

    <div class="layout">
        @if ($sections->isNotEmpty())
            <nav class="section-nav" aria-label="Menu sections">
                @foreach ($sections as $section)
                    <a href="#section-{{ $section['id'] }}">{{ $section['name'] }}</a>
                @endforeach
                @if ($reviews->isNotEmpty())
                    <a href="#reviews">Reviews</a>
                @endif
            </nav>
        @endif

        <div>
            @forelse ($sections as $section)
                <section class="menu-section" id="section-{{ $section['id'] }}">
                    <h2>{{ $section['name'] }}</h2>
                    @if ($section['description'])
                        <p class="section-desc">{{ $section['description'] }}</p>
                    @endif

                    @forelse ($section['items'] as $item)
                        <article class="dish">
                            <div class="dish-thumb">
                                @php $imageUrl = $media($item['image_url'] ?: ($item['images'][0]['url'] ?? null)); @endphp
                                @if ($imageUrl)
                                    <img src="{{ $imageUrl }}" alt="" loading="lazy">
                                @else
                                    {{ mb_strtoupper(mb_substr($item['name'], 0, 1)) }}
                                @endif
                            </div>
                            <div class="dish-body">
                                <div class="dish-top">
                                    <h3>{{ $item['name'] }}</h3>
                                    <span class="price">{{ $money((int) $item['effective_price']) }}</span>
                                </div>
                                @if ($item['description'])
                                    <p>{{ $item['description'] }}</p>
                                @endif
                                <div class="dish-tags">
                                    @if ($item['is_bestseller'])
                                        <span class="tag best">Bestseller</span>
                                    @endif
                                    @if ($item['preparation_minutes'])
                                        <span class="tag">{{ $item['preparation_minutes'] }} min</span>
                                    @endif
                                    @if ($item['calories'])
                                        <span class="tag">{{ $item['calories'] }} kcal</span>
                                    @endif
                                    @foreach ($item['dietary_tags'] ?? [] as $dietary)
                                        <span class="tag">{{ $dietary }}</span>
                                    @endforeach
                                </div>
                                @if (! empty($item['option_groups']))
                                    <div class="option-summary">
                                        @foreach ($item['option_groups'] as $group)
                                            <span>
                                                <strong>{{ $group['name'] }}:</strong>
                                                {{ collect($group['options'])->map(fn ($option) => $option['price_delta'] != 0
                                                    ? $option['name'].' ('.($option['price_delta'] > 0 ? '+' : '').number_format($option['price_delta']).')'
                                                    : $option['name'])->implode(' · ') }}
                                            </span>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </article>
                    @empty
                        <p class="empty">No dishes in this section yet.</p>
                    @endforelse
                </section>
            @empty
                <p class="empty">This restaurant has not published its menu yet.</p>
            @endforelse

            @if ($reviews->isNotEmpty())
                <section class="menu-section" id="reviews">
                    <h2>Reviews</h2>
                    <p class="section-desc">{{ $reviewCount }} customer review{{ $reviewCount === 1 ? '' : 's' }}{{ $rating > 0 ? ' · '.number_format($rating, 1).' average' : '' }}</p>
                    @foreach ($reviews as $review)
                        <article class="review">
                            <div class="review-head">
                                <strong>{{ $review->user?->name ?: 'Customer' }}</strong>
                                <span class="stars">{{ str_repeat('★', max(0, min(5, (int) $review->rating))) }}{{ str_repeat('☆', max(0, 5 - min(5, (int) $review->rating))) }}</span>
                            </div>
                            @if ($review->comment)
                                <p>{{ $review->comment }}</p>
                            @endif
                            <time datetime="{{ optional($review->created_at)->toIso8601String() }}">{{ optional($review->created_at)->format('M j, Y') }}</time>
                        </article>
                    @endforeach
                </section>
            @endif
        </div>
    </div>

    <p class="muted small" style="margin-top: 26px;">
        Prices in {{ \App\Modules\Wallet\Support\Money::label((string) $currency) }}. Menu and availability can change during the day.
        <a href="{{ $appUrl }}" style="color: var(--accent); font-weight: 700;">Order in the Atutu app</a>.
    </p>
</div>

<div class="cta">
    <div class="cta-inner">
        <div class="cta-text">
            <strong>{{ $restaurant->accepts_orders ? 'Order for delivery or pickup' : 'Currently paused' }}</strong>
            <span class="muted">{{ $restaurant->accepts_orders ? $restaurant->estimatedDeliveryMinutes().' min delivery · '.$money($restaurant->effectiveShippingFee()) : 'Browse the menu and come back later' }}</span>
        </div>
        <a class="cta-btn" href="{{ $appUrl }}">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>
            Order now
        </a>
    </div>
</div>

<div class="toast" id="toast" role="status"></div>

<script>
    (() => {
        const url = {{ \Illuminate\Support\Js::from($shareUrl) }};
        const toast = document.getElementById('toast');
        const activity = document.getElementById('page-activity');
        const finishActivity = () => activity?.classList.add('done');
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', () => setTimeout(finishActivity, 250), { once: true });
        } else {
            setTimeout(finishActivity, 250);
        }
        const flash = (message) => {
            toast.textContent = message;
            toast.classList.add('show');
            setTimeout(() => toast.classList.remove('show'), 1800);
        };
        document.getElementById('share-btn')?.addEventListener('click', async () => {
            if (navigator.share) {
                try {
                    await navigator.share({ title: {{ \Illuminate\Support\Js::from($title) }}, url });
                    return;
                } catch {}
            }
            try {
                await navigator.clipboard.writeText(url);
                flash('Link copied');
            } catch {
                window.prompt('Copy this link', url);
            }
        });
    })();
</script>
</body>
</html>
