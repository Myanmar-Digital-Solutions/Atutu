<?php

namespace App\Modules\MiniApps\Models;

use App\Modules\Dining\Models\DiningVenue;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

class Business extends Model
{
    use SoftDeletes;

    public const CATEGORY_RESTAURANT = 'restaurant';

    public const CATEGORY_CAFE = 'cafe';

    public const CATEGORY_RETAIL = 'retail';

    public const CATEGORY_SERVICE = 'service';

    public const CATEGORY_HOTEL = 'hotel';

    public const CATEGORY_PHARMACY = 'pharmacy';

    public const CATEGORY_ENTERTAINMENT = 'entertainment';

    public const CATEGORY_BEAUTY = 'beauty';

    public const CATEGORY_AUTOMOTIVE = 'automotive';

    public const CATEGORY_EDUCATION = 'education';

    public const CATEGORY_TRAVEL = 'travel';

    public const CATEGORY_WHOLESALE = 'wholesale';

    public const CATEGORY_MARKET = 'market';

    public const CATEGORY_OTHER = 'other';

    public const CATEGORIES = [
        self::CATEGORY_RESTAURANT,
        self::CATEGORY_CAFE,
        self::CATEGORY_RETAIL,
        self::CATEGORY_SERVICE,
        self::CATEGORY_HOTEL,
        self::CATEGORY_PHARMACY,
        self::CATEGORY_ENTERTAINMENT,
        self::CATEGORY_BEAUTY,
        self::CATEGORY_AUTOMOTIVE,
        self::CATEGORY_EDUCATION,
        self::CATEGORY_TRAVEL,
        self::CATEGORY_WHOLESALE,
        self::CATEGORY_MARKET,
        self::CATEGORY_OTHER,
    ];

    /**
     * @var array<string, string>
     */
    public const CATEGORY_LABELS = [
        self::CATEGORY_RESTAURANT => 'Restaurants',
        self::CATEGORY_CAFE => 'Cafés & Bakeries',
        self::CATEGORY_RETAIL => 'Shops & Retail',
        self::CATEGORY_SERVICE => 'Services',
        self::CATEGORY_HOTEL => 'Hotels & Stays',
        self::CATEGORY_PHARMACY => 'Pharmacy & Health',
        self::CATEGORY_ENTERTAINMENT => 'Entertainment',
        self::CATEGORY_BEAUTY => 'Beauty & Wellness',
        self::CATEGORY_AUTOMOTIVE => 'Automotive',
        self::CATEGORY_EDUCATION => 'Education',
        self::CATEGORY_TRAVEL => 'Travel & Tours',
        self::CATEGORY_WHOLESALE => 'Wholesale & Trade',
        self::CATEGORY_MARKET => 'Markets',
        self::CATEGORY_OTHER => 'Other',
    ];

