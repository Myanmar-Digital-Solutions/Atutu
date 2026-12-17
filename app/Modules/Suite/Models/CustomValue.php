<?php

namespace App\Modules\Suite\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer to one custom field on one record.
 */
class CustomValue extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'suite_custom_values';

    protected $fillable = [
        'workspace_id',
        'custom_field_id',
        'subject_type',
        'subject_id',
        'value',
    ];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(CustomField::class, 'custom_field_id');
    }
}
