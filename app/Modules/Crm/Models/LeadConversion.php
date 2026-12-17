<?php

namespace App\Modules\Crm\Models;

use App\Modules\Accounting\Models\Party;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The moment a lead stopped being a lead, written once.
 *
 * Which contact it became, which deal came with it and who pressed the button —
 * the lead row carries the same facts for a fast read, but this row is the proof,
 * and its unique (workspace, lead) pair is what a second conversion clicks
 * against. A retried request, a double-click and an automation that fires on the
 * same save all meet that index rather than making a second customer in Books.
 */
class LeadConversion extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_lead_conversions';

    protected $fillable = [
        'workspace_id',
        'lead_id',
        'party_id',
        'deal_id',
        'actor_member_id',
        'converted_at',
    ];

    protected function casts(): array
    {
        return [
            'converted_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class, 'deal_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'actor_member_id');
    }
}