    /**
     * @var array<string, array<string, string>>
     */
    public const SUBCATEGORIES = [
        self::CATEGORY_RESTAURANT => [
            'burmese' => 'Burmese',
            'shan' => 'Shan',
            'chinese' => 'Chinese',
            'thai' => 'Thai',
            'indian' => 'Indian',
            'japanese' => 'Japanese',
            'korean' => 'Korean',
            'western' => 'Western',
            'hotpot_bbq' => 'Hotpot & BBQ',
            'seafood' => 'Seafood',
            'vegetarian' => 'Vegetarian',
            'family_restaurant' => 'Family restaurant',
            'fast_food' => 'Fast food',
            'food_court' => 'Food court',
            'fine_dining' => 'Fine dining',
        ],
        self::CATEGORY_CAFE => [
            'coffee_shop' => 'Coffee shop',
            'bakery' => 'Bakery',
            'tea_house' => 'Tea house',
            'dessert' => 'Dessert & ice cream',
            'juice_bar' => 'Juice bar',
            'bistro' => 'Bistro',
        ],
        self::CATEGORY_RETAIL => [
            'grocery' => 'Grocery & convenience',
            'supermarket' => 'Supermarket',
            'fashion' => 'Fashion & apparel',
            'electronics' => 'Electronics',
            'home_garden' => 'Home & garden',
            'books_stationery' => 'Books & stationery',
            'jewelry' => 'Jewelry & gold',
            'sports' => 'Sports & outdoor',
            'toys' => 'Toys & kids',
            'pet_supplies' => 'Pet supplies',
            'market_stall' => 'Market stall',
        ],
        self::CATEGORY_SERVICE => [
            'repair' => 'Repair services',
            'cleaning' => 'Cleaning',
            'laundry' => 'Laundry',
            'photography' => 'Photography',
            'printing' => 'Printing & signage',
            'it_services' => 'IT services',
            'financial' => 'Financial services',
            'government' => 'Government services',
            'courier' => 'Courier & delivery',
            'event' => 'Event services',
            'spa' => 'Spa & massage',
            'salon' => 'Salon & barber',
        ],
        self::CATEGORY_HOTEL => [
            'hotel' => 'Hotel',
            'guesthouse' => 'Guesthouse',
            'resort' => 'Resort',
            'homestay' => 'Homestay',
            'hostel' => 'Hostel',
            'serviced_apartment' => 'Serviced apartment',
        ],
        self::CATEGORY_PHARMACY => [
            'pharmacy' => 'Pharmacy',
            'clinic' => 'Clinic',
            'dental' => 'Dental clinic',
            'optical' => 'Optical',
            'diagnostics' => 'Diagnostics lab',
        ],
        self::CATEGORY_ENTERTAINMENT => [
            'cinema' => 'Cinema',
            'karaoke' => 'Karaoke',
            'bar_pub' => 'Bar & pub',
            'gaming' => 'Gaming & arcade',
            'live_music' => 'Live music',
            'amusement' => 'Amusement park',
        ],
        self::CATEGORY_BEAUTY => [
            'spa' => 'Spa',
            'massage' => 'Massage',
            'salon' => 'Hair salon',
            'nails' => 'Nail salon',
            'barber' => 'Barbershop',
            'tattoo' => 'Tattoo & piercing',
        ],
        self::CATEGORY_AUTOMOTIVE => [
            'car_dealer' => 'Car dealer',
            'motorbike' => 'Motorbike dealer',
            'garage' => 'Garage & repair',
            'car_wash' => 'Car wash',
            'petrol' => 'Petrol station',
            'parts' => 'Spare parts',
        ],
        self::CATEGORY_EDUCATION => [
            'school' => 'School',
            'tuition' => 'Tuition center',
            'language' => 'Language school',
            'training' => 'Vocational training',
            'driving' => 'Driving school',
        ],
        self::CATEGORY_TRAVEL => [
            'travel_agency' => 'Travel agency',
            'tour_operator' => 'Tour operator',
            'ticketing' => 'Air & bus ticketing',
            'car_rental' => 'Car rental',
        ],
        self::CATEGORY_WHOLESALE => [
            'distributor' => 'Distributor',
            'wholesaler' => 'Wholesaler',
            'manufacturer' => 'Manufacturer',
            'trading' => 'Trading company',
        ],
        self::CATEGORY_MARKET => [
            'wet_market' => 'Wet market',
            'night_market' => 'Night market',
            'flea_market' => 'Flea market',
            'farmers_market' => 'Farmers market',
        ],
        self::CATEGORY_OTHER => [
            'other' => 'Other',
        ],
    ];

    public const BUSINESS_TYPES = [
        'independent',
        'chain',
        'franchise',
        'family_owned',
        'cooperative',
        'online_only',
        'pop_up',
        'government',
        'non_profit',
    ];

    /**
     * @var array<string, string>
     */
    public const BUSINESS_TYPE_LABELS = [
        'independent' => 'Independent',
        'chain' => 'Chain',
        'franchise' => 'Franchise',
        'family_owned' => 'Family-owned',
        'cooperative' => 'Cooperative',
        'online_only' => 'Online only',
        'pop_up' => 'Pop-up',
        'government' => 'Government',
        'non_profit' => 'Non-profit',
    ];

    public const AMENITIES = [
        'parking',
        'free_parking',
        'wheelchair_access',
        'wifi',
        'air_conditioning',
        'outdoor_seating',
        'private_room',
        'delivery',
        'takeaway',
        'reservations',
        'family_friendly',
        'pet_friendly',
        'credit_cards',
        'cash_only',
        'restroom',
        'playground',
        'live_music',
        'smoking_area',
        'halal',
        'vegetarian_options',
    ];

    /**
     * @var array<string, string>
     */
    public const AMENITY_LABELS = [
        'parking' => 'Parking',
        'free_parking' => 'Free parking',
        'wheelchair_access' => 'Wheelchair access',
        'wifi' => 'Wi-Fi',
        'air_conditioning' => 'Air conditioning',
        'outdoor_seating' => 'Outdoor seating',
        'private_room' => 'Private room',
        'delivery' => 'Delivery',
        'takeaway' => 'Takeaway',
        'reservations' => 'Reservations',
        'family_friendly' => 'Family friendly',
        'pet_friendly' => 'Pet friendly',
        'credit_cards' => 'Credit cards',
        'cash_only' => 'Cash only',
        'restroom' => 'Restroom',
        'playground' => 'Playground',
        'live_music' => 'Live music',
        'smoking_area' => 'Smoking area',
        'halal' => 'Halal',
        'vegetarian_options' => 'Vegetarian options',
    ];

