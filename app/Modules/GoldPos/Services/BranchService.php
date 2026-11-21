<?php

namespace App\Modules\GoldPos\Services;

use App\Modules\GoldPos\Models\Branch;
use App\Modules\GoldPos\Models\Lot;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The counters a shop runs.
 *
 * A branch is a place with a scale and a drawer, and every lot, ticket and pawn
 * belongs to exactly one of them. The head office is not a rank above the rest:
 * it is the counter whose rate card the others fall back on when a shop quotes
 * one gold price for everywhere and lets each branch differ from it.
 *
 * Closing a branch keeps its history — the ledger does not get to forget a year
 * because the lease ended — so "inactive" means no new tickets, not "gone".
 */
class BranchService
{
    /**
     * @return Collection<int, Branch>
     */
    public function list(SuiteWorkspace $workspace): Collection
    {
        return Branch::query()
            ->where('workspace_id', $workspace->id)
            ->orderByDesc('is_head_office')
            ->orderBy('name')
            ->get();
    }

    public function find(SuiteWorkspace $workspace, mixed $id): ?Branch
    {
        $id = (int) $id;

        return $id > 0
            ? Branch::query()->where('workspace_id', $workspace->id)->whereKey($id)->first()
            : null;
    }

    /**
     * The counter a ticket is raised at: the one asked for, or the head office, or
     * the only one there is. A shop with a single counter should never be made to
     * choose it on every ticket.
     */
    public function resolve(SuiteWorkspace $workspace, mixed $id): Branch
    {
        $branch = $this->find($workspace, $id) ?: $this->headOffice($workspace);

        if ($branch !== null) {
            return $branch;
        }

        // A shop that has just been opened has not been asked for a counter yet,
        // and the first ticket it weighs deserves the same head office the
        // settings screen will show it.
        if (Branch::query()->where('workspace_id', $workspace->id)->count() === 0) {
            return $this->save($workspace, ['name' => 'Main counter', 'code' => 'HQ', 'is_head_office' => true]);
        }

        $only = $this->list($workspace)->where('is_active', true)->take(2);

        if ($only->count() === 1) {
            return $only->first();
        }

        throw ValidationException::withMessages([
            'branch_id' => ['Say which counter this happened at — the shop has more than one open.'],
        ]);
    }

    public function headOffice(SuiteWorkspace $workspace): ?Branch
    {
        return Branch::query()
            ->where('workspace_id', $workspace->id)
            ->where('is_head_office', true)
            ->where('is_active', true)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?Branch $branch = null): Branch
    {
        $name = trim((string) ($attributes['name'] ?? $branch?->name ?? ''));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => ['A branch needs a name of 2 to 120 characters.']]);
        }

        $code = strtoupper(trim((string) ($attributes['code'] ?? $branch?->code ?? '')));

        if ($code === '' || mb_strlen($code) > 20) {
            throw ValidationException::withMessages(['code' => ['Give the branch a short code of up to 20 characters.']]);
        }

        $clash = Branch::query()
            ->where('workspace_id', $workspace->id)
            ->where('code', $code)
            ->when($branch !== null, fn ($query) => $query->whereKeyNot($branch->id))
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages(['code' => ['Another branch already uses '.$code.'.']]);
        }

        if ($branch === null && $this->count($workspace) >= $this->ceiling()) {
            throw ValidationException::withMessages([
                'branch' => ['This workspace holds '.$this->ceiling().' branches, which is the ceiling set for it.'],
            ]);
        }

        $head = filter_var($attributes['is_head_office'] ?? $branch?->is_head_office ?? false, FILTER_VALIDATE_BOOLEAN);

        // One counter holds the card the others quote from. Moving the crown is a
        // deliberate act, so the old head office is demoted here rather than left
        // standing beside a second one.
        if ($head) {
            Branch::query()
                ->where('workspace_id', $workspace->id)
                ->where('is_head_office', true)
                ->whereKeyNot($branch?->id ?? 0)
                ->update(['is_head_office' => false, 'updated_at' => now()]);
        }

        $fields = [
            'name' => $name,
            'code' => $code,
            'is_head_office' => $head,
            'address' => $this->text($attributes['address'] ?? $branch?->address, 200),
            'phone' => $this->text($attributes['phone'] ?? $branch?->phone, 30),
            'is_active' => filter_var($attributes['is_active'] ?? $branch?->is_active ?? true, FILTER_VALIDATE_BOOLEAN),
        ];

        if ($branch === null) {
            $fields['workspace_id'] = $workspace->id;

            return Branch::query()->create($fields)->fresh();
        }

        $branch->fill($fields)->save();

        return $branch->fresh();
    }

    /**
     * A closed counter must still be able to explain itself, so it is refused
     * while it holds gold or an open loan rather than quietly orphaning both.
     */
    public function deactivate(Branch $branch): Branch
    {
        $gold = Lot::query()->where('branch_id', $branch->id)->inStock()->count();
        $pawned = Pawn::query()->where('branch_id', $branch->id)->live()->count();

        if ($gold > 0 || $pawned > 0) {
            throw ValidationException::withMessages([
                'branch' => [$branch->name.' still holds '.$gold.' lot'.($gold === 1 ? '' : 's').' in stock'
                    .($pawned > 0 ? ' and '.$pawned.' open pawn'.($pawned === 1 ? '' : 's') : '')
                   .'. Move the gold out first.'],
            ]);
        }

        $branch->forceFill(['is_active' => false])->save();

        return $branch->fresh();
    }

    public function count(SuiteWorkspace $workspace): int
    {
        return Branch::query()->where('workspace_id', $workspace->id)->count();
    }

    private function ceiling(): int
    {
        return max(1, (int) config('atutu.suite.gold.branches_max', 50));
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
