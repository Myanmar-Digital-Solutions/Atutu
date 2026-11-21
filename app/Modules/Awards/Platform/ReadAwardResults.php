<?php

namespace App\Modules\Awards\Platform;

use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardResult;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;

/**
 * The published answer to "who won?".
 *
 * An artist card in Shop or a highlight on the event page wants the trophy line, not
 * the ballot machinery, and it must never be able to reach a result that is still
 * sealed — so the only rows this door can serve are the ones an operator opened.
 */
final class ReadAwardResults implements CapabilityHandler
{
    private const SELECTORS = ['edition_id', 'edition_slug', 'category_id', 'nominee_id'];

    public function capability(): string
    {
        return 'awards.results';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'edition_id' => ['nullable', 'integer', 'min:1'],
            'edition_slug' => ['nullable', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'nominee_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $asked = array_values(array_filter(
            self::SELECTORS,
            fn (string $key): bool => $request->has($key),
        ));

        if ($asked === []) {
            return CapabilityResult::denied('awards.results needs an edition, a category or a nominee to ask about.');
        }

        $edition = null;

        if ($request->has('edition_slug')) {
            $edition = AwardEdition::query()->where('slug', (string) $request->string('edition_slug'))->first();

            if ($edition === null) {
                return CapabilityResult::failed('No such award edition.', 422, ['edition_slug' => $request->string('edition_slug')]);
            }
        } elseif ($request->has('edition_id')) {
            $edition = AwardEdition::query()->find((int) $request->int('edition_id'));
        }

        $query = AwardResult::query()
            ->revealed()
            ->with(['category:id,name,slug', 'nominee:id,name,name_myanmar,cover_image_url'])
            ->orderBy('award_category_id')
            ->orderBy('placement')
            ->limit(100);

        if ($edition !== null) {
            $query->where('award_edition_id', $edition->id);
        }

        if ($request->has('category_id')) {
            $query->where('award_category_id', (int) $request->int('category_id'));
        }

        if ($request->has('nominee_id')) {
            $query->where('award_nominee_id', (int) $request->int('nominee_id'));
        }

        $rows = $query->get();

        return CapabilityResult::ok([
            'edition' => $edition === null ? null : [
                'id' => (int) $edition->id,
                'slug' => $edition->slug,
                'title' => $edition->title,
                'year' => $edition->year,
            ],
            'results' => $rows->map(fn (AwardResult $result): array => [
                'category_id' => (int) $result->award_category_id,
                'category' => $result->category?->name,
                'nominee_id' => (int) $result->award_nominee_id,
                'name' => $result->nominee?->name,
                'name_myanmar' => $result->nominee?->name_myanmar,
                'cover_image_url' => $result->nominee?->cover_image_url,
                'placement' => (int) $result->placement,
                'votes' => (int) $result->votes_total,
                'final_score' => (float) $result->final_score,
                'is_winner' => (bool) $result->is_winner,
                'revealed_at' => $result->revealed_at?->toIso8601String(),
            ])->all(),
        ], $rows->isEmpty() ? 'Nothing has been announced for this award yet.' : 'Results published.');
    }
}
