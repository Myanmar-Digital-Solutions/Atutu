<?php

namespace App\Modules\GoldPos\Support;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Suite\Models\SuiteWorkspace;

/**
 * The four accounts a gold counter needs that a plain trading chart does not have.
 *
 * Books seeds a chart for a shop that buys and sells goods. A gold shop also
 * holds metal by weight, lends against metal it does not own, and loses a little
 * of it every time an ornament goes into the crucible — and each of those needs a
 * place of its own, because one "Inventory" that mixes pawned custody with
 * sellable bars is a figure nobody can plan a purchase on.
 *
 * These are the merchant's own accounts, not system ones: a shop may rename or
 * recode its thinking later, and Gold POS never reaches for a code, only for what
 * this class hands back.
 */
final class GoldAccounts
{
    public const STOCK = '1310';

    public const PAWN = '1320';

    public const PAWN_INTEREST = '4110';

    public const WASTAGE = '5010';

    /**
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public const OPENINGS = [
        [self::STOCK, 'Gold Stock', Account::TYPE_ASSET, 'current_asset', 'Gold the shop owns, weighed and tested, by branch.'],
        [self::PAWN, 'Gold Lent on Pawn', Account::TYPE_ASSET, 'pawn', 'Gold held as security for a loan — money owed to the shop, not metal for sale.'],
        [self::PAWN_INTEREST, 'Pawn Interest Income', Account::TYPE_INCOME, 'interest_income', 'What lending against gold earns.'],
        [self::WASTAGE, 'Gold Wastage and Loss', Account::TYPE_EXPENSE, 'wastage', 'Metal the crucible, the file and the polish take out of a piece.'],
    ];

    public function __construct(
        private readonly ChartOfAccounts $chart,
    ) {}

    /**
     * Make sure the counter's accounts exist, and hand back code => id.
     *
     * @return array<string, int>
     */
    public function ensure(SuiteWorkspace $workspace): array
    {
        $codes = $this->chart->ensure($workspace);

        foreach (self::OPENINGS as [$code, $name, $type, $subtype, $description]) {
            if (isset($codes[$code])) {
                continue;
            }

            // A merchant who coded 1310 something else is not moved aside — the
            // counter uses the account that is already standing on that line.
            $existing = $this->chart->find($workspace, $code);

            if ($existing !== null) {
                $codes[$code] = (int) $existing->id;

                continue;
            }

            $codes[$code] = (int) $this->chart->add($workspace, [
                'code' => $code,
                'name' => $name,
                'type' => $type,
                'subtype' => $subtype,
                'description' => $description,
            ])->id;
        }

        return $codes;
    }
}
