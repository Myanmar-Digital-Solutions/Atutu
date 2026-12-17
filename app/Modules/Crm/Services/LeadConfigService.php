<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Models\LeadSource;
use App\Modules\Crm\Models\LeadStatus;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The vocabulary a workspace sells its leads in.
 *
 * Statuses and sources used to be constants, which meant a business that buys
 * leads on Facebook and one that only ever takes walk-ins saw the same list, and
 * adding a channel was a code change. They are rows now, and the constants are
 * what a workspace that has configured nothing falls back to.
 *
 * Rows are written lazily, on the first read a workspace makes, rather than
 * fanned out over every workspace by a migration: a picklist only becomes real
 * when somebody opens the settings that show it, and a workspace that never
 * opens them keeps behaving exactly as it does today.
 */
class LeadConfigService
{
    /**
     * @var list<array{key: string, label: string, color: string, is_workable: bool}>
     */
    public const STATUSES = [
        ['key' => Lead::STATUS_NEW, 'label' => 'New', 'color' => 'gray', 'is_workable' => true],
        ['key' => Lead::STATUS_CONTACTED, 'label' => 'Contacted', 'color' => 'blue', 'is_workable' => true],
        ['key' => Lead::STATUS_QUALIFIED, 'label' => 'Qualified', 'color' => 'green', 'is_workable' => true],
        ['key' => Lead::STATUS_UNQUALIFIED, 'label' => 'Unqualified', 'color' => 'amber', 'is_workable' => false],
        ['key' => Lead::STATUS_DUPLICATE, 'label' => 'Duplicate', 'color' => 'red', 'is_workable' => false],
        ['key' => Lead::STATUS_CONVERTED, 'label' => 'Converted', 'color' => 'violet', 'is_workable' => false],
    ];

    /**
     * @var list<array{key: string, label: string}>
     */
    public const SOURCES = [
        ['key' => 'website', 'label' => 'Website'],
        ['key' => 'google', 'label' => 'Google'],
        ['key' => 'facebook', 'label' => 'Facebook'],
        ['key' => 'social', 'label' => 'Social media'],
        ['key' => 'email_campaign', 'label' => 'Email campaign'],
        ['key' => 'advertisement', 'label' => 'Advertisement'],
        ['key' => 'referral', 'label' => 'Referral'],
        ['key' => 'exhibition', 'label' => 'Trade show'],
        ['key' => 'market', 'label' => 'Market'],
        ['key' => 'walk_in', 'label' => 'Walk-in'],
        ['key' => 'phone', 'label' => 'Phone'],
        ['key' => 'other', 'label' => 'Other'],
    ];

    public const STATUS = 'status';

    public const SOURCE = 'source';

    /**
     * The picklists are keyed by subject, so a screen asks for one thing.
     */
    public function catalogue(SuiteWorkspace $workspace, string $list): Collection
    {
        $this->sync($workspace);

        return $list === self::SOURCE
            ? LeadSource::query()->where('workspace_id', $workspace->id)->orderBy('position')->orderBy('id')->get()
            : LeadStatus::query()->where('workspace_id', $workspace->id)->orderBy('position')->orderBy('id')->get();
    }

    /**
     * @return Collection<int, LeadStatus>
     */
    public function statuses(SuiteWorkspace $workspace, bool $activeOnly = false): Collection
    {
        /** @var Collection<int, LeadStatus> $rows */
        $rows = $this->catalogue($workspace, self::STATUS)
            ->when($activeOnly, static fn (Collection $rows): Collection => $rows->where('is_active', true));

        return $rows;
    }

    /**
     * @return Collection<int, LeadSource>
     */
    public function sources(SuiteWorkspace $workspace, bool $activeOnly = false): Collection
    {
        /** @var Collection<int, LeadSource> $rows */
        $rows = $this->catalogue($workspace, self::SOURCE)
            ->when($activeOnly, static fn (Collection $rows): Collection => $rows->where('is_active', true));

        return $rows;
    }

    /**
     * The statuses that still count as work, which is what a funnel, a queue and
     * a dashboard all need to agree on.
     *
     * @return list<string>
     */
    public function workable(SuiteWorkspace $workspace): array
    {
        $keys = $this->statuses($workspace, true)
            ->where('is_workable', true)
            ->pluck('key')
            ->map(static fn ($key): string => (string) $key)
            ->values()
            ->all();

        return $keys === [] ? Lead::WORKABLE_STATUSES : $keys;
    }

