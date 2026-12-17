<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Models\LeadHistory;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The name that is already on the books.
 *
 * A lead list grows duplicates the same way a drawer grows paper: the same
 * person arrives twice through two channels, both go to the same seller, and one
 * of them is told the price was already agreed with somebody else. So a save that
 * looks like an existing lead is stopped rather than silently merged — the seller
 * is the one who knows whether it is the same person, and being shown the number
 * it would repeat is what lets them say so.
 *
 * Three things make a match, any one of them enough: the same email, the same
 * phone (its last seven digits, because 09 and +95 9 are one number typed two
 * ways), or the same person at the same company. A bare name is never a match:
 * two Thida Aungs in Yangon is not a coincidence, it is Myanmar.
 */
class LeadDuplicateService
{
    /**
     * How many copies one fold may take. More than this and the screen asking for
     * the decision stops being a list a person has read.
     */
    public const MAX_MERGE = 10;

    public function __construct(private readonly LeadHistoryService $history) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @return Collection<int, Lead>
     */
    public function candidates(SuiteWorkspace $workspace, array $attributes, ?int $ignoreId = null): Collection
    {
        $email = $this->email($attributes['email'] ?? null);
        $numbers = array_values(array_filter([
            $this->phone($attributes['phone'] ?? null),
            $this->phone($attributes['mobile'] ?? null),
        ]));
        $name = $this->words($attributes['name'] ?? null);
        $company = $this->words($attributes['company'] ?? null);

        if ($email === null && $numbers === [] && ($name === null || $company === null)) {
            return new Collection;
        }

        return Lead::query()
            ->with('owner.user')
            ->where('workspace_id', $workspace->id)
            ->when($ignoreId !== null, static fn ($query) => $query->whereKeyNot($ignoreId))
            ->where('status', '!=', Lead::STATUS_DUPLICATE)
            ->where(static function ($query) use ($email, $numbers, $name, $company): void {
                if ($email !== null) {
                    $query->orWhereRaw('lower(email) = ?', [$email]);
                }

                foreach ($numbers as $digits) {
                    $query->orWhere('phone', $digits)->orWhere('mobile', $digits);

                    if (mb_strlen($digits) >= 7) {
                        $tail = mb_substr($digits, -7);
                        // substr(x, -7) rather than RIGHT(): MariaDB has both and
                        // the test database only has one.
                        $query->orWhereRaw('substr(phone, -7) = ?', [$tail]);
                        $query->orWhereRaw('substr(mobile, -7) = ?', [$tail]);
                    }
                }

                if ($name !== null && $company !== null) {
                    $query->orWhereRaw('lower(name) = ?', [$name]);
                    $query->whereRaw('lower(company) = ?', [$company]);
                }
            })
            ->orderBy('id')
            ->limit(6)
            ->get();
    }

    /**
     * Why a row matched, so the message can say it rather than guess it.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    public function reasons(array $attributes, Lead $candidate): array
    {
        $reasons = [];

        if ($this->email($attributes['email'] ?? null) !== null
            && $this->email($attributes['email'] ?? null) === $this->email($candidate->email)) {
            $reasons[] = 'email';
        }

        foreach (array_filter([$this->phone($attributes['phone'] ?? null), $this->phone($attributes['mobile'] ?? null)]) as $digits) {
            foreach (array_filter([$this->phone($candidate->phone), $this->phone($candidate->mobile)]) as $other) {
                if ($digits === $other || (mb_strlen($digits) >= 7 && mb_substr($digits, -7) === mb_substr($other, -7))) {
                    $reasons[] = 'phone';

                    break 2;
                }
            }
        }

        if ($this->words($candidate->company) !== null
            && $this->words($attributes['name'] ?? null) === $this->words($candidate->name)
            && $this->words($attributes['company'] ?? null) === $this->words($candidate->company)) {
            $reasons[] = 'name and company';
        }

        return $reasons === [] ? ['a detail that matches'] : array_values(array_unique($reasons));
    }

    /**
     * Stop a save that would double the list, unless the seller says it is two
     * different people.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function assert(
        SuiteWorkspace $workspace,
        array $attributes,
        ?int $ignoreId = null,
        bool $allowDuplicate = false,
    ): void {
        if ($allowDuplicate) {
            return;
        }

        $found = $this->candidates($workspace, $attributes, $ignoreId);

        if ($found->isEmpty()) {
            return;
        }

        $first = $found->first();

        throw ValidationException::withMessages([
            'email' => [sprintf(
                '%s (%s) already holds this lead here, matched by %s. Save with allow_duplicate if they really are '
                .'two different people, or mark this one a duplicate of that lead.',
                $first->name,
                $first->number ?: 'lead '.$first->id,
                implode(' and ', $this->reasons($attributes, $first)),
            )],
        ]);
    }

    /**
     * Park a lead against the one it repeats: the original keeps being worked,
     * this row stops and records what it was a second copy of.
     */
    public function mark(SuiteWorkspace $workspace, Lead $lead, Lead $original, ?SuiteMember $actor = null): Lead
    {
        if ((int) $lead->id === (int) $original->id) {
            throw ValidationException::withMessages(['duplicate_of_lead_id' => ['A lead cannot be a copy of itself.']]);
        }

        if ($lead->isConverted()) {
            throw ValidationException::withMessages(['lead' => ['A converted lead is already a contact — it is not a copy.']]);
        }

        $lead->forceFill([
            'status' => Lead::STATUS_DUPLICATE,
            'duplicate_of_lead_id' => $original->id,
        ])->save();

        $this->history->record(
            $workspace,
            $lead,
            $actor,
            LeadHistory::ACTION_MARKED_DUPLICATE,
            [],
            'Copy of '.($original->number ?: 'lead '.$original->id),
        );

        return $lead->fresh();
    }

