@extends('admin.layouts.app')

@section('title', 'Business · '.$business->name)
@section('heading', 'Mini apps')
@section('subheading', $business->name.' · '.$business->categoryLabel().($business->subcategoryLabel() ? ' · '.$business->subcategoryLabel() : '').($business->area ? ' · '.$business->area->name : ''))

@php
    $memberAverage = $reviewStats['average'];
    $photoList = is_array($business->photos) ? $business->photos : [];
    $menuImageList = is_array($business->menu_images) ? $business->menu_images : [];
    $currentHours = is_array($business->opening_hours) ? $business->opening_hours : [];

    $subcategoryMap = [];
    foreach ($taxonomy['categories'] as $taxonomyCategory) {
        $subcategoryMap[$taxonomyCategory['value']] = $taxonomyCategory['subcategories'];
    }

    $areaOptions = $areas->map(fn ($area): array => [
        'value' => (string) $area->id,
        'label' => $area->city ? $area->name.' · '.$area->city : $area->name,
    ])->all();

    $venueOptions = $diningVenues->map(fn ($venue): array => [
        'value' => (string) $venue->id,
        'label' => $venue->name.($venue->city ? ' — '.$venue->city : ''),
    ])->all();
@endphp

@section('content')
    @include('admin.miniapps.partials.tabs')

    @if ($business->trashed())
        <div class="notice" style="margin-bottom: 18px;">
            <strong>Deleted {{ $business->deleted_at?->diffForHumans() }}.</strong>
            The listing is out of the directory and its promotions stay hidden until it is restored.
            <form method="POST" action="{{ route('admin.miniapps.businesses.restore', $business) }}" style="display:inline;">
                @csrf
                <button class="btn btn-sm" type="submit">Restore business</button>
            </form>
        </div>
    @endif

    <div class="stat-grid">
        <div class="stat is-amber">
            <div class="stat-label">Member rating</div>
            <div class="stat-value">{{ $memberAverage === null ? '—' : number_format($memberAverage, 1) }}</div>
            <div class="stat-hint">{{ number_format($reviewStats['visible']) }} of {{ number_format($reviewStats['total']) }} reviews count</div>
        </div>
        <div class="stat {{ $completeness['percent'] >= 70 ? 'is-green' : ($completeness['percent'] >= 35 ? 'is-blue' : 'is-red') }}">
            <div class="stat-label">Profile</div>
            <div class="stat-value">{{ number_format($completeness['percent']) }}%</div>
            <div class="stat-hint">{{ count($completeness['groups']) }} sections reviewed</div>
        </div>
        <div class="stat is-blue">
            <div class="stat-label">Promotions</div>
            <div class="stat-value">{{ number_format($business->promotions->count()) }}</div>
            <div class="stat-hint">{{ number_format($business->promotions->filter(fn ($promotion) => $promotion->is_active)->count()) }} active</div>
        </div>
        <div class="stat is-violet">
            <div class="stat-label">Shop vendors</div>
            <div class="stat-value">{{ number_format($business->vendors->count()) }}</div>
            <div class="stat-hint">Linked storefronts</div>
        </div>
        <div class="stat {{ $business->is_active ? 'is-green' : 'is-gray' }}">
            <div class="stat-label">Visibility</div>
            <div class="stat-value">{{ $business->is_active ? 'Active' : 'Hidden' }}</div>
            <div class="stat-hint">{{ $business->isOpenNow() ? 'Open now' : 'Closed now' }}</div>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                @if ($business->logo_url)
                    <img class="thumb" src="{{ $business->logo_url }}" alt="">
                @else
                    <span class="thumb thumb-fallback" aria-hidden="true">{{ Str::substr($business->name, 0, 1) }}</span>
                @endif
                <div>
                    <div class="profile-name">
                        {{ $business->name }}
                        @if ($business->name_local)
                            <span class="profile-note">{{ $business->name_local }}</span>
                        @endif
                        @if ($business->trashed())
                            <span class="badge is-red">Deleted</span>
                        @elseif ($business->is_active)
                            <span class="badge is-green">Active</span>
                        @else
                            <span class="badge is-gray">Hidden</span>
                        @endif
                        @if ($business->is_featured)
                            <span class="badge is-violet">Featured</span>
                        @endif
                        @if ($business->last_verified_at)
                            <span class="badge is-blue">Checked {{ $business->last_verified_at->format('M Y') }}</span>
                        @endif
                    </div>
                    <div class="profile-sub">{{ $business->address ?: 'No address on file' }}</div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.miniapps.businesses') }}">Back to businesses</a>
                <a class="btn btn-muted" href="{{ route('admin.miniapps.businesses', ['q' => $business->name]) }}">Search matches</a>
                @if (! $business->trashed())
                    <form method="POST" action="{{ route('admin.miniapps.businesses.verify', $business) }}">
                        @csrf
                        <button class="btn" type="submit">Details are current</button>
                    </form>
                    <form method="POST" action="{{ route('admin.miniapps.businesses.destroy', $business) }}" onsubmit="return confirm('Delete this business? Its promotions stay but are hidden until restored.');">
                        @csrf
                        @method('DELETE')
                        <button class="btn btn-danger" type="submit">Delete</button>
                    </form>
                @endif
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Rating on file</div>
                <div class="detail-value">{{ number_format($business->rating, 1) }} / 5 · editorial</div>
            </div>
            <div>
                <div class="detail-label">Created</div>
                <div class="detail-value">{{ $business->created_at?->format('M j, Y H:i') }}</div>
            </div>
            <div>
                <div class="detail-label">Last verified</div>
                <div class="detail-value">{{ $business->last_verified_at?->format('M j, Y H:i') ?? 'Never' }}</div>
            </div>
            <div>
                <div class="detail-label">Source</div>
                <div class="detail-value">
                    @if ($business->source_url)
                        <a href="{{ $business->source_url }}" target="_blank" rel="noopener noreferrer">{{ $business->source_url }}</a>
                    @else
                        Entered in Atutu
                    @endif
                </div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Profile completeness</h2>
            <span class="badge {{ $completeness['percent'] >= 70 ? 'is-green' : ($completeness['percent'] >= 35 ? 'is-amber' : 'is-red') }}">
                {{ number_format($completeness['percent']) }}% filled
            </span>
        </div>
        <div class="panel-body">
            <div class="bar-list">
                @foreach ($completeness['groups'] as $group)
                    <div class="bar-row">
                        <span class="bar-label">{{ $group['label'] }}</span>
                        <div class="bar-track">
                            <div class="bar-fill" style="width: {{ max(2, min(100, $group['percent'])) }}%;"></div>
                        </div>
                        <span class="bar-value">{{ number_format($group['percent']) }}%</span>
                    </div>
                    @if ($group['missing'] !== [])
                        <p class="cell-sub" style="margin: 0 0 8px;">Missing: {{ implode(', ', $group['missing']) }}</p>
                    @endif
                @endforeach
            </div>
            @if ($completeness['percent'] < 100)
                <p class="notice" style="margin-top: 12px;">
                    Rows imported from the OpenStreetMap snapshot start with a name and a pin only, so the gaps above
                    are what an editor still has to confirm before the listing is worth sending a member to.
                </p>
            @endif
        </div>
    </section>

    @if ($business->latitude !== null && $business->longitude !== null)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Pin</h2>
                <span class="cell-sub mono">{{ $business->latitude }}, {{ $business->longitude }}</span>
            </div>
            <div id="business-pin" style="height: 320px;"></div>
            <div class="panel-body">
                <div class="detail-grid">
                    <div>
                        <div class="detail-label">Open in maps</div>
                        <div class="detail-value">
                            <a href="https://www.openstreetmap.org/?mlat={{ $business->latitude }}&amp;mlon={{ $business->longitude }}#map=17/{{ $business->latitude }}/{{ $business->longitude }}"
                               target="_blank" rel="noopener noreferrer">OpenStreetMap</a>
                        </div>
                    </div>
                    <div>
                        <div class="detail-label">Plus code</div>
                        <div class="detail-value mono">{{ $business->plus_code ?: '—' }}</div>
                    </div>
                </div>
            </div>
        </section>
    @endif

    @if (! $business->trashed())
        <form method="POST" action="{{ route('admin.miniapps.businesses.update', $business) }}" id="business-form">
            @csrf
            @method('PATCH')

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Basics</h2>
                    <span class="cell-sub">Where this listing appears in the directory</span>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'name', 'label' => 'Name', 'max' => 160, 'full' => true,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'name_local', 'label' => 'Name in Burmese', 'max' => 160,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'slug', 'label' => 'Slug', 'max' => 180,
                            'help' => 'Leave as is unless the member-facing URL must change.',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'category', 'label' => 'Category', 'type' => 'select',
                            'options' => $taxonomy['categories'],
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'subcategory', 'label' => 'Subcategory', 'type' => 'select',
                            'placeholder' => 'No subcategory',
                            'options' => $subcategoryMap[old('category', $business->category)] ?? [],
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'business_type', 'label' => 'Business type', 'type' => 'select',
                            'placeholder' => 'Not set', 'options' => $taxonomy['business_types'],
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'area_id', 'label' => 'Area', 'type' => 'select',
                            'placeholder' => 'No area', 'options' => $areaOptions,
                            'help' => 'Drives the Nearby and directory filters.',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'established_year', 'label' => 'Established', 'type' => 'number',
                            'min' => 1000, 'max' => (int) date('Y') + 1, 'placeholder' => '1998',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'owner_name', 'label' => 'Owner / contact person', 'max' => 120,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'is_active', 'label' => 'Visible to members', 'type' => 'switch',
                            'help' => 'Hidden listings stay in the database but leave the directory.',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'is_featured', 'label' => 'Featured', 'type' => 'switch',
                            'help' => 'Puts the listing in the highlighted rails.',
                        ]])
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Description</h2>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'description', 'label' => 'What members read', 'type' => 'textarea',
                            'rows' => 5, 'full' => true, 'placeholder' => 'Two or three sentences on what this place is and who it suits.',
                        ]])
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Contact & online</h2>
                    <span class="cell-sub">Only phone, WhatsApp and website are shown as tap targets in the app</span>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'max' => 40, 'placeholder' => '09 7xx xxx xxx',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'secondary_phone', 'label' => 'Secondary phone', 'type' => 'tel', 'max' => 32,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'whatsapp', 'label' => 'WhatsApp', 'type' => 'tel', 'max' => 64,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'line_id', 'label' => 'LINE', 'max' => 64,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'email', 'label' => 'Email', 'type' => 'email', 'max' => 120,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'contact_note', 'label' => 'Contact note', 'max' => 160,
                            'help' => 'E.g. call after 10am for reservations.',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'website_url', 'label' => 'Website', 'max' => 500, 'placeholder' => 'https://…',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'facebook_url', 'label' => 'Facebook', 'max' => 255,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'instagram_url', 'label' => 'Instagram', 'max' => 255,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'tiktok_url', 'label' => 'TikTok', 'max' => 255,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'telegram_url', 'label' => 'Telegram', 'max' => 255,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'video_url', 'label' => 'Video', 'max' => 255,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'virtual_tour_url', 'label' => 'Virtual tour', 'max' => 255,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'booking_url', 'label' => 'External booking link', 'max' => 255,
                            'help' => 'Used only when no dining venue below is linked.',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'menu_url', 'label' => 'External menu link', 'max' => 255,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'order_url', 'label' => 'External order link', 'max' => 255,
                        ]])
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Where it is</h2>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'address', 'label' => 'Address', 'max' => 300, 'full' => true,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'landmark', 'label' => 'Landmark', 'max' => 160,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'plus_code', 'label' => 'Plus code', 'max' => 32,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'latitude', 'label' => 'Latitude', 'max' => 32, 'placeholder' => '16.8409000',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'longitude', 'label' => 'Longitude', 'max' => 32, 'placeholder' => '96.1735000',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'timezone', 'label' => 'Timezone', 'max' => 64,
                            'help' => 'Opening hours are read in this zone.',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'directions_note', 'label' => 'Directions note', 'max' => 255,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'parking_note', 'label' => 'Parking note', 'max' => 255,
                        ]])
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Opening hours</h2>
                    <span class="badge {{ $business->isOpenNow() ? 'is-green' : 'is-gray' }}">{{ $business->hoursStatus()['label'] }}</span>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        @foreach ($taxonomy['opening_hours']['days'] as $day)
                            @include('admin.miniapps.partials.business-field', ['field' => [
                                'name' => 'opening_hours['.$day['value'].']',
                                'value' => $currentHours[$day['value']] ?? null,
                                'label' => $day['label'],
                                'placeholder' => '09:00-21:00',
                                'max' => 60,
                            ]])
                        @endforeach
                        <div class="field full">
                            <p class="field-help">
                                Accepts ranges and lists
                                (<span class="mono">{{ implode(', ', $taxonomy['opening_hours']['examples']) }}</span>),
                                or leave a day blank to hide it.
                            </p>
                        </div>
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'hours_note', 'label' => 'Hours note', 'max' => 160, 'full' => true,
                            'help' => 'Shown under the hours table in the app.',
                        ]])
                    </div>

                    <table class="table" style="margin-top: 14px;">
                        <thead>
                            <tr>
                                <th>Day</th>
                                <th>Hours</th>
                                <th>Flags</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($business->weeklyHours() as $row)
                                <tr>
                                    <td>
                                        <div class="cell-main">{{ $row['label'] }}{{ $row['is_today'] ? ' · Today' : '' }}</div>
                                        <div class="cell-sub mono">{{ $row['date'] }}</div>
                                    </td>
                                    <td class="cell-sub {{ $row['is_closed'] ? 'muted' : '' }}">{{ $row['display'] }}</td>
                                    <td>
                                        @if ($row['is_special'])
                                            <span class="badge is-amber">Special</span>
                                        @endif
                                        @if ($row['is_open_24h'])
                                            <span class="badge is-blue">24h</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>

                    @if (is_array($business->special_hours) && $business->special_hours !== [])
                        <div class="detail-label" style="margin-top: 14px;">Special hours (dated overrides)</div>
                        <pre class="mono" style="white-space: pre-wrap; margin: 6px 0 0;">{{ json_encode($business->special_hours, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                        <p class="cell-sub">Written by the hours importer; edit these on the business record itself.</p>
                    @endif
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Money</h2>
                    <span class="cell-sub">Amounts are stored in the selected currency</span>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'price_level', 'label' => 'Price level', 'type' => 'select',
                            'options' => [
                                ['value' => '1', 'label' => '$ · Budget'],
                                ['value' => '2', 'label' => '$$ · Mid-range'],
                                ['value' => '3', 'label' => '$$$ · Upscale'],
                                ['value' => '4', 'label' => '$$$$ · Premium'],
                            ],
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'currency', 'label' => 'Currency', 'type' => 'select',
                            'options' => $taxonomy['currencies'],
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'price_range_min', 'label' => 'Price from', 'type' => 'number', 'min' => 0,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'price_range_max', 'label' => 'Price to', 'type' => 'number', 'min' => 0,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'average_cost', 'label' => 'Average spend per person', 'type' => 'number', 'min' => 0,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'price_note', 'label' => 'Price note', 'max' => 160,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'payment_methods', 'label' => 'Payment methods', 'type' => 'checkboxes',
                            'options' => $taxonomy['payment_methods'],
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'payment_note', 'label' => 'Payment note', 'max' => 255,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'cancellation_policy', 'label' => 'Cancellation policy', 'max' => 255, 'full' => true,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'rating', 'label' => 'Rating on file', 'type' => 'number',
                            'step' => 0.1, 'min' => 0, 'max' => 5,
                            'help' => 'Editorial score. Once members review the business their average is shown instead.',
                        ]])
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Venue & policies</h2>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'dining_venue_id', 'label' => 'Table booking venue', 'type' => 'select',
                            'placeholder' => 'No table booking', 'options' => $venueOptions,
                            'help' => 'Only a published dining venue can take reservations.',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'seating_capacity', 'label' => 'Seating capacity', 'type' => 'number', 'min' => 0, 'max' => 32767,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'rooms_count', 'label' => 'Rooms', 'type' => 'number', 'min' => 0, 'max' => 32767,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'check_in_time', 'label' => 'Check-in', 'type' => 'time',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'check_out_time', 'label' => 'Check-out', 'type' => 'time',
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'dress_code', 'label' => 'Dress code', 'type' => 'select',
                            'placeholder' => 'Not set', 'options' => $taxonomy['dress_codes'],
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'noise_level', 'label' => 'Noise level', 'type' => 'select',
                            'placeholder' => 'Not set', 'options' => $taxonomy['noise_levels'],
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'smoking_policy', 'label' => 'Smoking', 'type' => 'select',
                            'placeholder' => 'Not set', 'options' => $taxonomy['smoking_policies'],
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'pet_policy', 'label' => 'Pets', 'type' => 'select',
                            'placeholder' => 'Not set', 'options' => $taxonomy['pet_policies'],
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'languages', 'label' => 'Spoken languages', 'type' => 'checkboxes',
                            'options' => $taxonomy['languages'],
                        ]])
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Highlights & tags</h2>
                    <span class="cell-sub">One entry per line</span>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'amenities', 'label' => 'Amenities', 'type' => 'checkboxes',
                            'options' => $taxonomy['amenities'],
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'tags', 'label' => 'Tags', 'type' => 'list', 'rows' => 3,
                            'help' => 'Suggested: '.implode(', ', $taxonomy['suggested_tags']),
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'services', 'label' => 'Services', 'type' => 'list', 'rows' => 3,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'highlights', 'label' => 'Highlights', 'type' => 'list', 'rows' => 3,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'awards', 'label' => 'Awards', 'type' => 'list', 'rows' => 2,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'certifications', 'label' => 'Certifications', 'type' => 'list', 'rows' => 2,
                        ]])
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Photos</h2>
                    <span class="cell-sub">One URL per line · served as-is, so host them on a public CDN</span>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'logo_url', 'label' => 'Logo URL', 'max' => 500,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'cover_url', 'label' => 'Cover URL', 'max' => 500,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'photos', 'label' => 'Gallery', 'type' => 'list', 'rows' => 4,
                        ]])
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'menu_images', 'label' => 'Menu images', 'type' => 'list', 'rows' => 4,
                        ]])
                    </div>

                    @if ($business->cover_url || $photoList !== [] || $menuImageList !== [])
                        <div class="detail-label" style="margin-top: 14px;">Currently saved</div>
                        <div class="media-input" style="margin-top: 6px;">
                            @if ($business->cover_url)
                                <a href="{{ $business->cover_url }}" target="_blank" rel="noopener noreferrer" title="Cover">
                                    <img class="thumb thumb-lg" src="{{ $business->cover_url }}" alt="">
                                </a>
                            @endif
                            @foreach ($photoList as $photo)
                                <a href="{{ $photo }}" target="_blank" rel="noopener noreferrer">
                                    <img class="thumb" src="{{ $photo }}" alt="">
                                </a>
                            @endforeach
                            @foreach ($menuImageList as $image)
                                <a href="{{ $image }}" target="_blank" rel="noopener noreferrer" title="Menu">
                                    <img class="thumb thumb-sm" src="{{ $image }}" alt="">
                                </a>
                            @endforeach
                        </div>
                    @else
                        <p class="notice" style="margin-top: 12px;">No cover, gallery or menu images yet — a listing with a photo is the single biggest lift this profile can get.</p>
                    @endif
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Provenance</h2>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        @include('admin.miniapps.partials.business-field', ['field' => [
                            'name' => 'source_url', 'label' => 'Where this data came from', 'max' => 255, 'full' => true,
                            'help' => 'Attribution travels with the row — keep it for anything imported from OpenStreetMap.',
                        ]])
                    </div>
                </div>
            </section>

            <div class="panel" style="padding: 0;">
                <div class="panel-foot">
                    <button class="btn" type="submit">Save business</button>
                    <a class="btn btn-muted" href="{{ route('admin.miniapps.businesses.show', $business) }}">Discard changes</a>
                    <span class="cell-sub">Every field on this page saves together.</span>
                </div>
            </div>
        </form>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">What members can do here</h2>
            <span class="cell-sub">Wired to Atutu services, not to an outside link</span>
        </div>
        <div class="panel-body">
            <div class="detail-grid">
                <div>
                    <div class="detail-label">Book a table</div>
                    <div class="detail-value">
                        @if ($business->diningVenue && $business->diningVenue->isPublished())
                            <span class="badge is-green">In-app · {{ $business->diningVenue->name }}</span>
                        @else
                            <span class="badge is-gray">No dining venue linked</span>
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Browse the menu</div>
                    <div class="detail-value">
                        @php($restaurant = $business->restaurantVendor())
                        @if ($restaurant)
                            <span class="badge is-green">In-app · <a href="{{ route('admin.vendors.show', $restaurant) }}">{{ $restaurant->name }}</a></span>
                        @else
                            <span class="badge is-gray">No restaurant vendor linked</span>
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Order online</div>
                    <div class="detail-value">
                        @if ($restaurant?->canAcceptOrders())
                            <span class="badge is-green">Kitchen accepting orders</span>
                        @else
                            <span class="badge is-gray">Not accepting orders</span>
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Social</div>
                    <div class="detail-value">
                        @forelse ($business->socialLinks() as $link)
                            <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer">{{ $link['label'] }}</a>@if (! $loop->last) · @endif
                        @empty
                            —
                        @endforelse
                    </div>
                </div>
                @if ($business->highlightList() !== [])
                    <div>
                        <div class="detail-label">Highlights shown</div>
                        <div class="detail-value">
                            @foreach ($business->highlightList() as $highlight)
                                <span class="badge is-gray">{{ $highlight }}</span>
                            @endforeach
                        </div>
                    </div>
                @endif
                <div>
                    <div class="detail-label">Today</div>
                    <div class="detail-value">{{ $business->todayHours() ?? 'No hours listed' }}</div>
                </div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Member reviews</h2>
            <span class="badge is-gray">{{ number_format($reviewStats['visible']) }} visible</span>
            @if ($reviewStats['hidden'] > 0)
                <span class="badge is-red">{{ number_format($reviewStats['hidden']) }} hidden</span>
            @endif
        </div>
        @if ($reviewStats['visible'] > 0)
            <div class="panel-body">
                <div class="bar-list">
                    @foreach ([5, 4, 3, 2, 1] as $star)
                        @php($stars = $reviewStats['breakdown'][$star])
                        <div class="bar-row">
                            <span class="bar-label">{{ $star }} star{{ $stars === 1 ? '' : 's' }}</span>
                            <div class="bar-track">
                                <div class="bar-fill" style="width: {{ max(2, (int) round($stars / $reviewStats['visible'] * 100)) }}%;"></div>
                            </div>
                            <span class="bar-value">{{ number_format($stars) }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reviewer</th>
                        <th>Review</th>
                        <th>Stars</th>
                        <th>Status</th>
                        <th>Moderation</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reviews as $review)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $review->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub">{{ $review->created_at?->format('M j, Y') }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $review->comment ?: '— no comment —' }}</div>
                                @if ($review->isHidden())
                                    <div class="cell-sub">
                                        Pulled {{ $review->hidden_at?->format('M j, Y') }}
                                        by {{ $review->moderator?->displayName() ?? 'an admin' }}
                                        @if ($review->hidden_reason)
                                            · {{ $review->hidden_reason }}
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $review->rating }} / 5</td>
                            <td>
                                @if ($review->isHidden())
                                    <span class="badge is-red">Hidden</span>
                                @else
                                    <span class="badge is-green">Live</span>
                                @endif
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.miniapps.businesses.reviews.moderate', [$business, $review]) }}">
                                    @csrf
                                    @if ($review->isHidden())
                                        <input type="hidden" name="action" value="restore">
                                        <button class="btn btn-sm" type="submit">Restore</button>
                                    @else
                                        <div class="media-input">
                                            <input class="input" type="text" name="reason" maxlength="255"
                                                   placeholder="Why it is being pulled" required>
                                            <input type="hidden" name="action" value="hide">
                                            <button class="btn btn-sm btn-danger" type="submit">Hide</button>
                                        </div>
                                    @endif
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No member has reviewed this business yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($reviewStats['total'] >= 100)
            <div class="panel-body">
                <p class="cell-sub">Showing the 100 newest of {{ number_format($reviewStats['total']) }} reviews.</p>
            </div>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Promotions</h2>
            <span class="badge is-gray">{{ number_format($business->promotions->count()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Promotion</th>
                        <th>Code</th>
                        <th>Window</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($business->promotions as $promotion)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $promotion->title }}</div>
                                <div class="cell-sub">{{ $promotion->discount_label ?: '—' }}</div>
                            </td>
                            <td class="cell-sub mono">{{ $promotion->code ?: '—' }}</td>
                            <td class="cell-sub">
                                {{ $promotion->starts_at?->format('M j, Y') ?? 'Any time' }}
                                –
                                {{ $promotion->ends_at?->format('M j, Y') ?? 'No end' }}
                            </td>
                            <td>
                                @if (! $promotion->is_active)
                                    <span class="badge is-gray">Paused</span>
                                @elseif ($promotion->ends_at !== null && $promotion->ends_at->isPast())
                                    <span class="badge is-red">Expired</span>
                                @elseif ($promotion->starts_at !== null && $promotion->starts_at->isFuture())
                                    <span class="badge is-amber">Scheduled</span>
                                @else
                                    <span class="badge is-green">Active</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No promotions for this business.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Shop vendors</h2>
            <span class="badge is-gray">{{ number_format($business->vendors->count()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Vendor</th>
                        <th>Phone</th>
                        <th>City</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($business->vendors as $vendor)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.vendors.show', $vendor) }}">{{ $vendor->name }}</a></div>
                                <div class="cell-sub mono">{{ $vendor->slug }}</div>
                            </td>
                            <td class="cell-sub">{{ $vendor->phone ?: '—' }}</td>
                            <td class="cell-sub">{{ $vendor->city ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="empty">No linked shop vendors.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($business->latitude !== null && $business->longitude !== null)
        {{-- Vendored so the default marker PNGs below leaflet.css resolve from the
             same origin; a CDN leaflet.js would fetch them from unpkg instead. --}}
        <link rel="stylesheet" href="{{ asset('web/vendor/leaflet/leaflet.css') }}?v=1.9.4">
        <script src="{{ asset('web/vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
        <script src="{{ asset('web/map-basemap.js') }}?v={{ filemtime(public_path('web/map-basemap.js')) }}"></script>
        <script>
            (function () {
                const target = document.getElementById('business-pin');
                if (!target) return;

                if (typeof L === 'undefined' || !window.AtutuMapBasemap) {
                    target.innerHTML = '<div class="empty" style="padding: 24px;">Map tiles could not be loaded.</div>';
                    return;
                }

                const map = L.map('business-pin', { scrollWheelZoom: false });

                AtutuMapBasemap.addBasemap(map, target, {
                    url: @json(config('atutu.taxi.map.tile_url')),
                    maxZoom: {{ (int) config('atutu.taxi.map.max_zoom', 19) }},
                    attribution: @json(config('atutu.taxi.map.tile_attribution')),
                    fallback: @json(config('atutu.taxi.map.tile_fallback_url', '')),
                    fallbackAttribution: @json(config('atutu.taxi.map.tile_fallback_attribution', '')),
                });

                const pin = [{{ (float) $business->latitude }}, {{ (float) $business->longitude }}];

                L.marker(pin).addTo(map).bindPopup(@json($business->name));
                map.setView(pin, 15);
            })();
        </script>
    @endif

    <script>
        (function () {
            const category = document.getElementById('business-category');
            const subcategory = document.getElementById('business-subcategory');
            if (!category || !subcategory) return;

            const subcategories = @json($subcategoryMap);

            category.addEventListener('change', function () {
                const previous = subcategory.value;
                subcategory.innerHTML = '<option value="">No subcategory</option>';

                (subcategories[category.value] || []).forEach(function (option) {
                    const element = document.createElement('option');
                    element.value = option.value;
                    element.textContent = option.label;
                    element.selected = option.value === previous;
                    subcategory.appendChild(element);
                });
            });
        })();
    </script>
@endsection
