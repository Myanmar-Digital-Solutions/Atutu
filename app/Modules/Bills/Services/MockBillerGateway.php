<?php

namespace App\Modules\Bills\Services;

use App\Modules\Bills\Models\BillProvider;
use Illuminate\Support\Carbon;

/**
 * Local stand-in for the biller aggregator. Utility bills are derived from the
 * provider and account number, so the same account always returns the same
 * outstanding bill during development and demos.
 */
class MockBillerGateway
{
    /**
     * @var list<string>
     */
    private const CUSTOMERS = [
        'Daw Aye Myint',
        'U Kyaw Zin',
        'Daw Thiri Lwin',
        'U Min Thu',
        'Daw Su Su Hlaing',
        'U Zaw Lin',
        'Daw Nandar Aung',
        'U Htet Naing',
        'Daw Khin Mar',
        'U Aung Ko Ko',
    ];

    /**
     * @var list<string>
     */
    private const TOWNSHIPS = [
        'Hlaing',
        'Sanchaung',
        'Mayangone',
        'Yankin',
        'Botahtaung',
        'Kamayut',
        'North Okkalapa',
        'Chanayethazan',
    ];

    /**
     * @return array{customer_name: string, address: string, bill_number: string, period: string, due_date: string, amount: int, currency: string}
     */
    public function lookup(BillProvider $provider, string $accountNumber): array
    {
        $seed = (int) sprintf('%u', crc32($provider->slug.':'.$accountNumber));
        $amount = $this->amountFor($provider, $seed);
        $due = Carbon::now()->startOfMonth()->addDays(14)->startOfDay();

        if ($due->isPast()) {
            $due = $due->addMonthNoOverflow();
        }

        return [
            'customer_name' => self::CUSTOMERS[$seed % count(self::CUSTOMERS)],
            'address' => 'No. '.($seed % 400 + 1).', '.self::TOWNSHIPS[$seed % count(self::TOWNSHIPS)].' Township',
            'bill_number' => strtoupper(substr($provider->slug, 0, 4)).'-'.Carbon::now()->format('Ym').'-'.strtoupper(base_convert((string) ($seed % 100000), 10, 36)),
            'period' => Carbon::now()->subMonthNoOverflow()->format('F Y'),
            'due_date' => $due->toDateString(),
            'amount' => $amount,
            'currency' => (string) config('atutu.bills.currency', config('atutu.wallet.currency', 'ATT')),
        ];
    }

    private function amountFor(BillProvider $provider, int $seed): int
    {
        return match ($provider->category) {
            BillProvider::CATEGORY_ELECTRICITY => 5000 + ($seed % 141) * 500,
            BillProvider::CATEGORY_WATER => 2500 + ($seed % 63) * 250,
            BillProvider::CATEGORY_INTERNET => 20000 + ($seed % 101) * 1000,
            default => 10000 + ($seed % 100) * 500,
        };
    }
}
