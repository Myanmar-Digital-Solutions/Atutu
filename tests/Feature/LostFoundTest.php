<?php

namespace Tests\Feature;

use App\Modules\LostFound\Models\LostFoundClaim;
use App\Modules\LostFound\Models\LostFoundPost;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LostFoundTest extends TestCase
{
    use RefreshDatabase;

    private function fund(User $user, int $amount): void
    {
        app(WalletService::class)->credit(
            $user,
            $amount,
            WalletTransaction::REASON_TOPUP,
            null,
            'Top up',
        );
    }

    private function balance(User $user): int
    {
        return app(WalletService::class)->summary($user)['balance'];
    }

    private function lostPost(User $owner, int $reward, array $overrides = []): LostFoundPost
    {
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/lost-found', array_merge([
            'type' => 'lost',
            'category' => 'phone',
            'title' => 'Lost phone',
            'description' => 'Black phone with a cracked screen',
            'location_label' => 'Sule, Yangon',
            'reward_amount' => $reward,
        ], $overrides))->assertCreated();

        return LostFoundPost::query()->latest('id')->firstOrFail();
    }

    private function claimAs(User $claimant, LostFoundPost $post, array $overrides = []): LostFoundClaim
    {
        Sanctum::actingAs($claimant);

        $this->postJson('/api/v1/lost-found/'.$post->id.'/claims', array_merge([
            'message' => 'I found this item',
            'proof_note' => 'It has a sticker on the back',
            'contact_phone' => '09123456789',
        ], $overrides))->assertCreated();

        return LostFoundClaim::query()->latest('id')->firstOrFail();
    }

    private function handoverCode(LostFoundClaim $claim, User $receiver): string
    {
        Sanctum::actingAs($receiver);

        return (string) $this->getJson('/api/v1/lost-found/claims/'.$claim->id)
            ->assertOk()
            ->json('data.claim.handover_code');
    }

    public function test_meta_describes_the_module_and_respects_the_kill_switch(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/lost-found/meta')
            ->assertOk()
            ->assertJsonPath('data.currency', 'MMK')
            ->assertJsonPath('data.reward.min', 100)
            ->assertJsonPath('data.points.finder_return', 50)
            ->assertJsonPath('data.types', ['lost', 'found']);

        config(['atutu.lost_found.enabled' => false]);

        $this->getJson('/api/v1/lost-found')->assertNotFound();
    }

    public function test_publishing_a_lost_post_escrows_the_reward_and_validates_input(): void
    {
        $owner = User::factory()->create();
        $this->fund($owner, 5000);

        $post = $this->lostPost($owner, 2000);

        $this->assertSame(3000, $this->balance($owner));
        $this->assertTrue($post->hasHeldReward());
        $this->assertSame(2000, (int) $post->reward_amount);

        $escrow = WalletTransaction::query()
            ->where('user_id', $owner->id)
            ->where('reason', WalletTransaction::REASON_FOUND_LOST_REWARD_ESCROW)
            ->firstOrFail();

        $this->assertSame(WalletTransaction::TYPE_DEBIT, $escrow->type);
        $this->assertSame(2000, (int) $escrow->amount);
        $this->assertSame(LostFoundPost::class, $escrow->reference_type);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found', [
            'type' => 'lost',
            'title' => 'Cheap reward',
            'description' => 'Below the configured minimum',
            'location_label' => 'Downtown',
            'reward_amount' => 50,
        ])->assertStatus(422);

        $this->postJson('/api/v1/lost-found/'.$post->id.'/claims', [
            'message' => 'Trying to claim my own post',
        ])->assertStatus(422);

        $finder = User::factory()->create();
        Sanctum::actingAs($finder);
        $this->getJson('/api/v1/lost-found/'.$post->id)
            ->assertOk()
            ->assertJsonPath('data.post.can.claim', true)
            ->assertJsonPath('data.post.reward.held', true)
            ->assertJsonPath('data.post.contact_note', null);
    }

    public function test_found_posts_do_not_escrow_and_the_claim_offer_is_held_on_accept(): void
    {
        $finder = User::factory()->create();
        Sanctum::actingAs($finder);

        $this->postJson('/api/v1/lost-found', [
            'type' => 'found',
            'category' => 'wallet',
            'title' => 'Found a wallet',
            'description' => 'Brown leather wallet near the market',
            'location_label' => 'Bogyoke Market',
            'reward_amount' => 500,
        ])->assertCreated()
            ->assertJsonPath('data.post.reward.amount', 0)
            ->assertJsonPath('data.wallet.balance', 0);

        $post = LostFoundPost::query()->latest('id')->firstOrFail();
        $this->assertFalse($post->hasHeldReward());

        $owner = User::factory()->create();
        $this->fund($owner, 3000);

        $claim = $this->claimAs($owner, $post, ['reward_amount' => 800]);

        $this->assertSame(3000, $this->balance($owner));
        $this->assertFalse($claim->hasHeldReward());

        Sanctum::actingAs($finder);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/accept')
            ->assertOk()
            ->assertJsonPath('data.claim.status', LostFoundClaim::STATUS_ACCEPTED);

        $claim->refresh();
        $this->assertSame(2200, $this->balance($owner));
        $this->assertTrue($claim->hasHeldReward());

        $code = $this->handoverCode($claim, $finder);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/confirm', [
            'handover_code' => $code,
        ])->assertOk()
            ->assertJsonPath('data.claim.status', LostFoundClaim::STATUS_COMPLETED);

        $this->assertSame(800, $this->balance($finder));
        $this->assertSame(2200, $this->balance($owner));
        $this->assertSame(LostFoundPost::STATUS_COMPLETED, $post->refresh()->status);

        $account = LoyaltyAccount::query()->where('user_id', $finder->id)->firstOrFail();
        $this->assertSame(50, (int) $account->points_balance);
    }

    public function test_lost_reward_is_released_only_to_the_payer_with_the_handover_code(): void
    {
        $owner = User::factory()->create();
        $finder = User::factory()->create();
        $this->fund($owner, 5000);

        $post = $this->lostPost($owner, 2000);
        $claim = $this->claimAs($finder, $post);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/accept')
            ->assertOk()
            ->assertJsonPath('data.claim.handover_code', null);

        $code = $this->handoverCode($claim, $finder);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        Sanctum::actingAs($finder);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/confirm', [
            'handover_code' => $code,
        ])->assertForbidden();

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/confirm', [
            'handover_code' => '000000',
        ])->assertStatus(422);

        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/confirm', [
            'handover_code' => $code,
        ])->assertOk()
            ->assertJsonPath('data.claim.status', LostFoundClaim::STATUS_COMPLETED);

        $this->assertSame(2000, $this->balance($finder));
        $this->assertSame(3000, $this->balance($owner));

        $loyalty = LoyaltyTransaction::query()
            ->where('user_id', $finder->id)
            ->where('source', LoyaltyTransaction::SOURCE_FOUND_LOST_RETURN)
            ->firstOrFail();

        $this->assertSame(52, (int) $loyalty->points);
        $this->assertSame($claim->id, $loyalty->source_id);

        Sanctum::actingAs($finder);
        $statement = $this->getJson('/api/v1/wallet/transactions')->assertOk()->json('data');
        $payout = collect($statement)->firstWhere('reason', WalletTransaction::REASON_FOUND_LOST_REWARD_PAID);
        $this->assertNotNull($payout);
        $this->assertSame($post->number, $payout['reference_number']);
        $this->assertSame('LostFoundClaim', $payout['reference_type']);
        $this->assertSame($owner->displayName(), $payout['counterparty']);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/confirm', [
            'handover_code' => $code,
        ])->assertStatus(422);
    }

    public function test_cancelling_a_post_refunds_the_reward_and_declines_pending_claims(): void
    {
        $owner = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->fund($owner, 1500);

        $post = $this->lostPost($owner, 1000);
        $claimA = $this->claimAs($first, $post);
        $claimB = $this->claimAs($second, $post);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/'.$post->id.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.post.status', LostFoundPost::STATUS_CANCELLED)
            ->assertJsonPath('data.wallet.balance', 1500);

        $this->assertSame(1500, $this->balance($owner));
        $this->assertSame(LostFoundClaim::STATUS_REJECTED, $claimA->refresh()->status);
        $this->assertSame(LostFoundClaim::STATUS_REJECTED, $claimB->refresh()->status);

        $this->postJson('/api/v1/lost-found/'.$post->id.'/cancel')->assertStatus(422);
    }

    public function test_reward_edits_hold_and_refund_only_the_difference(): void
    {
        $owner = User::factory()->create();
        $this->fund($owner, 5000);

        $post = $this->lostPost($owner, 2000);
        $this->assertSame(3000, $this->balance($owner));

        Sanctum::actingAs($owner);
        $this->patchJson('/api/v1/lost-found/'.$post->id, ['reward_amount' => 2500])
            ->assertOk()
            ->assertJsonPath('data.wallet.balance', 2500);

        $this->patchJson('/api/v1/lost-found/'.$post->id, ['reward_amount' => 1000])
            ->assertOk()
            ->assertJsonPath('data.wallet.balance', 4000);

        $this->patchJson('/api/v1/lost-found/'.$post->id, ['reward_amount' => 0])
            ->assertOk()
            ->assertJsonPath('data.post.reward.amount', 0)
            ->assertJsonPath('data.post.reward.held', false)
            ->assertJsonPath('data.wallet.balance', 5000);

        $this->assertSame(5000, $this->balance($owner));
        $this->assertFalse($post->refresh()->hasHeldReward());
        $this->assertNull($post->reward_escrow_transaction_id);

        $found = $this->lostPost($owner, 300, ['type' => 'found', 'title' => 'Found keys']);
        $this->assertSame(0, (int) $found->reward_amount);

        $this->patchJson('/api/v1/lost-found/'.$found->id, ['reward_amount' => 900])
            ->assertOk()
            ->assertJsonPath('data.post.reward.amount', 0);

        $this->assertSame(5000, $this->balance($owner));
    }

    public function test_cancelled_handover_refunds_once_and_reaccepting_re_escrows(): void
    {
        $owner = User::factory()->create();
        $finder = User::factory()->create();
        $this->fund($owner, 3000);

        $post = $this->lostPost($owner, 1000);
        $claim = $this->claimAs($finder, $post);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/accept')->assertOk();
        $this->assertSame(2000, $this->balance($owner));

        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.claim.status', LostFoundClaim::STATUS_CANCELLED);

        $this->assertSame(3000, $this->balance($owner));
        $this->assertSame(LostFoundPost::STATUS_OPEN, $post->refresh()->status);

        $reclaim = $this->claimAs($finder, $post);
        $this->assertSame($claim->id, $reclaim->id);
        $this->assertSame(LostFoundClaim::STATUS_PENDING, $reclaim->status);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/claims/'.$reclaim->id.'/accept')->assertOk();
        $this->assertSame(2000, $this->balance($owner));

        $code = $this->handoverCode($reclaim, $finder);
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/claims/'.$reclaim->id.'/confirm', [
            'handover_code' => $code,
        ])->assertOk();

        $this->assertSame(2000, $this->balance($owner));
        $this->assertSame(1000, $this->balance($finder));
    }

    public function test_expiry_command_refunds_open_posts_and_unconfirmed_handovers_once(): void
    {
        $owner = User::factory()->create();
        $finder = User::factory()->create();
        $this->fund($owner, 2000);

        $open = $this->lostPost($owner, 1000);
        $this->assertSame(1000, $this->balance($owner));

        $open->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->artisan('lost-found:expire')->assertSuccessful();

        $this->assertSame(2000, $this->balance($owner));
        $this->assertSame(LostFoundPost::STATUS_EXPIRED, $open->refresh()->status);

        $accepted = $this->lostPost($owner, 1000);
        $claim = $this->claimAs($finder, $accepted);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/accept')->assertOk();
        $this->assertSame(1000, $this->balance($owner));

        $claim->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->artisan('lost-found:expire')->assertSuccessful();

        $claim->refresh();
        $this->assertSame(LostFoundClaim::STATUS_EXPIRED, $claim->status);
        $this->assertSame(LostFoundPost::STATUS_EXPIRED, $accepted->refresh()->status);
        $this->assertSame(2000, $this->balance($owner));
        $this->assertSame(0, $this->balance($finder));
    }

    public function test_disputes_notify_admins_and_support_can_release_or_refund(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $owner = User::factory()->create();
        $finder = User::factory()->create();
        $this->fund($owner, 4000);

        $post = $this->lostPost($owner, 1000);
        $claim = $this->claimAs($finder, $post);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/accept')->assertOk();

        Sanctum::actingAs($finder);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/dispute', [
            'reason' => 'The owner did not show up',
        ])->assertOk()
            ->assertJsonPath('data.claim.status', LostFoundClaim::STATUS_DISPUTED);

        $this->assertTrue(
            UserNotification::query()
                ->where('user_id', $admin->id)
                ->where('type', 'lost_found.dispute_opened')
                ->exists(),
        );

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/lost-found/claims/'.$claim->id.'/resolve', [
            'outcome' => 'release',
            'note' => 'Proof verified',
        ])->assertOk()
            ->assertJsonPath('data.claim.status', LostFoundClaim::STATUS_COMPLETED);

        $this->assertSame(1000, $this->balance($finder));

        $second = $this->lostPost($owner, 1000);
        $secondClaim = $this->claimAs($finder, $second);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/claims/'.$secondClaim->id.'/accept')->assertOk();

        $before = $this->balance($owner);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/lost-found/claims/'.$secondClaim->id.'/resolve', [
            'outcome' => 'refund',
        ])->assertOk();

        $this->assertSame($before + 1000, $this->balance($owner));
        $this->assertSame(LostFoundPost::STATUS_CANCELLED, $second->refresh()->status);
        $this->assertSame(LostFoundClaim::STATUS_CANCELLED, $secondClaim->refresh()->status);

        $this->getJson('/api/v1/admin/lost-found/stats')
            ->assertOk()
            ->assertJsonPath('data.stats.posts.completed', 1);
    }

    public function test_browse_filters_nearest_first_mine_and_claimed(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->fund($owner, 3000);

        $near = $this->lostPost($owner, 500, [
            'title' => 'Lost keys',
            'category' => 'keys',
            'latitude' => 16.8000,
            'longitude' => 96.1500,
        ]);

        Sanctum::actingAs($other);
        $this->postJson('/api/v1/lost-found', [
            'type' => 'found',
            'title' => 'Found umbrella',
            'description' => 'Blue umbrella',
            'location_label' => 'Mandalay',
        ])->assertCreated();

        Sanctum::actingAs($owner);
        $far = $this->lostPost($owner, 500, [
            'title' => 'Lost bag',
            'category' => 'bag',
            'latitude' => 16.9000,
            'longitude' => 96.1500,
        ]);

        Sanctum::actingAs($other);
        $this->postJson('/api/v1/lost-found/'.$far->id.'/claims', [
            'message' => 'I have seen this bag',
        ])->assertCreated();

        $this->getJson('/api/v1/lost-found?type=lost&reward_only=1')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $far->id);

        $this->getJson('/api/v1/lost-found?latitude=16.8000&longitude=96.1500&radius_km=5')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $near->id)
            ->assertJsonPath('data.0.distance_km', fn ($value) => (float) $value === 0.0);

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/lost-found/mine')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.wallet.balance', 2000);

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/lost-found?claimed=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $far->id);

        $this->getJson('/api/v1/lost-found/claims?role=claimant')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.post.id', $far->id);
    }

    public function test_accepting_a_found_claim_without_balance_fails_and_leaves_state_unchanged(): void
    {
        $finder = User::factory()->create();
        $owner = User::factory()->create();

        Sanctum::actingAs($finder);
        $this->postJson('/api/v1/lost-found', [
            'type' => 'found',
            'title' => 'Found glasses',
            'description' => 'Reading glasses in a case',
            'location_label' => 'Hledan',
        ])->assertCreated();

        $post = LostFoundPost::query()->latest('id')->firstOrFail();
        $claim = $this->claimAs($owner, $post, ['reward_amount' => 1000]);

        Sanctum::actingAs($finder);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/accept')
            ->assertStatus(422);

        $this->assertSame(LostFoundClaim::STATUS_PENDING, $claim->refresh()->status);
        $this->assertSame(LostFoundPost::STATUS_OPEN, $post->refresh()->status);
    }

    public function test_claim_visibility_is_limited_to_participants_and_support(): void
    {
        $owner = User::factory()->create();
        $finder = User::factory()->create();
        $stranger = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->fund($owner, 1000);

        $post = $this->lostPost($owner, 500);
        $claim = $this->claimAs($finder, $post, ['contact_phone' => '09999999999']);

        Sanctum::actingAs($stranger);
        $this->getJson('/api/v1/lost-found/claims/'.$claim->id)->assertNotFound();

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/lost-found/claims/'.$claim->id)
            ->assertOk()
            ->assertJsonPath('data.claim.contact_phone', '09999999999')
            ->assertJsonPath('data.claim.can.accept', true);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/lost-found/claims?post_id='.$post->id)
            ->assertOk()
            ->assertJsonPath('data.0.contact_phone', '09999999999');

        $this->postJson('/api/v1/admin/lost-found/'.$post->id.'/cancel', [
            'reason' => 'Duplicate post',
        ])->assertOk()
            ->assertJsonPath('data.post.status', LostFoundPost::STATUS_CANCELLED);

        $this->assertSame(1000, $this->balance($owner));
    }

    public function test_photo_upload_is_stored_and_returned(): void
    {
        Storage::fake('public');

        $owner = User::factory()->create();
        $this->fund($owner, 500);

        Sanctum::actingAs($owner);

        $response = $this->post('/api/v1/lost-found', [
            'type' => 'lost',
            'title' => 'Lost passport',
            'description' => 'Red passport cover',
            'location_label' => 'Kyauktada',
            'reward_amount' => 200,
            'photo' => UploadedFile::fake()->image('passport.jpg'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated();

        $post = LostFoundPost::query()->latest('id')->firstOrFail();
        $this->assertNotNull($post->photo_path);
        Storage::disk('public')->assertExists($post->photo_path);
        $this->assertSame(300, $this->balance($owner));
    }
}
