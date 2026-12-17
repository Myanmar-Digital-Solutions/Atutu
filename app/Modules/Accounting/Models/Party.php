<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Shared\Support\Casts\EncryptedEmail;
use App\Modules\Shared\Support\Casts\EncryptedPhone;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A customer, a vendor, or — for the shop around the corner — both.
 */
class Party extends Model
{
    public const KIND_CUSTOMER = 'customer';

    public const KIND_VENDOR = 'vendor';

    public const KIND_BOTH = 'both';

    public const KINDS = [self::KIND_CUSTOMER, self::KIND_VENDOR, self::KIND_BOTH];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_parties';

    protected $fillable = [
        'workspace_id',
        'kind',
        'identifier',
        'name',
        'company',
        'tax_registration_number',
        'phone',
        'email',
        'address',
        'city',
        'user_id',
        'tax_rate_id',
        'terms_days',
        'opening_balance',
        'currency',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'terms_days' => 'integer',
            'opening_balance' => 'integer',
            // A contact belongs to somebody: the same rule the platform account uses.
            'phone' => EncryptedPhone::class,
            'email' => EncryptedEmail::class,
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'tax_rate_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'party_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'party_id');
    }

    public function journalLines(): MorphMany
    {
        return $this->morphMany(JournalLine::class, 'party');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeCustomers(Builder $query): Builder
    {
        return $query->whereIn('kind', [self::KIND_CUSTOMER, self::KIND_BOTH]);
    }

    public function scopeVendors(Builder $query): Builder
    {
        return $query->whereIn('kind', [self::KIND_VENDOR, self::KIND_BOTH]);
    }

    /**
     * Find the contact who owns an address — asked of the blind index, because
     * the column the database holds is ciphertext.
     */
    public function scopeByEmail(Builder $query, string $email): Builder
    {
        $index = BlindIndex::email($email);

        return $index === null
            ? $query->whereRaw('0 = 1')
            : $query->where('email_index', $index);
    }

    public function trades(string $kind): bool
    {
        return $this->kind === self::KIND_BOTH || $this->kind === $kind;
    }

    /**
     * The address is kept encrypted, so the only column a query can read is its
     * blind index — which therefore has to move whenever the address does.
     */
    public function setAttribute($key, $value)
    {
        $result = parent::setAttribute($key, $value);

        if ($key === 'email') {
            $this->attributes['email_index'] = BlindIndex::email($this->getAttribute('email'));
        }

        return $result;
    }
}
