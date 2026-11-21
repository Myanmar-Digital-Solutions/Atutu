<?php

namespace App\Modules\Mindfulness\Support\Manifests;

use App\Modules\Mindfulness\Models\MeditationSession;
use App\Modules\Mindfulness\Models\PadedSession;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Padee counting, Dhamma reading, guided meditation, Dhamma AI and Q&A.
 */
final class MindfulnessManifest extends AbstractMiniAppModule
{
    protected string $slug = 'mindfulness';

    protected string $name = 'Mindfulness';

    protected string $description = 'Padee counting, guided meditation, Dhamma AI assistant, monk Q&A, books, talks and videos.';

    protected string $icon = 'self_improvement';

    protected string $color = '#4D7C0F';

    protected int $position = 22;

    protected string $module = 'Mindfulness';

    public function consumes(): array
    {
        return ['rewards.award'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'mindfulness', label: 'Mindfulness'),
            'meditation' => MiniAppLink::make('meditation', 'mindfulness', label: 'Meditation'),
            'ai' => MiniAppLink::make('ai', 'mindfulness', label: 'Dhamma AI'),
            'qa' => MiniAppLink::make('qa', 'mindfulness', label: 'Dhamma Q&A'),
            'session' => MiniAppLink::make('session', 'mindfulness', ['id', 'paded_session_id'], label: 'Practice'),
        ];
    }

    public function entities(): array
    {
        return ['mindfulness.session', 'mindfulness.ai_message', 'mindfulness.monk_question'];
    }

    public function relatedApps(): array
    {
        return ['books', 'rewards', 'moments', 'dictionary'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $beads = (int) PadedSession::query()
            ->where('user_id', $user->id)
            ->whereDate('started_at', today())
            ->sum('bead_count');

        $meditated = MeditationSession::query()
            ->where('user_id', $user->id)
            ->whereDate('started_at', today())
            ->exists();

        if ($beads > 0) {
            return $this->entry($this->number($beads).' beads today', StatusTone::NEUTRAL);
        }

        if ($meditated) {
            return $this->entry('Meditated today', StatusTone::POSITIVE);
        }

        return null;
    }
}
