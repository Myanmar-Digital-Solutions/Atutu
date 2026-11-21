<?php

namespace Tests\Feature;

use App\Modules\LostFound\Models\LostFoundClaim;
use App\Modules\LostFound\Models\LostFoundPost;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminLostFoundWebTest extends TestCase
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

    private function lostPost(User $owner, int $reward): LostFoundPost
    {
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/lost-found', [
            'type' => 'lost',
            'category' => 'phone',
            'title' => 'Lost phone for admin review',
            'description' => 'Black phone with a cracked screen',
            'location_label' => 'Sule, Yangon',
            'reward_amount' => $reward,
        ])->assertCreated();

        return LostFoundPost::query()->latest('id')->firstOrFail();
    }

    private function claimAs(User $claimant, LostFoundPost $post): LostFoundClaim
    {
        Sanctum::actingAs($claimant);

        $this->postJson('/api/v1/lost-found/'.$post->id.'/claims', [
            'message' => 'I found this item',
            'proof_note' => 'It has a sticker on the back',
            'contact_phone' => '09123456789',
        ])->assertCreated();

        return LostFoundClaim::query()->latest('id')->firstOrFail();
    }

    public function test_admin_pages_render_and_support_can_release_a_disputed_reward(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->create();
        $finder = User::factory()->create();
        $this->fund($owner, 5000);

        $post = $this->lostPost($owner, 2000);
        $claim = $this->claimAs($finder, $post);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/accept')->assertOk();

        Sanctum::actingAs($finder);
        $this->postJson('/api/v1/lost-found/claims/'.$claim->id.'/dispute', [
            'reason' => 'The poster stopped replying',
        ])->assertOk();

        $this->actingAs($admin)
            ->get(route('admin.lost-found.index', ['q' => 'phone', 'status' => 'matched', 'type' => 'lost']))
            ->assertOk()
            ->assertSee('Lost phone for admin review')
            ->assertSee($finder->displayName());

        $this->actingAs($admin)
            ->get(route('admin.lost-found.posts.show', $post))
            ->assertOk()
            ->assertSee('Lost phone for admin review')
            ->assertSee($finder->displayName());

        $this->actingAs($admin)
            ->get(route('admin.lost-found.claims.show', $claim))
            ->assertOk()
            ->assertSee('The poster stopped replying')
            ->assertSee('Release reward');

        $this->actingAs($admin)
            ->post(route('admin.lost-found.claims.resolve', $claim), [
                'outcome' => 'release',
                'note' => 'Verified handover in support chat',
            ])
            ->assertRedirect(route('admin.lost-found.claims.show', $claim));

        $this->assertSame(LostFoundClaim::STATUS_COMPLETED, $claim->refresh()->status);
        $this->assertSame(LostFoundPost::STATUS_COMPLETED, $post->refresh()->status);
        $this->assertNotNull($claim->reward_released_at);
    }

    public function test_admin_can_cancel_a_post_and_refund_the_escrowed_reward(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->create();
        $this->fund($owner, 5000);

        $post = $this->lostPost($owner, 2000);
        $this->assertSame(3000, $this->balance($owner));

        $this->actingAs($admin)
            ->post(route('admin.lost-found.posts.cancel', $post), [
                'reason' => 'Duplicate report',
            ])
            ->assertRedirect(route('admin.lost-found.posts.show', $post));

        $post->refresh();
        $this->assertSame(LostFoundPost::STATUS_CANCELLED, $post->status);
        $this->assertNotNull($post->reward_refunded_at);
        $this->assertSame(5000, $this->balance($owner));
    }

    public function test_non_admins_cannot_open_the_lost_found_console(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('admin.lost-found.index'))
            ->assertForbidden();
    }
}
