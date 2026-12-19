<?php

namespace App\Modules\Voice\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A point inside a recording the member wanted back.
 *
 * The label is optional by design: pressing a mark button during a lecture is a
 * two-handed job, and the timestamp alone is worth having. Naming it later, from the
 * playback screen, is the cheap path.
 */
class VoiceMark extends Model
{
    /** @var list<string> */
    protected $fillable = ['recording_id', 'position_ms', 'label'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['position_ms' => 'integer'];
    }

    public function recording(): BelongsTo
    {
        return $this->belongsTo(VoiceRecording::class, 'recording_id');
    }

    public function seconds(): int
    {
        return (int) intdiv((int) $this->position_ms, 1000);
    }
}