    /**
     * The rows a warning is about, in the shape a screen lists them in.
     *
     * @param  Collection<int, Lead>  $found
     * @return list<array<string, mixed>>
     */
    public function describe(Collection $found): array
    {
        return $found->map(static fn (Lead $lead): array => [
            'id' => (int) $lead->id,
            'number' => $lead->number,
            'name' => $lead->name,
            'company' => $lead->company,
            'status' => $lead->status,
            'owner' => $lead->owner?->user?->name,
        ])->values()->all();
    }

    /**
     * The copies a manager has to decide about, gathered into sets.
     *
     * A bounded scan rather than a SQL group: the match that matters is a phone
     * number's last seven digits, which two spellings of the same number will not
     * group on until PHP has looked at them. Two thousand rows is a list a person
     * can still read; a workspace with more than that should merge from the report
     * page one page at a time rather than be handed a wall.
     *
     * @return list<array<string, mixed>>
     */
    public function groups(SuiteWorkspace $workspace, int $limit = 25): array
    {
        $rows = Lead::query()
            ->with('owner.user')
            ->where('workspace_id', $workspace->id)
            ->where('status', '!=', Lead::STATUS_DUPLICATE)
            ->orderBy('id')
            ->limit(2000)
            ->get();

        $parent = [];
        $find = static function (int $id) use (&$parent, &$find): int {
            $parent[$id] ??= $id;

            return $parent[$id] === $id ? $id : $parent[$id] = $find($parent[$id]);
        };
        $union = static function (int $a, int $b) use (&$parent, $find): void {
            $a = $find($a);
            $b = $find($b);

            if ($a !== $b) {
                $parent[max($a, $b)] = min($a, $b);
            }
        };

        // Two leads are one set when they share a key: an email, a phone's last
        // seven digits, or a name at the same company.
        $keys = [];

        foreach ($rows as $lead) {
            $id = (int) $lead->id;
            $find($id);

            foreach ($this->matchKeys($lead) as $key) {
                if (isset($keys[$key])) {
                    $union($id, $keys[$key]);
                } else {
                    $keys[$key] = $id;
                }
            }
        }

        $sets = [];

        foreach ($rows as $lead) {
            $sets[$find((int) $lead->id)][] = $lead;
        }

        $groups = [];

        foreach ($sets as $members) {
            if (count($members) < 2) {
                continue;
            }

            usort($members, static fn (Lead $a, Lead $b): int => $a->id <=> $b->id);

            $groups[] = [
                'keep_id' => (int) $members[0]->id,
                'matched_by' => array_slice(array_values(array_unique(array_merge([], ...array_map(
                    fn (Lead $lead): array => array_map(
                        fn (string $key): string => $this->phrase($key),
                        $this->matchKeys($lead),
                    ),
                    $members,
                )), SORT_STRING)), 0, 4),
                'oldest_on' => $members[0]->created_at?->toDateString(),
                'leads' => $this->describe(new Collection($members)),
            ];
        }

        usort($groups, static fn (array $a, array $b): int => [count($b['leads']), $a['oldest_on']] <=> [count($a['leads']), $b['oldest_on']]);

        return array_slice($groups, 0, max(1, min($limit, 100)));
    }

