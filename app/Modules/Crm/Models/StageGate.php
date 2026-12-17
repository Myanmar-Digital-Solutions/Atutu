<?php

namespace App\Modules\Crm\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a deal must already look like before it may stand on this stage.
 *
 * Three questions, in this order: did it come from a stage this one accepts a
 * move from, does the person holding it wear a role this stage admits, and are
 * the fields this stage is named for actually filled in. A null answer to the
 * first two means "no opinion" — an unset gate is an open door, not a locked
 * one — and an empty `required_fields` is the same as no gate at all.
 *
 * The gate never writes. It refuses, and says why in the sentence a manager
 * would have said, which is the whole reason `note` exists.
 */
class StageGate extends Model
{
    /**
     * The deal columns a gate may ask about, and the words it asks them in.
     */
    public const FIELDS = [
        'amount' => 'the deal value',
        'expected_close_on' => 'the expected close date',
        'party_id' => 'the contact it is with',
        'owner_member_id' => 'the person holding it',
        'currency' => 'the currency',
        'probability' => 'the odds',
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_stage_gates';

    protected $fillable = [
        'workspace_id',
        'pipeline_id',
        'stage_id',
        'required_fields',
        'min_amount',
        'allowed_roles',
        'allowed_from',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'required_fields' => 'array',
            'allowed_roles' => 'array',
            'allowed_from' => 'array',
            'min_amount' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class, 'pipeline_id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class, 'stage_id');
    }

    /**
     * Nothing asked, nothing to check.
     */
    public function isQuiet(): bool
    {
        return (array) $this->required_fields === []
            && (int) $this->min_amount <= 0
            && (array) $this->allowed_roles === []
            && (array) $this->allowed_from === [];
    }
}
