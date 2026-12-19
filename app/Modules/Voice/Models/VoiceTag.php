<?php

namespace App\Modules\Voice\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A member's own filing label.
 *
 * Tags are per-user rather than global on purpose: "client" means something different
 * to two members, and a shared vocabulary would either have to be policed or end up as
 * noise in someone else's filter row.
 */
class VoiceTag extends Model
{
    /** @var list<string> */
    protected $fillable = ['user_id', 'name', 'color'];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function recordings(): BelongsToMany
    {
        return $this->belongsToMany(VoiceRecording::class, 'voice_recording_tag', 'tag_id', 'recording_id');
    }
}
