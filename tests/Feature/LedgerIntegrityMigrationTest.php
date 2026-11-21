<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LedgerIntegrityMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function walletFor(User $user): int
    {
        return DB::table('wallets')->insertGetId([
            'user_id' => $user->id,
            'balance' => 0,
            'currency' => 'ATT',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function leg(int $walletId, int $userId, array $overrides = []): void
    {
        DB::table('wallet_transactions')->insert(array_merge([
            'entry_group' => '01JTESTGROUP0000000000000A',
            'wallet_id' => $walletId,
            'user_id' => $userId,
            'type' => 'credit',
            'reason' => 'adjustment',
            'amount' => 1000,
            'balance_after' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    public function test_ledger_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumn('wallet_transactions', 'currency'));
        $this->assertTrue(Schema::hasColumn('wallet_transactions', 'reverses_transaction_id'));
    }

    public function test_currency_defaults_to_att(): void
    {
        $user = User::factory()->create();
        $walletId = $this->walletFor($user);

        $this->leg($walletId, $user->id);

        $this->assertSame(
            'ATT',
            DB::table('wallet_transactions')->where('wallet_id', $walletId)->value('currency'),
        );
    }

    public function test_the_same_direction_cannot_post_twice_to_one_wallet_in_a_group(): void
    {
        $user = User::factory()->create();
        $walletId = $this->walletFor($user);

        $this->leg($walletId, $user->id);

        $this->expectException(QueryException::class);

        $this->leg($walletId, $user->id, ['balance_after' => 2000]);
    }

    public function test_the_opposite_direction_is_allowed_in_the_same_group(): void
    {
        $user = User::factory()->create();
        $walletId = $this->walletFor($user);

        $this->leg($walletId, $user->id);
        $this->leg($walletId, $user->id, [
            'type' => 'debit',
            'amount' => 400,
            'balance_after' => 600,
        ]);

        $this->assertSame(2, DB::table('wallet_transactions')->where('wallet_id', $walletId)->count());
    }
}