    public const PAYMENT_METHODS = [
        'cash',
        'kbz_pay',
        'wave_money',
        'cb_pay',
        'ayar',
        'uab_pay',
        'kbz_bank',
        'bank_transfer',
        'credit_card',
        'debit_card',
        'qr_code',
        'atutu_wallet',
    ];

    /**
     * @var array<string, string>
     */
    public const PAYMENT_METHOD_LABELS = [
        'cash' => 'Cash',
        'kbz_pay' => 'KBZPay',
        'wave_money' => 'Wave Money',
        'cb_pay' => 'CB Pay',
        'ayar' => 'AYA Pay',
        'uab_pay' => 'UAB Pay',
        'kbz_bank' => 'KBZ Bank',
        'bank_transfer' => 'Bank transfer',
        'credit_card' => 'Credit card',
        'debit_card' => 'Debit card',
        'qr_code' => 'QR code',
        'atutu_wallet' => 'Atutu Wallet',
    ];

    public const SUGGESTED_TAGS = [
        'wifi',
        'delivery',
        'takeaway',
        'family',
        'budget',
        'late_night',
        'breakfast',
        'lunch',
        'dinner',
        'brunch',
        'coffee',
        'dessert',
        'vegetarian',
        'halal',
        'local_favorite',
        'tourist_friendly',
        'air_conditioned',
        'outdoor',
    ];

    public const DAY_KEYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /**
     * @var array<string, string>
     */
    public const DAY_LABELS = [
        'mon' => 'Monday',
        'tue' => 'Tuesday',
        'wed' => 'Wednesday',
        'thu' => 'Thursday',
        'fri' => 'Friday',
        'sat' => 'Saturday',
        'sun' => 'Sunday',
    ];

    /**
     * @var array<string, string>
     */
    public const CURRENCIES = [
        'MMK' => 'MMK · Myanmar Kyat',
        'ATT' => 'ATT · Atutu',
        'USD' => 'USD · US Dollar',
        'THB' => 'THB · Thai Baht',
    ];

    /**
     * @var array<string, string>
     */
    public const DRESS_CODES = [
        'no_dress_code' => 'No dress code',
        'casual' => 'Casual',
        'smart_casual' => 'Smart casual',
        'formal' => 'Formal',
        'traditional' => 'Traditional',
    ];

    /**
     * @var array<string, string>
     */
    public const NOISE_LEVELS = [
        'quiet' => 'Quiet',
        'moderate' => 'Moderate',
        'lively' => 'Lively',
        'loud' => 'Loud',
    ];

    /**
     * @var array<string, string>
     */
    public const SMOKING_POLICIES = [
        'none' => 'No smoking',
        'outdoor_only' => 'Outdoor only',
        'designated_area' => 'Designated area',
        'smoking_allowed' => 'Smoking allowed',
    ];

    /**
     * @var array<string, string>
     */
    public const PET_POLICIES = [
        'not_allowed' => 'Not allowed',
        'outdoor_only' => 'Outdoor only',
        'allowed' => 'Allowed',
        'service_animals_only' => 'Service animals only',
    ];

