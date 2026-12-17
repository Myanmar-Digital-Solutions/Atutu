<?php

namespace App\Modules\Awards\Support\Manifests;

use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Award seasons: the shortlist, the fan vote and the night the envelopes open.
 *
 * The ceremony itself is a Bookings event with a live stream; this app is the second
 * screen that makes a television broadcast interactive, so its money and its
 * timestamps belong to the votes, not to the tickets.
 */
final class AwardsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'awards';

    protected string $name = 'Awards';

    protected string $description = 'Vote for your favourites and follow the results live.';

    protected string $icon = 'trophy';

    protected string $color = '#D4A017';

    protected int $position = 42;

    protected string $module = 'Awards';

    public function provides(): array
    {
        return ['awards.vote', 'awards.results'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'awards', label: 'Awards'),
            'edition' => MiniAppLink::make('edition', 'awards', ['id', 'edition_id', 'slug'], label: 'Award ceremony'),
            'category' => MiniAppLink::make('category', 'awards', ['category_id', 'edition_id'], label: 'Award category'),
            'nominee' => MiniAppLink::make('nominee', 'awards', ['nominee_id', 'category_id', 'edition_id'], label: 'Nominee'),
            'ballot' => MiniAppLink::make('ballot', 'awards', ['edition_id', 'id', 'slug'], 'My ballot', defaults: ['view' => 'ballot']),
            'votes' => MiniAppLink::make('votes', 'awards', label: 'My votes', defaults: ['view' => 'votes']),
            'impact' => MiniAppLink::make('impact', 'awards', label: 'My impact', defaults: ['view' => 'impact']),
            'rules' => MiniAppLink::make('rules', 'awards', ['edition_id', 'id', 'slug'], label: 'Rules and judging', defaults: ['view' => 'rules']),
            'results' => MiniAppLink::make('results', 'awards', ['edition_id', 'id', 'slug'], label: 'Results wall', defaults: ['view' => 'results']),
            'hall' => MiniAppLink::make('hall', 'awards', label: 'Hall of fame', defaults: ['view' => 'hall']),
            'nominations' => MiniAppLink::make('nominations', 'awards', ['edition_id', 'id', 'slug'], label: 'Fan nominations', defaults: ['view' => 'nominations']),
            'supporters' => MiniAppLink::make('supporters', 'awards', ['edition_id', 'id', 'slug'], label: 'Top supporters', defaults: ['view' => 'supporters']),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('award.won', 'awards.nominee', ['nominee_id', 'category_id', 'edition_id']),
            NotificationRoute::for('award.settled', 'awards.edition', ['edition_id']),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'editions',
                'Award ceremonies',
                AwardEdition::class,
                ['title', 'title_myanmar', 'description', 'host_name', 'broadcaster_name', 'city'],
                'edition',
                'title',
                ['edition_id' => 'id'],
                'city',
                'publiclyListed',
            ),
            MiniAppSearch::make(
                'nominees',
                'Nominees',
                AwardNominee::class,
                ['name', 'name_myanmar', 'work_title', 'bio'],
                'nominee',
                'name',
                ['nominee_id' => 'id', 'category_id' => 'award_category_id'],
                'work_title',
                'shortlisted',
            ),
        ];
    }

    public function entities(): array
    {
        return ['award.vote'];
    }

    public function relatedApps(): array
    {
        return ['events', 'music', 'shop', 'moments'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $voted = AwardVote::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subDay())
            ->count();

        if ($voted > 0) {
            return $this->entry($this->count($voted, 'vote').' in the last day', StatusTone::POSITIVE, $voted);
        }

        $open = AwardEdition::query()->openForVoting()->count();

        return $open > 0
            ? $this->entry($this->count($open, 'ceremony').' open', StatusTone::INFO, $open)
            : null;
    }
}
