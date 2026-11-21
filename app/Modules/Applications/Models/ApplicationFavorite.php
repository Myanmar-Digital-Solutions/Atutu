<?php

namespace App\Modules\Applications\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicationFavorite extends Model
{
    use BelongsToWorkspace;

    protected $table = 'application_favorites';

    protected $fillable = [
        'user_id',
        'app',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