    /**
     * @var array<string, string>
     */
    public const LANGUAGE_LABELS = [
        'burmese' => 'Burmese',
        'english' => 'English',
        'shan' => 'Shan',
        'chinese' => 'Chinese',
        'thai' => 'Thai',
        'hindi' => 'Hindi',
        'korean' => 'Korean',
        'japanese' => 'Japanese',
        'french' => 'French',
        'german' => 'German',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'name_local',
        'slug',
        'category',
        'subcategory',
        'business_type',
        'description',
        'phone',
        'email',
        'secondary_phone',
        'whatsapp',
        'line_id',
        'contact_note',
        'facebook_url',
        'instagram_url',
        'tiktok_url',
        'telegram_url',
        'website_url',
        'booking_url',
        'menu_url',
        'order_url',
        'video_url',
        'virtual_tour_url',
        'address',
        'landmark',
        'plus_code',
        'directions_note',
        'parking_note',
        'area_id',
        'dining_venue_id',
        'owner_user_id',
        'claimed_at',
        'latitude',
        'longitude',
        'logo_url',
        'cover_url',
        'photos',
        'menu_images',
        'rating',
        'price_level',
        'price_range_min',
        'price_range_max',
        'currency',
        'average_cost',
        'price_note',
        'payment_note',
        'cancellation_policy',
        'established_year',
        'seating_capacity',
        'rooms_count',
        'check_in_time',
        'check_out_time',
        'dress_code',
        'noise_level',
        'smoking_policy',
        'pet_policy',
        'languages',
        'highlights',
        'awards',
        'certifications',
        'owner_name',
        'source_url',
        'last_verified_at',
        'timezone',
        'opening_hours',
        'special_hours',
        'hours_note',
        'amenities',
        'tags',
        'services',
        'payment_methods',
        'is_featured',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'rating' => 'float',
            'price_level' => 'integer',
            'price_range_min' => 'integer',
            'price_range_max' => 'integer',
            'average_cost' => 'integer',
            'established_year' => 'integer',
            'seating_capacity' => 'integer',
            'rooms_count' => 'integer',
            'last_verified_at' => 'datetime',
            'claimed_at' => 'datetime',
            'opening_hours' => 'array',
            'special_hours' => 'array',
            'photos' => 'array',
            'menu_images' => 'array',
            'page_layout' => 'array',
            'languages' => 'array',
            'highlights' => 'array',
            'awards' => 'array',
            'certifications' => 'array',
            'amenities' => 'array',
            'tags' => 'array',
            'services' => 'array',
            'payment_methods' => 'array',
            'is_featured' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /**
     * The cached area directory counts places and restaurants per township, so any
     * change to a listing's area, category or visibility makes that count wrong.
     */
    protected static function booted(): void
    {
        $forget = fn () => Cache::forget(Area::CACHE_KEY);

        static::saved($forget);
        static::deleted($forget);
    }

    public function promotions(): HasMany
    {
        return $this->hasMany(Promotion::class);
    }

    /**
     * The reviews a member is allowed to see and that count toward the rating.
     * Every member-facing aggregate reads through here, so hiding a review is all
     * moderation needs.
     */
    public function reviews(): HasMany
    {
        return $this->allReviews()->where('is_hidden', false);
    }

    /**
     * Everything a member has written, including what an admin pulled.
     */
    public function allReviews(): HasMany
    {
        return $this->hasMany(BusinessReview::class);
    }

    public function vendors(): BelongsToMany
    {
        return $this->belongsToMany(Vendor::class)
            ->withTimestamps()
            ->orderBy('vendors.id');
    }

    public function diningVenue(): BelongsTo
    {
        return $this->belongsTo(DiningVenue::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * Menu and ordering are served by this vendor; `menu_url` / `order_url` are
     * legacy profile fields and never drive member actions.
     */
    public function restaurantVendor(): ?Vendor
    {
        if (! $this->relationLoaded('vendors')) {
            return null;
        }

        return $this->vendors->first(
            fn (Vendor $vendor): bool => $vendor->vendor_type === Vendor::TYPE_RESTAURANT
                && $vendor->status === Vendor::STATUS_ACTIVE,
        );
    }

    public function scopeWithActiveShop(Builder $query): Builder
    {
        return $query->whereHas('vendors', fn (Builder $vendor): Builder => $vendor->active());
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeFeatured(Builder $query): Builder
    {
        return $query->where('is_featured', true);
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes($term, '%_\\').'%';

        return $query->where(function (Builder $query) use ($like): void {
            $query->where('name', 'like', $like)
                ->orWhere('name_local', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('address', 'like', $like)
                ->orWhere('subcategory', 'like', $like)
                ->orWhere('business_type', 'like', $like);
        });
    }

    public function scopeInCategory(Builder $query, ?string $category, ?string $subcategory = null): Builder
    {
        return $query
            ->when($category !== null && $category !== '', fn (Builder $query): Builder => $query->where('category', $category))
            ->when($subcategory !== null && $subcategory !== '', fn (Builder $query): Builder => $query->where('subcategory', $subcategory));
    }

    public function scopeOfType(Builder $query, ?string $type): Builder
    {
        return $query->when($type !== null && $type !== '', fn (Builder $query): Builder => $query->where('business_type', $type));
    }

    public function scopeTagged(Builder $query, string $tag): Builder
    {
        return $query->whereJsonContains('tags', $tag);
    }

    public function scopeWithAmenity(Builder $query, string $amenity): Builder
    {
        return $query->whereJsonContains('amenities', $amenity);
    }

    public function scopeAcceptsPayment(Builder $query, string $method): Builder
    {
        return $query->whereJsonContains('payment_methods', $method);
    }

    /**
     * @return array<string, string>
     */
    public static function categoryOptions(): array
    {
        return self::CATEGORY_LABELS;
    }

    /**
     * @return array<string, string>|array<string, array<string, string>>
     */
    public static function subcategoryOptions(?string $category = null): array
    {
        if ($category !== null && $category !== '') {
            return self::SUBCATEGORIES[$category] ?? [];
        }

        return self::SUBCATEGORIES;
    }

    /**
     * @return array<string, string>
     */
    public static function businessTypeOptions(): array
    {
        return self::BUSINESS_TYPE_LABELS;
    }

    /**
     * @return array<string, mixed>
     */
    public static function taxonomy(): array
    {
        return [
            'categories' => array_map(fn (string $category): array => [
                'value' => $category,
                'label' => self::CATEGORY_LABELS[$category] ?? ucfirst($category),
                'subcategories' => array_map(
                    fn (string $label, string $value): array => ['value' => $value, 'label' => $label],
                    self::SUBCATEGORIES[$category] ?? [],
                    array_keys(self::SUBCATEGORIES[$category] ?? []),
                ),
            ], self::CATEGORIES),
            'business_types' => array_map(
                fn (string $label, string $value): array => ['value' => $value, 'label' => $label],
                self::BUSINESS_TYPE_LABELS,
                array_keys(self::BUSINESS_TYPE_LABELS),
            ),
            'amenities' => array_map(
                fn (string $label, string $value): array => ['value' => $value, 'label' => $label],
                self::AMENITY_LABELS,
                array_keys(self::AMENITY_LABELS),
            ),
            'payment_methods' => array_map(
                fn (string $label, string $value): array => ['value' => $value, 'label' => $label],
                self::PAYMENT_METHOD_LABELS,
                array_keys(self::PAYMENT_METHOD_LABELS),
            ),
            'currencies' => self::labelledOptions(self::CURRENCIES),
            'dress_codes' => self::labelledOptions(self::DRESS_CODES),
            'noise_levels' => self::labelledOptions(self::NOISE_LEVELS),
            'smoking_policies' => self::labelledOptions(self::SMOKING_POLICIES),
            'pet_policies' => self::labelledOptions(self::PET_POLICIES),
            'languages' => self::labelledOptions(self::LANGUAGE_LABELS),
            'suggested_tags' => self::SUGGESTED_TAGS,
            'opening_hours' => [
                'days' => array_map(
                    fn (string $key): array => ['value' => $key, 'label' => self::DAY_LABELS[$key]],
                    self::DAY_KEYS,
                ),
                'examples' => [
                    '09:00-21:00',
                    '09:00-14:00,17:00-21:00',
                    '22:00-02:00',
                    '24h',
                    'closed',
                ],
            ],
        ];
    }

    /**
     * @param  array<string, string>  $labels
     * @return list<array{value: string, label: string}>
     */
    private static function labelledOptions(array $labels): array
    {
        return array_map(
            fn (string $label, string $value): array => ['value' => $value, 'label' => $label],
            $labels,
            array_keys($labels),
        );
    }

    public function categoryLabel(): string
    {
        $category = (string) $this->category;

        return self::CATEGORY_LABELS[$category] ?? ucfirst($category);
    }

    public function subcategoryLabel(): ?string
    {
        $subcategory = (string) $this->subcategory;
        if ($subcategory === '') {
            return null;
        }

        return self::SUBCATEGORIES[(string) $this->category][$subcategory]
            ?? ucwords(str_replace('_', ' ', $subcategory));
    }

    public function businessTypeLabel(): ?string
    {
        $type = (string) $this->business_type;
        if ($type === '') {
            return null;
        }

        return self::BUSINESS_TYPE_LABELS[$type] ?? ucwords(str_replace('_', ' ', $type));
    }

    /**
     * @return list<string>
     */
    public function amenityLabels(): array
    {
        return array_map(
            fn (string $amenity): string => self::AMENITY_LABELS[$amenity] ?? ucwords(str_replace('_', ' ', $amenity)),
            $this->stringList($this->amenities),
        );
    }

    /**
     * @return list<string>
     */
    public function serviceLabels(): array
    {
        return array_map(
            fn (string $service): string => ucwords(str_replace('_', ' ', $service)),
            $this->stringList($this->services),
        );
    }

    /**
     * @return list<string>
     */
    public function tagLabels(): array
    {
        return array_map(
            fn (string $tag): string => ucwords(str_replace('_', ' ', $tag)),
            $this->stringList($this->tags),
        );
    }

    /**
     * @return list<string>
     */
    public function paymentMethodLabels(): array
    {
        return array_map(
            fn (string $method): string => self::PAYMENT_METHOD_LABELS[$method] ?? ucwords(str_replace('_', ' ', $method)),
            $this->stringList($this->payment_methods),
        );
    }

    public function priceRangeLabel(): ?string
    {
        $min = $this->price_range_min;
        $max = $this->price_range_max;

        if ($min === null && $max === null) {
            return null;
        }

        $format = fn (?int $value): string => $value === null ? '—' : number_format($value);

        return $format($min).' - '.$format($max);
    }

    public function averageCostLabel(): ?string
    {
        if ($this->average_cost === null) {
            return null;
        }

        return Money::format((int) $this->average_cost, (string) ($this->currency ?: 'MMK'));
    }

    public function checkInOutLabel(): ?string
    {
        $checkIn = trim((string) $this->check_in_time);
        $checkOut = trim((string) $this->check_out_time);

        if ($checkIn === '' && $checkOut === '') {
            return null;
        }

        return ($checkIn !== '' ? 'Check-in '.$checkIn : 'Check-in —')
            .' · '
            .($checkOut !== '' ? 'Check-out '.$checkOut : 'Check-out —');
    }

    public function dressCodeLabel(): ?string
    {
        return $this->optionLabel($this->dress_code, self::DRESS_CODES);
    }

    public function noiseLevelLabel(): ?string
    {
        return $this->optionLabel($this->noise_level, self::NOISE_LEVELS);
    }

    public function smokingPolicyLabel(): ?string
    {
        return $this->optionLabel($this->smoking_policy, self::SMOKING_POLICIES);
    }

    public function petPolicyLabel(): ?string
    {
        return $this->optionLabel($this->pet_policy, self::PET_POLICIES);
    }

    /**
     * @return list<string>
     */
    public function languageLabels(): array
    {
        return array_map(
            fn (string $language): string => self::LANGUAGE_LABELS[$language] ?? ucwords(str_replace('_', ' ', $language)),
            $this->stringList($this->languages),
        );
    }

    /**
     * @return list<string>
     */
    public function highlightList(): array
    {
        return $this->stringList($this->highlights);
    }

    /**
     * @return list<string>
     */
    public function awardList(): array
    {
        return $this->stringList($this->awards);
    }

    /**
     * @return list<string>
     */
    public function certificationList(): array
    {
        return $this->stringList($this->certifications);
    }

    public function whatsappUrl(): ?string
    {
        $value = trim((string) $this->whatsapp);
        if ($value === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $value) === 1) {
            return $value;
        }

        $digits = preg_replace('/\D+/', '', $value);

        return $digits === null || $digits === '' ? null : 'https://wa.me/'.$digits;
    }

    /**
     * @return list<array{key: string, label: string, url: string}>
     */
    public function socialLinks(): array
    {
        $line = trim((string) $this->line_id);
        $candidates = [
            ['key' => 'facebook', 'label' => 'Facebook', 'url' => $this->facebook_url],
            ['key' => 'instagram', 'label' => 'Instagram', 'url' => $this->instagram_url],
            ['key' => 'tiktok', 'label' => 'TikTok', 'url' => $this->tiktok_url],
            ['key' => 'telegram', 'label' => 'Telegram', 'url' => $this->telegram_url],
            ['key' => 'whatsapp', 'label' => 'WhatsApp', 'url' => $this->whatsappUrl()],
            [
                'key' => 'line',
                'label' => 'LINE',
                'url' => $line === '' ? null : 'https://line.me/ti/p/~'.rawurlencode(ltrim($line, '@')),
            ],
        ];

        $links = [];
        foreach ($candidates as $candidate) {
            $url = trim((string) $candidate['url']);
            if ($url === '') {
                continue;
            }

            $links[] = [
                'key' => $candidate['key'],
                'label' => $candidate['label'],
                'url' => $url,
            ];
        }

        return $links;
    }

    private function optionLabel(?string $value, array $labels): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return $labels[$value] ?? ucwords(str_replace('_', ' ', $value));
    }

    public function todayHours(): ?string
    {
        $now = $this->localNow();

        return $this->hoursForDay($this->dayKey($now), $now->toDateString());
    }

    public function hoursForDay(string $dayKey, ?string $date = null): ?string
    {
        if ($date !== null) {
            [$hasOverride, $override] = $this->specialHoursForDate($date);
            if ($hasOverride) {
                return $this->normalizeHourValue($override);
            }
        }

        $hours = is_array($this->opening_hours) ? $this->opening_hours : [];

        return $this->normalizeHourValue($hours[$dayKey] ?? null);
    }

    /**
     * @return list<array{key: string, label: string, date: string, value: string|null, display: string, is_closed: bool, is_today: bool, is_open_24h: bool, is_special: bool, slots: list<array{0: int, 1: int}>}>
     */
    public function weeklyHours(?CarbonInterface $now = null): array
    {
        $now = $this->localNow($now);
        $monday = $now->subDays($now->dayOfWeekIso - 1)->startOfDay();

        $rows = [];
        foreach (self::DAY_KEYS as $index => $key) {
            $date = $monday->addDays($index);
            $dateString = $date->toDateString();
            [$hasOverride] = $this->specialHoursForDate($dateString);
            $slots = $this->daySlots($key, $dateString);
            $value = $this->hoursForDay($key, $dateString);

            $rows[] = [
                'key' => $key,
                'label' => self::DAY_LABELS[$key],
                'date' => $dateString,
                'value' => $value,
                'display' => $value ?? 'Closed',
                'is_closed' => $value === null,
                'is_today' => $date->isSameDay($now),
                'is_open_24h' => count($slots) === 1 && $slots[0][0] === 0 && $slots[0][1] >= 1440,
                'is_special' => $hasOverride,
                'slots' => $slots,
            ];
        }

        return $rows;
    }

    public function isOpenNow(?CarbonInterface $now = null): bool
    {
        return $this->hoursStatus($now)['is_open'];
    }

    /**
     * @return array{is_open: bool, state: string, label: string, today: string|null, today_label: string, closes_at: string|null, opens_at: string|null, next_open: string|null, is_special: bool, note: string|null, timezone: string}
     */
    public function hoursStatus(?CarbonInterface $now = null): array
    {
        $now = $this->localNow($now);
        $todayKey = $this->dayKey($now);
        $todayDate = $now->toDateString();
        [$hasOverride] = $this->specialHoursForDate($todayDate);
        $today = $this->hoursForDay($todayKey, $todayDate);

        $status = [
            'is_open' => false,
            'state' => 'closed',
            'label' => 'Closed',
            'today' => $today,
            'today_label' => $today ?? 'Closed',
            'closes_at' => null,
            'opens_at' => null,
            'next_open' => null,
            'is_special' => $hasOverride,
            'note' => $this->hours_note,
            'timezone' => $now->getTimezone()->getName(),
        ];

        $hasHours = is_array($this->opening_hours) && $this->opening_hours !== [];
        if (! $hasHours) {
            $status['state'] = 'unknown';
            $status['label'] = 'Hours not listed';

            return $status;
        }

        $minutes = $now->hour * 60 + $now->minute;
        $closes = null;
        $opens = null;

        foreach ($this->daySlots($todayKey, $todayDate) as [$start, $end]) {
            if ($start <= $minutes && $minutes <= $end) {
                $closes = $end;
                $opens = $start;
                break;
            }
        }

        if ($closes === null && ! $hasOverride) {
            $yesterday = $now->subDay();
            $yesterdayKey = $this->dayKey($yesterday);

            foreach ($this->daySlots($yesterdayKey, $yesterday->toDateString()) as [$start, $end]) {
                if ($end > 1440 && $minutes + 1440 <= $end) {
                    $closes = $end - 1440;
                    break;
                }
            }
        }

        if ($closes !== null) {
            $status['is_open'] = true;
            $status['state'] = 'open';

            if ($opens !== null && $closes >= 1440 && $closes - $opens >= 1440) {
                $status['label'] = 'Open 24 hours';
            } else {
                $status['closes_at'] = $this->clockLabel($closes);
                $status['label'] = 'Open now · Closes '.$status['closes_at'];
            }

            return $status;
        }

        $next = $this->nextOpeningAt($now);
        if ($next !== null) {
            $status['next_open'] = $next->toIso8601String();
            $status['opens_at'] = $next->format('H:i');
            $status['label'] = $next->isSameDay($now)
                ? 'Closed · Opens '.$status['opens_at']
                : 'Closed · Opens '.$next->format('D H:i');
        }

        return $status;
    }

    public function nextOpeningAt(?CarbonInterface $now = null): ?CarbonImmutable
    {
        $now = $this->localNow($now);
        $hasHours = is_array($this->opening_hours) && $this->opening_hours !== [];
        if (! $hasHours) {
            return null;
        }

        $minutes = $now->hour * 60 + $now->minute;

        for ($offset = 0; $offset < 8; $offset++) {
            $day = $now->addDays($offset);
            $key = $this->dayKey($day);

            foreach ($this->daySlots($key, $day->toDateString()) as [$start, $end]) {
                if ($offset === 0 && $start <= $minutes) {
                    continue;
                }

                return $day->setTime(intdiv($start, 60) % 24, $start % 60);
            }
        }

        return null;
    }

    public function localNow(?CarbonInterface $now = null): CarbonImmutable
    {
        $timezone = $this->timezone ?: (string) config('atutu.mini_apps.timezone', 'Asia/Yangon');

        if ($now === null) {
            return CarbonImmutable::now($timezone);
        }

        return CarbonImmutable::instance($now)->setTimezone($timezone);
    }

    private function dayKey(CarbonInterface $date): string
    {
        return self::DAY_KEYS[$date->dayOfWeekIso - 1];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function daySlots(string $dayKey, string $date): array
    {
        [$hasOverride, $override] = $this->specialHoursForDate($date);
        if ($hasOverride) {
            return $this->parseSlots($override);
        }

        $hours = is_array($this->opening_hours) ? $this->opening_hours : [];

        return $this->parseSlots($hours[$dayKey] ?? null);
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function specialHoursForDate(string $date): array
    {
        $raw = $this->special_hours;
        if (! is_array($raw) || $raw === []) {
            return [false, null];
        }

        if (array_key_exists($date, $raw)) {
            return [true, $raw[$date]];
        }

        foreach ($raw as $entry) {
            if (! is_array($entry) || ($entry['date'] ?? null) !== $date) {
                continue;
            }

            if (! empty($entry['closed'])) {
                return [true, 'closed'];
            }

            $open = $entry['open'] ?? $entry['opens'] ?? null;
            $close = $entry['close'] ?? $entry['closes'] ?? null;
            if (is_string($open) && is_string($close)) {
                return [true, trim($open).'-'.trim($close)];
            }

            return [true, $entry['hours'] ?? null];
        }

        return [false, null];
    }

    private function normalizeHourValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || $this->isClosedValue($trimmed)) {
                return null;
            }
            if ($this->isAllDayValue($trimmed)) {
                return '24 hours';
            }

            return $trimmed;
        }

        return $this->formatSlots($this->parseSlots($value));
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function parseSlots(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (is_string($value)) {
            return $this->parseSlotString($value);
        }

        if (! is_array($value)) {
            return [];
        }

        $open = $value['open'] ?? $value['start'] ?? $value['opens'] ?? null;
        $close = $value['close'] ?? $value['end'] ?? $value['closes'] ?? null;
        if (is_string($open) && is_string($close)) {
            return $this->parseSlotString($open.'-'.$close);
        }

        $slots = [];
        foreach ($value as $item) {
            $slots = array_merge($slots, $this->parseSlots($item));
        }

        return $slots;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function parseSlotString(string $value): array
    {
        $value = trim(mb_strtolower($value));
        if ($value === '' || $this->isClosedValue($value)) {
            return [];
        }

        if ($this->isAllDayValue($value)) {
            return [[0, 1440]];
        }

        $slots = [];
        foreach (preg_split('/[,;|]+/', $value) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            if ($this->isAllDayValue($part)) {
                $slots[] = [0, 1440];

                continue;
            }

            if (preg_match('/^(\d{1,2})\s*:\s*(\d{2})\s*(?:-|–|—|to)\s*(\d{1,2})\s*:\s*(\d{2})$/', $part, $matches)) {
                $slots[] = $this->normalizeSlot(
                    ((int) $matches[1]) * 60 + (int) $matches[2],
                    ((int) $matches[3]) * 60 + (int) $matches[4],
                );

                continue;
            }

            if (preg_match('/^(\d{1,2})\s*(?:-|–|—|to)\s*(\d{1,2})$/', $part, $matches)) {
                $slots[] = $this->normalizeSlot(((int) $matches[1]) * 60, ((int) $matches[2]) * 60);
            }
        }

        return $slots;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function normalizeSlot(int $start, int $end): array
    {
        $start = $start % 1440;
        if ($end === 0 && $start > 0) {
            $end = 1440;
        }
        if ($end <= $start) {
            $end += 1440;
        }

        return [$start, $end];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $slots
     */
    private function formatSlots(array $slots): ?string
    {
        if ($slots === []) {
            return null;
        }

        if (count($slots) === 1 && $slots[0][0] === 0 && $slots[0][1] >= 1440) {
            return '24 hours';
        }

        return implode(', ', array_map(
            fn (array $slot): string => $this->clockLabel($slot[0]).'-'.$this->clockLabel($slot[1]),
            $slots,
        ));
    }

    private function clockLabel(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $dayOffset = intdiv($minutes, 1440);
        $within = $minutes % 1440;
        $clock = sprintf('%02d:%02d', intdiv($within, 60), $within % 60);

        return $dayOffset > 0 ? $clock.' (+'.$dayOffset.'d)' : $clock;
    }

    private function isClosedValue(string $value): bool
    {
        return in_array(mb_strtolower(trim($value)), [
            'closed',
            'close',
            'off',
            'none',
            'holiday',
            'rest day',
            'no hours',
        ], true);
    }

    private function isAllDayValue(string $value): bool
    {
        return in_array(mb_strtolower(trim($value)), [
            '24h',
            '24/7',
            '24 hours',
            'all day',
            'all-day',
            'open 24 hours',
            '00:00-24:00',
            '00:00-00:00',
        ], true);
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($item): string => is_string($item) ? trim($item) : '',
            $value,
        ), fn (string $item): bool => $item !== ''));
    }
}
