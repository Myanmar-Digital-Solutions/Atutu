<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) === 'my' ? 'my' : 'en' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    @php
        $event = $data['event'];
        $stats = $data['stats'];
        $accent = $event['theme_color'] ?: '#C8102E';
        $title = $event['name'].' · Floor plan, exhibitors & schedule';
        $description = \Illuminate\Support\Str::limit(trim(($event['tagline'] ?: $event['entry_note'] ?: 'Booth map, exhibitor directory and programme for '.$event['name'])), 155);
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Event',
            'name' => $event['name'],
            'description' => $description,
            'startDate' => $event['starts_at'],
            'endDate' => $event['ends_at'],
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'eventStatus' => 'https://schema.org/EventScheduled',
            'location' => [
                '@type' => 'Place',
                'name' => $event['venue_name'],
                'address' => array_filter([
                    'streetAddress' => $event['venue_address'],
                    'addressLocality' => $event['city'],
                    'addressCountry' => 'MM',
                ]),
            ],
            'organizer' => ['@type' => 'Organization', 'name' => $event['organizer_name'] ?: $event['name']],
        ];
    @endphp
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <link rel="canonical" href="{{ $shareUrl }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $event['name'] }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $shareUrl }}">
    <meta name="theme-color" content="{{ $accent }}">
    <script type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    <style>
        :root {
            --accent: {{ $accent }};
            --accent-soft: color-mix(in srgb, var(--accent) 12%, #fff);
            --text: #14181d;
            --muted: #6d7480;
            --line: #e3e6ea;
            --card: #fff;
            --bg: #f4f6f8;
            --ok: #1f9d55;
            --warn: #b8770b;
            --radius: 14px;
            --shadow: 0 1px 2px rgba(16,24,40,.06), 0 8px 24px rgba(16,24,40,.07);
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font: 400 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Pyidaungsu", "Myanmar Text", "Noto Sans Myanmar", sans-serif;
            padding-bottom: calc(76px + env(safe-area-inset-bottom));
        }
        .wrap { max-width: 860px; margin: 0 auto; padding: 0 14px; }
        header.hero { background: linear-gradient(160deg, var(--accent), color-mix(in srgb, var(--accent) 55%, #101828)); color: #fff; padding: 18px 0 22px; }
        .hero__kicker { font-size: 12px; letter-spacing: .12em; text-transform: uppercase; opacity: .85; }
        .hero h1 { margin: 4px 0 2px; font-size: 23px; line-height: 1.25; font-weight: 700; }
        .hero__my { margin: 0; font-size: 15px; opacity: .92; }
        .hero__facts { display: flex; flex-wrap: wrap; gap: 7px; margin-top: 12px; }
        .fact { background: rgba(255,255,255,.16); border: 1px solid rgba(255,255,255,.22); border-radius: 999px; padding: 5px 11px; font-size: 12.5px; }
        .fact--live { background: #fff; color: var(--accent); font-weight: 700; }
        .tabs { position: sticky; top: 0; z-index: 5; background: var(--card); border-bottom: 1px solid var(--line); }
        .tabs__inner { display: flex; gap: 2px; overflow-x: auto; scrollbar-width: none; padding: 6px 8px; }
        .tabs__inner::-webkit-scrollbar { display: none; }
        .tab { flex: 0 0 auto; border: 0; background: transparent; color: var(--muted); font: inherit; font-size: 14px; padding: 8px 13px; border-radius: 10px; cursor: pointer; }
        .tab--on { background: var(--accent-soft); color: var(--accent); font-weight: 700; }
        .lang { margin-left: auto; flex: 0 0 auto; border: 1px solid var(--line); background: var(--card); color: var(--text); border-radius: 999px; padding: 6px 12px; font: inherit; font-size: 13px; cursor: pointer; }
        main { padding-top: 14px; }
        .panel { display: none; }
        .panel--on { display: block; }
        .bar { display: flex; gap: 8px; align-items: center; margin-bottom: 10px; }
        .search { flex: 1; border: 1px solid var(--line); background: var(--card); border-radius: 12px; padding: 11px 13px; font: inherit; font-size: 15px; }
        .chips { display: flex; gap: 6px; overflow-x: auto; padding-bottom: 4px; scrollbar-width: none; }
        .chips::-webkit-scrollbar { display: none; }
        .chip { flex: 0 0 auto; border: 1px solid var(--line); background: var(--card); color: var(--text); border-radius: 999px; padding: 6px 12px; font: inherit; font-size: 13px; cursor: pointer; }
        .chip--on { background: var(--accent); border-color: var(--accent); color: #fff; font-weight: 600; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: var(--radius); box-shadow: var(--shadow); }
        .plan { padding: 10px; }
        .plan__scroll { overflow: auto; -webkit-overflow-scrolling: touch; border-radius: 10px; background: #f8fafc; }
        svg.floor { display: block; width: 100%; height: auto; min-width: 460px; }
        .booth { cursor: pointer; }
        .booth rect { stroke: #fff; stroke-width: 1.4; }
        .booth text { font-size: 11px; font-weight: 600; pointer-events: none; }
        .booth--available rect { fill: #dfe3e8; }
        .booth--available text { fill: #7a828c; }
        .booth--reserved rect { fill: #ffe1a8; }
        .booth--occupied rect { fill: var(--accent); }
        .booth--occupied text { fill: #fff; }
        .booth--closed rect { fill: #f0c9cd; }
        .booth--picked rect { stroke: #101828; stroke-width: 2.6; }
        .booth--dim { opacity: .28; }
        .legend { display: flex; flex-wrap: wrap; gap: 12px; padding: 10px 4px 2px; font-size: 12.5px; color: var(--muted); }
        .legend i { display: inline-block; width: 11px; height: 11px; border-radius: 3px; margin-right: 5px; vertical-align: -1px; }
        .rows { display: grid; gap: 8px; }
        .row { display: flex; gap: 11px; align-items: center; padding: 11px 12px; text-align: left; width: 100%; background: var(--card); border: 1px solid var(--line); border-radius: var(--radius); font: inherit; cursor: pointer; }
        .row__mark { flex: 0 0 42px; height: 42px; border-radius: 11px; background: var(--accent-soft); color: var(--accent); display: grid; place-items: center; font-weight: 800; font-size: 13px; overflow: hidden; }
        .row__mark img { width: 100%; height: 100%; object-fit: cover; }
        .row__body { flex: 1; min-width: 0; }
        .row__title { margin: 0; font-weight: 650; font-size: 15px; }
        .row__sub { margin: 2px 0 0; font-size: 12.5px; color: var(--muted); }
        .row__tag { flex: 0 0 auto; font-size: 11.5px; font-weight: 700; color: var(--accent); background: var(--accent-soft); border-radius: 7px; padding: 4px 8px; }
        .note { padding: 12px 13px; border-left: 3px solid var(--accent); }
        .note--urgent { border-left-color: #d92d20; }
        .note--pinned .badge { color: var(--warn); }
        .badge { font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); }
        .sec { padding: 13px; }
        .sec + .sec { border-top: 1px solid var(--line); }
        .sec h3 { margin: 0 0 6px; font-size: 14px; }
        .sec ul { margin: 0; padding-left: 18px; color: var(--muted); font-size: 13.5px; }
        details.q { border-bottom: 1px solid var(--line); padding: 11px 0; }
        details.q summary { font-weight: 600; cursor: pointer; list-style: none; }
        details.q summary::-webkit-details-marker { display: none; }
        details.q p { margin: 8px 0 0; color: var(--muted); font-size: 13.5px; }
        .day { margin: 16px 0 8px; font-size: 12.5px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); }
        .slot { display: flex; gap: 12px; padding: 11px 12px; align-items: flex-start; }
        .slot__time { flex: 0 0 62px; font-weight: 700; font-size: 13px; font-variant-numeric: tabular-nums; }
        .slot--live { background: var(--accent-soft); }
        .slot__title { margin: 0; font-weight: 650; }
        .slot__sub { margin: 3px 0 0; font-size: 12.5px; color: var(--muted); }
        .sheet { position: fixed; inset: auto 0 0 0; z-index: 20; background: var(--card); border-radius: 18px 18px 0 0; box-shadow: 0 -8px 40px rgba(16,24,40,.18); transform: translateY(102%); transition: transform .2s ease; max-height: 82vh; overflow: auto; }
        .sheet--on { transform: translateY(0); }
        .sheet__grip { width: 40px; height: 4px; border-radius: 4px; background: var(--line); margin: 9px auto 0; }
        .sheet__head { display: flex; gap: 11px; align-items: center; padding: 12px 14px 8px; }
        .sheet__close { border: 0; background: transparent; font-size: 22px; line-height: 1; color: var(--muted); cursor: pointer; }
        .sheet__body { padding: 4px 14px 22px; }
        .kv { display: grid; grid-template-columns: 108px 1fr; gap: 5px 10px; font-size: 13.5px; margin: 0; }
        .kv dt { color: var(--muted); }
        .kv dd { margin: 0; }
        .btn { display: block; width: 100%; border: 0; border-radius: 12px; padding: 12px 14px; font: inherit; font-weight: 700; font-size: 15px; background: var(--accent); color: #fff; text-align: center; text-decoration: none; cursor: pointer; }
        .btn + .btn { margin-top: 8px; }
        .btn--ghost { background: var(--card); color: var(--accent); border: 1px solid var(--line); }
        .empty { text-align: center; color: var(--muted); padding: 26px 14px; font-size: 14px; }
        .cta { display: flex; gap: 8px; align-items: center; justify-content: space-between; margin: 0 0 12px; padding: 11px 13px; background: var(--card); border: 1px solid var(--line); border-radius: var(--radius); font-size: 13.5px; }
        @media (max-width: 420px) { .hero h1 { font-size: 20px; } .kv { grid-template-columns: 92px 1fr; } }
    </style>
</head>
<body>
<header class="hero">
    <div class="wrap">
        <p class="hero__kicker">{{ $event['city'] }} · {{ $event['venue_name'] }}</p>
        <h1>{{ $event['name'] }}</h1>
        @if ($event['name_myanmar'])
            <p class="hero__my">{{ $event['name_myanmar'] }}</p>
        @endif
        <div class="hero__facts">
            <span class="fact {{ $event['is_open_now'] ? 'fact--live' : '' }}" id="open-chip">
                {{ $event['doors_label'] }}
            </span>
            <span class="fact">{{ \Illuminate\Support\Carbon::parse($event['starts_at'])->format('j M') }} – {{ \Illuminate\Support\Carbon::parse($event['ends_at'])->format('j M Y') }}</span>
            <span class="fact">{{ $event['daily_open_time'] }}–{{ $event['daily_close_time'] }}</span>
            <span class="fact">{{ $stats['exhibitors'] }} exhibitor{{ $stats['exhibitors'] === 1 ? '' : 's' }} · {{ $stats['countries'] }} countr{{ $stats['countries'] === 1 ? 'y' : 'ies' }}</span>
            <span class="fact">{{ $stats['booths'] }} booths · {{ $stats['halls'] }} halls</span>
        </div>
    </div>
</header>

<nav class="tabs">
    <div class="wrap tabs__inner">
        <button class="tab tab--on" data-tab="map">Floor plan</button>
        <button class="tab" data-tab="dir">Exhibitors</button>
        <button class="tab" data-tab="sched">Programme</button>
        <button class="tab" data-tab="news">Notices</button>
        <button class="tab" data-tab="info">Visitor info</button>
        <button class="lang" id="lang">မြန်မာ</button>
    </div>
</nav>

<main class="wrap">
    @if ($event['ticket_event_id'])
        <div class="cta">
            <span>{{ $event['entry_note'] ?: 'Entry tickets are on sale in the Atutu app.' }}</span>
        </div>
    @endif

    <section class="panel panel--on" id="panel-map">
        <div class="chips" id="halls"></div>
        <div class="card plan">
            <div class="plan__scroll" id="plan"></div>
            <div class="legend" id="legend">
                <span data-status="occupied"><i style="background:var(--accent)"></i>Occupied</span>
                <span data-status="reserved"><i style="background:#ffe1a8"></i>Reserved</span>
                <span data-status="available"><i style="background:#dfe3e8"></i>Free</span>
                <span data-status="closed"><i style="background:#f0c9cd"></i>Closed</span>
            </div>
        </div>
        <div class="bar" style="margin-top:12px">
            <input class="search" id="map-q" type="search" placeholder="Find a booth or exhibitor…" autocomplete="off">
        </div>
    </section>

    <section class="panel" id="panel-dir">
        <div class="bar"><input class="search" id="dir-q" type="search" placeholder="Search 0 exhibitors…" autocomplete="off"></div>
        <div class="chips" id="sectors"></div>
        <div class="chips" id="countries" style="margin-top:6px"></div>
        <div class="rows" id="exhibitors" style="margin-top:10px"></div>
    </section>

    <section class="panel" id="panel-sched">
        <div class="chips" id="kinds"></div>
        <div class="card" id="schedule" style="margin-top:10px"></div>
    </section>

    <section class="panel" id="panel-news"><div class="rows" id="notices" style="margin-top:4px"></div></section>

    <section class="panel" id="panel-info">
        <div class="card" id="info" style="margin-top:4px"></div>
    </section>

    <noscript>
        <div class="card sec" style="margin-top:14px">
            <h3>Exhibitors</h3>
            <ul>
                @foreach ($data['exhibitors'] as $exhibitor)
                    <li>{{ $exhibitor['name'] }} — {{ $exhibitor['country'] }} ({{ implode(', ', array_column($exhibitor['booths'], 'code')) ?: 'booth tbc' }})</li>
                @endforeach
            </ul>
        </div>
    </noscript>
</main>

<div class="sheet" id="sheet" role="dialog" aria-modal="false">
    <div class="sheet__grip"></div>
    <div class="sheet__head">
        <div style="flex:1"><h2 style="margin:0;font-size:17px" id="sheet-title"></h2><p style="margin:2px 0 0;font-size:12.5px;color:var(--muted)" id="sheet-sub"></p></div>
        <button class="sheet__close" id="sheet-close" aria-label="Close">×</button>
    </div>
    <div class="sheet__body" id="sheet-body"></div>
</div>

<script type="application/json" id="expo-data">@json($data)</script>
<script>
(function () {
    'use strict';

    var DATA = JSON.parse(document.getElementById('expo-data').textContent);
    var EV = DATA.event;
    var boothById = {}, exhibitorById = {}, hallById = {};

    DATA.halls.forEach(function (hall) {
        hallById[hall.id] = hall;
        hall.booths.forEach(function (booth) { boothById[booth.id] = booth; });
    });
    DATA.exhibitors.forEach(function (item) { exhibitorById[item.id] = item; });

    var state = {
        lang: localStorage.getItem('expo.lang') || 'en',
        tab: 'map',
        hall: DATA.halls.length ? DATA.halls[0].id : null,
        sector: '',
        country: '',
        kind: '',
        q: '',
        card: null
    };

    function el(tag, cls, text) {
        var node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function fill(host, nodes) {
        var box = document.getElementById(host);
        box.textContent = '';
        nodes.forEach(function (node) { box.appendChild(node); });
    }

    var STATUS_MY = {
        available: 'နေရာလွတ်',
        reserved: 'ချန်ထားသည်',
        occupied: 'အသုံးပြုနေသည်',
        closed: 'ပိတ်ထားသည်'
    };

    var LEGEND_EN = { occupied: 'Occupied', reserved: 'Reserved', available: 'Free', closed: 'Closed' };

    function say(en, my) {
        return state.lang === 'my' && my ? my : (en || my || '');
    }

    /** A stored slug such as regional_pavilion read out as words, without inventing a label. */
    function human(value) {
        var text = String(value || '').replace(/[_-]+/g, ' ').trim();
        return text ? text.charAt(0).toUpperCase() + text.slice(1) : '';
    }

    function when(iso) {
        var date = new Date(iso);
        return isNaN(date.getTime()) ? '' : date.toLocaleString(state.lang === 'my' ? 'my-MM' : undefined,
            { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    function dayText(iso) {
        var date = new Date(iso);
        return isNaN(date.getTime()) ? '' : date.toLocaleDateString(state.lang === 'my' ? 'my-MM' : undefined,
            { day: 'numeric', month: 'short', year: 'numeric' });
    }

    function clock(iso) {
        var date = new Date(iso);
        return isNaN(date.getTime()) ? '' : date.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit', hour12: false });
    }

    function token() {
        var saved = localStorage.getItem('expo.visitor');
        if (saved) return saved;
        var fresh = '';
        while (fresh.length < 24) fresh += Math.random().toString(36).slice(2);
        fresh = fresh.slice(0, 24).toLowerCase();
        localStorage.setItem('expo.visitor', fresh);
        return fresh;
    }

    var base = {{ Js::from(rtrim(url('/api/v1/expo'), '/')) }};

    function beacon(kind, ids) {
        var body = Object.assign({
            target_kind: kind,
            entry: new URLSearchParams(location.search).get('from') || 'web',
            source: new URLSearchParams(location.search).get('b') || null,
            visitor_token: token()
        }, ids || {});

        (window.Atutu
            ? window.Atutu.request('POST', 'expo/' + EV.slug + '/visit', body)
            : fetch(base + '/' + EV.slug + '/visit', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(body)
            })
        ).catch(function () { /* a lost counter is not worth a broken page */ });
    }

    function chips(host, items, active, choose) {
        fill(host, items.map(function (item) {
            var btn = el('button', 'chip' + (item.value === active ? ' chip--on' : ''), item.label);
            btn.type = 'button';
            btn.addEventListener('click', function () { choose(item.value); });
            return btn;
        }));
    }

    function matches(booth) {
        if (!state.q) return true;
        var needle = state.q.toLowerCase();
        return (booth.code || '').toLowerCase().indexOf(needle) >= 0
            || (booth.exhibitor_name || '').toLowerCase().indexOf(needle) >= 0
            || (booth.zone || '').toLowerCase().indexOf(needle) >= 0;
    }

    function renderHalls() {
        chips('halls', DATA.halls.map(function (hall) {
            return { value: hall.id, label: say(hall.name, hall.name_myanmar) + ' · ' + hall.booths.length };
        }), state.hall, function (value) { state.hall = value; renderHalls(); renderPlan(); });
    }

    function renderPlan() {
        var hall = hallById[state.hall];
        var host = document.getElementById('plan');
        host.textContent = '';

        if (!hall) {
            host.appendChild(el('p', 'empty', say('No floor plan published yet.', 'မြေပုံကို မတင်ရသေးပါ။')));
            return;
        }

        var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('viewBox', '0 0 ' + hall.map_width + ' ' + hall.map_height);
        svg.setAttribute('class', 'floor');
        svg.setAttribute('width', hall.map_width);
        svg.setAttribute('height', hall.map_height);

        if (hall.map_image_url) {
            var image = document.createElementNS('http://www.w3.org/2000/svg', 'image');
            image.setAttribute('href', hall.map_image_url);
            image.setAttribute('x', 0);
            image.setAttribute('y', 0);
            image.setAttribute('width', hall.map_width);
            image.setAttribute('height', hall.map_height);
            image.setAttribute('preserveAspectRatio', 'none');
            svg.appendChild(image);
        }

        hall.booths.forEach(function (booth) {
            var group = document.createElementNS('http://www.w3.org/2000/svg', 'g');
            group.setAttribute('class', 'booth booth--' + booth.status + (matches(booth) ? '' : ' booth--dim'));

            var rect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
            rect.setAttribute('x', booth.x);
            rect.setAttribute('y', booth.y);
            rect.setAttribute('width', Math.max(6, booth.w));
            rect.setAttribute('height', Math.max(6, booth.h));
            rect.setAttribute('rx', 3);
            group.appendChild(rect);

            var label = document.createElementNS('http://www.w3.org/2000/svg', 'text');
            label.setAttribute('x', booth.x + Math.max(6, booth.w) / 2);
            label.setAttribute('y', booth.y + Math.max(6, booth.h) / 2 + 4);
            label.setAttribute('text-anchor', 'middle');
            label.textContent = booth.code;
            group.appendChild(label);

            group.addEventListener('click', function () { openBooth(booth); });
            svg.appendChild(group);
        });

        host.appendChild(svg);
    }

    function openBooth(booth) {
        state.card = ['booth', booth.id];
        var exhibitor = booth.exhibitor_id ? exhibitorById[booth.exhibitor_id] : null;
        var body = document.getElementById('sheet-body');
        body.textContent = '';

        document.getElementById('sheet-title').textContent = exhibitor
            ? say(exhibitor.name, exhibitor.name_myanmar)
            : say('Booth ' + booth.code, 'ဘုတ် ' + booth.code);
        document.getElementById('sheet-sub').textContent = (function () {
            var hall = say(hallById[booth.hall_id].name, hallById[booth.hall_id].name_myanmar);
            var zone = booth.zone && booth.zone !== hallById[booth.hall_id].name ? booth.zone : '';
            return [hall, booth.code, zone].filter(Boolean).join(' · ');
        })();

        var facts = el('dl', 'kv');
        facts.appendChild(el('dt', null, say('Status', 'အခြေအနေ')));
        facts.appendChild(el('dd', null, say(LEGEND_EN[booth.status] || human(booth.status), STATUS_MY[booth.status])));
        if (booth.size_sqm) {
            facts.appendChild(el('dt', null, say('Size', 'အရွယ်အစား')));
            facts.appendChild(el('dd', null, booth.size_sqm + ' m²'));
        }
        if (exhibitor) {
            facts.appendChild(el('dt', null, say('Sector', 'လုပ်ငန်းအုပ်စု')));
            facts.appendChild(el('dd', null, human(exhibitor.sector)));
            facts.appendChild(el('dt', null, say('Country', 'နိုင်ငံ')));
            facts.appendChild(el('dd', null, exhibitor.country));
        }
        body.appendChild(facts);

        if (exhibitor && exhibitor.summary) body.appendChild(el('p', null, exhibitor.summary));

        if (exhibitor && (exhibitor.contact_phone || exhibitor.website)) {
            if (exhibitor.contact_phone) {
                var call = el('a', 'btn', say('Call the stand', 'ဖုန်းဆက်ရန်'));
                call.href = 'tel:' + exhibitor.contact_phone.replace(/[^+\d]/g, '');
                body.appendChild(call);
            }
            if (exhibitor.website) {
                var site = el('a', 'btn btn--ghost', say('Visit their website', 'ဝက်ဘ်ဆိုက်ကြည့်ရန်'));
                site.href = exhibitor.website;
                site.target = '_blank';
                site.rel = 'noopener';
                body.appendChild(site);
            }
        }

        if (!exhibitor) body.appendChild(el('p', 'empty', say('This booth is still open.', 'ဤနေရာ လွတ်နေသေးပါသည်။')));

        showSheet();
        beacon(booth.exhibitor_id ? 'exhibitor' : 'booth', {
            booth_id: booth.id,
            exhibitor_id: booth.exhibitor_id || undefined
        });
    }

    function showSheet() { document.getElementById('sheet').classList.add('sheet--on'); }

    function renderDirectory() {
        var needle = state.q.trim().toLowerCase();
        var rows = DATA.exhibitors.filter(function (item) {
            if (state.sector && item.sector !== state.sector) return false;
            if (state.country && item.country_code !== state.country) return false;
            if (!needle) return true;
            var hay = [item.name, item.name_myanmar, item.code, item.sector, item.country, item.region,
                (item.products || []).map(function (p) { return p.name || p; }).join(' ')].join(' ').toLowerCase();
            return hay.indexOf(needle) >= 0;
        });

        var host = document.getElementById('exhibitors');
        host.textContent = '';

        if (rows.length === 0) {
            host.appendChild(el('p', 'empty', say('Nothing matches that search.', 'ဤရှာဖွေမှုနှင့် ကိုက်ညီသည် မတွေ့ပါ။')));
            return;
        }

        rows.slice(0, 120).forEach(function (item) {
            var row = el('button', 'row');
            row.type = 'button';

            var mark = el('div', 'row__mark');
            if (item.logo_url) {
                var img = el('img');
                img.src = item.logo_url;
                img.alt = '';
                img.loading = 'lazy';
                mark.appendChild(img);
            } else {
                mark.textContent = (item.booths[0] && item.booths[0].code) || item.name.slice(0, 2).toUpperCase();
            }
            row.appendChild(mark);

            var body = el('div', 'row__body');
            body.appendChild(el('p', 'row__title', say(item.name, item.name_myanmar)));
            body.appendChild(el('p', 'row__sub', human(item.sector) + ' · ' + item.country
                + (item.verified ? ' · ' + say('verified', 'အတည်ပြုပြီး') : '')));
            row.appendChild(body);

            if (item.booths.length) row.appendChild(el('span', 'row__tag', item.booths[0].code));

            row.addEventListener('click', function () { openExhibitor(item); });
            host.appendChild(row);
        });
    }

    function openExhibitor(item) {
        state.card = ['exhibitor', item.id];
        var body = document.getElementById('sheet-body');
        body.textContent = '';
        document.getElementById('sheet-title').textContent = say(item.name, item.name_myanmar);
        document.getElementById('sheet-sub').textContent = human(item.sector) + ' · ' + item.country;

        if (item.summary) body.appendChild(el('p', null, say(item.summary, item.name_myanmar)));

        if (item.products && item.products.length) {
            var block = el('div', null);
            block.appendChild(el('h3', null, say('Showing', 'ပြသနေသည်')));
            var list = el('ul');
            item.products.slice(0, 12).forEach(function (product) {
                list.appendChild(el('li', null, typeof product === 'string' ? product : (product.name || '')));
            });
            block.appendChild(list);
            body.appendChild(block);
        }

        if (item.booths.length) {
            var stands = el('div', null);
            stands.appendChild(el('h3', null, say('Where to find them', 'ဘယ်နေရာမှာ တွေ့နိုင်မလဲ')));
            item.booths.forEach(function (booth) {
                var btn = el('button', 'row');
                btn.type = 'button';
                btn.appendChild(el('div', 'row__mark', booth.code));
                var text = el('div', 'row__body');
                text.appendChild(el('p', 'row__title', say(hallById[booth.hall_id] ? hallById[booth.hall_id].name : '', '')));
                text.appendChild(el('p', 'row__sub', booth.kind + (booth.size_sqm ? ' · ' + booth.size_sqm + ' m²' : '')));
                btn.appendChild(text);
                btn.addEventListener('click', function () {
                    state.hall = booth.hall_id;
                    renderHalls();
                    renderPlan();
                    go('map');
                    var pin = boothById[booth.id];
                    if (pin) openBooth(pin);
                });
                stands.appendChild(btn);
            });
            body.appendChild(stands);
        }

        if (item.contact_phone) {
            var call = el('a', 'btn', say('Call', 'ဖုန်းဆက်ရန်'));
            call.href = 'tel:' + item.contact_phone.replace(/[^+\d]/g, '');
            body.appendChild(call);
        }
        if (item.website) {
            var site = el('a', 'btn btn--ghost', say('Website', 'ဝက်ဘ်ဆိုက်'));
            site.href = item.website;
            site.target = '_blank';
            site.rel = 'noopener';
            body.appendChild(site);
        }

        showSheet();
        beacon('exhibitor', { exhibitor_id: item.id });
    }

    function renderSchedule() {
        var groups = {};
        DATA.sessions
            .filter(function (item) { return !state.kind || item.kind === state.kind; })
            .forEach(function (item) {
                var day = item.day || '—';
                (groups[day] = groups[day] || []).push(item);
            });

        var host = document.getElementById('schedule');
        host.textContent = '';

        var days = Object.keys(groups).sort();

        if (days.length === 0) {
            host.appendChild(el('p', 'empty', say('No programme published yet.', 'အစီအစဉ်ကို မတင်ရသေးပါ။')));
            return;
        }

        days.forEach(function (day, index) {
            host.appendChild(el('p', 'day', say('Day ' + (index + 1), 'နေ့ ' + (index + 1)) + ' · ' + day));
            groups[day].forEach(function (item) {
                var row = el('div', 'slot' + (item.live ? ' slot--live' : ''));
                row.appendChild(el('div', 'slot__time', clock(item.starts_at)));
                var body = el('div', null);
                body.appendChild(el('p', 'slot__title', say(item.title, item.title_myanmar) + (item.live ? ' · ' + say('now', 'အခု') : '')));
                body.appendChild(el('p', 'slot__sub', [
                    item.speaker || item.speaker_org,
                    item.room,
                    item.interpretation.length ? say('interpretation: ', '') + item.interpretation.join('/') : '',
                    item.registration_required ? say('registration', 'မှတ်ပုံတင်ရန်လိုအပ်') : ''
                ].filter(Boolean).join(' · ')));
                row.appendChild(body);
                host.appendChild(row);
            });
        });
    }

    function renderNotices() {
        var host = document.getElementById('notices');
        host.textContent = '';

        if (DATA.announcements.length === 0) {
            host.appendChild(el('p', 'empty', say('No notices yet.', 'အသိပေးချက် မရှိသေးပါ။')));
            return;
        }

        DATA.announcements.forEach(function (note) {
            var card = el('article', 'card note' + (note.urgent ? ' note--urgent' : '') + (note.pinned ? ' note--pinned' : ''));
            card.appendChild(el('p', 'badge', (note.pinned ? 'Pinned · ' : '')
                + note.kind + ' · ' + when(note.published_at)));
            card.appendChild(el('h3', null, say(note.title, note.title_myanmar)));
            card.appendChild(el('p', null, say(note.body, note.body_myanmar)));
            host.appendChild(card);
        });
    }

    function renderInfo() {
        var host = document.getElementById('info');
        host.textContent = '';

        function section(title, lines) {
            if (!lines || !lines.length) return;
            var box = el('div', 'sec');
            box.appendChild(el('h3', null, title));
            var list = el('ul');
            lines.forEach(function (line) {
                list.appendChild(el('li', null, typeof line === 'string' ? line : (line.title || line.name || line.body || '')));
            });
            box.appendChild(list);
            host.appendChild(box);
        }

        var place = [EV.venue_name, EV.venue_address, EV.city].filter(Boolean);
        section(say('Venue', 'နေရာ'), place.filter(function (line) {
            return !place.some(function (other) { return other !== line && other.indexOf(line) > -1; });
        }));

        var mapHref = EV.latitude && EV.longitude
            ? 'https://www.google.com/maps/search/?api=1&query='+EV.latitude+','+EV.longitude
            : (EV.venue_name || EV.city)
                ? 'https://www.google.com/maps/search/?api=1&query='+encodeURIComponent([EV.venue_name, EV.city].filter(Boolean).join(', '))
                : '';

        if (mapHref) {
            var pin = el('p');
            var pinLink = el('a', 'btn', say('Open in Maps', 'Maps ထဲမှာ ဖွင့်ရန်'));
            pinLink.href = mapHref;
            pinLink.target = '_blank';
            pinLink.rel = 'noopener';
            pin.appendChild(pinLink);
            host.appendChild(pin);
        }

        section(say('Dates and doors', 'ရက်စွဲနှင့် တံခါးဖွင့်ချိန်'), [
            EV.starts_at && EV.ends_at ? dayText(EV.starts_at) + ' – ' + dayText(EV.ends_at) : '',
            EV.daily_open_time + '–' + EV.daily_close_time,
            say('Day ' + EV.day_number + ' of ' + EV.day_count, 'ရက် ' + EV.day_number + ' / ' + EV.day_count)
        ].filter(Boolean));

        section(say('Entry', 'ဝင်ရောက်ခြင်း'), [EV.entry_note].filter(Boolean));

        section(say('Highlights', 'အဓိက အချက်များ'), (EV.highlights || []).map(function (row) {
            var body = say(row.body, row.body_myanmar);
            return say(row.title, row.title_myanmar) + (body ? ' — ' + body : '');
        }));

        section(say('Getting there', 'လာရောက်နည်း'), (EV.travel || []).map(function (row) {
            return typeof row === 'string' ? row : say(row.title, row.title_myanmar) + ' — ' + say(row.body, row.body_myanmar);
        }));
        section(say('On site', 'ပွဲတော်အတွင်း'), (EV.facilities || []).map(function (row) {
            return typeof row === 'string' ? row : say(row.name || row.title, row.name_myanmar);
        }));
        section(say('Organiser', 'စီစဉ်သူ'), [EV.organizer_name, EV.contact_phone, EV.website].filter(Boolean));

        if ((EV.faq || []).length) {
            var faq = el('div', 'sec');
            faq.appendChild(el('h3', null, say('Questions', 'မေးလေ့ရှိသော မေးခွန်းများ')));
            EV.faq.forEach(function (row) {
                var details = el('details', 'q');
                details.appendChild(el('summary', null, say(row.q, row.q_myanmar)));
                details.appendChild(el('p', null, say(row.a, row.a_myanmar)));
                faq.appendChild(details);
            });
            host.appendChild(faq);
        }
    }

    function go(tab) {
        state.tab = tab;
        Array.prototype.forEach.call(document.querySelectorAll('.tab[data-tab]'), function (button) {
            button.classList.toggle('tab--on', button.dataset.tab === tab);
        });
        Array.prototype.forEach.call(document.querySelectorAll('.panel'), function (panel) {
            panel.classList.toggle('panel--on', panel.id === 'panel-' + tab);
        });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    var TABS = {
        map: ['Floor plan', 'မြေပုံ'],
        dir: ['Exhibitors', 'ပြပွဲဝင်များ'],
        sched: ['Programme', 'အစီအစဉ်'],
        news: ['Notices', 'အသိပေးချက်များ'],
        info: ['Visitor info', 'အချက်အလက်']
    };

    function applyLanguage() {
        document.getElementById('lang').textContent = state.lang === 'my' ? 'EN' : 'မြန်မာ';
        document.getElementById('dir-q').placeholder = say(
            'Search ' + DATA.exhibitors.length + ' exhibitors…',
            'ပြပွဲဝင် ' + DATA.exhibitors.length + ' ခုထဲမှ ရှာရန်…');
        document.getElementById('map-q').placeholder = say('Find a booth or exhibitor…', 'Booth ရှာရန်…');

        Array.prototype.forEach.call(document.querySelectorAll('.tab[data-tab]'), function (button) {
            button.textContent = state.lang === 'my' ? TABS[button.dataset.tab][1] : TABS[button.dataset.tab][0];
        });

        Array.prototype.forEach.call(document.querySelectorAll('#legend span'), function (span) {
            var key = span.getAttribute('data-status');
            if (span.lastChild && span.lastChild.nodeType === 3) {
                span.lastChild.nodeValue = state.lang === 'my' ? (STATUS_MY[key] || key) : LEGEND_EN[key];
            }
        });

        document.getElementById('open-chip').textContent = say(EV.doors_label, EV.doors_label_myanmar);

        // An open sheet is built once on tap, so a language switch has to rebuild it or the
        // visitor keeps reading the other half of the sentence they opened.
        if (state.card && document.getElementById('sheet').classList.contains('sheet--on')) {
            var card = state.card[0] === 'booth' ? boothById[state.card[1]] : exhibitorById[state.card[1]];
            if (card) {
                if (state.card[0] === 'booth') { openBooth(card); } else { openExhibitor(card); }
            }
        }

        renderFilters();
        renderHalls();
        renderPlan();
        renderDirectory();
        renderSchedule();
        renderNotices();
        renderInfo();
    }

    Array.prototype.forEach.call(document.querySelectorAll('.tab[data-tab]'), function (button) {
        button.addEventListener('click', function () { go(button.dataset.tab); });
    });

    document.getElementById('lang').addEventListener('click', function () {
        state.lang = state.lang === 'my' ? 'en' : 'my';
        localStorage.setItem('expo.lang', state.lang);
        applyLanguage();
    });

    function hideSheet() {
        state.card = null;
        document.getElementById('sheet').classList.remove('sheet--on');
    }

    document.getElementById('sheet-close').addEventListener('click', hideSheet);

    document.getElementById('dir-q').addEventListener('input', function (event) {
        state.q = event.target.value;
        renderDirectory();
    });

    document.getElementById('map-q').addEventListener('input', function (event) {
        state.q = event.target.value;
        renderPlan();
    });

    function renderFilters() {
        chips('sectors', [{ value: '', label: say('All sectors', 'အားလုံး') }].concat(DATA.filters.sectors.map(function (sector) {
            return { value: sector, label: sector };
        })), state.sector, function (value) { state.sector = value; renderFilters(); renderDirectory(); });

        chips('countries', [{ value: '', label: say('All countries', 'နိုင်ငံအားလုံး') }].concat(DATA.filters.countries.map(function (row) {
            return { value: row.code, label: row.name + ' (' + row.count + ')' };
        })), state.country, function (value) { state.country = value; renderFilters(); renderDirectory(); });

        chips('kinds', [{ value: '', label: say('Everything', 'အားလုံး') }].concat(
            DATA.sessions.reduce(function (acc, item) {
                if (acc.indexOf(item.kind) < 0) acc.push(item.kind);
                return acc;
            }, []).map(function (kind) { return { value: kind, label: kind }; })
        ), state.kind, function (value) { state.kind = value; renderFilters(); renderSchedule(); });
    }

    applyLanguage();
    beacon('page');

    var wanted = new URLSearchParams(location.search).get('b');

    if (wanted) {
        var code = wanted.toUpperCase();
        var pinned = Object.keys(boothById).map(function (key) { return boothById[key]; })
            .filter(function (booth) { return booth.code.toUpperCase() === code; })[0];

        if (pinned) {
            state.hall = pinned.hall_id;
            renderHalls();
            renderPlan();
            openBooth(pinned);
        }
    }
})();
</script>
</body>
</html>
