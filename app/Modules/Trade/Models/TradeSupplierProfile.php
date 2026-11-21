<?php

namespace App\Modules\Trade\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeSupplierProfile extends Model
{
    public const TYPE_MANUFACTURER = 'manufacturer';

    public const TYPE_WHOLESALER = 'wholesaler';

    public const TYPE_DISTRIBUTOR = 'distributor';

    public const TYPE_EXPORTER = 'exporter';

    public const TYPE_IMPORTER = 'importer';

    public const TYPE_TRADING_COMPANY = 'trading_company';

    public const TYPE_AGENT = 'agent';

    public const TYPE_COOPERATIVE = 'cooperative';

    public const TYPE_SERVICE_PROVIDER = 'service_provider';

    public const TYPE_GOVERNMENT_SUPPLIER = 'government_supplier';

    public const TYPES = [
        self::TYPE_MANUFACTURER,
        self::TYPE_WHOLESALER,
        self::TYPE_DISTRIBUTOR,
        self::TYPE_EXPORTER,
        self::TYPE_IMPORTER,
        self::TYPE_TRADING_COMPANY,
        self::TYPE_AGENT,
        self::TYPE_COOPERATIVE,
        self::TYPE_SERVICE_PROVIDER,
        self::TYPE_GOVERNMENT_SUPPLIER,
    ];

    /**
     * Incoterms 2020 codes accepted on supplier profiles.
     *
     * @var list<string>
     */
    public const INCOTERMS = [
        'EXW', 'FCA', 'FAS', 'FOB', 'CFR', 'CIF', 'CPT', 'CIP', 'DAP', 'DPU', 'DDP',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'organization_id',
        'business_type',
        'year_established',
        'factory_area_sqm',
        'employee_count',
        'production_lines',
        'main_markets',
        'certifications',
        'port_of_loading',
        'incoterms',
        'payment_terms',
        'lead_time_days',
        'sample_available',
        'oem_odm',
        'capabilities',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year_established' => 'integer',
            'factory_area_sqm' => 'integer',
            'employee_count' => 'integer',
            'production_lines' => 'integer',
            'main_markets' => 'array',
            'certifications' => 'array',
            'incoterms' => 'array',
            'payment_terms' => 'array',
            'oem_odm' => 'array',
            'lead_time_days' => 'integer',
            'sample_available' => 'boolean',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'organization_id');
    }
}