    /**
     * A stored key, read back as the words this workspace chose for it.
     */
    public function label(SuiteWorkspace $workspace, string $list, string $key): string
    {
        foreach ($this->catalogue($workspace, $list) as $row) {
            if ($row->key === $key) {
                return (string) $row->label;
            }
        }

        return $key;
    }

    /**
     * The save gate: a lead may only carry a key this workspace has switched on.
     */
    public function assert(SuiteWorkspace $workspace, string $list, ?string $key): void
    {
        $rows = $this->catalogue($workspace, $list);

        if ($key === null || $key === '') {
            return;
        }

        $row = $rows->first(static fn ($row): bool => $row->key === $key);

        if ($row === null) {
            throw ValidationException::withMessages([
                $list => [sprintf('This workspace has no %s called “%s”.', $list, $key)],
            ]);
        }

        if (! (bool) $row->is_active) {
            throw ValidationException::withMessages([
                $list => [sprintf('%s is switched off. Switch it back on in CRM settings before using it.', $row->label)],
            ]);
        }
    }

    /**
     * @return list<string>
     */
    public function keys(SuiteWorkspace $workspace, string $list, bool $activeOnly = true): array
    {
        return $this->catalogue($workspace, $list)
            ->when($activeOnly, static fn (Collection $rows): Collection => $rows->where('is_active', true))
            ->pluck('key')
            ->map(static fn ($key): string => (string) $key)
            ->values()
            ->all();
    }

