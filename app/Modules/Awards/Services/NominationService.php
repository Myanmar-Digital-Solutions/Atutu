<?php

namespace App\Modules\Awards\Services;

use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardRound;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Lets the crowd propose nominees before the vote opens.
 *
 * A public nomination is a lead, not a ballot line: it lands as `nominated` and stays
 * off the ballot until an organiser shortlists it. Accepting a suggestion directly as a
 * nominee is how an awards show ends up with a ballot someone campaigned onto it three
 * weeks before voting opened.
 */
final class NominationService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function nominate(AwardEdition $edition, AwardCategory $category, User $user, array $data): AwardNominee
    {
        if (! $edition->nominationsOpen()) {
            throw ValidationException::withMessages(['nomination' => ['Nominations are closed for this award.']]);
        }

        if ($category->award_edition_id !== $edition->id) {
            throw ValidationException::withMessages(['category' => ['That category is not part of this award.']]);
        }

        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['Name the artist or work you are nominating.']]);
        }

        // Seconding an existing name spends the same allowance as raising a new one. The old
        // count looked only at rows the member created, so a campaign that pointed everybody at
        // a single artist never hit the ceiling at all — and each fan could push it again and
        // again. Supports are rows now, so both halves of the allowance are the same query.
        $used = AwardNominee::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [AwardNominee::STATUS_NOMINATED, AwardNominee::STATUS_SHORTLISTED])
            ->whereHas('category', fn ($query) => $query->where('award_edition_id', $edition->id))
            ->count();

        $supported = AwardNominee::query()
            ->whereIn('status', [AwardNominee::STATUS_NOMINATED, AwardNominee::STATUS_SHORTLISTED])
            ->whereHas('category', fn ($query) => $query->where('award_edition_id', $edition->id))
            ->whereHas('supports', fn ($query) => $query->where('user_id', $user->id))
            ->count();

        $allowance = max(1, (int) $edition->max_nominations_per_member);

        if ($used + $supported >= $allowance) {
            throw ValidationException::withMessages([
                'nomination' => ['You have used all '.$allowance.' of your nominations for this award.'],
            ]);
        }

        return DB::transaction(function () use ($category, $user, $data, $name): AwardNominee {
            $existing = AwardNominee::query()
                ->where('award_category_id', $category->id)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->first();

            // A second suggestion for the same nominee is support for that entry, not a
            // rival entry — that is what makes "most nominated" mean anything.
            if ($existing !== null) {
                $already = $existing->supports()->where('user_id', $user->id)->exists();

                if ($already) {
                    throw ValidationException::withMessages([
                        'nomination' => ['You have already nominated '.$name.' for this award.'],
                    ]);
                }

                $existing->supports()->create(['user_id' => $user->id]);
                $existing->increment('nominations_count');

                return $existing;
            }

            return AwardNominee::query()->create([
                'award_category_id' => $category->id,
                'vendor_id' => isset($data['vendor_id']) ? (int) $data['vendor_id'] : null,
                'user_id' => $user->id,
                'subject_user_id' => isset($data['subject_user_id']) ? (int) $data['subject_user_id'] : null,
                'name' => Str::limit($name, 160, ''),
                'name_myanmar' => isset($data['name_myanmar']) ? Str::limit((string) $data['name_myanmar'], 160, '') : null,
                'work_title' => isset($data['work_title']) ? Str::limit((string) $data['work_title'], 200, '') : null,
                'work_url' => filter_var((string) ($data['work_url'] ?? ''), FILTER_VALIDATE_URL) ?: null,
                'bio' => isset($data['reason']) ? Str::limit((string) $data['reason'], 1000, '') : null,
                'status' => AwardNominee::STATUS_NOMINATED,
                'nominations_count' => 1,
                'position' => 1000,
            ]);
        });
    }

    /**
     * Promote a suggestion the public raised into a real ballot line.
     */
    public function shortlist(AwardNominee $nominee): AwardNominee
    {
        $category = $nominee->category;

        if ($category !== null && $category->max_nominees > 0) {
            $seats = AwardNominee::query()
                ->where('award_category_id', $category->id)
                ->whereIn('status', [AwardNominee::STATUS_SHORTLISTED, AwardNominee::STATUS_WINNER])
                ->count();

            if ($nominee->status !== AwardNominee::STATUS_SHORTLISTED && $seats >= $category->max_nominees) {
                throw ValidationException::withMessages([
                    'nominee' => ['This category is already full at '.$category->max_nominees.' nominees.'],
                ]);
            }
        }

        $nominee->forceFill(['status' => AwardNominee::STATUS_SHORTLISTED])->save();

        return $nominee;
    }

    /**
     * Open the voting phase and create the round every ballot lands in, so an
     * organiser sets a window rather than hand-building a round row.
     */
    public function openVoting(AwardEdition $edition, ?AwardCategory $category, array $settings): AwardRound
    {
        $round = AwardRound::query()->create([
            'award_edition_id' => $edition->id,
            'award_category_id' => $category?->id,
            'name' => (string) ($settings['name'] ?? ($category?->name ?? $edition->title).' vote'),
            'kind' => AwardRound::KIND_VOTE,
            'starts_at' => $settings['starts_at'] ?? now(),
            'ends_at' => $settings['ends_at'] ?? null,
            'free_votes_per_member' => max(0, (int) ($settings['free_votes_per_member'] ?? config('atutu.awards.default_free_votes', 1))),
            'free_votes_per_day' => max(0, (int) ($settings['free_votes_per_day'] ?? 0)),
            'boost_allowed' => (bool) ($settings['boost_allowed'] ?? true),
            'max_boost_per_member' => max(0, (int) ($settings['max_boost_per_member'] ?? 0)),
            'votes_per_att' => max(0, (int) ($settings['votes_per_att'] ?? config('atutu.awards.boost.votes_per_att', 1))),
            'weight_multiplier' => max(1, (int) ($settings['weight_multiplier'] ?? 1)),
            'status' => AwardRound::STATUS_OPEN,
        ]);

        if ($edition->status !== AwardEdition::STATUS_VOTING) {
            $edition->forceFill(['status' => AwardEdition::STATUS_VOTING])->save();
        }

        return $round;
    }
}
