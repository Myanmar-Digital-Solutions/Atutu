<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\DocumentItem;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\TaxRate;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Validation\ValidationException;

/**
 * The taxes a workspace charges and pays.
 *
 * A rate is only ever a percentage and the liability account it lands in, which is
 * what lets one document mix 5 percent on one line with no tax on the next.
 */
class TaxRateService
{
    public function __construct(
        private readonly ChartOfAccounts $chart,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?TaxRate $rate = null): TaxRate
    {
        $name = trim((string) ($attributes['name'] ?? $rate?->name ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['A tax rate needs a name.']]);
        }

        $clash = TaxRate::query()
            ->where('workspace_id', $workspace->id)
            ->where('name', mb_substr($name, 0, 80))
            ->when($rate !== null, fn ($query) => $query->whereKeyNot($rate->id))
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages(['name' => ['This workspace already has a tax called '.$name.'.']]);
        }

        $percent = round((float) ($attributes['rate_percent'] ?? $rate?->rate_percent ?? 0), 3);

        if ($percent < 0 || $percent > 100) {
            throw ValidationException::withMessages(['rate_percent' => ['A tax rate is between 0 and 100 percent.']]);
        }

        $applies = (string) ($attributes['applies_to'] ?? $rate?->applies_to ?? TaxRate::APPLIES_BOTH);

        if (! in_array($applies, TaxRate::APPLIES, true)) {
            throw ValidationException::withMessages(['applies_to' => ['Choose sales, purchases or both.']]);
        }

        $accountId = array_key_exists('account_id', $attributes) || $rate === null
            ? $this->account($workspace, $attributes['account_id'] ?? null)
            : (int) $rate->account_id;

        $isDefault = (bool) ($attributes['is_default'] ?? $rate?->is_default ?? false);

        return BusinessSchema::transaction(function () use ($workspace, $rate, $name, $percent, $applies, $accountId, $isDefault): TaxRate {
            if ($isDefault) {
                TaxRate::query()
                    ->where('workspace_id', $workspace->id)
                    ->where('applies_to', $applies)
                    ->update(['is_default' => false]);
            }

            $fields = [
                'workspace_id' => $workspace->id,
                'name' => mb_substr($name, 0, 80),
                'rate_percent' => $percent,
                'applies_to' => $applies,
                'account_id' => $accountId,
                'is_default' => $isDefault,
            ];

            if ($rate === null) {
                return TaxRate::query()->create($fields);
            }

            unset($fields['workspace_id']);
            $rate->fill($fields)->save();

            return $rate->fresh();
        });
    }

    /**
     * A rate that a document or a contact already points at stays: deleting it
     * would silently change what an old invoice is worth.
     */
    public function remove(TaxRate $rate): void
    {
        $usedBy = DocumentItem::query()->where('tax_rate_id', $rate->id)->exists()
            || Party::query()->where('tax_rate_id', $rate->id)->exists();

        if ($usedBy) {
            throw ValidationException::withMessages([
                'tax_rate' => [$rate->name.' is used by a document or contact. Keep it and stop offering it instead.'],
            ]);
        }

        $rate->delete();
    }

    private function account(SuiteWorkspace $workspace, mixed $id): int
    {
        $chart = $this->chart->ensure($workspace);
        $id = (int) $id;

        if ($id <= 0) {
            return (int) $chart[ChartOfAccounts::TAX_PAYABLE];
        }

        $account = Account::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($account === null || $account->type !== Account::TYPE_LIABILITY) {
            throw ValidationException::withMessages(['account_id' => ['Collected tax belongs in a liability account.']]);
        }

        return (int) $account->id;
    }
}