    /**
     * Add a value or change how one reads. A new key is checked against what it
     * could be confused with, because two statuses spelled differently but meaning
     * the same thing is how a funnel starts double-counting.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, string $list, array $attributes, ?object $row = null): object
    {
        $label = $this->labelText($attributes['label'] ?? $row->label ?? null);

        if ($row !== null && isset($attributes['key']) && (string) $attributes['key'] !== (string) $row->key) {
            // The key is what every lead in the list carries and what the filters,
            // the funnel report and the code's own statuses read. Re-filed by
            // nothing, a renamed key would leave those leads pointing at a value
            // that no longer exists — so the words change here, never the key.
            throw ValidationException::withMessages([
                'key' => ['A value keeps the key its leads are filed under. Rename the label, or retire it and add a new one.'],
            ]);
        }

        // A new value typed with only words gets its key from them: the store is a
        // name and a colour, not a form with an API field in it.
        $key = $this->key($attributes['key'] ?? $row->key ?? $label, $row === null);

        $clash = $this->catalogue($workspace, $list)->first(
            static fn (object $other): bool => (string) $other->key === $key
                && ($row === null || (int) $other->id !== (int) $row->id),
        );

        if ($clash !== null) {
            // Two rows sharing a key is how a lead starts matching both of them and
            // a report starts counting one status twice.
            throw ValidationException::withMessages([
                'key' => [sprintf('“%s” already answers to %s here.', $key, $clash->label)],
            ]);
        }

        $taken = $this->catalogue($workspace, $list)->first(
            static fn (object $other): bool => $other->key !== $key && mb_strtolower((string) $other->label) === mb_strtolower($label),
        );

        if ($taken !== null) {
            throw ValidationException::withMessages([
                'label' => [sprintf('“%s” already means %s here.', $label, $taken->key)],
            ]);
        }

        if ($row === null) {
            $position = (int) $this->catalogue($workspace, $list)->max('position') + 1;
            $row = $this->blank($workspace, $list, $position);
        }

        if ($list === self::SOURCE) {
            /** @var LeadSource $row */
            $row->fill(['key' => $key, 'label' => $label, 'color' => $this->color($attributes['color'] ?? $row->color)])
                ->save();
        } else {
            /** @var LeadStatus $row */
            $row->fill([
                'key' => $key,
                'label' => $label,
                'color' => $this->color($attributes['color'] ?? $row->color),
                'is_workable' => array_key_exists('is_workable', $attributes)
                    ? (bool) $attributes['is_workable']
                    : (bool) $row->is_workable,
            ])->save();
        }

        return $row->fresh();
    }

    /**
     * Switch a value off rather than delete it when leads already carry it: a
     * retired value still has to read correctly on the records that used it.
     */
    public function retire(SuiteWorkspace $workspace, object $row): object
    {
        if ($row instanceof LeadStatus && $row->key === Lead::STATUS_CONVERTED) {
            throw ValidationException::withMessages([
                'status' => ['Converted is how a lead stops being a lead. It cannot be switched off.'],
            ]);
        }

        $used = $this->used($workspace, (string) $row->key);

        if ($used > 0) {
            $row->forceFill(['is_active' => false])->save();

            return $row->fresh();
        }

        $row->delete();

        return $row;
    }

    /**
     * The order a picklist reads in, which is the order a pipeline is walked in.
     *
     * A request that names only some of the values is a move, not a whole new
     * order, so the ones left out keep their relative order and follow behind, and
     * every row is renumbered 1..n. Leaving the untouched rows on their old numbers
     * would interleave them with the moved ones, which is not what dragging a row
     * to the top of a list means.
     *
     * @param  list<string>  $keys
     */
    public function reorder(SuiteWorkspace $workspace, string $list, array $keys): Collection
    {
        $rows = $this->catalogue($workspace, $list);
        $order = [];
        $moved = [];

        foreach (array_unique(array_map(static fn ($key): string => (string) $key, $keys)) as $key) {
            $row = $rows->first(static fn (object $row): bool => $row->key === $key);

            if ($row === null) {
                throw ValidationException::withMessages([
                    'keys' => [sprintf('No %s here is called “%s”.', $list, $key)],
                ]);
            }

            $order[] = $row;
            $moved[] = $key;
        }

        foreach ($rows as $row) {
            if (in_array((string) $row->key, $moved, true)) {
                continue;
            }

            $order[] = $row;
        }

        // One transaction, because half a picklist renumbered is a list whose
        // rows share numbers. A row already carrying the number it would be
        // given is left alone rather than written again.
        BusinessSchema::transaction(function () use ($order): void {
            foreach ($order as $index => $row) {
                if ((int) $row->position === $index + 1) {
                    continue;
                }

                $row->forceFill(['position' => $index + 1])->save();
            }
        });

        return $this->catalogue($workspace, $list);
    }

    private function used(SuiteWorkspace $workspace, string $key): int
    {
        return Lead::query()->where('workspace_id', $workspace->id)->where('source', $key)->count()
            + Lead::query()->where('workspace_id', $workspace->id)->where('status', $key)->count();
    }

    private function blank(SuiteWorkspace $workspace, string $list, int $position): object
    {
        return $list === self::SOURCE
            ? new LeadSource(['workspace_id' => $workspace->id, 'position' => $position, 'is_active' => true])
            : new LeadStatus([
                'workspace_id' => $workspace->id,
                'position' => $position,
                'is_active' => true,
                'is_workable' => false,
                'is_system' => false,
            ]);
    }

    /**
     * Create the defaults on the first read, once. Nothing here overwrites a row a
     * workspace has already edited, so a re-run after a rename leaves the rename.
     */
    private function sync(SuiteWorkspace $workspace): void
    {
        $known = LeadStatus::query()->where('workspace_id', $workspace->id)->pluck('key')->all();

        if ($known === []) {
            foreach (self::STATUSES as $index => $status) {
                LeadStatus::query()->create([
                    'workspace_id' => $workspace->id,
                    'key' => $status['key'],
                    'label' => $status['label'],
                    'color' => $status['color'],
                    'position' => $index + 1,
                    'is_workable' => $status['is_workable'],
                    'is_system' => true,
                    'is_active' => true,
                ]);
            }
        }

        $known = LeadSource::query()->where('workspace_id', $workspace->id)->pluck('key')->all();

        if ($known === []) {
            foreach (self::SOURCES as $index => $source) {
                LeadSource::query()->create([
                    'workspace_id' => $workspace->id,
                    'key' => $source['key'],
                    'label' => $source['label'],
                    'position' => $index + 1,
                    'is_active' => true,
                ]);
            }
        }
    }

    private function key(mixed $value, bool $isNew): string
    {
        $key = mb_strtolower(preg_replace('/[^a-z0-9_]+/i', '_', trim((string) $value)) ?? '');

        if ($key === '' || mb_strlen($key) > 40) {
            throw ValidationException::withMessages([
                'key' => [$isNew
                    ? 'A value needs a key of up to 40 characters — letters, numbers and underscores.'
                    : 'That key cannot be read back.'],
            ]);
        }

        return $key;
    }

    private function labelText(mixed $value): string
    {
        $label = trim((string) $value);

        if (mb_strlen($label) < 2 || mb_strlen($label) > 80) {
            throw ValidationException::withMessages(['label' => ['A label is 2 to 80 characters.']]);
        }

        return $label;
    }

    private function color(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr(preg_replace('/[^a-z]/', '', mb_strtolower($value)) ?? '', 0, 20);
    }
}
