<?php

namespace App\Modules\Mindfulness\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeditationSession extends Model
{
    public const TYPE_MINDFULNESS = 'mindfulness';

    public const TYPE_BREATHING = 'breathing';

    public const TYPE_LOVING_KINDNESS = 'loving_kindness';

    public const TYPE_STRESS_RELIEF = 'stress_relief';

    public const TYPES = [
        self::TYPE_MINDFULNESS,
        self::TYPE_BREATHING,
        self::TYPE_LOVING_KINDNESS,
        self::TYPE_STRESS_RELIEF,
    ];

    public const TYPE_META = [
        self::TYPE_MINDFULNESS => [
            'label' => 'Mindfulness Meditation',
            'label_myanmar' => 'သတိပဋ္ဌာန်တရား',
            'icon' => 'lotus',
            'description' => 'Observe body, feelings, mind and dhammas',
            'description_myanmar' => 'ကာယ၊ ဝေဒနာ၊ စိတ်၊ ဓမ္မတို့ကို သတိဖြင့် လေ့လာခြင်း',
        ],
        self::TYPE_BREATHING => [
            'label' => 'Breathing Meditation',
            'label_myanmar' => 'အသက်ရှူလေ့ကျင့်ခြင်း',
            'icon' => 'breathing',
            'description' => 'Ānāpānasati — calm the mind with the breath',
            'description_myanmar' => 'အာနာပါနဿတိ — အသက်ရှူမှုနှင့်အတူ စိတ်တည်ငြိမ်ခြင်း',
        ],
        self::TYPE_LOVING_KINDNESS => [
            'label' => 'Loving-Kindness',
            'label_myanmar' => 'မေတ္တာဘာဝနာ',
            'icon' => 'heart',
            'description' => 'Mettā bhāvanā for all beings',
            'description_myanmar' => 'သတ္တဝါအားလုံးအပေါ် မေတ္တာပွားများခြင်း',
        ],
        self::TYPE_STRESS_RELIEF => [
            'label' => 'Stress Relief',
            'label_myanmar' => 'စိတ်ဖိစီးမှုလျှော့ချခြင်း',
            'icon' => 'balance',
            'description' => 'Release tension and rest the mind',
            'description_myanmar' => 'စိတ်ဖိစီးမှုကို ပြေလည်စေပြီး စိတ်အားနားခြင်း',
        ],
    ];

    protected $table = 'mindfulness_meditation_sessions';

    protected $fillable = [
        'user_id',
        'client_uuid',
        'meditation_type',
        'item_id',
        'duration_seconds',
        'is_completed',
        'mood_note',
        'started_at',
        'ended_at',
    ];

    protected function casts(): array
    {
        return [
            'item_id' => 'integer',
            'duration_seconds' => 'integer',
            'is_completed' => 'boolean',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(MindfulnessItem::class, 'item_id');
    }

    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('meditation_type', $type);
    }
}
