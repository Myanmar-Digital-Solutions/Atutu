<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Dining\Models\DiningVenue;
use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusinessReview;
use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\MiniApps\Services\MiniAppAccentService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminMiniAppsController extends Controller
{
    use InteractsWithAdminPanel;

    /**
     * Columns stored as arrays but edited one entry per line.
     *
     * @var list<string>
     */
    private const BUSINESS_LINE_LIST_FIELDS = [
        'photos', 'menu_images', 'tags', 'services', 'highlights', 'awards', 'certifications',
    ];

    /**
     * The fields that make a listing worth opening, grouped the way the detail page
     * groups them so a low score points at a panel an admin can actually fix.
     *
     * @var array<string, array<string, string>>
     */
    private const BUSINESS_PROFILE_GROUPS = [
        'Identity' => [
            'description' => 'Description',
            'business_type' => 'Business type',
            'established_year' => 'Established',
            'owner_name' => 'Owner',
        ],
        'Contact' => [
            'phone' => 'Phone',
            'email' => 'Email',
            'website_url' => 'Website',
            'whatsapp' => 'WhatsApp',
            'facebook_url' => 'Facebook',
        ],
        'Location' => [
            'address' => 'Address',
            'landmark' => 'Landmark',
            'plus_code' => 'Plus code',
            'directions_note' => 'Directions',
            'parking_note' => 'Parking',
        ],
        'Hours' => [
            'opening_hours' => 'Opening hours',
            'hours_note' => 'Hours note',
        ],
        'Media' => [
            'logo_url' => 'Logo',
            'cover_url' => 'Cover photo',
            'photos' => 'Photos',
        ],
        'Pricing' => [
            'price_range_min' => 'Price range',
            'average_cost' => 'Average cost',
            'price_note' => 'Price note',
            'payment_methods' => 'Payment methods',
        ],
        'Policies' => [
            'dress_code' => 'Dress code',
            'noise_level' => 'Noise level',
            'smoking_policy' => 'Smoking',
            'pet_policy' => 'Pets',
            'languages' => 'Languages',
        ],
        'Appeal' => [
            'highlights' => 'Highlights',
            'amenities' => 'Amenities',
            'tags' => 'Tags',
            'services' => 'Services',
        ],
        'Trust' => [
            'source_url' => 'Source',
            'last_verified_at' => 'Last verified',
            'awards' => 'Awards',
            'certifications' => 'Certifications',
        ],
    ];

    public function index(Request $request): View
    {
        $stats = [
            'apps' => MiniApp::query()->count(),
            'active_apps' => MiniApp::query()->where('is_active', true)->count(),
            'businesses' => Business::query()->count(),
            'active_businesses' => Business::query()->where('is_active', true)->count(),
            'featured_businesses' => Business::query()->where('is_featured', true)->count(),
            'areas' => Area::query()->count(),
            'promotions' => Promotion::query()->count(),
            'active_promotions' => Promotion::query()->active()->count(),
            'bus_routes' => BusRoute::query()->count(),
        ];

        $series = $this->dailySeries($request, 'businesses', 'created_at', 'COUNT(*)', 14);

        $recentBusinesses = Business::query()
            ->with('area')
            ->withCount('promotions')
            ->latest('id')
            ->limit(6)
            ->get();

        $recentPromotions = Promotion::query()
            ->with('business')
            ->latest('id')
            ->limit(6)
            ->get();

        $categoryRows = Business::query()
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $categoryItems = collect(Business::CATEGORIES)
            ->map(fn (string $category) => [
                'label' => ucfirst($category),
                'value' => (int) ($categoryRows[$category] ?? 0),
            ])
            ->filter(fn (array $item) => $item['value'] > 0)
            ->sortByDesc('value')
            ->values();

        return view('admin.miniapps.index', compact(
            'stats',
            'series',
            'recentBusinesses',
            'recentPromotions',
            'categoryItems',
        ));
    }

    public function apps(Request $request, MiniAppAccentService $accents): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $editing = null;

        if (! in_array($state, ['all', 'active', 'hidden'], true)) {
            $state = 'all';
        }

        if ($request->filled('edit')) {
            $editing = MiniApp::query()->find($request->integer('edit'));
        }

        $apps = MiniApp::query()
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            })
            ->when($state === 'active', fn (Builder $query) => $query->where('is_active', true))
            ->when($state === 'hidden', fn (Builder $query) => $query->where('is_active', false))
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $launcherApps = MiniApp::query()
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $stats = [
            'total' => MiniApp::query()->count(),
            'active' => MiniApp::query()->where('is_active', true)->count(),
            'hidden' => MiniApp::query()->where('is_active', false)->count(),
        ];

        return view('admin.miniapps.apps', compact(
            'apps',
            'editing',
            'search',
            'state',
            'stats',
            'launcherApps',
        ) + [
            'pinnedColor' => $editing !== null ? $accents->pinned($editing->slug) : null,
            'freeColors' => $accents->freeColors($editing?->id),
        ]);
    }

    public function storeApp(Request $request, MiniAppAccentService $accents, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:80', 'alpha_dash', Rule::unique('mini_apps', 'slug')],
            'description' => ['nullable', 'string', 'max:300'],
            'icon' => ['nullable', 'string', 'max:60'],
            'color' => ['nullable', 'string', 'max:9'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['slug'] = ($validated['slug'] ?? '') ?: $this->uniqueSlug(MiniApp::class, $validated['name']);
        $validated['icon'] = ($validated['icon'] ?? '') ?: 'apps';
        $validated['color'] = $accents->assign($validated['slug'], $validated['color'] ?? null);
        $validated['position'] = (int) ($validated['position'] ?? 0);
        $validated['is_active'] = $request->boolean('is_active');

        $app = MiniApp::query()->create($validated);

        $audit->log('admin.mini_app_created', $request->user(), $app, ['slug' => $app->slug]);

        return redirect()
            ->route('admin.miniapps.apps')
            ->with('status', 'Mini app "'.$app->name.'" created.');
    }

    public function updateApp(Request $request, MiniApp $app, MiniAppAccentService $accents, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:80', 'alpha_dash', Rule::unique('mini_apps', 'slug')->ignore($app->id)],
            'description' => ['nullable', 'string', 'max:300'],
            'icon' => ['nullable', 'string', 'max:60'],
            'color' => ['nullable', 'string', 'max:9'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['slug'] = ($validated['slug'] ?? '') ?: $this->uniqueSlug(MiniApp::class, $validated['name'], $app->id);
        $validated['icon'] = ($validated['icon'] ?? '') ?: 'apps';
        $validated['color'] = $accents->assign($validated['slug'], $validated['color'] ?? null, $app->id);
        $validated['position'] = (int) ($validated['position'] ?? 0);
        $validated['is_active'] = $request->boolean('is_active');

        $app->fill($validated)->save();

        $audit->log('admin.mini_app_updated', $request->user(), $app, ['slug' => $app->slug]);

        return redirect()
            ->route('admin.miniapps.apps')
            ->with('status', 'Mini app "'.$app->name.'" updated.');
    }

    public function toggleApp(Request $request, MiniApp $app, AuditLogger $audit): RedirectResponse
    {
        $app->forceFill(['is_active' => ! $app->is_active])->save();

        $audit->log('admin.mini_app_updated', $request->user(), $app, ['is_active' => $app->is_active]);

        return back()->with('status', 'Mini app "'.$app->name.'" '.($app->is_active ? 'activated' : 'hidden').'.');
    }

    public function moveApp(Request $request, MiniApp $app, AuditLogger $audit): RedirectResponse
    {
        $direction = (string) $request->validate([
            'direction' => ['required', Rule::in(['up', 'down'])],
        ])['direction'];

        $moved = DB::transaction(function () use ($app, $direction): bool {
            $ordered = MiniApp::query()
                ->orderBy('position')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->values();

            $index = $ordered->search(fn (MiniApp $candidate): bool => $candidate->id === $app->id);

            if ($index === false) {
                return false;
            }

            $target = $direction === 'up' ? $index - 1 : $index + 1;

            if (! $ordered->has($target)) {
                return false;
            }

            $sequence = $ordered->all();
            [$sequence[$index], $sequence[$target]] = [$sequence[$target], $sequence[$index]];

            foreach ($sequence as $position => $candidate) {
                if ($candidate->position !== $position) {
                    $candidate->forceFill(['position' => $position])->save();
                }
            }

            return true;
        });

        if (! $moved) {
            return back()->with('status', 'Mini app "'.$app->name.'" is already at the edge of the launcher.');
        }

        $audit->log('admin.mini_app_updated', $request->user(), $app, ['position' => $app->fresh()->position]);

        return back()->with('status', 'Mini app "'.$app->name.'" moved '.$direction.'.');
    }

    public function destroyApp(Request $request, MiniApp $app, AuditLogger $audit): RedirectResponse
    {
        $name = $app->name;
        $id = $app->id;

        $app->delete();

        $audit->log('admin.mini_app_deleted', $request->user(), null, ['mini_app_id' => $id, 'name' => $name]);

        return redirect()
            ->route('admin.miniapps.apps')
            ->with('status', 'Mini app "'.$name.'" deleted.');
    }

    public function businesses(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $category = (string) $request->query('category', 'all');
        $subcategory = (string) $request->query('subcategory', 'all');
        $businessType = (string) $request->query('type', 'all');
        $areaId = $request->integer('area');
        $sort = (string) $request->query('sort', 'newest');

        if (! in_array($state, ['all', 'active', 'hidden', 'featured', 'deleted'], true)) {
            $state = 'all';
        }

        if (! in_array($category, Business::CATEGORIES, true)) {
            $category = 'all';
        }

        if ($category !== 'all' && ! array_key_exists($subcategory, Business::SUBCATEGORIES[$category] ?? [])) {
            $subcategory = 'all';
        }

        if (! in_array($businessType, Business::BUSINESS_TYPES, true)) {
            $businessType = 'all';
        }

        if (! in_array($sort, ['newest', 'oldest', 'name', 'rating', 'promotions'], true)) {
            $sort = 'newest';
        }

        $businesses = $this->filteredBusinesses($request)
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => Business::query()->count(),
            'active' => Business::query()->where('is_active', true)->count(),
            'hidden' => Business::query()->where('is_active', false)->count(),
            'featured' => Business::query()->where('is_featured', true)->count(),
            'deleted' => Business::query()->onlyTrashed()->count(),
            'promotions' => Promotion::query()->count(),
        ];

        $areas = Area::query()->orderBy('position')->orderBy('name')->get();

        return view('admin.miniapps.businesses', compact(
            'businesses',
            'search',
            'state',
            'category',
            'subcategory',
            'businessType',
            'areaId',
            'sort',
            'stats',
            'areas',
        ));
    }

    public function exportBusinesses(Request $request, AuditLogger $audit): StreamedResponse
    {
        $rows = $this->filteredBusinesses($request)
            ->cursor()
            ->map(fn (Business $business) => [
                $business->id,
                $business->name,
                $business->slug,
                $business->category,
                $business->subcategory,
                $business->business_type,
                $business->area?->name,
                $business->phone,
                $business->address,
                $business->rating,
                $business->price_level,
                (int) $business->promotions_count,
                $business->is_featured ? 'featured' : '',
                $business->is_active ? 'active' : 'hidden',
                $business->deleted_at?->toDateTimeString(),
                $business->created_at?->toDateTimeString(),
            ]);

        $audit->log('admin.miniapps_businesses_exported', $request->user(), null, [
            'state' => $request->query('state'),
            'category' => $request->query('category'),
        ]);

        return $this->csvDownload(
            'atutu-miniapps-businesses-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Name', 'Slug', 'Category', 'Subcategory', 'Business type', 'Area', 'Phone', 'Address', 'Rating', 'Price level', 'Promotions', 'Feature', 'Visibility', 'Deleted at', 'Created'],
            $rows,
        );
    }

    private function filteredBusinesses(Request $request): Builder
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $category = (string) $request->query('category', 'all');
        $subcategory = (string) $request->query('subcategory', 'all');
        $businessType = (string) $request->query('type', 'all');
        $areaId = $request->integer('area');
        $sort = (string) $request->query('sort', 'newest');

        if (! in_array($state, ['all', 'active', 'hidden', 'featured', 'deleted'], true)) {
            $state = 'all';
        }

        if (! in_array($category, Business::CATEGORIES, true)) {
            $category = 'all';
        }

        if ($subcategory === 'all' || $subcategory === '') {
            $subcategory = 'all';
        }

        if (! in_array($businessType, Business::BUSINESS_TYPES, true)) {
            $businessType = 'all';
        }

        if (! in_array($sort, ['newest', 'oldest', 'name', 'rating', 'promotions'], true)) {
            $sort = 'newest';
        }

        return Business::query()
            ->with('area')
            ->withCount('promotions')
            ->when($state === 'active', fn (Builder $query) => $query->where('is_active', true))
            ->when($state === 'hidden', fn (Builder $query) => $query->where('is_active', false))
            ->when($state === 'featured', fn (Builder $query) => $query->where('is_featured', true))
            ->when($state === 'deleted', fn (Builder $query) => $query->onlyTrashed())
            ->when($search !== '', fn (Builder $query) => $query->search($search))
            ->when($category !== 'all', fn (Builder $query) => $query->where('category', $category))
            ->when($subcategory !== 'all', fn (Builder $query) => $query->where('subcategory', $subcategory))
            ->when($businessType !== 'all', fn (Builder $query) => $query->where('business_type', $businessType))
            ->when($areaId > 0, fn (Builder $query) => $query->where('area_id', $areaId))
            ->when($sort === 'oldest', fn (Builder $query) => $query->orderBy('id'))
            ->when($sort === 'name', fn (Builder $query) => $query->orderBy('name'))
            ->when($sort === 'rating', fn (Builder $query) => $query->orderByDesc('rating'))
            ->when($sort === 'promotions', fn (Builder $query) => $query->orderByDesc('promotions_count'))
            ->when($sort === 'newest', fn (Builder $query) => $query->orderByDesc('id'));
    }

    public function showBusiness(int $business): View
    {
        $business = Business::withTrashed()->findOrFail($business);

        $business->load([
            'area',
            'diningVenue',
            'promotions' => fn ($query) => $query->latest('id'),
            'vendors',
        ]);

        $diningVenues = DiningVenue::query()
            ->published()
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'city']);

        $areas = Area::query()->orderBy('position')->orderBy('name')->get(['id', 'name', 'city']);

        // Moderated reviews stay on the page: pulling one is only worth doing if the
        // admin can still read what was pulled and put it back.
        $reviews = $business->allReviews()
            ->with(['user', 'moderator'])
            ->latest('id')
            ->limit(100)
            ->get();

        return view('admin.miniapps.business', [
            'business' => $business,
            'diningVenues' => $diningVenues,
            'areas' => $areas,
            'taxonomy' => Business::taxonomy(),
            'reviews' => $reviews,
            'reviewStats' => $this->reviewStats($reviews),
            'completeness' => $this->businessCompleteness($business),
        ]);
    }

    /**
     * Star spread across the reviews members actually see, so the average next to it
     * means the same thing as the average inside the app.
     *
     * @param  Collection<int, BusinessReview>  $reviews
     * @return array{total: int, visible: int, hidden: int, average: float|null, breakdown: array<int, int>}
     */
    private function reviewStats($reviews): array
    {
        $visible = $reviews->reject(fn (BusinessReview $review): bool => $review->isHidden());

        $breakdown = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        foreach ($visible as $review) {
            if (isset($breakdown[$review->rating])) {
                $breakdown[$review->rating]++;
            }
        }

        return [
            'total' => $reviews->count(),
            'visible' => $visible->count(),
            'hidden' => $reviews->count() - $visible->count(),
            'average' => $visible->isEmpty() ? null : round((float) $visible->avg('rating'), 1),
            'breakdown' => $breakdown,
        ];
    }

    /**
     * How much of the profile an admin still owes this listing.
     *
     * Most directory rows arrive from the OpenStreetMap snapshot with only a name and
     * a pin, so a single "is this record finished" number is what tells an editor
     * where to work next. Only fields a human can fill are counted — a zero rating or
     * the default price level is an absence of reviews, not a gap in the profile.
     *
     * @return array{percent: int, groups: list<array{label: string, percent: int, missing: list<string>}>}
     */
    private function businessCompleteness(Business $business): array
    {
        $groups = [];
        $filledTotal = 0;
        $fieldTotal = 0;

        foreach (self::BUSINESS_PROFILE_GROUPS as $label => $fields) {
            $missing = [];

            foreach ($fields as $field => $fieldLabel) {
                $value = $business->getAttribute($field);
                $filled = $value !== null && $value !== '' && $value !== [];

                if ($filled) {
                    $filledTotal++;
                } else {
                    $missing[] = $fieldLabel;
                }
            }

            $count = count($fields);
            $fieldTotal += $count;

            $groups[] = [
                'label' => $label,
                'percent' => (int) round((($count - count($missing)) / max(1, $count)) * 100),
                'missing' => $missing,
            ];
        }

        return [
            'percent' => (int) round(($filledTotal / max(1, $fieldTotal)) * 100),
            'groups' => $groups,
        ];
    }

    public function updateBusiness(Request $request, Business $business, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate($this->businessRules($business));

        $category = (string) $validated['category'];
        $subcategory = $validated['subcategory'] ?? null;

        if ($subcategory !== null && ! array_key_exists($subcategory, Business::SUBCATEGORIES[$category] ?? [])) {
            throw ValidationException::withMessages([
                'subcategory' => ['"'.$subcategory.'" is not a subcategory of '.Business::CATEGORY_LABELS[$category].'.'],
            ]);
        }

        $validated['subcategory'] = $subcategory;
        // An OSM row arrives as `hmawbi-air-base-w489606218`; shops and promotions are
        // wired to it, so a blank slug field means "leave the address alone".
        $validated['slug'] = $validated['slug'] ?? $business->slug;
        $validated['rating'] = round((float) $validated['rating'], 1);
        $validated['opening_hours'] = $this->openingHoursPayload($validated['opening_hours'] ?? []);

        foreach (self::BUSINESS_LINE_LIST_FIELDS as $field) {
            $validated[$field] = $this->lineList($validated[$field] ?? null);
        }

        foreach (['amenities', 'payment_methods', 'languages'] as $field) {
            $validated[$field] = array_values(array_unique($validated[$field] ?? []));
        }

        $validated['is_active'] = $request->boolean('is_active');
        $validated['is_featured'] = $request->boolean('is_featured');
        $validated['dining_venue_id'] = $this->validatedVenueId($validated['dining_venue_id'] ?? null);

        $business->fill($validated)->save();

        $audit->log('admin.business_updated', $request->user(), $business, [
            'fields' => array_keys($business->getChanges()),
        ]);

        return back()->with('status', 'Business "'.$business->name.'" updated.');
    }

    public function verifyBusiness(Request $request, Business $business, AuditLogger $audit): RedirectResponse
    {
        $business->forceFill(['last_verified_at' => now()])->save();

        $audit->log('admin.business_verified', $request->user(), $business);

        return back()->with('status', '"'.$business->name.'" details checked off for '.now()->format('M j, Y').'.');
    }

    public function moderateBusinessReview(
        Request $request,
        Business $business,
        BusinessReview $review,
        AuditLogger $audit,
    ): RedirectResponse {
        abort_unless($review->business_id === $business->id, 404);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['hide', 'restore'])],
            'reason' => ['required_if:action,hide', 'string', 'max:255'],
        ]);

        if ($validated['action'] === 'hide') {
            $review->forceFill([
                'is_hidden' => true,
                'hidden_reason' => $validated['reason'],
                'hidden_by' => $request->user()?->id,
                'hidden_at' => now(),
            ])->save();
        } else {
            $review->forceFill([
                'is_hidden' => false,
                'hidden_reason' => null,
                'hidden_by' => null,
                'hidden_at' => null,
            ])->save();
        }

        $audit->log(
            'admin.business_review_'.$validated['action'].'d',
            $request->user(),
            $review,
            ['business_id' => $business->id, 'reason' => $review->hidden_reason],
        );

        return back()->with('status', $validated['action'] === 'hide'
            ? 'Review hidden from members.'
            : 'Review visible to members again.');
    }

    /**
     * Table bookings only work against a published venue, whatever the form was
     * submitted with.
     */
    private function validatedVenueId(mixed $venueId): ?int
    {
        if ($venueId === null || $venueId === '' || (int) $venueId === 0) {
            return null;
        }

        $venueId = (int) $venueId;

        if (! DiningVenue::query()->published()->whereKey($venueId)->exists()) {
            throw ValidationException::withMessages([
                'dining_venue_id' => ['Only a published dining venue can take reservations.'],
            ]);
        }

        return $venueId;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>|null
     */
    private function openingHoursPayload(array $input): ?array
    {
        $hours = [];

        foreach (Business::DAY_KEYS as $day) {
            $value = $input[$day] ?? null;

            if (is_string($value) && $value !== '') {
                $hours[$day] = $value;
            }
        }

        return $hours === [] ? null : $hours;
    }

    /**
     * @return list<string>
     */
    private function lineList(?string $value): array
    {
        if ($value === null) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (string $line): string => trim($line),
            preg_split('/\R/u', $value) ?: [],
        ), static fn (string $line): bool => $line !== '')));
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function businessRules(Business $business): array
    {
        $urls = ['facebook_url', 'instagram_url', 'tiktok_url', 'telegram_url', 'booking_url', 'menu_url', 'order_url', 'video_url', 'virtual_tour_url', 'source_url'];

        $rules = [
            'name' => ['required', 'string', 'max:160'],
            'name_local' => ['nullable', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:180', 'alpha_dash', Rule::unique('businesses', 'slug')->ignore($business->id)],
            'category' => ['required', Rule::in(Business::CATEGORIES)],
            'subcategory' => ['nullable', 'string', 'max:60'],
            'business_type' => ['nullable', Rule::in(Business::BUSINESS_TYPES)],
            'description' => ['nullable', 'string', 'max:5000'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email:rfc', 'max:120'],
            'secondary_phone' => ['nullable', 'string', 'max:32'],
            'whatsapp' => ['nullable', 'string', 'max:64'],
            'line_id' => ['nullable', 'string', 'max:64'],
            'contact_note' => ['nullable', 'string', 'max:160'],
            'website_url' => ['nullable', 'string', 'max:500'],
            'address' => ['nullable', 'string', 'max:300'],
            'landmark' => ['nullable', 'string', 'max:160'],
            'plus_code' => ['nullable', 'string', 'max:32'],
            'directions_note' => ['nullable', 'string', 'max:255'],
            'parking_note' => ['nullable', 'string', 'max:255'],
            'area_id' => ['nullable', 'integer', Rule::exists('areas', 'id')],
            'dining_venue_id' => ['nullable', 'integer'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'logo_url' => ['nullable', 'string', 'max:500'],
            'cover_url' => ['nullable', 'string', 'max:500'],
            'rating' => ['required', 'numeric', 'between:0,5'],
            'price_level' => ['required', 'integer', 'between:1,4'],
            'timezone' => ['required', 'timezone', 'max:64'],
            'currency' => ['required', Rule::in(array_keys(Business::CURRENCIES))],
            'price_range_min' => ['nullable', 'integer', 'min:0'],
            'price_range_max' => ['nullable', 'integer', 'min:0', 'gte:price_range_min'],
            'average_cost' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'price_note' => ['nullable', 'string', 'max:160'],
            'payment_note' => ['nullable', 'string', 'max:255'],
            'cancellation_policy' => ['nullable', 'string', 'max:255'],
            'established_year' => ['nullable', 'integer', 'between:1000,'.(date('Y') + 1)],
            'seating_capacity' => ['nullable', 'integer', 'between:0,32767'],
            'rooms_count' => ['nullable', 'integer', 'between:0,32767'],
            'check_in_time' => ['nullable', 'date_format:H:i'],
            'check_out_time' => ['nullable', 'date_format:H:i'],
            'dress_code' => ['nullable', Rule::in(array_keys(Business::DRESS_CODES))],
            'noise_level' => ['nullable', Rule::in(array_keys(Business::NOISE_LEVELS))],
            'smoking_policy' => ['nullable', Rule::in(array_keys(Business::SMOKING_POLICIES))],
            'pet_policy' => ['nullable', Rule::in(array_keys(Business::PET_POLICIES))],
            'owner_name' => ['nullable', 'string', 'max:120'],
            'hours_note' => ['nullable', 'string', 'max:160'],
            'opening_hours' => ['nullable', 'array'],
            'opening_hours.*' => ['nullable', 'string', 'max:60'],
            'photos' => ['nullable', 'string', 'max:8000'],
            'menu_images' => ['nullable', 'string', 'max:8000'],
            'tags' => ['nullable', 'string', 'max:1000'],
            'services' => ['nullable', 'string', 'max:1000'],
            'highlights' => ['nullable', 'string', 'max:2000'],
            'awards' => ['nullable', 'string', 'max:2000'],
            'certifications' => ['nullable', 'string', 'max:2000'],
            'amenities' => ['nullable', 'array'],
            'amenities.*' => ['string', Rule::in(Business::AMENITIES)],
            'payment_methods' => ['nullable', 'array'],
            'payment_methods.*' => ['string', Rule::in(Business::PAYMENT_METHODS)],
            'languages' => ['nullable', 'array'],
            'languages.*' => ['string', Rule::in(array_keys(Business::LANGUAGE_LABELS))],
            'is_active' => ['nullable', 'boolean'],
            'is_featured' => ['nullable', 'boolean'],
        ];

        foreach ($urls as $field) {
            $rules[$field] = ['nullable', 'string', 'max:255'];
        }

        return $rules;
    }

    public function toggleBusiness(Request $request, Business $business, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'field' => ['required', Rule::in(['active', 'featured'])],
        ]);

        $attribute = $validated['field'] === 'active' ? 'is_active' : 'is_featured';
        $business->forceFill([$attribute => ! $business->{$attribute}])->save();

        $audit->log('admin.business_updated', $request->user(), $business, [$attribute => $business->{$attribute}]);

        $change = $validated['field'] === 'active'
            ? ($business->is_active ? 'activated' : 'hidden')
            : ($business->is_featured ? 'featured' : 'unfeatured');

        return back()->with('status', 'Business "'.$business->name.'" '.$change.'.');
    }

    public function destroyBusiness(Request $request, Business $business, AuditLogger $audit): RedirectResponse
    {
        $id = $business->id;
        $name = $business->name;

        $business->delete();

        $audit->log('admin.business_deleted', $request->user(), null, ['business_id' => $id, 'name' => $name]);

        return redirect()
            ->route('admin.miniapps.businesses')
            ->with('status', 'Business "'.$name.'" deleted.');
    }

    public function restoreBusiness(Request $request, int $business, AuditLogger $audit): RedirectResponse
    {
        $model = Business::withTrashed()->findOrFail($business);
        $model->restore();

        $audit->log('admin.business_restored', $request->user(), $model);

        return redirect()
            ->route('admin.miniapps.businesses.show', $model)
            ->with('status', 'Business "'.$model->name.'" restored.');
    }

    public function promotions(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');

        if (! in_array($state, ['all', 'active', 'scheduled', 'expired', 'inactive'], true)) {
            $state = 'all';
        }

        $now = now();

        $promotions = Promotion::query()
            ->with('business')
            ->when($state === 'active', fn (Builder $query) => $query->active())
            ->when($state === 'scheduled', fn (Builder $query) => $query
                ->where('is_active', true)
                ->where('starts_at', '>', $now))
            ->when($state === 'expired', fn (Builder $query) => $query
                ->whereNotNull('ends_at')
                ->where('ends_at', '<', $now))
            ->when($state === 'inactive', fn (Builder $query) => $query->where('is_active', false))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%")
                        ->orWhereHas('business', fn (Builder $business) => $business
                            ->where('name', 'like', "%{$search}%"));
                });
            });

        $promotions = $this->applyDateRange($promotions, $request, 'created_at')
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $counts = [
            'total' => Promotion::query()->count(),
            'active' => Promotion::query()->active()->count(),
            'scheduled' => Promotion::query()->where('is_active', true)->where('starts_at', '>', $now)->count(),
            'expired' => Promotion::query()->whereNotNull('ends_at')->where('ends_at', '<', $now)->count(),
            'inactive' => Promotion::query()->where('is_active', false)->count(),
        ];

        return view('admin.miniapps.promotions', compact('promotions', 'search', 'state', 'counts'));
    }

    public function togglePromotion(Request $request, Promotion $promotion, AuditLogger $audit): RedirectResponse
    {
        $promotion->forceFill(['is_active' => ! $promotion->is_active])->save();

        $audit->log('admin.promotion_updated', $request->user(), $promotion, ['is_active' => $promotion->is_active]);

        return back()->with('status', 'Promotion "'.$promotion->title.'" '.($promotion->is_active ? 'activated' : 'paused').'.');
    }

    public function destroyPromotion(Request $request, Promotion $promotion, AuditLogger $audit): RedirectResponse
    {
        $id = $promotion->id;
        $title = $promotion->title;

        $promotion->delete();

        $audit->log('admin.promotion_deleted', $request->user(), null, ['promotion_id' => $id, 'title' => $title]);

        return redirect()
            ->route('admin.miniapps.promotions')
            ->with('status', 'Promotion "'.$title.'" deleted.');
    }

    public function areas(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $editing = null;

        if ($request->filled('edit')) {
            $editing = Area::query()->find($request->integer('edit'));
        }

        $areas = Area::query()
            ->withCount('businesses')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%")
                        ->orWhere('city', 'like', "%{$search}%");
                });
            })
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        $stats = [
            'total' => Area::query()->count(),
            'active' => Area::query()->where('is_active', true)->count(),
            'businesses' => Business::query()->whereNotNull('area_id')->count(),
            'cities' => Area::query()->distinct()->count('city'),
        ];

        return view('admin.miniapps.areas', compact('areas', 'editing', 'search', 'stats'));
    }

    public function storeArea(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:140', 'alpha_dash', Rule::unique('areas', 'slug')],
            'city' => ['required', 'string', 'max:120'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['slug'] = ($validated['slug'] ?? '') ?: $this->uniqueSlug(Area::class, $validated['name']);
        $validated['position'] = (int) ($validated['position'] ?? 0);
        $validated['is_active'] = $request->boolean('is_active');

        $area = Area::query()->create($validated);

        $audit->log('admin.area_created', $request->user(), $area, ['slug' => $area->slug]);

        return redirect()
            ->route('admin.miniapps.areas')
            ->with('status', 'Area "'.$area->name.'" created.');
    }

    public function updateArea(Request $request, Area $area, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:140', 'alpha_dash', Rule::unique('areas', 'slug')->ignore($area->id)],
            'city' => ['required', 'string', 'max:120'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['slug'] = ($validated['slug'] ?? '') ?: $this->uniqueSlug(Area::class, $validated['name'], $area->id);
        $validated['position'] = (int) ($validated['position'] ?? 0);
        $validated['is_active'] = $request->boolean('is_active');

        $area->fill($validated)->save();

        $audit->log('admin.area_updated', $request->user(), $area, ['slug' => $area->slug]);

        return redirect()
            ->route('admin.miniapps.areas')
            ->with('status', 'Area "'.$area->name.'" updated.');
    }

    public function toggleArea(Request $request, Area $area, AuditLogger $audit): RedirectResponse
    {
        $area->forceFill(['is_active' => ! $area->is_active])->save();

        $audit->log('admin.area_updated', $request->user(), $area, ['is_active' => $area->is_active]);

        return back()->with('status', 'Area "'.$area->name.'" '.($area->is_active ? 'activated' : 'hidden').'.');
    }

    public function destroyArea(Request $request, Area $area, AuditLogger $audit): RedirectResponse
    {
        if ($area->businesses()->exists()) {
            return back()->withErrors(['area' => 'Move or remove the businesses in this area first.']);
        }

        $name = $area->name;
        $id = $area->id;

        $area->delete();

        $audit->log('admin.area_deleted', $request->user(), null, ['area_id' => $id, 'name' => $name]);

        return redirect()
            ->route('admin.miniapps.areas')
            ->with('status', 'Area "'.$name.'" deleted.');
    }

    public function busRoutes(Request $request): View
    {
        [$search, $state, $sort] = $this->busRouteFilters($request);
        $editing = null;

        if ($request->filled('edit')) {
            $editing = BusRoute::query()->find($request->integer('edit'));
        }

        $routes = $this->filteredBusRoutes($search, $state, $sort)->get();

        $stats = [
            'total' => BusRoute::query()->count(),
            'active' => BusRoute::query()->where('is_active', true)->count(),
            'hidden' => BusRoute::query()->where('is_active', false)->count(),
            'detailed' => BusRoute::query()
                ->where(fn (Builder $query) => $query->whereNotNull('fare')->orWhereNotNull('stops')->orWhereNotNull('notes')->orWhereNotNull('stop_details'))
                ->count(),
        ];

        return view('admin.miniapps.bus-routes', compact('routes', 'editing', 'search', 'state', 'sort', 'stats'));
    }

    public function exportBusRoutes(Request $request, AuditLogger $audit): StreamedResponse
    {
        [$search, $state, $sort] = $this->busRouteFilters($request);

        $rows = $this->filteredBusRoutes($search, $state, $sort)
            ->cursor()
            ->map(fn (BusRoute $route) => [
                $route->id,
                $route->line_number,
                $route->origin,
                $route->destination,
                $route->fare,
                $route->service_start,
                $route->service_end,
                implode(' | ', $route->stopList()),
                $route->notes,
                $route->position,
                $route->is_active ? 'Active' : 'Hidden',
                $route->updated_at?->toDateTimeString(),
            ]);

        $audit->log('admin.bus_routes_exported', $request->user(), null, [
            'q' => $search,
            'state' => $state,
            'sort' => $sort,
        ]);

        return $this->csvDownload(
            'atutu-bus-routes-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Line number', 'Origin', 'Destination', 'Fare ('.Money::priceLabel().')', 'Service start', 'Service end', 'Stops', 'Notes', 'Position', 'Visibility', 'Updated'],
            $rows,
        );
    }

    public function importBusRoutes(Request $request, AuditLogger $audit): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ]);

        $path = $request->file('file')->getRealPath();
        $handle = is_string($path) ? fopen($path, 'r') : false;

        if ($handle === false) {
            return back()->withErrors(['file' => 'The uploaded file could not be read.']);
        }

        $header = null;
        $rows = [];
        $rowNumber = 0;

        try {
            while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                $rowNumber++;

                if ($rowNumber === 1 && isset($row[0])) {
                    $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]);
                }

                if ($this->csvRowIsBlank($row)) {
                    continue;
                }

                if ($header === null) {
                    $header = $this->csvHeaderMap($row);

                    continue;
                }

                if (count($rows) >= 5000) {
                    throw ValidationException::withMessages([
                        'file' => 'Imports are limited to 5,000 rows at a time.',
                    ]);
                }

                $rows[] = [$rowNumber, $row];
            }
        } finally {
            fclose($handle);
        }

        if ($header === null) {
            throw ValidationException::withMessages(['file' => 'The CSV file is empty.']);
        }

        foreach (['line_number', 'origin', 'destination'] as $required) {
            if (! isset($header[$required])) {
                throw ValidationException::withMessages([
                    'file' => 'The CSV header must include line number, origin and destination columns.',
                ]);
            }
        }

        $errors = [];
        $records = [];
        $seen = [];

        foreach ($rows as [$line, $row]) {
            $payload = $this->busRoutePayloadFromCsv($row, $header);
            $key = Str::lower($payload['line_number'].'|'.$payload['origin'].'|'.$payload['destination']);

            if (isset($seen[$key])) {
                $errors[] = "Row {$line}: duplicates row {$seen[$key]} (same line, origin and destination).";

                continue;
            }

            $seen[$key] = $line;

            $validator = Validator::make($payload, [
                'line_number' => ['required', 'string', 'max:10'],
                'origin' => ['required', 'string', 'max:180'],
                'destination' => ['required', 'string', 'max:180'],
                'fare' => ['nullable', 'integer', 'min:0', 'max:100000'],
                'service_start' => ['nullable', 'date_format:H:i'],
                'service_end' => ['nullable', 'date_format:H:i'],
                'stops' => ['nullable', 'string', 'max:5000'],
                'notes' => ['nullable', 'string', 'max:2000'],
                'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
                'is_active' => ['required', 'boolean'],
            ]);

            if ($validator->fails()) {
                $errors[] = "Row {$line}: ".implode(' ', $validator->errors()->all());

                continue;
            }

            $payload['stops'] = $this->parseStops($payload['stops'] ?? null);
            $records[] = $payload;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages([
                'file' => array_slice($errors, 0, 10),
            ]);
        }

        if ($records === []) {
            throw ValidationException::withMessages(['file' => 'The CSV file contains no route rows.']);
        }

        $created = 0;
        $updated = 0;

        DB::transaction(function () use ($records, &$created, &$updated): void {
            $nextPosition = (int) BusRoute::query()->max('position');

            foreach ($records as $record) {
                $route = BusRoute::query()
                    ->where('line_number', $record['line_number'])
                    ->where('origin', $record['origin'])
                    ->where('destination', $record['destination'])
                    ->first();

                $position = $record['position'];

                if ($route !== null) {
                    unset($record['position']);

                    if ($position !== null) {
                        $record['position'] = $position;
                    }

                    $stopsChanged = ($record['stops'] ?? null) !== $route->stops;

                    $route->fill($record);

                    if ($stopsChanged) {
                        $route->stop_details = null;
                    }

                    $route->save();
                    $updated++;

                    continue;
                }

                $nextPosition++;
                $record['position'] = $position ?? $nextPosition;

                BusRoute::query()->create($record);
                $created++;
            }
        });

        $audit->log('admin.bus_routes_imported', $request->user(), null, [
            'created' => $created,
            'updated' => $updated,
            'file' => $request->file('file')?->getClientOriginalName(),
        ]);

        return redirect()
            ->route('admin.miniapps.bus-routes')
            ->with('status', "Imported {$created} new and updated {$updated} bus routes.");
    }

    private function busRouteFilters(Request $request): array
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $sort = (string) $request->query('sort', 'position');

        if (! in_array($state, ['all', 'active', 'hidden'], true)) {
            $state = 'all';
        }

        if (! in_array($sort, ['position', 'line', 'recent'], true)) {
            $sort = 'position';
        }

        return [$search, $state, $sort];
    }

    private function filteredBusRoutes(string $search, string $state, string $sort): Builder
    {
        return BusRoute::query()
            ->when($search !== '', fn (Builder $query) => $query->search($search))
            ->when($state === 'active', fn (Builder $query) => $query->where('is_active', true))
            ->when($state === 'hidden', fn (Builder $query) => $query->where('is_active', false))
            ->when($sort === 'line', fn (Builder $query) => $query
                ->orderByRaw('LENGTH(line_number)')
                ->orderBy('line_number')
                ->orderBy('position'))
            ->when($sort === 'recent', fn (Builder $query) => $query->orderByDesc('id'))
            ->when($sort === 'position', fn (Builder $query) => $query
                ->orderBy('position')
                ->orderBy('line_number'));
    }

    /**
     * @param  list<string|null>  $row
     * @return array<string, int>
     */
    private function csvHeaderMap(array $row): array
    {
        $aliases = [
            'line_number' => ['line_number', 'line', 'line_no', 'linenumber', 'route', 'route_number'],
            'origin' => ['origin', 'from', 'start', 'start_point'],
            'destination' => ['destination', 'to', 'end', 'end_point'],
            'fare' => ['fare', 'fare_att', 'fare_mmk', 'fare_ks', 'price'],
            'service_start' => ['service_start', 'start_time', 'first_bus'],
            'service_end' => ['service_end', 'end_time', 'last_bus'],
            'stops' => ['stops', 'stop_list', 'stops_list'],
            'notes' => ['notes', 'note', 'remarks'],
            'position' => ['position', 'order', 'sort'],
            'is_active' => ['is_active', 'active', 'visibility', 'status'],
        ];

        $map = [];

        foreach ($row as $index => $value) {
            $normalized = preg_replace('/[^a-z0-9]+/', '_', Str::lower(trim((string) $value))) ?? '';
            $normalized = trim($normalized, '_');

            foreach ($aliases as $field => $names) {
                if (in_array($normalized, $names, true)) {
                    $map[$field] ??= (int) $index;
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * @param  list<string|null>  $row
     * @param  array<string, int>  $header
     * @return array<string, mixed>
     */
    private function busRoutePayloadFromCsv(array $row, array $header): array
    {
        $value = fn (string $field): string => trim((string) ($row[$header[$field] ?? -1] ?? ''));

        $active = $value('is_active');

        return [
            'line_number' => $this->squish($value('line_number')),
            'origin' => $this->squish($value('origin')),
            'destination' => $this->squish($value('destination')),
            'fare' => $value('fare') === '' ? null : $value('fare'),
            'service_start' => $this->normalizeTime($value('service_start')),
            'service_end' => $this->normalizeTime($value('service_end')),
            'stops' => $value('stops') === '' ? null : $value('stops'),
            'notes' => $value('notes') === '' ? null : $value('notes'),
            'position' => $value('position') === '' ? null : $value('position'),
            'is_active' => $active === '' || ! in_array(Str::lower($active), ['hidden', 'inactive', '0', 'false', 'no', 'disabled'], true),
        ];
    }

    /**
     * @param  list<string|null>  $row
     */
    private function csvRowIsBlank(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function squish(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    private function normalizeTime(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2}):(\d{2})$/', $value, $matches) !== 1) {
            return $value;
        }

        return str_pad($matches[1], 2, '0', STR_PAD_LEFT).':'.$matches[2];
    }

    /**
     * @return list<string>|null
     */
    private function parseStops(?string $value): ?array
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $parts = preg_split('/\r\n|\r|\n|\||;/', $value) ?: [];
        $stops = [];

        foreach ($parts as $part) {
            $stop = $this->squish($part);

            if ($stop !== '') {
                $stops[$stop] = true;
            }
        }

        $stops = array_slice(array_keys($stops), 0, 100);

        return $stops === [] ? null : $stops;
    }

    public function storeBusRoute(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateBusRoute($request);

        $validated['position'] = (int) ($validated['position'] ?? BusRoute::query()->max('position') + 1);
        $validated['is_active'] = $request->boolean('is_active', true);

        $route = BusRoute::query()->create($validated);

        $audit->log('admin.bus_route_created', $request->user(), $route, ['line_number' => $route->line_number]);

        return redirect()
            ->route('admin.miniapps.bus-routes')
            ->with('status', 'Bus route '.$route->line_number.' created.');
    }

    public function updateBusRoute(Request $request, BusRoute $route, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateBusRoute($request, $route);

        $validated['position'] = (int) ($validated['position'] ?? $route->position);
        $validated['is_active'] = $request->boolean('is_active');

        $stopsChanged = $validated['stops'] !== $route->stops;

        $route->fill($validated);

        if ($stopsChanged) {
            $route->stop_details = null;
        }

        $route->save();

        $audit->log('admin.bus_route_updated', $request->user(), $route, ['line_number' => $route->line_number]);

        return redirect()
            ->route('admin.miniapps.bus-routes')
            ->with('status', 'Bus route '.$route->line_number.' updated.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateBusRoute(Request $request, ?BusRoute $ignore = null): array
    {
        $validated = $request->validate([
            'line_number' => ['required', 'string', 'max:10'],
            'origin' => ['required', 'string', 'max:180'],
            'destination' => ['required', 'string', 'max:180'],
            'fare' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'service_start' => ['nullable', 'date_format:H:i'],
            'service_end' => ['nullable', 'date_format:H:i'],
            'stops' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['line_number'] = $this->squish($validated['line_number']);
        $validated['origin'] = $this->squish($validated['origin']);
        $validated['destination'] = $this->squish($validated['destination']);
        $validated['fare'] = isset($validated['fare']) ? (int) $validated['fare'] : null;
        $validated['service_start'] = $validated['service_start'] ?? null;
        $validated['service_end'] = $validated['service_end'] ?? null;
        $validated['stops'] = $this->parseStops($validated['stops'] ?? null);
        $validated['notes'] = isset($validated['notes']) && trim($validated['notes']) !== ''
            ? trim($validated['notes'])
            : null;

        $duplicate = BusRoute::query()
            ->where('line_number', $validated['line_number'])
            ->where('origin', $validated['origin'])
            ->where('destination', $validated['destination'])
            ->when($ignore !== null, fn (Builder $query) => $query->where('id', '<>', $ignore->id))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'line_number' => 'A route with this line number, origin and destination already exists.',
            ]);
        }

        return $validated;
    }

    public function toggleBusRoute(Request $request, BusRoute $route, AuditLogger $audit): RedirectResponse
    {
        $route->forceFill(['is_active' => ! $route->is_active])->save();

        $audit->log('admin.bus_route_updated', $request->user(), $route, ['is_active' => $route->is_active]);

        return back()->with('status', 'Bus route '.$route->line_number.' '.($route->is_active ? 'activated' : 'hidden').'.');
    }

    public function destroyBusRoute(Request $request, BusRoute $route, AuditLogger $audit): RedirectResponse
    {
        $line = $route->line_number;
        $id = $route->id;

        $route->delete();

        $audit->log('admin.bus_route_deleted', $request->user(), null, ['bus_route_id' => $id, 'line_number' => $line]);

        return redirect()
            ->route('admin.miniapps.bus-routes')
            ->with('status', 'Bus route '.$line.' deleted.');
    }

    private function uniqueSlug(string $model, string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'item';
        $slug = $base;
        $suffix = 2;

        while ($model::query()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn (Builder $query) => $query->where('id', '<>', $ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
