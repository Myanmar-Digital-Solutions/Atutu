<?php

namespace App\Modules\Users\Models;

use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Cinema\Models\CinemaOrder;
use App\Modules\Cinema\Models\CinemaTicket;
use App\Modules\Cinema\Models\CinemaWaitlistEntry;
use App\Modules\Cinema\Models\CinemaWatchlistEntry;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Devices\Models\Device;
use App\Modules\Dining\Models\DiningReservation;
use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationRecurringPlan;
use App\Modules\Integrations\Push\Models\DeviceToken;
use App\Modules\Integrations\Push\Models\WebPushSubscription;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Learning\Models\InstructorProfile;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Moments\Models\Moment;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Reports\Models\Report;
use App\Modules\Shared\Models\Concerns\KeepsPlatformConnection;
use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Shared\Support\Casts\EncryptedDate;
use App\Modules\Shared\Support\Casts\EncryptedEmail;
use App\Modules\Shared\Support\Casts\EncryptedPhone;
use App\Modules\Shared\Support\Casts\EncryptedString;
use App\Modules\Shared\Support\Casts\EncryptedUsername;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiPromotionRedemption;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideIssue;
use App\Modules\Taxi\Models\TaxiSafetyContact;
use App\Modules\Taxi\Models\TaxiSafetyEvent;
use App\Modules\Tours\Models\TourBooking;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\Wallet\Models\RedPacket;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransfer;
use App\Modules\Wallet\Models\WalletWithdrawal;
use App\Modules\Wellness\Models\WellnessAppointment;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, KeepsPlatformConnection, Notifiable, SoftDeletes;

    public const PRIVACY_EVERYONE = 'everyone';

    public const PRIVACY_CONTACTS = 'contacts';

    public const PRIVACY_NOBODY = 'nobody';

    public const RINGTONE_CLASSIC = 'classic';

    public const RINGTONE_MODERN = 'modern';

    public const RINGTONES = [
        self::RINGTONE_CLASSIC,
        self::RINGTONE_MODERN,
    ];

    public const CALLER_IDENTITY_FULL = 'full';

    public const CALLER_IDENTITY_NAME = 'name';

    public const CALLER_IDENTITY_HIDDEN = 'hidden';

    public const CALLER_IDENTITIES = [
        self::CALLER_IDENTITY_FULL,
        self::CALLER_IDENTITY_NAME,
        self::CALLER_IDENTITY_HIDDEN,
    ];

    /** Number of days of Moments friends may browse; 0 means unlimited. */
    public const MOMENTS_VISIBLE_WINDOWS = [0, 3, 30, 180];

    public const GENDER_MALE = 'male';

    public const GENDER_FEMALE = 'female';

    public const GENDER_OTHER = 'other';

    public const GENDER_UNSPECIFIED = 'prefer_not_to_say';

    public const GENDERS = [
        self::GENDER_MALE,
        self::GENDER_FEMALE,
        self::GENDER_OTHER,
        self::GENDER_UNSPECIFIED,
    ];

    public const ACCOUNT_TYPE_NORMAL = 'normal';

    public const ACCOUNT_TYPE_STUDENT = 'student';

    public const ACCOUNT_TYPE_CREATOR = 'creator';

    public const ACCOUNT_TYPE_BUSINESS = 'business';

    public const ACCOUNT_TYPE_PROFESSIONAL = 'professional';

    public const ACCOUNT_TYPE_TRADE = 'trade';

    public const ACCOUNT_TYPES = [
        self::ACCOUNT_TYPE_NORMAL,
        self::ACCOUNT_TYPE_STUDENT,
        self::ACCOUNT_TYPE_CREATOR,
        self::ACCOUNT_TYPE_BUSINESS,
        self::ACCOUNT_TYPE_PROFESSIONAL,
        self::ACCOUNT_TYPE_TRADE,
    ];

    /**
     * @var array<string, string>
     */
    private const ACCOUNT_TYPE_LABELS = [
        self::ACCOUNT_TYPE_NORMAL => 'Normal User',
        self::ACCOUNT_TYPE_STUDENT => 'Student',
        self::ACCOUNT_TYPE_CREATOR => 'Creator',
        self::ACCOUNT_TYPE_BUSINESS => 'Business',
        self::ACCOUNT_TYPE_PROFESSIONAL => 'Professional',
        self::ACCOUNT_TYPE_TRADE => 'Trade',
    ];

    /**
     * @var array<string, string>
     */
    private const ACCOUNT_TYPE_DESCRIPTIONS = [
        self::ACCOUNT_TYPE_NORMAL => 'Chat, share moments and connect with friends.',
        self::ACCOUNT_TYPE_STUDENT => 'Learn, join courses and follow student life.',
        self::ACCOUNT_TYPE_CREATOR => 'Publish moments, grow an audience and share your work.',
        self::ACCOUNT_TYPE_BUSINESS => 'Sell products and run a shop or business profile.',
        self::ACCOUNT_TYPE_PROFESSIONAL => 'Offer services and take bookings on Hire Me.',
        self::ACCOUNT_TYPE_TRADE => 'Buy and sell wholesale or cross-border trade.',
    ];

    /**
     * Encrypted column => deterministic blind index column used for lookups.
     *
     * @var array<string, string>
     */
    private const BLIND_INDEX_COLUMNS = [
        'phone' => 'phone_index',
        'username' => 'username_index',
        'email' => 'email_index',
        'name' => 'name_index',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'phone',
        'email',
        'password',
        'account_type',
        'wallet_pin_hash',
        'wallet_pin_set_at',
        'username',
        'about',
        'date_of_birth',
        'gender',
        'location',
        'location_lat',
        'location_lng',
        'location_city',
        'location_updated_at',
        'country_code',
        'city_id',
        'website',
        'avatar_url',
        'last_seen_at',
        'discoverable',
        'message_privacy',
        'call_privacy',
        'ringtone_style',
        'caller_identity',
        'last_seen_visibility',
        'profile_photo_visibility',
        'location_privacy',
        'moments_visible_days',
        'read_receipts',
        'push_notifications',
        'push_previews',
        'deactivated_at',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'account_type' => self::ACCOUNT_TYPE_NORMAL,
        'discoverable' => true,
        'message_privacy' => self::PRIVACY_EVERYONE,
        'call_privacy' => self::PRIVACY_EVERYONE,
        'ringtone_style' => self::RINGTONE_CLASSIC,
        'caller_identity' => self::CALLER_IDENTITY_FULL,
        'last_seen_visibility' => self::PRIVACY_EVERYONE,
        'profile_photo_visibility' => self::PRIVACY_EVERYONE,
        'location_privacy' => self::PRIVACY_EVERYONE,
        'read_receipts' => true,
        'push_notifications' => true,
        'push_previews' => true,
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'phone_index',
        'username_index',
        'email_index',
        'name_index',
        'wallet_pin_hash',
        'location_lat',
        'location_lng',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'date_of_birth' => EncryptedDate::class,
            'verified_at' => 'datetime',
            'wallet_pin_set_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'banned_at' => 'datetime',
            'pin_locked_until' => 'datetime',
            'name' => EncryptedString::class,
            'phone' => EncryptedPhone::class,
            'email' => EncryptedEmail::class,
            'username' => EncryptedUsername::class,
            'about' => EncryptedString::class,
            'gender' => EncryptedString::class,
            'location' => EncryptedString::class,
            'location_lat' => EncryptedString::class,
            'location_lng' => EncryptedString::class,
            'location_city' => EncryptedString::class,
            'location_updated_at' => 'datetime',
            'website' => EncryptedString::class,
            'discoverable' => 'boolean',
            'moments_visible_days' => 'integer',
            'moments_seen_at' => 'datetime',
            'read_receipts' => 'boolean',
            'push_notifications' => 'boolean',
            'push_previews' => 'boolean',
            'is_admin' => 'boolean',
            'password' => 'hashed',
        ];
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    /**
     * Encrypted lookup columns must also refresh their blind index.
     */
    public function setAttribute($key, $value)
    {
        $result = parent::setAttribute($key, $value);

        $indexColumn = self::BLIND_INDEX_COLUMNS[$key] ?? null;

        if ($indexColumn !== null) {
            $this->attributes[$indexColumn] = match ($key) {
                'phone' => BlindIndex::phone($this->getAttribute('phone')),
                'username' => BlindIndex::username($this->getAttribute('username')),
                'email' => BlindIndex::email($this->getAttribute('email')),
                'name' => BlindIndex::name($this->getAttribute('name')),
            };
        }

        return $result;
    }

    public function scopeByPhone(Builder $query, string $phone): void
    {
        $index = BlindIndex::phone($phone);

        if ($index === null) {
            $query->whereRaw('0 = 1');
        } else {
            $query->where('phone_index', $index);
        }
    }

    public function scopeByUsername(Builder $query, string $username): void
    {
        $index = BlindIndex::username($username);

        if ($index === null) {
            $query->whereRaw('0 = 1');
        } else {
            $query->where('username_index', $index);
        }
    }

    public function scopeByEmail(Builder $query, string $email): void
    {
        $index = BlindIndex::email($email);

        if ($index === null) {
            $query->whereRaw('0 = 1');
        } else {
            $query->where('email_index', $index);
        }
    }

    /**
     * Exact-match search across the encrypted identity columns.
     */
    public function scopeMatchingSearch(Builder $query, string $term): void
    {
        $indexes = array_filter([
            'phone_index' => BlindIndex::phone($term),
            'username_index' => BlindIndex::username($term),
            'email_index' => BlindIndex::email($term),
            'name_index' => BlindIndex::name($term),
        ], static fn (?string $value): bool => $value !== null);

        if ($indexes === []) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->where(function (Builder $query) use ($indexes): void {
            $first = true;

            foreach ($indexes as $column => $value) {
                $first ? $query->where($column, $value) : $query->orWhere($column, $value);
                $first = false;
            }
        });
    }

    public function conversations(): BelongsToMany
    {
        return $this->belongsToMany(Conversation::class)
            ->withPivot([
                'role',
                'last_read_message_id',
                'last_delivered_message_id',
                'muted_until',
                'archived_at',
                'pinned_at',
                'draft',
                'draft_updated_at',
            ])
            ->withTimestamps();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    public function webPushSubscriptions(): HasMany
    {
        return $this->hasMany(WebPushSubscription::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function tripAlerts(): HasMany
    {
        return $this->hasMany(TripAlert::class);
    }

    public function paymentMethods(): HasMany
    {
        return $this->hasMany(PaymentMethod::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(UserAddress::class);
    }

    public function membershipSubscriptions(): HasMany
    {
        return $this->hasMany(MembershipSubscription::class);
    }

    public function mingalarparCards(): HasMany
    {
        return $this->hasMany(MingalarparCard::class);
    }

    public function loyaltyAccount(): HasOne
    {
        return $this->hasOne(LoyaltyAccount::class);
    }

    public function vendor(): HasOne
    {
        return $this->hasOne(Vendor::class);
    }

    public function moments(): HasMany
    {
        return $this->hasMany(Moment::class);
    }

    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class);
    }

    public function taxiDriver(): HasOne
    {
        return $this->hasOne(TaxiDriver::class, 'user_id');
    }

    public function taxiRides(): HasMany
    {
        return $this->hasMany(TaxiRide::class, 'rider_id');
    }

    public function taxiSafetyContacts(): HasMany
    {
        return $this->hasMany(TaxiSafetyContact::class, 'user_id');
    }

    public function taxiSafetyEvents(): HasMany
    {
        return $this->hasMany(TaxiSafetyEvent::class, 'user_id');
    }

    public function taxiPromotionRedemptions(): HasMany
    {
        return $this->hasMany(TaxiPromotionRedemption::class, 'user_id');
    }

    public function taxiRideIssues(): HasMany
    {
        return $this->hasMany(TaxiRideIssue::class, 'user_id');
    }

    public function sentTransfers(): HasMany
    {
        return $this->hasMany(WalletTransfer::class, 'sender_id');
    }

    public function receivedTransfers(): HasMany
    {
        return $this->hasMany(WalletTransfer::class, 'recipient_id');
    }

    public function walletWithdrawals(): HasMany
    {
        return $this->hasMany(WalletWithdrawal::class);
    }

    public function redPackets(): HasMany
    {
        return $this->hasMany(RedPacket::class, 'sender_id');
    }

    public function donations(): HasMany
    {
        return $this->hasMany(Donation::class);
    }

    public function donationRecurringPlans(): HasMany
    {
        return $this->hasMany(DonationRecurringPlan::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(BookingStay::class);
    }

    public function ticketOrders(): HasMany
    {
        return $this->hasMany(BookingTicketOrder::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(BookingTicket::class);
    }

    public function diningReservations(): HasMany
    {
        return $this->hasMany(DiningReservation::class);
    }

    public function cinemaOrders(): HasMany
    {
        return $this->hasMany(CinemaOrder::class);
    }

    public function cinemaTickets(): HasMany
    {
        return $this->hasMany(CinemaTicket::class);
    }

    public function cinemaWatchlist(): HasMany
    {
        return $this->hasMany(CinemaWatchlistEntry::class);
    }

    public function cinemaWaitlist(): HasMany
    {
        return $this->hasMany(CinemaWaitlistEntry::class);
    }

    public function tourBookings(): HasMany
    {
        return $this->hasMany(TourBooking::class);
    }

    public function wellnessAppointments(): HasMany
    {
        return $this->hasMany(WellnessAppointment::class);
    }

    public function jobApplications(): HasMany
    {
        return $this->hasMany(JobApplication::class);
    }

    public function jobPostings(): HasMany
    {
        return $this->hasMany(JobPosting::class, 'user_id');
    }

    public function taughtCourses(): HasMany
    {
        return $this->hasMany(Course::class, 'user_id');
    }

    public function courseEnrollments(): HasMany
    {
        return $this->hasMany(CourseEnrollment::class);
    }

    public function instructorProfile(): HasOne
    {
        return $this->hasOne(InstructorProfile::class);
    }

    public function userNotifications(): HasMany
    {
        return $this->hasMany(UserNotification::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class, 'reporter_id');
    }

    public function blockedUsers(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'user_blocks',
            'blocker_id',
            'blocked_id',
        )->withTimestamps();
    }

    public function blockedByUsers(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'user_blocks',
            'blocked_id',
            'blocker_id',
        )->withTimestamps();
    }

    public function displayName(): string
    {
        return $this->name ?: ($this->username ? '@'.$this->username : $this->phone);
    }

    public function isAdmin(): bool
    {
        return (bool) $this->is_admin;
    }

    public function isBanned(): bool
    {
        return $this->banned_at !== null;
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    public function hasWalletPin(): bool
    {
        return filled($this->wallet_pin_hash);
    }

    public function genderLabel(): ?string
    {
        return $this->gender === null
            ? null
            : ucfirst(str_replace('_', ' ', $this->gender));
    }

    public function accountTypeLabel(): string
    {
        return self::ACCOUNT_TYPE_LABELS[$this->account_type]
            ?? self::ACCOUNT_TYPE_LABELS[self::ACCOUNT_TYPE_NORMAL];
    }

    /**
     * Canonical list returned to clients when they ask which profile types
     * a user may declare at registration or switch to later.
     *
     * @return list<array{value: string, label: string, description: string}>
     */
    public static function accountTypeOptions(): array
    {
        return array_map(static fn (string $type): array => [
            'value' => $type,
            'label' => self::ACCOUNT_TYPE_LABELS[$type],
            'description' => self::ACCOUNT_TYPE_DESCRIPTIONS[$type],
        ], self::ACCOUNT_TYPES);
    }

    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    public function hasBlocked(int $userId): bool
    {
        return $this->blockedUsers()->whereKey($userId)->exists();
    }

    public function isBlockedBy(int $userId): bool
    {
        return $this->blockedByUsers()->whereKey($userId)->exists();
    }

    public function hasInContacts(int $userId): bool
    {
        return Contact::query()
            ->where('user_id', $this->id)
            ->where('matched_user_id', $userId)
            ->exists();
    }
}
