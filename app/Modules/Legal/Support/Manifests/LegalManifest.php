<?php

namespace App\Modules\Legal\Support\Manifests;

use App\Modules\Legal\Models\LegalMatter;
use App\Modules\Legal\Models\LegalUpdate;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Legal matters a lawyer runs for a client, with the retainer held until the case ends.
 *
 * A matter names both sides, so the tile reports the two things that actually need
 * the member: a hearing that is close, and the cases waiting to be worked.
 */
final class LegalManifest extends AbstractMiniAppModule
{
    protected string $slug = 'legal';

    protected string $name = 'Legal';

    protected string $description = 'Run a client matter through to judgement, with the retainer held until it closes.';

    protected string $icon = 'gavel';

    protected string $color = '#475569';

    protected int $position = 48;

    protected string $module = 'Legal';

    protected bool $financial = true;

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund', 'notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'legal', label: 'Legal'),
            'matter' => MiniAppLink::make('matter', 'legal-matter', ['matter_id', 'id'], label: 'Legal matter'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('legal.', 'legal.matter', ['matter_id'], 'matter_id'),
        ];
    }

    public function entities(): array
    {
        return ['legal.matter'];
    }

    public function relatedApps(): array
    {
        return ['hireme', 'wallet', 'chat'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $hearings = LegalUpdate::query()
            ->where('kind', LegalUpdate::KIND_HEARING)
            ->whereBetween('hearing_at', [now(), now()->addWeek()])
            ->whereHas('matter', fn (Builder $query) => $this->participant($query, $user))
            ->count();

        if ($hearings > 0) {
            return $this->entry(
                $this->count($hearings, 'hearing').' this week',
                StatusTone::INFO,
                $hearings,
            );
        }

        $running = LegalMatter::query()
            ->where('lawyer_id', $user->id)
            ->active()
            ->count();

        if ($running > 0) {
            return $this->entry($this->count($running, 'matter').' to run', StatusTone::NEUTRAL, $running);
        }

        $filed = LegalMatter::query()
            ->where('client_id', $user->id)
            ->active()
            ->count();

        return $filed > 0
            ? $this->entry($this->count($filed, 'matter').' open', StatusTone::NEUTRAL)
            : null;
    }

    private function participant(Builder $query, User $user): void
    {
        $query->where(fn (Builder $side) => $side
            ->where('lawyer_id', $user->id)
            ->orWhere('client_id', $user->id));
    }
}