    /**
     * Fold copies into the lead that stays.
     *
     * Nothing is deleted, which is the whole point: a merged lead becomes a
     * duplicate of the keeper, so the name, the notes and the trail somebody typed
     * over three months are still there to be read — they simply stop being work.
     * What was pointed at the copy is pointed at the keeper, and where both held
     * an answer to the same question the keeper's own answer wins, because the
     * keeper is the record the merchant chose to keep.
     *
     * @return array{lead: Lead, merged: list<int>, filled: list<string>, moved: array<string, int>}
     */
    public function merge(SuiteWorkspace $workspace, Lead $keep, array $mergeIds, ?SuiteMember $actor = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($id): int => (int) $id,
            $mergeIds,
        ))));
        $ids = array_values(array_diff($ids, [(int) $keep->id]));

        if ($ids === []) {
            throw ValidationException::withMessages(['lead_ids' => ['Name at least one lead to fold into this one.']]);
        }

        if (count($ids) > self::MAX_MERGE) {
            throw ValidationException::withMessages(['lead_ids' => ['One merge takes '.self::MAX_MERGE.' copies at most.']]);
        }

        if ($keep->isConverted()) {
            throw ValidationException::withMessages([
                'lead' => ['This lead is already a contact of the business. Fold the copies in before it converts.'],
            ]);
        }

        // A lead already filed as a copy has stopped being work, so folding into it
        // would park the kept record behind a row nobody is calling.
        if ($keep->status === Lead::STATUS_DUPLICATE) {
            throw ValidationException::withMessages([
                'lead' => [sprintf(
                    '%s is itself filed as a copy of %s. Fold the copies into that lead instead.',
                    $keep->name,
                    $keep->duplicateOf?->number ?: 'the lead it repeats',
                )],
            ]);
        }

        $copies = Lead::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->get();

        if ($copies->count() !== count($ids)) {
            throw ValidationException::withMessages(['lead_ids' => ['One of those leads is not in this workspace.']]);
        }

        foreach ($copies as $copy) {
            if ($copy->isConverted()) {
                throw ValidationException::withMessages([
                    'lead_ids' => [$copy->name.' is already a contact, so it is not a copy. Merge the two contacts in Books instead.'],
                ]);
            }
        }

        $filled = $this->fillBlanks($keep, $copies);

        $moved = BusinessSchema::transaction(function () use ($workspace, $keep, $copies, $actor, $ids): array {
            $moved = $this->repoint($workspace, (int) $keep->id, $copies);

            foreach ($copies as $copy) {
                $this->mark($workspace, $copy, $keep->fresh(), $actor);
            }

            return $moved + ['copies' => count($ids)];
        });

        $keep = $keep->fresh();

        // The blank-filling is reported in the payload rather than diffed here: by
        // the time this line is written the keeper already carries the values it
        // took, so a before/after pair would have to be remembered from earlier.
        $this->history->record(
            $workspace,
            $keep,
            $actor,
            LeadHistory::ACTION_MERGED,
            [],
            'Folded in '.$copies->count().' lead(s): '.$copies->pluck('name')->implode(', '),
        );

        return [
            'lead' => $keep,
            'merged' => array_map('intval', $copies->pluck('id')->all()),
            'filled' => $filled,
            'moved' => $moved,
        ];
    }

    /**
     * The keys this lead would be found by.
     *
     * @return list<string>
     */
    private function matchKeys(Lead $lead): array
    {
        $keys = [];

        if (($email = $this->email($lead->email)) !== null) {
            $keys[] = 'email:'.$email;
        }

        foreach ([$lead->phone, $lead->mobile] as $number) {
            $digits = $this->phone($number);

            if ($digits !== null && mb_strlen($digits) >= 7) {
                $keys[] = 'phone:'.mb_substr($digits, -7);
            }
        }

        $name = $this->words($lead->name);
        $company = $this->words($lead->company);

        if ($name !== null && $company !== null) {
            $keys[] = 'who:'.$name.'@'.$company;
        }

        return $keys;
    }

    /**
     * Why two rows are one set, said the way a person reading the report would
     * say it: the report is shown to whoever has to decide, not to the code.
     */
    private function phrase(string $key): string
    {
        [$kind, $value] = explode(':', $key, 2);

        return match ($kind) {
            'email' => 'the same email address',
            'phone' => 'the same number ending '.$value,
            default => 'the same name at the same company',
        };
    }

    /**
     * A keeper with no phone takes the copy's phone; one with a phone keeps its own.
     *
     * @param  Collection<int, Lead>  $copies
     * @return list<string>
     */
    private function fillBlanks(Lead $keep, Collection $copies): array
    {
        $fields = [
            'company', 'email', 'phone', 'mobile', 'website', 'industry',
            'country', 'state', 'city', 'address', 'notes', 'source', 'owner_member_id',
        ];
        $filled = [];

        foreach ($fields as $field) {
            if (trim((string) $keep->getAttribute($field)) !== '') {
                continue;
            }

            foreach ($copies as $copy) {
                $value = $copy->getAttribute($field);

                if (trim((string) $value) === '') {
                    continue;
                }

                $keep->forceFill([$field => $value]);
                $filled[] = $field;

                break;
            }
        }

        if ((int) $keep->rating === 0) {
            $best = (int) $copies->max('rating');

            if ($best > 0) {
                $keep->forceFill(['rating' => $best]);
                $filled[] = 'rating';
            }
        }

        if ((int) $keep->value === 0) {
            $best = (int) $copies->sum('value');

            if ($best > 0) {
                $keep->forceFill(['value' => $best]);
                $filled[] = 'value';
            }
        }

        $keep->save();

        return $filled;
    }

    /**
     * Point what hung on the copies at the keeper instead.
     *
     * @param  Collection<int, Lead>  $copies
     * @return array<string, int>
     */
    private function repoint(SuiteWorkspace $workspace, int $keepId, Collection $copies): array
    {
        $ids = $copies->pluck('id')->all();
        $moved = [];

        $moved['activities'] = DB::connection('business')->table('crm_activities')
            ->where('workspace_id', $workspace->id)
            ->whereIn('lead_id', $ids)
            ->update(['lead_id' => $keepId, 'updated_at' => now()]);

        $moved['deals'] = DB::connection('business')->table('crm_deals')
            ->where('workspace_id', $workspace->id)
            ->whereIn('lead_id', $ids)
            ->update(['lead_id' => $keepId, 'updated_at' => now()]);

        $moved['files'] = DB::connection('business')->table('suite_attachments')
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', SuiteSubjects::LEAD)
            ->whereIn('subject_id', $ids)
            ->update(['subject_id' => $keepId]);

        $tags = $this->repointPair('suite_taggings', 'tag_id', $workspace, $keepId, $ids);
        $moved['tags'] = $tags['moved'];
        $moved['dropped_tags'] = $tags['dropped'];

        $answers = $this->repointPair('suite_custom_values', 'custom_field_id', $workspace, $keepId, $ids);
        $moved['answers'] = $answers['moved'];
        $moved['dropped_answers'] = $answers['dropped'];

        return array_filter($moved, static fn (int $value): bool => $value > 0);
    }

    /**
     * Move a tagged-on thing, but never twice: the keeper's own answer or tag wins
     * over a copy's, so the unique pair on the row is cleared before the move.
     *
     * @param  list<int>  $copyIds
     * @return array{moved: int, dropped: int}
     */
    private function repointPair(string $table, string $column, SuiteWorkspace $workspace, int $keepId, array $copyIds): array
    {
        $held = DB::connection('business')->table($table)
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', SuiteSubjects::LEAD)
            ->where('subject_id', $keepId)
            ->pluck($column)
            ->all();

        $dropped = DB::connection('business')->table($table)
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', SuiteSubjects::LEAD)
            ->whereIn('subject_id', $copyIds)
            ->whereIn($column, $held)
            ->delete();

        $moved = DB::connection('business')->table($table)
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', SuiteSubjects::LEAD)
            ->whereIn('subject_id', $copyIds)
            ->update(['subject_id' => $keepId]);

        return ['moved' => $moved, 'dropped' => $dropped];
    }

    private function email(mixed $value): ?string
    {
        $value = mb_strtolower(trim((string) $value));

        return $value === '' ? null : mb_substr($value, 0, 160);
    }

    private function phone(mixed $value): ?string
    {
        $digits = preg_replace('/[^\d+]/', '', (string) $value) ?? '';

        return $digits === '' ? null : mb_substr($digits, 0, 40);
    }

    private function words(mixed $value): ?string
    {
        $value = preg_replace('/\s+/', ' ', mb_strtolower(trim((string) $value))) ?? '';

        return $value === '' ? null : $value;
    }
}
