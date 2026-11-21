<?php

namespace App\Modules\Suite\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One JSON bag of per-app configuration per workspace: invoice numbering and tax
 * registration in Books, pipelines in CRM, queues and SLA in Desk, branding in the
 * help centre. A missing row resolves to the app's documented defaults.
 */
class SuiteSetting extends Model
{
    protected $table = 'suite_settings';

    protected $fillable = [
        'workspace_id',
        'app',
        'settings',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }
}
