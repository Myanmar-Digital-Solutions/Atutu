<?php

namespace App\Modules\Authorization\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

class FieldPermission extends Model
{
    use BelongsToWorkspace;

    public const RULE_HIDDEN = 'hidden';

    public const RULE_READONLY = 'readonly';

    public const RULES = [self::RULE_HIDDEN, self::RULE_READONLY];

    protected $table = 'suite_field_permissions';

    protected $fillable = [
        'app',
        'subject_type',
        'field',
        'rule',
        'min_role',
    ];
}
