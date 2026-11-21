<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Services\DonationService;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * A social worker moves money for a cause: pick an open campaign and give what
 * the month allows.
 *
 * The wallet debit happens inside the donation service, so the outcome carries
 * no amount; the engine's estimateCost() is only the affordability gate.
 */
class RunDonationDrive extends SimActivity
{
    public function __construct(private readonly DonationService $donations) {}

    public function key(): string
    {
        return 'work.social.donate';
    }

    public function title(): string
    {
        return 'give to a cause';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_SOCIAL;
    }

    public function module(): ?string
    {
        return 'donations';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['social worker'];
    }

    public function minutes(): int
    {
        return 60;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::SOCIAL => 8, Needs::GROWTH => 4];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['social' => .9, 'industrious' => .5];
    }

    public function hours(): array
    {
        return [[9, 20]];
    }

    public function estimateCost(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(2000, intdiv((int) $citizen->personaValue('salary', 250000), 25));
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'Already gave this week\'s share today.';
        }

        if ($this->openCampaigns()->isEmpty()) {
            return 'No campaign is collecting right now.';
        }

        return null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        if ($citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'No account.');
        }

        $campaign = $ctx->rng->pick('campaign', $this->openCampaigns()->all());

        if ($campaign === null) {
            return ActivityOutcome::skipped($this->title(), 'No campaign is collecting right now.');
        }

        $causes = ['the flood relief effort', 'children\'s school kits', 'the clinic supply drive', 'food for the monastery', 'storm damage repairs'];

        $donation = $this->donations->donate($citizen->user, $campaign, [
            'amount' => $this->estimateCost($citizen, $ctx),
            'message' => 'From our street collection for '.$ctx->rng->pick('cause', $causes).'.',
            'anonymous' => false,
        ]);

        return ActivityOutcome::acted(
            title: 'gave to '.$campaign->title,
            entityType: Donation::class,
            entityId: $donation->id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'campaign' => $campaign->title,
                'amount' => (int) $donation->amount,
                'reference' => $donation->reference,
            ],
        );
    }

    /**
     * @return \Illuminate\Support\Collection<int, DonationCampaign>
     */
    private function openCampaigns(): \Illuminate\Support\Collection
    {
        return DonationCampaign::query()
            ->where('is_active', true)
            ->whereNull('closed_at')
            ->whereNull('paused_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (DonationCampaign $campaign): bool => $campaign->isOpen())
            ->values();
    }
}
