<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Shop\Models\MusicTip;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\MusicTipService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * A singer performs and a neighbour tips the set.
 *
 * The tip service moves the money fan to artist through the real wallet ledger,
 * so this activity reports no amount of its own.
 */
class PerformMusic extends SimActivity
{
    use Townsquare;

    public function __construct(private readonly MusicTipService $tips) {}

    public function key(): string
    {
        return 'work.music.perform';
    }

    public function title(): string
    {
        return 'perform and collect tips';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'shop';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['singer'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 90;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 12, Needs::SOCIAL => 10, Needs::LEISURE => 4];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['social' => .9, 'hedonist' => .6];
    }

    public function hours(): array
    {
        return [[11, 22]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 15000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'One set a day.';
        }

        if ($this->friend($citizen, $ctx)?->user === null) {
            return 'No neighbour came to listen.';
        }

        if ($this->studio($citizen) === null) {
            return 'No artist studio yet.';
        }

        return null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $fan = $this->friend($citizen, $ctx);
        $studio = $this->studio($citizen);

        if ($fan?->user === null || $citizen->user === null || $studio === null) {
            return ActivityOutcome::skipped($this->title(), 'No one came to listen.');
        }

        [$vendor, $track] = $studio;

        $venues = ['the tea shop down the road', 'a wedding in '.$fan->personaValue('home_area', 'Yangon'), 'the night market stage', 'a monastery fundraiser'];

        $tip = $this->tips->tip($fan->user, $vendor, [
            'amount' => $ctx->rng->between('tip', 2000, 15000),
            'message' => 'Heard you at '.$ctx->rng->pick('venue', $venues).' — that song stayed with me.',
            'product_id' => $track->id,
        ]);

        return ActivityOutcome::acted(
            title: 'performed for '.$fan->user->displayName(),
            entityType: MusicTip::class,
            entityId: $tip->id,
            counterpartyUserId: $fan->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'tip' => (int) $tip->amount,
                'net' => (int) $tip->net_amount,
                'track' => $track->name,
            ],
        );
    }

    /**
     * @return array{0: Vendor, 1: Product}|null
     */
    private function studio(SimCitizen $citizen): ?array
    {
        if ($citizen->user === null) {
            return null;
        }

        $vendor = Vendor::query()
            ->where('user_id', $citizen->user->id)
            ->where('vendor_type', Vendor::TYPE_ARTIST)
            ->active()
            ->first();

        if ($vendor === null) {
            return null;
        }

        $track = Product::query()
            ->where('vendor_id', $vendor->id)
            ->where('product_type', Product::TYPE_MUSIC)
            ->where('is_active', true)
            ->first();

        return $track === null ? null : [$vendor, $track];
    }
}
