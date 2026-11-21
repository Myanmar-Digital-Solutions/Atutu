@extends('admin.layouts.app')

@section('title', 'Business · '.$business->name)
@section('heading', 'Mini apps')
@section('subheading', $business->name.' · '.$business->categoryLabel().($business->subcategoryLabel() ? ' · '.$business->subcategoryLabel() : '').($business->area ? ' · '.$business->area->name : ''))

@section('content')
    @include('admin.miniapps.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <div class="stat-label">Rating</div>
            <div class="stat-value">{{ number_format($business->rating, 1) }}</div>
            <div class="stat-hint">Price level {{ str_repeat('$', max(1, (int) $business->price_level)) }}</div>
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
                @endif
                <div>
                    <div class="profile-name">
                        {{ $business->name }}
                        @if ($business->is_active)
                            <span class="badge is-green">Active</span>
                        @else
                            <span class="badge is-gray">Hidden</span>
                        @endif
                        @if ($business->is_featured)
                            <span class="badge is-violet">Featured</span>
                        @endif
                    </div>
                    <div class="profile-sub">{{ $business->address ?: 'No address on file' }}</div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.miniapps.businesses') }}">Back to businesses</a>
                <form method="POST" action="{{ route('admin.miniapps.businesses.toggle', $business) }}">
                    @csrf
                    <input type="hidden" name="field" value="active">
                    <button class="btn" type="submit">{{ $business->is_active ? 'Hide business' : 'Show business' }}</button>
                </form>
                <form method="POST" action="{{ route('admin.miniapps.businesses.toggle', $business) }}">
                    @csrf
                    <input type="hidden" name="field" value="featured">
                    <button class="btn" type="submit">{{ $business->is_featured ? 'Unfeature' : 'Feature' }}</button>
                </form>
                <form method="POST" action="{{ route('admin.miniapps.businesses.venue', $business) }}">
                    @csrf
                    <select class="select" name="dining_venue_id" aria-label="Dining venue">
                        <option value="">No table booking</option>
                        @foreach ($diningVenues as $venue)
                            <option value="{{ $venue->id }}" @selected($business->dining_venue_id === $venue->id)>{{ $venue->name }} — {{ $venue->city }}</option>
                        @endforeach
                    </select>
                    <button class="btn" type="submit">Link venue</button>
                </form>
                <form method="POST" action="{{ route('admin.miniapps.businesses.destroy', $business) }}" onsubmit="return confirm('Delete this business? Its promotions stay but are hidden until restored.');">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-danger" type="submit">Delete</button>
                </form>
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Category</div>
                <div class="detail-value">{{ $business->categoryLabel() }}</div>
            </div>
            <div>
                <div class="detail-label">Subcategory</div>
                <div class="detail-value">{{ $business->subcategoryLabel() ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Business type</div>
                <div class="detail-value">{{ $business->businessTypeLabel() ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Area</div>
                <div class="detail-value">{{ $business->area?->name ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Phone</div>
                <div class="detail-value">{{ $business->phone ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Rating</div>
                <div class="detail-value">{{ number_format($business->rating, 1) }} / 5</div>
            </div>
            <div>
                <div class="detail-label">Price level</div>
                <div class="detail-value">{{ str_repeat('$', max(1, (int) $business->price_level)) }}</div>
            </div>
            <div>
                <div class="detail-label">Price range</div>
                <div class="detail-value">{{ $business->priceRangeLabel() ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Established</div>
                <div class="detail-value">{{ $business->established_year ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Today</div>
                <div class="detail-value">{{ $business->todayHours() ?? 'No hours listed' }}</div>
            </div>
            <div>
                <div class="detail-label">Open now</div>
                <div class="detail-value">{{ $business->hoursStatus()['label'] }}</div>
            </div>
            <div>
                <div class="detail-label">Timezone</div>
                <div class="detail-value mono">{{ $business->hoursStatus()['timezone'] }}</div>
            </div>
            <div>
                <div class="detail-label">Hours note</div>
                <div class="detail-value">{{ $business->hours_note ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Coordinates</div>
                <div class="detail-value mono">
                    {{ $business->latitude !== null && $business->longitude !== null ? $business->latitude.', '.$business->longitude : '—' }}
                </div>
            </div>
            <div>
                <div class="detail-label">Slug</div>
                <div class="detail-value mono">{{ $business->slug }}</div>
            </div>
            <div>
                <div class="detail-label">Created</div>
                <div class="detail-value">{{ $business->created_at?->format('M j, Y H:i') }}</div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Contact & online</h2>
        </div>
        <div class="panel-body">
            <div class="detail-grid">
                <div>
                    <div class="detail-label">Email</div>
                    <div class="detail-value">{{ $business->email ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Secondary phone</div>
                    <div class="detail-value">{{ $business->secondary_phone ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">WhatsApp</div>
                    <div class="detail-value">{{ $business->whatsapp ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">LINE</div>
                    <div class="detail-value">{{ $business->line_id ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Contact note</div>
                    <div class="detail-value">{{ $business->contact_note ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Book</div>
                    <div class="detail-value">
                        @if ($business->diningVenue && $business->diningVenue->isPublished())
                            <span class="badge is-green">In-app · {{ $business->diningVenue->name }}</span>
                        @else
                            <span class="badge is-gray">No dining venue linked</span>
                        @endif
                        @if ($business->booking_url)
                            <div class="muted small">Stored link (not shown to members): {{ $business->booking_url }}</div>
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Menu</div>
                    <div class="detail-value">
                        @php($restaurant = $business->restaurantVendor())
                        @if ($restaurant)
                            <span class="badge is-green">In-app · <a href="{{ route('admin.vendors.show', $restaurant) }}">{{ $restaurant->name }}</a></span>
                        @else
                            <span class="badge is-gray">No restaurant vendor linked</span>
                        @endif
                        @if ($business->menu_url)
                            <div class="muted small">Stored link (not shown to members): {{ $business->menu_url }}</div>
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Order online</div>
                    <div class="detail-value">
                        @if ($restaurant?->canAcceptOrders())
                            <span class="badge is-green">In-app kitchen · accepting orders</span>
                        @else
                            <span class="badge is-gray">Not accepting orders</span>
                        @endif
                        @if ($business->order_url)
                            <div class="muted small">Stored link (not shown to members): {{ $business->order_url }}</div>
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Video</div>
                    <div class="detail-value">
                        @if ($business->video_url)
                            <a href="{{ $business->video_url }}" target="_blank" rel="noopener noreferrer">{{ $business->video_url }}</a>
                        @else
                            —
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Virtual tour</div>
                    <div class="detail-value">
                        @if ($business->virtual_tour_url)
                            <a href="{{ $business->virtual_tour_url }}" target="_blank" rel="noopener noreferrer">{{ $business->virtual_tour_url }}</a>
                        @else
                            —
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Website</div>
                    <div class="detail-value">
                        @if ($business->website_url)
                            <a href="{{ $business->website_url }}" target="_blank" rel="noopener noreferrer">{{ $business->website_url }}</a>
                        @else
                            —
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
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Venue & policies</h2>
        </div>
        <div class="panel-body">
            <div class="detail-grid">
                <div>
                    <div class="detail-label">Landmark</div>
                    <div class="detail-value">{{ $business->landmark ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Plus code</div>
                    <div class="detail-value mono">{{ $business->plus_code ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Directions note</div>
                    <div class="detail-value">{{ $business->directions_note ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Parking note</div>
                    <div class="detail-value">{{ $business->parking_note ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Seating capacity</div>
                    <div class="detail-value">{{ $business->seating_capacity !== null ? number_format($business->seating_capacity) : '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Rooms</div>
                    <div class="detail-value">{{ $business->rooms_count !== null ? number_format($business->rooms_count) : '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Check-in / out</div>
                    <div class="detail-value">{{ $business->checkInOutLabel() ?? '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Average cost</div>
                    <div class="detail-value">{{ $business->averageCostLabel() ?? '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Price note</div>
                    <div class="detail-value">{{ $business->price_note ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Payment note</div>
                    <div class="detail-value">{{ $business->payment_note ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Cancellation policy</div>
                    <div class="detail-value">{{ $business->cancellation_policy ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Dress code</div>
                    <div class="detail-value">{{ $business->dressCodeLabel() ?? '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Noise level</div>
                    <div class="detail-value">{{ $business->noiseLevelLabel() ?? '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Smoking</div>
                    <div class="detail-value">{{ $business->smokingPolicyLabel() ?? '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Pets</div>
                    <div class="detail-value">{{ $business->petPolicyLabel() ?? '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Owner</div>
                    <div class="detail-value">{{ $business->owner_name ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Source</div>
                    <div class="detail-value">
                        @if ($business->source_url)
                            <a href="{{ $business->source_url }}" target="_blank" rel="noopener noreferrer">{{ $business->source_url }}</a>
                        @else
                            —
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Last verified</div>
                    <div class="detail-value">{{ $business->last_verified_at?->format('M j, Y H:i') ?? '—' }}</div>
                </div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Highlights & recognition</h2>
        </div>
        <div class="panel-body">
            <div class="detail-grid">
                <div>
                    <div class="detail-label">Highlights</div>
                    <div class="detail-value">
                        @forelse ($business->highlightList() as $highlight)
                            <span class="badge is-gray">{{ $highlight }}</span>
                        @empty
                            —
                        @endforelse
                    </div>
                </div>
                <div>
                    <div class="detail-label">Languages</div>
                    <div class="detail-value">{{ $business->languageLabels() ? implode(', ', $business->languageLabels()) : '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Awards</div>
                    <div class="detail-value">{{ $business->awardList() ? implode(', ', $business->awardList()) : '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Certifications</div>
                    <div class="detail-value">{{ $business->certificationList() ? implode(', ', $business->certificationList()) : '—' }}</div>
                </div>
            </div>
            @if (is_array($business->menu_images) && $business->menu_images !== [])
                <div class="detail-label" style="margin-top: 14px;">Menu images</div>
                <div style="display: flex; flex-wrap: wrap; gap: 10px; margin-top: 6px;">
                    @foreach ($business->menu_images as $image)
                        <img class="thumb" src="{{ $image }}" alt="">
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Opening hours</h2>
            <span class="badge {{ $business->isOpenNow() ? 'is-green' : 'is-gray' }}">{{ $business->hoursStatus()['label'] }}</span>
        </div>
        <div class="panel-body">
            <table class="table">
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
            @if ($business->hours_note)
                <p class="cell-sub" style="margin-top: 10px;">{{ $business->hours_note }}</p>
            @endif
            @if (is_array($business->special_hours) && $business->special_hours !== [])
                <div class="detail-label" style="margin-top: 14px;">Special hours</div>
                <pre class="mono" style="white-space: pre-wrap; margin: 6px 0 0;">{{ json_encode($business->special_hours, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
            @endif
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Details</h2>
        </div>
        <div class="panel-body">
            <div class="detail-grid">
                <div>
                    <div class="detail-label">Amenities</div>
                    <div class="detail-value">{{ $business->amenityLabels() ? implode(', ', $business->amenityLabels()) : '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Payment methods</div>
                    <div class="detail-value">{{ $business->paymentMethodLabels() ? implode(', ', $business->paymentMethodLabels()) : '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Tags</div>
                    <div class="detail-value">{{ $business->tagLabels() ? implode(', ', $business->tagLabels()) : '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Services</div>
                    <div class="detail-value">{{ $business->serviceLabels() ? implode(', ', $business->serviceLabels()) : '—' }}</div>
                </div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Description</h2>
        </div>
        <div class="panel-body">
            <p style="white-space: pre-wrap; margin: 0;">{{ $business->description ?: 'No description.' }}</p>
        </div>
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
@endsection
